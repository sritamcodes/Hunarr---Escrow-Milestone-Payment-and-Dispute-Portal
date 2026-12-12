<?php
declare(strict_types=1);

require_once __DIR__ . '/core.php';

const ESCROW_HELD_STATUSES = [
    'FUNDED',
    'IN_PROGRESS',
    'SUBMITTED',
    'UNDER_REVIEW',
    'REVISION_REQUESTED',
    'APPROVED',
    'DISPUTED',
];

function generate_tx_reference(string $prefix): string
{
    return 'TXN-' . strtoupper($prefix) . '-' . strtoupper(bin2hex(random_bytes(5)));
}

function generate_gateway_utr(string $prefix = 'UTR'): string
{
    return strtoupper($prefix) . gmdate('YmdHis') . strtoupper(bin2hex(random_bytes(3)));
}

function get_gateway_clearing_wallet_id(PDO $pdo): int
{
    $stmt = $pdo->query(
        "SELECT w.id
         FROM wallets w
         INNER JOIN users u ON u.id = w.user_id
         WHERE u.role = 'admin'
         ORDER BY w.id ASC
         LIMIT 1"
    );
    $wid = $stmt ? $stmt->fetchColumn() : false;
    if ($wid === false) {
        throw new RuntimeException('Gateway settlement clearing wallet (admin) not found.');
    }
    return (int) $wid;
}

function find_idempotent_tx(PDO $pdo, int $actorId, string $idempotencyKey): ?array
{
    $stmt = $pdo->prepare(
        'SELECT * FROM transactions WHERE actor_id = :actor_id AND idempotency_key = :key LIMIT 1 FOR UPDATE'
    );
    $stmt->execute([':actor_id' => $actorId, ':key' => $idempotencyKey]);
    $row = $stmt->fetch();
    return $row ?: null;
}

/**
 * Lock wallet rows in deterministic user_id ASC order to prevent deadlocks.
 *
 * @param int[] $userIds
 * @return array<int, array<string, mixed>>
 */
function lock_wallets_ordered(PDO $pdo, array $userIds): array
{
    $unique = array_values(array_unique(array_map('intval', $userIds)));
    sort($unique, SORT_NUMERIC);

    $wallets = [];
    $stmt = $pdo->prepare('SELECT id, user_id, available_balance FROM wallets WHERE user_id = :uid LIMIT 1 FOR UPDATE');
    foreach ($unique as $uid) {
        $stmt->execute([':uid' => $uid]);
        $row = $stmt->fetch();
        if (!$row) {
            throw new RuntimeException('Wallet record missing for user #' . $uid);
        }
        $row['id'] = (int) $row['id'];
        $row['user_id'] = (int) $row['user_id'];
        $wallets[$uid] = $row;
    }

    return $wallets;
}

/**
 * Assert balanced double-entry rows (SUM(DEBIT) == SUM(CREDIT)) in integer paise.
 *
 * @param array<int, array<string, mixed>> $entries
 */
function assert_tx_balanced(array $entries): void
{
    $debits = 0;
    $credits = 0;
    foreach ($entries as $entry) {
        $paise = (int) $entry['amount_paise'];
        if ($paise <= 0) {
            throw new RuntimeException('Ledger entry amount must be positive.');
        }
        if ($entry['entry_type'] === 'DEBIT') {
            $debits += $paise;
        } elseif ($entry['entry_type'] === 'CREDIT') {
            $credits += $paise;
        } else {
            throw new RuntimeException('Invalid ledger entry type.');
        }
    }

    if ($debits <= 0 || $debits !== $credits) {
        throw new RuntimeException(
            sprintf('Unbalanced ledger transaction: DEBIT=%d paise, CREDIT=%d paise.', $debits, $credits)
        );
    }
}

/**
 * Assert project escrow_accounts.locked_amount equals SUM(amount) of active held milestones.
 */
function assert_escrow_invariant(PDO $pdo, int $projectId): void
{
    $escrowStmt = $pdo->prepare('SELECT locked_amount FROM escrow_accounts WHERE project_id = :pid LIMIT 1 FOR UPDATE');
    $escrowStmt->execute([':pid' => $projectId]);
    $lockedRaw = $escrowStmt->fetchColumn();
    if ($lockedRaw === false) {
        throw new RuntimeException('Escrow account missing for project #' . $projectId);
    }

    $placeholders = implode(',', array_fill(0, count(ESCROW_HELD_STATUSES), '?'));
    $msStmt = $pdo->prepare(
        "SELECT COALESCE(SUM(amount), 0.00) FROM milestones WHERE project_id = ? AND status IN ($placeholders)"
    );
    $msStmt->execute(array_merge([$projectId], ESCROW_HELD_STATUSES));
    $heldRaw = (string) $msStmt->fetchColumn();

    $lockedPaise = to_paise((string) $lockedRaw);
    $heldPaise = to_paise($heldRaw);

    if ($lockedPaise !== $heldPaise) {
        throw new RuntimeException(
            sprintf(
                'Escrow lock invariant violated for project #%d: escrow=%d paise, milestones=%d paise.',
                $projectId,
                $lockedPaise,
                $heldPaise
            )
        );
    }
}

function insert_ledger_entries(PDO $pdo, int $txId, array $entries, string $now): void
{
    $stmt = $pdo->prepare(
        'INSERT INTO ledger_entries (transaction_id, wallet_id, escrow_account_id, milestone_id, entry_type, amount, created_at)
         VALUES (:tx_id, :wallet_id, :escrow_id, :milestone_id, :entry_type, :amount, :created_at)'
    );

    foreach ($entries as $entry) {
        $stmt->execute([
            ':tx_id' => $txId,
            ':wallet_id' => $entry['wallet_id'] ?? null,
            ':escrow_id' => $entry['escrow_account_id'] ?? null,
            ':milestone_id' => $entry['milestone_id'] ?? null,
            ':entry_type' => $entry['entry_type'],
            ':amount' => paise_to_decimal((int) $entry['amount_paise']),
            ':created_at' => $now,
        ]);
    }
}

function maybe_complete_project(PDO $pdo, int $projectId): bool
{
    $stmt = $pdo->prepare(
        "SELECT COUNT(*) FROM milestones WHERE project_id = :pid AND status NOT IN ('PAID', 'RESOLVED')"
    );
    $stmt->execute([':pid' => $projectId]);
    $remaining = (int) $stmt->fetchColumn();

    if ($remaining === 0) {
        $upd = $pdo->prepare("UPDATE projects SET status = 'COMPLETED' WHERE id = :pid AND status = 'ACTIVE'");
        $upd->execute([':pid' => $projectId]);
        return true;
    }

    return false;
}

function depositWallet(
    PDO $pdo,
    int $clientId,
    int $amountPaise,
    string $idempotencyKey,
    string $method = 'UPI',
    string $instrument = ''
): array {
    $idempotencyKey = trim($idempotencyKey);
    $method = strtoupper(trim($method));
    $instrument = mb_substr(trim($instrument), 0, 120);

    if (!in_array($method, ['UPI', 'CARD', 'NETBANKING'], true)) {
        throw new InvalidArgumentException('Unsupported payment gateway method.');
    }
    if ($amountPaise <= 0 || $amountPaise > 50000000) {
        throw new InvalidArgumentException('Deposit amount must be between ₹0.01 and ₹5,00,000.00.');
    }
    if ($idempotencyKey === '' || strlen($idempotencyKey) > 100) {
        throw new InvalidArgumentException('Valid idempotency key is required.');
    }

    $ownTx = !$pdo->inTransaction();
    if ($ownTx) {
        $pdo->beginTransaction();
    }

    try {
        $existing = find_idempotent_tx($pdo, $clientId, $idempotencyKey);
        if ($existing) {
            if ($ownTx) {
                $pdo->commit();
            }
            return ['transaction' => $existing, 'replayed' => true];
        }

        $roleStmt = $pdo->prepare('SELECT role FROM users WHERE id = :id LIMIT 1');
        $roleStmt->execute([':id' => $clientId]);
        if ($roleStmt->fetchColumn() !== 'client') {
            throw new DomainException('Only client accounts can deposit funds via gateway.');
        }

        $wallets = lock_wallets_ordered($pdo, [$clientId]);
        $wallet = $wallets[$clientId];
        $clearingWalletId = get_gateway_clearing_wallet_id($pdo);
        $newBalancePaise = to_paise((string) $wallet['available_balance']) + $amountPaise;

        $now = utc_now();
        $pdo->prepare('UPDATE wallets SET available_balance = :bal, updated_at = :now WHERE id = :wid')
            ->execute([
                ':bal' => paise_to_decimal($newBalancePaise),
                ':now' => $now,
                ':wid' => $wallet['id'],
            ]);

        $reference = generate_gateway_utr('UTR');
        $insTx = $pdo->prepare(
            "INSERT INTO transactions (reference, actor_id, idempotency_key, project_id, milestone_id, type, amount, status, created_at)
             VALUES (:ref, :actor, :ikey, NULL, NULL, 'GATEWAY_DEPOSIT', :amt, 'COMPLETED', :now)"
        );
        $insTx->execute([
            ':ref' => $reference,
            ':actor' => $clientId,
            ':ikey' => $idempotencyKey,
            ':amt' => paise_to_decimal($amountPaise),
            ':now' => $now,
        ]);
        $txId = (int) $pdo->lastInsertId();

        $entries = [
            [
                'wallet_id' => $clearingWalletId,
                'escrow_account_id' => null,
                'milestone_id' => null,
                'entry_type' => 'DEBIT',
                'amount_paise' => $amountPaise,
            ],
            [
                'wallet_id' => $wallet['id'],
                'escrow_account_id' => null,
                'milestone_id' => null,
                'entry_type' => 'CREDIT',
                'amount_paise' => $amountPaise,
            ],
        ];
        assert_tx_balanced($entries);
        insert_ledger_entries($pdo, $txId, $entries, $now);

        notify_user(
            $clientId,
            'Gateway Deposit Confirmed',
            sprintf('%s credited to wallet via %s (%s).', format_inr($amountPaise, true), $method, $reference),
            '/public/dashboard/index.php'
        );

        log_audit($clientId, 'GATEWAY_DEPOSIT', 'wallet', $wallet['id'], [
            'reference' => $reference,
            'method' => $method,
            'instrument' => $instrument,
            'amount' => paise_to_decimal($amountPaise),
            'new_balance' => paise_to_decimal($newBalancePaise),
        ]);

        $txStmt = $pdo->prepare('SELECT * FROM transactions WHERE id = :id LIMIT 1');
        $txStmt->execute([':id' => $txId]);
        $tx = $txStmt->fetch();

        if ($ownTx) {
            $pdo->commit();
        }
        return ['transaction' => $tx, 'replayed' => false];
    } catch (Throwable $e) {
        if ($ownTx && $pdo->inTransaction()) {
            $pdo->rollBack();
        }
        throw $e;
    }
}

function withdrawWallet(
    PDO $pdo,
    int $freelancerId,
    int $amountPaise,
    string $idempotencyKey,
    string $payoutMethod = 'UPI',
    string $destination = ''
): array {
    $idempotencyKey = trim($idempotencyKey);
    $payoutMethod = strtoupper(trim($payoutMethod));
    $destination = mb_substr(trim($destination), 0, 120);

    if (!in_array($payoutMethod, ['UPI', 'IMPS'], true)) {
        throw new InvalidArgumentException('Unsupported payout method. Choose UPI or IMPS.');
    }
    if ($amountPaise <= 0 || $amountPaise > 50000000) {
        throw new InvalidArgumentException('Withdrawal amount must be between ₹0.01 and ₹5,00,000.00.');
    }
    if ($destination === '') {
        throw new InvalidArgumentException('Payout destination (UPI ID or Bank Account) is required.');
    }
    if ($idempotencyKey === '' || strlen($idempotencyKey) > 100) {
        throw new InvalidArgumentException('Valid idempotency key is required.');
    }

    $ownTx = !$pdo->inTransaction();
    if ($ownTx) {
        $pdo->beginTransaction();
    }

    try {
        $existing = find_idempotent_tx($pdo, $freelancerId, $idempotencyKey);
        if ($existing) {
            if ($ownTx) {
                $pdo->commit();
            }
            return ['transaction' => $existing, 'replayed' => true];
        }

        $roleStmt = $pdo->prepare('SELECT role FROM users WHERE id = :id LIMIT 1');
        $roleStmt->execute([':id' => $freelancerId]);
        if ($roleStmt->fetchColumn() !== 'freelancer') {
            throw new DomainException('Only freelancer accounts can withdraw earned balances.');
        }

        $wallets = lock_wallets_ordered($pdo, [$freelancerId]);
        $wallet = $wallets[$freelancerId];
        $clearingWalletId = get_gateway_clearing_wallet_id($pdo);

        $currentBalancePaise = to_paise((string) $wallet['available_balance']);
        if ($currentBalancePaise < $amountPaise) {
            throw new DomainException(
                sprintf(
                    'Insufficient available balance (%s available, %s requested).',
                    format_inr($currentBalancePaise, true),
                    format_inr($amountPaise, true)
                )
            );
        }

        $newBalancePaise = $currentBalancePaise - $amountPaise;
        $now = utc_now();

        $pdo->prepare('UPDATE wallets SET available_balance = :bal, updated_at = :now WHERE id = :wid')
            ->execute([
                ':bal' => paise_to_decimal($newBalancePaise),
                ':now' => $now,
                ':wid' => $wallet['id'],
            ]);

        $reference = generate_gateway_utr('PAYOUT');
        $insTx = $pdo->prepare(
            "INSERT INTO transactions (reference, actor_id, idempotency_key, project_id, milestone_id, type, amount, status, created_at)
             VALUES (:ref, :actor, :ikey, NULL, NULL, 'GATEWAY_WITHDRAWAL', :amt, 'COMPLETED', :now)"
        );
        $insTx->execute([
            ':ref' => $reference,
            ':actor' => $freelancerId,
            ':ikey' => $idempotencyKey,
            ':amt' => paise_to_decimal($amountPaise),
            ':now' => $now,
        ]);
        $txId = (int) $pdo->lastInsertId();

        $entries = [
            [
                'wallet_id' => $wallet['id'],
                'escrow_account_id' => null,
                'milestone_id' => null,
                'entry_type' => 'DEBIT',
                'amount_paise' => $amountPaise,
            ],
            [
                'wallet_id' => $clearingWalletId,
                'escrow_account_id' => null,
                'milestone_id' => null,
                'entry_type' => 'CREDIT',
                'amount_paise' => $amountPaise,
            ],
        ];
        assert_tx_balanced($entries);
        insert_ledger_entries($pdo, $txId, $entries, $now);

        notify_user(
            $freelancerId,
            'Payout Settled via ' . $payoutMethod,
            sprintf('%s dispatched to %s (%s).', format_inr($amountPaise, true), $destination, $reference),
            '/public/dashboard/index.php'
        );

        log_audit($freelancerId, 'GATEWAY_WITHDRAWAL', 'wallet', $wallet['id'], [
            'reference' => $reference,
            'payout_method' => $payoutMethod,
            'destination' => $destination,
            'amount' => paise_to_decimal($amountPaise),
            'new_balance' => paise_to_decimal($newBalancePaise),
        ]);

        $txStmt = $pdo->prepare('SELECT * FROM transactions WHERE id = :id LIMIT 1');
        $txStmt->execute([':id' => $txId]);
        $tx = $txStmt->fetch();

        if ($ownTx) {
            $pdo->commit();
        }
        return ['transaction' => $tx, 'replayed' => false];
    } catch (Throwable $e) {
        if ($ownTx && $pdo->inTransaction()) {
            $pdo->rollBack();
        }
        throw $e;
    }
}

function fundMilestone(PDO $pdo, int $clientId, int $milestoneId, string $idempotencyKey): array
{
    $idempotencyKey = trim($idempotencyKey);
    if ($idempotencyKey === '' || strlen($idempotencyKey) > 100) {
        throw new InvalidArgumentException('Valid idempotency key is required.');
    }

    $ownTx = !$pdo->inTransaction();
    if ($ownTx) {
        $pdo->beginTransaction();
    }

    try {
        $existing = find_idempotent_tx($pdo, $clientId, $idempotencyKey);
        if ($existing) {
            if ($ownTx) {
                $pdo->commit();
            }
            return ['transaction' => $existing, 'replayed' => true];
        }

        $preStmt = $pdo->prepare(
            'SELECT m.project_id, p.client_id
             FROM milestones m
             INNER JOIN projects p ON p.id = m.project_id
             WHERE m.id = :mid
             LIMIT 1'
        );
        $preStmt->execute([':mid' => $milestoneId]);
        $pre = $preStmt->fetch();
        if (!$pre) {
            throw new DomainException('Milestone not found.');
        }

        $projectId = (int) $pre['project_id'];
        if ((int) $pre['client_id'] !== $clientId) {
            throw new DomainException('Only the project client can fund this milestone.');
        }

        // Deterministic lock order: wallets -> escrow_accounts -> milestones -> projects
        $wallets = lock_wallets_ordered($pdo, [$clientId]);
        $wallet = $wallets[$clientId];

        $escrowStmt = $pdo->prepare('SELECT * FROM escrow_accounts WHERE project_id = :pid LIMIT 1 FOR UPDATE');
        $escrowStmt->execute([':pid' => $projectId]);
        $escrow = $escrowStmt->fetch();
        if (!$escrow) {
            throw new RuntimeException('Escrow account missing for project #' . $projectId);
        }

        $msStmt = $pdo->prepare('SELECT * FROM milestones WHERE id = :mid LIMIT 1 FOR UPDATE');
        $msStmt->execute([':mid' => $milestoneId]);
        $milestone = $msStmt->fetch();

        $projStmt = $pdo->prepare('SELECT * FROM projects WHERE id = :pid LIMIT 1 FOR UPDATE');
        $projStmt->execute([':pid' => $projectId]);
        $project = $projStmt->fetch();

        if (!$milestone || !$project || (int) $project['client_id'] !== $clientId) {
            throw new DomainException('Project authorization failed.');
        }
        if ($project['status'] !== 'ACTIVE') {
            throw new DomainException('Project must be ACTIVE before locking milestone escrow.');
        }
        if ($milestone['status'] !== 'PENDING') {
            throw new DomainException('Only PENDING milestones can be funded.');
        }

        $amountPaise = to_paise((string) $milestone['amount']);
        $walletPaise = to_paise((string) $wallet['available_balance']);
        if ($walletPaise < $amountPaise) {
            throw new DomainException(
                sprintf(
                    'Insufficient wallet balance (%s available, %s required).',
                    format_inr($walletPaise, true),
                    format_inr($amountPaise, true)
                )
            );
        }

        $newWalletPaise = $walletPaise - $amountPaise;
        $newDepositedPaise = to_paise((string) $escrow['total_deposited']) + $amountPaise;
        $newLockedPaise = to_paise((string) $escrow['locked_amount']) + $amountPaise;
        $now = utc_now();

        $pdo->prepare('UPDATE wallets SET available_balance = :bal, updated_at = :now WHERE id = :wid')
            ->execute([
                ':bal' => paise_to_decimal($newWalletPaise),
                ':now' => $now,
                ':wid' => $wallet['id'],
            ]);

        $pdo->prepare(
            'UPDATE escrow_accounts SET total_deposited = :dep, locked_amount = :locked WHERE id = :eid'
        )->execute([
            ':dep' => paise_to_decimal($newDepositedPaise),
            ':locked' => paise_to_decimal($newLockedPaise),
            ':eid' => (int) $escrow['id'],
        ]);

        $pdo->prepare("UPDATE milestones SET status = 'FUNDED' WHERE id = :mid")
            ->execute([':mid' => $milestoneId]);

        $reference = generate_tx_reference('LOCK');
        $insTx = $pdo->prepare(
            "INSERT INTO transactions (reference, actor_id, idempotency_key, project_id, milestone_id, type, amount, status, created_at)
             VALUES (:ref, :actor, :ikey, :pid, :mid, 'FUND_MILESTONE', :amt, 'COMPLETED', :now)"
        );
        $insTx->execute([
            ':ref' => $reference,
            ':actor' => $clientId,
            ':ikey' => $idempotencyKey,
            ':pid' => $projectId,
            ':mid' => $milestoneId,
            ':amt' => paise_to_decimal($amountPaise),
            ':now' => $now,
        ]);
        $txId = (int) $pdo->lastInsertId();

        $entries = [
            [
                'wallet_id' => $wallet['id'],
                'escrow_account_id' => null,
                'milestone_id' => $milestoneId,
                'entry_type' => 'DEBIT',
                'amount_paise' => $amountPaise,
            ],
            [
                'wallet_id' => null,
                'escrow_account_id' => (int) $escrow['id'],
                'milestone_id' => $milestoneId,
                'entry_type' => 'CREDIT',
                'amount_paise' => $amountPaise,
            ],
        ];
        assert_tx_balanced($entries);
        insert_ledger_entries($pdo, $txId, $entries, $now);
        assert_escrow_invariant($pdo, $projectId);

        if ($project['freelancer_id'] !== null) {
            notify_user(
                (int) $project['freelancer_id'],
                'Milestone Escrow Locked: ' . $milestone['title'],
                format_inr($amountPaise, true) . ' is now locked in escrow on "' . $project['title'] . '".',
                '/public/projects/view.php?id=' . $projectId
            );
        }

        log_audit($clientId, 'MILESTONE_FUNDED', 'milestone', $milestoneId, [
            'project_id' => $projectId,
            'reference' => $reference,
            'amount' => paise_to_decimal($amountPaise),
        ]);

        $txStmt = $pdo->prepare('SELECT * FROM transactions WHERE id = :id LIMIT 1');
        $txStmt->execute([':id' => $txId]);
        $tx = $txStmt->fetch();

        if ($ownTx) {
            $pdo->commit();
        }
        return ['transaction' => $tx, 'replayed' => false];
    } catch (Throwable $e) {
        if ($ownTx && $pdo->inTransaction()) {
            $pdo->rollBack();
        }
        throw $e;
    }
}

function releaseMilestonePayout(PDO $pdo, int $clientId, int $milestoneId, string $idempotencyKey): array
{
    $idempotencyKey = trim($idempotencyKey);
    if ($idempotencyKey === '' || strlen($idempotencyKey) > 100) {
        throw new InvalidArgumentException('Valid idempotency key is required.');
    }

    $ownTx = !$pdo->inTransaction();
    if ($ownTx) {
        $pdo->beginTransaction();
    }

    try {
        $existing = find_idempotent_tx($pdo, $clientId, $idempotencyKey);
        if ($existing) {
            if ($ownTx) {
                $pdo->commit();
            }
            return ['transaction' => $existing, 'replayed' => true];
        }

        $preStmt = $pdo->prepare(
            'SELECT m.project_id, p.client_id, p.freelancer_id
             FROM milestones m
             INNER JOIN projects p ON p.id = m.project_id
             WHERE m.id = :mid
             LIMIT 1'
        );
        $preStmt->execute([':mid' => $milestoneId]);
        $pre = $preStmt->fetch();
        if (!$pre || $pre['freelancer_id'] === null) {
            throw new DomainException('Milestone or assigned freelancer not found.');
        }

        $projectId = (int) $pre['project_id'];
        $freelancerId = (int) $pre['freelancer_id'];
        if ((int) $pre['client_id'] !== $clientId) {
            throw new DomainException('Only the project client can release milestone payout.');
        }

        // Deterministic lock order: wallets (ordered user_id ASC) -> escrow_accounts -> milestones -> projects
        $wallets = lock_wallets_ordered($pdo, [$clientId, $freelancerId]);
        $freelancerWallet = $wallets[$freelancerId];

        $escrowStmt = $pdo->prepare('SELECT * FROM escrow_accounts WHERE project_id = :pid LIMIT 1 FOR UPDATE');
        $escrowStmt->execute([':pid' => $projectId]);
        $escrow = $escrowStmt->fetch();
        if (!$escrow) {
            throw new RuntimeException('Escrow account missing for project #' . $projectId);
        }

        $msStmt = $pdo->prepare('SELECT * FROM milestones WHERE id = :mid LIMIT 1 FOR UPDATE');
        $msStmt->execute([':mid' => $milestoneId]);
        $milestone = $msStmt->fetch();

        $projStmt = $pdo->prepare('SELECT * FROM projects WHERE id = :pid LIMIT 1 FOR UPDATE');
        $projStmt->execute([':pid' => $projectId]);
        $project = $projStmt->fetch();

        if (!$milestone || !$project || (int) $project['client_id'] !== $clientId) {
            throw new DomainException('Project authorization failed.');
        }
        if ($project['status'] !== 'ACTIVE') {
            throw new DomainException('Project must be ACTIVE to release payout.');
        }
        if (!in_array($milestone['status'], ['SUBMITTED', 'UNDER_REVIEW', 'APPROVED'], true)) {
            throw new DomainException('Milestone must be SUBMITTED, UNDER_REVIEW, or APPROVED before payout release.');
        }

        $amountPaise = to_paise((string) $milestone['amount']);
        $escrowLockedPaise = to_paise((string) $escrow['locked_amount']);
        if ($escrowLockedPaise < $amountPaise) {
            throw new RuntimeException('Escrow locked balance is insufficient for release.');
        }

        $newLockedPaise = $escrowLockedPaise - $amountPaise;
        $newReleasedPaise = to_paise((string) $escrow['released_amount']) + $amountPaise;
        $newFreelancerPaise = to_paise((string) $freelancerWallet['available_balance']) + $amountPaise;
        $now = utc_now();

        $pdo->prepare("UPDATE milestones SET status = 'PAID', paid_at = :now WHERE id = :mid")
            ->execute([':now' => $now, ':mid' => $milestoneId]);

        $pdo->prepare('UPDATE escrow_accounts SET locked_amount = :locked, released_amount = :rel WHERE id = :eid')
            ->execute([
                ':locked' => paise_to_decimal($newLockedPaise),
                ':rel' => paise_to_decimal($newReleasedPaise),
                ':eid' => (int) $escrow['id'],
            ]);

        $pdo->prepare('UPDATE wallets SET available_balance = :bal, updated_at = :now WHERE id = :wid')
            ->execute([
                ':bal' => paise_to_decimal($newFreelancerPaise),
                ':now' => $now,
                ':wid' => $freelancerWallet['id'],
            ]);

        $reference = generate_tx_reference('PAY');
        $insTx = $pdo->prepare(
            "INSERT INTO transactions (reference, actor_id, idempotency_key, project_id, milestone_id, type, amount, status, created_at)
             VALUES (:ref, :actor, :ikey, :pid, :mid, 'RELEASE_PAYOUT', :amt, 'COMPLETED', :now)"
        );
        $insTx->execute([
            ':ref' => $reference,
            ':actor' => $clientId,
            ':ikey' => $idempotencyKey,
            ':pid' => $projectId,
            ':mid' => $milestoneId,
            ':amt' => paise_to_decimal($amountPaise),
            ':now' => $now,
        ]);
        $txId = (int) $pdo->lastInsertId();

        $entries = [
            [
                'wallet_id' => null,
                'escrow_account_id' => (int) $escrow['id'],
                'milestone_id' => $milestoneId,
                'entry_type' => 'DEBIT',
                'amount_paise' => $amountPaise,
            ],
            [
                'wallet_id' => $freelancerWallet['id'],
                'escrow_account_id' => null,
                'milestone_id' => $milestoneId,
                'entry_type' => 'CREDIT',
                'amount_paise' => $amountPaise,
            ],
        ];
        assert_tx_balanced($entries);
        insert_ledger_entries($pdo, $txId, $entries, $now);
        assert_escrow_invariant($pdo, $projectId);
        $projectCompleted = maybe_complete_project($pdo, $projectId);

        notify_user(
            $freelancerId,
            'Payout Released: ' . $milestone['title'],
            format_inr($amountPaise, true) . ' has been credited to your wallet for "' . $project['title'] . '".',
            '/public/projects/view.php?id=' . $projectId
        );

        log_audit($clientId, 'MILESTONE_PAYOUT_RELEASED', 'milestone', $milestoneId, [
            'project_id' => $projectId,
            'reference' => $reference,
            'amount' => paise_to_decimal($amountPaise),
            'project_completed' => $projectCompleted,
        ]);

        $txStmt = $pdo->prepare('SELECT * FROM transactions WHERE id = :id LIMIT 1');
        $txStmt->execute([':id' => $txId]);
        $tx = $txStmt->fetch();

        if ($ownTx) {
            $pdo->commit();
        }
        return ['transaction' => $tx, 'replayed' => false];
    } catch (Throwable $e) {
        if ($ownTx && $pdo->inTransaction()) {
            $pdo->rollBack();
        }
        throw $e;
    }
}

function resolveDisputeSplit(
    PDO $pdo,
    int $adminId,
    int $disputeId,
    string $decision,
    int $freelancerPaise,
    int $clientPaise,
    string $remarks,
    string $idempotencyKey
): array {
    $idempotencyKey = trim($idempotencyKey);
    $remarks = trim($remarks);
    if (!in_array($decision, ['FULL_PAYOUT', 'FULL_REFUND', 'PARTIAL_SPLIT'], true)) {
        throw new InvalidArgumentException('Invalid dispute resolution decision.');
    }
    if ($freelancerPaise < 0 || $clientPaise < 0 || $remarks === '') {
        throw new InvalidArgumentException('Invalid split amounts or empty resolution remarks.');
    }
    if ($idempotencyKey === '' || strlen($idempotencyKey) > 100) {
        throw new InvalidArgumentException('Valid idempotency key is required.');
    }

    $ownTx = !$pdo->inTransaction();
    if ($ownTx) {
        $pdo->beginTransaction();
    }

    try {
        $existing = find_idempotent_tx($pdo, $adminId, $idempotencyKey);
        if ($existing) {
            if ($ownTx) {
                $pdo->commit();
            }
            return ['transaction' => $existing, 'replayed' => true];
        }

        $adminStmt = $pdo->prepare('SELECT role FROM users WHERE id = :id LIMIT 1');
        $adminStmt->execute([':id' => $adminId]);
        if ($adminStmt->fetchColumn() !== 'admin') {
            throw new DomainException('Only administrators can resolve disputes.');
        }

        $preStmt = $pdo->prepare(
            'SELECT d.project_id, d.milestone_id, p.client_id, p.freelancer_id
             FROM disputes d
             INNER JOIN projects p ON p.id = d.project_id
             WHERE d.id = :did
             LIMIT 1'
        );
        $preStmt->execute([':did' => $disputeId]);
        $pre = $preStmt->fetch();
        if (!$pre || $pre['freelancer_id'] === null) {
            throw new DomainException('Dispute or project parties not found.');
        }

        $projectId = (int) $pre['project_id'];
        $milestoneId = (int) $pre['milestone_id'];
        $clientId = (int) $pre['client_id'];
        $freelancerId = (int) $pre['freelancer_id'];

        // Deterministic lock order: wallets (user_id ASC) -> escrow_accounts -> milestones -> disputes
        $wallets = lock_wallets_ordered($pdo, [$clientId, $freelancerId]);
        $clientWallet = $wallets[$clientId];
        $freelancerWallet = $wallets[$freelancerId];

        $escrowStmt = $pdo->prepare('SELECT * FROM escrow_accounts WHERE project_id = :pid LIMIT 1 FOR UPDATE');
        $escrowStmt->execute([':pid' => $projectId]);
        $escrow = $escrowStmt->fetch();

        $msStmt = $pdo->prepare('SELECT * FROM milestones WHERE id = :mid LIMIT 1 FOR UPDATE');
        $msStmt->execute([':mid' => $milestoneId]);
        $milestone = $msStmt->fetch();

        $dispStmt = $pdo->prepare('SELECT * FROM disputes WHERE id = :did LIMIT 1 FOR UPDATE');
        $dispStmt->execute([':did' => $disputeId]);
        $dispute = $dispStmt->fetch();

        if (!$escrow || !$milestone || !$dispute) {
            throw new RuntimeException('Missing locked records for dispute settlement.');
        }
        if (!in_array($dispute['status'], ['OPEN', 'UNDER_REVIEW'], true)) {
            throw new DomainException('Dispute is already resolved or closed.');
        }
        if ($milestone['status'] !== 'DISPUTED') {
            throw new DomainException('Milestone must be in DISPUTED state for arbitration.');
        }

        $disputedPaise = to_paise((string) $dispute['disputed_amount']);
        $milestonePaise = to_paise((string) $milestone['amount']);
        if ($disputedPaise !== $milestonePaise || ($freelancerPaise + $clientPaise) !== $disputedPaise) {
            throw new DomainException('Split payout + refund must exactly equal the disputed escrow amount.');
        }
        if ($decision === 'FULL_PAYOUT' && ($freelancerPaise !== $disputedPaise || $clientPaise !== 0)) {
            throw new DomainException('FULL_PAYOUT requires 100% allocation to freelancer.');
        }
        if ($decision === 'FULL_REFUND' && ($clientPaise !== $disputedPaise || $freelancerPaise !== 0)) {
            throw new DomainException('FULL_REFUND requires 100% allocation to client.');
        }
        if ($decision === 'PARTIAL_SPLIT' && ($freelancerPaise <= 0 || $clientPaise <= 0)) {
            throw new DomainException('PARTIAL_SPLIT requires positive allocations to both parties.');
        }

        $escrowLockedPaise = to_paise((string) $escrow['locked_amount']);
        if ($escrowLockedPaise < $disputedPaise) {
            throw new RuntimeException('Escrow locked funds insufficient for dispute resolution.');
        }

        $now = utc_now();
        $newLockedPaise = $escrowLockedPaise - $disputedPaise;
        $newReleasedPaise = to_paise((string) $escrow['released_amount']) + $freelancerPaise;
        $newRefundedPaise = to_paise((string) $escrow['refunded_amount']) + $clientPaise;

        $pdo->prepare(
            'UPDATE escrow_accounts SET locked_amount = :locked, released_amount = :rel, refunded_amount = :ref WHERE id = :eid'
        )->execute([
            ':locked' => paise_to_decimal($newLockedPaise),
            ':rel' => paise_to_decimal($newReleasedPaise),
            ':ref' => paise_to_decimal($newRefundedPaise),
            ':eid' => (int) $escrow['id'],
        ]);

        if ($freelancerPaise > 0) {
            $newFlBal = to_paise((string) $freelancerWallet['available_balance']) + $freelancerPaise;
            $pdo->prepare('UPDATE wallets SET available_balance = :bal, updated_at = :now WHERE id = :wid')
                ->execute([
                    ':bal' => paise_to_decimal($newFlBal),
                    ':now' => $now,
                    ':wid' => $freelancerWallet['id'],
                ]);
        }

        if ($clientPaise > 0) {
            $newClBal = to_paise((string) $clientWallet['available_balance']) + $clientPaise;
            $pdo->prepare('UPDATE wallets SET available_balance = :bal, updated_at = :now WHERE id = :wid')
                ->execute([
                    ':bal' => paise_to_decimal($newClBal),
                    ':now' => $now,
                    ':wid' => $clientWallet['id'],
                ]);
        }

        $pdo->prepare("UPDATE milestones SET status = 'RESOLVED', paid_at = :paid_at WHERE id = :mid")
            ->execute([
                ':paid_at' => $freelancerPaise > 0 ? $now : null,
                ':mid' => $milestoneId,
            ]);

        $pdo->prepare("UPDATE disputes SET status = 'RESOLVED', resolved_at = :now WHERE id = :did")
            ->execute([':now' => $now, ':did' => $disputeId]);

        $pdo->prepare(
            'INSERT INTO dispute_resolutions (dispute_id, admin_id, decision, freelancer_amount, client_amount, remarks, resolved_at)
             VALUES (:did, :aid, :decision, :f_amt, :c_amt, :remarks, :now)'
        )->execute([
            ':did' => $disputeId,
            ':aid' => $adminId,
            ':decision' => $decision,
            ':f_amt' => paise_to_decimal($freelancerPaise),
            ':c_amt' => paise_to_decimal($clientPaise),
            ':remarks' => $remarks,
            ':now' => $now,
        ]);

        $reference = generate_tx_reference('RES');
        $insTx = $pdo->prepare(
            "INSERT INTO transactions (reference, actor_id, idempotency_key, project_id, milestone_id, type, amount, status, created_at)
             VALUES (:ref, :actor, :ikey, :pid, :mid, 'DISPUTE_SETTLEMENT', :amt, 'COMPLETED', :now)"
        );
        $insTx->execute([
            ':ref' => $reference,
            ':actor' => $adminId,
            ':ikey' => $idempotencyKey,
            ':pid' => $projectId,
            ':mid' => $milestoneId,
            ':amt' => paise_to_decimal($disputedPaise),
            ':now' => $now,
        ]);
        $txId = (int) $pdo->lastInsertId();

        $entries = [
            [
                'wallet_id' => null,
                'escrow_account_id' => (int) $escrow['id'],
                'milestone_id' => $milestoneId,
                'entry_type' => 'DEBIT',
                'amount_paise' => $disputedPaise,
            ],
        ];
        if ($freelancerPaise > 0) {
            $entries[] = [
                'wallet_id' => $freelancerWallet['id'],
                'escrow_account_id' => null,
                'milestone_id' => $milestoneId,
                'entry_type' => 'CREDIT',
                'amount_paise' => $freelancerPaise,
            ];
        }
        if ($clientPaise > 0) {
            $entries[] = [
                'wallet_id' => $clientWallet['id'],
                'escrow_account_id' => null,
                'milestone_id' => $milestoneId,
                'entry_type' => 'CREDIT',
                'amount_paise' => $clientPaise,
            ];
        }

        assert_tx_balanced($entries);
        insert_ledger_entries($pdo, $txId, $entries, $now);
        assert_escrow_invariant($pdo, $projectId);
        $projectCompleted = maybe_complete_project($pdo, $projectId);

        $summaryMsg = sprintf(
            'Dispute #%d resolved (%s): Freelancer %s, Client %s.',
            $disputeId,
            $decision,
            format_inr($freelancerPaise, true),
            format_inr($clientPaise, true)
        );
        notify_user($clientId, 'Dispute Resolved: ' . $milestone['title'], $summaryMsg, '/public/disputes/view.php?id=' . $disputeId);
        notify_user($freelancerId, 'Dispute Resolved: ' . $milestone['title'], $summaryMsg, '/public/disputes/view.php?id=' . $disputeId);

        log_audit($adminId, 'DISPUTE_RESOLVED', 'dispute', $disputeId, [
            'project_id' => $projectId,
            'milestone_id' => $milestoneId,
            'decision' => $decision,
            'freelancer_amount' => paise_to_decimal($freelancerPaise),
            'client_amount' => paise_to_decimal($clientPaise),
            'reference' => $reference,
            'project_completed' => $projectCompleted,
        ]);

        $txStmt = $pdo->prepare('SELECT * FROM transactions WHERE id = :id LIMIT 1');
        $txStmt->execute([':id' => $txId]);
        $tx = $txStmt->fetch();

        if ($ownTx) {
            $pdo->commit();
        }
        return ['transaction' => $tx, 'replayed' => false];
    } catch (Throwable $e) {
        if ($ownTx && $pdo->inTransaction()) {
            $pdo->rollBack();
        }
        throw $e;
    }
}
