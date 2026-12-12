<?php
declare(strict_types=1);

require_once dirname(__DIR__, 2) . '/includes/core.php';

require_post();
verify_csrf();

if (current_user() !== null) {
    deny_access('Sign out of your current account before logging into another account.', 403);
}

$name = trim((string) ($_POST['name'] ?? ''));
$email = strtolower(trim((string) ($_POST['email'] ?? '')));
$role = trim((string) ($_POST['role'] ?? ''));
$password = (string) ($_POST['password'] ?? '');

if (mb_strlen($name) < 2 || mb_strlen($name) > 120) {
    flash('error', 'Name must be between 2 and 120 characters.');
    redirect(public_url('register.php'));
}

if (!filter_var($email, FILTER_VALIDATE_EMAIL) || mb_strlen($email) > 190) {
    flash('error', 'Please provide a valid email address.');
    redirect(public_url('register.php'));
}

if (!in_array($role, ['client', 'freelancer'], true)) {
    deny_access('Self-registration is restricted to client or freelancer roles.', 403);
}

if (strlen($password) < 8) {
    flash('error', 'Password must be at least 8 characters long.');
    redirect(public_url('register.php'));
}

$pdo = db();
$existsStmt = $pdo->prepare('SELECT id FROM users WHERE email = :email LIMIT 1');
$existsStmt->execute([':email' => $email]);
if ($existsStmt->fetch()) {
    flash('error', 'An account with this email already exists.');
    redirect(public_url('register.php'));
}

$passwordHash = password_hash($password, PASSWORD_DEFAULT);
$now = utc_now();

$pdo->beginTransaction();
try {
    $insertUser = $pdo->prepare(
        'INSERT INTO users (name, email, password_hash, role, created_at)
         VALUES (:name, :email, :password_hash, :role, :created_at)'
    );
    $insertUser->execute([
        ':name' => $name,
        ':email' => $email,
        ':password_hash' => $passwordHash,
        ':role' => $role,
        ':created_at' => $now,
    ]);
    $userId = (int) $pdo->lastInsertId();

    $insertWallet = $pdo->prepare(
        'INSERT INTO wallets (user_id, available_balance, updated_at)
         VALUES (:user_id, 0.00, :updated_at)'
    );
    $insertWallet->execute([
        ':user_id' => $userId,
        ':updated_at' => $now,
    ]);

    log_audit($userId, 'AUTH_REGISTER', 'user', $userId, ['role' => $role, 'email' => $email]);
    $pdo->commit();
} catch (Throwable $e) {
    if ($pdo->inTransaction()) {
        $pdo->rollBack();
    }
    flash('error', 'Unable to complete registration. Please try again.');
    redirect(public_url('register.php'));
}

login_user(['id' => $userId, 'role' => $role]);
flash('success', 'Welcome to HUNARR, ' . $name . '. Your simulated wallet is initialized at ₹0.00.');
redirect(public_url('dashboard/index.php'));
