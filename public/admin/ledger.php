<?php
declare(strict_types=1);

require_once dirname(__DIR__, 2) . '/includes/layout.php';
require_once dirname(__DIR__, 2) . '/includes/ledger.php';

require_login_page();
authorize_access(['roles' => ['admin']]);

$pdo = db();

// 1. Global Double-Entry & Escrow Custody Invariants
$invSummary = get_admin_invariant_summary($pdo);
$totalDebitsPaise = $invSummary['total_debits_paise'];
$totalCreditsPaise = $invSummary['total_credits_paise'];
$doubleEntryValid = $invSummary['double_entry_valid'];
$escrowLockedSumPaise = $invSummary['escrow_locked_paise'];
$activeHoldsTotalPaise = $invSummary['active_holds_paise'];
$allEscrowMatched = $invSummary['escrow_matched'];

// 2. System Conservation Invariant: SUM(wallets) + SUM(escrow.locked) == SUM(GATEWAY_DEPOSIT) - SUM(GATEWAY_WITHDRAWAL)
$walletSumPaise = to_paise((string) ($pdo->query('SELECT COALESCE(SUM(available_balance), 0.00) FROM wallets')->fetchColumn() ?: '0.00'));
$totalDepositsPaise = to_paise((string) ($pdo->query(
    "SELECT COALESCE(SUM(amount), 0.00) FROM transactions WHERE type IN ('GATEWAY_DEPOSIT', 'WALLET_OPENING_CREDIT', 'DEMO_DEPOSIT')"
)->fetchColumn() ?: '0.00'));
$totalWithdrawalsPaise = to_paise((string) ($pdo->query(
    "SELECT COALESCE(SUM(amount), 0.00) FROM transactions WHERE type = 'GATEWAY_WITHDRAWAL'"
)->fetchColumn() ?: '0.00'));
$netGatewayInflowPaise = $totalDepositsPaise - $totalWithdrawalsPaise;
$conservationValid = (($walletSumPaise + $escrowLockedSumPaise) === $netGatewayInflowPaise);

// 3. Per-Project Escrow Locked == Active Milestone Holds
$heldPlaceholders = implode(',', array_map(static fn($s) => "'" . $s . "'", ESCROW_HELD_STATUSES));
$escrowCheckRows = $pdo->query(
    "SELECT p.id AS project_id, p.title, p.status AS project_status,
            e.locked_amount, e.total_deposited, e.released_amount, e.refunded_amount,
            COALESCE((SELECT SUM(m.amount) FROM milestones m WHERE m.project_id = p.id AND m.status IN ($heldPlaceholders)), 0.00) AS active_holds
     FROM projects p
     INNER JOIN escrow_accounts e ON e.project_id = p.id
     ORDER BY p.id DESC"
)->fetchAll();

foreach ($escrowCheckRows as &$er) {
    $lP = to_paise((string) $er['locked_amount']);
    $hP = to_paise((string) $er['active_holds']);
    $er['invariant_ok'] = ($lP === $hP);
}
unset($er);

$disputes = $pdo->query(
    'SELECT d.*, p.title AS project_title, m.title AS milestone_title, u.name AS opener_name
     FROM disputes d
     INNER JOIN projects p ON p.id = d.project_id
     INNER JOIN milestones m ON m.id = d.milestone_id
     INNER JOIN users u ON u.id = d.opened_by
     ORDER BY d.id DESC'
)->fetchAll();

$pairedLedger = fetch_paired_ledger_transactions($pdo, null, 30);

$auditLogs = $pdo->query(
    'SELECT a.*, u.email AS actor_email
     FROM audit_logs a
     LEFT JOIN users u ON u.id = a.actor_id
     ORDER BY a.id DESC
     LIMIT 30'
)->fetchAll();

render_header('Forensic Audit & Ledger', 'admin');
?>

<div class="page-header">
    <div>
        <span class="mono text-xs text-muted">ADMIN PORTAL // SWISS FORENSIC CONSOLE</span>
        <h1>Escrow Ledger &amp; Invariant Audit</h1>
        <p class="text-sm text-muted" style="margin-bottom: 0;">Global double-entry reconciliation, gateway flow parity, milestone lock verification, and dispute docket.</p>
    </div>
    <a href="<?= e(public_url('dashboard/index.php#disputes-queue')) ?>" class="btn btn-secondary btn-sm">Disputes Queue</a>
</div>

<?php render_admin_invariant_strip($pdo); ?>

<section class="metrics-grid">
    <div class="metric-card">
        <div class="metric-label">TOTAL DEBITS == TOTAL CREDITS</div>
        <div class="metric-value"><?= $doubleEntryValid ? 'BALANCED' : 'UNBALANCED' ?></div>
        <div class="metric-sub mono">
            DR <?= e(format_inr($totalDebitsPaise, true)) ?> / CR <?= e(format_inr($totalCreditsPaise, true)) ?>
        </div>
    </div>
    <div class="metric-card">
        <div class="metric-label">ESCROW LOCKED == MILESTONE HOLDS</div>
        <div class="metric-value"><?= $allEscrowMatched ? 'VERIFIED' : 'MISMATCH' ?></div>
        <div class="metric-sub mono">
            Locked <?= e(format_inr($escrowLockedSumPaise, true)) ?> / Holds <?= e(format_inr($activeHoldsTotalPaise, true)) ?>
        </div>
    </div>
    <div class="metric-card">
        <div class="metric-label">SYSTEM CONSERVATION</div>
        <div class="metric-value"><?= $conservationValid ? 'VERIFIED' : 'MISMATCH' ?></div>
        <div class="metric-sub mono">
            Wallets + Escrow <?= e(format_inr($walletSumPaise + $escrowLockedSumPaise, true)) ?> / Net Inflow <?= e(format_inr($netGatewayInflowPaise, true)) ?>
        </div>
    </div>
    <div class="metric-card">
        <div class="metric-label">TOTAL WALLET BALANCES</div>
        <div class="metric-value"><?= e(format_inr($walletSumPaise, true)) ?></div>
        <div class="metric-sub mono">Deposits <?= e(format_inr($totalDepositsPaise, true)) ?> · Payouts <?= e(format_inr($totalWithdrawalsPaise, true)) ?></div>
    </div>
</section>

<?php render_paired_ledger_card($pairedLedger); ?>

<section class="card">
    <div class="card-header">
        <h2>Project Escrow Reconciliation</h2>
        <span class="mono text-xs text-muted"><?= count($escrowCheckRows) ?> PROJECTS</span>
    </div>
    <?php if (empty($escrowCheckRows)): ?>
        <p class="text-sm text-muted" style="margin-bottom: 0;">No project escrow accounts created yet.</p>
    <?php else: ?>
        <div class="table-wrap">
            <table class="data-table">
                <thead>
                    <tr>
                        <th>Project</th>
                        <th>Status</th>
                        <th>Deposited</th>
                        <th>Escrow Locked</th>
                        <th>Active Milestone Holds</th>
                        <th>Released</th>
                        <th>Refunded</th>
                        <th>Invariant</th>
                    </tr>
                </thead>
                <tbody>
                    <?php foreach ($escrowCheckRows as $er): ?>
                        <tr>
                            <td>
                                <a href="<?= e(public_url('projects/view.php?id=' . (int) $er['project_id'])) ?>">
                                    <strong>#<?= (int) $er['project_id'] ?> <?= e($er['title']) ?></strong>
                                </a>
                            </td>
                            <td><?= render_status_badge($er['project_status']) ?></td>
                            <td class="mono"><?= e(format_inr($er['total_deposited'])) ?></td>
                            <td class="mono"><?= e(format_inr($er['locked_amount'])) ?></td>
                            <td class="mono"><?= e(format_inr($er['active_holds'])) ?></td>
                            <td class="mono"><?= e(format_inr($er['released_amount'])) ?></td>
                            <td class="mono"><?= e(format_inr($er['refunded_amount'])) ?></td>
                            <td>
                                <span class="status-badge <?= $er['invariant_ok'] ? 'status-paid' : 'status-disputed' ?>">
                                    <?= $er['invariant_ok'] ? 'VERIFIED' : 'MISMATCH' ?>
                                </span>
                            </td>
                        </tr>
                    <?php endforeach; ?>
                </tbody>
            </table>
        </div>
    <?php endif; ?>
</section>

<section class="card">
    <div class="card-header">
        <h2>Dispute Docket</h2>
        <span class="mono text-xs text-muted"><?= count($disputes) ?> TOTAL</span>
    </div>
    <?php if (empty($disputes)): ?>
        <p class="text-sm text-muted" style="margin-bottom: 0;">No disputes have been opened.</p>
    <?php else: ?>
        <div class="table-wrap">
            <table class="data-table">
                <thead>
                    <tr>
                        <th>ID</th>
                        <th>Project / Milestone</th>
                        <th>Opened By</th>
                        <th>Category</th>
                        <th>Amount</th>
                        <th>Status</th>
                        <th>Action</th>
                    </tr>
                </thead>
                <tbody>
                    <?php foreach ($disputes as $d): ?>
                        <tr>
                            <td class="mono">#DSP-<?= (int) $d['id'] ?></td>
                            <td>
                                <strong><?= e($d['project_title']) ?></strong><br>
                                <span class="text-xs text-muted"><?= e($d['milestone_title']) ?></span>
                            </td>
                            <td><?= e($d['opener_name']) ?></td>
                            <td class="mono text-xs"><?= e($d['category']) ?></td>
                            <td class="mono"><?= e(format_inr($d['disputed_amount'])) ?></td>
                            <td><?= render_status_badge($d['status']) ?></td>
                            <td>
                                <a href="<?= e(public_url('disputes/view.php?id=' . (int) $d['id'])) ?>" class="btn btn-secondary btn-sm">Inspect</a>
                            </td>
                        </tr>
                    <?php endforeach; ?>
                </tbody>
            </table>
        </div>
    <?php endif; ?>
</section>

<section class="card" id="audit-log">
    <div class="card-header">
        <h2>Immutable Audit Log</h2>
        <span class="mono text-xs text-muted">LATEST 30</span>
    </div>
    <div class="table-wrap">
        <table class="data-table">
            <thead>
                <tr>
                    <th>ID</th>
                    <th>Action</th>
                    <th>Actor</th>
                    <th>Entity</th>
                    <th>Metadata</th>
                    <th>UTC</th>
                </tr>
            </thead>
            <tbody>
                <?php foreach ($auditLogs as $log): ?>
                    <tr>
                        <td class="mono">#<?= (int) $log['id'] ?></td>
                        <td class="mono"><strong><?= e($log['action']) ?></strong></td>
                        <td class="mono text-xs"><?= e($log['actor_email'] ?? 'SYSTEM') ?></td>
                        <td class="mono text-xs"><?= e($log['entity_type']) ?>#<?= (int) $log['entity_id'] ?></td>
                        <td class="mono text-xs"><?= e((string) $log['metadata_json']) ?></td>
                        <td class="mono text-xs"><?= e(format_utc_full((string) $log['created_at'])) ?></td>
                    </tr>
                <?php endforeach; ?>
            </tbody>
        </table>
    </div>
</section>

<?php
render_footer();
