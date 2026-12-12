<?php
declare(strict_types=1);

require_once dirname(__DIR__, 2) . '/includes/workflow.php';

require_post();
verify_csrf();

$ctx = authorize_access(['roles' => ['client', 'freelancer', 'admin']]);
$user = $ctx['user'];

$notificationId = (int) ($_POST['notification_id'] ?? 0);
$markAll = !empty($_POST['mark_all']);
$returnUrl = safe_return_url($_POST['return_to'] ?? null, public_url('dashboard/index.php'));

$pdo = db();
if ($markAll) {
    $stmt = $pdo->prepare('UPDATE notifications SET is_read = 1 WHERE user_id = :uid AND is_read = 0');
    $stmt->execute([':uid' => $user['id']]);
    flash('info', 'All notifications marked as read.');
} elseif ($notificationId > 0) {
    $check = $pdo->prepare('SELECT user_id FROM notifications WHERE id = :id LIMIT 1');
    $check->execute([':id' => $notificationId]);
    $ownerId = $check->fetchColumn();
    if ($ownerId === false) {
        deny_access('Notification not found.', 404);
    }
    authorize_access(['roles' => ['client', 'freelancer', 'admin'], 'owner_id' => (int) $ownerId]);

    $upd = $pdo->prepare('UPDATE notifications SET is_read = 1 WHERE id = :id AND user_id = :uid');
    $upd->execute([':id' => $notificationId, ':uid' => $user['id']]);
}

redirect($returnUrl);
