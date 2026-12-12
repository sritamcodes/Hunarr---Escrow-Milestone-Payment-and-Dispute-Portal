<?php
declare(strict_types=1);

require_once dirname(__DIR__, 2) . '/includes/workflow.php';

require_post();
verify_csrf();

$disputeId = (int) ($_POST['dispute_id'] ?? 0);
$message = trim((string) ($_POST['message'] ?? ''));

if ($disputeId <= 0) {
    deny_access('Invalid dispute ID.', 400);
}

$pdo = db();
$stmt = $pdo->prepare(
    'SELECT d.*, p.client_id, p.freelancer_id, m.title AS milestone_title
     FROM disputes d
     INNER JOIN projects p ON p.id = d.project_id
     INNER JOIN milestones m ON m.id = d.milestone_id
     WHERE d.id = :did
     LIMIT 1'
);
$stmt->execute([':did' => $disputeId]);
$dispute = $stmt->fetch();

if (!$dispute) {
    deny_access('Dispute not found.', 404);
}

$ctx = authorize_access([
    'roles' => ['client', 'freelancer', 'admin'],
    'project_id' => (int) $dispute['project_id'],
    'current_state' => $dispute['status'],
    'allowed_states' => ['OPEN', 'UNDER_REVIEW'],
]);
$user = $ctx['user'];

$returnUrl = public_url('disputes/view.php?id=' . $disputeId);

if (mb_strlen($message) < 2 || mb_strlen($message) > 5000) {
    flash('error', 'Thread message must be between 2 and 5000 characters.');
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
    $lock = $pdo->prepare('SELECT status FROM disputes WHERE id = :did LIMIT 1 FOR UPDATE');
    $lock->execute([':did' => $disputeId]);
    $lockedStatus = (string) $lock->fetchColumn();
    if (!in_array($lockedStatus, ['OPEN', 'UNDER_REVIEW'], true)) {
        throw new DomainException('Dispute thread is closed to new messages.');
    }

    $pdo->prepare(
        'INSERT INTO dispute_messages (dispute_id, sender_id, message, created_at)
         VALUES (:did, :sid, :msg, :now)'
    )->execute([
        ':did' => $disputeId,
        ':sid' => $user['id'],
        ':msg' => $message,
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

    if ($user['role'] === 'admin' && $lockedStatus === 'OPEN') {
        $pdo->prepare("UPDATE disputes SET status = 'UNDER_REVIEW' WHERE id = :did")
            ->execute([':did' => $disputeId]);
    }

    $targets = array_filter([(int) $dispute['client_id'], (int) ($dispute['freelancer_id'] ?? 0)], fn($id) => $id > 0 && $id !== $user['id']);
    foreach ($targets as $targetId) {
        notify_user(
            $targetId,
            'Dispute #' . $disputeId . ' Reply: ' . $dispute['milestone_title'],
            $user['name'] . ' (' . strtoupper($user['role']) . ') posted in dispute #' . $disputeId . '.',
            '/public/disputes/view.php?id=' . $disputeId
        );
    }

    log_audit($user['id'], 'DISPUTE_MESSAGE_POSTED', 'dispute', $disputeId, [
        'attachment_count' => count($storedFiles),
    ]);

    $pdo->commit();
    flash('success', 'Posted response to dispute thread #' . $disputeId . '.');
} catch (Throwable $e) {
    if ($pdo->inTransaction()) {
        $pdo->rollBack();
    }
    cleanup_stored_files($storedFiles);
    flash('error', $e->getMessage());
}

redirect($returnUrl);
