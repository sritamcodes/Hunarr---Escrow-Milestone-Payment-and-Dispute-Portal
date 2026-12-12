<?php
declare(strict_types=1);

require_once dirname(__DIR__, 2) . '/includes/ledger.php';
require_once dirname(__DIR__, 2) . '/includes/workflow.php';

require_post();
verify_csrf();

$ctx = authorize_access(['roles' => ['freelancer']]);
$user = $ctx['user'];

$rawAmount = trim((string) ($_POST['amount'] ?? ''));
$payoutMethod = strtoupper(trim((string) ($_POST['payout_method'] ?? 'UPI')));
$destination = trim((string) ($_POST['destination'] ?? ''));
$idempotencyKey = trim((string) ($_POST['idempotency_key'] ?? ''));
$returnUrl = safe_return_url($_POST['return_to'] ?? null, public_url('dashboard/index.php'));

if ($idempotencyKey === '') {
    $idempotencyKey = 'wd-' . bin2hex(random_bytes(12));
}

try {
    $amountPaise = to_paise($rawAmount);
    if ($amountPaise < 100 || $amountPaise > 50000000) {
        throw new InvalidArgumentException('Withdrawal amount must be between ₹1.00 and ₹5,00,000.00.');
    }

    $result = withdrawWallet(db(), $user['id'], $amountPaise, $idempotencyKey, $payoutMethod, $destination);
    if ($result['replayed']) {
        flash('info', 'Payout already settled (idempotent replay). Reference: ' . $result['transaction']['reference']);
    } else {
        flash(
            'success',
            sprintf(
                'Payout settled: %s sent via %s to %s (Ref: %s).',
                format_inr($amountPaise, true),
                $payoutMethod,
                $destination,
                $result['transaction']['reference']
            )
        );
    }
} catch (Throwable $e) {
    flash('error', $e->getMessage());
}

redirect($returnUrl);
