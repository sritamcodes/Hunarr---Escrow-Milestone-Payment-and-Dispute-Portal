<?php
declare(strict_types=1);

require_once dirname(__DIR__, 2) . '/includes/layout.php';

$user = require_login_page();
authorize_access(['roles' => ['client', 'freelancer', 'admin']]);
$pdo = db();

$notifStmt = $pdo->prepare(
    'SELECT id, title, body, link, is_read, created_at
     FROM notifications
     WHERE user_id = :uid
     ORDER BY created_at DESC, id DESC
     LIMIT 8'
);
$notifStmt->execute([':uid' => $user['id']]);
$notifications = $notifStmt->fetchAll();

render_header(ucfirst($user['role']) . ' Dashboard');
?>

<div class="page-header">
    <div>
        <span class="mono text-xs text-muted">PORTAL // <?= e(strtoupper($user['role'])) ?></span>
        <h1><?= e($user['name']) ?></h1>
        <p class="text-muted text-sm" style="margin-bottom: 0;">
            Signed in as <span class="mono"><?= e($user['email']) ?></span>
        </p>
    </div>
    <div class="btn-row">
        <?php if ($user['role'] === 'client'): ?>
            <button type="button" class="btn btn-lime" data-open-modal="gatewayDepositModal">
                <?= render_svg_icon('wallet', 15) ?>
                <span>+ Add Funds</span>
            </button>
            <a href="<?= e(public_url('projects/create.php')) ?>" class="btn btn-primary">
                <?= render_svg_icon('plus', 15) ?>
                <span>New Milestone Project</span>
            </a>
        <?php elseif ($user['role'] === 'freelancer'): ?>
            <button type="button" class="btn btn-primary" data-withdraw-trigger>
                <?= render_svg_icon('wallet', 15) ?>
                <span>Withdraw to Bank / UPI</span>
            </button>
        <?php else: ?>
            <a href="<?= e(public_url('admin/ledger.php')) ?>" class="btn btn-primary">
                <?= render_svg_icon('scale', 15) ?>
                <span>Open Forensic Ledger</span>
            </a>
        <?php endif; ?>
    </div>
</div>

<?php if ($user['role'] === 'client'): ?>
    <?php
    $projStmt = $pdo->prepare(
        'SELECT p.*, u.name AS freelancer_name, u.email AS freelancer_email,
                e.total_deposited, e.locked_amount, e.released_amount, e.refunded_amount,
                (SELECT pi.status FROM project_invitations pi WHERE pi.project_id = p.id ORDER BY pi.id DESC LIMIT 1) AS invitation_status
         FROM projects p
         LEFT JOIN users u ON u.id = p.freelancer_id
         LEFT JOIN escrow_accounts e ON e.project_id = p.id
         WHERE p.client_id = :cid
         ORDER BY p.created_at DESC, p.id DESC'
    );
    $projStmt->execute([':cid' => $user['id']]);
    $projects = $projStmt->fetchAll();

    $totalLockedPaise = 0;
    $totalReleasedPaise = 0;
    $activeCount = 0;
    $projectIds = [];
    foreach ($projects as $p) {
        $projectIds[] = (int) $p['id'];
        $totalLockedPaise += to_paise((string) ($p['locked_amount'] ?? '0.00'));
        $totalReleasedPaise += to_paise((string) ($p['released_amount'] ?? '0.00'));
        if ($p['status'] === 'ACTIVE') {
            $activeCount++;
        }
    }

    $milestonesByProject = [];
    if (!empty($projectIds)) {
        $placeholders = implode(',', array_fill(0, count($projectIds), '?'));
        $msStmt = $pdo->prepare(
            "SELECT * FROM milestones WHERE project_id IN ($placeholders) ORDER BY deadline_utc ASC, id ASC"
        );
        $msStmt->execute($projectIds);
        foreach ($msStmt->fetchAll() as $ms) {
            $milestonesByProject[(int) $ms['project_id']][] = $ms;
        }
    }

    $txStmt = $pdo->prepare(
        'SELECT * FROM transactions WHERE actor_id = :uid ORDER BY id DESC LIMIT 6'
    );
    $txStmt->execute([':uid' => $user['id']]);
    $recentTx = $txStmt->fetchAll();
    ?>

    <section class="metrics-grid">
        <div class="metric-card">
            <div class="metric-label">Available Wallet</div>
            <div class="metric-value"><?= e(format_inr($user['available_balance'])) ?></div>
            <div class="metric-sub">Deposit via gateway to fund escrow</div>
        </div>
        <div class="metric-card">
            <div class="metric-label">Locked in Escrow</div>
            <div class="metric-value"><?= e(format_inr($totalLockedPaise, true)) ?></div>
            <div class="metric-sub">Held across client projects</div>
        </div>
        <div class="metric-card">
            <div class="metric-label">Released Payouts</div>
            <div class="metric-value"><?= e(format_inr($totalReleasedPaise, true)) ?></div>
            <div class="metric-sub">Settled to freelancers</div>
        </div>
        <div class="metric-card">
            <div class="metric-label">Active Projects</div>
            <div class="metric-value"><?= $activeCount ?></div>
            <div class="metric-sub"><?= count($projects) ?> total contracts</div>
        </div>
    </section>

    <?php if (empty($projects)): ?>
        <section class="card">
            <h2>No Projects Yet</h2>
            <p class="text-muted">Deposit funds via the simulated payment gateway and create a milestone-backed project.</p>
            <div class="btn-row">
                <button type="button" class="btn btn-lime btn-sm" data-open-modal="gatewayDepositModal">+ Add Funds</button>
                <a href="<?= e(public_url('projects/create.php')) ?>" class="btn btn-primary btn-sm">Create First Project</a>
            </div>
        </section>
    <?php else: ?>
        <?php foreach ($projects as $project): ?>
            <?php
            $msList = $milestonesByProject[(int) $project['id']] ?? [];
            $contractCode = 'HNR-2026-' . str_pad((string) $project['id'], 4, '0', STR_PAD_LEFT);
            ?>
            <section class="card">
                <div class="overview-top">
                    <div>
                        <div class="btn-row" style="margin-bottom: 0.4rem;">
                            <h2><?= e($project['title']) ?></h2>
                            <?= render_status_badge($project['status']) ?>
                        </div>
                        <p class="mono text-xs text-muted" style="margin-bottom: 0.35rem;">
                            Assigned Freelancer: <strong><?= e($project['freelancer_name'] ?? 'Unassigned') ?></strong>
                            &nbsp;·&nbsp;
                            Contract ID: <strong><?= e($contractCode) ?></strong>
                        </p>
                        <p class="text-sm text-secondary" style="margin-bottom: 0;"><?= e($project['description']) ?></p>
                    </div>
                    <div class="overview-stats">
                        <div>
                            <div class="metric-label">TOTAL BUDGET</div>
                            <div class="metric-value" style="font-size: 1.15rem;"><?= e(format_inr($project['total_budget'])) ?></div>
                        </div>
                        <div>
                            <div class="metric-label">ESCROW LOCKED</div>
                            <div class="metric-value" style="font-size: 1.15rem;"><?= e(format_inr($project['locked_amount'] ?? '0.00')) ?></div>
                        </div>
                        <div>
                            <div class="metric-label">RELEASED PAID</div>
                            <div class="metric-value" style="font-size: 1.15rem;"><?= e(format_inr($project['released_amount'] ?? '0.00')) ?></div>
                        </div>
                    </div>
                </div>

                <hr class="overview-divider">

                <div class="milestone-stepper" style="margin-bottom: 0.9rem;" aria-label="Project Milestones">
                    <?php foreach ($msList as $idx => $ms): ?>
                        <a href="<?= e(public_url('projects/view.php?id=' . (int) $project['id'] . '&ms=' . (int) $ms['id'])) ?>" class="step-node">
                            <div class="step-node-head">
                                <span class="step-index">STEP <?= sprintf('%02d', $idx + 1) ?></span>
                                <?= render_status_badge($ms['status']) ?>
                            </div>
                            <div class="step-title"><?= e($ms['title']) ?></div>
                            <div class="step-amount"><?= e(format_inr($ms['amount'])) ?></div>
                            <div class="step-meta mono">Due <?= e(format_utc($ms['deadline_utc'])) ?></div>
                        </a>
                    <?php endforeach; ?>
                </div>

                <div class="btn-row" style="justify-content: flex-end;">
                    <a href="<?= e(public_url('projects/view.php?id=' . (int) $project['id'])) ?>" class="btn btn-primary btn-sm">
                        Open Project Workspace
                    </a>
                </div>
            </section>
        <?php endforeach; ?>
    <?php endif; ?>

    <?php if (!empty($recentTx)): ?>
        <section class="card">
            <div class="card-header">
                <h2>Recent Wallet &amp; Escrow Activity</h2>
                <span class="mono text-xs text-muted">LATEST <?= count($recentTx) ?></span>
            </div>
            <div class="table-wrap">
                <table class="data-table">
                    <thead>
                        <tr>
                            <th>Reference / UTR</th>
                            <th>Type</th>
                            <th>Amount</th>
                            <th>Status</th>
                            <th>UTC</th>
                        </tr>
                    </thead>
                    <tbody>
                        <?php foreach ($recentTx as $tx): ?>
                            <tr>
                                <td class="mono"><?= e($tx['reference']) ?></td>
                                <td class="mono text-xs"><?= e($tx['type']) ?></td>
                                <td class="mono"><?= e(format_inr($tx['amount'])) ?></td>
                                <td class="mono"><?= e($tx['status']) ?></td>
                                <td class="mono text-xs"><?= e(format_utc($tx['created_at'])) ?></td>
                            </tr>
                        <?php endforeach; ?>
                    </tbody>
                </table>
            </div>
        </section>
    <?php endif; ?>

    <!-- Client Payment Gateway Modal -->
    <div class="modal-backdrop <?= !empty($_GET['topup']) ? 'is-open' : '' ?>" id="gatewayDepositModal" role="dialog" aria-modal="true" aria-labelledby="gwDepTitle">
        <div class="modal-dialog">
            <div class="modal-header">
                <div>
                    <span class="mono text-xs text-muted">INSTANT ESCROW TOP-UP</span>
                    <h2 id="gwDepTitle" style="margin-top: 0.2rem;">Add Funds via Payment Gateway</h2>
                </div>
                <button type="button" class="btn btn-secondary btn-sm" data-close-modal>Close</button>
            </div>

            <form method="post" action="<?= e(action_url('wallet/deposit.php')) ?>" id="gatewayDepositForm" class="form-stack" data-idempotent-form data-gateway-form>
                <?= csrf_field() ?>
                <input type="hidden" name="return_to" value="/public/dashboard/index.php">
                <input type="hidden" name="gateway_method" value="UPI">
                <input type="hidden" name="gateway_instrument" value="">

                <div id="gwDepositError" class="flash-alert flash-error" style="display: none;"></div>

                <div class="field">
                    <label for="gwDepositAmount">Amount (₹100 – ₹5,00,000)</label>
                    <input class="input input-lg-mono" id="gwDepositAmount" type="number" name="amount" min="100" max="500000" step="0.01" required value="10000.00">
                    <div class="btn-row" style="margin-top: 0.35rem;">
                        <button type="button" class="btn btn-secondary btn-sm" data-preset-amount="5000.00">₹5,000</button>
                        <button type="button" class="btn btn-secondary btn-sm" data-preset-amount="10000.00">₹10,000</button>
                        <button type="button" class="btn btn-secondary btn-sm" data-preset-amount="25000.00">₹25,000</button>
                        <button type="button" class="btn btn-secondary btn-sm" data-preset-amount="50000.00">₹50,000</button>
                    </div>
                </div>

                <div class="gateway-tabs">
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
                                <label for="gwCardExp">Expiry (MM/YY)</label>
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

                <div class="btn-row" style="justify-content: flex-end;">
                    <button type="button" class="btn btn-secondary" data-close-modal>Cancel</button>
                    <button type="submit" id="gwDepositSubmitBtn" class="btn btn-lime">Confirm &amp; Credit ₹10,000.00</button>
                </div>
            </form>
        </div>
    </div>

<?php elseif ($user['role'] === 'freelancer'): ?>
    <?php
    $invStmt = $pdo->prepare(
        'SELECT pi.id AS invitation_id, pi.status AS invitation_status, pi.invited_at,
                p.id AS project_id, p.title, p.description, p.total_budget, p.status AS project_status,
                c.name AS client_name, c.email AS client_email
         FROM project_invitations pi
         INNER JOIN projects p ON p.id = pi.project_id
         INNER JOIN users c ON c.id = p.client_id
         WHERE pi.freelancer_id = :fid AND pi.status = "PENDING"
         ORDER BY pi.invited_at DESC'
    );
    $invStmt->execute([':fid' => $user['id']]);
    $pendingInvitations = $invStmt->fetchAll();

    $projStmt = $pdo->prepare(
        'SELECT p.*, c.name AS client_name,
                e.total_deposited, e.locked_amount, e.released_amount, e.refunded_amount
         FROM projects p
         INNER JOIN users c ON c.id = p.client_id
         LEFT JOIN escrow_accounts e ON e.project_id = p.id
         WHERE p.freelancer_id = :fid AND p.status IN ("ACTIVE", "COMPLETED")
         ORDER BY p.created_at DESC, p.id DESC'
    );
    $projStmt->execute([':fid' => $user['id']]);
    $projects = $projStmt->fetchAll();

    $lockedEscrowPaise = 0;
    $assignedProjectIds = [];
    $projectIds = [];
    foreach ($projects as $p) {
        $pid = (int) $p['id'];
        $assignedProjectIds[] = $pid;
        $projectIds[] = $pid;
        $lockedEscrowPaise += to_paise((string) ($p['locked_amount'] ?? '0.00'));
    }
    foreach ($pendingInvitations as $inv) {
        $projectIds[] = (int) $inv['project_id'];
    }
    $projectIds = array_values(array_unique($projectIds));

    $milestonesByProject = [];
    $allMsIds = [];
    $fundedMilestonesCount = 0;
    $heldStatuses = ['FUNDED', 'IN_PROGRESS', 'SUBMITTED', 'UNDER_REVIEW', 'REVISION_REQUESTED', 'APPROVED', 'DISPUTED'];

    if (!empty($projectIds)) {
        $placeholders = implode(',', array_fill(0, count($projectIds), '?'));
        $msStmt = $pdo->prepare(
            "SELECT * FROM milestones WHERE project_id IN ($placeholders) ORDER BY deadline_utc ASC, id ASC"
        );
        $msStmt->execute($projectIds);
        foreach ($msStmt->fetchAll() as $ms) {
            $pid = (int) $ms['project_id'];
            $milestonesByProject[$pid][] = $ms;
            $allMsIds[] = (int) $ms['id'];
            if (in_array($pid, $assignedProjectIds, true) && in_array($ms['status'], $heldStatuses, true)) {
                $fundedMilestonesCount++;
            }
        }
    }

    $submissionsByMs = [];
    $attachmentsBySub = [];
    if (!empty($allMsIds)) {
        $mph = implode(',', array_fill(0, count($allMsIds), '?'));
        $subStmt = $pdo->prepare(
            "SELECT ms.*, u.name AS freelancer_name
             FROM milestone_submissions ms
             INNER JOIN users u ON u.id = ms.freelancer_id
             WHERE ms.milestone_id IN ($mph)
             ORDER BY ms.version_no DESC, ms.id DESC"
        );
        $subStmt->execute($allMsIds);
        $subIds = [];
        foreach ($subStmt->fetchAll() as $sub) {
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

    $disputesByMs = [];
    if (!empty($projectIds)) {
        $dph = implode(',', array_fill(0, count($projectIds), '?'));
        $dispStmt = $pdo->prepare("SELECT * FROM disputes WHERE project_id IN ($dph) ORDER BY id DESC");
        $dispStmt->execute($projectIds);
        foreach ($dispStmt->fetchAll() as $d) {
            $mid = (int) $d['milestone_id'];
            if (!isset($disputesByMs[$mid])) {
                $disputesByMs[$mid] = $d;
            }
        }
    }

    $wdStmt = $pdo->prepare(
        "SELECT * FROM transactions WHERE actor_id = :uid AND type = 'GATEWAY_WITHDRAWAL' ORDER BY id DESC LIMIT 6"
    );
    $wdStmt->execute([':uid' => $user['id']]);
    $recentWithdrawals = $wdStmt->fetchAll();

    $featuredInvite = $pendingInvitations[0] ?? null;
    $featuredProject = $projects[0] ?? null;
    ?>

    <!-- Top 3-Column Row -->
    <section class="fl-top-grid">
        <!-- Card 1: Escrow Locked For You -->
        <article class="fl-stat-card">
            <div class="fl-stat-head">
                <span class="mono text-xs text-muted"><strong>ESCROW LOCKED FOR YOU</strong></span>
                <span class="status-badge status-funded">CUSTODY GUARANTEED</span>
            </div>
            <div class="fl-stat-figure"><?= e(format_inr($lockedEscrowPaise, true)) ?></div>
            <div class="text-xs text-secondary">
                <strong><?= $fundedMilestonesCount ?></strong> funded milestone<?= $fundedMilestonesCount === 1 ? '' : 's' ?> held in neutral escrow custody
            </div>
        </article>

        <!-- Card 2: Available To Withdraw -->
        <article class="fl-stat-card">
            <div class="fl-stat-head">
                <span class="mono text-xs text-muted"><strong>AVAILABLE TO WITHDRAW</strong></span>
                <span class="status-badge status-paid">SETTLED READY</span>
            </div>
            <div class="fl-stat-figure"><?= e(format_inr($user['available_balance'])) ?></div>
            <div class="text-xs text-secondary">
                Cleared balance ready for instant UPI or IMPS payout
            </div>
        </article>

        <!-- Card 3: Perforated Gig Ticket -->
        <article class="gig-ticket">
            <?php if ($featuredInvite): ?>
                <?php $invMs = $milestonesByProject[(int) $featuredInvite['project_id']] ?? []; ?>
                <div>
                    <div class="fl-stat-head" style="margin-bottom: 0.45rem;">
                        <span class="status-badge status-review">NEW GIG INVITATION</span>
                        <span class="mono text-xs text-muted">INV-#<?= (int) $featuredInvite['invitation_id'] ?></span>
                    </div>
                    <h3 style="margin-bottom: 0.2rem;"><?= e($featuredInvite['title']) ?></h3>
                    <div class="text-xs text-secondary">
                        Client: <strong><?= e($featuredInvite['client_name']) ?></strong> · <?= e(mb_strimwidth($featuredInvite['description'], 0, 72, '...')) ?>
                    </div>
                </div>
                <div class="gig-ticket-stub">
                    <span class="mono text-xs"><strong><?= count($invMs) ?> MILESTONES · <?= e(format_inr($featuredInvite['total_budget'])) ?> TOTAL</strong></span>
                    <div class="btn-row">
                        <form method="post" action="<?= e(action_url('projects/respond_invitation.php')) ?>" class="inline-form">
                            <?= csrf_field() ?>
                            <input type="hidden" name="invitation_id" value="<?= (int) $featuredInvite['invitation_id'] ?>">
                            <input type="hidden" name="decision" value="ACCEPT">
                            <button type="submit" class="btn btn-lime btn-sm">Accept Gig</button>
                        </form>
                        <form method="post" action="<?= e(action_url('projects/respond_invitation.php')) ?>" class="inline-form">
                            <?= csrf_field() ?>
                            <input type="hidden" name="invitation_id" value="<?= (int) $featuredInvite['invitation_id'] ?>">
                            <input type="hidden" name="decision" value="DECLINE">
                            <button type="submit" class="btn btn-danger btn-sm">Decline</button>
                        </form>
                    </div>
                </div>
            <?php elseif ($featuredProject): ?>
                <?php
                $fpMs = $milestonesByProject[(int) $featuredProject['id']] ?? [];
                $fpCode = 'HNR-2026-' . str_pad((string) $featuredProject['id'], 4, '0', STR_PAD_LEFT);
                ?>
                <div>
                    <div class="fl-stat-head" style="margin-bottom: 0.45rem;">
                        <span class="status-badge status-paid">ACTIVE GIG</span>
                        <span class="mono text-xs text-muted"><?= e($fpCode) ?></span>
                    </div>
                    <h3 style="margin-bottom: 0.2rem;"><?= e($featuredProject['title']) ?></h3>
                    <div class="text-xs text-secondary">
                        Client: <strong><?= e($featuredProject['client_name']) ?></strong> · <?= e(mb_strimwidth($featuredProject['description'], 0, 72, '...')) ?>
                    </div>
                </div>
                <div class="gig-ticket-stub">
                    <span class="mono text-xs"><strong><?= count($fpMs) ?> MILESTONES · <?= e(format_inr($featuredProject['total_budget'])) ?> TOTAL</strong></span>
                    <a href="<?= e(public_url('projects/view.php?id=' . (int) $featuredProject['id'])) ?>" class="btn btn-lime btn-sm">Open Gig</a>
                </div>
            <?php else: ?>
                <div>
                    <div class="fl-stat-head" style="margin-bottom: 0.45rem;">
                        <span class="status-badge status-pending">GIG TICKET</span>
                        <span class="mono text-xs text-muted">STANDBY</span>
                    </div>
                    <h3 style="margin-bottom: 0.2rem;">No Assigned Gigs Yet</h3>
                    <div class="text-xs text-secondary">
                        Share <span class="mono"><strong><?= e($user['email']) ?></strong></span> with a client to receive a milestone contract.
                    </div>
                </div>
                <div class="gig-ticket-stub">
                    <span class="mono text-xs text-muted">0 MILESTONES · ₹0.00 TOTAL</span>
                </div>
            <?php endif; ?>
        </article>
    </section>

    <?php if (count($pendingInvitations) > 1): ?>
        <section class="card">
            <div class="card-header">
                <h2>Additional Pending Invitations (<?= count($pendingInvitations) - 1 ?>)</h2>
            </div>
            <?php foreach (array_slice($pendingInvitations, 1) as $inv): ?>
                <?php $invMs = $milestonesByProject[(int) $inv['project_id']] ?? []; ?>
                <div class="milestone-builder-row">
                    <div class="btn-row" style="justify-content: space-between;">
                        <div>
                            <span class="mono text-xs text-muted">INV-#<?= (int) $inv['invitation_id'] ?></span>
                            <h3><?= e($inv['title']) ?></h3>
                            <div class="text-xs text-secondary">Client: <?= e($inv['client_name']) ?> · <?= count($invMs) ?> milestones · <?= e(format_inr($inv['total_budget'])) ?></div>
                        </div>
                        <div class="btn-row">
                            <form method="post" action="<?= e(action_url('projects/respond_invitation.php')) ?>" class="inline-form">
                                <?= csrf_field() ?>
                                <input type="hidden" name="invitation_id" value="<?= (int) $inv['invitation_id'] ?>">
                                <input type="hidden" name="decision" value="ACCEPT">
                                <button type="submit" class="btn btn-lime btn-sm">Accept Gig</button>
                            </form>
                            <form method="post" action="<?= e(action_url('projects/respond_invitation.php')) ?>" class="inline-form">
                                <?= csrf_field() ?>
                                <input type="hidden" name="invitation_id" value="<?= (int) $inv['invitation_id'] ?>">
                                <input type="hidden" name="decision" value="DECLINE">
                                <button type="submit" class="btn btn-danger btn-sm">Decline</button>
                            </form>
                        </div>
                    </div>
                </div>
            <?php endforeach; ?>
        </section>
    <?php endif; ?>

    <!-- 2-Column Freelancer Workspace -->
    <div class="workspace-grid">
        <div class="workspace-main">
            <?php if (!$featuredProject): ?>
                <section class="card">
                    <div class="card-header">
                        <div>
                            <span class="mono text-xs text-muted">ACTIVE MILESTONE WORKSPACE</span>
                            <h2 style="margin-top: 0.25rem;">Awaiting Gig Acceptance</h2>
                        </div>
                    </div>
                    <p class="text-sm text-secondary" style="margin-bottom: 0;">
                        Once you accept a client project invitation, your active milestones, client briefs, escrow custody bar,
                        and deliverable dropzone will appear right here.
                    </p>
                </section>
            <?php else: ?>
                <?php
                $fpMs = $milestonesByProject[(int) $featuredProject['id']] ?? [];
                $fpBudgetPaise = to_paise((string) $featuredProject['total_budget']);
                $fpPaidP = 0;
                $fpLockedP = 0;
                $fpDispP = 0;
                $fpUnfP = 0;
                foreach ($fpMs as $mItem) {
                    $mAmtP = to_paise((string) $mItem['amount']);
                    if (in_array($mItem['status'], ['PAID', 'RESOLVED'], true)) {
                        $fpPaidP += $mAmtP;
                    } elseif ($mItem['status'] === 'DISPUTED') {
                        $fpDispP += $mAmtP;
                    } elseif ($mItem['status'] === 'PENDING') {
                        $fpUnfP += $mAmtP;
                    } else {
                        $fpLockedP += $mAmtP;
                    }
                }
                $fpDenom = max(1, $fpBudgetPaise);
                $fpPaidPct = round(($fpPaidP / $fpDenom) * 100, 2);
                $fpLockedPct = round(($fpLockedP / $fpDenom) * 100, 2);
                $fpDispPct = round(($fpDispP / $fpDenom) * 100, 2);
                $fpUnfPct = max(0, round(100 - $fpPaidPct - $fpLockedPct - $fpDispPct, 2));

                $activeMsId = 0;
                foreach (['REVISION_REQUESTED', 'IN_PROGRESS', 'FUNDED', 'SUBMITTED', 'UNDER_REVIEW', 'DISPUTED', 'PENDING'] as $prio) {
                    foreach ($fpMs as $mItem) {
                        if ($mItem['status'] === $prio) {
                            $activeMsId = (int) $mItem['id'];
                            break 2;
                        }
                    }
                }
                if ($activeMsId === 0 && !empty($fpMs)) {
                    $activeMsId = (int) $fpMs[0]['id'];
                }
                ?>

                <?php if (count($fpMs) > 1): ?>
                    <div class="milestone-stepper" id="projectMilestoneStepper" aria-label="Contract Milestones">
                        <?php foreach ($fpMs as $idx => $ms): ?>
                            <?php $msId = (int) $ms['id']; ?>
                            <button type="button"
                                    class="step-node <?= $msId === $activeMsId ? 'is-selected' : '' ?>"
                                    data-select-milestone="<?= $msId ?>">
                                <div class="step-node-head">
                                    <span class="step-index">STEP <?= sprintf('%02d', $idx + 1) ?></span>
                                    <?= render_status_badge($ms['status']) ?>
                                </div>
                                <div class="step-title"><?= e($ms['title']) ?></div>
                                <div class="step-amount"><?= e(format_inr($ms['amount'])) ?></div>
                            </button>
                        <?php endforeach; ?>
                    </div>
                <?php endif; ?>

                <?php foreach ($fpMs as $idx => $ms): ?>
                    <?php
                    $msId = (int) $ms['id'];
                    $subs = $submissionsByMs[$msId] ?? [];
                    $nextVer = count($subs) + 1;
                    $msDispute = $disputesByMs[$msId] ?? null;
                    $canDispute = ($featuredProject['status'] === 'ACTIVE')
                        && in_array($ms['status'], ['FUNDED', 'IN_PROGRESS', 'SUBMITTED', 'UNDER_REVIEW', 'REVISION_REQUESTED'], true);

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
                    <section class="card milestone-panel <?= $msId === $activeMsId ? 'is-active' : '' ?>"
                             id="milestone-panel-<?= $msId ?>"
                             data-milestone-panel="<?= $msId ?>">
                        <div class="fl-workspace-header">
                            <div>
                                <div class="btn-row" style="margin-bottom: 0.4rem;">
                                    <span class="mono text-xs text-muted"><strong>ACTIVE MILESTONE WORKSPACE</strong></span>
                                    <?= render_status_badge($ms['status']) ?>
                                </div>
                                <h2><?= sprintf('%02d', $idx + 1) ?> · <?= e(strtoupper($ms['title'])) ?> — <span class="mono"><?= e(format_inr($ms['amount'])) ?></span></h2>
                                <div class="mono text-xs text-muted">
                                    Due: <?= e(format_utc($ms['deadline_utc'])) ?> · Project #<?= (int) $featuredProject['id'] ?>
                                </div>
                            </div>
                            <div class="stamp-seal <?= e($sealClass) ?>"><?= e($sealLabel) ?></div>
                        </div>

                        <div class="client-brief-box">
                            <div class="mono text-xs" style="font-weight: 700; margin-bottom: 0.3rem;">
                                CLIENT BRIEF · <?= e(strtoupper($featuredProject['title'])) ?>
                            </div>
                            <p class="text-sm" style="margin-bottom: 0;"><?= e($ms['description']) ?></p>
                            <?php if ($pinnedFeedback !== ''): ?>
                                <div style="margin-top: 0.6rem; padding-top: 0.55rem; border-top: 1px dashed #141414;">
                                    <span class="mono text-xs"><strong>V<?= $pinnedVer ?> REVISION FEEDBACK:</strong></span>
                                    <span class="text-sm"><?= e($pinnedFeedback) ?></span>
                                </div>
                            <?php endif; ?>
                        </div>

                        <div>
                            <div class="conservation-head">
                                <span class="mono text-xs"><strong>PROJECT ESCROW CUSTODY</strong></span>
                                <span class="mono text-xs"><strong><?= e(format_inr($featuredProject['total_budget'])) ?> CONTRACT</strong></span>
                            </div>
                            <div class="conservation-bar" role="img" aria-label="Project Escrow Custody">
                                <?php if ($fpPaidP > 0): ?><div class="seg-paid" style="width: <?= $fpPaidPct ?>%;"></div><?php endif; ?>
                                <?php if ($fpLockedP > 0): ?><div class="seg-locked" style="width: <?= $fpLockedPct ?>%;"></div><?php endif; ?>
                                <?php if ($fpDispP > 0): ?><div class="seg-disputed" style="width: <?= $fpDispPct ?>%;"></div><?php endif; ?>
                                <?php if ($fpUnfP > 0): ?><div class="seg-unfunded" style="width: <?= $fpUnfPct ?>%;"></div><?php endif; ?>
                            </div>
                            <div class="conservation-legend">
                                <span class="legend-item"><span class="legend-swatch" style="background: #C7F464;"></span><span>Paid <?= number_format($fpPaidPct, 0) ?>%</span></span>
                                <span class="legend-item"><span class="legend-swatch" style="background: #FFB800;"></span><span>Locked <?= number_format($fpLockedPct, 0) ?>%</span></span>
                                <?php if ($fpDispP > 0): ?>
                                    <span class="legend-item"><span class="legend-swatch" style="background: #FF5A36;"></span><span>Disputed <?= number_format($fpDispPct, 0) ?>%</span></span>
                                <?php endif; ?>
                                <span class="legend-item"><span class="legend-swatch" style="background: repeating-linear-gradient(-45deg, #E5E7EB, #E5E7EB 4px, #F3F4F6 4px, #F3F4F6 8px);"></span><span>Unfunded <?= number_format($fpUnfPct, 0) ?>%</span></span>
                            </div>
                        </div>

                        <div class="deliverable-dropzone">
                            <div class="dropzone-head">
                                <span class="mono text-sm">
                                    <strong>
                                        <?php if (in_array($ms['status'], ['IN_PROGRESS', 'REVISION_REQUESTED'], true)): ?>
                                            Drop Deliverable Version v<?= $nextVer ?>
                                        <?php elseif ($ms['status'] === 'FUNDED'): ?>
                                            Escrow Locked — Ready to Start Work
                                        <?php else: ?>
                                            Deliverable Status: <?= e($ms['status']) ?>
                                        <?php endif; ?>
                                    </strong>
                                </span>
                                <span class="mono text-xs text-muted"><?= e(gmdate('Y-m-d H:i') . ' UTC') ?></span>
                            </div>

                            <?php if ($ms['status'] === 'FUNDED'): ?>
                                <p class="text-sm text-secondary">Funds are secured in neutral escrow custody. Start work to unlock deliverable uploads.</p>
                                <form method="post" action="<?= e(action_url('milestones/start.php')) ?>">
                                    <?= csrf_field() ?>
                                    <input type="hidden" name="milestone_id" value="<?= $msId ?>">
                                    <button type="submit" class="btn btn-lime btn-block fl-drop-btn">Start Work on Milestone</button>
                                </form>
                            <?php elseif (in_array($ms['status'], ['IN_PROGRESS', 'REVISION_REQUESTED'], true)): ?>
                                <form method="post" action="<?= e(action_url('milestones/submit.php')) ?>" enctype="multipart/form-data" class="form-stack">
                                    <?= csrf_field() ?>
                                    <input type="hidden" name="milestone_id" value="<?= $msId ?>">
                                    <div class="field">
                                        <label for="dash-notes-<?= $msId ?>">Release Notes for Client Review</label>
                                        <textarea class="textarea" id="dash-notes-<?= $msId ?>" name="notes" required minlength="5" maxlength="5000" placeholder="Summarize completed artifacts, verification steps, and revision fixes..."></textarea>
                                    </div>
                                    <div class="dropzone-file-row">
                                        <label class="dropzone-file-pill">
                                            <?= render_svg_icon('upload', 14) ?>
                                            <span class="js-dropzone-file-label">Attach Deliverables (.pdf, .zip, .png, .txt)</span>
                                            <input type="file" name="attachments[]" multiple accept=".pdf,.png,.jpg,.jpeg,.zip,.txt,.md,.csv" class="js-dropzone-input">
                                        </label>
                                        <span class="mono text-xs text-muted">SHA-256 checksum verified</span>
                                    </div>
                                    <button type="submit" class="btn btn-lime btn-block fl-drop-btn">
                                        Drop Deliverable v<?= $nextVer ?> for Review
                                    </button>
                                </form>
                            <?php elseif (!empty($subs)): ?>
                                <?php $latestSub = $subs[0]; $latestAtts = $attachmentsBySub[(int) $latestSub['id']] ?? []; ?>
                                <div class="text-sm" style="margin-bottom: 0.65rem;">
                                    <strong>v<?= (int) $latestSub['version_no'] ?> Notes:</strong> <?= e($latestSub['notes']) ?>
                                </div>
                                <?php if (!empty($latestAtts)): ?>
                                    <div class="btn-row">
                                        <?php foreach ($latestAtts as $att): ?>
                                            <a href="<?= e(public_url('download.php?type=submission&id=' . (int) $att['id'])) ?>" class="btn btn-secondary btn-sm">
                                                <?= render_svg_icon('file', 13) ?>
                                                <span><?= e($att['original_name']) ?> (<?= number_format((int) $att['size_bytes'] / 1024, 1) ?> KB)</span>
                                            </a>
                                        <?php endforeach; ?>
                                    </div>
                                <?php endif; ?>
                            <?php else: ?>
                                <p class="text-sm text-muted" style="margin-bottom: 0;">Waiting for client to fund this milestone into escrow.</p>
                            <?php endif; ?>
                        </div>

                        <div class="btn-row" style="justify-content: space-between; margin-top: 1rem;">
                            <a href="<?= e(public_url('projects/view.php?id=' . (int) $featuredProject['id'] . '&ms=' . $msId)) ?>" class="btn btn-secondary btn-sm">
                                Open Full Contract View
                            </a>
                            <?php if ($msDispute): ?>
                                <a href="<?= e(public_url('disputes/view.php?id=' . (int) $msDispute['id'])) ?>" class="btn btn-danger btn-sm">
                                    View Dispute #<?= (int) $msDispute['id'] ?>
                                </a>
                            <?php elseif ($canDispute): ?>
                                <a href="<?= e(public_url('projects/view.php?id=' . (int) $featuredProject['id'] . '&ms=' . $msId . '#dispute-box-' . $msId)) ?>" class="btn btn-danger btn-sm">
                                    Open Dispute
                                </a>
                            <?php endif; ?>
                        </div>
                    </section>
                <?php endforeach; ?>
            <?php endif; ?>
        </div>

        <!-- Right Column (~36%): Instant Payout Withdrawal Card -->
        <aside class="workspace-side">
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
                    <input type="hidden" name="return_to" value="/public/dashboard/index.php">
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
        </aside>
    </div>

    <?php if (count($projects) > 1): ?>
        <section class="card">
            <div class="card-header">
                <h2>All Assigned Contracts (<?= count($projects) ?>)</h2>
            </div>
            <div class="table-wrap">
                <table class="data-table">
                    <thead>
                        <tr>
                            <th>Contract</th>
                            <th>Client</th>
                            <th>Budget</th>
                            <th>Locked</th>
                            <th>Released</th>
                            <th>Status</th>
                            <th>Action</th>
                        </tr>
                    </thead>
                    <tbody>
                        <?php foreach ($projects as $p): ?>
                            <tr>
                                <td><strong><?= e($p['title']) ?></strong></td>
                                <td><?= e($p['client_name']) ?></td>
                                <td class="mono"><?= e(format_inr($p['total_budget'])) ?></td>
                                <td class="mono"><?= e(format_inr($p['locked_amount'] ?? '0.00')) ?></td>
                                <td class="mono"><?= e(format_inr($p['released_amount'] ?? '0.00')) ?></td>
                                <td><?= render_status_badge($p['status']) ?></td>
                                <td><a href="<?= e(public_url('projects/view.php?id=' . (int) $p['id'])) ?>" class="btn btn-lime btn-sm">Open Gig</a></td>
                            </tr>
                        <?php endforeach; ?>
                    </tbody>
                </table>
            </div>
        </section>
    <?php endif; ?>

    <?php if (!empty($recentWithdrawals)): ?>
        <section class="card">
            <div class="card-header">
                <h2>Recent Bank / UPI Withdrawals</h2>
            </div>
            <div class="table-wrap">
                <table class="data-table">
                    <thead>
                        <tr>
                            <th>Payout Reference</th>
                            <th>Amount</th>
                            <th>Status</th>
                            <th>UTC</th>
                        </tr>
                    </thead>
                    <tbody>
                        <?php foreach ($recentWithdrawals as $wd): ?>
                            <tr>
                                <td class="mono"><?= e($wd['reference']) ?></td>
                                <td class="mono"><?= e(format_inr($wd['amount'])) ?></td>
                                <td class="mono"><?= e($wd['status']) ?></td>
                                <td class="mono text-xs"><?= e(format_utc($wd['created_at'])) ?></td>
                            </tr>
                        <?php endforeach; ?>
                    </tbody>
                </table>
            </div>
        </section>
    <?php endif; ?>

<?php else: ?>
    <?php
    $stats = [
        'users' => (int) $pdo->query('SELECT COUNT(*) FROM users')->fetchColumn(),
        'projects' => (int) $pdo->query('SELECT COUNT(*) FROM projects')->fetchColumn(),
        'locked' => (string) ($pdo->query('SELECT COALESCE(SUM(locked_amount), 0.00) FROM escrow_accounts')->fetchColumn() ?: '0.00'),
        'open_disputes' => (int) $pdo->query("SELECT COUNT(*) FROM disputes WHERE status IN ('OPEN','UNDER_REVIEW')")->fetchColumn(),
    ];

    $allProjects = $pdo->query(
        'SELECT p.id, p.title, p.total_budget, p.status, p.created_at,
                c.name AS client_name, f.name AS freelancer_name,
                COALESCE(e.locked_amount, 0.00) AS locked_amount,
                COALESCE(e.released_amount, 0.00) AS released_amount
         FROM projects p
         INNER JOIN users c ON c.id = p.client_id
         LEFT JOIN users f ON f.id = p.freelancer_id
         LEFT JOIN escrow_accounts e ON e.project_id = p.id
         ORDER BY p.id DESC'
    )->fetchAll();

    $openDisputes = $pdo->query(
        "SELECT d.id, d.category, d.disputed_amount, d.status, d.created_at,
                p.title AS project_title, m.title AS milestone_title
         FROM disputes d
         INNER JOIN projects p ON p.id = d.project_id
         INNER JOIN milestones m ON m.id = d.milestone_id
         ORDER BY d.id DESC
         LIMIT 10"
    )->fetchAll();

    $auditRows = $pdo->query(
        'SELECT a.*, u.email AS actor_email
         FROM audit_logs a
         LEFT JOIN users u ON u.id = a.actor_id
         ORDER BY a.id DESC
         LIMIT 15'
    )->fetchAll();
    ?>

    <?php render_admin_invariant_strip($pdo); ?>

    <section class="metrics-grid">
        <div class="metric-card">
            <div class="metric-label">Registered Accounts</div>
            <div class="metric-value"><?= $stats['users'] ?></div>
            <div class="metric-sub">Clients, freelancers, ops</div>
        </div>
        <div class="metric-card">
            <div class="metric-label">Tracked Projects</div>
            <div class="metric-value"><?= $stats['projects'] ?></div>
            <div class="metric-sub">InnoDB escrow accounts</div>
        </div>
        <div class="metric-card">
            <div class="metric-label">Total Escrow Locked</div>
            <div class="metric-value"><?= e(format_inr($stats['locked'])) ?></div>
            <div class="metric-sub">Across active milestones</div>
        </div>
        <div class="metric-card">
            <div class="metric-label">Open Disputes</div>
            <div class="metric-value"><?= $stats['open_disputes'] ?></div>
            <div class="metric-sub">Pending ops arbitration</div>
        </div>
    </section>

    <section class="card" id="disputes-queue">
        <div class="card-header">
            <h2>Dispute Arbitration Queue</h2>
            <a href="<?= e(public_url('admin/ledger.php')) ?>" class="btn btn-secondary btn-sm">View Full Ledger</a>
        </div>
        <?php if (empty($openDisputes)): ?>
            <p class="text-sm text-muted" style="margin-bottom: 0;">No disputes recorded yet.</p>
        <?php else: ?>
            <div class="table-wrap">
                <table class="data-table">
                    <thead>
                        <tr>
                            <th>Dispute</th>
                            <th>Project / Milestone</th>
                            <th>Category</th>
                            <th>Amount</th>
                            <th>Status</th>
                            <th>Action</th>
                        </tr>
                    </thead>
                    <tbody>
                        <?php foreach ($openDisputes as $d): ?>
                            <tr>
                                <td class="mono">#<?= (int) $d['id'] ?></td>
                                <td><strong><?= e($d['project_title']) ?></strong><br><span class="text-xs text-muted"><?= e($d['milestone_title']) ?></span></td>
                                <td class="mono text-xs"><?= e($d['category']) ?></td>
                                <td class="mono"><?= e(format_inr($d['disputed_amount'])) ?></td>
                                <td><?= render_status_badge($d['status']) ?></td>
                                <td><a href="<?= e(public_url('disputes/view.php?id=' . (int) $d['id'])) ?>" class="btn btn-primary btn-sm">Arbitrate</a></td>
                            </tr>
                        <?php endforeach; ?>
                    </tbody>
                </table>
            </div>
        <?php endif; ?>
    </section>

    <section class="card">
        <div class="card-header">
            <h2>Project Escrow Ledger Overview</h2>
            <span class="mono text-xs text-muted">SWISS FORENSIC GRID</span>
        </div>
        <?php if (empty($allProjects)): ?>
            <p class="text-sm text-muted" style="margin-bottom: 0;">No projects created yet.</p>
        <?php else: ?>
            <div class="table-wrap">
                <table class="data-table">
                    <thead>
                        <tr>
                            <th>ID</th>
                            <th>Project</th>
                            <th>Client</th>
                            <th>Freelancer</th>
                            <th>Budget</th>
                            <th>Locked</th>
                            <th>Released</th>
                            <th>Status</th>
                            <th>Created (UTC)</th>
                        </tr>
                    </thead>
                    <tbody>
                        <?php foreach ($allProjects as $row): ?>
                            <tr>
                                <td class="mono">#<?= (int) $row['id'] ?></td>
                                <td><a href="<?= e(public_url('projects/view.php?id=' . (int) $row['id'])) ?>"><strong><?= e($row['title']) ?></strong></a></td>
                                <td><?= e($row['client_name']) ?></td>
                                <td><?= e($row['freelancer_name'] ?? '—') ?></td>
                                <td class="mono"><?= e(format_inr($row['total_budget'])) ?></td>
                                <td class="mono"><?= e(format_inr($row['locked_amount'])) ?></td>
                                <td class="mono"><?= e(format_inr($row['released_amount'])) ?></td>
                                <td><?= render_status_badge($row['status']) ?></td>
                                <td class="mono text-xs"><?= e(format_utc($row['created_at'])) ?></td>
                            </tr>
                        <?php endforeach; ?>
                    </tbody>
                </table>
            </div>
        <?php endif; ?>
    </section>

    <section class="card">
        <div class="card-header">
            <h2>Immutable Audit Trail (Latest 15)</h2>
        </div>
        <div class="table-wrap">
            <table class="data-table">
                <thead>
                    <tr>
                        <th>Log ID</th>
                        <th>Action</th>
                        <th>Actor</th>
                        <th>Entity</th>
                        <th>Metadata</th>
                        <th>Timestamp (UTC)</th>
                    </tr>
                </thead>
                <tbody>
                    <?php foreach ($auditRows as $log): ?>
                        <tr>
                            <td class="mono">#<?= (int) $log['id'] ?></td>
                            <td class="mono"><strong><?= e($log['action']) ?></strong></td>
                            <td class="mono text-xs"><?= e($log['actor_email'] ?? 'SYSTEM') ?></td>
                            <td class="mono text-xs"><?= e($log['entity_type']) ?>#<?= (int) $log['entity_id'] ?></td>
                            <td class="mono text-xs"><?= e((string) $log['metadata_json']) ?></td>
                            <td class="mono text-xs"><?= e(format_utc($log['created_at'])) ?></td>
                        </tr>
                    <?php endforeach; ?>
                </tbody>
            </table>
        </div>
    </section>
<?php endif; ?>

<?php if (!empty($notifications)): ?>
<section class="card" id="notificationsPanel">
    <div class="card-header">
        <h2>Recent Notifications</h2>
        <form method="post" action="<?= e(action_url('notifications/mark_read.php')) ?>" class="inline-form">
            <?= csrf_field() ?>
            <input type="hidden" name="mark_all" value="1">
            <input type="hidden" name="return_to" value="/public/dashboard/index.php">
            <button type="submit" class="btn btn-secondary btn-sm">Mark All Read</button>
        </form>
    </div>
    <div class="table-wrap">
        <table class="data-table">
            <thead>
                <tr>
                    <th>Event</th>
                    <th>Details</th>
                    <th>Timestamp (UTC)</th>
                </tr>
            </thead>
            <tbody>
                <?php foreach ($notifications as $n): ?>
                    <tr>
                        <td><strong><?= e($n['title']) ?></strong></td>
                        <td><?= e($n['body']) ?></td>
                        <td class="mono text-xs"><?= e(format_utc($n['created_at'])) ?></td>
                    </tr>
                <?php endforeach; ?>
            </tbody>
        </table>
    </div>
</section>
<?php endif; ?>

<script src="<?= e(asset_url('js/app.js')) ?>" defer></script>
<?php
render_footer();
