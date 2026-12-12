<?php
declare(strict_types=1);

require_once dirname(__DIR__, 2) . '/includes/ledger.php';
require_once dirname(__DIR__, 2) . '/includes/workflow.php';

require_post();
verify_csrf();

$disputeId = (int) ($_POST['dispute_id'] ?? 0);
$decision = strtoupper(trim((string) ($_POST['decision'] ?? '')));
$rawFlAmount = trim((string) ($_POST['freelancer_amount'] ?? '0'));
$rawClAmount = trim((string) ($_POST['client_amount'] ?? '0'));
$remarks = trim((string) ($_POST['remarks'] ?? ''));
$idempotencyKey = trim((string) ($_POST['idempotency_key'] ?? ''));

if ($disputeId <= 0) {
    deny_access('Invalid dispute ID.', 400);
}

$pdo = db();
$stmt = $pdo->prepare('SELECT * FROM disputes WHERE id = :did LIMIT 1');
$stmt->execute([':did' => $disputeId]);
$dispute = $stmt->fetch();

if (!$dispute) {
    deny_access('Dispute not found.', 404);
}

$ctx = authorize_access([
    'roles' => ['admin'],
    'project_id' => (int) $dispute['project_id'],
    'current_state' => $dispute['status'],
    'allowed_states' => ['OPEN', 'UNDER_REVIEW'],
]);
$user = $ctx['user'];

$returnUrl = public_url('disputes/view.php?id=' . $disputeId);

if (!in_array($decision, ['FULL_PAYOUT', 'FULL_REFUND', 'PARTIAL_SPLIT'], true)) {
    flash('error', 'Invalid settlement decision.');
    redirect($returnUrl);
}
if (mb_strlen($remarks) < 5 || mb_strlen($remarks) > 3000) {
    flash('error', 'Arbitration remarks must be between 5 and 3000 characters.');
    redirect($returnUrl);
}

try {
    $disputedPaise = to_paise((string) $dispute['disputed_amount']);
    if ($decision === 'FULL_PAYOUT') {
        $freelancerPaise = $disputedPaise;
        $clientPaise = 0;
    } elseif ($decision === 'FULL_REFUND') {
        $freelancerPaise = 0;
        $clientPaise = $disputedPaise;
    } else {
        $freelancerPaise = to_paise($rawFlAmount);
        $clientPaise = to_paise($rawClAmount);
    }

    if ($idempotencyKey === '') {
        $idempotencyKey = 'srv-' . bin2hex(random_bytes(12));
    }

    $result = resolveDisputeSplit(
        $pdo,
        $user['id'],
        $disputeId,
        $decision,
        $freelancerPaise,
        $clientPaise,
        $remarks,
        $idempotencyKey
    );

    if ($result['replayed']) {
        flash('info', 'Dispute settlement already executed (idempotent replay: ' . $result['transaction']['reference'] . ').');
    } else {
        flash(
            'success',
            sprintf(
                'Dispute #%d resolved (%s): Freelancer %s, Client %s (%s).',
                $disputeId,
                $decision,
                format_inr($freelancerPaise, true),
                format_inr($clientPaise, true),
                $result['transaction']['reference']
            )
        );
    }
} catch (Throwable $e) {
    flash('error', $e->getMessage());
}

redirect($returnUrl);
