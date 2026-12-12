<?php
declare(strict_types=1);

require_once dirname(__DIR__, 2) . '/includes/workflow.php';

require_post();
verify_csrf();

$milestoneId = (int) ($_POST['milestone_id'] ?? 0);
$notes = trim((string) ($_POST['notes'] ?? ''));

if ($milestoneId <= 0) {
    deny_access('Invalid milestone ID.', 400);
}

$pdo = db();
$stmt = $pdo->prepare(
    'SELECT m.*, p.client_id, p.freelancer_id, p.title AS project_title, p.status AS project_status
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
    'roles' => ['freelancer'],
    'project_id' => (int) $milestone['project_id'],
    'owner_id' => (int) ($milestone['freelancer_id'] ?? 0),
    'current_state' => $milestone['status'],
    'allowed_states' => ['IN_PROGRESS', 'REVISION_REQUESTED'],
]);
$user = $ctx['user'];

assert_milestone_transition($milestone['status'], 'SUBMITTED');

$returnUrl = public_url('projects/view.php?id=' . (int) $milestone['project_id']);

if (mb_strlen($notes) < 5 || mb_strlen($notes) > 5000) {
    flash('error', 'Deliverable notes must be between 5 and 5000 characters.');
    redirect($returnUrl);
}

$storedFiles = [];
try {
    $storedFiles = store_private_upload_batch($_FILES['attachments'] ?? null, 'submissions');
} catch (Throwable $e) {
    flash('error', $e->getMessage());
    redirect($returnUrl);
}

$now = utc_now();
$pdo->beginTransaction();

try {
    $lock = $pdo->prepare('SELECT status FROM milestones WHERE id = :mid LIMIT 1 FOR UPDATE');
    $lock->execute([':mid' => $milestoneId]);
    $currentStatus = (string) $lock->fetchColumn();
    assert_milestone_transition($currentStatus, 'SUBMITTED');

    $verStmt = $pdo->prepare(
        'SELECT COALESCE(MAX(version_no), 0) + 1 FROM milestone_submissions WHERE milestone_id = :mid FOR UPDATE'
    );
    $verStmt->execute([':mid' => $milestoneId]);
    $versionNo = (int) $verStmt->fetchColumn();

    $insSub = $pdo->prepare(
        "INSERT INTO milestone_submissions (milestone_id, freelancer_id, version_no, notes, review_feedback, status, submitted_at)
         VALUES (:mid, :fid, :ver, :notes, NULL, 'SUBMITTED', :now)"
    );
    $insSub->execute([
        ':mid' => $milestoneId,
        ':fid' => $user['id'],
        ':ver' => $versionNo,
        ':notes' => $notes,
        ':now' => $now,
    ]);
    $submissionId = (int) $pdo->lastInsertId();

    if (!empty($storedFiles)) {
        $insAtt = $pdo->prepare(
            'INSERT INTO submission_attachments (submission_id, uploaded_by, original_name, stored_name, mime_type, size_bytes, created_at)
             VALUES (:sid, :uid, :orig, :stored, :mime, :size, :now)'
        );
        foreach ($storedFiles as $file) {
            $insAtt->execute([
                ':sid' => $submissionId,
                ':uid' => $user['id'],
                ':orig' => $file['original_name'],
                ':stored' => $file['stored_name'],
                ':mime' => $file['mime_type'],
                ':size' => $file['size_bytes'],
                ':now' => $now,
            ]);
        }
    }

    $pdo->prepare("UPDATE milestones SET status = 'SUBMITTED' WHERE id = :mid")
        ->execute([':mid' => $milestoneId]);

    notify_user(
        (int) $milestone['client_id'],
        sprintf('Deliverable v%d Submitted: %s', $versionNo, $milestone['title']),
        $user['name'] . ' uploaded deliverable v' . $versionNo . ' (' . count($storedFiles) . ' file(s)) for review.',
        '/public/projects/view.php?id=' . (int) $milestone['project_id']
    );

    log_audit($user['id'], 'DELIVERABLE_SUBMITTED', 'milestone_submission', $submissionId, [
        'project_id' => (int) $milestone['project_id'],
        'milestone_id' => $milestoneId,
        'version_no' => $versionNo,
        'attachment_count' => count($storedFiles),
    ]);

    $pdo->commit();
    flash('success', sprintf('Submitted deliverable v%d for "%s".', $versionNo, $milestone['title']));
} catch (Throwable $e) {
    if ($pdo->inTransaction()) {
        $pdo->rollBack();
    }
    cleanup_stored_files($storedFiles);
    flash('error', 'Failed to submit deliverable: ' . $e->getMessage());
}

redirect($returnUrl);
