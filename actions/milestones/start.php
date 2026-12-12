<?php
declare(strict_types=1);

require_once dirname(__DIR__, 2) . '/includes/workflow.php';

require_post();
verify_csrf();

$milestoneId = (int) ($_POST['milestone_id'] ?? 0);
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
    'allowed_states' => ['FUNDED'],
]);
$user = $ctx['user'];

assert_milestone_transition($milestone['status'], 'IN_PROGRESS');

$pdo->beginTransaction();
try {
    $lock = $pdo->prepare('SELECT status FROM milestones WHERE id = :mid LIMIT 1 FOR UPDATE');
    $lock->execute([':mid' => $milestoneId]);
    $currentStatus = (string) $lock->fetchColumn();
    assert_milestone_transition($currentStatus, 'IN_PROGRESS');

    $pdo->prepare("UPDATE milestones SET status = 'IN_PROGRESS' WHERE id = :mid")
        ->execute([':mid' => $milestoneId]);

    notify_user(
        (int) $milestone['client_id'],
        'Milestone Started: ' . $milestone['title'],
        $user['name'] . ' started work on "' . $milestone['title'] . '" in "' . $milestone['project_title'] . '".',
        '/public/projects/view.php?id=' . (int) $milestone['project_id']
    );

    log_audit($user['id'], 'MILESTONE_STARTED', 'milestone', $milestoneId, [
        'project_id' => (int) $milestone['project_id'],
    ]);

    $pdo->commit();
    flash('success', 'Milestone "' . $milestone['title'] . '" is now IN PROGRESS.');
} catch (Throwable $e) {
    if ($pdo->inTransaction()) {
        $pdo->rollBack();
    }
    flash('error', 'Unable to start milestone.');
}

redirect(public_url('projects/view.php?id=' . (int) $milestone['project_id']));
