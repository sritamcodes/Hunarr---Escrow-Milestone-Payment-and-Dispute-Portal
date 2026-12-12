<?php
declare(strict_types=1);

require_once dirname(__DIR__, 2) . '/includes/core.php';

require_post();
verify_csrf();

$user = current_user();
if ($user) {
    log_audit((int) $user['id'], 'AUTH_LOGOUT', 'user', (int) $user['id'], ['role' => $user['role']]);
}

logout_user();
session_start();
flash('info', 'You have been signed out.');
redirect(public_url('login.php'));
