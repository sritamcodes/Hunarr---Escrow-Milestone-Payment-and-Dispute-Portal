<?php
declare(strict_types=1);

require_once dirname(__DIR__) . '/includes/core.php';

$type = trim((string) ($_GET['type'] ?? ''));
$attachmentId = (int) ($_GET['id'] ?? 0);

if (!in_array($type, ['submission', 'dispute'], true) || $attachmentId <= 0) {
    deny_access('Invalid attachment download request.', 400);
}

$pdo = db();

if ($type === 'submission') {
    $stmt = $pdo->prepare(
        'SELECT sa.id, sa.original_name, sa.stored_name, sa.mime_type, sa.size_bytes, m.project_id
         FROM submission_attachments sa
         INNER JOIN milestone_submissions ms ON ms.id = sa.submission_id
         INNER JOIN milestones m ON m.id = ms.milestone_id
         WHERE sa.id = :id
         LIMIT 1'
    );
} else {
    $stmt = $pdo->prepare(
        'SELECT da.id, da.original_name, da.stored_name, da.mime_type, da.size_bytes, d.project_id
         FROM dispute_attachments da
         INNER JOIN disputes d ON d.id = da.dispute_id
         WHERE da.id = :id
         LIMIT 1'
    );
}

$stmt->execute([':id' => $attachmentId]);
$attachment = $stmt->fetch();

if (!$attachment) {
    deny_access('Attachment not found.', 404);
}

$ctx = authorize_access([
    'roles' => ['client', 'freelancer', 'admin'],
    'project_id' => (int) $attachment['project_id'],
]);
$user = $ctx['user'];

$storageRoot = realpath(STORAGE_PRIVATE_DIR);
$relativeStored = str_replace(['\\', '..'], ['/', ''], ltrim((string) $attachment['stored_name'], '/'));
$candidatePath = STORAGE_PRIVATE_DIR . DIRECTORY_SEPARATOR . str_replace('/', DIRECTORY_SEPARATOR, $relativeStored);
$realFile = realpath($candidatePath);

if ($storageRoot === false || $realFile === false || !str_starts_with($realFile, $storageRoot . DIRECTORY_SEPARATOR) || !is_file($realFile)) {
    deny_access('Stored attachment file is unavailable.', 404);
}

log_audit($user['id'], 'ATTACHMENT_DOWNLOADED', $type . '_attachment', $attachmentId, [
    'project_id' => (int) $attachment['project_id'],
    'original_name' => $attachment['original_name'],
]);

$safeName = str_replace(['"', '\\', "\r", "\n"], '_', (string) $attachment['original_name']);
$mime = (string) ($attachment['mime_type'] ?: 'application/octet-stream');

header('X-Content-Type-Options: nosniff');
header('Content-Type: ' . $mime);
header('Content-Disposition: attachment; filename="' . $safeName . '"');
header('Content-Length: ' . (string) filesize($realFile));
header('Cache-Control: private, no-store, max-age=0');

readfile($realFile);
exit;
