<?php
declare(strict_types=1);

require_once dirname(__DIR__) . '/config/app.php';
require_once dirname(__DIR__) . '/config/database.php';

date_default_timezone_set(APP_TIMEZONE);

if (session_status() === PHP_SESSION_NONE) {
    session_name('HUNARR_SESS');
    session_set_cookie_params([
        'lifetime' => 0,
        'path' => '/',
        'httponly' => true,
        'samesite' => 'Lax',
        'secure' => (!empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off'),
    ]);
    session_start();
}

function db(): PDO
{
    static $pdo = null;
    if ($pdo instanceof PDO) {
        return $pdo;
    }

    $dsn = sprintf(
        'mysql:host=%s;port=%d;dbname=%s;charset=%s',
        DB_HOST,
        DB_PORT,
        DB_NAME,
        DB_CHARSET
    );

    $pdo = new PDO($dsn, DB_USER, DB_PASS, [
        PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
        PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
        PDO::ATTR_EMULATE_PREPARES => false,
    ]);
    $pdo->exec("SET time_zone = '+00:00'");

    return $pdo;
}

function public_url(string $path = ''): string
{
    $clean = ltrim($path, '/');
    return $clean === '' ? PUBLIC_URL : PUBLIC_URL . '/' . $clean;
}

function action_url(string $path): string
{
    return ACTIONS_URL . '/' . ltrim($path, '/');
}

function asset_url(string $path): string
{
    return PUBLIC_URL . '/assets/' . ltrim($path, '/');
}

function redirect(string $url): never
{
    header('Location: ' . $url);
    exit;
}

function e(?string $value): string
{
    return htmlspecialchars($value ?? '', ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
}

function utc_now(): string
{
    return gmdate('Y-m-d H:i:s');
}

function format_utc(?string $datetime): string
{
    if ($datetime === null || trim($datetime) === '') {
        return '—';
    }
    $ts = strtotime($datetime . ' UTC');
    if ($ts === false) {
        return e($datetime);
    }
    return gmdate('Y-m-d H:i', $ts) . ' UTC';
}

function to_paise(string|int|float $amount): int
{
    $raw = trim((string) $amount);
    if ($raw === '' || !preg_match('/^\d+(?:\.(\d{1,2}))?$/', $raw, $m)) {
        throw new InvalidArgumentException('Invalid monetary amount.');
    }

    $parts = explode('.', $raw, 2);
    $rupees = (int) $parts[0];
    $frac = isset($parts[1]) ? str_pad($parts[1], 2, '0', STR_PAD_RIGHT) : '00';

    return ($rupees * 100) + (int) $frac;
}

function paise_to_decimal(int $paise): string
{
    $negative = $paise < 0;
    $abs = abs($paise);
    $rupees = intdiv($abs, 100);
    $rem = $abs % 100;
    return ($negative ? '-' : '') . sprintf('%d.%02d', $rupees, $rem);
}

function format_inr_grouping(int $rupees): string
{
    $str = (string) $rupees;
    $len = strlen($str);
    if ($len <= 3) {
        return $str;
    }
    $lastThree = substr($str, -3);
    $rest = substr($str, 0, -3);
    $rest = preg_replace('/\B(?=(\d{2})+(?!\d))/', ',', $rest);
    return $rest . ',' . $lastThree;
}

function format_inr(string|int|float $amount, bool $isPaise = false): string
{
    $paise = $isPaise ? (int) $amount : to_paise($amount);
    $negative = $paise < 0;
    $abs = abs($paise);
    $rupees = intdiv($abs, 100);
    $rem = $abs % 100;
    return ($negative ? '-₹' : '₹') . format_inr_grouping($rupees) . sprintf('.%02d', $rem);
}

function csrf_token(): string
{
    if (empty($_SESSION['csrf_token']) || !is_string($_SESSION['csrf_token'])) {
        $_SESSION['csrf_token'] = bin2hex(random_bytes(32));
    }
    return $_SESSION['csrf_token'];
}

function csrf_field(): string
{
    return '<input type="hidden" name="csrf_token" value="' . e(csrf_token()) . '">';
}

function verify_csrf(): void
{
    $submitted = $_POST['csrf_token'] ?? '';
    $sessionToken = $_SESSION['csrf_token'] ?? '';
    if (!is_string($submitted) || !is_string($sessionToken) || $sessionToken === '' || !hash_equals($sessionToken, $submitted)) {
        deny_access('Invalid or expired CSRF token.', 403);
    }
}

function require_post(): void
{
    if (($_SERVER['REQUEST_METHOD'] ?? 'GET') !== 'POST') {
        deny_access('POST request required.', 403);
    }
}

function flash(string $type, string $message): void
{
    $_SESSION['flashes'][] = ['type' => $type, 'message' => $message];
}

function consume_flashes(): array
{
    $flashes = $_SESSION['flashes'] ?? [];
    unset($_SESSION['flashes']);
    return is_array($flashes) ? $flashes : [];
}

function current_user(bool $refresh = false): ?array
{
    static $cached = null;
    if (!$refresh && $cached !== null) {
        return $cached ?: null;
    }

    $userId = $_SESSION['user_id'] ?? null;
    if (!is_int($userId) && !ctype_digit((string) $userId)) {
        $cached = false;
        return null;
    }

    $stmt = db()->prepare(
        'SELECT u.id, u.name, u.email, u.role, u.created_at,
                COALESCE(w.id, 0) AS wallet_id,
                COALESCE(w.available_balance, 0.00) AS available_balance
         FROM users u
         LEFT JOIN wallets w ON w.user_id = u.id
         WHERE u.id = :id
         LIMIT 1'
    );
    $stmt->execute([':id' => (int) $userId]);
    $row = $stmt->fetch();

    if (!$row) {
        unset($_SESSION['user_id']);
        $cached = false;
        return null;
    }

    $row['id'] = (int) $row['id'];
    $row['wallet_id'] = (int) $row['wallet_id'];
    $cached = $row;
    return $row;
}

function login_user(array $user): void
{
    session_regenerate_id(true);
    $_SESSION['user_id'] = (int) $user['id'];
    unset($_SESSION['csrf_token']);
    csrf_token();
}

function logout_user(): void
{
    $_SESSION = [];
    if (ini_get('session.use_cookies')) {
        $params = session_get_cookie_params();
        setcookie(
            session_name(),
            '',
            time() - 42000,
            $params['path'],
            $params['domain'],
            $params['secure'],
            $params['httponly']
        );
    }
    session_destroy();
}

function deny_access(string $reason = 'Access denied.', int $statusCode = 403): never
{
    http_response_code($statusCode);
    $accept = $_SERVER['HTTP_ACCEPT'] ?? '';
    if (str_contains($accept, 'application/json')) {
        header('Content-Type: application/json; charset=utf-8');
        echo json_encode(['error' => $reason, 'code' => $statusCode], JSON_UNESCAPED_SLASHES);
        exit;
    }
    ?>
    <!DOCTYPE html>
    <html lang="en">
    <head>
        <meta charset="UTF-8">
        <meta name="viewport" content="width=device-width, initial-scale=1.0">
        <title><?= $statusCode ?> — <?= e(APP_NAME) ?></title>
        <link rel="stylesheet" href="<?= e(asset_url('css/style.css')) ?>">
    </head>
    <body data-portal="admin">
        <div class="sim-banner">SIMULATED PAYMENT GATEWAY &amp; ESCROW LEDGER — Hackathon prototype. No real bank funds are debited or transferred.</div>
        <main class="container" style="padding-top: 3rem; max-width: 640px;">
            <section class="card">
                <div class="card-header">
                    <span class="status-badge status-disputed"><?= render_svg_icon('shield') ?> HTTP <?= $statusCode ?></span>
                </div>
                <h1 style="margin: 0.75rem 0 0.5rem;">Authorization Guard Blocked Request</h1>
                <p class="text-muted"><?= e($reason) ?></p>
                <div class="btn-row" style="margin-top: 1.5rem;">
                    <a href="<?= e(public_url('dashboard/index.php')) ?>" class="btn btn-primary">Return to Dashboard</a>
                    <a href="<?= e(public_url('login.php')) ?>" class="btn btn-secondary">Sign In</a>
                </div>
            </section>
        </main>
    </body>
    </html>
    <?php
    exit;
}

function require_login_page(): array
{
    $user = current_user();
    if (!$user) {
        flash('error', 'Please sign in to access your HUNARR portal.');
        redirect(public_url('login.php'));
    }
    return $user;
}

/**
 * 5-Point Authorization Guard:
 * 1. Authenticated user exists
 * 2. Exact DB role match
 * 3. Project membership (when project_id supplied)
 * 4. Resource ownership (when owner_id supplied)
 * 5. Valid state (when current_state + allowed_states supplied)
 */
function authorize_access(array $opts = []): array
{
    // 1. Authenticated
    $user = current_user();
    if (!$user) {
        deny_access('Authentication required.', 403);
    }

    // 2. Exact DB role
    if (!empty($opts['roles'])) {
        $allowedRoles = (array) $opts['roles'];
        if (!in_array($user['role'], $allowedRoles, true)) {
            deny_access('Your account role is not authorized for this action.', 403);
        }
    }

    // 3. Project membership
    $project = null;
    if (isset($opts['project_id'])) {
        $projectId = (int) $opts['project_id'];
        $stmt = db()->prepare('SELECT * FROM projects WHERE id = :id LIMIT 1');
        $stmt->execute([':id' => $projectId]);
        $project = $stmt->fetch();

        if (!$project) {
            deny_access('Target project does not exist.', 403);
        }

        $isMember = ($user['role'] === 'admin')
            || ((int) $project['client_id'] === $user['id'])
            || ($project['freelancer_id'] !== null && (int) $project['freelancer_id'] === $user['id']);

        if (!$isMember && !empty($opts['allow_invited']) && $user['role'] === 'freelancer') {
            $invStmt = db()->prepare(
                'SELECT id FROM project_invitations WHERE project_id = :pid AND freelancer_id = :fid LIMIT 1'
            );
            $invStmt->execute([':pid' => $projectId, ':fid' => $user['id']]);
            $isMember = (bool) $invStmt->fetch();
        }

        if (!$isMember) {
            deny_access('You are not a member of this project.', 403);
        }
    }

    // 4. Resource ownership
    if (array_key_exists('owner_id', $opts)) {
        $ownerId = $opts['owner_id'];
        if ($user['role'] !== 'admin' && ((int) $ownerId !== $user['id'])) {
            deny_access('Resource ownership verification failed.', 403);
        }
    }

    // 5. Valid state
    if (isset($opts['current_state'], $opts['allowed_states'])) {
        $allowedStates = (array) $opts['allowed_states'];
        if (!in_array($opts['current_state'], $allowedStates, true)) {
            deny_access('Action not permitted in current state (' . $opts['current_state'] . ').', 403);
        }
    }

    return ['user' => $user, 'project' => $project];
}

function log_audit(?int $actorId, string $action, string $entityType, int $entityId, array $metadata = []): void
{
    $stmt = db()->prepare(
        'INSERT INTO audit_logs (actor_id, action, entity_type, entity_id, metadata_json, created_at)
         VALUES (:actor_id, :action, :entity_type, :entity_id, :metadata_json, :created_at)'
    );
    $stmt->execute([
        ':actor_id' => $actorId,
        ':action' => $action,
        ':entity_type' => $entityType,
        ':entity_id' => $entityId,
        ':metadata_json' => json_encode($metadata, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES) ?: '{}',
        ':created_at' => utc_now(),
    ]);
}

function notify_user(int $userId, string $title, string $body, string $link = ''): void
{
    $stmt = db()->prepare(
        'INSERT INTO notifications (user_id, title, body, link, is_read, created_at)
         VALUES (:user_id, :title, :body, :link, 0, :created_at)'
    );
    $stmt->execute([
        ':user_id' => $userId,
        ':title' => $title,
        ':body' => $body,
        ':link' => $link,
        ':created_at' => utc_now(),
    ]);
}

function unread_notification_count(int $userId): int
{
    $stmt = db()->prepare('SELECT COUNT(*) FROM notifications WHERE user_id = :uid AND is_read = 0');
    $stmt->execute([':uid' => $userId]);
    return (int) $stmt->fetchColumn();
}

function render_svg_icon(string $name, int $size = 15): string
{
    $s = $size;
    $paths = [
        'lock' => '<rect x="3" y="11" width="18" height="11" rx="2"/><path d="M7 11V7a5 5 0 0 1 10 0v4"/>',
        'check' => '<polyline points="20 6 9 17 4 12"/>',
        'clock' => '<circle cx="12" cy="12" r="9"/><polyline points="12 7 12 12 15 14"/>',
        'upload' => '<path d="M21 15v4a2 2 0 0 1-2 2H5a2 2 0 0 1-2-2v-4"/><polyline points="17 8 12 3 7 8"/><line x1="12" y1="3" x2="12" y2="15"/>',
        'eye' => '<path d="M1 12s4-8 11-8 11 8 11 8-4 8-11 8-11-8-11-8z"/><circle cx="12" cy="12" r="3"/>',
        'alert' => '<path d="M10.29 3.86 1.82 18a2 2 0 0 0 1.71 3h16.94a2 2 0 0 0 1.71-3L13.71 3.86a2 2 0 0 0-3.42 0z"/><line x1="12" y1="9" x2="12" y2="13"/><line x1="12" y1="17" x2="12.01" y2="17"/>',
        'refresh' => '<polyline points="23 4 23 10 17 10"/><path d="M20.49 15a9 9 0 1 1-2.12-9.36L23 10"/>',
        'shield' => '<path d="M12 22s8-4 8-10V5l-8-3-8 3v7c0 6 8 10 8 10z"/>',
        'wallet' => '<rect x="2" y="5" width="20" height="14" rx="2"/><path d="M16 12h4"/>',
        'plus' => '<line x1="12" y1="5" x2="12" y2="19"/><line x1="5" y1="12" x2="19" y2="12"/>',
        'arrow-right' => '<line x1="5" y1="12" x2="19" y2="12"/><polyline points="12 5 19 12 12 19"/>',
        'file' => '<path d="M14 2H6a2 2 0 0 0-2 2v16a2 2 0 0 0 2 2h12a2 2 0 0 0 2-2V8z"/><polyline points="14 2 14 8 20 8"/>',
        'scale' => '<line x1="12" y1="3" x2="12" y2="21"/><path d="M5 7h14"/><path d="m5 7-3 7h6l-3-7z"/><path d="m19 7-3 7h6l-3-7z"/>',
        'logout' => '<path d="M9 21H5a2 2 0 0 1-2-2V5a2 2 0 0 1 2-2h4"/><polyline points="16 17 21 12 16 7"/><line x1="21" y1="12" x2="9" y2="12"/>',
        'user' => '<path d="M20 21v-2a4 4 0 0 0-4-4H8a4 4 0 0 0-4 4v2"/><circle cx="12" cy="7" r="4"/>',
    ];
    $d = $paths[$name] ?? $paths['clock'];

    return sprintf(
        '<svg width="%d" height="%d" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true">%s</svg>',
        $s,
        $s,
        $d
    );
}

function status_meta(string $status): array
{
    $map = [
        'DRAFT' => ['label' => 'Draft', 'class' => 'status-pending', 'icon' => 'file'],
        'INVITED' => ['label' => 'Invited', 'class' => 'status-review', 'icon' => 'clock'],
        'ACTIVE' => ['label' => 'Active', 'class' => 'status-funded', 'icon' => 'check'],
        'COMPLETED' => ['label' => 'Completed', 'class' => 'status-paid', 'icon' => 'check'],
        'CANCELLED' => ['label' => 'Cancelled', 'class' => 'status-disputed', 'icon' => 'alert'],
        'PENDING' => ['label' => 'Pending Lock', 'class' => 'status-pending', 'icon' => 'clock'],
        'FUNDED' => ['label' => 'Escrow Locked', 'class' => 'status-funded', 'icon' => 'lock'],
        'IN_PROGRESS' => ['label' => 'In Progress', 'class' => 'status-progress', 'icon' => 'refresh'],
        'SUBMITTED' => ['label' => 'Submitted', 'class' => 'status-review', 'icon' => 'upload'],
        'UNDER_REVIEW' => ['label' => 'Under Review', 'class' => 'status-review', 'icon' => 'eye'],
        'REVISION_REQUESTED' => ['label' => 'Revision Req', 'class' => 'status-revision', 'icon' => 'refresh'],
        'APPROVED' => ['label' => 'Approved', 'class' => 'status-approved', 'icon' => 'check'],
        'PAID' => ['label' => 'Paid', 'class' => 'status-paid', 'icon' => 'check'],
        'DISPUTED' => ['label' => 'Disputed', 'class' => 'status-disputed', 'icon' => 'alert'],
        'RESOLVED' => ['label' => 'Resolved', 'class' => 'status-paid', 'icon' => 'scale'],
        'ACCEPTED' => ['label' => 'Accepted', 'class' => 'status-paid', 'icon' => 'check'],
        'DECLINED' => ['label' => 'Declined', 'class' => 'status-disputed', 'icon' => 'alert'],
        'OPEN' => ['label' => 'Open', 'class' => 'status-disputed', 'icon' => 'alert'],
        'CLOSED' => ['label' => 'Closed', 'class' => 'status-pending', 'icon' => 'check'],
    ];

    return $map[$status] ?? ['label' => $status, 'class' => 'status-pending', 'icon' => 'clock'];
}

function render_status_badge(string $status): string
{
    $meta = status_meta($status);
    return sprintf(
        '<span class="status-badge %s">%s<span>%s</span></span>',
        e($meta['class']),
        render_svg_icon($meta['icon'], 13),
        e($meta['label'])
    );
}
