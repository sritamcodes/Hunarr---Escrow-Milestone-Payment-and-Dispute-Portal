<?php
declare(strict_types=1);

require_once dirname(__DIR__, 2) . '/includes/core.php';

require_post();
verify_csrf();

if (current_user() !== null) {
    deny_access('Sign out of your current account before logging into another account.', 403);
}

$email = strtolower(trim((string) ($_POST['email'] ?? '')));
$password = (string) ($_POST['password'] ?? '');

if ($email === '' || $password === '') {
    flash('error', 'Email and password are required.');
    redirect(public_url('login.php'));
}

$stmt = db()->prepare('SELECT id, name, email, password_hash, role FROM users WHERE email = :email LIMIT 1');
$stmt->execute([':email' => $email]);
$user = $stmt->fetch();

if (!$user || !password_verify($password, $user['password_hash'])) {
    flash('error', 'Invalid email or password.');
    redirect(public_url('login.php'));
}

login_user($user);
log_audit((int) $user['id'], 'AUTH_LOGIN', 'user', (int) $user['id'], ['role' => $user['role']]);
flash('success', 'Signed in as ' . $user['name'] . '.');
redirect(public_url('dashboard/index.php'));
