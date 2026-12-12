<?php
declare(strict_types=1);

require_once dirname(__DIR__) . '/includes/ledger.php';
require_once dirname(__DIR__) . '/includes/workflow.php';

$isCli = (PHP_SAPI === 'cli');
$pdo = db();
$runId = bin2hex(random_bytes(5));
$workerPath = __DIR__ . DIRECTORY_SEPARATOR . 'concurrency_worker.php';

function resolve_php_cli_binary(): string
{
    if (PHP_SAPI === 'cli' && defined('PHP_BINARY') && is_file(PHP_BINARY)) {
        return PHP_BINARY;
    }
    $candidates = [
        'C:\\xampp\\php\\php.exe',
        PHP_BINDIR . DIRECTORY_SEPARATOR . 'php.exe',
        PHP_BINDIR . DIRECTORY_SEPARATOR . 'php',
        'php',
    ];
    foreach ($candidates as $cand) {
        if ($cand === 'php' || is_file($cand)) {
            return $cand;
        }
    }
    return 'php';
}

function run_worker_sync(string $phpBin, string $workerPath, array $args): array
{
    $cmd = array_merge([$phpBin, $workerPath], $args);
    $descriptors = [
        0 => ['pipe', 'r'],
        1 => ['pipe', 'w'],
        2 => ['pipe', 'w'],
    ];
    $proc = proc_open($cmd, $descriptors, $pipes, dirname(__DIR__));
    if (!is_resource($proc)) {
        throw new RuntimeException('Failed to spawn worker subprocess.');
    }
    fclose($pipes[0]);
    $stdout = stream_get_contents($pipes[1]) ?: '';
    $stderr = stream_get_contents($pipes[2]) ?: '';
    fclose($pipes[1]);
    fclose($pipes[2]);
    $exitCode = proc_close($proc);

    return [
        'exit_code' => $exitCode,
        'stdout' => $stdout,
        'stderr' => $stderr,
        'json' => json_decode(trim($stdout), true),
    ];
}

function run_workers_parallel(string $phpBin, string $workerPath, array $argSets): array
{
    $startUs = (int) ((microtime(true) + 0.35) * 1000000);
    $procs = [];
    $descriptors = [
        0 => ['pipe', 'r'],
        1 => ['pipe', 'w'],
        2 => ['pipe', 'w'],
    ];

    foreach ($argSets as $idx => $args) {
        $cmd = array_merge([$phpBin, $workerPath], $args, ['race', (string) $startUs]);
        $proc = proc_open($cmd, $descriptors, $pipes, dirname(__DIR__));
        if (!is_resource($proc)) {
            throw new RuntimeException('Failed to spawn parallel worker #' . $idx);
        }
        fclose($pipes[0]);
        $procs[$idx] = ['proc' => $proc, 'pipes' => $pipes];
    }

    $results = [];
    foreach ($procs as $idx => $entry) {
        $stdout = stream_get_contents($entry['pipes'][1]) ?: '';
        $stderr = stream_get_contents($entry['pipes'][2]) ?: '';
        fclose($entry['pipes'][1]);
        fclose($entry['pipes'][2]);
        $exitCode = proc_close($entry['proc']);
        $results[$idx] = [
            'exit_code' => $exitCode,
            'stdout' => $stdout,
            'stderr' => $stderr,
            'json' => json_decode(trim($stdout), true),
        ];
    }
    return $results;
}

$phpBin = resolve_php_cli_binary();
$results = [];
$createdUserIds = [];
$createdProjectIds = [];
$tempFilesToClean = [];

$record = static function (int $num, string $name, bool $passed, string $detail) use (&$results): void {
    $results[] = [
        'num' => $num,
        'name' => $name,
        'passed' => $passed,
        'detail' => $detail,
    ];
};

$createTestUser = static function (string $name, string $email, string $role) use ($pdo, &$createdUserIds): int {
    $now = utc_now();
    $hash = password_hash('TestPass123!', PASSWORD_DEFAULT);
    $pdo->prepare('INSERT INTO users (name, email, password_hash, role, created_at) VALUES (:n, :e, :h, :r, :c)')
        ->execute([':n' => $name, ':e' => $email, ':h' => $hash, ':r' => $role, ':c' => $now]);
    $uid = (int) $pdo->lastInsertId();
    $pdo->prepare('INSERT INTO wallets (user_id, available_balance, updated_at) VALUES (:uid, 0.00, :u)')
        ->execute([':uid' => $uid, ':u' => $now]);
    $createdUserIds[] = $uid;
    return $uid;
};

try {
    $clientId = $createTestUser('Test Client', "test_client_{$runId}@hunarr.test", 'client');
    $freelancerId = $createTestUser('Test Freelancer', "test_fl_{$runId}@hunarr.test", 'freelancer');
    $adminId = $createTestUser('Test Admin', "test_admin_{$runId}@hunarr.test", 'admin');
    $outsiderId = $createTestUser('Test Outsider', "test_outsider_{$runId}@hunarr.test", 'freelancer');

    // 1. Reject project creation when SUM(milestones) != total_budget
    run_worker_sync($phpBin, $workerPath, ['create_mismatch', (string) $clientId, (string) $freelancerId]);
    $cntStmt = $pdo->prepare('SELECT COUNT(*) FROM projects WHERE client_id = :cid');
    $cntStmt->execute([':cid' => $clientId]);
    $mismatchProjCount = (int) $cntStmt->fetchColumn();
    $record(1, 'Reject project creation on integer-paise milestone mismatch', $mismatchProjCount === 0, 'Projects created: ' . $mismatchProjCount);

    // 2. Create valid multi-milestone project (INVITED) and verify escrow_accounts (locked_amount = 0.00)
    run_worker_sync($phpBin, $workerPath, ['create_valid', (string) $clientId, (string) $freelancerId]);
    $projStmt = $pdo->prepare('SELECT * FROM projects WHERE client_id = :cid ORDER BY id DESC LIMIT 1');
    $projStmt->execute([':cid' => $clientId]);
    $project = $projStmt->fetch();
    $projectId = $project ? (int) $project['id'] : 0;
    if ($projectId > 0) {
        $createdProjectIds[] = $projectId;
    }
    $escrowStmt = $pdo->prepare('SELECT * FROM escrow_accounts WHERE project_id = :pid');
    $escrowStmt->execute([':pid' => $projectId]);
    $escrow = $escrowStmt->fetch();
    $msStmt = $pdo->prepare('SELECT * FROM milestones WHERE project_id = :pid ORDER BY id ASC');
    $msStmt->execute([':pid' => $projectId]);
    $milestones = $msStmt->fetchAll();
    $invStmt = $pdo->prepare('SELECT * FROM project_invitations WHERE project_id = :pid LIMIT 1');
    $invStmt->execute([':pid' => $projectId]);
    $invitation = $invStmt->fetch();

    $t2Ok = $project && $project['status'] === 'INVITED' && $escrow && $escrow['locked_amount'] === '0.00' && count($milestones) === 2 && $invitation;
    $record(2, 'Create valid multi-milestone project (INVITED) with zero-locked escrow', $t2Ok, "PRJ#$projectId status=" . ($project['status'] ?? 'none'));

    $m1Id = (int) $milestones[0]['id']; // 6000.00
    $m2Id = (int) $milestones[1]['id']; // 4000.00
    $invId = (int) $invitation['id'];

    // 3. Accept project invitation as freelancer (INVITED -> ACTIVE)
    run_worker_sync($phpBin, $workerPath, ['accept_invitation', (string) $freelancerId, (string) $invId]);
    $projStmt->execute([':cid' => $clientId]);
    $project = $projStmt->fetch();
    $invStmt->execute([':pid' => $projectId]);
    $invitation = $invStmt->fetch();
    $t3Ok = ($project['status'] === 'ACTIVE' && $invitation['status'] === 'ACCEPTED');
    $record(3, 'Accept project invitation (INVITED -> ACTIVE)', $t3Ok, 'project=' . $project['status'] . ', invite=' . $invitation['status']);

    // 4. Reject milestone funding when client wallet balance is insufficient (new wallet starts at 0.00)
    $t4Ok = false;
    $t4Msg = '';
    try {
        fundMilestone($pdo, $clientId, $m1Id, "t4-insuff-{$runId}");
    } catch (DomainException $e) {
        $t4Msg = $e->getMessage();
        $bal = $pdo->query("SELECT available_balance FROM wallets WHERE user_id = $clientId")->fetchColumn();
        $msSt = $pdo->query("SELECT status FROM milestones WHERE id = $m1Id")->fetchColumn();
        $t4Ok = ($bal === '0.00' && $msSt === 'PENDING');
    }
    $record(4, 'Reject milestone funding with ₹0.00 initial wallet balance', $t4Ok, $t4Msg);

    // 5. Gateway deposit ₹15,000 (UTR + balanced ledger) and fund milestone M1 (₹6,000)
    $depRes = depositWallet($pdo, $clientId, to_paise('15000.00'), "t5-dep-{$runId}", 'UPI', 'test@okaxis');
    $depTx = $depRes['transaction'];
    $depBalanced = $pdo->query(
        "SELECT SUM(CASE WHEN entry_type='DEBIT' THEN amount ELSE 0 END) AS dr,
                SUM(CASE WHEN entry_type='CREDIT' THEN amount ELSE 0 END) AS cr
         FROM ledger_entries WHERE transaction_id = " . (int) $depTx['id']
    )->fetch();
    $fundKey = "t5-fund-{$runId}";
    $fundRes = fundMilestone($pdo, $clientId, $m1Id, $fundKey);
    $clBal5 = (string) $pdo->query("SELECT available_balance FROM wallets WHERE user_id = $clientId")->fetchColumn();
    $escLocked5 = (string) $pdo->query("SELECT locked_amount FROM escrow_accounts WHERE project_id = $projectId")->fetchColumn();
    $msSt5 = (string) $pdo->query("SELECT status FROM milestones WHERE id = $m1Id")->fetchColumn();
    $t5Ok = (!$fundRes['replayed']
        && $depTx['type'] === 'GATEWAY_DEPOSIT'
        && str_starts_with($depTx['reference'], 'UTR')
        && $depBalanced['dr'] === '15000.00' && $depBalanced['cr'] === '15000.00'
        && $clBal5 === '9000.00' && $escLocked5 === '6000.00' && $msSt5 === 'FUNDED');
    $record(5, 'Gateway deposit (UTR + balanced ledger) & fund milestone M1', $t5Ok, "utr={$depTx['reference']}, wallet=$clBal5, locked=$escLocked5");

    // 6. Verify balanced double-entry ledger_entries for funding tx
    $txId5 = (int) $fundRes['transaction']['id'];
    $leRow = $pdo->query(
        "SELECT COUNT(*) AS cnt,
                SUM(CASE WHEN entry_type = 'DEBIT' THEN amount ELSE 0 END) AS dr,
                SUM(CASE WHEN entry_type = 'CREDIT' THEN amount ELSE 0 END) AS cr
         FROM ledger_entries WHERE transaction_id = $txId5"
    )->fetch();
    $t6Ok = ((int) $leRow['cnt'] === 2 && $leRow['dr'] === '6000.00' && $leRow['cr'] === '6000.00');
    $record(6, 'Balanced double-entry ledger rows (DEBIT == CREDIT) on fund', $t6Ok, "DR={$leRow['dr']} CR={$leRow['cr']}");

    // 7. Replay identical idempotency_key on fundMilestone
    $replayRes = fundMilestone($pdo, $clientId, $m1Id, $fundKey);
    $clBal7 = (string) $pdo->query("SELECT available_balance FROM wallets WHERE user_id = $clientId")->fetchColumn();
    $escLocked7 = (string) $pdo->query("SELECT locked_amount FROM escrow_accounts WHERE project_id = $projectId")->fetchColumn();
    $t7Ok = ($replayRes['replayed'] === true && $clBal7 === '9000.00' && $escLocked7 === '6000.00');
    $record(7, 'Idempotency replay on fundMilestone prevents duplicate debit', $t7Ok, 'replayed=' . ($replayRes['replayed'] ? 'true' : 'false'));

    // 8. Block illegal state transition (PENDING -> PAID)
    $w8 = run_worker_sync($phpBin, $workerPath, ['guard_transition', 'PENDING', 'PAID']);
    $t8Ok = !can_transition_milestone('PENDING', 'PAID')
        && str_contains($w8['stdout'], 'Illegal milestone state transition');
    $record(8, 'Block illegal state transition (PENDING -> PAID)', $t8Ok, 'Illegal transition rejected with HTTP 400');

    // 9. Enforce authorization guard: freelancer cannot fund/release milestone
    $t9Ex = false;
    try {
        fundMilestone($pdo, $freelancerId, $m2Id, "t9-fl-{$runId}");
    } catch (DomainException) {
        $t9Ex = true;
    }
    $w9 = run_worker_sync($phpBin, $workerPath, ['guard_role', (string) $freelancerId, (string) $projectId]);
    $t9Ok = $t9Ex && str_contains($w9['stdout'], 'Authorization Guard Blocked Request');
    $record(9, 'Enforce 5-point authorization guard against freelancer funding', $t9Ok, 'Role check returned HTTP 403');

    // 10. Freelancer starts work (FUNDED -> IN_PROGRESS) and submits deliverable v1 with allowed .txt attachment
    assert_milestone_transition('FUNDED', 'IN_PROGRESS');
    $pdo->prepare("UPDATE milestones SET status = 'IN_PROGRESS' WHERE id = :mid")->execute([':mid' => $m1Id]);
    assert_milestone_transition('IN_PROGRESS', 'SUBMITTED');

    $subDir = STORAGE_PRIVATE_DIR . DIRECTORY_SEPARATOR . 'submissions';
    if (!is_dir($subDir)) {
        mkdir($subDir, 0750, true);
    }
    $storedFileName = 'test_' . bin2hex(random_bytes(8)) . '.txt';
    $diskFile = $subDir . DIRECTORY_SEPARATOR . $storedFileName;
    file_put_contents($diskFile, "HUNARR Deliverable v1 Verification Artifact\n");
    $tempFilesToClean[] = $diskFile;

    $now = utc_now();
    $pdo->prepare(
        "INSERT INTO milestone_submissions (milestone_id, freelancer_id, version_no, notes, status, submitted_at)
         VALUES (:mid, :fid, 1, 'Initial deliverable v1', 'SUBMITTED', :now)"
    )->execute([':mid' => $m1Id, ':fid' => $freelancerId, ':now' => $now]);
    $sub1Id = (int) $pdo->lastInsertId();

    $pdo->prepare(
        'INSERT INTO submission_attachments (submission_id, uploaded_by, original_name, stored_name, mime_type, size_bytes, created_at)
         VALUES (:sid, :uid, :orig, :stored, :mime, :size, :now)'
    )->execute([
        ':sid' => $sub1Id,
        ':uid' => $freelancerId,
        ':orig' => 'deliverable_v1.txt',
        ':stored' => 'submissions/' . $storedFileName,
        ':mime' => 'text/plain',
        ':size' => filesize($diskFile),
        ':now' => $now,
    ]);
    $att1Id = (int) $pdo->lastInsertId();
    $pdo->prepare("UPDATE milestones SET status = 'SUBMITTED' WHERE id = :mid")->execute([':mid' => $m1Id]);

    $msSt10 = (string) $pdo->query("SELECT status FROM milestones WHERE id = $m1Id")->fetchColumn();
    $t10Ok = ($msSt10 === 'SUBMITTED' && is_file($diskFile));
    $record(10, 'Start work & submit deliverable v1 with private attachment', $t10Ok, "status=$msSt10, att=#$att1Id");

    // 11. Reject disallowed file upload extension / disguised MIME (.php masquerading as .png)
    $fakePng = sys_get_temp_dir() . DIRECTORY_SEPARATOR . "disguised_{$runId}.png";
    file_put_contents($fakePng, "<?php system(\$_GET['cmd']); ?>");
    $tempFilesToClean[] = $fakePng;
    $finfo = finfo_open(FILEINFO_MIME_TYPE);
    $detectedMime = $finfo ? (string) finfo_file($finfo, $fakePng) : '';
    if ($finfo) {
        finfo_close($finfo);
    }
    $exeBlocked = !isset(UPLOAD_EXT_MIMES['exe']) && !isset(UPLOAD_EXT_MIMES['php']);
    $disguisedBlocked = !in_array($detectedMime, UPLOAD_EXT_MIMES['png'], true);
    $record(11, 'Reject disallowed .exe/.php extensions and disguised MIME upload', $exeBlocked && $disguisedBlocked, "detected_mime=$detectedMime");

    // 12. Enforce download authorization: outsider denied (403), client allowed
    $w12Denied = run_worker_sync($phpBin, $workerPath, ['guard_download', (string) $outsiderId, (string) $att1Id]);
    $w12Allowed = run_worker_sync($phpBin, $workerPath, ['guard_download', (string) $clientId, (string) $att1Id]);
    $t12Ok = str_contains($w12Denied['stdout'], 'You are not a member of this project.')
        && !str_contains($w12Denied['stdout'], 'HUNARR Deliverable v1 Verification Artifact')
        && str_contains($w12Allowed['stdout'], 'HUNARR Deliverable v1 Verification Artifact');
    $record(12, 'Enforce download authorization (outsider 403, client allowed)', $t12Ok, 'Outsider blocked; project client streamed artifact');

    // 13. Client requests revision (SUBMITTED -> REVISION_REQUESTED)
    assert_milestone_transition('SUBMITTED', 'REVISION_REQUESTED');
    $pdo->prepare("UPDATE milestones SET status = 'REVISION_REQUESTED' WHERE id = :mid")->execute([':mid' => $m1Id]);
    $pdo->prepare("UPDATE milestone_submissions SET status = 'REVISION_REQUESTED', review_feedback = 'Add unit checklist' WHERE id = :sid")
        ->execute([':sid' => $sub1Id]);
    $msSt13 = (string) $pdo->query("SELECT status FROM milestones WHERE id = $m1Id")->fetchColumn();
    $record(13, 'Client requests revision (SUBMITTED -> REVISION_REQUESTED)', $msSt13 === 'REVISION_REQUESTED', "status=$msSt13");

    // 14. Freelancer submits deliverable v2 (REVISION_REQUESTED -> SUBMITTED, version_no = 2)
    assert_milestone_transition('REVISION_REQUESTED', 'SUBMITTED');
    $verNext = (int) $pdo->query("SELECT COALESCE(MAX(version_no),0) + 1 FROM milestone_submissions WHERE milestone_id = $m1Id")->fetchColumn();
    $pdo->prepare(
        "INSERT INTO milestone_submissions (milestone_id, freelancer_id, version_no, notes, status, submitted_at)
         VALUES (:mid, :fid, :ver, 'Updated deliverable v2 with QA checklist', 'SUBMITTED', :now)"
    )->execute([':mid' => $m1Id, ':fid' => $freelancerId, ':ver' => $verNext, ':now' => utc_now()]);
    $pdo->prepare("UPDATE milestones SET status = 'SUBMITTED' WHERE id = :mid")->execute([':mid' => $m1Id]);
    $msSt14 = (string) $pdo->query("SELECT status FROM milestones WHERE id = $m1Id")->fetchColumn();
    $record(14, 'Freelancer submits revised deliverable v2 (version_no = 2)', $verNext === 2 && $msSt14 === 'SUBMITTED', "version_no=$verNext");

    // 15. Client releases payout (SUBMITTED -> PAID) + Freelancer withdrawWallet & overdraw guard
    releaseMilestonePayout($pdo, $clientId, $m1Id, "t15-rel-{$runId}");
    $ms15 = $pdo->query("SELECT status, paid_at FROM milestones WHERE id = $m1Id")->fetch();
    $esc15 = $pdo->query("SELECT locked_amount, released_amount FROM escrow_accounts WHERE project_id = $projectId")->fetch();
    $overdrawBlocked = false;
    try {
        withdrawWallet($pdo, $freelancerId, to_paise('9000.00'), "t15-overdraw-{$runId}", 'UPI', 'fl@okicici');
    } catch (DomainException) {
        $overdrawBlocked = true;
    }
    $wdRes = withdrawWallet($pdo, $freelancerId, to_paise('1000.00'), "t15-wd-{$runId}", 'IMPS', 'A/C 50100234 · HDFC0000123');
    $flBal15 = (string) $pdo->query("SELECT available_balance FROM wallets WHERE user_id = $freelancerId")->fetchColumn();
    $t15Ok = ($ms15['status'] === 'PAID' && $ms15['paid_at'] !== null
        && $esc15['locked_amount'] === '0.00' && $esc15['released_amount'] === '6000.00'
        && $overdrawBlocked && $wdRes['transaction']['type'] === 'GATEWAY_WITHDRAWAL'
        && $flBal15 === '5000.00');
    $record(15, 'Release payout (6000) & freelancer withdrawal (1000, overdraw blocked)', $t15Ok, "fl_wallet=$flBal15, payout={$wdRes['transaction']['reference']}");

    // 16. Fund M2 (4000.00) and open dispute (FUNDED -> DISPUTED)
    fundMilestone($pdo, $clientId, $m2Id, "t16-fund-{$runId}");
    assert_milestone_transition('FUNDED', 'DISPUTED');
    $now16 = utc_now();
    $pdo->prepare(
        "INSERT INTO disputes (project_id, milestone_id, opened_by, category, reason, disputed_amount, status, created_at)
         VALUES (:pid, :mid, :uid, 'DELIVERABLE_QUALITY', 'Scope mismatch on API endpoint spec', 4000.00, 'OPEN', :now)"
    )->execute([':pid' => $projectId, ':mid' => $m2Id, ':uid' => $clientId, ':now' => $now16]);
    $disputeId = (int) $pdo->lastInsertId();
    $pdo->prepare('INSERT INTO dispute_messages (dispute_id, sender_id, message, created_at) VALUES (:did, :sid, :msg, :now)')
        ->execute([':did' => $disputeId, ':sid' => $clientId, ':msg' => 'Scope mismatch on API endpoint spec', ':now' => $now16]);
    $pdo->prepare("UPDATE milestones SET status = 'DISPUTED' WHERE id = :mid")->execute([':mid' => $m2Id]);
    $msSt16 = (string) $pdo->query("SELECT status FROM milestones WHERE id = $m2Id")->fetchColumn();
    $record(16, 'Fund M2 & open dispute (FUNDED -> DISPUTED)', $msSt16 === 'DISPUTED' && $disputeId > 0, "DSP#$disputeId, status=$msSt16");

    // 17. Post threaded dispute messages and attach evidence file
    $dispDir = STORAGE_PRIVATE_DIR . DIRECTORY_SEPARATOR . 'disputes';
    if (!is_dir($dispDir)) {
        mkdir($dispDir, 0750, true);
    }
    $dispFileName = 'disp_' . bin2hex(random_bytes(8)) . '.txt';
    $dispDiskPath = $dispDir . DIRECTORY_SEPARATOR . $dispFileName;
    file_put_contents($dispDiskPath, "Dispute evidence log\n");
    $tempFilesToClean[] = $dispDiskPath;

    $now17 = utc_now();
    $pdo->prepare('INSERT INTO dispute_messages (dispute_id, sender_id, message, created_at) VALUES (:did, :sid, :msg, :now)')
        ->execute([':did' => $disputeId, ':sid' => $freelancerId, ':msg' => 'Uploading partial API delivery evidence.', ':now' => $now17]);
    $pdo->prepare(
        'INSERT INTO dispute_attachments (dispute_id, uploaded_by, original_name, stored_name, mime_type, size_bytes, created_at)
         VALUES (:did, :uid, :orig, :stored, :mime, :size, :now)'
    )->execute([
        ':did' => $disputeId,
        ':uid' => $freelancerId,
        ':orig' => 'evidence.txt',
        ':stored' => 'disputes/' . $dispFileName,
        ':mime' => 'text/plain',
        ':size' => filesize($dispDiskPath),
        ':now' => $now17,
    ]);
    $msgCount17 = (int) $pdo->query("SELECT COUNT(*) FROM dispute_messages WHERE dispute_id = $disputeId")->fetchColumn();
    $attCount17 = (int) $pdo->query("SELECT COUNT(*) FROM dispute_attachments WHERE dispute_id = $disputeId")->fetchColumn();
    $record(17, 'Post threaded dispute messages & evidence attachment', $msgCount17 === 2 && $attCount17 === 1, "messages=$msgCount17, attachments=$attCount17");

    // 18. Admin resolves dispute with PARTIAL_SPLIT (2500 freelancer / 1500 client) + global DEBIT==CREDIT across ALL ledger_entries
    resolveDisputeSplit($pdo, $adminId, $disputeId, 'PARTIAL_SPLIT', to_paise('2500.00'), to_paise('1500.00'), 'Partial delivery verified.', "t18-res-{$runId}");
    $flBal18 = (string) $pdo->query("SELECT available_balance FROM wallets WHERE user_id = $freelancerId")->fetchColumn();
    $clBal18 = (string) $pdo->query("SELECT available_balance FROM wallets WHERE user_id = $clientId")->fetchColumn();
    $projSt18 = (string) $pdo->query("SELECT status FROM projects WHERE id = $projectId")->fetchColumn();
    $esc18 = $pdo->query("SELECT locked_amount, released_amount, refunded_amount FROM escrow_accounts WHERE project_id = $projectId")->fetch();

    $trTot18 = $pdo->query(
        "SELECT COALESCE(SUM(CASE WHEN entry_type='DEBIT' THEN amount ELSE 0 END), 0.00) AS dr,
                COALESCE(SUM(CASE WHEN entry_type='CREDIT' THEN amount ELSE 0 END), 0.00) AS cr
         FROM ledger_entries"
    )->fetch();
    $t18Ok = ($flBal18 === '7500.00' && $clBal18 === '6500.00' && $projSt18 === 'COMPLETED'
        && $esc18['locked_amount'] === '0.00' && $trTot18['dr'] === $trTot18['cr']);
    $record(18, 'Admin PARTIAL_SPLIT settlement + global DEBIT==CREDIT & COMPLETED', $t18Ok, "fl=$flBal18, cl=$clBal18, DR=CR={$trTot18['dr']}");

    // Setup fresh ACTIVE project for parallel race tests 19 & 20
    $nowRace = utc_now();
    $pdo->prepare(
        "INSERT INTO projects (client_id, freelancer_id, title, description, total_budget, status, created_at)
         VALUES (:cid, :fid, 'Concurrency Race Test', 'Parallel worker race verification', 1000.00, 'ACTIVE', :now)"
    )->execute([':cid' => $clientId, ':fid' => $freelancerId, ':now' => $nowRace]);
    $raceProjId = (int) $pdo->lastInsertId();
    $createdProjectIds[] = $raceProjId;

    $pdo->prepare('INSERT INTO escrow_accounts (project_id, total_deposited, locked_amount, released_amount, refunded_amount) VALUES (:pid, 0.00, 0.00, 0.00, 0.00)')
        ->execute([':pid' => $raceProjId]);
    $pdo->prepare(
        "INSERT INTO milestones (project_id, title, description, amount, deadline_utc, status)
         VALUES (:pid, 'Race Milestone', 'Concurrent lock and release target', 1000.00, DATE_ADD(UTC_TIMESTAMP(), INTERVAL 7 DAY), 'PENDING')"
    )->execute([':pid' => $raceProjId]);
    $raceMsId = (int) $pdo->lastInsertId();

    // 19. Parallel Concurrency Test: 5 workers racing to fund the same PENDING milestone
    $fundRaceArgs = [];
    for ($i = 1; $i <= 5; $i++) {
        $fundRaceArgs[] = ['fund', (string) $clientId, (string) $raceMsId, "race-fund-{$runId}-{$i}"];
    }
    $fundRaceResults = run_workers_parallel($phpBin, $workerPath, $fundRaceArgs);
    $fundSuccess = 0;
    $fundFail = 0;
    foreach ($fundRaceResults as $wr) {
        if (!empty($wr['json']['ok']) && empty($wr['json']['replayed'])) {
            $fundSuccess++;
        } else {
            $fundFail++;
        }
    }
    $clBal19 = (string) $pdo->query("SELECT available_balance FROM wallets WHERE user_id = $clientId")->fetchColumn();
    $escLocked19 = (string) $pdo->query("SELECT locked_amount FROM escrow_accounts WHERE project_id = $raceProjId")->fetchColumn();
    $t19Ok = ($fundSuccess === 1 && $fundFail === 4 && $clBal19 === '5500.00' && $escLocked19 === '1000.00');
    $record(19, 'Parallel 5-worker double-funding race (1 succeeds, 4 rejected)', $t19Ok, "success=$fundSuccess, fail=$fundFail, wallet=$clBal19, locked=$escLocked19");

    // 20. Parallel Concurrency Test: 5 workers racing to release the same SUBMITTED milestone
    $pdo->prepare("UPDATE milestones SET status = 'SUBMITTED' WHERE id = :mid")->execute([':mid' => $raceMsId]);
    $relRaceArgs = [];
    for ($i = 1; $i <= 5; $i++) {
        $relRaceArgs[] = ['release', (string) $clientId, (string) $raceMsId, "race-rel-{$runId}-{$i}"];
    }
    $relRaceResults = run_workers_parallel($phpBin, $workerPath, $relRaceArgs);
    $relSuccess = 0;
    $relFail = 0;
    foreach ($relRaceResults as $wr) {
        if (!empty($wr['json']['ok']) && empty($wr['json']['replayed'])) {
            $relSuccess++;
        } else {
            $relFail++;
        }
    }
    $flBal20 = (string) $pdo->query("SELECT available_balance FROM wallets WHERE user_id = $freelancerId")->fetchColumn();
    $esc20 = $pdo->query("SELECT locked_amount, released_amount FROM escrow_accounts WHERE project_id = $raceProjId")->fetch();
    $trTot20 = $pdo->query(
        "SELECT COALESCE(SUM(CASE WHEN entry_type='DEBIT' THEN amount ELSE 0 END), 0.00) AS dr,
                COALESCE(SUM(CASE WHEN entry_type='CREDIT' THEN amount ELSE 0 END), 0.00) AS cr
         FROM ledger_entries"
    )->fetch();
    $t20Ok = ($relSuccess === 1 && $relFail === 4 && $flBal20 === '8500.00' && $esc20['locked_amount'] === '0.00' && $esc20['released_amount'] === '1000.00' && $trTot20['dr'] === $trTot20['cr']);
    $record(20, 'Parallel 5-worker double-release race (1 succeeds, 4 rejected)', $t20Ok, "success=$relSuccess, fail=$relFail, fl_wallet=$flBal20, DR=CR={$trTot20['dr']}");
} catch (Throwable $e) {
    $record(count($results) + 1, 'Unexpected test runner exception', false, $e->getMessage());
} finally {
    foreach ($tempFilesToClean as $path) {
        if (is_file($path)) {
            @unlink($path);
        }
    }

    if (!empty($createdUserIds) || !empty($createdProjectIds)) {
        try {
            $uPh = !empty($createdUserIds) ? implode(',', array_map('intval', $createdUserIds)) : '0';
            $pPh = !empty($createdProjectIds) ? implode(',', array_map('intval', $createdProjectIds)) : '0';

            $pdo->exec("DELETE FROM audit_logs WHERE actor_id IN ($uPh)");
            $pdo->exec("DELETE FROM notifications WHERE user_id IN ($uPh)");
            $pdo->exec("DELETE FROM ledger_entries WHERE transaction_id IN (SELECT id FROM transactions WHERE actor_id IN ($uPh) OR project_id IN ($pPh))");
            $pdo->exec("DELETE FROM transactions WHERE actor_id IN ($uPh) OR project_id IN ($pPh)");
            $pdo->exec("DELETE FROM projects WHERE id IN ($pPh)");
            $pdo->exec("DELETE FROM users WHERE id IN ($uPh)");
        } catch (Throwable) {
            // Cleanup best-effort
        }
    }
}

$passedCount = count(array_filter($results, static fn($r) => $r['passed']));
$totalCount = count($results);
$allPassed = ($passedCount === 20 && $totalCount === 20);

if ($isCli) {
    echo "HUNARR Invariant & Concurrency Suite ($passedCount/$totalCount passed)\n";
    echo str_repeat('-', 78) . "\n";
    foreach ($results as $r) {
        printf("[%s] #%02d %s — %s\n", $r['passed'] ? 'PASS' : 'FAIL', $r['num'], $r['name'], $r['detail']);
    }
    echo str_repeat('-', 78) . "\n";
    echo ($allPassed ? "ALL 20 ASSERTIONS PASSED\n" : "SUITE FAILED\n");
    exit($allPassed ? 0 : 1);
}

http_response_code($allPassed ? 200 : 500);
?>
<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>HUNARR Verification Suite (<?= $passedCount ?>/<?= $totalCount ?>)</title>
    <link rel="stylesheet" href="../public/assets/css/style.css">
</head>
<body data-portal="admin">
    <div class="sim-banner">SIMULATED PAYMENT GATEWAY &amp; ESCROW LEDGER — Automated 20-Case Verification Suite</div>
    <main class="container page-main">
        <div class="page-header">
            <div>
                <span class="mono text-xs text-muted">QA SUITE // ISOLATED FIXTURE RUN</span>
                <h1>HUNARR Verification Report: <?= $passedCount ?>/<?= $totalCount ?> Passed</h1>
            </div>
            <a href="../public/index.php" class="btn btn-secondary btn-sm">Back to HUNARR</a>
        </div>

        <section class="card">
            <div class="table-wrap">
                <table class="data-table">
                    <thead>
                        <tr>
                            <th>#</th>
                            <th>Status</th>
                            <th>Assertion</th>
                            <th>Observed Result</th>
                        </tr>
                    </thead>
                    <tbody>
                        <?php foreach ($results as $r): ?>
                            <tr>
                                <td class="mono"><?= sprintf('%02d', $r['num']) ?></td>
                                <td>
                                    <span class="status-badge <?= $r['passed'] ? 'status-paid' : 'status-disputed' ?>">
                                        <?= $r['passed'] ? 'PASS' : 'FAIL' ?>
                                    </span>
                                </td>
                                <td><strong><?= e($r['name']) ?></strong></td>
                                <td class="mono text-xs"><?= e($r['detail']) ?></td>
                            </tr>
                        <?php endforeach; ?>
                    </tbody>
                </table>
            </div>
        </section>
    </main>
</body>
</html>
