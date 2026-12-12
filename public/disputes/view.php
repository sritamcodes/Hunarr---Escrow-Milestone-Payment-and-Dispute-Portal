<?php
declare(strict_types=1);

require_once dirname(__DIR__, 2) . '/includes/layout.php';

require_login_page();
$disputeId = (int) ($_GET['id'] ?? 0);
if ($disputeId <= 0) {
    deny_access('Valid dispute ID is required.', 400);
}

$pdo = db();
$stmt = $pdo->prepare(
    'SELECT d.*, p.title AS project_title, p.client_id, p.freelancer_id,
            m.title AS milestone_title, m.status AS milestone_status, m.amount AS milestone_amount,
            opener.name AS opener_name, opener.role AS opener_role,
            c.name AS client_name, f.name AS freelancer_name
     FROM disputes d
     INNER JOIN projects p ON p.id = d.project_id
     INNER JOIN milestones m ON m.id = d.milestone_id
     INNER JOIN users opener ON opener.id = d.opened_by
     INNER JOIN users c ON c.id = p.client_id
     LEFT JOIN users f ON f.id = p.freelancer_id
     WHERE d.id = :did
     LIMIT 1'
);
$stmt->execute([':did' => $disputeId]);
$dispute = $stmt->fetch();

if (!$dispute) {
    deny_access('Dispute not found.', 404);
}

$ctx = authorize_access([
    'roles' => ['client', 'freelancer', 'admin'],
    'project_id' => (int) $dispute['project_id'],
]);
$user = $ctx['user'];

// Milestone ordinal index (01, 02, ...)
$msOrdStmt = $pdo->prepare('SELECT id FROM milestones WHERE project_id = :pid ORDER BY deadline_utc ASC, id ASC');
$msOrdStmt->execute([':pid' => (int) $dispute['project_id']]);
$msOrderNum = 1;
foreach ($msOrdStmt->fetchAll() as $idx => $mRow) {
    if ((int) $mRow['id'] === (int) $dispute['milestone_id']) {
        $msOrderNum = $idx + 1;
        break;
    }
}

$msgStmt = $pdo->prepare(
    'SELECT dm.*, u.name AS sender_name, u.role AS sender_role
     FROM dispute_messages dm
     INNER JOIN users u ON u.id = dm.sender_id
     WHERE dm.dispute_id = :did
     ORDER BY dm.created_at ASC, dm.id ASC'
);
$msgStmt->execute([':did' => $disputeId]);
$messages = $msgStmt->fetchAll();

$attStmt = $pdo->prepare(
    'SELECT da.*, u.name AS uploader_name, u.role AS uploader_role
     FROM dispute_attachments da
     INNER JOIN users u ON u.id = da.uploaded_by
     WHERE da.dispute_id = :did
     ORDER BY da.created_at ASC, da.id ASC'
);
$attStmt->execute([':did' => $disputeId]);
$attachments = $attStmt->fetchAll();

// Map attachments onto messages where message_id exists, or keep remaining in evidence block
$attsByMsg = [];
$unlinkedAtts = [];
foreach ($attachments as $att) {
    if (!empty($att['message_id'])) {
        $attsByMsg[(int) $att['message_id']][] = $att;
    } else {
        $unlinkedAtts[] = $att;
    }
}

$partyIds = [];
foreach ($messages as $m) {
    $partyIds[(int) $m['sender_id']] = true;
}
if (empty($partyIds)) {
    $partyIds[(int) $dispute['opened_by']] = true;
}
$partyCount = count($partyIds);

$resStmt = $pdo->prepare(
    'SELECT dr.*, u.name AS admin_name
     FROM dispute_resolutions dr
     INNER JOIN users u ON u.id = dr.admin_id
     WHERE dr.dispute_id = :did
     LIMIT 1'
);
$resStmt->execute([':did' => $disputeId]);
$resolution = $resStmt->fetch();

$disputedPaise = to_paise((string) $dispute['disputed_amount']);
$isActiveDispute = in_array($dispute['status'], ['OPEN', 'UNDER_REVIEW'], true);

$pairedLedger = ['groups' => [], 'postings' => 0];
if ($user['role'] === 'admin') {
    $pairedLedger = fetch_paired_ledger_transactions($pdo, (int) $dispute['project_id'], 25);
}

render_header('Dispute #' . $disputeId);
?>

<?php if ($user['role'] === 'admin'): ?>
    <?php render_admin_invariant_strip($pdo); ?>
<?php endif; ?>

<!-- Full-Width Dispute Header Banner -->
<section class="ops-dispute-banner">
    <div>
        <h1 class="ops-dispute-title">
            <span class="mono">#DSP-<?= $disputeId ?></span>
            &nbsp;<?= sprintf('%02d', $msOrderNum) ?> · <?= e($dispute['milestone_title']) ?>
            — Disputed Amount: <span class="mono"><?= e(format_inr($dispute['disputed_amount'])) ?></span>
        </h1>
        <div class="mono text-xs text-muted">
            Project: <strong><?= e($dispute['project_title']) ?></strong>
            &nbsp;·&nbsp; Client: <strong><?= e($dispute['client_name']) ?></strong>
            &nbsp;·&nbsp; Freelancer: <strong><?= e($dispute['freelancer_name'] ?? '—') ?></strong>
            &nbsp;·&nbsp; Category: <strong><?= e($dispute['category']) ?></strong>
        </div>
    </div>
    <div class="btn-row">
        <span class="status-badge <?= $isActiveDispute ? 'status-disputed' : 'status-paid' ?>">
            <?= $isActiveDispute ? 'ACTIVE DISPUTE' : 'RESOLVED' ?>
        </span>
        <a href="<?= e(public_url('projects/view.php?id=' . (int) $dispute['project_id'])) ?>" class="btn btn-secondary btn-sm">Project View</a>
    </div>
</section>

<!-- 2-Column Dispute Adjudication Workspace (~58% Timeline / ~42% Admin Split) -->
<div class="ops-dispute-grid">
    <!-- Left Column: Threaded Evidence Timeline -->
    <section class="card" style="margin-bottom: 0;">
        <div class="card-header">
            <h2>Threaded Evidence Timeline</h2>
            <span class="mono text-xs text-muted">
                <strong><?= $partyCount ?> PART<?= $partyCount === 1 ? 'Y' : 'IES' ?> · <?= count($attachments) ?> ATTACHMENT<?= count($attachments) === 1 ? '' : 'S' ?></strong>
            </span>
        </div>

        <div class="ops-thread-stack">
            <?php if (empty($messages)): ?>
                <div class="ops-msg-card">
                    <div class="ops-msg-head">
                        <div class="btn-row">
                            <strong><?= e($dispute['opener_name']) ?></strong>
                            <?php $openerRole = strtolower((string) $dispute['opener_role']); ?>
                            <span class="ops-role-pill role-<?= e($openerRole) ?>"><?= e(strtoupper($openerRole)) ?></span>
                        </div>
                        <span class="mono text-xs text-muted"><?= e(format_utc_full((string) $dispute['created_at'])) ?></span>
                    </div>
                    <p class="text-sm" style="margin-bottom: 0;"><?= nl2br(e((string) $dispute['reason'])) ?></p>
                </div>
            <?php else: ?>
                <?php foreach ($messages as $msg): ?>
                    <?php
                    $mRole = strtolower((string) $msg['sender_role']);
                    $msgAtts = $attsByMsg[(int) $msg['id']] ?? [];
                    ?>
                    <article class="ops-msg-card">
                        <div class="ops-msg-head">
                            <div class="btn-row">
                                <strong><?= e($msg['sender_name']) ?></strong>
                                <span class="ops-role-pill role-<?= e($mRole) ?>"><?= e(strtoupper($mRole)) ?></span>
                            </div>
                            <span class="mono text-xs text-muted"><?= e(format_utc_full((string) $msg['created_at'])) ?></span>
                        </div>
                        <p class="text-sm" style="margin-bottom: 0;"><?= nl2br(e($msg['message'])) ?></p>

                        <?php if (!empty($msgAtts)): ?>
                            <div class="ops-att-row">
                                <?php foreach ($msgAtts as $att): ?>
                                    <a href="<?= e(public_url('download.php?type=dispute&id=' . (int) $att['id'])) ?>" class="ops-att-pill">
                                        <?= render_svg_icon('file', 13) ?>
                                        <span><?= e($att['original_name']) ?></span>
                                    </a>
                                <?php endforeach; ?>
                            </div>
                        <?php endif; ?>
                    </article>
                <?php endforeach; ?>
            <?php endif; ?>

            <?php if (!empty($unlinkedAtts)): ?>
                <div class="ops-msg-card" style="background-color: #F4F2EC;">
                    <div class="mono text-xs" style="font-weight: 700; margin-bottom: 0.35rem;">
                        CASE EVIDENCE ATTACHMENTS (<?= count($unlinkedAtts) ?>)
                    </div>
                    <div class="ops-att-row" style="margin-top: 0;">
                        <?php foreach ($unlinkedAtts as $att): ?>
                            <a href="<?= e(public_url('download.php?type=dispute&id=' . (int) $att['id'])) ?>"
                               class="ops-att-pill"
                               title="Uploaded by <?= e($att['uploader_name']) ?> (<?= number_format((int) $att['size_bytes'] / 1024, 1) ?> KB)">
                                <?= render_svg_icon('file', 13) ?>
                                <span><?= e($att['original_name']) ?></span>
                            </a>
                        <?php endforeach; ?>
                    </div>
                </div>
            <?php endif; ?>
        </div>

        <?php if ($isActiveDispute): ?>
            <div class="ops-reply-box">
                <form method="post" action="<?= e(action_url('disputes/message.php')) ?>" enctype="multipart/form-data" class="form-stack">
                    <?= csrf_field() ?>
                    <input type="hidden" name="dispute_id" value="<?= $disputeId ?>">
                    <div class="field">
                        <label for="disputeMessage" class="mono text-xs">APPEND ARBITRATOR REQUEST / EVIDENCE NOTE</label>
                        <textarea class="textarea" id="disputeMessage" name="message" required minlength="2" maxlength="5000" placeholder="Enter factual timeline notes, evidence requests, or arbitration observations..."></textarea>
                    </div>
                    <div class="ops-reply-actions">
                        <label class="ops-file-btn">
                            <?= render_svg_icon('upload', 14) ?>
                            <span class="js-ops-file-label">Attach Evidence</span>
                            <input type="file" name="attachments[]" multiple accept=".pdf,.png,.jpg,.jpeg,.zip,.txt,.md,.csv" class="js-ops-file-input">
                        </label>
                        <button type="submit" class="btn btn-primary btn-sm">Post to Case Thread</button>
                    </div>
                </form>
            </div>
        <?php endif; ?>
    </section>

    <!-- Right Column: Admin Split Adjudication (or Resolution Receipt) -->
    <aside>
        <?php if ($user['role'] === 'admin' && $isActiveDispute): ?>
            <section class="card" style="margin-bottom: 0;">
                <div class="card-header">
                    <h2>Admin Split Adjudication</h2>
                    <span class="mono text-xs text-muted"><strong>CAP: <?= e(format_inr($disputedPaise, true)) ?></strong></span>
                </div>

                <form method="post"
                      action="<?= e(action_url('disputes/resolve.php')) ?>"
                      id="disputeResolveForm"
                      class="form-stack"
                      data-disputed-paise="<?= $disputedPaise ?>"
                      data-idempotent-form
                      data-confirm="Execute irrevocable atomic double-entry dispute settlement?">
                    <?= csrf_field() ?>
                    <input type="hidden" name="dispute_id" value="<?= $disputeId ?>">

                    <div class="ops-radio-list" role="radiogroup" aria-label="Settlement Decision">
                        <label class="ops-radio-row is-active" data-decision-row="FULL_PAYOUT">
                            <span class="ops-radio-left">
                                <input type="radio" name="decision" value="FULL_PAYOUT" checked>
                                <span>Full Payout to Freelancer</span>
                            </span>
                            <span class="mono text-xs">100% / 0%</span>
                        </label>
                        <label class="ops-radio-row" data-decision-row="FULL_REFUND">
                            <span class="ops-radio-left">
                                <input type="radio" name="decision" value="FULL_REFUND">
                                <span>Full Refund to Client</span>
                            </span>
                            <span class="mono text-xs">0% / 100%</span>
                        </label>
                        <label class="ops-radio-row" data-decision-row="PARTIAL_SPLIT">
                            <span class="ops-radio-left">
                                <input type="radio" name="decision" value="PARTIAL_SPLIT">
                                <span>Partial Split Settlement</span>
                            </span>
                            <span class="mono text-xs">CUSTOM</span>
                        </label>
                    </div>

                    <div class="ops-split-meter">
                        <div class="ops-split-pct-row">
                            <span id="splitPctFreelancer">Freelancer: 100.0%</span>
                            <span id="splitPctClient">Client: 0.0%</span>
                        </div>
                        <input type="range"
                               id="splitRangeSlider"
                               class="ops-split-slider"
                               min="0"
                               max="<?= $disputedPaise ?>"
                               step="1"
                               value="<?= $disputedPaise ?>"
                               aria-label="Freelancer vs Client Split Slider">
                        <div class="ops-split-bar" role="img" aria-label="Split Proportion">
                            <div id="splitBarFreelancer" class="ops-split-fl" style="width: 100%; border-right: none;"></div>
                            <div id="splitBarClient" class="ops-split-cl" style="width: 0%;"></div>
                        </div>
                    </div>

                    <div class="form-grid-2">
                        <div class="field">
                            <label for="freelancerAmount" class="mono text-xs">FREELANCER PAYOUT</label>
                            <input class="input mono" id="freelancerAmount" type="number" name="freelancer_amount" min="0" step="0.01" required value="<?= e(paise_to_decimal($disputedPaise)) ?>">
                        </div>
                        <div class="field">
                            <label for="clientAmount" class="mono text-xs">CLIENT REFUND</label>
                            <input class="input mono" id="clientAmount" type="number" name="client_amount" min="0" step="0.01" required value="0.00">
                        </div>
                    </div>

                    <div id="splitParityBar" class="ops-parity-bar">
                        <span class="ops-parity-dot" aria-hidden="true"></span>
                        <span id="splitPreview">SUM: <?= e(format_inr($disputedPaise, true)) ?> == DISPUTED <?= e(format_inr($disputedPaise, true)) ?></span>
                    </div>

                    <div class="field">
                        <label for="resolveRemarks" class="mono text-xs">ARBITRATOR REMARKS</label>
                        <textarea class="textarea" id="resolveRemarks" name="remarks" required minlength="5" maxlength="3000" placeholder="Document evidence review findings and atomic settlement rationale..."></textarea>
                    </div>

                    <button type="submit" id="splitSubmitBtn" class="btn btn-primary btn-block">Execute Atomic Split Settlement</button>
                </form>
            </section>
        <?php elseif ($resolution): ?>
            <?php
            $resFlPaise = to_paise((string) $resolution['freelancer_amount']);
            $resClPaise = to_paise((string) $resolution['client_amount']);
            $resDenom = max(1, $resFlPaise + $resClPaise);
            $resFlPct = round(($resFlPaise / $resDenom) * 100, 1);
            $resClPct = round(100 - $resFlPct, 1);
            ?>
            <section class="card" style="margin-bottom: 0;">
                <div class="card-header">
                    <h2>Settlement Receipt</h2>
                    <span class="status-badge status-paid">RESOLVED</span>
                </div>
                <div class="form-stack">
                    <div class="ops-parity-bar">
                        <span class="ops-parity-dot" aria-hidden="true"></span>
                        <span>DECISION: <?= e($resolution['decision']) ?></span>
                    </div>
                    <div class="ops-split-meter">
                        <div class="ops-split-pct-row">
                            <span>Freelancer: <?= number_format($resFlPct, 1) ?>%</span>
                            <span>Client: <?= number_format($resClPct, 1) ?>%</span>
                        </div>
                        <div class="ops-split-bar">
                            <?php if ($resFlPaise > 0): ?><div class="ops-split-fl" style="width: <?= $resFlPct ?>%; <?= $resClPaise === 0 ? 'border-right: none;' : '' ?>"></div><?php endif; ?>
                            <?php if ($resClPaise > 0): ?><div class="ops-split-cl" style="width: <?= $resClPct ?>%;"></div><?php endif; ?>
                        </div>
                    </div>
                    <div class="form-grid-2">
                        <div class="ops-msg-card">
                            <div class="mono text-xs text-muted">FREELANCER PAYOUT</div>
                            <div class="mono" style="font-size: 1.05rem; font-weight: 700;"><?= e(format_inr($resolution['freelancer_amount'])) ?></div>
                        </div>
                        <div class="ops-msg-card">
                            <div class="mono text-xs text-muted">CLIENT REFUND</div>
                            <div class="mono" style="font-size: 1.05rem; font-weight: 700;"><?= e(format_inr($resolution['client_amount'])) ?></div>
                        </div>
                    </div>
                    <div class="ops-msg-card" style="background-color: #F4F2EC;">
                        <div class="mono text-xs" style="font-weight: 700; margin-bottom: 0.3rem;">ARBITRATOR REMARKS</div>
                        <p class="text-sm" style="margin-bottom: 0.45rem;"><?= nl2br(e($resolution['remarks'])) ?></p>
                        <div class="mono text-xs text-muted">
                            Arbitrated by <?= e($resolution['admin_name']) ?> · <?= e(format_utc_full((string) $resolution['resolved_at'])) ?>
                        </div>
                    </div>
                </div>
            </section>
        <?php else: ?>
            <section class="card" style="margin-bottom: 0;">
                <div class="card-header">
                    <h2>Dispute Status</h2>
                    <span class="status-badge status-disputed">FROZEN IN ESCROW</span>
                </div>
                <p class="text-sm text-secondary" style="margin-bottom: 0.75rem;">
                    <strong><?= e(format_inr($dispute['disputed_amount'])) ?></strong> is locked in neutral escrow pending arbitrator review.
                    Post supporting facts or evidence files in the timeline on the left.
                </p>
                <div class="mono text-xs text-muted">
                    Opened by <?= e($dispute['opener_name']) ?> · <?= e(format_utc_full((string) $dispute['created_at'])) ?>
                </div>
            </section>
        <?php endif; ?>
    </aside>
</div>

<?php if ($user['role'] === 'admin'): ?>
    <?php render_paired_ledger_card($pairedLedger); ?>
<?php endif; ?>

<script src="<?= e(asset_url('js/app.js')) ?>" defer></script>
<?php
render_footer();
