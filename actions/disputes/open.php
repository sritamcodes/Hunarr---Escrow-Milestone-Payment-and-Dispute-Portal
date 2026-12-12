<?php
declare(strict_types=1);

require_once dirname(__DIR__, 2) . '/includes/ledger.php';
require_once dirname(__DIR__, 2) . '/includes/workflow.php';

require_post();
verify_csrf();

$milestoneId = (int) ($_POST['milestone_id'] ?? 0);
$category = trim((string) ($_POST['category'] ?? ''));
$reason = trim((string) ($_POST['reason'] ?? ''));

$allowedCategories = [
    'DELIVERABLE_QUALITY',
    'MISSED_DEADLINE',
    'SCOPE_DISAGREEMENT',
    'NON_RESPONSIVE',
    'OTHER',
];

if ($milestoneId <= 0) {
    deny_access('Invalid milestone ID.', 400);
}

$pdo = db();
$stmt = $pdo->prepare(
    'SELECT m.*, p.client_id, p.freelancer_id, p.title AS project_title
     FROM milestones m
     INNER JOIN projects p ON p.id = m.project_id
     WHERE m.id = :mid
     LIMIT 1'
);
$stmt->execute([':mid' => $milestoneId]);
$milestone = $stmt->fetch();

if (!$milestone) {
    deny_access('Milestone not found.', 404);
}

$ctx = authorize_access([
    'roles' => ['client', 'freelancer'],
    'project_id' => (int) $milestone['project_id'],
    'current_state' => $milestone['status'],
    'allowed_states' => ['FUNDED', 'IN_PROGRESS', 'SUBMITTED', 'UNDER_REVIEW', 'REVISION_REQUESTED'],
]);
$user = $ctx['user'];

assert_milestone_transition($milestone['status'], 'DISPUTED');

$returnUrl = public_url('projects/view.php?id=' . (int) $milestone['project_id']);

if (!in_array($category, $allowedCategories, true)) {
    flash('error', 'Please select a valid dispute category.');
    redirect($returnUrl);
}
if (mb_strlen($reason) < 10 || mb_strlen($reason) > 5000) {
    flash('error', 'Dispute reason must be between 10 and 5000 characters.');
    redirect($returnUrl);
}

$storedFiles = [];
try {
    $storedFiles = store_private_upload_batch($_FILES['attachments'] ?? null, 'disputes');
} catch (Throwable $e) {
    flash('error', $e->getMessage());
    redirect($returnUrl);
}

$now = utc_now();
$pdo->beginTransaction();

try {
    $lock = $pdo->prepare('SELECT status, amount FROM milestones WHERE id = :mid LIMIT 1 FOR UPDATE');
    $lock->execute([':mid' => $milestoneId]);
    $lockedMs = $lock->fetch();
    if (!$lockedMs) {
        throw new RuntimeException('Milestone missing.');
    }
    assert_milestone_transition($lockedMs['status'], 'DISPUTED');

    $existingDispute = $pdo->prepare(
        "SELECT id FROM disputes WHERE milestone_id = :mid AND status IN ('OPEN','UNDER_REVIEW') LIMIT 1 FOR UPDATE"
    );
    $existingDispute->execute([':mid' => $milestoneId]);
    if ($existingDispute->fetch()) {
        throw new DomainException('An active dispute already exists for this milestone.');
    }

    $insDispute = $pdo->prepare(
        "INSERT INTO disputes (project_id, milestone_id, opened_by, category, reason, disputed_amount, status, created_at, resolved_at)
         VALUES (:pid, :mid, :opened_by, :category, :reason, :amount, 'OPEN', :now, NULL)"
    );
    $insDispute->execute([
        ':pid' => (int) $milestone['project_id'],
        ':mid' => $milestoneId,
        ':opened_by' => $user['id'],
        ':category' => $category,
        ':reason' => $reason,
        ':amount' => $lockedMs['amount'],
        ':now' => $now,
    ]);
    $disputeId = (int) $pdo->lastInsertId();

    $pdo->prepare(
        'INSERT INTO dispute_messages (dispute_id, sender_id, message, created_at)
         VALUES (:did, :sid, :msg, :now)'
    )->execute([
        ':did' => $disputeId,
        ':sid' => $user['id'],
        ':msg' => $reason,
        ':now' => $now,
    ]);

    if (!empty($storedFiles)) {
        $insAtt = $pdo->prepare(
            'INSERT INTO dispute_attachments (dispute_id, uploaded_by, original_name, stored_name, mime_type, size_bytes, created_at)
             VALUES (:did, :uid, :orig, :stored, :mime, :size, :now)'
        );
        foreach ($storedFiles as $file) {
            $insAtt->execute([
                ':did' => $disputeId,
                ':uid' => $user['id'],
                ':orig' => $file['original_name'],
                ':stored' => $file['stored_name'],
                ':mime' => $file['mime_type'],
                ':size' => $file['size_bytes'],
                ':now' => $now,
            ]);
        }
    }

    $pdo->prepare("UPDATE milestones SET status = 'DISPUTED' WHERE id = :mid")
        ->execute([':mid' => $milestoneId]);

    assert_escrow_invariant($pdo, (int) $milestone['project_id']);

    $counterpartyId = ($user['id'] === (int) $milestone['client_id'])
        ? (int) $milestone['freelancer_id']
        : (int) $milestone['client_id'];

    if ($counterpartyId > 0) {
        notify_user(
            $counterpartyId,
            'Dispute Opened: ' . $milestone['title'],
            $user['name'] . ' opened dispute #' . $disputeId . ' (' . $category . ') freezing ' . format_inr($lockedMs['amount']) . '.',
            '/public/disputes/view.php?id=' . $disputeId
        );
    }

    $admins = $pdo->query("SELECT id FROM users WHERE role = 'admin'")->fetchAll();
    foreach ($admins as $adm) {
        notify_user(
            (int) $adm['id'],
            'New Dispute #' . $disputeId . ': ' . $milestone['title'],
            'Escrow ' . format_inr($lockedMs['amount']) . ' frozen pending arbitration on "' . $milestone['project_title'] . '".',
            '/public/disputes/view.php?id=' . $disputeId
        );
    }

    log_audit($user['id'], 'DISPUTE_OPENED', 'dispute', $disputeId, [
        'project_id' => (int) $milestone['project_id'],
        'milestone_id' => $milestoneId,
        'category' => $category,
        'disputed_amount' => $lockedMs['amount'],
    ]);

    $pdo->commit();
    flash('warning', 'Dispute #' . $disputeId . ' opened. Milestone escrow is frozen pending resolution.');
    redirect(public_url('disputes/view.php?id=' . $disputeId));
} catch (Throwable $e) {
    if ($pdo->inTransaction()) {
        $pdo->rollBack();
    }
    cleanup_stored_files($storedFiles);
    flash('error', $e->getMessage());
    redirect($returnUrl);
}
