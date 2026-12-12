<?php
declare(strict_types=1);

require_once dirname(__DIR__) . '/includes/layout.php';

$user = current_user();
$flashes = consume_flashes();
?>
<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title><?= e(APP_NAME) ?> — <?= e(APP_TAGLINE) ?></title>
    <link rel="preconnect" href="https://fonts.googleapis.com">
    <link rel="preconnect" href="https://fonts.gstatic.com" crossorigin>
    <link href="https://fonts.googleapis.com/css2?family=IBM+Plex+Mono:wght@400;500;600;700&family=Inter:wght@400;500;600;700&family=Space+Grotesk:wght@500;600;700&display=swap" rel="stylesheet">
    <link rel="stylesheet" href="<?= e(asset_url('css/style.css')) ?>">
</head>
<body data-page="landing">
    <div class="sim-banner" role="status">
        <span>SIMULATED PAYMENT GATEWAY &amp; ESCROW LEDGER — Hackathon prototype. No real bank funds are transferred.</span>
        <span class="mono sim-tag">INR // DOUBLE-ENTRY LEDGER</span>
    </div>

    <header class="lp-navbar">
        <div class="container lp-navbar-inner">
            <a href="<?= e(public_url('index.php')) ?>" class="lp-brand">
                <span class="lp-wordmark">HUNARR</span>
                <span class="lp-protocol-pill">MILESTONE ESCROW PROTOCOL</span>
            </a>

            <nav class="lp-nav-links" aria-label="Landing Sections">
                <a href="#how-escrow-works" class="lp-nav-link">How Escrow Works</a>
                <a href="#lifecycle" class="lp-nav-link">4-Stage Lifecycle</a>
                <a href="#forensic-ledger" class="lp-nav-link">Forensic Ledger</a>
            </nav>

            <div class="lp-nav-actions">
                <?php if ($user): ?>
                    <a href="<?= e(public_url('dashboard/index.php')) ?>" class="btn btn-lime btn-sm">Go to Workspace</a>
                    <form method="post" action="<?= e(action_url('auth/logout.php')) ?>" class="inline-form">
                        <?= csrf_field() ?>
                        <button type="submit" class="btn btn-secondary btn-sm">Sign Out</button>
                    </form>
                <?php else: ?>
                    <a href="<?= e(public_url('login.php')) ?>" class="btn btn-secondary btn-sm">Sign In</a>
                    <a href="<?= e(public_url('register.php')) ?>" class="btn btn-lime btn-sm lp-cta-shadow">Create Free Account</a>
                <?php endif; ?>
            </div>
        </div>
    </header>

    <main class="container lp-main">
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

        <!-- Hero Section (2-Column Split) -->
        <section class="lp-hero" aria-label="HUNARR Escrow Overview">
            <div class="lp-hero-copy">
                <span class="lp-eyebrow-pill">ZERO-TRUST FREELANCE ESCROW · INDIA</span>
                <h1 class="lp-hero-title">Bring the hunar. Lock the milestone. Unlock the cash.</h1>
                <p class="lp-hero-sub">
                    Fund work in verifiable milestones via UPI or Card, inspect versioned deliverables before releasing a single rupee, and resolve disputes through a double-entry audited escrow ledger.
                </p>

                <div class="lp-hero-ctas">
                    <a href="<?= e(public_url($user ? 'dashboard/index.php' : 'register.php?role=client')) ?>" class="btn lp-btn-dark">
                        Start Hiring &amp; Lock Escrow
                    </a>
                    <a href="<?= e(public_url($user ? 'dashboard/index.php' : 'register.php?role=freelancer')) ?>" class="btn btn-lime lp-cta-shadow">
                        Join as Freelancer
                    </a>
                </div>

                <div class="lp-trust-strip" aria-label="Protocol Guarantees">
                    <span>100% ESCROW PARITY</span>
                    <span class="lp-trust-sep" aria-hidden="true"></span>
                    <span>ACID DOUBLE-ENTRY</span>
                    <span class="lp-trust-sep" aria-hidden="true"></span>
                    <span>INSTANT UPI / IMPS</span>
                </div>
            </div>

            <!-- Live Contract Escrow Telemetry Ticket Card -->
            <aside class="lp-ticket-card" aria-label="Live Contract Escrow Telemetry">
                <div class="lp-ticket-head">
                    <div>
                        <div class="mono lp-kicker">LIVE CONTRACT ESCROW TELEMETRY</div>
                        <div class="mono lp-contract-id">CONTRACT HNR-2026-0842</div>
                    </div>
                    <div class="lp-stamp-marigold">ESCROW LOCKED // ₹12,000</div>
                </div>

                <div class="lp-inset-panel">
                    <div class="lp-inset-top">
                        <strong>E-Commerce Web App Build</strong>
                        <span class="mono lp-inset-total">₹20,000.00</span>
                    </div>

                    <div class="conservation-head" style="margin-top: 0.75rem;">
                        <span class="mono text-xs"><strong>CONSERVATION OF MONEY</strong></span>
                        <span class="status-badge status-paid">100% BUDGET PARITY</span>
                    </div>

                    <div class="conservation-bar" role="img" aria-label="20% Paid, 60% Locked, 20% Unfunded">
                        <div class="seg-paid" style="width: 20%;"></div>
                        <div class="seg-locked" style="width: 60%;"></div>
                        <div class="seg-unfunded" style="width: 20%;"></div>
                    </div>

                    <div class="conservation-legend">
                        <span class="legend-item">
                            <span class="legend-swatch" style="background: #C7F464;"></span>
                            <span>Paid ₹4,000 (20%)</span>
                        </span>
                        <span class="legend-item">
                            <span class="legend-swatch" style="background: #FFB800;"></span>
                            <span>Locked ₹12,000 (60%)</span>
                        </span>
                        <span class="legend-item">
                            <span class="legend-swatch" style="background: repeating-linear-gradient(-45deg, #E5E7EB, #E5E7EB 4px, #F3F4F6 4px, #F3F4F6 8px);"></span>
                            <span>Unfunded ₹4,000 (20%)</span>
                        </span>
                    </div>
                </div>

                <div class="lp-ticket-stub">
                    <div class="lp-stub-invariant">
                        <span class="lp-green-dot" aria-hidden="true"></span>
                        <span class="mono text-xs"><strong>INVARIANT VERIFIED: DEBITS ₹20,000.00 == CREDITS ₹20,000.00</strong></span>
                    </div>
                    <span class="lp-pill-lime">BALANCED</span>
                </div>
            </aside>
        </section>

        <!-- 4-Card Perforated Milestone Lifecycle Grid -->
        <section class="lp-section" id="lifecycle">
            <div class="lp-section-head">
                <span class="mono lp-kicker">4-STAGE ESCROW LIFECYCLE</span>
                <h2>HOW HUNARR PROTECTS EVERY RUPEE</h2>
            </div>

            <div class="lp-lifecycle-grid">
                <article class="lp-stage-card">
                    <div class="lp-stage-body">
                        <div class="lp-stage-top">
                            <span class="mono text-xs"><strong>01 · LOCK ESCROW</strong></span>
                            <span class="lp-icon-box"><?= render_svg_icon('lock', 16) ?></span>
                        </div>
                        <p class="text-sm text-secondary">
                            Clients fund their wallet via simulated UPI, Card, or NetBanking and lock exact milestone paise into neutral project escrow.
                        </p>
                    </div>
                    <div class="lp-stage-stub">
                        <span class="lp-state-pill state-marigold">STATE: FUNDED LOCKED</span>
                    </div>
                </article>

                <article class="lp-stage-card">
                    <div class="lp-stage-body">
                        <div class="lp-stage-top">
                            <span class="mono text-xs"><strong>02 · DROP DELIVERABLES</strong></span>
                            <span class="lp-icon-box"><?= render_svg_icon('upload', 16) ?></span>
                        </div>
                        <p class="text-sm text-secondary">
                            Freelancers submit versioned build artifacts with release notes and SHA-256 verification before payouts unlock.
                        </p>
                    </div>
                    <div class="lp-stage-stub">
                        <span class="lp-state-pill state-cobalt">STATE: SUBMITTED V2</span>
                    </div>
                </article>

                <article class="lp-stage-card">
                    <div class="lp-stage-body">
                        <div class="lp-stage-top">
                            <span class="mono text-xs"><strong>03 · DISPUTE THREAD</strong></span>
                            <span class="lp-icon-box"><?= render_svg_icon('scale', 16) ?></span>
                        </div>
                        <p class="text-sm text-secondary">
                            Either party can freeze disputed funds with threaded evidence for atomic full payout, refund, or paise-exact split arbitration.
                        </p>
                    </div>
                    <div class="lp-stage-stub">
                        <span class="lp-state-pill state-coral">STATE: DISPUTE FROZEN</span>
                    </div>
                </article>

                <article class="lp-stage-card">
                    <div class="lp-stage-body">
                        <div class="lp-stage-top">
                            <span class="mono text-xs"><strong>04 · RELEASE PAYOUT</strong></span>
                            <span class="lp-icon-box"><?= render_svg_icon('wallet', 16) ?></span>
                        </div>
                        <p class="text-sm text-secondary">
                            Client approval executes an idempotent double-entry release into the freelancer wallet for instant UPI or IMPS withdrawal.
                        </p>
                    </div>
                    <div class="lp-stage-stub">
                        <span class="lp-state-pill state-lime">STATE: SETTLED PAID</span>
                    </div>
                </article>
            </div>
        </section>

        <!-- Dual-Portal Role Split -->
        <section class="lp-section" id="how-escrow-works">
            <div class="lp-role-grid">
                <article class="lp-role-card">
                    <div class="lp-role-body">
                        <span class="lp-role-eyebrow">FOR CLIENTS · hunarr</span>
                        <h3>Release funds only when builds pass inspection</h3>
                        <ul class="lp-check-list">
                            <li>
                                <span class="lp-check-icon"><?= render_svg_icon('check', 13) ?></span>
                                <span>Enforce 100% integer-paise budget parity across every project milestone.</span>
                            </li>
                            <li>
                                <span class="lp-check-icon"><?= render_svg_icon('check', 13) ?></span>
                                <span>Inspect versioned v1/v2 deliverables or request scoped revisions before settlement.</span>
                            </li>
                            <li>
                                <span class="lp-check-icon"><?= render_svg_icon('check', 13) ?></span>
                                <span>Top up instantly via simulated UPI, Card, or NetBanking with live UTR receipts.</span>
                            </li>
                        </ul>
                    </div>
                    <div class="lp-role-stub">
                        <span class="mono text-xs"><strong>CLIENT WORKSPACE</strong></span>
                        <a href="<?= e(public_url($user ? 'dashboard/index.php' : 'register.php?role=client')) ?>" class="btn btn-secondary btn-sm">
                            Open Client Portal
                        </a>
                    </div>
                </article>

                <article class="lp-role-card">
                    <div class="lp-role-body">
                        <span class="lp-role-eyebrow is-lime">FOR FREELANCERS · HUNARR</span>
                        <h3>Never ship work without locked escrow custody</h3>
                        <ul class="lp-check-list">
                            <li>
                                <span class="lp-check-icon"><?= render_svg_icon('check', 13) ?></span>
                                <span>Verify escrow custody and milestone locks upfront before starting execution.</span>
                            </li>
                            <li>
                                <span class="lp-check-icon"><?= render_svg_icon('check', 13) ?></span>
                                <span>Upload deliverables to private storage with release notes and revision tracking.</span>
                            </li>
                            <li>
                                <span class="lp-check-icon"><?= render_svg_icon('check', 13) ?></span>
                                <span>Withdraw cleared earnings zero-fee to UPI Instant or IMPS Bank with UTR tracking.</span>
                            </li>
                        </ul>
                    </div>
                    <div class="lp-role-stub">
                        <span class="mono text-xs"><strong>FREELANCER WORKSPACE</strong></span>
                        <a href="<?= e(public_url($user ? 'dashboard/index.php' : 'register.php?role=freelancer')) ?>" class="btn btn-lime btn-sm lp-cta-shadow">
                            Launch Freelancer Workspace
                        </a>
                    </div>
                </article>
            </div>
        </section>

        <!-- Forensic Ledger Preview -->
        <section class="lp-section" id="forensic-ledger">
            <div class="lp-ledger-card">
                <div class="lp-ledger-head">
                    <span class="mono text-xs"><strong>DOUBLE-ENTRY LEDGER PREVIEW</strong></span>
                    <span class="mono text-xs"><strong>STRICT INVARIANT: DEBITS == CREDITS</strong></span>
                </div>
                <div class="lp-ledger-rows">
                    <div class="lp-ledger-row mono">
                        <span class="lp-ledger-ref">TXN-9842-A</span>
                        <span class="lp-ledger-acct">PG_CLEARING_AXIS_01</span>
                        <span class="lp-ledger-amt">DEBIT ₹10,000.00</span>
                        <span class="lp-state-pill state-marigold">POSTED</span>
                    </div>
                    <div class="lp-ledger-row mono">
                        <span class="lp-ledger-ref">TXN-9842-B</span>
                        <span class="lp-ledger-acct">CLIENT_WALLET</span>
                        <span class="lp-ledger-amt">CREDIT ₹10,000.00</span>
                        <span class="lp-state-pill state-lime">BALANCED</span>
                    </div>
                </div>
            </div>
        </section>

        <!-- Closing CTA Banner -->
        <section class="lp-closing-banner">
            <div>
                <div class="mono lp-kicker">PROBLEM STATEMENT #72 · BUILT TO AUDIT</div>
                <h2>Ready to lock your first milestone?</h2>
            </div>
            <a href="<?= e(public_url($user ? 'dashboard/index.php' : 'register.php')) ?>" class="btn lp-btn-dark">
                Create Your HUNARR Account
            </a>
        </section>
    </main>

    <footer class="lp-footer">
        <div class="container lp-footer-inner mono text-xs">
            <span><strong>HUNARR · MILESTONE ESCROW ENGINE</strong></span>
            <span class="text-muted">BUILT FOR HACKATHON DEMO</span>
        </div>
    </footer>
</body>
</html>
