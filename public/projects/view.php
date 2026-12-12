<?php
declare(strict_types=1);

require_once dirname(__DIR__, 2) . '/includes/layout.php';
require_once dirname(__DIR__, 2) . '/includes/ledger.php';

require_login_page();
$projectId = (int) ($_GET['id'] ?? 0);
if ($projectId <= 0) {
    deny_access('Valid project ID is required.', 400);
}

$ctx = authorize_access([
    'roles' => ['client', 'freelancer', 'admin'],
    'project_id' => $projectId,
    'allow_invited' => true,
]);
$user = $ctx['user'];
$pdo = db();

$projStmt = $pdo->prepare(
    'SELECT p.*, c.name AS client_name, c.email AS client_email,
            f.name AS freelancer_name, f.email AS freelancer_email,
            e.total_deposited, e.locked_amount, e.released_amount, e.refunded_amount
     FROM projects p
     INNER JOIN users c ON c.id = p.client_id
     LEFT JOIN users f ON f.id = p.freelancer_id
     LEFT JOIN escrow_accounts e ON e.project_id = p.id
     WHERE p.id = :pid
     LIMIT 1'
);
$projStmt->execute([':pid' => $projectId]);
$project = $projStmt->fetch();

if (!$project) {
    deny_access('Project not found.', 404);
}

$msStmt = $pdo->prepare('SELECT * FROM milestones WHERE project_id = :pid ORDER BY deadline_utc ASC, id ASC');
$msStmt->execute([':pid' => $projectId]);
$milestones = $msStmt->fetchAll();

$milestoneIds = array_map(static fn($m) => (int) $m['id'], $milestones);
$submissionsByMs = [];
$attachmentsBySub = [];

if (!empty($milestoneIds)) {
    $ph = implode(',', array_fill(0, count($milestoneIds), '?'));
    $subStmt = $pdo->prepare(
        "SELECT ms.*, u.name AS freelancer_name
         FROM milestone_submissions ms
         INNER JOIN users u ON u.id = ms.freelancer_id
         WHERE ms.milestone_id IN ($ph)
         ORDER BY ms.version_no DESC, ms.id DESC"
    );
    $subStmt->execute($milestoneIds);
    $submissions = $subStmt->fetchAll();

    $subIds = [];
    foreach ($submissions as $sub) {
        $submissionsByMs[(int) $sub['milestone_id']][] = $sub;
        $subIds[] = (int) $sub['id'];
    }

    if (!empty($subIds)) {
        $sph = implode(',', array_fill(0, count($subIds), '?'));
        $attStmt = $pdo->prepare("SELECT * FROM submission_attachments WHERE submission_id IN ($sph) ORDER BY id ASC");
        $attStmt->execute($subIds);
        foreach ($attStmt->fetchAll() as $att) {
            $attachmentsBySub[(int) $att['submission_id']][] = $att;
        }
    }
}

$dispStmt = $pdo->prepare(
    'SELECT d.*, m.title AS milestone_title
     FROM disputes d
     INNER JOIN milestones m ON m.id = d.milestone_id
     WHERE d.project_id = :pid
     ORDER BY d.id DESC'
);
$dispStmt->execute([':pid' => $projectId]);
$disputes = $dispStmt->fetchAll();

$disputesByMs = [];
$activeDisputes = [];
foreach ($disputes as $d) {
    $mid = (int) $d['milestone_id'];
    if (!isset($disputesByMs[$mid])) {
        $disputesByMs[$mid] = $d;
    }
    if (in_array($d['status'], ['OPEN', 'UNDER_REVIEW'], true)) {
        $activeDisputes[] = $d;
    }
}

$txStmt = $pdo->prepare(
    'SELECT t.*, u.name AS actor_name
     FROM transactions t
     INNER JOIN users u ON u.id = t.actor_id
     WHERE t.project_id = :pid
     ORDER BY t.id DESC'
);
$txStmt->execute([':pid' => $projectId]);
$transactions = $txStmt->fetchAll();

// Exact integer-paise Conservation of Money computation
$totalBudgetPaise = to_paise((string) $project['total_budget']);
$paidPaise = 0;
$lockedNonDisputedPaise = 0;
$disputedPaise = 0;
$unfundedPaise = 0;
$milestonesSumPaise = 0;

foreach ($milestones as $ms) {
    $amtP = to_paise((string) $ms['amount']);
    $milestonesSumPaise += $amtP;
    if (in_array($ms['status'], ['PAID', 'RESOLVED'], true)) {
        $paidPaise += $amtP;
    } elseif ($ms['status'] === 'DISPUTED') {
        $disputedPaise += $amtP;
    } elseif ($ms['status'] === 'PENDING') {
        $unfundedPaise += $amtP;
    } else {
        $lockedNonDisputedPaise += $amtP;
    }
}

$denom = max(1, $totalBudgetPaise);
$paidPct = round(($paidPaise / $denom) * 100, 2);
$lockedPct = round(($lockedNonDisputedPaise / $denom) * 100, 2);
$disputedPct = round(($disputedPaise / $denom) * 100, 2);
$unfundedPct = max(0, round(100 - $paidPct - $lockedPct - $disputedPct, 2));
$parityMatched = ($milestonesSumPaise === $totalBudgetPaise);
$contractCode = 'HNR-2026-' . str_pad((string) $project['id'], 4, '0', STR_PAD_LEFT);

// Determine initial active milestone in stepper
$requestedMsId = (int) ($_GET['ms'] ?? 0);
$selectedMsId = 0;
if ($requestedMsId > 0 && in_array($requestedMsId, $milestoneIds, true)) {
    $selectedMsId = $requestedMsId;
} else {
    $priorityOrder = ['SUBMITTED', 'UNDER_REVIEW', 'DISPUTED', 'REVISION_REQUESTED', 'IN_PROGRESS', 'FUNDED', 'APPROVED', 'PENDING'];
    foreach ($priorityOrder as $st) {
        foreach ($milestones as $ms) {
            if ($ms['status'] === $st) {
                $selectedMsId = (int) $ms['id'];
                break 2;
            }
        }
    }
    if ($selectedMsId === 0 && !empty($milestones)) {
        $selectedMsId = (int) $milestones[0]['id'];
    }
}

render_header('Project: ' . $project['title']);
?>

<!-- Project Overview & Conservation of Money Card -->
<section class="card">
    <div class="overview-top">
        <div>
            <div class="btn-row" style="margin-bottom: 0.45rem;">
                <h1><?= e($project['title']) ?></h1>
                <?= render_status_badge($project['status']) ?>
            </div>
            <p class="mono text-xs text-muted" style="margin-bottom: 0.45rem;">
                Assigned Freelancer: <strong><?= e($project['freelancer_name'] ?? 'Unassigned') ?></strong>
                &nbsp;·&nbsp;
                Contract ID: <strong><?= e($contractCode) ?></strong>
            </p>
            <p class="text-sm text-secondary" style="max-width: 68ch; margin-bottom: 0;"><?= e($project['description']) ?></p>
        </div>

        <div class="overview-stats">
            <div>
                <div class="metric-label">TOTAL BUDGET</div>
                <div class="metric-value"><?= e(format_inr($project['total_budget'])) ?></div>
            </div>
            <div>
                <div class="metric-label">ESCROW LOCKED</div>
                <div class="metric-value"><?= e(format_inr($project['locked_amount'] ?? '0.00')) ?></div>
            </div>
            <div>
                <div class="metric-label">RELEASED PAID</div>
                <div class="metric-value"><?= e(format_inr($project['released_amount'] ?? '0.00')) ?></div>
            </div>
        </div>
    </div>

    <hr class="overview-divider">

    <div class="conservation-head">
        <span class="mono text-xs"><strong>CONSERVATION OF MONEY</strong></span>
        <span class="status-badge <?= $parityMatched ? 'status-paid' : 'status-disputed' ?>">
            <?= $parityMatched ? '100% BUDGET PARITY' : 'PARITY CHECK REQUIRED' ?>
        </span>
    </div>

    <div class="conservation-bar" role="img" aria-label="Budget Conservation Breakdown">
        <?php if ($paidPaise > 0): ?>
            <div class="seg-paid" style="width: <?= $paidPct ?>%;" title="Paid: <?= e(format_inr($paidPaise, true)) ?>"></div>
        <?php endif; ?>
        <?php if ($lockedNonDisputedPaise > 0): ?>
            <div class="seg-locked" style="width: <?= $lockedPct ?>%;" title="Locked: <?= e(format_inr($lockedNonDisputedPaise, true)) ?>"></div>
        <?php endif; ?>
        <?php if ($disputedPaise > 0): ?>
            <div class="seg-disputed" style="width: <?= $disputedPct ?>%;" title="Disputed: <?= e(format_inr($disputedPaise, true)) ?>"></div>
        <?php endif; ?>
        <?php if ($unfundedPaise > 0): ?>
            <div class="seg-unfunded" style="width: <?= $unfundedPct ?>%;" title="Unfunded: <?= e(format_inr($unfundedPaise, true)) ?>"></div>
        <?php endif; ?>
    </div>

    <div class="conservation-legend">
        <span class="legend-item">
            <span class="legend-swatch" style="background: #C7F464;"></span>
            <span>Paid <?= e(format_inr($paidPaise, true)) ?></span>
        </span>
        <span class="legend-item">
            <span class="legend-swatch" style="background: #FFB800;"></span>
            <span>Locked <?= e(format_inr($lockedNonDisputedPaise, true)) ?></span>
        </span>
        <?php if ($disputedPaise > 0): ?>
            <span class="legend-item">
                <span class="legend-swatch" style="background: #FF5A36;"></span>
                <span>Disputed <?= e(format_inr($disputedPaise, true)) ?></span>
            </span>
        <?php endif; ?>
        <span class="legend-item">
            <span class="legend-swatch" style="background: #E5E7EB;"></span>
            <span>Unfunded <?= e(format_inr($unfundedPaise, true)) ?></span>
        </span>
    </div>
</section>

<?php if (!empty($activeDisputes)): ?>
<section class="flash-stack">
    <?php foreach ($activeDisputes as $ad): ?>
        <div class="flash-alert flash-error" style="justify-content: space-between; flex-wrap: wrap;">
            <span style="display: inline-flex; align-items: center; gap: 0.5rem;">
                <?= render_svg_icon('alert', 16) ?>
                <span>
                    <strong>Active Dispute #<?= (int) $ad['id'] ?></strong> on "<?= e($ad['milestone_title']) ?>"
                    (<?= e(format_inr($ad['disputed_amount'])) ?> frozen) — <?= e($ad['status']) ?>
                </span>
            </span>
            <a href="<?= e(public_url('disputes/view.php?id=' . (int) $ad['id'])) ?>" class="btn btn-danger btn-sm">Open Dispute Thread</a>
        </div>
    <?php endforeach; ?>
</section>
<?php endif; ?>

<!-- Horizontal 4-Step Milestone Stepper -->
<div class="milestone-stepper" id="projectMilestoneStepper" aria-label="Milestone Stepper">
    <?php foreach ($milestones as $idx => $ms): ?>
        <?php
        $msId = (int) $ms['id'];
        $isSelected = ($msId === $selectedMsId);
        ?>
        <button type="button"
                class="step-node <?= $isSelected ? 'is-selected' : '' ?>"
                data-select-milestone="<?= $msId ?>">
            <div class="step-node-head">
                <span class="step-index">STEP <?= sprintf('%02d', $idx + 1) ?></span>
                <?= render_status_badge($ms['status']) ?>
            </div>
            <div class="step-title"><?= e($ms['title']) ?></div>
            <div class="step-amount"><?= e(format_inr($ms['amount'])) ?></div>
            <div class="step-meta mono">Due <?= e(format_utc($ms['deadline_utc'])) ?></div>
        </button>
    <?php endforeach; ?>
</div>

<!-- 2-Column Workspace: Left ~64% Active Milestone / Right ~36% Instant Escrow Top-Up Gateway -->
<div class="workspace-grid">
    <div class="workspace-main">
        <?php foreach ($milestones as $idx => $ms): ?>
            <?php
            $msId = (int) $ms['id'];
            $isSelected = ($msId === $selectedMsId);
            $subs = $submissionsByMs[$msId] ?? [];
            $nextVer = count($subs) + 1;
            $msDispute = $disputesByMs[$msId] ?? null;
            $canDispute = ($project['status'] === 'ACTIVE')
                && in_array($user['role'], ['client', 'freelancer'], true)
                && in_array($ms['status'], ['FUNDED', 'IN_PROGRESS', 'SUBMITTED', 'UNDER_REVIEW', 'REVISION_REQUESTED'], true);
            $panelLabel = $user['role'] === 'freelancer'
                ? 'ACTIVE MILESTONE WORKSPACE'
                : (in_array($ms['status'], ['SUBMITTED', 'UNDER_REVIEW', 'REVISION_REQUESTED', 'APPROVED', 'PAID'], true)
                    ? 'ACTIVE MILESTONE DELIVERABLE REVIEW'
                    : 'MILESTONE ESCROW ACTION');
            $sealClass = in_array($ms['status'], ['PAID', 'RESOLVED'], true)
                ? 'is-paid'
                : ($ms['status'] === 'DISPUTED' ? 'is-disputed' : '');
            $sealLabel = in_array($ms['status'], ['PAID', 'RESOLVED'], true)
                ? 'SETTLED PAID // ' . format_inr($ms['amount'])
                : ($ms['status'] === 'DISPUTED'
                    ? 'DISPUTE FROZEN // ' . format_inr($ms['amount'])
                    : ($ms['status'] === 'PENDING'
                        ? 'PENDING LOCK // ' . format_inr($ms['amount'])
                        : 'ESCROW LOCKED // ' . format_inr($ms['amount'])));
            $pinnedFeedback = '';
            $pinnedVer = 0;
            foreach ($subs as $sItem) {
                if (!empty($sItem['review_feedback'])) {
                    $pinnedFeedback = (string) $sItem['review_feedback'];
                    $pinnedVer = (int) $sItem['version_no'];
                    break;
                }
            }
            ?>
            <section class="card milestone-panel <?= $isSelected ? 'is-active' : '' ?>"
                     id="milestone-panel-<?= $msId ?>"
                     data-milestone-panel="<?= $msId ?>">
                <?php if ($user['role'] === 'freelancer'): ?>
                    <div class="fl-workspace-header">
                        <div>
                            <div class="btn-row" style="margin-bottom: 0.4rem;">
                                <span class="mono text-xs text-muted"><strong>ACTIVE MILESTONE WORKSPACE</strong></span>
                                <?= render_status_badge($ms['status']) ?>
                            </div>
                            <h2><?= sprintf('%02d', $idx + 1) ?> · <?= e(strtoupper($ms['title'])) ?> — <span class="mono"><?= e(format_inr($ms['amount'])) ?></span></h2>
                            <div class="mono text-xs text-muted">Deadline: <?= e(format_utc($ms['deadline_utc'])) ?></div>
                        </div>
                        <div class="stamp-seal <?= e($sealClass) ?>"><?= e($sealLabel) ?></div>
                    </div>

                    <div class="client-brief-box">
                        <div class="mono text-xs" style="font-weight: 700; margin-bottom: 0.3rem;">
                            CLIENT BRIEF · <?= e(strtoupper($project['title'])) ?>
                        </div>
                        <p class="text-sm" style="margin-bottom: 0;"><?= e($ms['description']) ?></p>
                        <?php if ($pinnedFeedback !== ''): ?>
                            <div style="margin-top: 0.6rem; padding-top: 0.55rem; border-top: 1px dashed #141414;">
                                <span class="mono text-xs"><strong>V<?= $pinnedVer ?> REVISION FEEDBACK:</strong></span>
                                <span class="text-sm"><?= e($pinnedFeedback) ?></span>
                            </div>
                        <?php endif; ?>
                    </div>

                    <div style="margin-bottom: 1rem;">
                        <div class="conservation-head">
                            <span class="mono text-xs"><strong>PROJECT ESCROW CUSTODY</strong></span>
                            <span class="mono text-xs"><strong><?= e(format_inr($project['total_budget'])) ?> CONTRACT</strong></span>
                        </div>
                        <div class="conservation-bar" role="img" aria-label="Project Escrow Custody">
                            <?php if ($paidPaise > 0): ?><div class="seg-paid" style="width: <?= $paidPct ?>%;"></div><?php endif; ?>
                            <?php if ($lockedNonDisputedPaise > 0): ?><div class="seg-locked" style="width: <?= $lockedPct ?>%;"></div><?php endif; ?>
                            <?php if ($disputedPaise > 0): ?><div class="seg-disputed" style="width: <?= $disputedPct ?>%;"></div><?php endif; ?>
                            <?php if ($unfundedPaise > 0): ?><div class="seg-unfunded" style="width: <?= $unfundedPct ?>%;"></div><?php endif; ?>
                        </div>
                        <div class="conservation-legend">
                            <span class="legend-item"><span class="legend-swatch" style="background: #C7F464;"></span><span>Paid <?= number_format($paidPct, 0) ?>%</span></span>
                            <span class="legend-item"><span class="legend-swatch" style="background: #FFB800;"></span><span>Locked <?= number_format($lockedPct, 0) ?>%</span></span>
                            <?php if ($disputedPaise > 0): ?>
                                <span class="legend-item"><span class="legend-swatch" style="background: #FF5A36;"></span><span>Disputed <?= number_format($disputedPct, 0) ?>%</span></span>
                            <?php endif; ?>
                            <span class="legend-item"><span class="legend-swatch" style="background: repeating-linear-gradient(-45deg, #E5E7EB, #E5E7EB 4px, #F3F4F6 4px, #F3F4F6 8px);"></span><span>Unfunded <?= number_format($unfundedPct, 0) ?>%</span></span>
                        </div>
                    </div>
                <?php else: ?>
                    <div class="card-header">
                        <div>
                            <div class="btn-row" style="margin-bottom: 0.35rem;">
                                <span class="mono text-xs text-muted"><?= e($panelLabel) ?> · STEP <?= sprintf('%02d', $idx + 1) ?></span>
                                <?= render_status_badge($ms['status']) ?>
                            </div>
                            <h2><?= e($ms['title']) ?></h2>
                            <p class="text-sm text-secondary" style="margin-bottom: 0;"><?= e($ms['description']) ?></p>
                        </div>
                        <div style="text-align: right;">
                            <div class="mono amount" style="font-size: 1.3rem; font-weight: 700;"><?= e(format_inr($ms['amount'])) ?></div>
                            <div class="mono text-xs text-muted">Deadline: <?= e(format_utc($ms['deadline_utc'])) ?></div>
                            <?php if (!empty($ms['paid_at'])): ?>
                                <div class="mono text-xs text-muted">Settled: <?= e(format_utc($ms['paid_at'])) ?></div>
                            <?php endif; ?>
                        </div>
                    </div>
                <?php endif; ?>

                <?php if ($msDispute): ?>
                    <div class="btn-row" style="margin-bottom: 1rem;">
                        <a href="<?= e(public_url('disputes/view.php?id=' . (int) $msDispute['id'])) ?>" class="btn btn-secondary btn-sm">
                            <?= render_svg_icon('scale', 14) ?>
                            <span>View Dispute Thread #<?= (int) $msDispute['id'] ?> (<?= e($msDispute['status']) ?>)</span>
                        </a>
                    </div>
                <?php endif; ?>

                <!-- Deliverable Submissions with Clickable Version Pills & File Manifest -->
                <?php if (!empty($subs)): ?>
                    <div class="version-tabs" role="tablist" aria-label="Submission Versions">
                        <?php foreach ($subs as $sIdx => $sub): ?>
                            <?php
                            $vNo = (int) $sub['version_no'];
                            $isLatest = ($sIdx === 0);
                            $vLabel = $isLatest
                                ? sprintf('v%d · Latest Submission', $vNo)
                                : sprintf('v%d · %s', $vNo, status_meta($sub['status'])['label']);
                            ?>
                            <button type="button"
                                    class="version-pill <?= $isLatest ? 'is-active' : '' ?>"
                                    data-sub-tab="<?= $msId ?>-<?= $vNo ?>">
                                <?= e($vLabel) ?>
                            </button>
                        <?php endforeach; ?>
                    </div>

                    <?php
                    // Find prior feedback if latest submission is a revision follow-up
                    $priorFeedback = '';
                    $priorFeedbackVer = 0;
                    foreach ($subs as $sIdx => $subItem) {
                        if ($sIdx > 0 && !empty($subItem['review_feedback'])) {
                            $priorFeedback = (string) $subItem['review_feedback'];
                            $priorFeedbackVer = (int) $subItem['version_no'];
                            break;
                        }
                    }
                    ?>

                    <?php foreach ($subs as $sIdx => $sub): ?>
                        <?php
                        $vNo = (int) $sub['version_no'];
                        $isLatest = ($sIdx === 0);
                        $atts = $attachmentsBySub[(int) $sub['id']] ?? [];
                        ?>
                        <div class="submission-pane <?= $isLatest ? 'is-active' : '' ?>"
                             data-sub-pane="<?= $msId ?>-<?= $vNo ?>">
                            <?php if ($isLatest && $priorFeedback !== ''): ?>
                                <div class="feedback-callout">
                                    <div class="mono text-xs" style="font-weight: 700; margin-bottom: 0.25rem;">
                                        V<?= $priorFeedbackVer ?> CLIENT FEEDBACK ADDRESSED
                                    </div>
                                    <div class="text-sm"><?= e($priorFeedback) ?></div>
                                </div>
                            <?php endif; ?>

                            <?php if (!empty($sub['review_feedback'])): ?>
                                <div class="feedback-callout">
                                    <div class="mono text-xs" style="font-weight: 700; margin-bottom: 0.25rem;">
                                        V<?= $vNo ?> CLIENT REVIEW FEEDBACK
                                    </div>
                                    <div class="text-sm"><?= e($sub['review_feedback']) ?></div>
                                </div>
                            <?php endif; ?>

                            <div class="milestone-builder-row" style="margin-bottom: 0.9rem;">
                                <div class="btn-row" style="justify-content: space-between; margin-bottom: 0.4rem;">
                                    <span class="mono text-xs"><strong>DELIVERABLE v<?= $vNo ?></strong> · <?= e($sub['freelancer_name']) ?></span>
                                    <span class="mono text-xs text-muted"><?= e(format_utc($sub['submitted_at'])) ?></span>
                                </div>
                                <p class="text-sm" style="margin-bottom: 0;"><?= nl2br(e($sub['notes'])) ?></p>
                            </div>

                            <?php if (!empty($atts)): ?>
                                <div class="table-wrap" style="margin-bottom: 0.75rem;">
                                    <table class="data-table">
                                        <thead>
                                            <tr>
                                                <th>Artifact</th>
                                                <th>Size</th>
                                                <th>Action</th>
                                            </tr>
                                        </thead>
                                        <tbody>
                                            <?php foreach ($atts as $att): ?>
                                                <tr>
                                                    <td class="mono text-xs"><strong><?= e($att['original_name']) ?></strong></td>
                                                    <td class="mono text-xs"><?= number_format((int) $att['size_bytes'] / 1024, 1) ?> KB</td>
                                                    <td>
                                                        <a href="<?= e(public_url('download.php?type=submission&id=' . (int) $att['id'])) ?>" class="btn btn-secondary btn-sm">
                                                            <?= render_svg_icon('file', 13) ?>
                                                            <span>Download</span>
                                                        </a>
                                                    </td>
                                                </tr>
                                            <?php endforeach; ?>
                                        </tbody>
                                    </table>
                                </div>
                            <?php endif; ?>
                        </div>
                    <?php endforeach; ?>
                <?php else: ?>
                    <p class="text-sm text-muted">No deliverable submissions uploaded for this milestone yet.</p>
                <?php endif; ?>

                <hr class="tear-divider">

                <!-- Role-Specific Milestone Actions -->
                <?php if ($project['status'] === 'ACTIVE' && $user['role'] === 'client'): ?>
                    <?php if ($ms['status'] === 'PENDING'): ?>
                        <form method="post" action="<?= e(action_url('milestones/fund.php')) ?>" class="btn-row" data-idempotent-form data-confirm="Lock <?= e(format_inr($ms['amount'])) ?> from your wallet into escrow for <?= e($ms['title']) ?>?">
                            <?= csrf_field() ?>
                            <input type="hidden" name="milestone_id" value="<?= $msId ?>">
                            <button type="submit" class="btn btn-primary">
                                <?= render_svg_icon('lock', 15) ?>
                                <span>Fund Milestone (<?= e(format_inr($ms['amount'])) ?>)</span>
                            </button>
                        </form>
                    <?php elseif (in_array($ms['status'], ['SUBMITTED', 'UNDER_REVIEW', 'APPROVED'], true)): ?>
                        <div class="btn-row" style="margin-bottom: 0.85rem;">
                            <form method="post" action="<?= e(action_url('milestones/review.php')) ?>" class="inline-form" data-idempotent-form data-confirm="Approve deliverable and irrevocably release <?= e(format_inr($ms['amount'])) ?> to freelancer?">
                                <?= csrf_field() ?>
                                <input type="hidden" name="milestone_id" value="<?= $msId ?>">
                                <input type="hidden" name="decision" value="APPROVE_AND_RELEASE">
                                <input type="hidden" name="review_feedback" value="">
                                <button type="submit" class="btn btn-primary">
                                    <?= render_svg_icon('check', 15) ?>
                                    <span>Approve &amp; Release <?= e(format_inr($ms['amount'])) ?></span>
                                </button>
                            </form>

                            <?php if ($ms['status'] === 'SUBMITTED'): ?>
                                <form method="post" action="<?= e(action_url('milestones/review.php')) ?>" class="inline-form">
                                    <?= csrf_field() ?>
                                    <input type="hidden" name="milestone_id" value="<?= $msId ?>">
                                    <input type="hidden" name="decision" value="UNDER_REVIEW">
                                    <button type="submit" class="btn btn-secondary">Mark Under Review</button>
                                </form>
                            <?php endif; ?>
                        </div>

                        <?php if (in_array($ms['status'], ['SUBMITTED', 'UNDER_REVIEW'], true)): ?>
                            <details style="margin-bottom: 0.75rem;">
                                <summary class="btn btn-secondary btn-sm" style="display: inline-flex; list-style: none;">Request Revision</summary>
                                <div class="milestone-builder-row" style="margin-top: 0.65rem;">
                                    <form method="post" action="<?= e(action_url('milestones/review.php')) ?>" class="form-stack">
                                        <?= csrf_field() ?>
                                        <input type="hidden" name="milestone_id" value="<?= $msId ?>">
                                        <input type="hidden" name="decision" value="REQUEST_REVISION">
                                        <div class="field">
                                            <label>Revision Feedback</label>
                                            <textarea class="textarea" name="review_feedback" required minlength="5" maxlength="3000" placeholder="Specify changes required before payout release..."></textarea>
                                        </div>
                                        <div>
                                            <button type="submit" class="btn btn-secondary btn-sm">Send Revision Request</button>
                                        </div>
                                    </form>
                                </div>
                            </details>
                        <?php endif; ?>
                    <?php endif; ?>
                <?php endif; ?>

                <?php if ($project['status'] === 'ACTIVE' && $user['role'] === 'freelancer'): ?>
                    <?php if ($ms['status'] === 'FUNDED'): ?>
                        <div class="deliverable-dropzone">
                            <div class="dropzone-head">
                                <span class="mono text-sm"><strong>Escrow Funded &amp; Locked</strong></span>
                                <span class="mono text-xs text-muted"><?= e(gmdate('Y-m-d H:i') . ' UTC') ?></span>
                            </div>
                            <p class="text-sm text-secondary">Funds are secured in neutral escrow custody. Start work to unlock deliverable uploads.</p>
                            <form method="post" action="<?= e(action_url('milestones/start.php')) ?>">
                                <?= csrf_field() ?>
                                <input type="hidden" name="milestone_id" value="<?= $msId ?>">
                                <button type="submit" class="btn btn-lime btn-block fl-drop-btn">Start Work on Milestone</button>
                            </form>
                        </div>
                    <?php elseif (in_array($ms['status'], ['IN_PROGRESS', 'REVISION_REQUESTED'], true)): ?>
                        <div class="deliverable-dropzone">
                            <div class="dropzone-head">
                                <span class="mono text-sm"><strong>Drop Deliverable Version v<?= $nextVer ?></strong></span>
                                <span class="mono text-xs text-muted"><?= e(gmdate('Y-m-d H:i') . ' UTC') ?></span>
                            </div>
                            <form method="post" action="<?= e(action_url('milestones/submit.php')) ?>" enctype="multipart/form-data" class="form-stack">
                                <?= csrf_field() ?>
                                <input type="hidden" name="milestone_id" value="<?= $msId ?>">
                                <div class="field">
                                    <label for="notes-<?= $msId ?>">Release Notes for Client Review</label>
                                    <textarea class="textarea" id="notes-<?= $msId ?>" name="notes" required minlength="5" maxlength="5000" placeholder="Describe completed work, build verification, and attached files..."></textarea>
                                </div>
                                <div class="dropzone-file-row">
                                    <label class="dropzone-file-pill">
                                        <?= render_svg_icon('upload', 14) ?>
                                        <span class="js-dropzone-file-label">Attach Deliverables (.pdf, .zip, .png, .txt)</span>
                                        <input id="files-<?= $msId ?>" type="file" name="attachments[]" multiple accept=".pdf,.png,.jpg,.jpeg,.zip,.txt,.md,.csv" class="js-dropzone-input">
                                    </label>
                                    <span class="mono text-xs text-muted">SHA-256 checksum verified</span>
                                </div>
                                <button type="submit" class="btn btn-lime btn-block fl-drop-btn">
                                    Drop Deliverable v<?= $nextVer ?> for Review
                                </button>
                            </form>
                        </div>
                    <?php endif; ?>
                <?php endif; ?>

                <?php if ($canDispute): ?>
                    <details id="dispute-box-<?= $msId ?>" style="margin-top: 0.75rem;">
                        <summary class="btn btn-danger btn-sm" style="display: inline-flex; list-style: none;">
                            <?= render_svg_icon('alert', 14) ?>
                            <span>Open Dispute</span>
                        </summary>
                        <div class="milestone-builder-row" style="margin-top: 0.75rem;">
                            <form method="post" action="<?= e(action_url('disputes/open.php')) ?>" enctype="multipart/form-data" class="form-stack" data-confirm="Open a formal dispute on <?= e($ms['title']) ?>? This freezes <?= e(format_inr($ms['amount'])) ?> until admin arbitration.">
                                <?= csrf_field() ?>
                                <input type="hidden" name="milestone_id" value="<?= $msId ?>">
                                <div class="form-grid-2">
                                    <div class="field">
                                        <label>Dispute Category</label>
                                        <select class="select" name="category" required>
                                            <option value="DELIVERABLE_QUALITY">Deliverable Quality Issue</option>
                                            <option value="MISSED_DEADLINE">Missed Deadline</option>
                                            <option value="SCOPE_DISAGREEMENT">Scope Disagreement</option>
                                            <option value="NON_RESPONSIVE">Party Non-Responsive</option>
                                            <option value="OTHER">Other</option>
                                        </select>
                                    </div>
                                    <div class="field">
                                        <label>Supporting Evidence (Optional)</label>
                                        <input class="input" type="file" name="attachments[]" multiple accept=".pdf,.png,.jpg,.jpeg,.zip,.txt,.md,.csv">
                                    </div>
                                </div>
                                <div class="field">
                                    <label>Detailed Reason</label>
                                    <textarea class="textarea" name="reason" required minlength="10" maxlength="5000" placeholder="Provide factual timeline and disputed deliverable specifics..."></textarea>
                                </div>
                                <div>
                                    <button type="submit" class="btn btn-danger btn-sm">Submit Formal Dispute</button>
                                </div>
                            </form>
                        </div>
                    </details>
                <?php endif; ?>
            </section>
        <?php endforeach; ?>
    </div>

    <!-- Right Column (~36%): Persistent Simulated Payment Gateway Top-Up (Client) or Summary -->
    <aside class="workspace-side">
        <?php if ($user['role'] === 'client'): ?>
            <section class="card" id="gatewayTopupCard">
                <div class="card-header">
                    <div>
                        <span class="mono text-xs text-muted">INSTANT ESCROW TOP-UP</span>
                        <h2 style="margin-top: 0.2rem;">Add Funds via Payment Gateway</h2>
                    </div>
                </div>

                <form method="post" action="<?= e(action_url('wallet/deposit.php')) ?>" id="gatewayDepositForm" class="form-stack" data-idempotent-form data-gateway-form>
                    <?= csrf_field() ?>
                    <input type="hidden" name="return_to" value="/public/projects/view.php?id=<?= (int) $project['id'] ?>">
                    <input type="hidden" name="gateway_method" value="UPI">
                    <input type="hidden" name="gateway_instrument" value="">

                    <div id="gwDepositError" class="flash-alert flash-error" style="display: none;"></div>

                    <div class="field">
                        <label for="gwDepositAmount">Amount (INR)</label>
                        <input class="input input-lg-mono" id="gwDepositAmount" type="number" name="amount" min="100" max="500000" step="0.01" required value="10000.00">
                        <div class="btn-row" style="margin-top: 0.35rem;">
                            <button type="button" class="btn btn-secondary btn-sm" data-preset-amount="5000.00">₹5,000</button>
                            <button type="button" class="btn btn-secondary btn-sm" data-preset-amount="10000.00">₹10,000</button>
                            <button type="button" class="btn btn-secondary btn-sm" data-preset-amount="25000.00">₹25,000</button>
                        </div>
                    </div>

                    <div class="gateway-tabs" role="tablist" aria-label="Payment Method">
                        <button type="button" class="gateway-tab is-active" data-gw-method="UPI">UPI</button>
                        <button type="button" class="gateway-tab" data-gw-method="CARD">Card</button>
                        <button type="button" class="gateway-tab" data-gw-method="NETBANKING">NetBanking</button>
                    </div>

                    <div class="gateway-panel is-active" data-gw-panel="UPI">
                        <div class="field">
                            <label for="gwUpiId">Verified UPI ID / VPA</label>
                            <input class="input mono" id="gwUpiId" type="text" value="finance@okaxis" placeholder="name@okaxis">
                        </div>
                    </div>

                    <div class="gateway-panel" data-gw-panel="CARD">
                        <div class="form-stack">
                            <div class="field">
                                <label for="gwCardNum">Card Number (Simulated)</label>
                                <input class="input mono" id="gwCardNum" type="text" value="4532 8810 2201 8891" maxlength="24">
                            </div>
                            <div class="form-grid-2">
                                <div class="field">
                                    <label for="gwCardExp">Expiry</label>
                                    <input class="input mono" id="gwCardExp" type="text" value="12/28" maxlength="5">
                                </div>
                                <div class="field">
                                    <label for="gwCardCvv">CVV</label>
                                    <input class="input mono" id="gwCardCvv" type="password" value="842" maxlength="4">
                                </div>
                            </div>
                        </div>
                    </div>

                    <div class="gateway-panel" data-gw-panel="NETBANKING">
                        <div class="field">
                            <label for="gwNetBank">Select Bank</label>
                            <select class="select" id="gwNetBank">
                                <option value="HDFC Bank">HDFC Bank</option>
                                <option value="ICICI Bank">ICICI Bank</option>
                                <option value="State Bank of India">State Bank of India</option>
                                <option value="Axis Bank">Axis Bank</option>
                                <option value="Kotak Mahindra Bank">Kotak Mahindra Bank</option>
                            </select>
                        </div>
                    </div>

                    <div id="gwDepositSteps" class="gateway-tracker">
                        <div class="gateway-tracker-title">LIVE VERIFICATION TRACKER</div>
                        <div class="gateway-steps">
                            <div id="gwDepStep1" class="gateway-step"><span>1. Order Created</span><span class="step-state">READY</span></div>
                            <div id="gwDepStep2" class="gateway-step"><span>2. UPI Auth Verified</span><span class="step-state">WAIT</span></div>
                            <div id="gwDepStep3" class="gateway-step"><span>3. Ledger Settled - UTR</span><span class="step-state">WAIT</span></div>
                        </div>
                        <div id="gwDepositReceipt" class="utr-receipt"></div>
                    </div>

                    <button type="submit" id="gwDepositSubmitBtn" class="btn btn-lime btn-block">
                        Confirm &amp; Credit ₹10,000.00
                    </button>
                </form>
            </section>
        <?php elseif ($user['role'] === 'freelancer'): ?>
            <section class="card" id="gatewayWithdrawCard">
                <div class="card-header">
                    <div>
                        <span class="mono text-xs text-muted">ZERO-FEE SETTLEMENT</span>
                        <h2 style="margin-top: 0.2rem;">Instant Payout Withdrawal</h2>
                    </div>
                </div>

                <form method="post"
                      action="<?= e(action_url('wallet/withdraw.php')) ?>"
                      id="gatewayWithdrawForm"
                      class="form-stack"
                      data-max-balance="<?= e((string) $user['available_balance']) ?>"
                      data-idempotent-form
                      data-gateway-form>
                    <?= csrf_field() ?>
                    <input type="hidden" name="return_to" value="/public/projects/view.php?id=<?= (int) $project['id'] ?>">
                    <input type="hidden" name="payout_method" value="UPI">

                    <div id="gwWithdrawError" class="flash-alert flash-error" style="display: none;"></div>

                    <div class="gateway-tabs" role="tablist" aria-label="Payout Method">
                        <button type="button" class="gateway-tab is-active" data-wd-method="UPI">UPI Instant</button>
                        <button type="button" class="gateway-tab" data-wd-method="IMPS">IMPS Bank</button>
                    </div>

                    <div class="field">
                        <label for="gwWithdrawDest" id="gwWithdrawDestLabel">Destination UPI ID</label>
                        <input class="input mono" id="gwWithdrawDest" type="text" name="destination" required placeholder="rohan@okicici">
                    </div>

                    <div class="field">
                        <label for="gwWithdrawAmount">Withdrawal Amount (INR)</label>
                        <input class="input input-lg-mono" id="gwWithdrawAmount" type="number" name="amount" min="1" step="0.01" required value="<?= e((string) ($user['available_balance'] > 0 ? $user['available_balance'] : '0.00')) ?>">
                    </div>

                    <div id="gwWithdrawSteps" class="settlement-tracker">
                        <div class="btn-row" style="justify-content: space-between; margin-bottom: 0.45rem;">
                            <span class="gateway-tracker-title" style="margin-bottom: 0;">SETTLEMENT TRACKER</span>
                            <span class="mono text-xs text-muted" id="gwWithdrawUtcClock">--:--:-- UTC</span>
                        </div>
                        <div class="gateway-steps">
                            <div id="gwWdStep1" class="gateway-step"><span>1. Wallet Lock Verified</span><span class="step-state">READY</span></div>
                            <div id="gwWdStep2" class="gateway-step"><span>2. IMPS/UPI Dispatched</span><span class="step-state">WAIT</span></div>
                            <div id="gwWdStep3" class="gateway-step"><span>3. Settled - UTR</span><span class="step-state">WAIT</span></div>
                        </div>
                        <div id="gwWithdrawReceipt" class="utr-receipt"></div>
                    </div>

                    <button type="submit" id="gwWithdrawSubmitBtn" class="btn btn-lime btn-block fl-drop-btn" <?= (float) $user['available_balance'] <= 0 ? 'disabled' : '' ?>>
                        Withdraw <?= e(format_inr($user['available_balance'])) ?> Now
                    </button>
                </form>
            </section>
        <?php else: ?>
            <section class="card">
                <div class="card-header">
                    <div>
                        <span class="mono text-xs text-muted">CONTRACT SUMMARY</span>
                        <h2 style="margin-top: 0.2rem;"><?= e($contractCode) ?></h2>
                    </div>
                </div>
                <div class="form-stack text-sm">
                    <div class="btn-row" style="justify-content: space-between;">
                        <span class="text-muted">Your Wallet</span>
                        <strong class="mono"><?= e(format_inr($user['available_balance'])) ?></strong>
                    </div>
                    <div class="btn-row" style="justify-content: space-between;">
                        <span class="text-muted">Client</span>
                        <strong><?= e($project['client_name']) ?></strong>
                    </div>
                    <div class="btn-row" style="justify-content: space-between;">
                        <span class="text-muted">Freelancer</span>
                        <strong><?= e($project['freelancer_name'] ?? 'Unassigned') ?></strong>
                    </div>
                    <div class="btn-row" style="justify-content: space-between;">
                        <span class="text-muted">Refunded</span>
                        <strong class="mono"><?= e(format_inr($project['refunded_amount'] ?? '0.00')) ?></strong>
                    </div>
                    <a href="<?= e(public_url('dashboard/index.php')) ?>" class="btn btn-secondary btn-sm btn-block">Return to Dashboard</a>
                </div>
            </section>
        <?php endif; ?>
    </aside>
</div>

<section class="card">
    <div class="card-header">
        <h2>Project Financial Transactions</h2>
        <span class="mono text-xs text-muted"><?= count($transactions) ?> RECORDS</span>
    </div>
    <?php if (empty($transactions)): ?>
        <p class="text-sm text-muted" style="margin-bottom: 0;">No escrow transactions recorded for this project yet.</p>
    <?php else: ?>
        <div class="table-wrap">
            <table class="data-table">
                <thead>
                    <tr>
                        <th>Reference</th>
                        <th>Type</th>
                        <th>Actor</th>
                        <th>Amount</th>
                        <th>Status</th>
                        <th>Timestamp (UTC)</th>
                    </tr>
                </thead>
                <tbody>
                    <?php foreach ($transactions as $tx): ?>
                        <tr>
                            <td class="mono"><?= e($tx['reference']) ?></td>
                            <td class="mono"><?= e($tx['type']) ?></td>
                            <td><?= e($tx['actor_name']) ?></td>
                            <td class="mono"><?= e(format_inr($tx['amount'])) ?></td>
                            <td class="mono"><?= e($tx['status']) ?></td>
                            <td class="mono text-xs"><?= e(format_utc($tx['created_at'])) ?></td>
                        </tr>
                    <?php endforeach; ?>
                </tbody>
            </table>
        </div>
    <?php endif; ?>
</section>

<script src="<?= e(asset_url('js/app.js')) ?>" defer></script>
<?php
render_footer();
