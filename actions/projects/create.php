<?php
declare(strict_types=1);

require_once dirname(__DIR__, 2) . '/includes/core.php';

require_post();
verify_csrf();

$ctx = authorize_access(['roles' => ['client']]);
$user = $ctx['user'];
$pdo = db();

$title = trim((string) ($_POST['title'] ?? ''));
$description = trim((string) ($_POST['description'] ?? ''));
$freelancerId = (int) ($_POST['freelancer_id'] ?? 0);
$freelancerEmail = strtolower(trim((string) ($_POST['freelancer_email'] ?? '')));
$rawBudget = trim((string) ($_POST['total_budget'] ?? ''));

$msTitles = $_POST['milestone_title'] ?? [];
$msDescriptions = $_POST['milestone_description'] ?? [];
$msAmounts = $_POST['milestone_amount'] ?? [];
$msDeadlines = $_POST['milestone_deadline'] ?? [];

if (mb_strlen($title) < 3 || mb_strlen($title) > 180) {
    flash('error', 'Project title must be between 3 and 180 characters.');
    redirect(public_url('projects/create.php'));
}

if (mb_strlen($description) < 10 || mb_strlen($description) > 5000) {
    flash('error', 'Project description must be between 10 and 5000 characters.');
    redirect(public_url('projects/create.php'));
}

try {
    $totalBudgetPaise = to_paise($rawBudget);
} catch (InvalidArgumentException) {
    flash('error', 'Total contract budget must be a valid positive INR amount.');
    redirect(public_url('projects/create.php'));
}

if ($totalBudgetPaise <= 0) {
    flash('error', 'Total contract budget must be greater than ₹0.00.');
    redirect(public_url('projects/create.php'));
}

if ($freelancerEmail !== '') {
    $flStmt = $pdo->prepare("SELECT id, name, email FROM users WHERE email = :email AND role = 'freelancer' LIMIT 1");
    $flStmt->execute([':email' => $freelancerEmail]);
} else {
    $flStmt = $pdo->prepare("SELECT id, name, email FROM users WHERE id = :id AND role = 'freelancer' LIMIT 1");
    $flStmt->execute([':id' => $freelancerId]);
}
$freelancer = $flStmt->fetch();
if (!$freelancer) {
    flash('error', 'No registered freelancer account matches your selection or email.');
    redirect(public_url('projects/create.php'));
}
$freelancerId = (int) $freelancer['id'];

if (!is_array($msTitles) || !is_array($msDescriptions) || !is_array($msAmounts) || !is_array($msDeadlines)) {
    flash('error', 'Invalid milestone submission payload.');
    redirect(public_url('projects/create.php'));
}

$count = count($msTitles);
if ($count < 1 || $count !== count($msDescriptions) || $count !== count($msAmounts) || $count !== count($msDeadlines)) {
    flash('error', 'At least one complete milestone is required.');
    redirect(public_url('projects/create.php'));
}

$milestones = [];
$sumMilestonesPaise = 0;

for ($i = 0; $i < $count; $i++) {
    $mTitle = trim((string) $msTitles[$i]);
    $mDesc = trim((string) $msDescriptions[$i]);
    $mAmountRaw = trim((string) $msAmounts[$i]);
    $mDeadlineRaw = trim((string) $msDeadlines[$i]);

    if (mb_strlen($mTitle) < 2 || mb_strlen($mTitle) > 180) {
        flash('error', 'Milestone #' . ($i + 1) . ' title must be 2 to 180 characters.');
        redirect(public_url('projects/create.php'));
    }

    if (mb_strlen($mDesc) < 3 || mb_strlen($mDesc) > 2000) {
        flash('error', 'Milestone #' . ($i + 1) . ' description is required.');
        redirect(public_url('projects/create.php'));
    }

    try {
        $mPaise = to_paise($mAmountRaw);
    } catch (InvalidArgumentException) {
        flash('error', 'Milestone #' . ($i + 1) . ' has an invalid monetary amount.');
        redirect(public_url('projects/create.php'));
    }

    if ($mPaise <= 0) {
        flash('error', 'Milestone #' . ($i + 1) . ' amount must be greater than ₹0.00.');
        redirect(public_url('projects/create.php'));
    }

    $dt = DateTimeImmutable::createFromFormat('Y-m-d', $mDeadlineRaw, new DateTimeZone('UTC'));
    if (!$dt) {
        flash('error', 'Milestone #' . ($i + 1) . ' requires a valid YYYY-MM-DD UTC deadline.');
        redirect(public_url('projects/create.php'));
    }

    $sumMilestonesPaise += $mPaise;
    $milestones[] = [
        'title' => $mTitle,
        'description' => $mDesc,
        'amount_decimal' => paise_to_decimal($mPaise),
        'deadline_utc' => $dt->format('Y-m-d') . ' 23:59:59',
    ];
}

if ($sumMilestonesPaise !== $totalBudgetPaise) {
    flash(
        'error',
        sprintf(
            'Milestone sum (%s) must exactly equal total contract budget (%s).',
            format_inr($sumMilestonesPaise, true),
            format_inr($totalBudgetPaise, true)
        )
    );
    redirect(public_url('projects/create.php'));
}

$now = utc_now();
$pdo->beginTransaction();

try {
    $insProject = $pdo->prepare(
        "INSERT INTO projects (client_id, freelancer_id, title, description, total_budget, status, created_at)
         VALUES (:client_id, :freelancer_id, :title, :description, :total_budget, 'INVITED', :created_at)"
    );
    $insProject->execute([
        ':client_id' => $user['id'],
        ':freelancer_id' => $freelancerId,
        ':title' => $title,
        ':description' => $description,
        ':total_budget' => paise_to_decimal($totalBudgetPaise),
        ':created_at' => $now,
    ]);
    $projectId = (int) $pdo->lastInsertId();

    $insInvite = $pdo->prepare(
        "INSERT INTO project_invitations (project_id, freelancer_id, status, invited_at, responded_at)
         VALUES (:project_id, :freelancer_id, 'PENDING', :invited_at, NULL)"
    );
    $insInvite->execute([
        ':project_id' => $projectId,
        ':freelancer_id' => $freelancerId,
        ':invited_at' => $now,
    ]);

    $insEscrow = $pdo->prepare(
        'INSERT INTO escrow_accounts (project_id, total_deposited, locked_amount, released_amount, refunded_amount)
         VALUES (:project_id, 0.00, 0.00, 0.00, 0.00)'
    );
    $insEscrow->execute([':project_id' => $projectId]);

    $insMilestone = $pdo->prepare(
        "INSERT INTO milestones (project_id, title, description, amount, deadline_utc, status, paid_at)
         VALUES (:project_id, :title, :description, :amount, :deadline_utc, 'PENDING', NULL)"
    );
    foreach ($milestones as $ms) {
        $insMilestone->execute([
            ':project_id' => $projectId,
            ':title' => $ms['title'],
            ':description' => $ms['description'],
            ':amount' => $ms['amount_decimal'],
            ':deadline_utc' => $ms['deadline_utc'],
        ]);
    }

    notify_user(
        $freelancerId,
        'New Project Invitation: ' . $title,
        $user['name'] . ' invited you to a ' . count($milestones) . '-milestone contract worth ' . format_inr($totalBudgetPaise, true) . '.',
        '/public/projects/view.php?id=' . $projectId
    );

    log_audit($user['id'], 'PROJECT_CREATED', 'project', $projectId, [
        'title' => $title,
        'freelancer_id' => $freelancerId,
        'total_budget' => paise_to_decimal($totalBudgetPaise),
        'milestone_count' => count($milestones),
    ]);

    $pdo->commit();
} catch (Throwable $e) {
    if ($pdo->inTransaction()) {
        $pdo->rollBack();
    }
    flash('error', 'Failed to create project. No changes were saved.');
    redirect(public_url('projects/create.php'));
}

flash('success', 'Project "' . $title . '" created and invitation sent to ' . $freelancer['name'] . '.');
redirect(public_url('dashboard/index.php'));
