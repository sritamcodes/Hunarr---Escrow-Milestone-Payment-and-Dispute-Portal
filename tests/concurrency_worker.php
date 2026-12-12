<?php
declare(strict_types=1);

if (PHP_SAPI !== 'cli') {
    http_response_code(403);
    exit('CLI execution only.');
}

require_once dirname(__DIR__) . '/includes/ledger.php';
require_once dirname(__DIR__) . '/includes/workflow.php';

$mode = $argv[1] ?? '';
$startUs = isset($argv[6]) ? (int) $argv[6] : 0;

if ($startUs > 0) {
    $nowUs = (int) (microtime(true) * 1000000);
    if ($startUs > $nowUs) {
        usleep($startUs - $nowUs);
    }
}

$pdo = db();

try {
    if ($mode === 'fund') {
        $clientId = (int) ($argv[2] ?? 0);
        $milestoneId = (int) ($argv[3] ?? 0);
        $key = (string) ($argv[4] ?? '');
        $res = fundMilestone($pdo, $clientId, $milestoneId, $key);
        echo json_encode([
            'ok' => true,
            'replayed' => $res['replayed'],
            'reference' => $res['transaction']['reference'],
        ]);
        exit(0);
    }

    if ($mode === 'release') {
        $clientId = (int) ($argv[2] ?? 0);
        $milestoneId = (int) ($argv[3] ?? 0);
        $key = (string) ($argv[4] ?? '');
        $res = releaseMilestonePayout($pdo, $clientId, $milestoneId, $key);
        echo json_encode([
            'ok' => true,
            'replayed' => $res['replayed'],
            'reference' => $res['transaction']['reference'],
        ]);
        exit(0);
    }

    if ($mode === 'guard_transition') {
        $from = (string) ($argv[2] ?? '');
        $to = (string) ($argv[3] ?? '');
        assert_milestone_transition($from, $to);
        echo json_encode(['ok' => true]);
        exit(0);
    }

    if ($mode === 'guard_role') {
        $userId = (int) ($argv[2] ?? 0);
        $projectId = (int) ($argv[3] ?? 0);
        $_SESSION['user_id'] = $userId;
        authorize_access(['roles' => ['client'], 'project_id' => $projectId]);
        echo json_encode(['ok' => true]);
        exit(0);
    }

    if ($mode === 'guard_download') {
        $userId = (int) ($argv[2] ?? 0);
        $attId = (int) ($argv[3] ?? 0);
        $_SESSION['user_id'] = $userId;
        $_GET['type'] = 'submission';
        $_GET['id'] = (string) $attId;
        require dirname(__DIR__) . '/public/download.php';
        exit(0);
    }

    if ($mode === 'create_mismatch') {
        $clientId = (int) ($argv[2] ?? 0);
        $freelancerId = (int) ($argv[3] ?? 0);
        $_SESSION['user_id'] = $clientId;
        $_SERVER['REQUEST_METHOD'] = 'POST';
        $token = csrf_token();
        $_POST = [
            'csrf_token' => $token,
            'title' => 'Mismatch Test Project',
            'description' => 'Testing integer paise budget validation failure.',
            'freelancer_id' => (string) $freelancerId,
            'total_budget' => '10000.00',
            'milestone_title' => ['Phase 1', 'Phase 2'],
            'milestone_description' => ['Part one deliverable', 'Part two deliverable'],
            'milestone_amount' => ['4000.00', '5999.99'],
            'milestone_deadline' => [gmdate('Y-m-d', strtotime('+7 days')), gmdate('Y-m-d', strtotime('+14 days'))],
        ];
        require dirname(__DIR__) . '/actions/projects/create.php';
        exit(0);
    }

    if ($mode === 'create_valid') {
        $clientId = (int) ($argv[2] ?? 0);
        $freelancerId = (int) ($argv[3] ?? 0);
        $_SESSION['user_id'] = $clientId;
        $_SERVER['REQUEST_METHOD'] = 'POST';
        $token = csrf_token();
        $_POST = [
            'csrf_token' => $token,
            'title' => 'Test Escrow Contract',
            'description' => 'Automated sprint 3 verification project with 2 milestones.',
            'freelancer_id' => (string) $freelancerId,
            'total_budget' => '10000.00',
            'milestone_title' => ['Design Spec', 'API Integration'],
            'milestone_description' => ['UI wireframes and design tokens', 'Backend endpoints and QA'],
            'milestone_amount' => ['6000.00', '4000.00'],
            'milestone_deadline' => [gmdate('Y-m-d', strtotime('+7 days')), gmdate('Y-m-d', strtotime('+14 days'))],
        ];
        require dirname(__DIR__) . '/actions/projects/create.php';
        exit(0);
    }

    if ($mode === 'accept_invitation') {
        $freelancerId = (int) ($argv[2] ?? 0);
        $invitationId = (int) ($argv[3] ?? 0);
        $_SESSION['user_id'] = $freelancerId;
        $_SERVER['REQUEST_METHOD'] = 'POST';
        $token = csrf_token();
        $_POST = [
            'csrf_token' => $token,
            'invitation_id' => (string) $invitationId,
            'decision' => 'ACCEPT',
        ];
        require dirname(__DIR__) . '/actions/projects/respond_invitation.php';
        exit(0);
    }

    echo json_encode(['ok' => false, 'error' => 'Unknown worker mode: ' . $mode]);
    exit(1);
} catch (Throwable $e) {
    echo json_encode([
        'ok' => false,
        'error' => $e->getMessage(),
        'exception' => get_class($e),
    ]);
    exit(1);
}
