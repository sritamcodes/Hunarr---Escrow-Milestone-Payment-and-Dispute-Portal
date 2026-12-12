<?php
declare(strict_types=1);

require_once dirname(__DIR__, 2) . '/includes/ledger.php';
require_once dirname(__DIR__, 2) . '/includes/workflow.php';

require_post();
verify_csrf();

$milestoneId = (int) ($_POST['milestone_id'] ?? 0);
$decision = strtoupper(trim((string) ($_POST['decision'] ?? '')));
$feedback = trim((string) ($_POST['review_feedback'] ?? ''));
$idempotencyKey = trim((string) ($_POST['idempotency_key'] ?? ''));

if ($milestoneId <= 0 || !in_array($decision, ['UNDER_REVIEW', 'REQUEST_REVISION', 'APPROVE_AND_RELEASE'], true)) {
    deny_access('Invalid milestone review payload.', 400);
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
    'roles' => ['client'],
    'project_id' => (int) $milestone['project_id'],
    'owner_id' => (int) $milestone['client_id'],
    'current_state' => $milestone['status'],
    'allowed_states' => ['SUBMITTED', 'UNDER_REVIEW', 'APPROVED'],
]);
$user = $ctx['user'];

$returnUrl = public_url('projects/view.php?id=' . (int) $milestone['project_id']);

if ($decision === 'UNDER_REVIEW') {
    assert_milestone_transition($milestone['status'], 'UNDER_REVIEW');

    $pdo->beginTransaction();
    try {
        $lock = $pdo->prepare('SELECT status FROM milestones WHERE id = :mid LIMIT 1 FOR UPDATE');
        $lock->execute([':mid' => $milestoneId]);
        assert_milestone_transition((string) $lock->fetchColumn(), 'UNDER_REVIEW');

        $pdo->prepare("UPDATE milestones SET status = 'UNDER_REVIEW' WHERE id = :mid")
            ->execute([':mid' => $milestoneId]);
        $pdo->prepare(
            "UPDATE milestone_submissions SET status = 'UNDER_REVIEW'
             WHERE milestone_id = :mid ORDER BY version_no DESC LIMIT 1"
        )->execute([':mid' => $milestoneId]);

        log_audit($user['id'], 'MILESTONE_MARKED_REVIEW', 'milestone', $milestoneId, [
            'project_id' => (int) $milestone['project_id'],
        ]);
        $pdo->commit();
        flash('info', 'Marked "' . $milestone['title'] . '" as UNDER REVIEW.');
    } catch (Throwable $e) {
        if ($pdo->inTransaction()) {
            $pdo->rollBack();
        }
        flash('error', $e->getMessage());
    }
    redirect($returnUrl);
}

if ($decision === 'REQUEST_REVISION') {
    assert_milestone_transition($milestone['status'], 'REVISION_REQUESTED');
    if (mb_strlen($feedback) < 5 || mb_strlen($feedback) > 3000) {
        flash('error', 'Please provide revision feedback (at least 5 characters).');
        redirect($returnUrl);
    }

    $pdo->beginTransaction();
    try {
        $lock = $pdo->prepare('SELECT status FROM milestones WHERE id = :mid LIMIT 1 FOR UPDATE');
        $lock->execute([':mid' => $milestoneId]);
        assert_milestone_transition((string) $lock->fetchColumn(), 'REVISION_REQUESTED');

        $pdo->prepare("UPDATE milestones SET status = 'REVISION_REQUESTED' WHERE id = :mid")
            ->execute([':mid' => $milestoneId]);

        $pdo->prepare(
            "UPDATE milestone_submissions SET review_feedback = :fb, status = 'REVISION_REQUESTED'
             WHERE milestone_id = :mid ORDER BY version_no DESC LIMIT 1"
        )->execute([':fb' => $feedback, ':mid' => $milestoneId]);

        if ($milestone['freelancer_id'] !== null) {
            notify_user(
                (int) $milestone['freelancer_id'],
                'Revision Requested: ' . $milestone['title'],
                $user['name'] . ' requested revisions: ' . mb_substr($feedback, 0, 140),
                '/public/projects/view.php?id=' . (int) $milestone['project_id']
            );
        }

        log_audit($user['id'], 'MILESTONE_REVISION_REQUESTED', 'milestone', $milestoneId, [
            'project_id' => (int) $milestone['project_id'],
        ]);

        $pdo->commit();
        flash('warning', 'Revision requested on "' . $milestone['title'] . '".');
    } catch (Throwable $e) {
        if ($pdo->inTransaction()) {
            $pdo->rollBack();
        }
        flash('error', $e->getMessage());
    }
    redirect($returnUrl);
}

// APPROVE_AND_RELEASE
assert_milestone_transition($milestone['status'], 'PAID');
if ($idempotencyKey === '') {
    $idempotencyKey = 'srv-' . bin2hex(random_bytes(12));
}

$pdo->beginTransaction();
try {
    $result = releaseMilestonePayout($pdo, $user['id'], $milestoneId, $idempotencyKey);

    if (!$result['replayed']) {
        $pdo->prepare(
            "UPDATE milestone_submissions
             SET status = 'APPROVED', review_feedback = COALESCE(NULLIF(:fb, ''), review_feedback)
             WHERE milestone_id = :mid
             ORDER BY version_no DESC
             LIMIT 1"
        )->execute([':fb' => $feedback, ':mid' => $milestoneId]);
    }

    $pdo->commit();

    if ($result['replayed']) {
        flash('info', 'Payout already released (idempotent replay: ' . $result['transaction']['reference'] . ').');
    } else {
        flash(
            'success',
            sprintf(
                'Approved & released %s for "%s" (%s).',
                format_inr($milestone['amount']),
                $milestone['title'],
                $result['transaction']['reference']
            )
        );
    }
} catch (Throwable $e) {
    if ($pdo->inTransaction()) {
        $pdo->rollBack();
    }
    flash('error', $e->getMessage());
}

redirect($returnUrl);
