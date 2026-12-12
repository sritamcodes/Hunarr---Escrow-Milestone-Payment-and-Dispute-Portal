<?php
declare(strict_types=1);

require_once dirname(__DIR__) . '/includes/layout.php';

if (current_user()) {
    redirect(public_url('dashboard/index.php'));
}

render_header('Create Account', 'client');
?>

<div class="auth-wrap">
    <section class="card">
        <div class="card-header">
            <div>
                <h1>Create HUNARR Account</h1>
                <p class="text-sm text-muted" style="margin-bottom: 0;">Register as a Client or Freelancer. New wallets initialize at ₹0.00.</p>
            </div>
        </div>

        <form method="post" action="<?= e(action_url('auth/register.php')) ?>" class="form-stack">
            <?= csrf_field() ?>

            <div class="field">
                <label for="name">Full Name / Organization</label>
                <input class="input" type="text" id="name" name="name" required maxlength="120" placeholder="e.g. Priya Studio">
            </div>

            <div class="field">
                <label for="email">Email Address</label>
                <input class="input" type="email" id="email" name="email" required maxlength="190" autocomplete="email" placeholder="priya@example.com">
            </div>

            <div class="field">
                <label for="role">Portal Role</label>
                <select class="select" id="role" name="role" required>
                    <option value="client">Client (Deposit via Gateway &amp; Fund Milestones)</option>
                    <option value="freelancer">Freelancer (Deliver Work &amp; Withdraw Payouts)</option>
                </select>
            </div>

            <div class="field">
                <label for="password">Password (min 8 characters)</label>
                <input class="input" type="password" id="password" name="password" required minlength="8" autocomplete="new-password">
            </div>

            <div class="btn-row">
                <button type="submit" class="btn btn-primary">Register Account</button>
                <a href="<?= e(public_url('login.php')) ?>" class="btn btn-secondary">Back to Sign In</a>
            </div>
        </form>
    </section>
</div>

<?php
render_footer();
