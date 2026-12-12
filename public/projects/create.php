<?php
declare(strict_types=1);

require_once dirname(__DIR__, 2) . '/includes/layout.php';

require_login_page();
$ctx = authorize_access(['roles' => ['client']]);
$user = $ctx['user'];

$freelancers = db()->query(
    "SELECT id, name, email FROM users WHERE role = 'freelancer' ORDER BY name ASC"
)->fetchAll();

$defaultDate1 = gmdate('Y-m-d', strtotime('+7 days'));
$defaultDate2 = gmdate('Y-m-d', strtotime('+14 days'));

render_header('Create Milestone Project', 'client');
?>

<div class="page-header">
    <div>
        <span class="mono text-xs text-muted">CLIENT WORKFLOW // CONTRACT SETUP</span>
        <h1>Create Milestone Project</h1>
        <p class="text-sm text-muted" style="margin-bottom: 0;">
            Define contract budget, assign a registered freelancer, and split scope into exact milestone amounts.
        </p>
    </div>
    <a href="<?= e(public_url('dashboard/index.php')) ?>" class="btn btn-secondary btn-sm">Back to Dashboard</a>
</div>

<?php if (empty($freelancers)): ?>
    <div class="flash-alert flash-warning" style="margin-bottom: 1.25rem;">
        <?= render_svg_icon('alert', 16) ?>
        <span>No freelancer accounts have registered yet. Ask a freelancer to sign up via <strong>Create Account</strong>, or enter their registered email once they sign up.</span>
    </div>
<?php endif; ?>

<form method="post" action="<?= e(action_url('projects/create.php')) ?>" id="projectCreateForm" class="form-stack">
    <?= csrf_field() ?>

    <section class="card">
        <div class="card-header">
            <h2>1. Contract Scope &amp; Freelancer</h2>
        </div>

        <div class="form-stack">
            <div class="field">
                <label for="title">Project Title</label>
                <input class="input" type="text" id="title" name="title" required minlength="3" maxlength="180" placeholder="e.g. B2B Vendor Portal Rebuild">
            </div>

            <div class="form-grid-2">
                <div class="field">
                    <label for="freelancer_id">Select Registered Freelancer</label>
                    <select class="select" id="freelancer_id" name="freelancer_id">
                        <option value="">Select from registered freelancers...</option>
                        <?php foreach ($freelancers as $fl): ?>
                            <option value="<?= (int) $fl['id'] ?>">
                                <?= e($fl['name']) ?> (<?= e($fl['email']) ?>)
                            </option>
                        <?php endforeach; ?>
                    </select>
                </div>

                <div class="field">
                    <label for="freelancer_email">Or Enter Registered Freelancer Email</label>
                    <input class="input" type="email" id="freelancer_email" name="freelancer_email" maxlength="190" placeholder="freelancer@domain.com">
                </div>
            </div>

            <div class="field">
                <label for="description">Scope Description</label>
                <textarea class="textarea" id="description" name="description" required minlength="10" maxlength="5000" placeholder="Describe deliverables, acceptance criteria, and repository expectations."></textarea>
            </div>

            <div class="field" style="max-width: 280px;">
                <label for="total_budget">Total Contract Budget (INR)</label>
                <input class="input mono" type="number" id="total_budget" name="total_budget" required min="1" step="0.01" value="10000.00">
            </div>
        </div>
    </section>

    <section class="card">
        <div class="card-header">
            <div>
                <h2>2. Milestone Breakdown</h2>
                <p class="text-xs text-muted" style="margin-bottom: 0;">Sum of milestone amounts must equal Total Contract Budget to the exact paisa.</p>
            </div>
            <button type="button" id="addMilestoneBtn" class="btn btn-secondary btn-sm">
                <?= render_svg_icon('plus', 14) ?>
                <span>Add Milestone</span>
            </button>
        </div>

        <div id="milestonesContainer">
            <div class="milestone-builder-row">
                <div class="form-grid-2">
                    <div class="field">
                        <label>Milestone Title</label>
                        <input class="input" type="text" name="milestone_title[]" required maxlength="180" placeholder="Phase 1: Architecture & Design">
                    </div>
                    <div class="form-grid-2">
                        <div class="field">
                            <label>Amount (INR)</label>
                            <input class="input mono js-ms-amount" type="number" name="milestone_amount[]" required min="1" step="0.01" value="4000.00">
                        </div>
                        <div class="field">
                            <label>Deadline (UTC Date)</label>
                            <input class="input mono" type="date" name="milestone_deadline[]" required value="<?= e($defaultDate1) ?>">
                        </div>
                    </div>
                </div>
                <div class="field" style="margin-top: 0.75rem;">
                    <label>Deliverable Specification</label>
                    <input class="input" type="text" name="milestone_description[]" required maxlength="1000" placeholder="Exact deliverable artifacts expected for approval.">
                </div>
            </div>

            <div class="milestone-builder-row">
                <div class="form-grid-2">
                    <div class="field">
                        <label>Milestone Title</label>
                        <input class="input" type="text" name="milestone_title[]" required maxlength="180" placeholder="Phase 2: Implementation & QA">
                    </div>
                    <div class="form-grid-2">
                        <div class="field">
                            <label>Amount (INR)</label>
                            <input class="input mono js-ms-amount" type="number" name="milestone_amount[]" required min="1" step="0.01" value="6000.00">
                        </div>
                        <div class="field">
                            <label>Deadline (UTC Date)</label>
                            <input class="input mono" type="date" name="milestone_deadline[]" required value="<?= e($defaultDate2) ?>">
                        </div>
                    </div>
                </div>
                <div class="field" style="margin-top: 0.75rem;">
                    <label>Deliverable Specification</label>
                    <input class="input" type="text" name="milestone_description[]" required maxlength="1000" placeholder="Production code, test suite, and deployment guide.">
                </div>
            </div>
        </div>

        <div id="budgetMeter" class="budget-meter is-matched" style="margin-top: 1rem;">
            <div class="mono text-sm">
                <strong>Milestones Sum:</strong> <span id="msSumDisplay">₹10,000.00</span>
                &nbsp;/&nbsp;
                <strong>Contract Budget:</strong> <span id="budgetDisplay">₹10,000.00</span>
            </div>
            <div id="parityStatus" class="mono text-xs">EXACT PARITY MATCHED</div>
        </div>
    </section>

    <div class="btn-row">
        <button type="submit" id="submitProjectBtn" class="btn btn-primary">Send Project Invitation</button>
        <a href="<?= e(public_url('dashboard/index.php')) ?>" class="btn btn-secondary">Cancel</a>
    </div>
</form>

<script>
(function () {
    const container = document.getElementById('milestonesContainer');
    const addBtn = document.getElementById('addMilestoneBtn');
    const budgetInput = document.getElementById('total_budget');
    const meter = document.getElementById('budgetMeter');
    const msSumDisplay = document.getElementById('msSumDisplay');
    const budgetDisplay = document.getElementById('budgetDisplay');
    const parityStatus = document.getElementById('parityStatus');
    const submitBtn = document.getElementById('submitProjectBtn');

    function toPaise(val) {
        const cleaned = String(val || '').trim();
        if (!/^\d+(?:\.\d{1,2})?$/.test(cleaned)) {
            return NaN;
        }
        const parts = cleaned.split('.');
        const rupees = parseInt(parts[0], 10);
        const frac = (parts[1] || '').padEnd(2, '0');
        return (rupees * 100) + parseInt(frac, 10);
    }

    function formatInrFromPaise(paise) {
        if (!Number.isFinite(paise)) return '₹0.00';
        const rupees = Math.floor(paise / 100);
        const rem = String(paise % 100).padStart(2, '0');
        return '₹' + rupees.toLocaleString('en-IN') + '.' + rem;
    }

    function recalculate() {
        const budgetPaise = toPaise(budgetInput.value);
        let sumPaise = 0;
        let validAll = Number.isFinite(budgetPaise) && budgetPaise > 0;

        container.querySelectorAll('.js-ms-amount').forEach(function (inp) {
            const p = toPaise(inp.value);
            if (!Number.isFinite(p) || p <= 0) {
                validAll = false;
            } else {
                sumPaise += p;
            }
        });

        msSumDisplay.textContent = formatInrFromPaise(sumPaise);
        budgetDisplay.textContent = formatInrFromPaise(Number.isFinite(budgetPaise) ? budgetPaise : 0);

        const matched = validAll && sumPaise === budgetPaise;
        meter.classList.toggle('is-matched', matched);
        meter.classList.toggle('is-mismatch', !matched);

        if (matched) {
            parityStatus.textContent = 'EXACT PARITY MATCHED';
            submitBtn.disabled = false;
        } else {
            const diffPaise = Math.abs((Number.isFinite(budgetPaise) ? budgetPaise : 0) - sumPaise);
            parityStatus.textContent = 'MISMATCH: ' + formatInrFromPaise(diffPaise);
            submitBtn.disabled = false;
        }
    }

    addBtn.addEventListener('click', function () {
        const row = document.createElement('div');
        row.className = 'milestone-builder-row';
        row.innerHTML = `
            <div class="form-grid-2">
                <div class="field">
                    <label>Milestone Title</label>
                    <input class="input" type="text" name="milestone_title[]" required maxlength="180" placeholder="Milestone title">
                </div>
                <div class="form-grid-2">
                    <div class="field">
                        <label>Amount (INR)</label>
                        <input class="input mono js-ms-amount" type="number" name="milestone_amount[]" required min="1" step="0.01" value="1000.00">
                    </div>
                    <div class="field">
                        <label>Deadline (UTC Date)</label>
                        <input class="input mono" type="date" name="milestone_deadline[]" required value="<?= e($defaultDate2) ?>">
                    </div>
                </div>
            </div>
            <div class="field" style="margin-top: 0.75rem;">
                <label>Deliverable Specification</label>
                <div style="display: flex; gap: 0.5rem; align-items: center;">
                    <input class="input" type="text" name="milestone_description[]" required maxlength="1000" placeholder="Deliverable artifacts expected.">
                    <button type="button" class="btn btn-danger btn-sm js-remove-ms">Remove</button>
                </div>
            </div>
        `;
        container.appendChild(row);
        recalculate();
    });

    container.addEventListener('click', function (e) {
        if (e.target.classList.contains('js-remove-ms')) {
            if (container.querySelectorAll('.milestone-builder-row').length > 1) {
                e.target.closest('.milestone-builder-row').remove();
                recalculate();
            }
        }
    });

    budgetInput.addEventListener('input', recalculate);
    container.addEventListener('input', recalculate);
    recalculate();
})();
</script>

<?php
render_footer();
