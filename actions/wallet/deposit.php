<?php
declare(strict_types=1);

require_once dirname(__DIR__, 2) . '/includes/ledger.php';
require_once dirname(__DIR__, 2) . '/includes/workflow.php';

require_post();
verify_csrf();

$ctx = authorize_access(['roles' => ['client']]);
$user = $ctx['user'];

$rawAmount = trim((string) ($_POST['amount'] ?? ''));
$method = strtoupper(trim((string) ($_POST['gateway_method'] ?? 'UPI')));
$instrument = trim((string) ($_POST['gateway_instrument'] ?? ''));
$idempotencyKey = trim((string) ($_POST['idempotency_key'] ?? ''));
$returnUrl = safe_return_url($_POST['return_to'] ?? null, public_url('dashboard/index.php'));

if ($idempotencyKey === '') {
    $idempotencyKey = 'gw-' . bin2hex(random_bytes(12));
}

try {
    $amountPaise = to_paise($rawAmount);
    if ($amountPaise < 10000 || $amountPaise > 50000000) {
        throw new InvalidArgumentException('Gateway deposit amount must be between ₹100.00 and ₹5,00,000.00.');
    }

    $result = depositWallet(db(), $user['id'], $amountPaise, $idempotencyKey, $method, $instrument);
    if ($result['replayed']) {
        flash('info', 'Gateway deposit already settled (idempotent replay). UTR: ' . $result['transaction']['reference']);
    } else {
        flash(
            'success',
            sprintf(
                'Gateway deposit confirmed: %s credited via %s (UTR: %s).',
                format_inr($amountPaise, true),
                $method,
                $result['transaction']['reference']
            )
        );
    }
} catch (Throwable $e) {
    flash('error', $e->getMessage());
}

redirect($returnUrl);
