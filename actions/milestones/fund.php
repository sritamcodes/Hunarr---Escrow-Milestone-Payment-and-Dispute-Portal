<?php
declare(strict_types=1);

require_once dirname(__DIR__, 2) . '/includes/ledger.php';
require_once dirname(__DIR__, 2) . '/includes/workflow.php';

require_post();
verify_csrf();

$milestoneId = (int) ($_POST['milestone_id'] ?? 0);
$idempotencyKey = trim((string) ($_POST['idempotency_key'] ?? ''));

if ($milestoneId <= 0) {
    deny_access('Invalid milestone ID.', 400);
}

$stmt = db()->prepare(
    'SELECT m.*, p.client_id, p.status AS project_status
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
    'roles' => ['client'],
    'project_id' => (int) $milestone['project_id'],
    'owner_id' => (int) $milestone['client_id'],
    'current_state' => $milestone['status'],
    'allowed_states' => ['PENDING'],
]);
$user = $ctx['user'];

assert_milestone_transition($milestone['status'], 'FUNDED');

if ($idempotencyKey === '') {
    $idempotencyKey = 'srv-' . bin2hex(random_bytes(12));
}

$returnUrl = public_url('projects/view.php?id=' . (int) $milestone['project_id']);

try {
    $result = fundMilestone(db(), $user['id'], $milestoneId, $idempotencyKey);
    if ($result['replayed']) {
        flash('info', 'Escrow lock already processed (idempotent replay: ' . $result['transaction']['reference'] . ').');
    } else {
        flash(
            'success',
            sprintf(
                'Locked %s into escrow for "%s" (%s).',
                format_inr($milestone['amount']),
                $milestone['title'],
                $result['transaction']['reference']
            )
        );
    }
} catch (Throwable $e) {
    flash('error', $e->getMessage());
}

redirect($returnUrl);
