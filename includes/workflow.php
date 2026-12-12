<?php
declare(strict_types=1);

require_once __DIR__ . '/core.php';

const MILESTONE_TRANSITIONS = [
    'PENDING' => ['FUNDED'],
    'FUNDED' => ['IN_PROGRESS', 'DISPUTED'],
    'IN_PROGRESS' => ['SUBMITTED', 'DISPUTED'],
    'SUBMITTED' => ['UNDER_REVIEW', 'REVISION_REQUESTED', 'APPROVED', 'PAID', 'DISPUTED'],
    'UNDER_REVIEW' => ['REVISION_REQUESTED', 'APPROVED', 'PAID', 'DISPUTED'],
    'REVISION_REQUESTED' => ['SUBMITTED', 'DISPUTED'],
    'APPROVED' => ['PAID', 'DISPUTED'],
    'PAID' => [],
    'DISPUTED' => ['RESOLVED'],
    'RESOLVED' => [],
];

const UPLOAD_EXT_MIMES = [
    'pdf' => ['application/pdf'],
    'png' => ['image/png'],
    'jpg' => ['image/jpeg'],
    'jpeg' => ['image/jpeg'],
    'zip' => ['application/zip', 'application/x-zip-compressed', 'multipart/x-zip'],
    'txt' => ['text/plain', 'text/x-plain'],
    'md' => ['text/plain', 'text/markdown', 'text/x-markdown'],
    'csv' => ['text/csv', 'text/plain', 'application/csv', 'application/vnd.ms-excel'],
];

function can_transition_milestone(string $from, string $to): bool
{
    return isset(MILESTONE_TRANSITIONS[$from]) && in_array($to, MILESTONE_TRANSITIONS[$from], true);
}

function assert_milestone_transition(string $from, string $to): void
{
    if (!can_transition_milestone($from, $to)) {
        deny_access(sprintf('Illegal milestone state transition: %s -> %s.', $from, $to), 400);
    }
}

/**
 * Normalize single or multi-file $_FILES entry into uniform list of uploaded items.
 *
 * @return array<int, array{name:string,type:string,tmp_name:string,error:int,size:int}>
 */
function normalize_uploaded_files(?array $input): array
{
    if ($input === null || !isset($input['name'])) {
        return [];
    }

    if (!is_array($input['name'])) {
        if ((int) $input['error'] === UPLOAD_ERR_NO_FILE) {
            return [];
        }
        return [$input];
    }

    $normalized = [];
    $count = count($input['name']);
    for ($i = 0; $i < $count; $i++) {
        $err = (int) ($input['error'][$i] ?? UPLOAD_ERR_NO_FILE);
        if ($err === UPLOAD_ERR_NO_FILE) {
            continue;
        }
        $normalized[] = [
            'name' => (string) ($input['name'][$i] ?? ''),
            'type' => (string) ($input['type'][$i] ?? ''),
            'tmp_name' => (string) ($input['tmp_name'][$i] ?? ''),
            'error' => $err,
            'size' => (int) ($input['size'][$i] ?? 0),
        ];
    }
    return $normalized;
}

/**
 * Validate and store an uploaded file inside storage/private/<subdir>/.
 *
 * @return array{original_name:string,stored_name:string,mime_type:string,size_bytes:int,disk_path:string}
 */
function store_private_upload(array $file, string $subdir = 'submissions'): array
{
    if (!in_array($subdir, ['submissions', 'disputes'], true)) {
        throw new InvalidArgumentException('Invalid storage subdirectory.');
    }

    if ((int) ($file['error'] ?? UPLOAD_ERR_NO_FILE) !== UPLOAD_ERR_OK) {
        throw new RuntimeException('File upload failed with error code ' . (int) ($file['error'] ?? -1) . '.');
    }

    $tmpName = (string) ($file['tmp_name'] ?? '');
    if ($tmpName === '' || !is_uploaded_file($tmpName)) {
        throw new RuntimeException('Invalid uploaded file source.');
    }

    $size = (int) ($file['size'] ?? 0);
    if ($size <= 0 || $size > MAX_UPLOAD_BYTES) {
        throw new RuntimeException('Uploaded file must be between 1 byte and 10 MB.');
    }

    $rawName = basename((string) ($file['name'] ?? 'file'));
    $cleanName = preg_replace('/[^\w.\- ]+/', '_', $rawName) ?: 'attachment';
    $cleanName = mb_substr($cleanName, 0, 250);
    $ext = strtolower(pathinfo($cleanName, PATHINFO_EXTENSION));

    if ($ext === '' || !isset(UPLOAD_EXT_MIMES[$ext])) {
        throw new RuntimeException('Unsupported file extension: .' . $ext . '. Allowed: pdf, png, jpg, jpeg, zip, txt, md, csv.');
    }

    $finfo = finfo_open(FILEINFO_MIME_TYPE);
    $detectedMime = $finfo ? (string) finfo_file($finfo, $tmpName) : '';
    if ($finfo) {
        finfo_close($finfo);
    }

    if ($detectedMime === '' || !in_array($detectedMime, UPLOAD_EXT_MIMES[$ext], true)) {
        throw new RuntimeException(
            sprintf('File MIME type (%s) does not match .%s extension.', $detectedMime ?: 'unknown', $ext)
        );
    }

    $targetDir = STORAGE_PRIVATE_DIR . DIRECTORY_SEPARATOR . $subdir;
    if (!is_dir($targetDir) && !mkdir($targetDir, 0750, true) && !is_dir($targetDir)) {
        throw new RuntimeException('Unable to initialize private upload directory.');
    }

    $randomFile = bin2hex(random_bytes(16)) . '.' . $ext;
    $diskPath = $targetDir . DIRECTORY_SEPARATOR . $randomFile;

    if (!move_uploaded_file($tmpName, $diskPath)) {
        throw new RuntimeException('Unable to move uploaded file into private storage.');
    }

    return [
        'original_name' => $cleanName,
        'stored_name' => $subdir . '/' . $randomFile,
        'mime_type' => $detectedMime,
        'size_bytes' => $size,
        'disk_path' => $diskPath,
    ];
}

/**
 * Store a batch of uploaded files; deletes all stored files in batch if any validation fails.
 *
 * @return array<int, array{original_name:string,stored_name:string,mime_type:string,size_bytes:int,disk_path:string}>
 */
function store_private_upload_batch(?array $filesInput, string $subdir = 'submissions'): array
{
    $items = normalize_uploaded_files($filesInput);
    $stored = [];
    try {
        foreach ($items as $item) {
            $stored[] = store_private_upload($item, $subdir);
        }
        return $stored;
    } catch (Throwable $e) {
        cleanup_stored_files($stored);
        throw $e;
    }
}

function cleanup_stored_files(array $storedFiles): void
{
    foreach ($storedFiles as $item) {
        if (!empty($item['disk_path']) && is_file($item['disk_path'])) {
            @unlink($item['disk_path']);
        }
    }
}

function safe_return_url(?string $candidate, string $fallback): string
{
    $candidate = trim((string) $candidate);
    if ($candidate === '' || str_contains($candidate, "\n") || str_contains($candidate, "\r")) {
        return $fallback;
    }
    if (preg_match('/^(?:https?:)?\/\//i', $candidate)) {
        return $fallback;
    }
    if (str_starts_with($candidate, APP_BASE_URL . '/public/') || str_starts_with($candidate, '/public/')) {
        return str_starts_with($candidate, '/public/') ? APP_BASE_URL . $candidate : $candidate;
    }
    return $fallback;
}
