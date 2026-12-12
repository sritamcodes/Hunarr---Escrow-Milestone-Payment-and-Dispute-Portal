<?php
declare(strict_types=1);

require_once dirname(__DIR__) . '/includes/layout.php';

if (current_user()) {
    redirect(public_url('dashboard/index.php'));
}

render_header('Sign In', 'client');
?>

<div class="auth-wrap">
    <section class="card">
        <div class="card-header">
            <div>
                <h1>Sign In to HUNARR</h1>
                <p class="text-sm text-muted" style="margin-bottom: 0;">Access your Client, Freelancer, or Ops Arbitrator portal.</p>
            </div>
        </div>

        <form method="post" action="<?= e(action_url('auth/login.php')) ?>" class="form-stack">
            <?= csrf_field() ?>

            <div class="field">
                <label for="email">Email Address</label>
                <input class="input" type="email" id="email" name="email" required autocomplete="email" placeholder="you@company.com">
            </div>

            <div class="field">
                <label for="password">Password</label>
                <input class="input" type="password" id="password" name="password" required autocomplete="current-password" placeholder="Enter your password">
            </div>

            <div class="btn-row">
                <button type="submit" class="btn btn-primary">Sign In</button>
                <a href="<?= e(public_url('register.php')) ?>" class="btn btn-secondary">Create Account</a>
            </div>
        </form>

        <hr style="border: 0; border-top: 1px solid var(--border-color); margin: 1.25rem 0;">
        <p class="text-xs text-muted mono" style="margin-bottom: 0;">
            Ops Arbitrator (Dispute Resolution &amp; Forensic Ledger): <strong>admin@hunarr.demo</strong> / <strong>Admin@1234</strong>
        </p>
    </section>
</div>

<?php
render_footer();
