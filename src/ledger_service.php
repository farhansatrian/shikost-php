<?php
declare(strict_types=1);

function get_actual_cash_balance(PDO $pdo, string $kostId): int
{
    $stmt = $pdo->prepare(
        'SELECT COALESCE(SUM(CASE WHEN "direction" = \'IN\' THEN "amount" ELSE -"amount" END), 0)
         FROM "cash_movements"
         WHERE "kost_id" = ? AND "status" = \'CONFIRMED\''
    );
    $stmt->execute([$kostId]);
    return (int) $stmt->fetchColumn();
}

function get_effective_policy_for_period(PDO $pdo, string $kostId, string $period): ?array
{
    $stmt = $pdo->prepare(
        'SELECT * FROM "contribution_policies"
         WHERE "kost_id" = ? AND "is_active" = 1
           AND "effective_from_period" <= ?
           AND ("effective_to_period" IS NULL OR "effective_to_period" >= ?)
         ORDER BY "effective_from_period" DESC
         LIMIT 1'
    );
    $stmt->execute([$kostId, $period, $period]);
    $row = $stmt->fetch();
    if (!$row) {
        // Fallback to earliest policy if querying an older period before creation
        $fb = $pdo->prepare(
            'SELECT * FROM "contribution_policies" WHERE "kost_id" = ? AND "is_active" = 1 ORDER BY "effective_from_period" ASC LIMIT 1'
        );
        $fb->execute([$kostId]);
        $row = $fb->fetch();
    }
    return $row ?: null;
}

/**
 * Generates REGULAR monthly dues charges for all active members of a kost for a given period (idempotent).
 */
function generate_period_regular_charges(string $kostId, array $user, string $period): array
{
    $actor = require_kost_manager($kostId, $user);
    if (!is_valid_period($period)) {
        throw new ApiError('INVALID_PERIOD', 'Format periode harus YYYY-MM.', 400);
    }

    return db_transaction_immediate(function (PDO $pdo) use ($kostId, $actor, $period): array {
        $policy = get_effective_policy_for_period($pdo, $kostId, $period);
        $kost = get_kost_by_id($kostId);
        $defaultAmount = $policy ? (int) $policy['amount_per_member'] : (int) ($kost['monthlyDuesDefault'] ?? 150000);

        $membersStmt = $pdo->prepare(
            'SELECT "id", "display_name" FROM "kost_members" WHERE "kost_id" = ? AND "left_at" IS NULL ORDER BY "joined_at" ASC'
        );
        $membersStmt->execute([$kostId]);
        $members = $membersStmt->fetchAll();

        $now = now_iso();
        $createdCount = 0;
        $totalBilled = 0;

        foreach ($members as $m) {
            $chk = $pdo->prepare(
                'SELECT "id", "amount" FROM "contribution_charges"
                 WHERE "kost_id" = ? AND "member_id" = ? AND "period" = ? AND "kind" = \'REGULAR\' AND "sequence" = 1
                 LIMIT 1'
            );
            $chk->execute([$kostId, $m['id'], $period]);
            $existing = $chk->fetch();
            if ($existing) {
                $totalBilled += (int) $existing['amount'];
                continue;
            }

            $resolved = resolve_member_regular_dues_amount($pdo, $kostId, (string) $m['id'], $period);
            $memberAmt = $resolved['amount'];
            $memberPolicyId = $resolved['policyId'];
            $title = 'Monthly Dues ' . format_period_label($period, 'en');
            if ($resolved['tierLabel'] !== '') {
                $title .= ' (' . $resolved['tierLabel'] . ')';
            }

            $pdo->prepare(
                'INSERT INTO "contribution_charges" (
                    "id", "kost_id", "member_id", "policy_id", "period", "kind", "sequence",
                    "title", "amount", "allocated_amount", "status", "idempotency_key", "created_at", "updated_at"
                ) VALUES (?, ?, ?, ?, ?, \'REGULAR\', 1, ?, ?, 0, \'UNPAID\', ?, ?, ?)'
            )->execute([
                make_id('chg_'),
                $kostId,
                $m['id'],
                $memberPolicyId,
                $period,
                $title,
                $memberAmt,
                'REGULAR:' . $kostId . ':' . $period . ':' . $m['id'],
                $now,
                $now,
            ]);
            $createdCount++;
            $totalBilled += $memberAmt;
        }

        if ($createdCount > 0) {
            write_audit_log(
                $pdo,
                $kostId,
                $actor,
                'GENERATE_REGULAR_CHARGES',
                'ContributionCharge',
                $period,
                "{$actor['displayName']} issued {$createdCount} monthly dues charges for {$period} (total " . format_rupiah($totalBilled) . ")."
            );
        }

        return [
            'period' => $period,
            'createdCount' => $createdCount,
            'amountPerMember' => $defaultAmount,
            'totalBilled' => $totalBilled,
        ];
    });
}

function resolve_pocket_id_for_tx(PDO $pdo, string $kostId, ?string $requestedPocketId): string
{
    $req = trim((string) ($requestedPocketId ?? ''));
    if ($req !== '') {
        $chk = $pdo->prepare('SELECT "id" FROM "kost_pockets" WHERE "id" = ? AND "kost_id" = ? LIMIT 1');
        $chk->execute([$req, $kostId]);
        $found = $chk->fetchColumn();
        if ($found) {
            return (string) $found;
        }
    }
    return ensure_default_kost_pocket($pdo, $kostId);
}

/**
 * Creates ADDITIONAL charges (incidental split bill / patungan) for all or chosen active members.
 * Supports splitMode = PER_MEMBER (default) or SPLIT_TOTAL (divides totalAmount cleanly).
 */
function create_period_additional_charges(string $kostId, array $user, array $input): array
{
    $actor = require_kost_member($kostId, $user);
    $kost = get_kost_by_id($kostId);
    if (($kost['accessMode'] ?? 'EQUAL_ACCESS') === 'TREASURER_MANAGED' && !in_array($actor['role'], ['HOST', 'CO_HOST'], true)) {
        throw new ApiError('FORBIDDEN_ROLE', 'Only HOST or CO_HOST can create split bills in Treasurer-Managed mode.', 403);
    }

    $cycleStartDay = (int) ($kost['cycleStartDay'] ?? 1);
    $period = trim((string) ($input['period'] ?? jakarta_current_cycle($cycleStartDay)));
    $title = trim((string) ($input['title'] ?? ''));
    $splitMode = strtoupper(trim((string) ($input['splitMode'] ?? 'PER_MEMBER')));
    $amountPerMember = (int) ($input['amountPerMember'] ?? 0);
    $totalAmount = (int) ($input['totalAmount'] ?? 0);
    $requestedMemberIds = is_array($input['memberIds'] ?? null) ? array_values(array_unique(array_filter(array_map('strval', $input['memberIds'])))) : [];
    $batchKey = trim((string) ($input['idempotencyKey'] ?? make_id('add_')));

    if (!is_valid_period($period)) {
        throw new ApiError('INVALID_PERIOD', 'Period format must be YYYY-MM.', 400);
    }
    if (mb_strlen($title) < 2 || mb_strlen($title) > 100) {
        throw new ApiError('INVALID_TITLE', 'Title must be 2–100 characters.', 400);
    }
    if (!in_array($splitMode, ['PER_MEMBER', 'SPLIT_TOTAL'], true)) {
        $splitMode = 'PER_MEMBER';
    }
    if ($splitMode === 'PER_MEMBER' && ($amountPerMember < 1000 || $amountPerMember > 100000000)) {
        throw new ApiError('INVALID_AMOUNT', 'Amount per member must be at least Rp1.000.', 400);
    }
    if ($splitMode === 'SPLIT_TOTAL' && ($totalAmount < 1000 || $totalAmount > 500000000)) {
        throw new ApiError('INVALID_AMOUNT', 'Total split amount must be at least Rp1.000.', 400);
    }

    return db_transaction_immediate(function (PDO $pdo) use ($kostId, $actor, $period, $title, $splitMode, $amountPerMember, $totalAmount, $requestedMemberIds, $batchKey): array {
        $membersStmt = $pdo->prepare(
            'SELECT "id" FROM "kost_members" WHERE "kost_id" = ? AND "left_at" IS NULL ORDER BY "joined_at" ASC'
        );
        $membersStmt->execute([$kostId]);
        $allActive = $membersStmt->fetchAll();

        $members = [];
        if (!empty($requestedMemberIds)) {
            $wanted = array_flip($requestedMemberIds);
            foreach ($allActive as $m) {
                if (isset($wanted[(string) $m['id']])) {
                    $members[] = $m;
                }
            }
        } else {
            $members = $allActive;
        }

        if (empty($members)) {
            throw new ApiError('NO_MEMBERS_SELECTED', 'Select at least one active resident for this split bill.', 400);
        }

        $count = count($members);
        $baseShare = $splitMode === 'SPLIT_TOTAL' ? intdiv($totalAmount, $count) : $amountPerMember;
        $remainder = $splitMode === 'SPLIT_TOTAL' ? ($totalAmount - ($baseShare * $count)) : 0;
        if ($baseShare <= 0) {
            throw new ApiError('INVALID_AMOUNT', 'Split amount per resident must be positive.', 400);
        }

        $now = now_iso();
        $createdCount = 0;

        foreach ($members as $idx => $m) {
            $shareAmt = $baseShare + ($idx === 0 ? $remainder : 0);
            $itemKey = 'ADDITIONAL:' . $kostId . ':' . $batchKey . ':' . $m['id'];
            $chk = $pdo->prepare('SELECT 1 FROM "contribution_charges" WHERE "idempotency_key" = ? LIMIT 1');
            $chk->execute([$itemKey]);
            if ($chk->fetch()) {
                continue;
            }

            $seqStmt = $pdo->prepare(
                'SELECT COALESCE(MAX("sequence"), 0) FROM "contribution_charges"
                 WHERE "kost_id" = ? AND "member_id" = ? AND "period" = ? AND "kind" = \'ADDITIONAL\''
            );
            $seqStmt->execute([$kostId, $m['id'], $period]);
            $nextSeq = ((int) $seqStmt->fetchColumn()) + 1;

            $pdo->prepare(
                'INSERT INTO "contribution_charges" (
                    "id", "kost_id", "member_id", "policy_id", "period", "kind", "sequence",
                    "title", "amount", "allocated_amount", "status", "idempotency_key", "created_at", "updated_at"
                ) VALUES (?, ?, ?, NULL, ?, \'ADDITIONAL\', ?, ?, ?, 0, \'UNPAID\', ?, ?, ?)'
            )->execute([
                make_id('chg_'),
                $kostId,
                $m['id'],
                $period,
                $nextSeq,
                $title,
                $shareAmt,
                $itemKey,
                $now,
                $now,
            ]);
            $createdCount++;
        }

        if ($createdCount > 0) {
            write_audit_log(
                $pdo,
                $kostId,
                $actor,
                'CREATE_ADDITIONAL_CHARGES',
                'ContributionCharge',
                $period,
                "{$actor['displayName']} created split bill \"{$title}\" (" . format_rupiah($baseShare) . "/resident × {$createdCount})."
            );
        }

        return [
            'period' => $period,
            'title' => $title,
            'createdCount' => $createdCount,
            'amountPerMember' => $baseShare,
            'totalBilled' => $splitMode === 'SPLIT_TOTAL' ? $totalAmount : ($baseShare * $createdCount),
        ];
    });
}

/**
 * Records a full or partial contribution payment inside BEGIN IMMEDIATE with idempotency protection.
 */
function record_contribution_payment(string $kostId, array $user, array $input): array
{
    $actor = require_kost_member($kostId, $user);
    $kost = get_kost_by_id($kostId);
    $memberId = trim((string) ($input['memberId'] ?? $actor['id']));
    $amount = (int) ($input['amount'] ?? 0);
    $period = trim((string) ($input['period'] ?? jakarta_current_cycle((int) ($kost['cycleStartDay'] ?? 1))));
    $targetChargeId = trim((string) ($input['chargeId'] ?? ''));
    $confirmImmediately = array_key_exists('confirmImmediately', $input) ? (bool) $input['confirmImmediately'] : true;
    if (($kost['accessMode'] ?? 'EQUAL_ACCESS') === 'TREASURER_MANAGED' && !in_array($actor['role'], ['HOST', 'CO_HOST'], true)) {
        $confirmImmediately = false;
    }
    $pocketId = trim((string) ($input['pocketId'] ?? ''));
    $paidDate = trim((string) ($input['paidDate'] ?? jakarta_today()));
    $note = trim((string) ($input['note'] ?? ''));
    $idempotencyKey = trim((string) ($input['idempotencyKey'] ?? make_id('pay_')));

    if ($amount <= 0) {
        throw new ApiError('INVALID_AMOUNT', 'Payment amount must be a positive integer.', 400);
    }
    if (!is_valid_date_ymd($paidDate)) {
        $paidDate = jakarta_today();
    }

    return db_transaction_immediate(function (PDO $pdo) use (
        $kostId, $actor, $memberId, $amount, $period, $targetChargeId, $confirmImmediately, $pocketId, $paidDate, $note, $idempotencyKey
    ): array {
        // Idempotency check
        $dupStmt = $pdo->prepare('SELECT * FROM "payments" WHERE "idempotency_key" = ? AND "kost_id" = ? LIMIT 1');
        $dupStmt->execute([$idempotencyKey, $kostId]);
        $existingPay = $dupStmt->fetch();
        if ($existingPay) {
            return [
                'paymentId' => (string) $existingPay['id'],
                'amount' => (int) $existingPay['amount'],
                'status' => (string) $existingPay['status'],
                'wasDuplicate' => true,
            ];
        }

        // Verify member belongs to this kost
        $mStmt = $pdo->prepare('SELECT "id", "display_name" FROM "kost_members" WHERE "id" = ? AND "kost_id" = ? LIMIT 1');
        $mStmt->execute([$memberId, $kostId]);
        $targetMember = $mStmt->fetch();
        if (!$targetMember) {
            throw new ApiError('MEMBER_NOT_FOUND', 'Anggota tidak ditemukan di kost ini.', 404);
        }

        // Ensure target period regular charge exists if paying for a period
        if ($targetChargeId === '' && is_valid_period($period)) {
            ensure_member_current_period_charge($pdo, $kostId, $memberId, $period);
        }

        $now = now_iso();
        $paymentId = make_id('pay_');

        $pdo->prepare(
            'INSERT INTO "payments" (
                "id", "kost_id", "member_id", "amount", "status", "paid_at", "paid_date",
                "confirmed_at", "idempotency_key", "note", "recorded_by_member_id", "created_at"
            ) VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)'
        )->execute([
            $paymentId,
            $kostId,
            $memberId,
            $amount,
            $confirmImmediately ? 'CONFIRMED' : 'PENDING',
            $now,
            $paidDate,
            $confirmImmediately ? $now : null,
            $idempotencyKey,
            $note !== '' ? mb_substr($note, 0, 240) : null,
            $actor['id'],
            $now,
        ]);

        if (!$confirmImmediately) {
            write_audit_log(
                $pdo,
                $kostId,
                $actor,
                'RECORD_PENDING_PAYMENT',
                'Payment',
                $paymentId,
                "{$actor['displayName']} mencatat pembayaran PENDING " . format_rupiah($amount) . " untuk {$targetMember['display_name']}."
            );
            return [
                'paymentId' => $paymentId,
                'amount' => $amount,
                'status' => 'PENDING',
                'wasDuplicate' => false,
                'allocations' => [],
            ];
        }

        $allocResult = allocate_payment_to_charges_in_tx(
            $pdo,
            $kostId,
            $paymentId,
            $memberId,
            $amount,
            $targetChargeId !== '' ? $targetChargeId : null,
            is_valid_period($period) ? $period : null,
            $paidDate,
            $now
        );

        $desc = $note !== ''
            ? "Iuran {$targetMember['display_name']}: {$note}"
            : "Pembayaran iuran {$targetMember['display_name']}";

        $resolvedPocketId = resolve_pocket_id_for_tx($pdo, $kostId, $pocketId);
        $pdo->prepare(
            'INSERT INTO "cash_movements" (
                "id", "kost_id", "pocket_id", "direction", "category", "amount", "status",
                "occurred_at", "occurred_date", "description", "actor_member_id",
                "payment_id", "idempotency_key", "created_at"
            ) VALUES (?, ?, ?, \'IN\', \'CONTRIBUTION_PAYMENT\', ?, \'CONFIRMED\', ?, ?, ?, ?, ?, ?, ?)'
        )->execute([
            make_id('cmv_'),
            $kostId,
            $resolvedPocketId,
            $amount,
            $now,
            $paidDate,
            $desc,
            $actor['id'],
            $paymentId,
            'CM:PAY:' . $paymentId,
            $now,
        ]);

        write_audit_log(
            $pdo,
            $kostId,
            $actor,
            'RECORD_CONTRIBUTION_PAYMENT',
            'Payment',
            $paymentId,
            "{$actor['displayName']} mencatat pembayaran iuran {$targetMember['display_name']} sebesar " . format_rupiah($amount) . ".",
            ['allocations' => $allocResult]
        );

        return [
            'paymentId' => $paymentId,
            'amount' => $amount,
            'status' => 'CONFIRMED',
            'wasDuplicate' => false,
            'allocations' => $allocResult,
            'actualBalance' => get_actual_cash_balance($pdo, $kostId),
        ];
    });
}

function allocate_payment_to_charges_in_tx(
    PDO $pdo,
    string $kostId,
    string $paymentId,
    string $memberId,
    int $amount,
    ?string $targetChargeId,
    ?string $periodHint,
    string $paidDate,
    string $now
): array {
    if ($targetChargeId !== null) {
        $stmt = $pdo->prepare(
            'SELECT * FROM "contribution_charges"
             WHERE "id" = ? AND "kost_id" = ? AND "member_id" = ? AND "status" IN (\'UNPAID\', \'PARTIALLY_PAID\')
             LIMIT 1'
        );
        $stmt->execute([$targetChargeId, $kostId, $memberId]);
        $charges = $stmt->fetchAll();
    } else {
        $sql = 'SELECT * FROM "contribution_charges"
                WHERE "kost_id" = ? AND "member_id" = ? AND "status" IN (\'UNPAID\', \'PARTIALLY_PAID\')';
        $params = [$kostId, $memberId];
        if ($periodHint !== null) {
            $sql .= ' ORDER BY CASE WHEN "period" = ? THEN 0 ELSE 1 END, "period" ASC, "kind" ASC, "sequence" ASC';
            $params[] = $periodHint;
        } else {
            $sql .= ' ORDER BY "period" ASC, "kind" ASC, "sequence" ASC';
        }
        $stmt = $pdo->prepare($sql);
        $stmt->execute($params);
        $charges = $stmt->fetchAll();
    }

    if (empty($charges)) {
        throw new ApiError('NO_UNPAID_CHARGES', 'Tidak ditemukan tagihan iuran yang belum lunas untuk anggota ini.', 400);
    }

    $remainingToAllocate = $amount;
    $allocations = [];

    foreach ($charges as $chg) {
        if ($remainingToAllocate <= 0) {
            break;
        }
        $chargeRemaining = (int) $chg['amount'] - (int) $chg['allocated_amount'];
        if ($chargeRemaining <= 0) {
            continue;
        }
        $alloc = min($remainingToAllocate, $chargeRemaining);
        $remainingToAllocate -= $alloc;

        $pdo->prepare(
            'INSERT INTO "payment_allocations" ("id", "kost_id", "payment_id", "charge_id", "amount", "created_at")
             VALUES (?, ?, ?, ?, ?, ?)'
        )->execute([make_id('pal_'), $kostId, $paymentId, $chg['id'], $alloc, $now]);

        $newAllocated = (int) $chg['allocated_amount'] + $alloc;
        $newStatus = $newAllocated >= (int) $chg['amount'] ? 'PAID' : 'PARTIALLY_PAID';
        $paidAtVal = $newStatus === 'PAID' ? $paidDate : $chg['paid_at'];

        $pdo->prepare(
            'UPDATE "contribution_charges" SET "allocated_amount" = ?, "status" = ?, "paid_at" = ?, "updated_at" = ? WHERE "id" = ?'
        )->execute([$newAllocated, $newStatus, $paidAtVal, $now, $chg['id']]);

        $allocations[] = [
            'chargeId' => (string) $chg['id'],
            'period' => (string) $chg['period'],
            'amount' => $alloc,
            'newStatus' => $newStatus,
        ];
    }

    if ($remainingToAllocate > 0) {
        throw new ApiError(
            'OVERPAYMENT',
            'Nominal pembayaran melebihi sisa tagihan sebesar ' . format_rupiah($remainingToAllocate) . '.',
            400
        );
    }

    return $allocations;
}

function confirm_pending_payment(string $kostId, array $user, string $paymentId): array
{
    $actor = require_kost_member($kostId, $user);
    $kost = get_kost_by_id($kostId);
    if (($kost['accessMode'] ?? 'EQUAL_ACCESS') === 'TREASURER_MANAGED' && !in_array($actor['role'], ['HOST', 'CO_HOST'], true)) {
        throw new ApiError('FORBIDDEN_ROLE', 'Only HOST or CO_HOST can confirm pending payments in Treasurer-Managed mode.', 403);
    }

    return db_transaction_immediate(function (PDO $pdo) use ($kostId, $actor, $paymentId): array {
        $stmt = $pdo->prepare('SELECT * FROM "payments" WHERE "id" = ? AND "kost_id" = ? LIMIT 1');
        $stmt->execute([$paymentId, $kostId]);
        $pay = $stmt->fetch();
        if (!$pay) {
            throw new ApiError('PAYMENT_NOT_FOUND', 'Data pembayaran tidak ditemukan.', 404);
        }
        if ($pay['status'] === 'CONFIRMED') {
            return ['paymentId' => $paymentId, 'status' => 'CONFIRMED', 'wasDuplicate' => true];
        }
        if ($pay['status'] === 'REJECTED') {
            throw new ApiError('PAYMENT_REJECTED', 'Pembayaran yang ditolak tidak dapat dikonfirmasi.', 400);
        }

        $now = now_iso();
        $paidDate = (string) $pay['paid_date'];
        $allocResult = allocate_payment_to_charges_in_tx(
            $pdo,
            $kostId,
            $paymentId,
            (string) $pay['member_id'],
            (int) $pay['amount'],
            null,
            null,
            $paidDate,
            $now
        );

        $pdo->prepare('UPDATE "payments" SET "status" = \'CONFIRMED\', "confirmed_at" = ? WHERE "id" = ?')
            ->execute([$now, $paymentId]);

        $mStmt = $pdo->prepare('SELECT "display_name" FROM "kost_members" WHERE "id" = ? LIMIT 1');
        $mStmt->execute([$pay['member_id']]);
        $mName = (string) ($mStmt->fetchColumn() ?: 'Anggota');

        $pdo->prepare(
            'INSERT INTO "cash_movements" (
                "id", "kost_id", "direction", "category", "amount", "status",
                "occurred_at", "occurred_date", "description", "actor_member_id",
                "payment_id", "idempotency_key", "created_at"
            ) VALUES (?, ?, \'IN\', \'CONTRIBUTION_PAYMENT\', ?, \'CONFIRMED\', ?, ?, ?, ?, ?, ?, ?)'
        )->execute([
            make_id('cmv_'),
            $kostId,
            (int) $pay['amount'],
            $now,
            $paidDate,
            "Konfirmasi iuran {$mName}",
            $actor['id'],
            $paymentId,
            'CM:PAY:' . $paymentId,
            $now,
        ]);

        write_audit_log(
            $pdo,
            $kostId,
            $actor,
            'CONFIRM_PENDING_PAYMENT',
            'Payment',
            $paymentId,
            "{$actor['displayName']} mengonfirmasi pembayaran PENDING {$mName} sebesar " . format_rupiah((int) $pay['amount']) . "."
        );

        return ['paymentId' => $paymentId, 'status' => 'CONFIRMED', 'wasDuplicate' => false, 'allocations' => $allocResult];
    });
}

/**
 * Records an operational expense: DIRECT_CASH (deducts cash immediately if confirmed)
 * or MEMBER_ADVANCE (creates Reimbursement OUTSTANDING without deducting cash!).
 */
function record_expense(string $kostId, array $user, array $input): array
{
    $actor = require_kost_member($kostId, $user);
    $kost = get_kost_by_id($kostId);
    $categoryId = trim((string) ($input['categoryId'] ?? ''));
    $title = trim((string) ($input['title'] ?? ''));
    $amount = (int) ($input['amount'] ?? 0);
    $fundingSource = strtoupper(trim((string) ($input['fundingSource'] ?? 'DIRECT_CASH')));
    $advancedByMemberId = trim((string) ($input['advancedByMemberId'] ?? $actor['id']));
    $pocketId = trim((string) ($input['pocketId'] ?? ''));
    $expenseDate = trim((string) ($input['expenseDate'] ?? jakarta_today()));
    $confirmImmediately = array_key_exists('confirmImmediately', $input) ? (bool) $input['confirmImmediately'] : true;
    if ($fundingSource === 'DIRECT_CASH' && ($kost['accessMode'] ?? 'EQUAL_ACCESS') === 'TREASURER_MANAGED' && !in_array($actor['role'], ['HOST', 'CO_HOST'], true)) {
        $confirmImmediately = false;
    }
    $note = trim((string) ($input['note'] ?? ''));
    $idempotencyKey = trim((string) ($input['idempotencyKey'] ?? make_id('exp_')));

    if (mb_strlen($title) < 2 || mb_strlen($title) > 120) {
        throw new ApiError('INVALID_TITLE', 'Expense title must be 2–120 characters.', 400);
    }
    if ($amount <= 0) {
        throw new ApiError('INVALID_AMOUNT', 'Expense amount must be a positive integer.', 400);
    }
    if (!in_array($fundingSource, ['DIRECT_CASH', 'MEMBER_ADVANCE'], true)) {
        throw new ApiError('INVALID_FUNDING_SOURCE', 'Funding source must be DIRECT_CASH or MEMBER_ADVANCE.', 400);
    }
    if (!is_valid_date_ymd($expenseDate)) {
        $expenseDate = jakarta_today();
    }

    return db_transaction_immediate(function (PDO $pdo) use (
        $kostId, $actor, $categoryId, $title, $amount, $fundingSource, $advancedByMemberId, $pocketId, $expenseDate, $confirmImmediately, $note, $idempotencyKey
    ): array {
        $dupStmt = $pdo->prepare('SELECT * FROM "expenses" WHERE "idempotency_key" = ? AND "kost_id" = ? LIMIT 1');
        $dupStmt->execute([$idempotencyKey, $kostId]);
        $existing = $dupStmt->fetch();
        if ($existing) {
            return [
                'expenseId' => (string) $existing['id'],
                'status' => (string) $existing['status'],
                'fundingSource' => (string) $existing['funding_source'],
                'wasDuplicate' => true,
            ];
        }

        // Verify category belongs to kost and is active
        $cStmt = $pdo->prepare('SELECT * FROM "expense_categories" WHERE "id" = ? AND "kost_id" = ? LIMIT 1');
        $cStmt->execute([$categoryId, $kostId]);
        $category = $cStmt->fetch();
        if (!$category) {
            throw new ApiError('CATEGORY_NOT_FOUND', 'Kategori pengeluaran tidak ditemukan di kost ini.', 404);
        }
        if (((int) $category['is_active']) !== 1) {
            throw new ApiError('CATEGORY_INACTIVE', 'Kategori ini sudah dinonaktifkan dan tidak dapat dipakai untuk transaksi baru.', 400);
        }

        $now = now_iso();
        $expenseId = make_id('exp_');

        if ($fundingSource === 'DIRECT_CASH') {
            if ($confirmImmediately) {
                $balance = get_actual_cash_balance($pdo, $kostId);
                if ($balance < $amount) {
                    throw new ApiError(
                        'INSUFFICIENT_CASH',
                        'Saldo kas tidak mencukupi (Tersedia: ' . format_rupiah($balance) . ', dibutuhkan: ' . format_rupiah($amount) . '). Gunakan metode Talangan Anggota bila ditalangi dulu.',
                        400
                    );
                }
            }

            $pdo->prepare(
                'INSERT INTO "expenses" (
                    "id", "kost_id", "category_id", "title", "amount", "funding_source", "status",
                    "advanced_by_member_id", "recorded_by_member_id", "expense_date", "confirmed_at",
                    "idempotency_key", "note", "created_at", "updated_at"
                ) VALUES (?, ?, ?, ?, ?, \'DIRECT_CASH\', ?, NULL, ?, ?, ?, ?, ?, ?, ?)'
            )->execute([
                $expenseId,
                $kostId,
                $categoryId,
                $title,
                $amount,
                $confirmImmediately ? 'CONFIRMED' : 'PENDING',
                $actor['id'],
                $expenseDate,
                $confirmImmediately ? $now : null,
                $idempotencyKey,
                $note !== '' ? mb_substr($note, 0, 240) : null,
                $now,
                $now,
            ]);

            if ($confirmImmediately) {
                $resolvedPocketId = resolve_pocket_id_for_tx($pdo, $kostId, $pocketId);
                $pdo->prepare(
                    'INSERT INTO "cash_movements" (
                        "id", "kost_id", "pocket_id", "direction", "category", "amount", "status",
                        "occurred_at", "occurred_date", "description", "actor_member_id",
                        "expense_id", "idempotency_key", "created_at"
                    ) VALUES (?, ?, ?, \'OUT\', \'DIRECT_EXPENSE\', ?, \'CONFIRMED\', ?, ?, ?, ?, ?, ?, ?)'
                )->execute([
                    make_id('cmv_'),
                    $kostId,
                    $resolvedPocketId,
                    $amount,
                    $now,
                    $expenseDate,
                    "{$title} [{$category['name']}]",
                    $actor['id'],
                    $expenseId,
                    'CM:EXP:' . $expenseId,
                    $now,
                ]);
            }

            write_audit_log(
                $pdo,
                $kostId,
                $actor,
                'RECORD_DIRECT_EXPENSE',
                'Expense',
                $expenseId,
                "{$actor['displayName']} mencatat belanja kas langsung \"{$title}\" (" . format_rupiah($amount) . ", {$category['name']})."
            );

            return [
                'expenseId' => $expenseId,
                'status' => $confirmImmediately ? 'CONFIRMED' : 'PENDING',
                'fundingSource' => 'DIRECT_CASH',
                'reimbursementId' => null,
                'wasDuplicate' => false,
                'actualBalance' => get_actual_cash_balance($pdo, $kostId),
            ];
        }

        // MEMBER_ADVANCE (Talangan)
        $advStmt = $pdo->prepare('SELECT "id", "display_name" FROM "kost_members" WHERE "id" = ? AND "kost_id" = ? LIMIT 1');
        $advStmt->execute([$advancedByMemberId, $kostId]);
        $advMember = $advStmt->fetch();
        if (!$advMember) {
            throw new ApiError('MEMBER_NOT_FOUND', 'Anggota penanggung talangan tidak ditemukan di kost ini.', 404);
        }

        $pdo->prepare(
            'INSERT INTO "expenses" (
                "id", "kost_id", "category_id", "title", "amount", "funding_source", "status",
                "advanced_by_member_id", "recorded_by_member_id", "expense_date", "confirmed_at",
                "idempotency_key", "note", "created_at", "updated_at"
            ) VALUES (?, ?, ?, ?, ?, \'MEMBER_ADVANCE\', \'CONFIRMED\', ?, ?, ?, ?, ?, ?, ?, ?)'
        )->execute([
            $expenseId,
            $kostId,
            $categoryId,
            $title,
            $amount,
            $advMember['id'],
            $actor['id'],
            $expenseDate,
            $now,
            $idempotencyKey,
            $note !== '' ? mb_substr($note, 0, 240) : null,
            $now,
            $now,
        ]);

        $reimbId = make_id('rmb_');
        $pdo->prepare(
            'INSERT INTO "reimbursements" (
                "id", "kost_id", "expense_id", "beneficiary_member_id",
                "total_amount", "settled_amount", "status", "created_at", "updated_at"
            ) VALUES (?, ?, ?, ?, ?, 0, \'OUTSTANDING\', ?, ?)'
        )->execute([
            $reimbId,
            $kostId,
            $expenseId,
            $advMember['id'],
            $amount,
            $now,
            $now,
        ]);

        write_audit_log(
            $pdo,
            $kostId,
            $actor,
            'RECORD_MEMBER_ADVANCE',
            'Reimbursement',
            $reimbId,
            "{$actor['displayName']} mencatat talangan {$advMember['display_name']} \"{$title}\" (" . format_rupiah($amount) . ") -> klaim reimbursement diterbitkan tanpa potong kas."
        );

        return [
            'expenseId' => $expenseId,
            'status' => 'CONFIRMED',
            'fundingSource' => 'MEMBER_ADVANCE',
            'reimbursementId' => $reimbId,
            'wasDuplicate' => false,
            'actualBalance' => get_actual_cash_balance($pdo, $kostId),
        ];
    });
}

function confirm_pending_expense(string $kostId, array $user, string $expenseId): array
{
    $actor = require_kost_member($kostId, $user);
    $kost = get_kost_by_id($kostId);
    if (($kost['accessMode'] ?? 'EQUAL_ACCESS') === 'TREASURER_MANAGED' && !in_array($actor['role'], ['HOST', 'CO_HOST'], true)) {
        throw new ApiError('FORBIDDEN_ROLE', 'Only HOST or CO_HOST can confirm pending expenses in Treasurer-Managed mode.', 403);
    }

    return db_transaction_immediate(function (PDO $pdo) use ($kostId, $actor, $expenseId): array {
        $stmt = $pdo->prepare(
            'SELECT e.*, c."name" AS "category_name"
             FROM "expenses" e
             INNER JOIN "expense_categories" c ON c."id" = e."category_id"
             WHERE e."id" = ? AND e."kost_id" = ? LIMIT 1'
        );
        $stmt->execute([$expenseId, $kostId]);
        $exp = $stmt->fetch();
        if (!$exp) {
            throw new ApiError('EXPENSE_NOT_FOUND', 'Transaksi pengeluaran tidak ditemukan.', 404);
        }
        if ($exp['status'] === 'CONFIRMED') {
            return ['expenseId' => $expenseId, 'status' => 'CONFIRMED', 'wasDuplicate' => true];
        }
        if ($exp['status'] === 'REJECTED') {
            throw new ApiError('EXPENSE_VOIDED', 'Pengeluaran yang dibatalkan tidak dapat dikonfirmasi.', 400);
        }

        $now = now_iso();
        if ($exp['funding_source'] === 'DIRECT_CASH') {
            $balance = get_actual_cash_balance($pdo, $kostId);
            if ($balance < (int) $exp['amount']) {
                throw new ApiError('INSUFFICIENT_CASH', 'Saldo kas tidak mencukupi untuk mengonfirmasi pengeluaran ini.', 400);
            }
            $pdo->prepare('UPDATE "expenses" SET "status" = \'CONFIRMED\', "confirmed_at" = ?, "updated_at" = ? WHERE "id" = ?')
                ->execute([$now, $now, $expenseId]);
            $pdo->prepare(
                'INSERT INTO "cash_movements" (
                    "id", "kost_id", "direction", "category", "amount", "status",
                    "occurred_at", "occurred_date", "description", "actor_member_id",
                    "expense_id", "idempotency_key", "created_at"
                ) VALUES (?, ?, \'OUT\', \'DIRECT_EXPENSE\', ?, \'CONFIRMED\', ?, ?, ?, ?, ?, ?, ?)'
            )->execute([
                make_id('cmv_'),
                $kostId,
                (int) $exp['amount'],
                $now,
                (string) $exp['expense_date'],
                "{$exp['title']} [{$exp['category_name']}]",
                $actor['id'],
                $expenseId,
                'CM:EXP:' . $expenseId,
                $now,
            ]);
        }

        write_audit_log(
            $pdo,
            $kostId,
            $actor,
            'CONFIRM_EXPENSE',
            'Expense',
            $expenseId,
            "{$actor['displayName']} mengonfirmasi pengeluaran \"{$exp['title']}\" sebesar " . format_rupiah((int) $exp['amount']) . "."
        );

        return ['expenseId' => $expenseId, 'status' => 'CONFIRMED', 'wasDuplicate' => false];
    });
}

/**
 * Auditable Void / Reversal of an expense (requires reason >= 3 chars).
 * Reverses direct cash via ADJUSTMENT IN or cancels unsettled reimbursement.
 */
function void_expense(string $kostId, array $user, string $expenseId, string $reason): array
{
    $actor = require_kost_member($kostId, $user);
    $cleanReason = trim($reason);
    if (mb_strlen($cleanReason) < 3) {
        throw new ApiError('REASON_REQUIRED', 'Alasan pembatalan/koreksi pengeluaran wajib diisi (minimal 3 karakter).', 400);
    }

    return db_transaction_immediate(function (PDO $pdo) use ($kostId, $actor, $expenseId, $cleanReason): array {
        $stmt = $pdo->prepare('SELECT * FROM "expenses" WHERE "id" = ? AND "kost_id" = ? LIMIT 1');
        $stmt->execute([$expenseId, $kostId]);
        $exp = $stmt->fetch();
        if (!$exp) {
            throw new ApiError('EXPENSE_NOT_FOUND', 'Pengeluaran tidak ditemukan.', 404);
        }
        if ($exp['status'] === 'REJECTED') {
            throw new ApiError('ALREADY_VOIDED', 'Pengeluaran ini sudah dibatalkan sebelumnya.', 409);
        }

        $rStmt = $pdo->prepare('SELECT * FROM "reimbursements" WHERE "expense_id" = ? AND "kost_id" = ? LIMIT 1');
        $rStmt->execute([$expenseId, $kostId]);
        $reimb = $rStmt->fetch();

        if ($reimb && (int) $reimb['settled_amount'] > 0) {
            throw new ApiError(
                'REIMBURSEMENT_SETTLED',
                'Pengeluaran talangan yang sudah dicairkan sebagian/seluruhnya tidak dapat dibatalkan langsung.',
                400
            );
        }

        $now = now_iso();
        $today = jakarta_today();
        $existingNote = trim((string) ($exp['note'] ?? ''));
        $newNote = $existingNote !== '' ? "{$existingNote} | [BATAL: {$cleanReason}]" : "[BATAL: {$cleanReason}]";

        $pdo->prepare('UPDATE "expenses" SET "status" = \'REJECTED\', "note" = ?, "updated_at" = ? WHERE "id" = ?')
            ->execute([$newNote, $now, $expenseId]);

        $reversedCash = false;
        if ($exp['status'] === 'CONFIRMED' && $exp['funding_source'] === 'DIRECT_CASH') {
            $pdo->prepare(
                'INSERT INTO "cash_movements" (
                    "id", "kost_id", "direction", "category", "amount", "status",
                    "occurred_at", "occurred_date", "description", "actor_member_id",
                    "idempotency_key", "created_at"
                ) VALUES (?, ?, \'IN\', \'ADJUSTMENT\', ?, \'CONFIRMED\', ?, ?, ?, ?, ?, ?)'
            )->execute([
                make_id('cmv_'),
                $kostId,
                (int) $exp['amount'],
                $now,
                $today,
                "Jurnal pembalik batal belanja: {$exp['title']} ({$cleanReason})",
                $actor['id'],
                'CM:REV:EXP:' . $expenseId,
                $now,
            ]);
            $reversedCash = true;
        }

        if ($reimb && $reimb['status'] !== 'CANCELLED') {
            $pdo->prepare('UPDATE "reimbursements" SET "status" = \'CANCELLED\', "updated_at" = ? WHERE "id" = ?')
                ->execute([$now, $reimb['id']]);
        }

        write_audit_log(
            $pdo,
            $kostId,
            $actor,
            'VOID_EXPENSE',
            'Expense',
            $expenseId,
            "{$actor['displayName']} membatalkan pengeluaran \"{$exp['title']}\" (" . format_rupiah((int) $exp['amount']) . ") — Alasan: {$cleanReason}.",
            ['reason' => $cleanReason, 'reversedCash' => $reversedCash]
        );

        return [
            'expenseId' => $expenseId,
            'status' => 'REJECTED',
            'reversedCash' => $reversedCash,
            'actualBalance' => get_actual_cash_balance($pdo, $kostId),
        ];
    });
}

/**
 * Settles a reimbursement payout (full or partial) inside BEGIN IMMEDIATE.
 * Anti-over-settlement & Anti-double-counting (deducts cash via REIMBURSEMENT_PAYOUT, never adds second Expense).
 */
function settle_reimbursement(string $kostId, array $user, string $reimbursementId, array $input): array
{
    $actor = require_kost_member($kostId, $user);
    $kost = get_kost_by_id($kostId);
    if (($kost['accessMode'] ?? 'EQUAL_ACCESS') === 'TREASURER_MANAGED' && !in_array($actor['role'], ['HOST', 'CO_HOST'], true)) {
        throw new ApiError('FORBIDDEN_ROLE', 'Only HOST or CO_HOST can disburse reimbursements in Treasurer-Managed mode.', 403);
    }
    $amount = (int) ($input['amount'] ?? 0);
    $pocketId = trim((string) ($input['pocketId'] ?? ''));
    $paidDate = trim((string) ($input['paidDate'] ?? jakarta_today()));
    $note = trim((string) ($input['note'] ?? ''));
    $idempotencyKey = trim((string) ($input['idempotencyKey'] ?? make_id('rpy_')));

    if ($amount <= 0) {
        throw new ApiError('INVALID_AMOUNT', 'Disbursement amount must be a positive integer.', 400);
    }
    if (!is_valid_date_ymd($paidDate)) {
        $paidDate = jakarta_today();
    }

    return db_transaction_immediate(function (PDO $pdo) use (
        $kostId, $actor, $reimbursementId, $amount, $pocketId, $paidDate, $note, $idempotencyKey
    ): array {
        $dupStmt = $pdo->prepare('SELECT * FROM "reimbursement_payouts" WHERE "idempotency_key" = ? AND "kost_id" = ? LIMIT 1');
        $dupStmt->execute([$idempotencyKey, $kostId]);
        $existingPayout = $dupStmt->fetch();
        if ($existingPayout) {
            $rNow = $pdo->prepare('SELECT * FROM "reimbursements" WHERE "id" = ? LIMIT 1');
            $rNow->execute([$existingPayout['reimbursement_id']]);
            $reimbRow = $rNow->fetch();
            return [
                'payoutId' => (string) $existingPayout['id'],
                'reimbursementId' => (string) $existingPayout['reimbursement_id'],
                'amount' => (int) $existingPayout['amount'],
                'remainingAmount' => $reimbRow ? ((int) $reimbRow['total_amount'] - (int) $reimbRow['settled_amount']) : 0,
                'status' => $reimbRow ? (string) $reimbRow['status'] : 'SETTLED',
                'wasDuplicate' => true,
            ];
        }

        $rStmt = $pdo->prepare(
            'SELECT r.*, e."title" AS "expense_title", m."display_name" AS "beneficiary_name"
             FROM "reimbursements" r
             INNER JOIN "expenses" e ON e."id" = r."expense_id"
             INNER JOIN "kost_members" m ON m."id" = r."beneficiary_member_id"
             WHERE r."id" = ? AND r."kost_id" = ? LIMIT 1'
        );
        $rStmt->execute([$reimbursementId, $kostId]);
        $reimb = $rStmt->fetch();
        if (!$reimb) {
            throw new ApiError('REIMBURSEMENT_NOT_FOUND', 'Klaim reimbursement tidak ditemukan.', 404);
        }
        if ($reimb['status'] === 'CANCELLED') {
            throw new ApiError('REIMBURSEMENT_CANCELLED', 'Klaim reimbursement sudah dibatalkan.', 400);
        }

        $remaining = (int) $reimb['total_amount'] - (int) $reimb['settled_amount'];
        if ($remaining <= 0 || $reimb['status'] === 'SETTLED') {
            throw new ApiError('ALREADY_SETTLED', 'Klaim reimbursement ini sudah lunas sepenuhnya.', 409);
        }
        if ($amount > $remaining) {
            throw new ApiError(
                'OVER_SETTLEMENT',
                'Nominal pencairan (' . format_rupiah($amount) . ') melebihi sisa kewajiban (' . format_rupiah($remaining) . ').',
                400
            );
        }

        $balance = get_actual_cash_balance($pdo, $kostId);
        if ($balance < $amount) {
            throw new ApiError(
                'INSUFFICIENT_CASH',
                'Saldo kas tidak mencukupi untuk pencairan (Tersedia: ' . format_rupiah($balance) . ', dibutuhkan: ' . format_rupiah($amount) . ').',
                400
            );
        }

        $now = now_iso();
        $payoutId = make_id('rpy_');

        $pdo->prepare(
            'INSERT INTO "reimbursement_payouts" (
                "id", "kost_id", "reimbursement_id", "amount", "paid_at", "paid_date",
                "recorded_by_member_id", "idempotency_key", "note", "created_at"
            ) VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?)'
        )->execute([
            $payoutId,
            $kostId,
            $reimbursementId,
            $amount,
            $now,
            $paidDate,
            $actor['id'],
            $idempotencyKey,
            $note !== '' ? mb_substr($note, 0, 240) : null,
            $now,
        ]);

        $newSettled = (int) $reimb['settled_amount'] + $amount;
        $newRemaining = (int) $reimb['total_amount'] - $newSettled;
        $newStatus = $newRemaining === 0 ? 'SETTLED' : 'PARTIALLY_SETTLED';

        $pdo->prepare('UPDATE "reimbursements" SET "settled_amount" = ?, "status" = ?, "updated_at" = ? WHERE "id" = ?')
            ->execute([$newSettled, $newStatus, $now, $reimbursementId]);

        $desc = $note !== ''
            ? "Pencairan reimburse {$reimb['beneficiary_name']}: {$reimb['expense_title']} ({$note})"
            : "Pencairan reimburse {$reimb['beneficiary_name']}: {$reimb['expense_title']}";

        $resolvedPocketId = resolve_pocket_id_for_tx($pdo, $kostId, $pocketId);
        $pdo->prepare(
            'INSERT INTO "cash_movements" (
                "id", "kost_id", "pocket_id", "direction", "category", "amount", "status",
                "occurred_at", "occurred_date", "description", "actor_member_id",
                "reimbursement_payout_id", "idempotency_key", "created_at"
            ) VALUES (?, ?, ?, \'OUT\', \'REIMBURSEMENT_PAYOUT\', ?, \'CONFIRMED\', ?, ?, ?, ?, ?, ?, ?)'
        )->execute([
            make_id('cmv_'),
            $kostId,
            $resolvedPocketId,
            $amount,
            $now,
            $paidDate,
            $desc,
            $actor['id'],
            $payoutId,
            'CM:RMB:' . $payoutId,
            $now,
        ]);

        write_audit_log(
            $pdo,
            $kostId,
            $actor,
            'SETTLE_REIMBURSEMENT',
            'Reimbursement',
            $reimbursementId,
            "{$actor['displayName']} mencairkan reimburse {$reimb['beneficiary_name']} sebesar " . format_rupiah($amount) . " (sisa " . format_rupiah($newRemaining) . ")."
        );

        return [
            'payoutId' => $payoutId,
            'reimbursementId' => $reimbursementId,
            'amount' => $amount,
            'remainingAmount' => $newRemaining,
            'status' => $newStatus,
            'wasDuplicate' => false,
            'actualBalance' => get_actual_cash_balance($pdo, $kostId),
        ];
    });
}

function normalize_category_color(string $raw): string
{
    $c = strtolower(trim($raw));
    if (preg_match('/^#[0-9a-f]{6}$/', $c) === 1) {
        return $c;
    }
    return '#745bc7';
}

function create_expense_category(string $kostId, array $user, string $name, string $color = '#745bc7'): array
{
    $actor = require_kost_manager($kostId, $user);
    $cleanName = trim($name);
    $cleanColor = normalize_category_color($color);
    if (mb_strlen($cleanName) < 2 || mb_strlen($cleanName) > 40) {
        throw new ApiError('INVALID_CATEGORY_NAME', 'Category name must be 2–40 characters.', 400);
    }

    return db_transaction_immediate(function (PDO $pdo) use ($kostId, $actor, $cleanName, $cleanColor): array {
        $slug = slugify($cleanName);
        $chk = $pdo->prepare('SELECT * FROM "expense_categories" WHERE "kost_id" = ? AND "slug" = ? LIMIT 1');
        $chk->execute([$kostId, $slug]);
        $existing = $chk->fetch();
        $now = now_iso();

        if ($existing) {
            if (((int) $existing['is_active']) === 1) {
                throw new ApiError('CATEGORY_EXISTS', "Category \"{$cleanName}\" already exists.", 409);
            }
            $pdo->prepare('UPDATE "expense_categories" SET "name" = ?, "color" = ?, "is_active" = 1, "updated_at" = ? WHERE "id" = ?')
                ->execute([$cleanName, $cleanColor, $now, $existing['id']]);
            return [
                'id' => (string) $existing['id'],
                'slug' => $slug,
                'name' => $cleanName,
                'color' => $cleanColor,
                'isActive' => true,
            ];
        }

        $sortStmt = $pdo->prepare('SELECT COALESCE(MAX("sort_order"), 0) FROM "expense_categories" WHERE "kost_id" = ?');
        $sortStmt->execute([$kostId]);
        $nextSort = ((int) $sortStmt->fetchColumn()) + 1;

        $catId = make_id('cat_');
        $pdo->prepare(
            'INSERT INTO "expense_categories" ("id", "kost_id", "slug", "name", "color", "is_active", "sort_order", "created_at", "updated_at")
             VALUES (?, ?, ?, ?, ?, 1, ?, ?, ?)'
        )->execute([$catId, $kostId, $slug, $cleanName, $cleanColor, $nextSort, $now, $now]);

        write_audit_log(
            $pdo,
            $kostId,
            $actor,
            'CREATE_CATEGORY',
            'ExpenseCategory',
            $catId,
            "{$actor['displayName']} added expense category \"{$cleanName}\"."
        );

        return ['id' => $catId, 'slug' => $slug, 'name' => $cleanName, 'color' => $cleanColor, 'isActive' => true];
    });
}

function update_expense_category(string $kostId, array $user, string $categoryId, array $input): array
{
    $actor = require_kost_manager($kostId, $user);

    return db_transaction_immediate(function (PDO $pdo) use ($kostId, $actor, $categoryId, $input): array {
        $stmt = $pdo->prepare('SELECT * FROM "expense_categories" WHERE "id" = ? AND "kost_id" = ? LIMIT 1');
        $stmt->execute([$categoryId, $kostId]);
        $cat = $stmt->fetch();
        if (!$cat) {
            throw new ApiError('CATEGORY_NOT_FOUND', 'Category not found.', 404);
        }

        $name = array_key_exists('name', $input) ? trim((string) $input['name']) : (string) $cat['name'];
        $color = array_key_exists('color', $input) ? normalize_category_color((string) $input['color']) : normalize_category_color((string) ($cat['color'] ?? '#745bc7'));
        $isActive = array_key_exists('isActive', $input) ? (bool) $input['isActive'] : (((int) $cat['is_active']) === 1);

        if (mb_strlen($name) < 2 || mb_strlen($name) > 40) {
            throw new ApiError('INVALID_CATEGORY_NAME', 'Category name must be 2–40 characters.', 400);
        }

        $now = now_iso();
        $pdo->prepare('UPDATE "expense_categories" SET "name" = ?, "color" = ?, "is_active" = ?, "updated_at" = ? WHERE "id" = ?')
            ->execute([$name, $color, $isActive ? 1 : 0, $now, $categoryId]);

        write_audit_log(
            $pdo,
            $kostId,
            $actor,
            'UPDATE_CATEGORY',
            'ExpenseCategory',
            $categoryId,
            "{$actor['displayName']} updated category \"{$name}\" (active=" . ($isActive ? 'yes' : 'no') . ")."
        );

        return [
            'id' => $categoryId,
            'slug' => (string) $cat['slug'],
            'name' => $name,
            'color' => $color,
            'isActive' => $isActive,
        ];
    });
}

function toggle_expense_category(string $kostId, array $user, string $categoryId, bool $isActive): array
{
    return update_expense_category($kostId, $user, $categoryId, ['isActive' => $isActive]);
}

function delete_expense_category(string $kostId, array $user, string $categoryId): array
{
    $actor = require_kost_manager($kostId, $user);

    return db_transaction_immediate(function (PDO $pdo) use ($kostId, $actor, $categoryId): array {
        $stmt = $pdo->prepare('SELECT * FROM "expense_categories" WHERE "id" = ? AND "kost_id" = ? LIMIT 1');
        $stmt->execute([$categoryId, $kostId]);
        $cat = $stmt->fetch();
        if (!$cat) {
            throw new ApiError('CATEGORY_NOT_FOUND', 'Category not found.', 404);
        }

        $expCnt = $pdo->prepare('SELECT COUNT(*) FROM "expenses" WHERE "kost_id" = ? AND "category_id" = ?');
        $expCnt->execute([$kostId, $categoryId]);
        $usedExp = (int) $expCnt->fetchColumn();

        $bdgCnt = $pdo->prepare('SELECT COUNT(*) FROM "monthly_budget_allocations" WHERE "kost_id" = ? AND "category_id" = ?');
        $bdgCnt->execute([$kostId, $categoryId]);
        $usedBdg = (int) $bdgCnt->fetchColumn();

        $now = now_iso();
        if ($usedExp > 0 || $usedBdg > 0) {
            $pdo->prepare('UPDATE "expense_categories" SET "is_active" = 0, "updated_at" = ? WHERE "id" = ?')
                ->execute([$now, $categoryId]);
            write_audit_log(
                $pdo,
                $kostId,
                $actor,
                'DISABLE_CATEGORY',
                'ExpenseCategory',
                $categoryId,
                "{$actor['displayName']} archived category \"{$cat['name']}\" (history preserved)."
            );
            return ['id' => $categoryId, 'deleted' => false, 'softDisabled' => true];
        }

        $pdo->prepare('DELETE FROM "expense_categories" WHERE "id" = ? AND "kost_id" = ?')
            ->execute([$categoryId, $kostId]);
        write_audit_log(
            $pdo,
            $kostId,
            $actor,
            'DELETE_CATEGORY',
            'ExpenseCategory',
            $categoryId,
            "{$actor['displayName']} deleted unused category \"{$cat['name']}\"."
        );
        return ['id' => $categoryId, 'deleted' => true, 'softDisabled' => false];
    });
}

function upsert_monthly_budget(string $kostId, array $user, array $input): array
{
    $actor = require_kost_manager($kostId, $user);
    $period = trim((string) ($input['period'] ?? jakarta_current_period()));
    $allocations = is_array($input['allocations'] ?? null) ? $input['allocations'] : [];
    $note = trim((string) ($input['note'] ?? ''));

    if (!is_valid_period($period)) {
        throw new ApiError('INVALID_PERIOD', 'Format periode harus YYYY-MM.', 400);
    }

    return db_transaction_immediate(function (PDO $pdo) use ($kostId, $actor, $period, $allocations, $note, $input): array {
        $now = now_iso();
        $bStmt = $pdo->prepare('SELECT * FROM "monthly_budgets" WHERE "kost_id" = ? AND "period" = ? LIMIT 1');
        $bStmt->execute([$kostId, $period]);
        $existing = $bStmt->fetch();

        $totalFromAlloc = 0;
        foreach ($allocations as $item) {
            $amt = max(0, (int) ($item['amount'] ?? 0));
            $totalFromAlloc += $amt;
        }
        $explicitTotal = isset($input['totalAmount']) ? max(0, (int) $input['totalAmount']) : $totalFromAlloc;
        $finalTotal = max($explicitTotal, $totalFromAlloc);

        if ($existing) {
            $budgetId = (string) $existing['id'];
            $pdo->prepare(
                'UPDATE "monthly_budgets" SET "total_amount" = ?, "note" = ?, "updated_by_member_id" = ?, "updated_at" = ? WHERE "id" = ?'
            )->execute([$finalTotal, $note !== '' ? mb_substr($note, 0, 240) : null, $actor['id'], $now, $budgetId]);
        } else {
            $budgetId = make_id('bdg_');
            $pdo->prepare(
                'INSERT INTO "monthly_budgets" ("id", "kost_id", "period", "total_amount", "note", "updated_by_member_id", "created_at", "updated_at")
                 VALUES (?, ?, ?, ?, ?, ?, ?, ?)'
            )->execute([$budgetId, $kostId, $period, $finalTotal, $note !== '' ? mb_substr($note, 0, 240) : null, $actor['id'], $now, $now]);
        }

        foreach ($allocations as $item) {
            $catId = trim((string) ($item['categoryId'] ?? ''));
            $amt = max(0, (int) ($item['amount'] ?? 0));
            if ($catId === '') {
                continue;
            }
            $cChk = $pdo->prepare('SELECT 1 FROM "expense_categories" WHERE "id" = ? AND "kost_id" = ? LIMIT 1');
            $cChk->execute([$catId, $kostId]);
            if (!$cChk->fetch()) {
                continue;
            }

            $aChk = $pdo->prepare(
                'SELECT "id" FROM "monthly_budget_allocations" WHERE "monthly_budget_id" = ? AND "category_id" = ? LIMIT 1'
            );
            $aChk->execute([$budgetId, $catId]);
            $allocId = $aChk->fetchColumn();
            if ($allocId) {
                $pdo->prepare('UPDATE "monthly_budget_allocations" SET "amount" = ?, "updated_at" = ? WHERE "id" = ?')
                    ->execute([$amt, $now, $allocId]);
            } else {
                $pdo->prepare(
                    'INSERT INTO "monthly_budget_allocations" ("id", "kost_id", "monthly_budget_id", "category_id", "amount", "created_at", "updated_at")
                     VALUES (?, ?, ?, ?, ?, ?, ?)'
                )->execute([make_id('bal_'), $kostId, $budgetId, $catId, $amt, $now, $now]);
            }
        }

        write_audit_log(
            $pdo,
            $kostId,
            $actor,
            'UPSERT_MONTHLY_BUDGET',
            'MonthlyBudget',
            $budgetId,
            "{$actor['displayName']} memperbarui pagu anggaran periode {$period} menjadi " . format_rupiah($finalTotal) . "."
        );

        return get_budget_overview($kostId, $period);
    });
}

function get_budget_overview(string $kostId, string $period): array
{
    $pdo = db();
    $kost = get_kost_by_id($kostId);
    $cycleStartDay = (int) ($kost['cycleStartDay'] ?? 1);
    if (!is_valid_period($period)) {
        $period = jakarta_current_cycle($cycleStartDay);
    }
    $bounds = period_date_bounds($period, $cycleStartDay);

    $bStmt = $pdo->prepare('SELECT * FROM "monthly_budgets" WHERE "kost_id" = ? AND "period" = ? LIMIT 1');
    $bStmt->execute([$kostId, $period]);
    $budget = $bStmt->fetch();

    $allocMap = [];
    if ($budget) {
        $aStmt = $pdo->prepare('SELECT "category_id", "amount" FROM "monthly_budget_allocations" WHERE "monthly_budget_id" = ?');
        $aStmt->execute([$budget['id']]);
        foreach ($aStmt->fetchAll() as $row) {
            $allocMap[(string) $row['category_id']] = (int) $row['amount'];
        }
    }

    // Confirmed operating expenses per category for this period (direct + advance, NEVER double-counting reimbursement payouts)
    $rStmt = $pdo->prepare(
        'SELECT "category_id", COALESCE(SUM("amount"), 0) AS "realized", COUNT(*) AS "tx_count"
         FROM "expenses"
         WHERE "kost_id" = ? AND "status" = \'CONFIRMED\' AND "expense_date" >= ? AND "expense_date" < ?
         GROUP BY "category_id"'
    );
    $rStmt->execute([$kostId, $bounds['start'], $bounds['end']]);
    $realizedMap = [];
    $txCountMap = [];
    foreach ($rStmt->fetchAll() as $row) {
        $realizedMap[(string) $row['category_id']] = (int) $row['realized'];
        $txCountMap[(string) $row['category_id']] = (int) $row['tx_count'];
    }

    $cStmt = $pdo->prepare('SELECT * FROM "expense_categories" WHERE "kost_id" = ? ORDER BY "sort_order" ASC, "name" ASC');
    $cStmt->execute([$kostId]);
    $categories = [];
    $totalBudgetAllocated = 0;
    $totalRealized = 0;

    foreach ($cStmt->fetchAll() as $c) {
        $cid = (string) $c['id'];
        $budgetAmt = $allocMap[$cid] ?? 0;
        $realizedAmt = $realizedMap[$cid] ?? 0;
        $isActive = ((int) $c['is_active']) === 1;

        if (!$isActive && $budgetAmt === 0 && $realizedAmt === 0) {
            continue;
        }

        $totalBudgetAllocated += $budgetAmt;
        $totalRealized += $realizedAmt;

        $remaining = $budgetAmt - $realizedAmt;
        $pct = $budgetAmt > 0 ? round(($realizedAmt / $budgetAmt) * 100, 1) : ($realizedAmt > 0 ? 100.0 : 0.0);
        $isOver = $budgetAmt > 0 && $realizedAmt > $budgetAmt;
        $status = 'UNSET';
        if ($budgetAmt > 0) {
            $status = $isOver ? 'OVER_BUDGET' : ($pct >= 80 ? 'NEAR_LIMIT' : 'SAFE');
        } elseif ($realizedAmt > 0) {
            $status = 'TRACKED_ONLY';
        }

        $categories[] = [
            'categoryId' => $cid,
            'slug' => (string) $c['slug'],
            'name' => (string) $c['name'],
            'color' => normalize_category_color((string) ($c['color'] ?? '#745bc7')),
            'isActive' => $isActive,
            'budgetAmount' => $budgetAmt,
            'realizedAmount' => $realizedAmt,
            'remainingAmount' => $remaining,
            'overBudgetAmount' => $isOver ? ($realizedAmt - $budgetAmt) : 0,
            'percentUsed' => $pct,
            'isOverBudget' => $isOver,
            'status' => $status,
            'txCount' => $txCountMap[$cid] ?? 0,
        ];
    }

    $totalTarget = $budget ? max((int) $budget['total_amount'], $totalBudgetAllocated) : $totalBudgetAllocated;
    $overallPct = $totalTarget > 0 ? round(($totalRealized / $totalTarget) * 100, 1) : 0.0;

    return [
        'period' => $period,
        'periodLabel' => format_period_label($period, 'en', $cycleStartDay),
        'totalBudget' => $totalTarget,
        'totalRealized' => $totalRealized,
        'totalRemaining' => $totalTarget - $totalRealized,
        'overallPercent' => $overallPct,
        'isOverBudget' => $totalTarget > 0 && $totalRealized > $totalTarget,
        'note' => $budget ? (string) ($budget['note'] ?? '') : '',
        'categories' => $categories,
    ];
}

/**
 * Computes consecutive on-time paid months streak per member (gamification).
 */
function compute_member_streaks(PDO $pdo, string $kostId, string $currentPeriod): array
{
    $stmt = $pdo->prepare(
        'SELECT "member_id", "period", "status"
         FROM "contribution_charges"
         WHERE "kost_id" = ? AND "kind" = \'REGULAR\' AND "status" != \'CANCELLED\' AND "period" <= ?
         ORDER BY "period" DESC'
    );
    $stmt->execute([$kostId, $currentPeriod]);
    $byMember = [];
    foreach ($stmt->fetchAll() as $row) {
        $byMember[(string) $row['member_id']][(string) $row['period']] = (string) $row['status'];
    }

    $streaks = [];
    foreach ($byMember as $mid => $periodStatuses) {
        $streak = 0;
        $cursor = $currentPeriod;
        // If current month isn't paid yet, start checking from previous month so ongoing month doesn't break active streak prematurely
        if (($periodStatuses[$cursor] ?? null) !== 'PAID') {
            $cursor = shift_period($currentPeriod, -1);
        }
        for ($i = 0; $i < 36; $i++) {
            if (($periodStatuses[$cursor] ?? null) === 'PAID') {
                $streak++;
                $cursor = shift_period($cursor, -1);
            } else {
                break;
            }
        }
        $streaks[$mid] = $streak;
    }
    return $streaks;
}

function get_financial_report(string $kostId, string $period): array
{
    $pdo = db();
    $kost = get_kost_by_id($kostId);
    $cycleStartDay = (int) ($kost['cycleStartDay'] ?? 1);
    if (!is_valid_period($period)) {
        $period = jakarta_current_cycle($cycleStartDay);
    }
    $bounds = period_date_bounds($period, $cycleStartDay);

    // 1. Opening balance = sum of all confirmed movements strictly before period start date
    $openStmt = $pdo->prepare(
        'SELECT COALESCE(SUM(CASE WHEN "direction" = \'IN\' THEN "amount" ELSE -"amount" END), 0)
         FROM "cash_movements"
         WHERE "kost_id" = ? AND "status" = \'CONFIRMED\' AND "occurred_date" < ?'
    );
    $openStmt->execute([$kostId, $bounds['start']]);
    $openingBalance = (int) $openStmt->fetchColumn();

    // 2. Period cash movements
    $movStmt = $pdo->prepare(
        'SELECT cm.*, m."display_name" AS "actor_name", p."name" AS "pocket_name"
         FROM "cash_movements" cm
         LEFT JOIN "kost_members" m ON m."id" = cm."actor_member_id"
         LEFT JOIN "kost_pockets" p ON p."id" = cm."pocket_id"
         WHERE cm."kost_id" = ? AND cm."status" = \'CONFIRMED\'
           AND cm."occurred_date" >= ? AND cm."occurred_date" < ?
         ORDER BY cm."occurred_date" ASC, cm."occurred_at" ASC, cm."id" ASC'
    );
    $movStmt->execute([$kostId, $bounds['start'], $bounds['end']]);
    $rawMovements = $movStmt->fetchAll();

    $periodOpeningEntry = 0;
    $contributionInflow = 0;
    $adjustmentInflow = 0;
    $directExpenseOutflow = 0;
    $reimbPayoutOutflow = 0;
    $adjustmentOutflow = 0;
    $running = $openingBalance;
    $movements = [];

    foreach ($rawMovements as $mv) {
        $amt = (int) $mv['amount'];
        $dir = (string) $mv['direction'];
        $cat = (string) $mv['category'];

        if ($dir === 'IN') {
            $running += $amt;
            if ($cat === 'OPENING_BALANCE') {
                $periodOpeningEntry += $amt;
            } elseif ($cat === 'CONTRIBUTION_PAYMENT') {
                $contributionInflow += $amt;
            } else {
                $adjustmentInflow += $amt;
            }
        } else {
            $running -= $amt;
            if ($cat === 'DIRECT_EXPENSE') {
                $directExpenseOutflow += $amt;
            } elseif ($cat === 'REIMBURSEMENT_PAYOUT') {
                $reimbPayoutOutflow += $amt;
            } else {
                $adjustmentOutflow += $amt;
            }
        }

        $movements[] = [
            'id' => (string) $mv['id'],
            'date' => (string) $mv['occurred_date'],
            'occurredAt' => (string) $mv['occurred_at'],
            'direction' => $dir,
            'category' => $cat,
            'description' => (string) $mv['description'],
            'actorName' => (string) ($mv['actor_name'] ?? 'System'),
            'pocketId' => $mv['pocket_id'] ? (string) $mv['pocket_id'] : null,
            'pocketName' => $mv['pocket_name'] ? (string) $mv['pocket_name'] : null,
            'expenseId' => $mv['expense_id'] ? (string) $mv['expense_id'] : null,
            'paymentId' => $mv['payment_id'] ? (string) $mv['payment_id'] : null,
            'amount' => $amt,
            'runningBalance' => $running,
        ];
    }

    $totalCashInflow = $periodOpeningEntry + $contributionInflow + $adjustmentInflow;
    $totalCashOutflow = $directExpenseOutflow + $reimbPayoutOutflow + $adjustmentOutflow;
    $closingBalance = $openingBalance + $totalCashInflow - $totalCashOutflow;

    // 3. Operating expenses (anti double-counting: DIRECT_CASH + MEMBER_ADVANCE confirmed in this period)
    $expStmt = $pdo->prepare(
        'SELECT e.*, c."name" AS "category_name", c."slug" AS "category_slug", c."color" AS "category_color"
         FROM "expenses" e
         INNER JOIN "expense_categories" c ON c."id" = e."category_id"
         WHERE e."kost_id" = ? AND e."expense_date" >= ? AND e."expense_date" < ?
         ORDER BY e."expense_date" DESC, e."created_at" DESC'
    );
    $expStmt->execute([$kostId, $bounds['start'], $bounds['end']]);
    $directOp = 0;
    $advanceOp = 0;
    $pendingOp = 0;
    $catBreakdown = [];

    foreach ($expStmt->fetchAll() as $e) {
        $amt = (int) $e['amount'];
        if ($e['status'] === 'PENDING') {
            $pendingOp += $amt;
            continue;
        }
        if ($e['status'] !== 'CONFIRMED') {
            continue;
        }
        if ($e['funding_source'] === 'DIRECT_CASH') {
            $directOp += $amt;
        } else {
            $advanceOp += $amt;
        }
        $cid = (string) $e['category_id'];
        if (!isset($catBreakdown[$cid])) {
            $catBreakdown[$cid] = [
                'categoryId' => $cid,
                'categoryName' => (string) $e['category_name'],
                'color' => normalize_category_color((string) ($e['category_color'] ?? '#745bc7')),
                'amount' => 0,
                'txCount' => 0,
            ];
        }
        $catBreakdown[$cid]['amount'] += $amt;
        $catBreakdown[$cid]['txCount'] += 1;
    }

    $totalOperatingExpense = $directOp + $advanceOp;
    $breakdownList = array_values($catBreakdown);
    usort($breakdownList, fn($a, $b) => $b['amount'] <=> $a['amount']);
    foreach ($breakdownList as &$b) {
        $b['percentage'] = $totalOperatingExpense > 0 ? round(($b['amount'] / $totalOperatingExpense) * 100, 1) : 0.0;
    }
    unset($b);

    // 4. Member dues receivables in period
    $chgStmt = $pdo->prepare(
        'SELECT c.*, m."display_name", m."left_at"
         FROM "contribution_charges" c
         INNER JOIN "kost_members" m ON m."id" = c."member_id"
         WHERE c."kost_id" = ? AND c."period" = ? AND c."status" != \'CANCELLED\'
         ORDER BY m."joined_at" ASC, c."kind" ASC, c."sequence" ASC'
    );
    $chgStmt->execute([$kostId, $period]);
    $totalBilled = 0;
    $totalAllocated = 0;
    $memberObs = [];

    foreach ($chgStmt->fetchAll() as $ch) {
        $mid = (string) $ch['member_id'];
        if (!isset($memberObs[$mid])) {
            $memberObs[$mid] = [
                'memberId' => $mid,
                'memberName' => (string) $ch['display_name'],
                'isActive' => $ch['left_at'] === null,
                'totalBilled' => 0,
                'paidAllocated' => 0,
                'remaining' => 0,
                'status' => 'BELUM_BAYAR',
            ];
        }
        $memberObs[$mid]['totalBilled'] += (int) $ch['amount'];
        $memberObs[$mid]['paidAllocated'] += (int) $ch['allocated_amount'];
        $totalBilled += (int) $ch['amount'];
        $totalAllocated += (int) $ch['allocated_amount'];
    }
    foreach ($memberObs as &$mo) {
        $mo['remaining'] = max(0, $mo['totalBilled'] - $mo['paidAllocated']);
        if ($mo['remaining'] === 0 && $mo['totalBilled'] > 0) {
            $mo['status'] = 'LUNAS';
        } elseif ($mo['paidAllocated'] > 0) {
            $mo['status'] = 'CICILAN';
        } else {
            $mo['status'] = 'BELUM_BAYAR';
        }
    }
    unset($mo);

    // 5. Total outstanding reimbursements (all-time current debt)
    $remStmt = $pdo->prepare(
        'SELECT COALESCE(SUM("total_amount" - "settled_amount"), 0) AS "debt", COUNT(*) AS "cnt"
         FROM "reimbursements"
         WHERE "kost_id" = ? AND "status" IN (\'OUTSTANDING\', \'PARTIALLY_SETTLED\')'
    );
    $remStmt->execute([$kostId]);
    $remRow = $remStmt->fetch();

    return [
        'period' => $period,
        'periodLabel' => format_period_label($period, 'id'),
        'prevPeriod' => shift_period($period, -1),
        'nextPeriod' => shift_period($period, 1),
        'kost' => $kost,
        'currentTotalActualBalance' => get_actual_cash_balance($pdo, $kostId),
        'cashFlow' => [
            'openingBalance' => $openingBalance,
            'periodOpeningEntry' => $periodOpeningEntry,
            'contributionInflow' => $contributionInflow,
            'adjustmentInflow' => $adjustmentInflow,
            'totalCashInflow' => $totalCashInflow,
            'directExpenseOutflow' => $directExpenseOutflow,
            'reimbursementPayoutOutflow' => $reimbPayoutOutflow,
            'adjustmentOutflow' => $adjustmentOutflow,
            'totalCashOutflow' => $totalCashOutflow,
            'closingBalance' => $closingBalance,
        ],
        'operatingExpenses' => [
            'direct' => $directOp,
            'memberAdvance' => $advanceOp,
            'total' => $totalOperatingExpense,
            'pending' => $pendingOp,
            'categoryBreakdown' => $breakdownList,
        ],
        'dues' => [
            'totalBilled' => $totalBilled,
            'totalAllocated' => $totalAllocated,
            'totalUnpaid' => max(0, $totalBilled - $totalAllocated),
            'members' => array_values($memberObs),
        ],
        'reimbursements' => [
            'outstandingAmount' => (int) ($remRow['debt'] ?? 0),
            'outstandingCount' => (int) ($remRow['cnt'] ?? 0),
        ],
        'movements' => $movements,
    ];
}

function reconcile_cash_balance(string $kostId, array $user, int $reportedBalance): array
{
    require_kost_member($kostId, $user);
    $ledgerBalance = get_actual_cash_balance(db(), $kostId);
    $diff = $reportedBalance - $ledgerBalance;

    $status = 'MATCHED';
    $summary = 'Saldo tercatat SHIKOST cocok 100% dengan saldo aktual rekening kas (selisih Rp0).';
    if ($diff > 0) {
        $status = 'SURPLUS_IN_ACCOUNT';
        $summary = 'Saldo aktual rekening lebih besar ' . format_rupiah($diff) . ' dari buku besar. Periksa apakah ada iuran masuk yang belum dicatat atau buat jurnal penyesuaian IN.';
    } elseif ($diff < 0) {
        $status = 'DEFICIT_IN_ACCOUNT';
        $summary = 'Saldo aktual rekening lebih kecil ' . format_rupiah(abs($diff)) . ' dari buku besar. Periksa apakah ada belanja langsung yang belum dicatat atau buat jurnal penyesuaian OUT.';
    }

    return [
        'ledgerBalance' => $ledgerBalance,
        'reportedBalance' => $reportedBalance,
        'discrepancy' => $diff,
        'status' => $status,
        'summary' => $summary,
    ];
}

function record_cash_adjustment(string $kostId, array $user, array $input): array
{
    $actor = require_kost_manager($kostId, $user);
    $direction = strtoupper(trim((string) ($input['direction'] ?? 'IN')));
    $amount = (int) ($input['amount'] ?? 0);
    $description = trim((string) ($input['description'] ?? ''));
    $occurredDate = trim((string) ($input['occurredDate'] ?? jakarta_today()));
    $idempotencyKey = trim((string) ($input['idempotencyKey'] ?? make_id('adj_')));

    if (!in_array($direction, ['IN', 'OUT'], true)) {
        throw new ApiError('INVALID_DIRECTION', 'Arah penyesuaian harus IN atau OUT.', 400);
    }
    if ($amount <= 0) {
        throw new ApiError('INVALID_AMOUNT', 'Nominal penyesuaian harus lebih dari 0.', 400);
    }
    if (mb_strlen($description) < 3) {
        throw new ApiError('REASON_REQUIRED', 'Alasan penyesuaian kas wajib diisi (minimal 3 karakter).', 400);
    }
    if (!is_valid_date_ymd($occurredDate)) {
        $occurredDate = jakarta_today();
    }

    return db_transaction_immediate(function (PDO $pdo) use ($kostId, $actor, $direction, $amount, $description, $occurredDate, $idempotencyKey): array {
        if ($direction === 'OUT') {
            $bal = get_actual_cash_balance($pdo, $kostId);
            if ($bal < $amount) {
                throw new ApiError('INSUFFICIENT_CASH', 'Saldo kas tidak cukup untuk penyesuaian keluar sebesar ' . format_rupiah($amount) . '.', 400);
            }
        }

        $now = now_iso();
        $cmId = make_id('cmv_');
        $pdo->prepare(
            'INSERT INTO "cash_movements" (
                "id", "kost_id", "direction", "category", "amount", "status",
                "occurred_at", "occurred_date", "description", "actor_member_id",
                "idempotency_key", "created_at"
            ) VALUES (?, ?, ?, \'ADJUSTMENT\', ?, \'CONFIRMED\', ?, ?, ?, ?, ?, ?)'
        )->execute([
            $cmId,
            $kostId,
            $direction,
            $amount,
            $now,
            $occurredDate,
            'Penyesuaian kas: ' . mb_substr($description, 0, 200),
            $actor['id'],
            'CM:ADJ:' . $idempotencyKey,
            $now,
        ]);

        write_audit_log(
            $pdo,
            $kostId,
            $actor,
            'RECORD_CASH_ADJUSTMENT',
            'CashMovement',
            $cmId,
            "{$actor['displayName']} mencatat penyesuaian kas {$direction} " . format_rupiah($amount) . " ({$description})."
        );

        return ['movementId' => $cmId, 'actualBalance' => get_actual_cash_balance($pdo, $kostId)];
    });
}

function build_report_csv(string $kostId, string $period, string $type = 'cash-ledger'): array
{
    $report = get_financial_report($kostId, $period);
    $kostSlug = slugify((string) ($report['kost']['name'] ?? 'shikost'));

    if ($type === 'expenses') {
        $stmt = db()->prepare(
            'SELECT e."expense_date", e."title", c."name" AS "cat_name", e."funding_source", e."status", e."amount",
                    rec."display_name" AS "recorder", adv."display_name" AS "advancer", e."note"
             FROM "expenses" e
             INNER JOIN "expense_categories" c ON c."id" = e."category_id"
             LEFT JOIN "kost_members" rec ON rec."id" = e."recorded_by_member_id"
             LEFT JOIN "kost_members" adv ON adv."id" = e."advanced_by_member_id"
             WHERE e."kost_id" = ? AND substr(e."expense_date", 1, 7) = ?
             ORDER BY e."expense_date" ASC, e."created_at" ASC'
        );
        $stmt->execute([$kostId, $period]);
        $rows = [];
        foreach ($stmt->fetchAll() as $r) {
            $rows[] = [
                $r['expense_date'],
                $r['title'],
                $r['cat_name'],
                $r['funding_source'],
                $r['status'],
                (int) $r['amount'],
                $r['recorder'] ?? '',
                $r['advancer'] ?? '',
                $r['note'] ?? '',
            ];
        }
        return [
            'filename' => "shikost-{$kostSlug}-belanja-{$period}.csv",
            'headers' => ['Tanggal', 'Judul Belanja', 'Kategori', 'Sumber Dana', 'Status', 'Nominal (IDR)', 'Pencatat', 'Penalang', 'Catatan'],
            'rows' => $rows,
        ];
    }

    if ($type === 'contributions') {
        $rows = [];
        foreach ($report['dues']['members'] as $m) {
            $rows[] = [
                $period,
                $m['memberName'],
                $m['totalBilled'],
                $m['paidAllocated'],
                $m['remaining'],
                $m['status'],
            ];
        }
        return [
            'filename' => "shikost-{$kostSlug}-iuran-{$period}.csv",
            'headers' => ['Periode', 'Nama Anggota', 'Total Tagihan (IDR)', 'Sudah Dibayar (IDR)', 'Sisa Tagihan (IDR)', 'Status'],
            'rows' => $rows,
        ];
    }

    // Default: cash-ledger
    $rows = [];
    $rows[] = [$period . '-01', 'OPENING', 'SALDO_AWAL', 'Saldo Awal Periode ' . $period, 'Sistem', $report['cashFlow']['openingBalance'], $report['cashFlow']['openingBalance']];
    foreach ($report['movements'] as $mv) {
        $rows[] = [
            $mv['date'],
            $mv['direction'],
            $mv['category'],
            $mv['description'],
            $mv['actorName'],
            $mv['direction'] === 'IN' ? $mv['amount'] : -$mv['amount'],
            $mv['runningBalance'],
        ];
    }
    return [
        'filename' => "shikost-{$kostSlug}-mutasi-kas-{$period}.csv",
        'headers' => ['Tanggal', 'Arah', 'Kategori Mutasi', 'Keterangan', 'Pelaku', 'Mutasi (IDR)', 'Saldo Berjalan (IDR)'],
        'rows' => $rows,
    ];
}

function get_kost_cashflow_series(string $kostId, string $endPeriod, int $months = 6): array
{
    $kost = get_kost_by_id($kostId);
    $cycleStartDay = (int) ($kost['cycleStartDay'] ?? 1);
    if (!is_valid_period($endPeriod)) {
        $endPeriod = jakarta_current_cycle($cycleStartDay);
    }
    $months = max(1, min(12, $months));
    $series = [];
    for ($i = $months - 1; $i >= 0; $i--) {
        $p = shift_period($endPeriod, -$i);
        $rep = get_financial_report($kostId, $p);
        $series[] = [
            'period' => $p,
            'label' => format_period_label($p, 'en', $cycleStartDay),
            'duesInflow' => $rep['cashFlow']['contributionInflow'],
            'totalInflow' => $rep['cashFlow']['totalCashInflow'],
            'operatingExpense' => $rep['operatingExpenses']['total'],
            'cashOutflow' => $rep['cashFlow']['totalCashOutflow'],
            'closingBalance' => $rep['cashFlow']['closingBalance'],
        ];
    }
    return $series;
}

function get_kost_workspace_snapshot(string $kostId, array $user, string $period): array
{
    $actor = require_kost_member($kostId, $user);
    $pdo = db();
    $kost = get_kost_by_id($kostId);
    if (!$kost) {
        throw new ApiError('KOST_NOT_FOUND', 'Kost room not found.', 404);
    }

    $cycleStartDay = (int) ($kost['cycleStartDay'] ?? 1);
    if (!is_valid_period($period)) {
        $period = jakarta_current_cycle($cycleStartDay);
    }
    $bounds = period_date_bounds($period, $cycleStartDay);

    // Ensure regular charges exist for current period if no charges exist yet for active members
    $activeMembersStmt = $pdo->prepare(
        'SELECT m.*, u."email"
         FROM "kost_members" m
         INNER JOIN "users" u ON u."id" = m."user_id"
         WHERE m."kost_id" = ? AND m."left_at" IS NULL
         ORDER BY CASE m."role" WHEN \'HOST\' THEN 1 WHEN \'CO_HOST\' THEN 2 ELSE 3 END, m."joined_at" ASC'
    );
    $activeMembersStmt->execute([$kostId]);
    $activeMembers = array_map('format_member_row', $activeMembersStmt->fetchAll());

    // Fetch all members (including inactive for historical lookups)
    $allMembersStmt = $pdo->prepare(
        'SELECT m.*, u."email"
         FROM "kost_members" m
         INNER JOIN "users" u ON u."id" = m."user_id"
         WHERE m."kost_id" = ?
         ORDER BY m."left_at" IS NOT NULL ASC, CASE m."role" WHEN \'HOST\' THEN 1 WHEN \'CO_HOST\' THEN 2 ELSE 3 END, m."joined_at" ASC'
    );
    $allMembersStmt->execute([$kostId]);
    $allMembers = array_map('format_member_row', $allMembersStmt->fetchAll());

    // Ensure current period has regular charges for active members when viewing current cycle
    if ($period === jakarta_current_cycle($cycleStartDay)) {
        foreach ($activeMembers as $am) {
            ensure_member_current_period_charge($pdo, $kostId, $am['id'], $period);
        }
    }

    $report = get_financial_report($kostId, $period);
    $budget = get_budget_overview($kostId, $period);
    $streaks = compute_member_streaks($pdo, $kostId, $period);
    $pockets = get_kost_pockets_with_balances($pdo, $kostId);
    $series = get_kost_cashflow_series($kostId, $period, 6);

    // Transfers in period
    $trStmt = $pdo->prepare(
        'SELECT t.*, pf."name" AS "from_name", pt."name" AS "to_name", m."display_name" AS "actor_name"
         FROM "pocket_transfers" t
         INNER JOIN "kost_pockets" pf ON pf."id" = t."from_pocket_id"
         INNER JOIN "kost_pockets" pt ON pt."id" = t."to_pocket_id"
         LEFT JOIN "kost_members" m ON m."id" = t."actor_member_id"
         WHERE t."kost_id" = ? AND t."occurred_date" >= ? AND t."occurred_date" < ?
         ORDER BY t."occurred_date" DESC, t."created_at" DESC'
    );
    $trStmt->execute([$kostId, $bounds['start'], $bounds['end']]);
    $transfers = [];
    foreach ($trStmt->fetchAll() as $tr) {
        $transfers[] = [
            'id' => (string) $tr['id'],
            'fromPocketId' => (string) $tr['from_pocket_id'],
            'fromPocketName' => (string) $tr['from_name'],
            'toPocketId' => (string) $tr['to_pocket_id'],
            'toPocketName' => (string) $tr['to_name'],
            'amount' => (int) $tr['amount'],
            'date' => (string) $tr['occurred_date'],
            'note' => (string) ($tr['note'] ?? ''),
            'actorName' => (string) ($tr['actor_name'] ?? 'System'),
        ];
    }

    // Charges in this period (detailed per charge so 1-tap Pay Sisa works smoothly)
    $chgStmt = $pdo->prepare(
        'SELECT c.*, m."display_name" AS "member_name", m."role" AS "member_role"
         FROM "contribution_charges" c
         INNER JOIN "kost_members" m ON m."id" = c."member_id"
         WHERE c."kost_id" = ? AND c."period" = ? AND c."status" != \'CANCELLED\'
         ORDER BY m."joined_at" ASC, c."kind" ASC, c."sequence" ASC'
    );
    $chgStmt->execute([$kostId, $period]);
    $charges = [];
    $memberPaidStatus = [];

    foreach ($chgStmt->fetchAll() as $c) {
        $amt = (int) $c['amount'];
        $alloc = (int) $c['allocated_amount'];
        $rem = max(0, $amt - $alloc);
        $mid = (string) $c['member_id'];
        $charges[] = [
            'id' => (string) $c['id'],
            'memberId' => $mid,
            'memberName' => (string) $c['member_name'],
            'memberRole' => (string) $c['member_role'],
            'period' => (string) $c['period'],
            'kind' => (string) $c['kind'],
            'title' => (string) $c['title'],
            'amount' => $amt,
            'allocatedAmount' => $alloc,
            'remainingAmount' => $rem,
            'status' => (string) $c['status'],
            'streak' => $streaks[$mid] ?? 0,
        ];
        if (!isset($memberPaidStatus[$mid])) {
            $memberPaidStatus[$mid] = ['total' => 0, 'paid' => 0];
        }
        $memberPaidStatus[$mid]['total'] += $amt;
        $memberPaidStatus[$mid]['paid'] += $alloc;
    }

    // Attach streak, effective monthly dues & current period status to active members
    $paidMembersCount = 0;
    $configuredMonthlyTarget = 0;
    $hasCustomMemberDues = false;
    foreach ($activeMembers as &$am) {
        $mid = $am['id'];
        $resolved = resolve_member_regular_dues_amount($pdo, $kostId, $mid, $period);
        $am['effectiveMonthlyDues'] = $resolved['amount'];
        $am['isCustomDues'] = $resolved['isCustom'];
        if ($resolved['isCustom']) {
            $hasCustomMemberDues = true;
        }
        $configuredMonthlyTarget += $resolved['amount'];

        $am['streak'] = $streaks[$mid] ?? 0;
        $st = $memberPaidStatus[$mid] ?? ['total' => 0, 'paid' => 0];
        $am['periodBilled'] = $st['total'];
        $am['periodPaid'] = $st['paid'];
        $am['periodRemaining'] = max(0, $st['total'] - $st['paid']);
        $am['periodStatus'] = ($st['total'] > 0 && $am['periodRemaining'] === 0)
            ? 'LUNAS'
            : ($st['paid'] > 0 ? 'CICILAN' : ($st['total'] > 0 ? 'BELUM_BAYAR' : 'TANPA_TAGIHAN'));
        if ($am['periodStatus'] === 'LUNAS') {
            $paidMembersCount++;
        }
    }
    unset($am);

    // Recent payments in period
    $payStmt = $pdo->prepare(
        'SELECT p.*, m."display_name" AS "member_name", r."display_name" AS "recorder_name"
         FROM "payments" p
         INNER JOIN "kost_members" m ON m."id" = p."member_id"
         LEFT JOIN "kost_members" r ON r."id" = p."recorded_by_member_id"
         WHERE p."kost_id" = ? AND p."paid_date" >= ? AND p."paid_date" < ?
         ORDER BY p."paid_date" DESC, p."created_at" DESC
         LIMIT 50'
    );
    $payStmt->execute([$kostId, $bounds['start'], $bounds['end']]);
    $payments = [];
    foreach ($payStmt->fetchAll() as $p) {
        $payments[] = [
            'id' => (string) $p['id'],
            'memberId' => (string) $p['member_id'],
            'memberName' => (string) $p['member_name'],
            'amount' => (int) $p['amount'],
            'status' => (string) $p['status'],
            'paidDate' => (string) $p['paid_date'],
            'note' => (string) ($p['note'] ?? ''),
            'recorderName' => (string) ($p['recorder_name'] ?? ''),
        ];
    }

    // Categories
    $catStmt = $pdo->prepare('SELECT * FROM "expense_categories" WHERE "kost_id" = ? ORDER BY "sort_order" ASC, "name" ASC');
    $catStmt->execute([$kostId]);
    $categories = [];
    foreach ($catStmt->fetchAll() as $c) {
        $categories[] = [
            'id' => (string) $c['id'],
            'slug' => (string) $c['slug'],
            'name' => (string) $c['name'],
            'color' => normalize_category_color((string) ($c['color'] ?? '#745bc7')),
            'isActive' => ((int) $c['is_active']) === 1,
        ];
    }

    // Expenses in period
    $expStmt = $pdo->prepare(
        'SELECT e.*, c."name" AS "category_name", c."color" AS "category_color",
                rec."display_name" AS "recorder_name",
                adv."display_name" AS "advancer_name",
                r."id" AS "reimb_id", r."status" AS "reimb_status", r."settled_amount" AS "reimb_settled"
         FROM "expenses" e
         INNER JOIN "expense_categories" c ON c."id" = e."category_id"
         LEFT JOIN "kost_members" rec ON rec."id" = e."recorded_by_member_id"
         LEFT JOIN "kost_members" adv ON adv."id" = e."advanced_by_member_id"
         LEFT JOIN "reimbursements" r ON r."expense_id" = e."id"
         WHERE e."kost_id" = ? AND e."expense_date" >= ? AND e."expense_date" < ?
         ORDER BY e."expense_date" DESC, e."created_at" DESC
         LIMIT 100'
    );
    $expStmt->execute([$kostId, $bounds['start'], $bounds['end']]);
    $expenses = [];
    foreach ($expStmt->fetchAll() as $e) {
        $expenses[] = [
            'id' => (string) $e['id'],
            'categoryId' => (string) $e['category_id'],
            'categoryName' => (string) $e['category_name'],
            'categoryColor' => normalize_category_color((string) ($e['category_color'] ?? '#745bc7')),
            'title' => (string) $e['title'],
            'amount' => (int) $e['amount'],
            'fundingSource' => (string) $e['funding_source'],
            'status' => (string) $e['status'],
            'expenseDate' => (string) $e['expense_date'],
            'note' => (string) ($e['note'] ?? ''),
            'recorderName' => (string) ($e['recorder_name'] ?? ''),
            'advancerName' => (string) ($e['advancer_name'] ?? ''),
            'reimbursementId' => $e['reimb_id'] ? (string) $e['reimb_id'] : null,
            'reimbursementStatus' => $e['reimb_status'] ? (string) $e['reimb_status'] : null,
            'reimbursementSettled' => $e['reimb_settled'] !== null ? (int) $e['reimb_settled'] : 0,
        ];
    }

    // Reimbursements (all active/recent)
    $remStmt = $pdo->prepare(
        'SELECT r.*, e."title" AS "expense_title", e."expense_date", c."name" AS "category_name",
                m."display_name" AS "beneficiary_name"
         FROM "reimbursements" r
         INNER JOIN "expenses" e ON e."id" = r."expense_id"
         INNER JOIN "expense_categories" c ON c."id" = e."category_id"
         INNER JOIN "kost_members" m ON m."id" = r."beneficiary_member_id"
         WHERE r."kost_id" = ?
         ORDER BY CASE r."status" WHEN \'OUTSTANDING\' THEN 1 WHEN \'PARTIALLY_SETTLED\' THEN 2 WHEN \'SETTLED\' THEN 3 ELSE 4 END, r."created_at" DESC
         LIMIT 60'
    );
    $remStmt->execute([$kostId]);
    $reimbursements = [];
    foreach ($remStmt->fetchAll() as $r) {
        $tot = (int) $r['total_amount'];
        $set = (int) $r['settled_amount'];
        $reimbursements[] = [
            'id' => (string) $r['id'],
            'expenseId' => (string) $r['expense_id'],
            'expenseTitle' => (string) $r['expense_title'],
            'expenseDate' => (string) $r['expense_date'],
            'categoryName' => (string) $r['category_name'],
            'beneficiaryMemberId' => (string) $r['beneficiary_member_id'],
            'beneficiaryName' => (string) $r['beneficiary_name'],
            'totalAmount' => $tot,
            'settledAmount' => $set,
            'remainingAmount' => max(0, $tot - $set),
            'status' => (string) $r['status'],
        ];
    }

    // Pending join requests (visible to HOST & CO_HOST)
    $pendingRequests = [];
    if (in_array($actor['role'], ['HOST', 'CO_HOST'], true)) {
        $prStmt = $pdo->prepare(
            'SELECT * FROM "kost_join_requests" WHERE "kost_id" = ? AND "status" = \'PENDING\' ORDER BY "created_at" ASC'
        );
        $prStmt->execute([$kostId]);
        foreach ($prStmt->fetchAll() as $r) {
            $pendingRequests[] = [
                'id' => (string) $r['id'],
                'displayName' => (string) $r['display_name'],
                'email' => (string) $r['email'],
                'createdAt' => (string) $r['created_at'],
            ];
        }
    }

    // Recent Audit Logs (page 1, 25 entries)
    $auditData = get_paginated_audit_logs($kostId, 1, 25);

    // Gamification & Kost Liquid Vessel state
    $activeCount = count($activeMembers);
    $duesTarget = $report['dues']['totalBilled'];
    $duesCollected = $report['dues']['totalAllocated'];
    $duesRatio = $duesTarget > 0 ? round(($duesCollected / $duesTarget) * 100, 1) : 0.0;
    $actualBalance = $report['currentTotalActualBalance'];
    $outstandingReimb = $report['reimbursements']['outstandingAmount'];
    $isAllClear = $activeCount > 0 && $duesTarget > 0 && $duesCollected >= $duesTarget;

    $vesselMood = 'quiet';
    if ($duesTarget > 0 || $actualBalance > 0) {
        if ($actualBalance < $outstandingReimb || ($duesTarget > 0 && $duesRatio < 35)) {
            $vesselMood = 'drained';
        } elseif ($duesRatio >= 75 || ($duesTarget === 0 && $actualBalance > 0)) {
            $vesselMood = 'calm';
        } else {
            $vesselMood = 'balanced';
        }
    }

    return [
        'period' => $period,
        'periodLabel' => format_period_label($period, 'en', $cycleStartDay),
        'kost' => $kost,
        'actor' => $actor,
        'pockets' => $pockets,
        'transfers' => $transfers,
        'series' => $series,
        'summary' => [
            'actualBalance' => $actualBalance,
            'configuredMonthlyTarget' => $configuredMonthlyTarget,
            'hasCustomMemberDues' => $hasCustomMemberDues,
            'duesTarget' => $duesTarget,
            'duesCollected' => $duesCollected,
            'duesRemaining' => max(0, $duesTarget - $duesCollected),
            'duesRatio' => $duesRatio,
            'paidMembersCount' => $paidMembersCount,
            'activeMembersCount' => $activeCount,
            'isAllClear' => $isAllClear,
            'periodCashInflow' => $report['cashFlow']['totalCashInflow'],
            'periodCashOutflow' => $report['cashFlow']['totalCashOutflow'],
            'periodOperatingExpense' => $report['operatingExpenses']['total'],
            'outstandingReimbursement' => $outstandingReimb,
            'outstandingReimbursementCount' => $report['reimbursements']['outstandingCount'],
            'netCashAvailableAfterReimb' => $actualBalance - $outstandingReimb,
            'vesselMood' => $vesselMood,
            'pendingJoinRequestsCount' => count($pendingRequests),
        ],
        'activeMembers' => $activeMembers,
        'allMembers' => $allMembers,
        'charges' => $charges,
        'payments' => $payments,
        'categories' => $categories,
        'expenses' => $expenses,
        'reimbursements' => $reimbursements,
        'budget' => $budget,
        'report' => $report,
        'pendingRequests' => $pendingRequests,
        'audit' => $auditData,
    ];
}

function get_paginated_audit_logs(string $kostId, int $page = 1, int $perPage = 25): array
{
    $pdo = db();
    $page = max(1, $page);
    $perPage = max(5, min(100, $perPage));
    $offset = ($page - 1) * $perPage;

    $cntStmt = $pdo->prepare('SELECT COUNT(*) FROM "audit_logs" WHERE "kost_id" = ?');
    $cntStmt->execute([$kostId]);
    $total = (int) $cntStmt->fetchColumn();

    $stmt = $pdo->prepare(
        'SELECT * FROM "audit_logs" WHERE "kost_id" = ? ORDER BY "created_at" DESC LIMIT ? OFFSET ?'
    );
    $stmt->bindValue(1, $kostId, PDO::PARAM_STR);
    $stmt->bindValue(2, $perPage, PDO::PARAM_INT);
    $stmt->bindValue(3, $offset, PDO::PARAM_INT);
    $stmt->execute();

    $items = [];
    foreach ($stmt->fetchAll() as $row) {
        $items[] = [
            'id' => (string) $row['id'],
            'actorName' => (string) ($row['actor_name'] ?? 'Sistem'),
            'action' => (string) $row['action'],
            'entityType' => (string) $row['entity_type'],
            'entityId' => (string) $row['entity_id'],
            'summary' => (string) $row['summary'],
            'createdAt' => (string) $row['created_at'],
        ];
    }

    return [
        'items' => $items,
        'page' => $page,
        'perPage' => $perPage,
        'total' => $total,
        'totalPages' => max(1, (int) ceil($total / $perPage)),
    ];
}
