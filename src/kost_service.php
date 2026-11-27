<?php
declare(strict_types=1);

const DEFAULT_KOST_CATEGORIES = [
    ['slug' => 'gallon', 'name' => 'Gallon', 'color' => '#2276a8', 'sort' => 1],
    ['slug' => 'electricity', 'name' => 'Electricity', 'color' => '#d97706', 'sort' => 2],
    ['slug' => 'wifi', 'name' => 'Wi-Fi', 'color' => '#745bc7', 'sort' => 3],
    ['slug' => 'toiletries', 'name' => 'Toiletries', 'color' => '#1f8f6b', 'sort' => 4],
    ['slug' => 'supplies', 'name' => 'Supplies', 'color' => '#d749d5', 'sort' => 5],
    ['slug' => 'other', 'name' => 'Other', 'color' => '#5d5370', 'sort' => 6],
];

class ApiError extends RuntimeException
{
    public string $errorCode;
    public int $httpStatus;

    public function __construct(string $errorCode, string $message, int $httpStatus = 400)
    {
        parent::__construct($message);
        $this->errorCode = $errorCode;
        $this->httpStatus = $httpStatus;
    }
}

function write_audit_log(
    PDO $pdo,
    string $kostId,
    ?array $actorMember,
    string $action,
    string $entityType,
    string $entityId,
    string $summary,
    ?array $metadata = null
): void {
    $stmt = $pdo->prepare(
        'INSERT INTO "audit_logs" ("id", "kost_id", "actor_member_id", "actor_name", "action", "entity_type", "entity_id", "summary", "metadata_json", "created_at")
         VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?)'
    );
    $stmt->execute([
        make_id('aud_'),
        $kostId,
        $actorMember['id'] ?? null,
        $actorMember['displayName'] ?? ($actorMember['display_name'] ?? 'Sistem'),
        $action,
        $entityType,
        $entityId,
        $summary,
        $metadata !== null ? json_encode($metadata, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES) : null,
        now_iso(),
    ]);
}

function format_kost_row(array $row): array
{
    return [
        'id' => (string) $row['id'],
        'name' => (string) $row['name'],
        'cashAccountName' => (string) $row['cash_account_name'],
        'cashProvider' => (string) $row['cash_provider'],
        'monthlyDuesDefault' => (int) $row['monthly_dues_default'],
        'joinPolicy' => (string) $row['join_policy'],
        'cycleStartDay' => clamp_cycle_start_day((int) ($row['cycle_start_day'] ?? 1)),
        'accessMode' => in_array((string) ($row['access_mode'] ?? 'EQUAL_ACCESS'), ['EQUAL_ACCESS', 'TREASURER_MANAGED'], true)
            ? (string) $row['access_mode']
            : 'EQUAL_ACCESS',
        'paymentInfo' => (string) ($row['payment_info'] ?? ''),
        'inviteCode' => (string) $row['invite_code'],
        'inviteEnabled' => ((int) $row['invite_enabled']) === 1,
        'currencyCode' => (string) $row['currency_code'],
        'createdAt' => (string) $row['created_at'],
        'updatedAt' => (string) $row['updated_at'],
    ];
}

function format_member_row(array $row): array
{
    $customAmt = isset($row['custom_dues_amount']) && $row['custom_dues_amount'] !== null && (int) $row['custom_dues_amount'] > 0
        ? (int) $row['custom_dues_amount']
        : null;
    return [
        'id' => (string) $row['id'],
        'kostId' => (string) $row['kost_id'],
        'userId' => (string) $row['user_id'],
        'displayName' => (string) $row['display_name'],
        'email' => isset($row['email']) ? (string) $row['email'] : '',
        'role' => (string) $row['role'],
        'customDuesAmount' => $customAmt,
        'duesTierLabel' => trim((string) ($row['dues_tier_label'] ?? '')),
        'joinedAt' => (string) $row['joined_at'],
        'leftAt' => $row['left_at'] !== null ? (string) $row['left_at'] : null,
        'isActive' => $row['left_at'] === null,
    ];
}

function get_active_membership(string $kostId, string $userId): ?array
{
    $stmt = db()->prepare(
        'SELECT m.*, u."email"
         FROM "kost_members" m
         INNER JOIN "users" u ON u."id" = m."user_id"
         WHERE m."kost_id" = ? AND m."user_id" = ? AND m."left_at" IS NULL
         LIMIT 1'
    );
    $stmt->execute([$kostId, $userId]);
    $row = $stmt->fetch();
    return $row ? format_member_row($row) : null;
}

function require_kost_member(string $kostId, array $user): array
{
    $member = get_active_membership($kostId, (string) $user['id']);
    if (!$member) {
        throw new ApiError('NOT_A_MEMBER', 'Kamu bukan anggota aktif di ruang kost ini.', 403);
    }
    return $member;
}

function require_kost_manager(string $kostId, array $user): array
{
    $member = require_kost_member($kostId, $user);
    if (!in_array($member['role'], ['HOST', 'CO_HOST'], true)) {
        throw new ApiError('FORBIDDEN_ROLE', 'Aksi ini hanya dapat dilakukan oleh HOST atau CO_HOST.', 403);
    }
    return $member;
}

function require_kost_host(string $kostId, array $user): array
{
    $member = require_kost_member($kostId, $user);
    if ($member['role'] !== 'HOST') {
        throw new ApiError('HOST_ONLY', 'Aksi ini hanya dapat dilakukan oleh HOST utama kost.', 403);
    }
    return $member;
}

function get_kost_by_id(string $kostId): ?array
{
    $stmt = db()->prepare('SELECT * FROM "kosts" WHERE "id" = ? LIMIT 1');
    $stmt->execute([$kostId]);
    $row = $stmt->fetch();
    return $row ? format_kost_row($row) : null;
}

function get_user_kosts(string $userId): array
{
    $stmt = db()->prepare(
        'SELECT k.*, m."id" AS "member_id", m."role" AS "member_role", m."display_name" AS "member_display_name",
                (SELECT COUNT(*) FROM "kost_members" cm WHERE cm."kost_id" = k."id" AND cm."left_at" IS NULL) AS "active_member_count",
                (SELECT COALESCE(SUM(CASE WHEN cmv."direction" = \'IN\' THEN cmv."amount" ELSE -cmv."amount" END), 0)
                 FROM "cash_movements" cmv WHERE cmv."kost_id" = k."id" AND cmv."status" = \'CONFIRMED\') AS "actual_balance"
         FROM "kosts" k
         INNER JOIN "kost_members" m ON m."kost_id" = k."id"
         WHERE m."user_id" = ? AND m."left_at" IS NULL
         ORDER BY m."joined_at" ASC'
    );
    $stmt->execute([$userId]);
    $items = [];
    foreach ($stmt->fetchAll() as $row) {
        $kost = format_kost_row($row);
        $kost['myMemberId'] = (string) $row['member_id'];
        $kost['myRole'] = (string) $row['member_role'];
        $kost['myDisplayName'] = (string) $row['member_display_name'];
        $kost['activeMemberCount'] = (int) $row['active_member_count'];
        $kost['actualBalance'] = (int) $row['actual_balance'];
        $items[] = $kost;
    }
    return $items;
}

function get_user_pending_join_requests(string $userId): array
{
    $stmt = db()->prepare(
        'SELECT r.*, k."name" AS "kost_name", k."invite_code"
         FROM "kost_join_requests" r
         INNER JOIN "kosts" k ON k."id" = r."kost_id"
         WHERE r."user_id" = ? AND r."status" = \'PENDING\'
         ORDER BY r."created_at" DESC'
    );
    $stmt->execute([$userId]);
    $out = [];
    foreach ($stmt->fetchAll() as $row) {
        $out[] = [
            'id' => (string) $row['id'],
            'kostId' => (string) $row['kost_id'],
            'kostName' => (string) $row['kost_name'],
            'status' => (string) $row['status'],
            'createdAt' => (string) $row['created_at'],
        ];
    }
    return $out;
}

function preview_kost_by_invite_code(string $inviteCode): ?array
{
    $code = strtoupper(trim($inviteCode));
    if ($code === '') {
        return null;
    }
    $stmt = db()->prepare(
        'SELECT k."id", k."name", k."join_policy", k."invite_enabled", k."monthly_dues_default",
                (SELECT COUNT(*) FROM "kost_members" m WHERE m."kost_id" = k."id" AND m."left_at" IS NULL) AS "member_count"
         FROM "kosts" k
         WHERE UPPER(k."invite_code") = ?
         LIMIT 1'
    );
    $stmt->execute([$code]);
    $row = $stmt->fetch();
    if (!$row) {
        return null;
    }
    return [
        'id' => (string) $row['id'],
        'name' => (string) $row['name'],
        'joinPolicy' => (string) $row['join_policy'],
        'inviteEnabled' => ((int) $row['invite_enabled']) === 1,
        'monthlyDuesDefault' => (int) $row['monthly_dues_default'],
        'memberCount' => (int) $row['member_count'],
    ];
}

function generate_unique_invite_code(PDO $pdo): string
{
    for ($i = 0; $i < 15; $i++) {
        $code = make_invite_code();
        $chk = $pdo->prepare('SELECT 1 FROM "kosts" WHERE "invite_code" = ? LIMIT 1');
        $chk->execute([$code]);
        if (!$chk->fetch()) {
            return $code;
        }
    }
    return 'SHK-' . strtoupper(bin2hex(random_bytes(4)));
}

function resolve_member_regular_dues_amount(PDO $pdo, string $kostId, string $memberId, string $period): array
{
    $mStmt = $pdo->prepare('SELECT "custom_dues_amount", "dues_tier_label" FROM "kost_members" WHERE "id" = ? AND "kost_id" = ? LIMIT 1');
    $mStmt->execute([$memberId, $kostId]);
    $mRow = $mStmt->fetch();
    $customAmt = ($mRow && $mRow['custom_dues_amount'] !== null && (int) $mRow['custom_dues_amount'] > 0)
        ? (int) $mRow['custom_dues_amount']
        : null;
    $tierLabel = $mRow ? trim((string) ($mRow['dues_tier_label'] ?? '')) : '';

    $polStmt = $pdo->prepare(
        'SELECT * FROM "contribution_policies"
         WHERE "kost_id" = ? AND "is_active" = 1
           AND "effective_from_period" <= ?
           AND ("effective_to_period" IS NULL OR "effective_to_period" >= ?)
         ORDER BY "effective_from_period" DESC
         LIMIT 1'
    );
    $polStmt->execute([$kostId, $period, $period]);
    $policy = $polStmt->fetch();

    if (!$policy) {
        $kostStmt = $pdo->prepare('SELECT "monthly_dues_default" FROM "kosts" WHERE "id" = ? LIMIT 1');
        $kostStmt->execute([$kostId]);
        $defaultAmount = (int) $kostStmt->fetchColumn();
        $policyId = null;
    } else {
        $defaultAmount = (int) $policy['amount_per_member'];
        $policyId = (string) $policy['id'];
    }

    return [
        'amount' => $customAmt ?? $defaultAmount,
        'defaultAmount' => $defaultAmount,
        'policyId' => $customAmt !== null ? null : $policyId,
        'isCustom' => $customAmt !== null,
        'tierLabel' => $tierLabel,
    ];
}

function ensure_member_current_period_charge(PDO $pdo, string $kostId, string $memberId, string $period): void
{
    $chk = $pdo->prepare(
        'SELECT 1 FROM "contribution_charges"
         WHERE "kost_id" = ? AND "member_id" = ? AND "period" = ? AND "kind" = \'REGULAR\' AND "sequence" = 1
         LIMIT 1'
    );
    $chk->execute([$kostId, $memberId, $period]);
    if ($chk->fetch()) {
        return;
    }

    $resolved = resolve_member_regular_dues_amount($pdo, $kostId, $memberId, $period);
    $amount = $resolved['amount'];
    $policyId = $resolved['policyId'];

    if ($amount <= 0) {
        return;
    }

    $now = now_iso();
    $title = 'Monthly Dues ' . format_period_label($period, 'en');
    if ($resolved['tierLabel'] !== '') {
        $title .= ' (' . $resolved['tierLabel'] . ')';
    }

    $ins = $pdo->prepare(
        'INSERT INTO "contribution_charges" (
            "id", "kost_id", "member_id", "policy_id", "period", "kind", "sequence",
            "title", "amount", "allocated_amount", "status", "idempotency_key", "created_at", "updated_at"
         ) VALUES (?, ?, ?, ?, ?, \'REGULAR\', 1, ?, ?, 0, \'UNPAID\', ?, ?, ?)'
    );
    $ins->execute([
        make_id('chg_'),
        $kostId,
        $memberId,
        $policyId,
        $period,
        $title,
        $amount,
        'REGULAR:' . $kostId . ':' . $period . ':' . $memberId,
        $now,
        $now,
    ]);
}

function update_member_custom_dues(string $kostId, array $user, string $targetMemberId, array $input): array
{
    $actor = require_kost_manager($kostId, $user);

    $rawAmt = $input['customDuesAmount'] ?? null;
    $customAmt = null;
    if ($rawAmt !== null && $rawAmt !== '') {
        $val = (int) round((float) $rawAmt);
        if ($val < 1000 || $val > 100000000) {
            throw new ApiError('INVALID_DUES', 'Custom monthly dues must be at least Rp1.000 (or leave empty to use Kost default).', 400);
        }
        $customAmt = $val;
    }

    $tierLabel = mb_substr(trim((string) ($input['duesTierLabel'] ?? '')), 0, 40);
    $updateCurrentUnpaid = array_key_exists('updateCurrentPeriodUnpaid', $input) ? (bool) $input['updateCurrentPeriodUnpaid'] : true;
    $kost = get_kost_by_id($kostId);
    $cycleStartDay = (int) ($kost['cycleStartDay'] ?? 1);
    $targetPeriod = isset($input['period']) && is_valid_period((string) $input['period'])
        ? (string) $input['period']
        : jakarta_current_cycle($cycleStartDay);

    return db_transaction_immediate(function (PDO $pdo) use ($kostId, $actor, $targetMemberId, $customAmt, $tierLabel, $updateCurrentUnpaid, $targetPeriod): array {
        $stmt = $pdo->prepare(
            'SELECT m.*, u."email" FROM "kost_members" m INNER JOIN "users" u ON u."id" = m."user_id"
             WHERE m."id" = ? AND m."kost_id" = ? AND m."left_at" IS NULL LIMIT 1'
        );
        $stmt->execute([$targetMemberId, $kostId]);
        $target = $stmt->fetch();
        if (!$target) {
            throw new ApiError('MEMBER_NOT_FOUND', 'Active resident not found in this kost.', 404);
        }

        $now = now_iso();
        $pdo->prepare(
            'UPDATE "kost_members" SET "custom_dues_amount" = ?, "dues_tier_label" = ?, "updated_at" = ? WHERE "id" = ?'
        )->execute([$customAmt, $tierLabel, $now, $targetMemberId]);

        $updatedCharge = false;
        if ($updateCurrentUnpaid) {
            $resolved = resolve_member_regular_dues_amount($pdo, $kostId, $targetMemberId, $targetPeriod);
            $chgStmt = $pdo->prepare(
                'SELECT * FROM "contribution_charges"
                 WHERE "kost_id" = ? AND "member_id" = ? AND "period" = ? AND "kind" = \'REGULAR\' AND "sequence" = 1
                 LIMIT 1'
            );
            $chgStmt->execute([$kostId, $targetMemberId, $targetPeriod]);
            $existingChg = $chgStmt->fetch();

            // Strictly update only if completely UNPAID (allocated_amount === 0) to protect accounting history
            if ($existingChg && $existingChg['status'] === 'UNPAID' && (int) $existingChg['allocated_amount'] === 0) {
                $newTitle = 'Monthly Dues ' . format_period_label($targetPeriod, 'en');
                if ($tierLabel !== '') {
                    $newTitle .= ' (' . $tierLabel . ')';
                }
                $pdo->prepare(
                    'UPDATE "contribution_charges" SET "amount" = ?, "policy_id" = ?, "title" = ?, "updated_at" = ? WHERE "id" = ?'
                )->execute([$resolved['amount'], $resolved['policyId'], $newTitle, $now, $existingChg['id']]);
                $updatedCharge = true;
            }
        }

        $descRate = $customAmt !== null ? format_rupiah($customAmt) . '/mo' : 'Kost default';
        $descTier = $tierLabel !== '' ? " [{$tierLabel}]" : '';
        write_audit_log(
            $pdo,
            $kostId,
            $actor,
            'UPDATE_MEMBER_DUES',
            'KostMember',
            $targetMemberId,
            "{$actor['displayName']} set monthly dues for {$target['display_name']} to {$descRate}{$descTier}.",
            ['customDuesAmount' => $customAmt, 'duesTierLabel' => $tierLabel, 'updatedCurrentUnpaidCharge' => $updatedCharge]
        );

        $target['custom_dues_amount'] = $customAmt;
        $target['dues_tier_label'] = $tierLabel;
        return [
            'member' => format_member_row($target),
            'updatedCurrentUnpaidCharge' => $updatedCharge,
        ];
    });
}

function create_kost(array $user, array $input): array
{
    $name = trim((string) ($input['name'] ?? ''));
    $cashAccountName = trim((string) ($input['cashAccountName'] ?? 'Main Cash (DANA)'));
    $cashProvider = trim((string) ($input['cashProvider'] ?? 'DANA'));
    $openingBalance = (int) ($input['openingBalance'] ?? 0);
    $monthlyDuesDefault = (int) ($input['monthlyDuesDefault'] ?? 150000);
    $joinPolicy = strtoupper(trim((string) ($input['joinPolicy'] ?? 'AUTO_JOIN')));
    $cycleStartDay = clamp_cycle_start_day((int) ($input['cycleStartDay'] ?? 1));
    $accessMode = strtoupper(trim((string) ($input['accessMode'] ?? 'EQUAL_ACCESS')));
    $paymentInfo = trim((string) ($input['paymentInfo'] ?? ''));

    if (mb_strlen($name) < 2 || mb_strlen($name) > 80) {
        throw new ApiError('INVALID_NAME', 'Kost name must be between 2 and 80 characters.', 400);
    }
    if ($cashAccountName === '') {
        $cashAccountName = 'Main Cash (DANA)';
    }
    if ($cashProvider === '') {
        $cashProvider = 'DANA';
    }
    if ($openingBalance < 0 || $openingBalance > 1000000000) {
        throw new ApiError('INVALID_OPENING_BALANCE', 'Opening balance must be 0 or positive.', 400);
    }
    if ($monthlyDuesDefault < 1000 || $monthlyDuesDefault > 100000000) {
        throw new ApiError('INVALID_DUES', 'Monthly dues must be at least Rp1.000.', 400);
    }
    if (!in_array($joinPolicy, ['AUTO_JOIN', 'APPROVAL_REQUIRED'], true)) {
        throw new ApiError('INVALID_JOIN_POLICY', 'Join policy must be AUTO_JOIN or APPROVAL_REQUIRED.', 400);
    }
    if (!in_array($accessMode, ['EQUAL_ACCESS', 'TREASURER_MANAGED'], true)) {
        throw new ApiError('INVALID_ACCESS_MODE', 'Access mode must be EQUAL_ACCESS or TREASURER_MANAGED.', 400);
    }

    return db_transaction_immediate(function (PDO $pdo) use ($user, $name, $cashAccountName, $cashProvider, $openingBalance, $monthlyDuesDefault, $joinPolicy, $cycleStartDay, $accessMode, $paymentInfo): array {
        $now = now_iso();
        $today = jakarta_today();
        $period = jakarta_current_cycle($cycleStartDay);
        $kostId = make_id('kst_');
        $inviteCode = generate_unique_invite_code($pdo);

        $pdo->prepare(
            'INSERT INTO "kosts" (
                "id", "name", "cash_account_name", "cash_provider", "monthly_dues_default",
                "join_policy", "cycle_start_day", "access_mode", "payment_info",
                "invite_code", "invite_enabled", "currency_code", "created_by_user_id",
                "created_at", "updated_at"
            ) VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, 1, \'IDR\', ?, ?, ?)'
        )->execute([
            $kostId,
            mb_substr($name, 0, 80),
            mb_substr($cashAccountName, 0, 80),
            mb_substr($cashProvider, 0, 40),
            $monthlyDuesDefault,
            $joinPolicy,
            $cycleStartDay,
            $accessMode,
            mb_substr($paymentInfo, 0, 200),
            $inviteCode,
            $user['id'],
            $now,
            $now,
        ]);

        // Creator becomes HOST
        $hostMemberId = make_id('mbr_');
        $pdo->prepare(
            'INSERT INTO "kost_members" ("id", "kost_id", "user_id", "display_name", "role", "joined_at", "left_at", "created_at", "updated_at")
             VALUES (?, ?, ?, ?, \'HOST\', ?, NULL, ?, ?)'
        )->execute([
            $hostMemberId,
            $kostId,
            $user['id'],
            $user['displayName'],
            $now,
            $now,
            $now,
        ]);

        // Primary default cash pocket
        $defaultPocketId = make_id('pkt_');
        $pdo->prepare(
            'INSERT INTO "kost_pockets" ("id", "kost_id", "name", "role", "is_default", "sort_order", "created_at", "updated_at")
             VALUES (?, ?, ?, \'DAILY\', 1, 1, ?, ?)'
        )->execute([
            $defaultPocketId,
            $kostId,
            mb_substr($cashAccountName, 0, 60),
            $now,
            $now,
        ]);

        // Initial monthly dues policy
        $policyId = make_id('pol_');
        $pdo->prepare(
            'INSERT INTO "contribution_policies" ("id", "kost_id", "name", "amount_per_member", "effective_from_period", "effective_to_period", "is_active", "created_at", "updated_at")
             VALUES (?, ?, ?, ?, ?, NULL, 1, ?, ?)'
        )->execute([
            $policyId,
            $kostId,
            'Monthly Dues',
            $monthlyDuesDefault,
            $period,
            $now,
            $now,
        ]);

        // Seed 6 clean English editable categories per kost
        $catStmt = $pdo->prepare(
            'INSERT INTO "expense_categories" ("id", "kost_id", "slug", "name", "color", "is_active", "sort_order", "created_at", "updated_at")
             VALUES (?, ?, ?, ?, ?, 1, ?, ?, ?)'
        );
        foreach (DEFAULT_KOST_CATEGORIES as $cat) {
            $catStmt->execute([make_id('cat_'), $kostId, $cat['slug'], $cat['name'], $cat['color'], $cat['sort'], $now, $now]);
        }

        // Opening Balance entry if > 0
        if ($openingBalance > 0) {
            $pdo->prepare(
                'INSERT INTO "cash_movements" (
                    "id", "kost_id", "pocket_id", "direction", "category", "amount", "status",
                    "occurred_at", "occurred_date", "description", "actor_member_id", "idempotency_key", "created_at"
                ) VALUES (?, ?, ?, \'IN\', \'OPENING_BALANCE\', ?, \'CONFIRMED\', ?, ?, ?, ?, ?, ?)'
            )->execute([
                make_id('cmv_'),
                $kostId,
                $defaultPocketId,
                $openingBalance,
                $now,
                $today,
                'Opening cash balance',
                $hostMemberId,
                'OPENING:' . $kostId,
                $now,
            ]);
        }

        // Issue current period charge for Host so dashboard & Liquid Vessel start ready
        ensure_member_current_period_charge($pdo, $kostId, $hostMemberId, $period);

        $actor = ['id' => $hostMemberId, 'displayName' => $user['displayName']];
        write_audit_log(
            $pdo,
            $kostId,
            $actor,
            'CREATE_KOST',
            'Kost',
            $kostId,
            "Kost \"{$name}\" created with opening balance " . format_rupiah($openingBalance) . " and dues " . format_rupiah($monthlyDuesDefault) . "/mo.",
            ['openingBalance' => $openingBalance, 'monthlyDuesDefault' => $monthlyDuesDefault, 'joinPolicy' => $joinPolicy, 'cycleStartDay' => $cycleStartDay, 'accessMode' => $accessMode]
        );

        $kost = get_kost_by_id($kostId);
        set_active_kost_cookie($kostId);
        return ['kost' => $kost, 'memberId' => $hostMemberId, 'role' => 'HOST'];
    });
}

function join_kost_by_code(array $user, string $rawInviteCode): array
{
    $code = strtoupper(trim($rawInviteCode));
    if ($code === '') {
        throw new ApiError('INVALID_INVITE_CODE', 'Masukkan kode undangan kost terlebih dahulu.', 400);
    }

    return db_transaction_immediate(function (PDO $pdo) use ($user, $code): array {
        $kStmt = $pdo->prepare('SELECT * FROM "kosts" WHERE UPPER("invite_code") = ? LIMIT 1');
        $kStmt->execute([$code]);
        $kostRow = $kStmt->fetch();
        if (!$kostRow) {
            throw new ApiError('INVITE_NOT_FOUND', 'Kode undangan kost tidak ditemukan. Periksa kembali kode dari Host.', 404);
        }
        $kost = format_kost_row($kostRow);

        // Already an active member?
        $mStmt = $pdo->prepare('SELECT * FROM "kost_members" WHERE "kost_id" = ? AND "user_id" = ? LIMIT 1');
        $mStmt->execute([$kost['id'], $user['id']]);
        $existingMember = $mStmt->fetch();

        if ($existingMember && $existingMember['left_at'] === null) {
            set_active_kost_cookie($kost['id']);
            return ['status' => 'ALREADY_MEMBER', 'kost' => $kost, 'message' => 'Kamu sudah terdaftar di kost ini.'];
        }

        if (!$kost['inviteEnabled']) {
            throw new ApiError('INVITE_DISABLED', 'Undangan untuk kost ini sedang dinonaktifkan oleh Host.', 403);
        }

        $now = now_iso();
        $period = jakarta_current_period();

        if ($kost['joinPolicy'] === 'AUTO_JOIN') {
            if ($existingMember) {
                $memberId = (string) $existingMember['id'];
                $pdo->prepare(
                    'UPDATE "kost_members" SET "left_at" = NULL, "role" = \'MEMBER\', "display_name" = ?, "joined_at" = ?, "updated_at" = ? WHERE "id" = ?'
                )->execute([$user['displayName'], $now, $now, $memberId]);
            } else {
                $memberId = make_id('mbr_');
                $pdo->prepare(
                    'INSERT INTO "kost_members" ("id", "kost_id", "user_id", "display_name", "role", "joined_at", "left_at", "created_at", "updated_at")
                     VALUES (?, ?, ?, ?, \'MEMBER\', ?, NULL, ?, ?)'
                )->execute([$memberId, $kost['id'], $user['id'], $user['displayName'], $now, $now, $now]);
            }

            ensure_member_current_period_charge($pdo, $kost['id'], $memberId, $period);

            write_audit_log(
                $pdo,
                $kost['id'],
                ['id' => $memberId, 'displayName' => $user['displayName']],
                'MEMBER_JOINED',
                'KostMember',
                $memberId,
                "{$user['displayName']} bergabung ke kost melalui kode undangan (AUTO_JOIN)."
            );

            set_active_kost_cookie($kost['id']);
            return [
                'status' => 'JOINED',
                'kost' => $kost,
                'memberId' => $memberId,
                'message' => "Berhasil bergabung ke {$kost['name']}!",
            ];
        }

        // APPROVAL_REQUIRED flow
        $reqChk = $pdo->prepare(
            'SELECT * FROM "kost_join_requests" WHERE "kost_id" = ? AND "user_id" = ? AND "status" = \'PENDING\' LIMIT 1'
        );
        $reqChk->execute([$kost['id'], $user['id']]);
        $existingReq = $reqChk->fetch();
        if ($existingReq) {
            return [
                'status' => 'PENDING_APPROVAL',
                'kost' => $kost,
                'requestId' => (string) $existingReq['id'],
                'message' => "Permintaan gabung ke {$kost['name']} masih menunggu persetujuan Host / Co-Host.",
            ];
        }

        $reqId = make_id('req_');
        $pdo->prepare(
            'INSERT INTO "kost_join_requests" ("id", "kost_id", "user_id", "display_name", "email", "status", "created_at")
             VALUES (?, ?, ?, ?, ?, \'PENDING\', ?)'
        )->execute([$reqId, $kost['id'], $user['id'], $user['displayName'], $user['email'], $now]);

        write_audit_log(
            $pdo,
            $kost['id'],
            ['id' => null, 'displayName' => $user['displayName']],
            'JOIN_REQUEST_CREATED',
            'JoinRequest',
            $reqId,
            "{$user['displayName']} ({$user['email']}) mengajukan permintaan gabung ke kost."
        );

        return [
            'status' => 'PENDING_APPROVAL',
            'kost' => $kost,
            'requestId' => $reqId,
            'message' => "Permintaan gabung terkirim! Tunggu persetujuan Host / Co-Host {$kost['name']}.",
        ];
    });
}

function decide_join_request(string $kostId, array $user, string $requestId, string $decision): array
{
    $actor = require_kost_manager($kostId, $user);
    $decision = strtoupper(trim($decision));
    if (!in_array($decision, ['APPROVE', 'REJECT'], true)) {
        throw new ApiError('INVALID_DECISION', 'Keputusan harus APPROVE atau REJECT.', 400);
    }

    return db_transaction_immediate(function (PDO $pdo) use ($kostId, $actor, $requestId, $decision): array {
        $stmt = $pdo->prepare('SELECT * FROM "kost_join_requests" WHERE "id" = ? AND "kost_id" = ? LIMIT 1');
        $stmt->execute([$requestId, $kostId]);
        $req = $stmt->fetch();
        if (!$req) {
            throw new ApiError('REQUEST_NOT_FOUND', 'Permintaan gabung tidak ditemukan.', 404);
        }
        if ($req['status'] !== 'PENDING') {
            throw new ApiError('REQUEST_ALREADY_DECIDED', 'Permintaan ini sudah diproses sebelumnya.', 409);
        }

        $now = now_iso();
        $newStatus = $decision === 'APPROVE' ? 'APPROVED' : 'REJECTED';

        $pdo->prepare(
            'UPDATE "kost_join_requests" SET "status" = ?, "decided_by_member_id" = ?, "decided_at" = ? WHERE "id" = ?'
        )->execute([$newStatus, $actor['id'], $now, $requestId]);

        $memberId = null;
        if ($decision === 'APPROVE') {
            $mStmt = $pdo->prepare('SELECT * FROM "kost_members" WHERE "kost_id" = ? AND "user_id" = ? LIMIT 1');
            $mStmt->execute([$kostId, $req['user_id']]);
            $existingMember = $mStmt->fetch();

            if ($existingMember) {
                $memberId = (string) $existingMember['id'];
                $pdo->prepare(
                    'UPDATE "kost_members" SET "left_at" = NULL, "role" = \'MEMBER\', "display_name" = ?, "joined_at" = ?, "updated_at" = ? WHERE "id" = ?'
                )->execute([$req['display_name'], $now, $now, $memberId]);
            } else {
                $memberId = make_id('mbr_');
                $pdo->prepare(
                    'INSERT INTO "kost_members" ("id", "kost_id", "user_id", "display_name", "role", "joined_at", "left_at", "created_at", "updated_at")
                     VALUES (?, ?, ?, ?, \'MEMBER\', ?, NULL, ?, ?)'
                )->execute([$memberId, $kostId, $req['user_id'], $req['display_name'], $now, $now, $now]);
            }

            ensure_member_current_period_charge($pdo, $kostId, $memberId, jakarta_current_period());

            write_audit_log(
                $pdo,
                $kostId,
                $actor,
                'JOIN_REQUEST_APPROVED',
                'KostMember',
                $memberId,
                "{$actor['displayName']} menyetujui {$req['display_name']} bergabung sebagai MEMBER."
            );
        } else {
            write_audit_log(
                $pdo,
                $kostId,
                $actor,
                'JOIN_REQUEST_REJECTED',
                'JoinRequest',
                $requestId,
                "{$actor['displayName']} menolak permintaan gabung dari {$req['display_name']}."
            );
        }

        return ['status' => $newStatus, 'requestId' => $requestId, 'memberId' => $memberId];
    });
}

function list_kost_members_and_requests(string $kostId, array $user): array
{
    $actor = require_kost_member($kostId, $user);
    $pdo = db();

    $mStmt = $pdo->prepare(
        'SELECT m.*, u."email"
         FROM "kost_members" m
         INNER JOIN "users" u ON u."id" = m."user_id"
         WHERE m."kost_id" = ?
         ORDER BY CASE m."role" WHEN \'HOST\' THEN 1 WHEN \'CO_HOST\' THEN 2 ELSE 3 END, m."joined_at" ASC'
    );
    $mStmt->execute([$kostId]);
    $members = array_map('format_member_row', $mStmt->fetchAll());

    $pendingRequests = [];
    if (in_array($actor['role'], ['HOST', 'CO_HOST'], true)) {
        $rStmt = $pdo->prepare(
            'SELECT * FROM "kost_join_requests" WHERE "kost_id" = ? AND "status" = \'PENDING\' ORDER BY "created_at" ASC'
        );
        $rStmt->execute([$kostId]);
        foreach ($rStmt->fetchAll() as $r) {
            $pendingRequests[] = [
                'id' => (string) $r['id'],
                'userId' => (string) $r['user_id'],
                'displayName' => (string) $r['display_name'],
                'email' => (string) $r['email'],
                'status' => (string) $r['status'],
                'createdAt' => (string) $r['created_at'],
            ];
        }
    }

    return [
        'kost' => get_kost_by_id($kostId),
        'actor' => $actor,
        'members' => $members,
        'pendingRequests' => $pendingRequests,
    ];
}

function update_member_role(string $kostId, array $user, string $targetMemberId, string $newRole): array
{
    $host = require_kost_host($kostId, $user);
    $newRole = strtoupper(trim($newRole));
    if (!in_array($newRole, ['CO_HOST', 'MEMBER'], true)) {
        throw new ApiError('INVALID_ROLE', 'Role anggota hanya dapat diubah antara CO_HOST dan MEMBER.', 400);
    }

    return db_transaction_immediate(function (PDO $pdo) use ($kostId, $host, $targetMemberId, $newRole): array {
        $stmt = $pdo->prepare(
            'SELECT m.*, u."email" FROM "kost_members" m INNER JOIN "users" u ON u."id" = m."user_id"
             WHERE m."id" = ? AND m."kost_id" = ? AND m."left_at" IS NULL LIMIT 1'
        );
        $stmt->execute([$targetMemberId, $kostId]);
        $target = $stmt->fetch();
        if (!$target) {
            throw new ApiError('MEMBER_NOT_FOUND', 'Anggota aktif tidak ditemukan di kost ini.', 404);
        }
        if ($target['role'] === 'HOST') {
            throw new ApiError('CANNOT_DEMOTE_HOST', 'Tidak dapat menurunkan HOST melalui tombol role. Gunakan Transfer Kepemilikan HOST.', 400);
        }

        $oldRole = (string) $target['role'];
        if ($oldRole === $newRole) {
            return format_member_row($target);
        }

        $now = now_iso();
        $pdo->prepare('UPDATE "kost_members" SET "role" = ?, "updated_at" = ? WHERE "id" = ?')
            ->execute([$newRole, $now, $targetMemberId]);

        write_audit_log(
            $pdo,
            $kostId,
            $host,
            'CHANGE_MEMBER_ROLE',
            'KostMember',
            $targetMemberId,
            "{$host['displayName']} mengubah role {$target['display_name']} dari {$oldRole} menjadi {$newRole}.",
            ['oldRole' => $oldRole, 'newRole' => $newRole]
        );

        $target['role'] = $newRole;
        return format_member_row($target);
    });
}

function transfer_kost_host(string $kostId, array $user, string $targetMemberId): array
{
    $host = require_kost_host($kostId, $user);
    if ($host['id'] === $targetMemberId) {
        throw new ApiError('INVALID_TRANSFER', 'Kamu sudah menjadi HOST utama kost ini.', 400);
    }

    return db_transaction_immediate(function (PDO $pdo) use ($kostId, $host, $targetMemberId): array {
        $stmt = $pdo->prepare(
            'SELECT * FROM "kost_members" WHERE "id" = ? AND "kost_id" = ? AND "left_at" IS NULL LIMIT 1'
        );
        $stmt->execute([$targetMemberId, $kostId]);
        $target = $stmt->fetch();
        if (!$target) {
            throw new ApiError('MEMBER_NOT_FOUND', 'Calon HOST baru tidak ditemukan atau sudah tidak aktif.', 404);
        }

        $now = now_iso();
        $pdo->prepare('UPDATE "kost_members" SET "role" = \'CO_HOST\', "updated_at" = ? WHERE "id" = ?')
            ->execute([$now, $host['id']]);
        $pdo->prepare('UPDATE "kost_members" SET "role" = \'HOST\', "updated_at" = ? WHERE "id" = ?')
            ->execute([$now, $targetMemberId]);

        write_audit_log(
            $pdo,
            $kostId,
            $host,
            'TRANSFER_HOST',
            'Kost',
            $kostId,
            "{$host['displayName']} memindahkan kepemilikan HOST kost kepada {$target['display_name']}.",
            ['previousHostId' => $host['id'], 'newHostId' => $targetMemberId]
        );

        return ['newHostMemberId' => $targetMemberId, 'previousHostNewRole' => 'CO_HOST'];
    });
}

function deactivate_kost_member(string $kostId, array $user, string $targetMemberId): array
{
    $host = require_kost_host($kostId, $user);
    if ($host['id'] === $targetMemberId) {
        throw new ApiError('CANNOT_REMOVE_HOST', 'HOST tidak dapat mengeluarkan diri sendiri. Pindahkan kepemilikan HOST terlebih dahulu.', 400);
    }

    return db_transaction_immediate(function (PDO $pdo) use ($kostId, $host, $targetMemberId): array {
        $stmt = $pdo->prepare(
            'SELECT * FROM "kost_members" WHERE "id" = ? AND "kost_id" = ? AND "left_at" IS NULL LIMIT 1'
        );
        $stmt->execute([$targetMemberId, $kostId]);
        $target = $stmt->fetch();
        if (!$target) {
            throw new ApiError('MEMBER_NOT_FOUND', 'Anggota aktif tidak ditemukan.', 404);
        }
        if ($target['role'] === 'HOST') {
            throw new ApiError('CANNOT_REMOVE_HOST', 'Tidak dapat menonaktifkan HOST utama.', 400);
        }

        $now = now_iso();
        $pdo->prepare('UPDATE "kost_members" SET "left_at" = ?, "updated_at" = ? WHERE "id" = ?')
            ->execute([$now, $now, $targetMemberId]);

        write_audit_log(
            $pdo,
            $kostId,
            $host,
            'DEACTIVATE_MEMBER',
            'KostMember',
            $targetMemberId,
            "{$host['displayName']} menonaktifkan anggota {$target['display_name']} (histori transaksi tetap terjaga)."
        );

        return ['memberId' => $targetMemberId, 'leftAt' => $now];
    });
}

function update_kost_settings(string $kostId, array $user, array $input): array
{
    $actor = require_kost_manager($kostId, $user);

    return db_transaction_immediate(function (PDO $pdo) use ($kostId, $actor, $input): array {
        $current = get_kost_by_id($kostId);
        if (!$current) {
            throw new ApiError('KOST_NOT_FOUND', 'Ruang kost tidak ditemukan.', 404);
        }

        $name = isset($input['name']) ? trim((string) $input['name']) : $current['name'];
        $cashAccountName = isset($input['cashAccountName']) ? trim((string) $input['cashAccountName']) : $current['cashAccountName'];
        $cashProvider = isset($input['cashProvider']) ? trim((string) $input['cashProvider']) : $current['cashProvider'];
        $monthlyDuesDefault = isset($input['monthlyDuesDefault']) ? (int) $input['monthlyDuesDefault'] : $current['monthlyDuesDefault'];
        $cycleStartDay = isset($input['cycleStartDay']) ? clamp_cycle_start_day((int) $input['cycleStartDay']) : $current['cycleStartDay'];
        $paymentInfo = array_key_exists('paymentInfo', $input) ? trim((string) $input['paymentInfo']) : $current['paymentInfo'];
        $effectiveFromPeriod = isset($input['effectiveFromPeriod']) && is_valid_period((string) $input['effectiveFromPeriod'])
            ? (string) $input['effectiveFromPeriod']
            : jakarta_current_cycle($cycleStartDay);

        $joinPolicy = $current['joinPolicy'];
        if (isset($input['joinPolicy'])) {
            $requestedPolicy = strtoupper(trim((string) $input['joinPolicy']));
            if (!in_array($requestedPolicy, ['AUTO_JOIN', 'APPROVAL_REQUIRED'], true)) {
                throw new ApiError('INVALID_JOIN_POLICY', 'Invalid join policy.', 400);
            }
            if ($requestedPolicy !== $current['joinPolicy'] && $actor['role'] !== 'HOST') {
                throw new ApiError('HOST_ONLY', 'Only the HOST can change the join policy.', 403);
            }
            $joinPolicy = $requestedPolicy;
        }

        $accessMode = $current['accessMode'];
        if (isset($input['accessMode'])) {
            $requestedAccess = strtoupper(trim((string) $input['accessMode']));
            if (!in_array($requestedAccess, ['EQUAL_ACCESS', 'TREASURER_MANAGED'], true)) {
                throw new ApiError('INVALID_ACCESS_MODE', 'Invalid access mode.', 400);
            }
            if ($requestedAccess !== $current['accessMode'] && $actor['role'] !== 'HOST') {
                throw new ApiError('HOST_ONLY', 'Only the HOST can change the access mode.', 403);
            }
            $accessMode = $requestedAccess;
        }

        if (mb_strlen($name) < 2 || mb_strlen($name) > 80) {
            throw new ApiError('INVALID_NAME', 'Kost name must be between 2 and 80 characters.', 400);
        }
        if ($monthlyDuesDefault < 1000 || $monthlyDuesDefault > 100000000) {
            throw new ApiError('INVALID_DUES', 'Monthly dues must be at least Rp1.000.', 400);
        }

        $now = now_iso();
        $pdo->prepare(
            'UPDATE "kosts"
             SET "name" = ?, "cash_account_name" = ?, "cash_provider" = ?, "monthly_dues_default" = ?,
                 "join_policy" = ?, "cycle_start_day" = ?, "access_mode" = ?, "payment_info" = ?, "updated_at" = ?
             WHERE "id" = ?'
        )->execute([
            mb_substr($name, 0, 80),
            mb_substr($cashAccountName !== '' ? $cashAccountName : 'Main Cash (DANA)', 0, 80),
            mb_substr($cashProvider !== '' ? $cashProvider : 'DANA', 0, 40),
            $monthlyDuesDefault,
            $joinPolicy,
            $cycleStartDay,
            $accessMode,
            mb_substr($paymentInfo, 0, 200),
            $now,
            $kostId,
        ]);

        // If tariff changed, record a new effective policy without mutating historical charges
        if ($monthlyDuesDefault !== $current['monthlyDuesDefault']) {
            $prevEnd = shift_period($effectiveFromPeriod, -1);
            $pdo->prepare(
                'UPDATE "contribution_policies"
                 SET "effective_to_period" = ?, "updated_at" = ?
                 WHERE "kost_id" = ? AND "effective_to_period" IS NULL AND "effective_from_period" < ?'
            )->execute([$prevEnd, $now, $kostId, $effectiveFromPeriod]);

            $existingSamePeriod = $pdo->prepare(
                'SELECT "id" FROM "contribution_policies" WHERE "kost_id" = ? AND "effective_from_period" = ? LIMIT 1'
            );
            $existingSamePeriod->execute([$kostId, $effectiveFromPeriod]);
            $samePolId = $existingSamePeriod->fetchColumn();

            if ($samePolId) {
                $pdo->prepare(
                    'UPDATE "contribution_policies" SET "amount_per_member" = ?, "is_active" = 1, "effective_to_period" = NULL, "updated_at" = ? WHERE "id" = ?'
                )->execute([$monthlyDuesDefault, $now, $samePolId]);
            } else {
                $pdo->prepare(
                    'INSERT INTO "contribution_policies" ("id", "kost_id", "name", "amount_per_member", "effective_from_period", "effective_to_period", "is_active", "created_at", "updated_at")
                     VALUES (?, ?, ?, ?, ?, NULL, 1, ?, ?)'
                )->execute([
                    make_id('pol_'),
                    $kostId,
                    'Iuran Rutin Mulai ' . $effectiveFromPeriod,
                    $monthlyDuesDefault,
                    $effectiveFromPeriod,
                    $now,
                    $now,
                ]);
            }
        }

        write_audit_log(
            $pdo,
            $kostId,
            $actor,
            'UPDATE_KOST_SETTINGS',
            'Kost',
            $kostId,
            "{$actor['displayName']} memperbarui pengaturan kost \"{$name}\" (Tarif: " . format_rupiah($monthlyDuesDefault) . ", Rekening: {$cashAccountName}).",
            ['monthlyDuesDefault' => $monthlyDuesDefault, 'effectiveFromPeriod' => $effectiveFromPeriod, 'joinPolicy' => $joinPolicy]
        );

        return get_kost_by_id($kostId) ?? $current;
    });
}

function manage_kost_invite(string $kostId, array $user, array $input): array
{
    $host = require_kost_host($kostId, $user);

    return db_transaction_immediate(function (PDO $pdo) use ($kostId, $host, $input): array {
        $current = get_kost_by_id($kostId);
        if (!$current) {
            throw new ApiError('KOST_NOT_FOUND', 'Ruang kost tidak ditemukan.', 404);
        }

        $now = now_iso();
        $code = $current['inviteCode'];
        $enabled = $current['inviteEnabled'];
        $notes = [];

        if (!empty($input['regenerate'])) {
            $code = generate_unique_invite_code($pdo);
            $notes[] = "kode baru {$code}";
        }
        if (array_key_exists('inviteEnabled', $input)) {
            $enabled = (bool) $input['inviteEnabled'];
            $notes[] = $enabled ? 'undangan diaktifkan' : 'undangan dinonaktifkan';
        }

        $pdo->prepare(
            'UPDATE "kosts" SET "invite_code" = ?, "invite_enabled" = ?, "updated_at" = ? WHERE "id" = ?'
        )->execute([$code, $enabled ? 1 : 0, $now, $kostId]);

        write_audit_log(
            $pdo,
            $kostId,
            $host,
            'UPDATE_INVITE_CODE',
            'Kost',
            $kostId,
            "{$host['displayName']} memperbarui undangan kost (" . implode(', ', $notes ?: ['tanpa perubahan']) . ")."
        );

        return get_kost_by_id($kostId) ?? $current;
    });
}

// ============================================================================
// Multi-Pocket Management & Internal Pocket Transfers
// ============================================================================

function ensure_default_kost_pocket(PDO $pdo, string $kostId): string
{
    $stmt = $pdo->prepare('SELECT "id" FROM "kost_pockets" WHERE "kost_id" = ? ORDER BY "is_default" DESC, "sort_order" ASC LIMIT 1');
    $stmt->execute([$kostId]);
    $existing = $stmt->fetchColumn();
    if ($existing) {
        return (string) $existing;
    }

    $kStmt = $pdo->prepare('SELECT "cash_account_name" FROM "kosts" WHERE "id" = ? LIMIT 1');
    $kStmt->execute([$kostId]);
    $accName = trim((string) ($kStmt->fetchColumn() ?: 'Main Cash (DANA)'));

    $now = now_iso();
    $pocketId = make_id('pkt_');
    $pdo->prepare(
        'INSERT INTO "kost_pockets" ("id", "kost_id", "name", "role", "is_default", "sort_order", "created_at", "updated_at")
         VALUES (?, ?, ?, \'DAILY\', 1, 1, ?, ?)'
    )->execute([$pocketId, $kostId, mb_substr($accName, 0, 60), $now, $now]);

    return $pocketId;
}

function get_kost_pockets_with_balances(PDO $pdo, string $kostId): array
{
    $defaultPocketId = ensure_default_kost_pocket($pdo, $kostId);

    $pStmt = $pdo->prepare(
        'SELECT * FROM "kost_pockets" WHERE "kost_id" = ? ORDER BY "is_default" DESC, "sort_order" ASC, "created_at" ASC'
    );
    $pStmt->execute([$kostId]);
    $rows = $pStmt->fetchAll();

    // Cash movement deltas per pocket (legacy NULL pocket_id maps to default pocket)
    $cmStmt = $pdo->prepare(
        'SELECT COALESCE("pocket_id", ?) AS "pid",
                COALESCE(SUM(CASE WHEN "direction" = \'IN\' THEN "amount" ELSE -"amount" END), 0) AS "delta"
         FROM "cash_movements"
         WHERE "kost_id" = ? AND "status" = \'CONFIRMED\'
         GROUP BY COALESCE("pocket_id", ?)'
    );
    $cmStmt->execute([$defaultPocketId, $kostId, $defaultPocketId]);
    $balances = [];
    foreach ($cmStmt->fetchAll() as $r) {
        $balances[(string) $r['pid']] = (int) $r['delta'];
    }

    // Internal pocket transfer deltas
    $trStmt = $pdo->prepare('SELECT "from_pocket_id", "to_pocket_id", "amount" FROM "pocket_transfers" WHERE "kost_id" = ?');
    $trStmt->execute([$kostId]);
    foreach ($trStmt->fetchAll() as $tr) {
        $from = (string) $tr['from_pocket_id'];
        $to = (string) $tr['to_pocket_id'];
        $amt = (int) $tr['amount'];
        $balances[$from] = ($balances[$from] ?? 0) - $amt;
        $balances[$to] = ($balances[$to] ?? 0) + $amt;
    }

    $result = [];
    foreach ($rows as $row) {
        $pid = (string) $row['id'];
        $result[] = [
            'id' => $pid,
            'name' => (string) $row['name'],
            'role' => (string) $row['role'],
            'isDefault' => ((int) $row['is_default']) === 1,
            'balance' => $balances[$pid] ?? 0,
        ];
    }
    return $result;
}

function create_kost_pocket(string $kostId, array $user, array $input): array
{
    $actor = require_kost_manager($kostId, $user);
    $name = trim((string) ($input['name'] ?? ''));
    $role = strtoupper(trim((string) ($input['role'] ?? 'DAILY')));
    $openingBalance = max(0, (int) ($input['openingBalance'] ?? 0));
    $isDefault = !empty($input['isDefault']);

    if (mb_strlen($name) < 2 || mb_strlen($name) > 50) {
        throw new ApiError('INVALID_POCKET_NAME', 'Pocket name must be between 2 and 50 characters.', 400);
    }
    if (!in_array($role, ['DAILY', 'RESERVE'], true)) {
        throw new ApiError('INVALID_POCKET_ROLE', 'Pocket role must be DAILY or RESERVE.', 400);
    }
    if ($openingBalance > 1000000000) {
        throw new ApiError('INVALID_AMOUNT', 'Opening balance is out of range.', 400);
    }

    return db_transaction_immediate(function (PDO $pdo) use ($kostId, $actor, $name, $role, $openingBalance, $isDefault): array {
        ensure_default_kost_pocket($pdo, $kostId);
        $now = now_iso();
        $today = jakarta_today();

        if ($isDefault) {
            $pdo->prepare('UPDATE "kost_pockets" SET "is_default" = 0, "updated_at" = ? WHERE "kost_id" = ?')
                ->execute([$now, $kostId]);
        }

        $sortStmt = $pdo->prepare('SELECT COALESCE(MAX("sort_order"), 0) FROM "kost_pockets" WHERE "kost_id" = ?');
        $sortStmt->execute([$kostId]);
        $nextSort = ((int) $sortStmt->fetchColumn()) + 1;

        $pocketId = make_id('pkt_');
        $pdo->prepare(
            'INSERT INTO "kost_pockets" ("id", "kost_id", "name", "role", "is_default", "sort_order", "created_at", "updated_at")
             VALUES (?, ?, ?, ?, ?, ?, ?, ?)'
        )->execute([$pocketId, $kostId, mb_substr($name, 0, 50), $role, $isDefault ? 1 : 0, $nextSort, $now, $now]);

        if ($openingBalance > 0) {
            $pdo->prepare(
                'INSERT INTO "cash_movements" (
                    "id", "kost_id", "pocket_id", "direction", "category", "amount", "status",
                    "occurred_at", "occurred_date", "description", "actor_member_id", "idempotency_key", "created_at"
                ) VALUES (?, ?, ?, \'IN\', \'OPENING_BALANCE\', ?, \'CONFIRMED\', ?, ?, ?, ?, ?, ?)'
            )->execute([
                make_id('cmv_'),
                $kostId,
                $pocketId,
                $openingBalance,
                $now,
                $today,
                "Opening balance ({$name})",
                $actor['id'],
                'OPENING:PKT:' . $pocketId,
                $now,
            ]);
        }

        write_audit_log(
            $pdo,
            $kostId,
            $actor,
            'CREATE_POCKET',
            'KostPocket',
            $pocketId,
            "{$actor['displayName']} created pocket \"{$name}\" ({$role}) with opening " . format_rupiah($openingBalance) . "."
        );

        return ['pockets' => get_kost_pockets_with_balances($pdo, $kostId), 'pocketId' => $pocketId];
    });
}

function update_kost_pocket(string $kostId, array $user, string $pocketId, array $input): array
{
    $actor = require_kost_manager($kostId, $user);

    return db_transaction_immediate(function (PDO $pdo) use ($kostId, $actor, $pocketId, $input): array {
        $stmt = $pdo->prepare('SELECT * FROM "kost_pockets" WHERE "id" = ? AND "kost_id" = ? LIMIT 1');
        $stmt->execute([$pocketId, $kostId]);
        $existing = $stmt->fetch();
        if (!$existing) {
            throw new ApiError('POCKET_NOT_FOUND', 'Pocket not found.', 404);
        }

        $name = isset($input['name']) ? trim((string) $input['name']) : (string) $existing['name'];
        $role = isset($input['role']) ? strtoupper(trim((string) $input['role'])) : (string) $existing['role'];
        $makeDefault = array_key_exists('isDefault', $input) ? (bool) $input['isDefault'] : (((int) $existing['is_default']) === 1);

        if (mb_strlen($name) < 2 || mb_strlen($name) > 50) {
            throw new ApiError('INVALID_POCKET_NAME', 'Pocket name must be between 2 and 50 characters.', 400);
        }
        if (!in_array($role, ['DAILY', 'RESERVE'], true)) {
            throw new ApiError('INVALID_POCKET_ROLE', 'Pocket role must be DAILY or RESERVE.', 400);
        }

        $now = now_iso();
        if ($makeDefault) {
            $pdo->prepare('UPDATE "kost_pockets" SET "is_default" = 0, "updated_at" = ? WHERE "kost_id" = ?')
                ->execute([$now, $kostId]);
        }

        $pdo->prepare(
            'UPDATE "kost_pockets" SET "name" = ?, "role" = ?, "is_default" = ?, "updated_at" = ? WHERE "id" = ?'
        )->execute([mb_substr($name, 0, 50), $role, $makeDefault ? 1 : 0, $now, $pocketId]);

        write_audit_log(
            $pdo,
            $kostId,
            $actor,
            'UPDATE_POCKET',
            'KostPocket',
            $pocketId,
            "{$actor['displayName']} updated pocket \"{$name}\" ({$role})."
        );

        return ['pockets' => get_kost_pockets_with_balances($pdo, $kostId)];
    });
}

function delete_kost_pocket(string $kostId, array $user, string $pocketId): array
{
    $actor = require_kost_manager($kostId, $user);

    return db_transaction_immediate(function (PDO $pdo) use ($kostId, $actor, $pocketId): array {
        $pockets = get_kost_pockets_with_balances($pdo, $kostId);
        if (count($pockets) <= 1) {
            throw new ApiError('LAST_POCKET', 'Cannot delete the last remaining pocket.', 400);
        }

        $target = null;
        $fallbackId = null;
        foreach ($pockets as $p) {
            if ($p['id'] === $pocketId) {
                $target = $p;
            } elseif ($fallbackId === null) {
                $fallbackId = $p['id'];
            }
        }
        if (!$target) {
            throw new ApiError('POCKET_NOT_FOUND', 'Pocket not found.', 404);
        }
        if ($target['balance'] !== 0) {
            throw new ApiError('POCKET_NON_ZERO', 'Transfer the remaining balance (' . format_rupiah($target['balance']) . ') out before deleting this pocket.', 400);
        }

        $now = now_iso();
        // Reassign any zero-sum historical cash_movements or transfers cleanly
        $pdo->prepare('UPDATE "cash_movements" SET "pocket_id" = ? WHERE "kost_id" = ? AND "pocket_id" = ?')
            ->execute([$fallbackId, $kostId, $pocketId]);
        $pdo->prepare('DELETE FROM "pocket_transfers" WHERE "kost_id" = ? AND ("from_pocket_id" = ? OR "to_pocket_id" = ?)')
            ->execute([$kostId, $pocketId, $pocketId]);
        $pdo->prepare('DELETE FROM "kost_pockets" WHERE "id" = ? AND "kost_id" = ?')
            ->execute([$pocketId, $kostId]);

        if ($target['isDefault'] && $fallbackId !== null) {
            $pdo->prepare('UPDATE "kost_pockets" SET "is_default" = 1, "updated_at" = ? WHERE "id" = ?')
                ->execute([$now, $fallbackId]);
        }

        write_audit_log(
            $pdo,
            $kostId,
            $actor,
            'DELETE_POCKET',
            'KostPocket',
            $pocketId,
            "{$actor['displayName']} deleted pocket \"{$target['name']}\"."
        );

        return ['pockets' => get_kost_pockets_with_balances($pdo, $kostId)];
    });
}

function record_pocket_transfer(string $kostId, array $user, array $input): array
{
    $actor = require_kost_member($kostId, $user);
    $fromPocketId = trim((string) ($input['fromPocketId'] ?? ''));
    $toPocketId = trim((string) ($input['toPocketId'] ?? ''));
    $amount = (int) ($input['amount'] ?? 0);
    $occurredDate = trim((string) ($input['occurredDate'] ?? jakarta_today()));
    $note = trim((string) ($input['note'] ?? ''));

    if ($fromPocketId === '' || $toPocketId === '' || $fromPocketId === $toPocketId) {
        throw new ApiError('INVALID_POCKETS', 'Choose two different pockets for transfer.', 400);
    }
    if ($amount <= 0) {
        throw new ApiError('INVALID_AMOUNT', 'Transfer amount must be positive.', 400);
    }
    if (!is_valid_date_ymd($occurredDate)) {
        $occurredDate = jakarta_today();
    }

    return db_transaction_immediate(function (PDO $pdo) use ($kostId, $actor, $fromPocketId, $toPocketId, $amount, $occurredDate, $note): array {
        $pockets = get_kost_pockets_with_balances($pdo, $kostId);
        $byId = [];
        foreach ($pockets as $p) {
            $byId[$p['id']] = $p;
        }
        if (!isset($byId[$fromPocketId]) || !isset($byId[$toPocketId])) {
            throw new ApiError('POCKET_NOT_FOUND', 'One of the selected pockets was not found.', 404);
        }
        if ($byId[$fromPocketId]['balance'] < $amount) {
            throw new ApiError('INSUFFICIENT_CASH', 'Insufficient balance in ' . $byId[$fromPocketId]['name'] . '.', 400);
        }

        $now = now_iso();
        $transferId = make_id('trf_');
        $pdo->prepare(
            'INSERT INTO "pocket_transfers" (
                "id", "kost_id", "from_pocket_id", "to_pocket_id", "amount", "occurred_date", "note", "actor_member_id", "created_at"
            ) VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?)'
        )->execute([
            $transferId,
            $kostId,
            $fromPocketId,
            $toPocketId,
            $amount,
            $occurredDate,
            $note !== '' ? mb_substr($note, 0, 200) : null,
            $actor['id'],
            $now,
        ]);

        write_audit_log(
            $pdo,
            $kostId,
            $actor,
            'POCKET_TRANSFER',
            'PocketTransfer',
            $transferId,
            "{$actor['displayName']} moved " . format_rupiah($amount) . " from {$byId[$fromPocketId]['name']} to {$byId[$toPocketId]['name']}."
        );

        return [
            'transferId' => $transferId,
            'pockets' => get_kost_pockets_with_balances($pdo, $kostId),
        ];
    });
}
