<?php
declare(strict_types=1);

require_once __DIR__ . '/core.php';

function render_header(string $title, ?string $portalOverride = null): void
{
    $user = current_user();
    $portal = $portalOverride ?? ($user['role'] ?? 'client');
    if (!in_array($portal, ['client', 'freelancer', 'admin'], true)) {
        $portal = 'client';
    }

    $unreadCount = $user ? unread_notification_count((int) $user['id']) : 0;
    $headerNotifs = [];
    if ($user) {
        $nStmt = db()->prepare(
            'SELECT id, title, body, link, is_read, created_at
             FROM notifications
             WHERE user_id = :uid
             ORDER BY is_read ASC, id DESC
             LIMIT 5'
        );
        $nStmt->execute([':uid' => (int) $user['id']]);
        $headerNotifs = $nStmt->fetchAll();
    }

    $flashes = consume_flashes();
    $wordmark = $portal === 'client' ? 'hunarr' : ($portal === 'freelancer' ? 'HUNARR' : 'HUNARR // OPS');
    $portalLabel = $portal === 'freelancer'
        ? 'FREELANCER WORKSPACE'
        : ($portal === 'admin' ? 'ARBITRATOR & LEDGER CONSOLE' : strtoupper($portal) . ' PORTAL');
    $simText = $portal === 'freelancer'
        ? 'SIMULATED PAYMENT GATEWAY &amp; ESCROW LEDGER — Hackathon prototype.'
        : ($portal === 'admin'
            ? 'SIMULATED PAYMENT GATEWAY &amp; ESCROW LEDGER — Forensic audit mode.'
            : 'SIMULATED PAYMENT GATEWAY &amp; ESCROW LEDGER — Hackathon prototype. No real bank funds are transferred.');

    $scriptPath = str_replace('\\', '/', $_SERVER['SCRIPT_NAME'] ?? '');
    $returnTo = '/public/dashboard/index.php';
    if (($pos = strpos($scriptPath, '/public/')) !== false) {
        $qs = !empty($_SERVER['QUERY_STRING']) ? '?' . $_SERVER['QUERY_STRING'] : '';
        $returnTo = substr($scriptPath, $pos) . $qs;
    }
    $isAdminLedger = str_contains($scriptPath, '/public/admin/ledger.php');
    $isAdminAudit = $isAdminLedger && (($_GET['view'] ?? '') === 'audit');
    $isAdminDisputes = !$isAdminLedger && (str_contains($scriptPath, '/public/dashboard/index.php') || str_contains($scriptPath, '/public/disputes/view.php'));
    ?>
<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title><?= e($title) ?> — <?= e(APP_NAME) ?></title>
    <link rel="preconnect" href="https://fonts.googleapis.com">
    <link rel="preconnect" href="https://fonts.gstatic.com" crossorigin>
    <link href="https://fonts.googleapis.com/css2?family=IBM+Plex+Mono:wght@400;500;600&family=Inter:wght@400;500;600;700&family=Space+Grotesk:wght@500;600;700&display=swap" rel="stylesheet">
    <link rel="stylesheet" href="<?= e(asset_url('css/style.css')) ?>">
</head>
<body data-portal="<?= e($portal) ?>">
    <div class="sim-banner" role="status">
        <span><?= $simText ?></span>
        <span class="mono sim-tag">PORT 3310 // UTC</span>
    </div>

    <header class="site-header">
        <div class="container header-inner">
            <div class="brand-group">
                <a href="<?= e(public_url($user ? 'dashboard/index.php' : 'index.php')) ?>" class="brand-mark">
                    <span class="brand-wordmark"><?= e($wordmark) ?></span>
                    <span class="portal-pill"><?= e($portalLabel) ?></span>
                </a>
                <?php if ($user && $portal !== 'admin'): ?>
                    <nav class="brand-links" aria-label="Workspace Links">
                        <a href="<?= e(public_url('dashboard/index.php')) ?>" class="nav-link">Dashboard</a>
                        <?php if ($user['role'] === 'client'): ?>
                            <a href="<?= e(public_url('projects/create.php')) ?>" class="nav-link">New Project</a>
                        <?php endif; ?>
                    </nav>
                <?php endif; ?>
            </div>

            <nav class="main-nav" aria-label="Primary Navigation">
                <?php if ($user && $portal === 'admin'): ?>
                    <a href="<?= e(public_url('dashboard/index.php#disputes-queue')) ?>"
                       class="ops-nav-pill <?= $isAdminDisputes ? 'is-active' : '' ?>">Disputes Queue</a>
                    <a href="<?= e(public_url('admin/ledger.php')) ?>"
                       class="ops-nav-pill <?= ($isAdminLedger && !$isAdminAudit) ? 'is-active' : '' ?>">Double-Entry Ledger</a>
                    <a href="<?= e(public_url('admin/ledger.php?view=audit#audit-log')) ?>"
                       class="ops-nav-pill <?= $isAdminAudit ? 'is-active' : '' ?>">Audit Log</a>
                    <form method="post" action="<?= e(action_url('auth/logout.php')) ?>" class="inline-form">
                        <?= csrf_field() ?>
                        <button type="submit" class="btn btn-secondary btn-sm ops-signout-btn">
                            <span>Sign Out</span>
                        </button>
                    </form>
                <?php elseif ($user): ?>
                    <span class="nav-wallet-pill mono" title="<?= e($user['name']) ?>">
                        <?php if ($user['role'] === 'freelancer'): ?>
                            <span>AVAILABLE EARNINGS <?= e(format_inr($user['available_balance'])) ?></span>
                        <?php else: ?>
                            <span>WALLET <?= e(format_inr($user['available_balance'])) ?></span>
                        <?php endif; ?>
                    </span>

                    <?php if ($user['role'] === 'client'): ?>
                        <a href="<?= e(public_url('dashboard/index.php?topup=1')) ?>"
                           class="btn btn-lime btn-sm"
                           data-add-funds-trigger>
                            <span>+ Add Funds</span>
                        </a>
                    <?php elseif ($user['role'] === 'freelancer'): ?>
                        <a href="<?= e(public_url('dashboard/index.php?withdraw=1')) ?>"
                           class="btn btn-lime btn-sm"
                           data-withdraw-trigger>
                            <span>Withdraw Payout</span>
                        </a>
                    <?php endif; ?>

                    <div class="notif-wrap">
                        <button type="button"
                                class="notif-bell-btn"
                                id="notifBellBtn"
                                aria-label="Notifications (<?= $unreadCount ?> unread)"
                                aria-expanded="false">
                            <svg width="16" height="16" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true">
                                <path d="M18 8A6 6 0 0 0 6 8c0 7-3 9-3 9h18s-3-2-3-9"/>
                                <path d="M13.73 21a2 2 0 0 1-3.46 0"/>
                            </svg>
                            <?php if ($unreadCount > 0): ?>
                                <span class="notif-dot" aria-hidden="true"></span>
                            <?php endif; ?>
                        </button>

                        <div class="notif-popover" id="notifPopover" aria-label="Notifications">
                            <div class="notif-popover-head">
                                <span class="mono text-xs"><strong>NOTIFICATIONS (<?= $unreadCount ?> UNREAD)</strong></span>
                                <?php if ($unreadCount > 0): ?>
                                    <form method="post" action="<?= e(action_url('notifications/mark_read.php')) ?>" class="inline-form">
                                        <?= csrf_field() ?>
                                        <input type="hidden" name="mark_all" value="1">
                                        <input type="hidden" name="return_to" value="<?= e($returnTo) ?>">
                                        <button type="submit" class="btn btn-secondary btn-sm">Mark All Read</button>
                                    </form>
                                <?php endif; ?>
                            </div>
                            <?php if (empty($headerNotifs)): ?>
                                <p class="text-xs text-muted" style="margin: 0.5rem 0;">No notifications yet.</p>
                            <?php else: ?>
                                <div class="notif-list">
                                    <?php foreach ($headerNotifs as $hn): ?>
                                        <div class="notif-item <?= empty($hn['is_read']) ? 'is-unread' : '' ?>">
                                            <div class="text-xs"><strong><?= e($hn['title']) ?></strong></div>
                                            <div class="text-xs text-secondary"><?= e($hn['body']) ?></div>
                                            <div class="mono text-xs text-muted"><?= e(format_utc($hn['created_at'])) ?></div>
                                        </div>
                                    <?php endforeach; ?>
                                </div>
                            <?php endif; ?>
                        </div>
                    </div>

                    <form method="post" action="<?= e(action_url('auth/logout.php')) ?>" class="inline-form">
                        <?= csrf_field() ?>
                        <button type="submit" class="btn btn-secondary btn-sm">
                            <span>Sign Out</span>
                        </button>
                    </form>
                <?php else: ?>
                    <a href="<?= e(public_url('index.php')) ?>" class="nav-link">Overview</a>
                    <a href="<?= e(public_url('login.php')) ?>" class="nav-link">Sign In</a>
                    <a href="<?= e(public_url('register.php')) ?>" class="btn btn-primary btn-sm">Create Account</a>
                <?php endif; ?>
            </nav>
        </div>
    </header>

    <main class="container page-main">
        <?php if (!empty($flashes)): ?>
            <div class="flash-stack" aria-live="polite">
                <?php foreach ($flashes as $f): ?>
                    <?php
                    $fType = in_array($f['type'], ['success', 'error', 'warning', 'info'], true) ? $f['type'] : 'info';
                    $fIcon = $fType === 'success' ? 'check' : ($fType === 'error' ? 'alert' : 'shield');
                    ?>
                    <div class="flash-alert flash-<?= e($fType) ?>">
                        <?= render_svg_icon($fIcon, 16) ?>
                        <span><?= e($f['message']) ?></span>
                    </div>
                <?php endforeach; ?>
            </div>
        <?php endif; ?>
    <?php
}

function format_utc_full(?string $ts): string
{
    if (!$ts) {
        return '—';
    }
    try {
        $dt = new DateTimeImmutable($ts, new DateTimeZone('UTC'));
        return $dt->format('Y-m-d H:i:s') . ' UTC';
    } catch (Throwable $e) {
        return $ts;
    }
}

function get_admin_invariant_summary(PDO $pdo): array
{
    $ledgerTotals = $pdo->query(
        "SELECT
            COALESCE(SUM(CASE WHEN entry_type = 'DEBIT' THEN amount ELSE 0 END), 0.00) AS total_debits,
            COALESCE(SUM(CASE WHEN entry_type = 'CREDIT' THEN amount ELSE 0 END), 0.00) AS total_credits
         FROM ledger_entries"
    )->fetch();

    $totalDebitsPaise = to_paise((string) ($ledgerTotals['total_debits'] ?? '0.00'));
    $totalCreditsPaise = to_paise((string) ($ledgerTotals['total_credits'] ?? '0.00'));
    $doubleEntryValid = ($totalDebitsPaise === $totalCreditsPaise);

    $escrowLockedSumPaise = to_paise((string) ($pdo->query(
        'SELECT COALESCE(SUM(locked_amount), 0.00) FROM escrow_accounts'
    )->fetchColumn() ?: '0.00'));

    $heldSql = "'FUNDED','IN_PROGRESS','SUBMITTED','UNDER_REVIEW','REVISION_REQUESTED','APPROVED','DISPUTED'";
    $activeHoldsTotalPaise = to_paise((string) ($pdo->query(
        "SELECT COALESCE(SUM(amount), 0.00) FROM milestones WHERE status IN ($heldSql)"
    )->fetchColumn() ?: '0.00'));

    $mismatchCount = (int) $pdo->query(
        "SELECT COUNT(*)
         FROM projects p
         INNER JOIN escrow_accounts e ON e.project_id = p.id
         WHERE e.locked_amount <> COALESCE((SELECT SUM(m.amount) FROM milestones m WHERE m.project_id = p.id AND m.status IN ($heldSql)), 0.00)"
    )->fetchColumn();

    $escrowMatched = ($escrowLockedSumPaise === $activeHoldsTotalPaise) && ($mismatchCount === 0);

    return [
        'total_debits_paise' => $totalDebitsPaise,
        'total_credits_paise' => $totalCreditsPaise,
        'double_entry_valid' => $doubleEntryValid,
        'escrow_locked_paise' => $escrowLockedSumPaise,
        'active_holds_paise' => $activeHoldsTotalPaise,
        'escrow_matched' => $escrowMatched,
    ];
}

function render_admin_invariant_strip(PDO $pdo): array
{
    $inv = get_admin_invariant_summary($pdo);
    $ledgerState = $inv['double_entry_valid'] ? 'BALANCED' : 'UNBALANCED';
    $escrowState = $inv['escrow_matched'] ? 'VERIFIED' : 'MISMATCH';
    ?>
    <section class="ops-invariant-strip" aria-label="Global Ledger Invariants">
        <div class="ops-invariant-card <?= $inv['double_entry_valid'] ? 'is-ok' : 'is-fail' ?>">
            <span class="ops-invariant-icon" aria-hidden="true">
                <?= render_svg_icon($inv['double_entry_valid'] ? 'check' : 'alert', 16) ?>
            </span>
            <span class="mono ops-invariant-text">
                <strong>LEDGER INVARIANT: <?= $ledgerState ?></strong> — TOTAL DEBITS <?= e(format_inr($inv['total_debits_paise'], true)) ?> == TOTAL CREDITS <?= e(format_inr($inv['total_credits_paise'], true)) ?>
            </span>
        </div>
        <div class="ops-invariant-card <?= $inv['escrow_matched'] ? 'is-ok' : 'is-fail' ?>">
            <span class="ops-invariant-icon" aria-hidden="true">
                <?= render_svg_icon($inv['escrow_matched'] ? 'shield' : 'alert', 16) ?>
            </span>
            <span class="mono ops-invariant-text">
                <strong>ESCROW CUSTODY: <?= $escrowState ?></strong> — LOCKED <?= e(format_inr($inv['escrow_locked_paise'], true)) ?> == ACTIVE MILESTONE HOLDS <?= e(format_inr($inv['active_holds_paise'], true)) ?>
            </span>
        </div>
    </section>
    <?php
    return $inv;
}

function fetch_paired_ledger_transactions(PDO $pdo, ?int $projectId = null, int $limit = 30): array
{
    $limit = max(1, min(100, $limit));
    if ($projectId !== null) {
        $txStmt = $pdo->prepare(
            "SELECT t.*
             FROM transactions t
             WHERE t.project_id = :pid
               AND EXISTS (SELECT 1 FROM ledger_entries l WHERE l.transaction_id = t.id)
             ORDER BY t.id DESC
             LIMIT $limit"
        );
        $txStmt->execute([':pid' => $projectId]);
    } else {
        $txStmt = $pdo->query(
            "SELECT t.*
             FROM transactions t
             WHERE EXISTS (SELECT 1 FROM ledger_entries l WHERE l.transaction_id = t.id)
             ORDER BY t.id DESC
             LIMIT $limit"
        );
    }

    $txRows = $txStmt->fetchAll();
    if (empty($txRows)) {
        return ['groups' => [], 'postings' => 0];
    }

    $txMap = [];
    $txIds = [];
    foreach ($txRows as $tx) {
        $tid = (int) $tx['id'];
        $txIds[] = $tid;
        $txMap[$tid] = [
            'tx' => $tx,
            'legs' => [],
        ];
    }

    $ph = implode(',', array_fill(0, count($txIds), '?'));
    $legStmt = $pdo->prepare(
        "SELECT l.*, w.user_id AS wallet_user_id, wu.name AS wallet_owner, wu.role AS wallet_role,
                e.project_id AS escrow_project_id
         FROM ledger_entries l
         LEFT JOIN wallets w ON w.id = l.wallet_id
         LEFT JOIN users wu ON wu.id = w.user_id
         LEFT JOIN escrow_accounts e ON e.id = l.escrow_account_id
         WHERE l.transaction_id IN ($ph)
         ORDER BY l.transaction_id DESC, CASE WHEN l.entry_type = 'DEBIT' THEN 0 ELSE 1 END ASC, l.id ASC"
    );
    $legStmt->execute($txIds);

    $postings = 0;
    foreach ($legStmt->fetchAll() as $leg) {
        $tid = (int) $leg['transaction_id'];
        if (isset($txMap[$tid])) {
            $txMap[$tid]['legs'][] = $leg;
            $postings++;
        }
    }

    $groups = array_values(array_filter($txMap, static fn($g) => !empty($g['legs'])));
    return ['groups' => $groups, 'postings' => $postings];
}

function render_paired_ledger_card(array $pairedData): void
{
    $groups = $pairedData['groups'] ?? [];
    $postings = (int) ($pairedData['postings'] ?? 0);
    ?>
    <section class="card" id="double-entry-ledger">
        <div class="card-header">
            <h2>Double-Entry Ledger Entries</h2>
            <span class="mono text-xs text-muted">
                <strong><?= count($groups) ?> PAIRED TRANSACTIONS · <?= $postings ?> POSTINGS</strong>
            </span>
        </div>
        <?php if (empty($groups)): ?>
            <p class="text-sm text-muted" style="margin-bottom: 0;">No double-entry ledger postings recorded yet.</p>
        <?php else: ?>
            <div class="table-wrap ops-ledger-wrap">
                <table class="data-table ops-ledger-table">
                    <thead>
                        <tr>
                            <th>TXN REF</th>
                            <th>UTC TIMESTAMP</th>
                            <th>ACCOUNT (WALLET / ESCROW)</th>
                            <th class="num-col">DEBIT (₹)</th>
                            <th class="num-col">CREDIT (₹)</th>
                            <th>IDEMPOTENCY KEY</th>
                        </tr>
                    </thead>
                    <tbody>
                        <?php foreach ($groups as $group): ?>
                            <?php
                            $tx = $group['tx'];
                            $legs = $group['legs'];
                            $legCount = count($legs);
                            $idemKey = !empty($tx['idempotency_key']) ? (string) $tx['idempotency_key'] : 'TX-' . $tx['reference'];
                            ?>
                            <?php foreach ($legs as $lIdx => $leg): ?>
                                <?php
                                $isFirst = ($lIdx === 0);
                                $isLast = ($lIdx === $legCount - 1);
                                $acctLabel = '';
                                if ($leg['wallet_id'] !== null) {
                                    if (($leg['wallet_role'] ?? '') === 'admin' && in_array($tx['type'], ['GATEWAY_DEPOSIT', 'GATEWAY_WITHDRAWAL'], true)) {
                                        $acctLabel = 'GATEWAY_CLEARING (WALLET#' . (int) $leg['wallet_id'] . ')';
                                    } else {
                                        $acctLabel = 'WALLET#' . (int) $leg['wallet_id'] . ' (' . ($leg['wallet_owner'] ?? 'USER') . ')';
                                    }
                                } else {
                                    $acctLabel = 'ESCROW#' . (int) $leg['escrow_account_id'] . ' (PRJ#' . (int) ($leg['escrow_project_id'] ?? $tx['project_id'] ?? 0) . ')';
                                }
                                $isDebit = ($leg['entry_type'] === 'DEBIT');
                                ?>
                                <tr class="ops-ledger-row <?= $isFirst ? 'is-pair-start' : '' ?> <?= $isLast ? 'is-pair-end' : 'is-pair-inner' ?>">
                                    <?php if ($isFirst): ?>
                                        <td class="mono text-xs ops-pair-cell" rowspan="<?= $legCount ?>">
                                            <strong><?= e((string) $tx['reference']) ?></strong>
                                            <div class="text-muted"><?= e((string) $tx['type']) ?></div>
                                        </td>
                                    <?php endif; ?>
                                    <td class="mono text-xs"><?= e(format_utc_full((string) $leg['created_at'])) ?></td>
                                    <td class="mono text-xs"><?= e($acctLabel) ?></td>
                                    <td class="mono text-xs num-col">
                                        <?= $isDebit ? '<strong>' . e(format_inr($leg['amount'])) . '</strong>' : '<span class="text-muted">—</span>' ?>
                                    </td>
                                    <td class="mono text-xs num-col">
                                        <?= !$isDebit ? '<strong>' . e(format_inr($leg['amount'])) . '</strong>' : '<span class="text-muted">—</span>' ?>
                                    </td>
                                    <?php if ($isFirst): ?>
                                        <td class="mono text-xs ops-pair-cell" rowspan="<?= $legCount ?>">
                                            <?= e($idemKey) ?>
                                        </td>
                                    <?php endif; ?>
                                </tr>
                            <?php endforeach; ?>
                        <?php endforeach; ?>
                    </tbody>
                </table>
            </div>
        <?php endif; ?>
    </section>
    <?php
}

function render_footer(): void
{
    ?>
    </main>
    <footer class="site-footer">
        <div class="container footer-inner">
            <div>
                <strong class="mono"><?= e(APP_NAME) ?></strong>
                <span class="text-muted"> — <?= e(APP_TAGLINE) ?></span>
            </div>
            <div class="mono text-muted footer-meta">
                Problem Statement #72 · Simulated Double-Entry Escrow Ledger · UTC
            </div>
        </div>
    </footer>
</body>
</html>
    <?php
}
