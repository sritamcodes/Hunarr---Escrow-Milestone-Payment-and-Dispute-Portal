<?php
declare(strict_types=1);

require_once dirname(__DIR__, 2) . '/includes/core.php';

require_post();
verify_csrf();

$invitationId = (int) ($_POST['invitation_id'] ?? 0);
$decision = strtoupper(trim((string) ($_POST['decision'] ?? '')));

if ($invitationId <= 0 || !in_array($decision, ['ACCEPT', 'DECLINE'], true)) {
    deny_access('Invalid invitation response payload.', 403);
}

$pdo = db();
$stmt = $pdo->prepare(
    'SELECT pi.*, p.client_id, p.title AS project_title, p.status AS project_status
     FROM project_invitations pi
     INNER JOIN projects p ON p.id = pi.project_id
     WHERE pi.id = :id
     LIMIT 1'
);
$stmt->execute([':id' => $invitationId]);
$invitation = $stmt->fetch();

if (!$invitation) {
    deny_access('Invitation record not found.', 403);
}

$ctx = authorize_access([
    'roles' => ['freelancer'],
    'project_id' => (int) $invitation['project_id'],
    'allow_invited' => true,
    'owner_id' => (int) $invitation['freelancer_id'],
    'current_state' => $invitation['status'],
    'allowed_states' => ['PENDING'],
]);
$user = $ctx['user'];

if ($invitation['project_status'] !== 'INVITED') {
    deny_access('Project is no longer open for invitation response.', 403);
}

$now = utc_now();
$pdo->beginTransaction();

try {
    $lockInv = $pdo->prepare('SELECT status FROM project_invitations WHERE id = :id FOR UPDATE');
    $lockInv->execute([':id' => $invitationId]);
    $lockedStatus = $lockInv->fetchColumn();

    if ($lockedStatus !== 'PENDING') {
        $pdo->rollBack();
        deny_access('Invitation has already been processed.', 403);
    }

    if ($decision === 'ACCEPT') {
        $updInv = $pdo->prepare(
            "UPDATE project_invitations SET status = 'ACCEPTED', responded_at = :now WHERE id = :id"
        );
        $updInv->execute([':now' => $now, ':id' => $invitationId]);

        $updProj = $pdo->prepare(
            "UPDATE projects SET status = 'ACTIVE', freelancer_id = :fid WHERE id = :pid"
        );
        $updProj->execute([':fid' => $user['id'], ':pid' => (int) $invitation['project_id']]);

        notify_user(
            (int) $invitation['client_id'],
            'Invitation Accepted: ' . $invitation['project_title'],
            $user['name'] . ' accepted the project invitation. You may now lock funds into milestones.',
            '/public/dashboard/index.php'
        );

        log_audit($user['id'], 'INVITATION_ACCEPTED', 'project_invitation', $invitationId, [
            'project_id' => (int) $invitation['project_id'],
        ]);

        $flashMsg = 'Accepted "' . $invitation['project_title'] . '". Contract is now ACTIVE.';
    } else {
        $updInv = $pdo->prepare(
            "UPDATE project_invitations SET status = 'DECLINED', responded_at = :now WHERE id = :id"
        );
        $updInv->execute([':now' => $now, ':id' => $invitationId]);

        $updProj = $pdo->prepare(
            "UPDATE projects SET status = 'DRAFT', freelancer_id = NULL WHERE id = :pid"
        );
        $updProj->execute([':pid' => (int) $invitation['project_id']]);

        notify_user(
            (int) $invitation['client_id'],
            'Invitation Declined: ' . $invitation['project_title'],
            $user['name'] . ' declined the project invitation. Project returned to DRAFT.',
            '/public/dashboard/index.php'
        );

        log_audit($user['id'], 'INVITATION_DECLINED', 'project_invitation', $invitationId, [
            'project_id' => (int) $invitation['project_id'],
        ]);

        $flashMsg = 'Declined invitation for "' . $invitation['project_title'] . '".';
    }

    $pdo->commit();
} catch (Throwable $e) {
    if ($pdo->inTransaction()) {
        $pdo->rollBack();
    }
    flash('error', 'Unable to process invitation response.');
    redirect(public_url('dashboard/index.php'));
}

flash('success', $flashMsg);
redirect(public_url('dashboard/index.php'));
