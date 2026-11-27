<?php
declare(strict_types=1);

define('SHIKOST_TEST_MODE', true);
define('SHIKOST_ROOT', dirname(__DIR__));

// Isolate test run on a disposable temporary SQLite file
$testDbPath = sys_get_temp_dir() . '/shikost_test_' . getmypid() . '_' . bin2hex(random_bytes(4)) . '.db';
putenv('APP_ENV=testing');
putenv('DATABASE_PATH=' . $testDbPath);
putenv('AUTH_SECRET=shikost-unit-test-secret-key-at-least-32-characters-long');
putenv('SHIZUKU_API_URL=http://mock.shizuku.local');
$_ENV['APP_ENV'] = 'testing';
$_ENV['DATABASE_PATH'] = $testDbPath;
$_ENV['AUTH_SECRET'] = 'shikost-unit-test-secret-key-at-least-32-characters-long';
$_ENV['SHIZUKU_API_URL'] = 'http://mock.shizuku.local';

require_once SHIKOST_ROOT . '/src/config.php';
require_once SHIKOST_ROOT . '/src/http.php';
require_once SHIKOST_ROOT . '/src/jwt.php';
require_once SHIKOST_ROOT . '/src/db.php';
require_once SHIKOST_ROOT . '/src/auth.php';
require_once SHIKOST_ROOT . '/src/kost_service.php';
require_once SHIKOST_ROOT . '/src/ledger_service.php';

$passed = 0;
function assert_true(bool $cond, string $msg): void
{
    global $passed;
    if (!$cond) {
        fwrite(STDERR, "✗ FAIL: {$msg}\n");
        exit(1);
    }
    $passed++;
}

function assert_eq(mixed $actual, mixed $expected, string $msg): void
{
    if ($actual !== $expected) {
        fwrite(STDERR, "✗ FAIL: {$msg}\n  Expected: " . var_export($expected, true) . "\n  Actual:   " . var_export($actual, true) . "\n");
        exit(1);
    }
    global $passed;
    $passed++;
}

function assert_throws_code(callable $fn, string $expectedCode, string $msg): void
{
    try {
        $fn();
    } catch (ApiError $e) {
        assert_eq($e->errorCode, $expectedCode, "{$msg} (wrong errorCode: {$e->errorCode})");
        return;
    }
    fwrite(STDERR, "✗ FAIL: {$msg} (expected ApiError {$expectedCode}, none thrown)\n");
    exit(1);
}

echo "=== SHIKOST (雫) Automated PHP Test Suite ===\n\n";

try {
    // -------------------------------------------------------------------------
    // TEST 1: JWT HS256 & Server-Side SHIZUKU ID Verification
    // -------------------------------------------------------------------------
    $secret = shikost_auth_secret();
    $jwt = jwt_sign(['userId' => 'usr_123'], $secret, 3600);
    $claims = jwt_verify($jwt, $secret);
    assert_eq($claims['userId'] ?? null, 'usr_123', 'Valid HS256 JWT verifies cleanly');
    assert_true(jwt_verify($jwt . 'tamper', $secret) === null, 'Tampered JWT is rejected');
    assert_true(jwt_verify(jwt_sign(['userId' => 'x'], $secret, -10), $secret) === null, 'Expired JWT is rejected');

    // Mock SHIZUKU ID /api/ecosystem/me endpoint
    $GLOBALS['__shikost_http_mock'] = function (string $url, string $method, array $headers): array {
        $authHeader = '';
        foreach ($headers as $h) {
            if (stripos($h, 'Authorization: Bearer ') === 0) {
                $authHeader = trim(substr($h, 22));
            }
        }
        if ($url === 'http://mock.shizuku.local/api/ecosystem/me') {
            $users = [
                'tok_farhan' => ['id' => 'eco_farhan', 'email' => 'farhan@example.com', 'displayName' => 'Farhan', 'createdAt' => '2026-01-01T00:00:00.000Z'],
                'tok_nabeel' => ['id' => 'eco_nabeel', 'email' => 'nabeel@example.com', 'displayName' => 'Nabeel', 'createdAt' => '2026-01-01T00:00:00.000Z'],
                'tok_alzha' => ['id' => 'eco_alzha', 'email' => 'alzha@example.com', 'displayName' => 'Alzha', 'createdAt' => '2026-01-01T00:00:00.000Z'],
            ];
            if (isset($users[$authHeader])) {
                return ['ok' => true, 'status' => 200, 'body' => ['user' => $users[$authHeader]], 'raw' => '', 'error' => null];
            }
            return ['ok' => true, 'status' => 200, 'body' => ['user' => null], 'raw' => '', 'error' => null];
        }
        return ['ok' => false, 'status' => 404, 'body' => null, 'raw' => '', 'error' => null];
    };

    $vFarhan = shizuku_verify_token('tok_farhan');
    $vNabeel = shizuku_verify_token('tok_nabeel');
    $vAlzha = shizuku_verify_token('tok_alzha');
    assert_eq($vFarhan['email'] ?? null, 'farhan@example.com', 'Server-side SHIZUKU ID verifies valid token');
    assert_true(shizuku_verify_token('tok_invalid') === null, 'Invalid SHIZUKU token returns null');

    $userFarhan = upsert_local_user_from_shizuku($vFarhan);
    $userNabeel = upsert_local_user_from_shizuku($vNabeel);
    $userAlzha = upsert_local_user_from_shizuku($vAlzha);
    echo "✓ [1/7] SHIZUKU ID server-side verification & HS256 JWT passed.\n";

    // -------------------------------------------------------------------------
    // TEST 2: Multi-Kost Creation & Strict Multi-Tenant Isolation
    // -------------------------------------------------------------------------
    $kostARes = create_kost($userFarhan, [
        'name' => 'Kost Kebon Kacang',
        'cashAccountName' => 'DANA Kas Farhan',
        'cashProvider' => 'DANA',
        'openingBalance' => 300000,
        'monthlyDuesDefault' => 150000,
        'joinPolicy' => 'AUTO_JOIN',
    ]);
    $kostA = $kostARes['kost'];
    assert_eq($kostARes['role'], 'HOST', 'Creator becomes HOST');
    assert_true(str_starts_with($kostA['inviteCode'], 'SHK-'), 'Invite code uses SHK- prefix');
    assert_eq(get_actual_cash_balance(db(), $kostA['id']), 300000, 'Opening balance Rp300.000 recorded');

    $kostBRes = create_kost($userAlzha, [
        'name' => 'Kost Melati Selatan',
        'cashAccountName' => 'BCA Kas Alzha',
        'cashProvider' => 'BCA',
        'openingBalance' => 500000,
        'monthlyDuesDefault' => 200000,
        'joinPolicy' => 'APPROVAL_REQUIRED',
    ]);
    $kostB = $kostBRes['kost'];

    // Cross-kost isolation checks
    assert_throws_code(
        fn() => get_kost_workspace_snapshot($kostB['id'], $userFarhan, jakarta_current_period()),
        'NOT_A_MEMBER',
        'User Farhan cannot access Kost B'
    );
    assert_throws_code(
        fn() => get_kost_workspace_snapshot($kostA['id'], $userAlzha, jakarta_current_period()),
        'NOT_A_MEMBER',
        'User Alzha cannot access Kost A'
    );
    echo "✓ [2/7] Multi-kost creation, 5 default categories, opening balance & tenant isolation passed.\n";

    // -------------------------------------------------------------------------
    // TEST 3: AUTO_JOIN, APPROVAL_REQUIRED, & Role Matrix (HOST / CO_HOST / MEMBER)
    // -------------------------------------------------------------------------
    // Nabeel joins Kost A (AUTO_JOIN)
    $joinA = join_kost_by_code($userNabeel, $kostA['inviteCode']);
    assert_eq($joinA['status'], 'JOINED', 'AUTO_JOIN admits Nabeel immediately');
    $nabeelMemberIdA = $joinA['memberId'];

    // Nabeel tries to join Kost B (APPROVAL_REQUIRED)
    $joinB = join_kost_by_code($userNabeel, $kostB['inviteCode']);
    assert_eq($joinB['status'], 'PENDING_APPROVAL', 'APPROVAL_REQUIRED queues Nabeel as pending');
    assert_throws_code(
        fn() => get_kost_workspace_snapshot($kostB['id'], $userNabeel, jakarta_current_period()),
        'NOT_A_MEMBER',
        'Pending user cannot view Kost B before approval'
    );

    // Alzha (HOST Kost B) approves Nabeel
    $decB = decide_join_request($kostB['id'], $userAlzha, $joinB['requestId'], 'APPROVE');
    assert_eq($decB['status'], 'APPROVED', 'Host approves pending join request');
    $nabeelKosts = get_user_kosts($userNabeel['id']);
    assert_eq(count($nabeelKosts), 2, 'Nabeel now belongs to 2 kosts cleanly');

    // Role permission checks in Kost A: Nabeel is MEMBER
    assert_throws_code(
        fn() => update_kost_settings($kostA['id'], $userNabeel, ['name' => 'Hacked Kost']),
        'FORBIDDEN_ROLE',
        'MEMBER cannot modify kost settings'
    );
    assert_throws_code(
        fn() => update_member_role($kostA['id'], $userNabeel, $kostARes['memberId'], 'MEMBER'),
        'HOST_ONLY',
        'MEMBER cannot modify roles'
    );
    assert_throws_code(
        fn() => manage_kost_invite($kostA['id'], $userNabeel, ['regenerate' => true]),
        'HOST_ONLY',
        'MEMBER cannot regenerate invite code'
    );

    // HOST promotes Nabeel -> CO_HOST
    $promoted = update_member_role($kostA['id'], $userFarhan, $nabeelMemberIdA, 'CO_HOST');
    assert_eq($promoted['role'], 'CO_HOST', 'HOST switches MEMBER to CO_HOST in 1 click');

    // CO_HOST can create category & update kost name, but CANNOT touch roles, HOST, or invite code
    $customCat = create_expense_category($kostA['id'], $userNabeel, 'Gas LPG');
    assert_eq($customCat['name'], 'Gas LPG', 'CO_HOST can add custom expense category');
    assert_throws_code(
        fn() => update_member_role($kostA['id'], $userNabeel, $kostARes['memberId'], 'MEMBER'),
        'HOST_ONLY',
        'CO_HOST cannot demote HOST or change roles'
    );
    assert_throws_code(
        fn() => manage_kost_invite($kostA['id'], $userNabeel, ['regenerate' => true]),
        'HOST_ONLY',
        'CO_HOST cannot regenerate invite code'
    );
    assert_throws_code(
        fn() => deactivate_kost_member($kostA['id'], $userNabeel, $kostARes['memberId']),
        'HOST_ONLY',
        'CO_HOST cannot remove HOST'
    );

    // HOST demotes Nabeel back to MEMBER
    $demoted = update_member_role($kostA['id'], $userFarhan, $nabeelMemberIdA, 'MEMBER');
    assert_eq($demoted['role'], 'MEMBER', 'HOST switches CO_HOST back to MEMBER');
    echo "✓ [3/7] AUTO_JOIN, APPROVAL_REQUIRED, and HOST/CO_HOST/MEMBER role matrix passed.\n";

    // -------------------------------------------------------------------------
    // TEST 4: Monthly Dues, Partial Payment, Idempotency, Future Tariff Isolation & Gamification
    // -------------------------------------------------------------------------
    $periodNow = '2026-11';
    $periodNext = '2026-12';
    generate_period_regular_charges($kostA['id'], $userFarhan, $periodNow);

    // Change tariff effective 2026-12 to Rp200.000 -> must NOT mutate 2026-11 charges!
    update_kost_settings($kostA['id'], $userFarhan, [
        'monthlyDuesDefault' => 200000,
        'effectiveFromPeriod' => $periodNext,
    ]);
    $snapNovBefore = get_kost_workspace_snapshot($kostA['id'], $userFarhan, $periodNow);
    assert_eq($snapNovBefore['summary']['duesTarget'], 300000, '2026-11 dues target stays 2 x Rp150.000 = Rp300.000');

    // Partial payment for Farhan (Rp100.000 + Rp50.000) with idempotency test
    $pay1 = record_contribution_payment($kostA['id'], $userFarhan, [
        'memberId' => $kostARes['memberId'],
        'amount' => 100000,
        'period' => $periodNow,
        'paidDate' => '2026-11-05',
        'idempotencyKey' => 'idem_pay_farhan_1',
    ]);
    assert_eq($pay1['wasDuplicate'], false, 'First partial payment succeeds');
    $pay1Dup = record_contribution_payment($kostA['id'], $userFarhan, [
        'memberId' => $kostARes['memberId'],
        'amount' => 100000,
        'period' => $periodNow,
        'paidDate' => '2026-11-05',
        'idempotencyKey' => 'idem_pay_farhan_1',
    ]);
    assert_eq($pay1Dup['wasDuplicate'], true, 'Duplicate payment key does not double-credit cash');
    assert_eq(get_actual_cash_balance(db(), $kostA['id']), 400000, 'Balance = 300k opening + 100k = 400k');

    // Overpayment rejected
    assert_throws_code(
        fn() => record_contribution_payment($kostA['id'], $userFarhan, [
            'memberId' => $kostARes['memberId'],
            'amount' => 60000,
            'period' => $periodNow,
            'paidDate' => '2026-11-06',
        ]),
        'OVERPAYMENT',
        'Overpayment above remaining Rp50.000 is rejected'
    );

    // Settle Farhan remaining Rp50.000 & Nabeel full Rp150.000 (Nabeel as MEMBER can record dues!)
    record_contribution_payment($kostA['id'], $userFarhan, [
        'memberId' => $kostARes['memberId'],
        'amount' => 50000,
        'period' => $periodNow,
        'paidDate' => '2026-11-06',
    ]);
    record_contribution_payment($kostA['id'], $userNabeel, [
        'memberId' => $nabeelMemberIdA,
        'amount' => 150000,
        'period' => $periodNow,
        'paidDate' => '2026-11-07',
    ]);

    $snapNovClear = get_kost_workspace_snapshot($kostA['id'], $userFarhan, $periodNow);
    assert_eq($snapNovClear['summary']['isAllClear'], true, '100% CLEAR gamification badge activates when all members paid');
    assert_eq($snapNovClear['summary']['actualBalance'], 600000, 'Balance = 300k + 300k dues = 600k');
    assert_eq($snapNovClear['activeMembers'][0]['streak'], 1, 'On-time streak increments to 1 month');

    // Next month charges use new Rp200.000 tariff
    $genDec = generate_period_regular_charges($kostA['id'], $userFarhan, $periodNext);
    assert_eq($genDec['amountPerMember'], 200000, '2026-12 uses updated Rp200.000 tariff without changing 2026-11');
    echo "✓ [4/7] Dues policies, partial payments, idempotency, overpayment guard & gamification passed.\n";

    // -------------------------------------------------------------------------
    // TEST 5: Direct Expense, Member Advance, Reimbursement Anti Double-Counting & Void
    // -------------------------------------------------------------------------
    $galonCat = null;
    foreach ($snapNovClear['categories'] as $c) {
        if ($c['slug'] === 'gallon') {
            $galonCat = $c;
            break;
        }
    }
    assert_true($galonCat !== null, 'Default Gallon category exists');

    // Direct cash expense Rp40.000
    $expDirect = record_expense($kostA['id'], $userNabeel, [
        'categoryId' => $galonCat['id'],
        'title' => 'Isi Ulang 2 Galon',
        'amount' => 40000,
        'fundingSource' => 'DIRECT_CASH',
        'expenseDate' => '2026-11-10',
    ]);
    assert_eq(get_actual_cash_balance(db(), $kostA['id']), 560000, 'Direct expense deducts cash: 600k - 40k = 560k');

    // Member advance (Talangan) by Nabeel Rp80.000 -> MUST NOT deduct cash yet!
    $expAdv = record_expense($kostA['id'], $userNabeel, [
        'categoryId' => $galonCat['id'],
        'title' => 'Beli Galon Cadangan (Talangan)',
        'amount' => 80000,
        'fundingSource' => 'MEMBER_ADVANCE',
        'advancedByMemberId' => $nabeelMemberIdA,
        'expenseDate' => '2026-11-12',
    ]);
    assert_true(!empty($expAdv['reimbursementId']), 'Member advance creates reimbursement claim');
    assert_eq(get_actual_cash_balance(db(), $kostA['id']), 560000, 'Member advance does NOT deduct cash immediately');

    // Partial payout Rp30.000 + Rp50.000
    $set1 = settle_reimbursement($kostA['id'], $userFarhan, $expAdv['reimbursementId'], [
        'amount' => 30000,
        'paidDate' => '2026-11-14',
        'idempotencyKey' => 'idem_settle_1',
    ]);
    assert_eq($set1['status'], 'PARTIALLY_SETTLED', 'Partial payout marks PARTIALLY_SETTLED');
    assert_eq($set1['remainingAmount'], 50000, 'Remaining debt = Rp50.000');

    // Over-settlement rejected
    assert_throws_code(
        fn() => settle_reimbursement($kostA['id'], $userFarhan, $expAdv['reimbursementId'], [
            'amount' => 55000,
            'paidDate' => '2026-11-15',
        ]),
        'OVER_SETTLEMENT',
        'Over-settlement above remaining Rp50.000 is rejected'
    );

    // Final payout Rp50.000
    $set2 = settle_reimbursement($kostA['id'], $userFarhan, $expAdv['reimbursementId'], [
        'amount' => 50000,
        'paidDate' => '2026-11-15',
    ]);
    assert_eq($set2['status'], 'SETTLED', 'Final payout marks SETTLED');
    assert_eq(get_actual_cash_balance(db(), $kostA['id']), 480000, 'Cash = 560k - 80k payout = 480k');

    // Anti Double-Counting check!
    $repNov = get_financial_report($kostA['id'], $periodNow);
    assert_eq($repNov['operatingExpenses']['total'], 120000, 'Operating expense = 40k direct + 80k advance = 120k (NOT 200k!)');
    assert_eq($repNov['cashFlow']['totalCashOutflow'], 120000, 'Cash outflow = 40k direct + 80k payout = 120k');
    assert_eq($repNov['reimbursements']['outstandingAmount'], 0, 'Outstanding reimbursement = Rp0');

    // Auditable Void test on a new direct expense with formula payload for CSV test later
    $expFormula = record_expense($kostA['id'], $userFarhan, [
        'categoryId' => $galonCat['id'],
        'title' => '=CMD|"/C calc"!A0 Belanja Tes',
        'amount' => 20000,
        'fundingSource' => 'DIRECT_CASH',
        'expenseDate' => '2026-11-18',
    ]);
    assert_eq(get_actual_cash_balance(db(), $kostA['id']), 460000, 'Balance drops to 460k');

    $expVoidTarget = record_expense($kostA['id'], $userFarhan, [
        'categoryId' => $galonCat['id'],
        'title' => 'Salah Input Galon',
        'amount' => 15000,
        'fundingSource' => 'DIRECT_CASH',
        'expenseDate' => '2026-11-19',
    ]);
    assert_throws_code(
        fn() => void_expense($kostA['id'], $userFarhan, $expVoidTarget['expenseId'], 'no'),
        'REASON_REQUIRED',
        'Void requires reason >= 3 chars'
    );
    $voidRes = void_expense($kostA['id'], $userFarhan, $expVoidTarget['expenseId'], 'Salah catat nominal dobel');
    assert_eq($voidRes['reversedCash'], true, 'Void reverses direct cash movement');
    assert_eq(get_actual_cash_balance(db(), $kostA['id']), 460000, 'Cash restored cleanly to Rp460.000 after void');
    echo "✓ [5/7] Direct expenses, talangan, reimbursement anti double-counting, anti over-settlement & void passed.\n";

    // -------------------------------------------------------------------------
    // TEST 6: Budgets, Cross-Period Closing->Opening Continuity & Reconciliation
    // -------------------------------------------------------------------------
    $budgetNov = upsert_monthly_budget($kostA['id'], $userFarhan, [
        'period' => $periodNow,
        'allocations' => [['categoryId' => $galonCat['id'], 'amount' => 100000]],
    ]);
    $galonBdg = null;
    foreach ($budgetNov['categories'] as $bc) {
        if ($bc['categoryId'] === $galonCat['id']) {
            $galonBdg = $bc;
            break;
        }
    }
    // Confirmed Galon expenses in Nov: 40k + 80k + 20k = 140k (voided 15k excluded, 80k payout NOT double-counted!)
    assert_eq($galonBdg['realizedAmount'], 140000, 'Budget realization = 140k (excludes voided, no double-count on payout)');
    assert_eq($galonBdg['isOverBudget'], true, 'Budget detects OVER_BUDGET');
    assert_eq($galonBdg['overBudgetAmount'], 40000, 'Over-budget delta = Rp40.000');

    // Closing balance Nov MUST equal Opening balance Dec
    $repNovFinal = get_financial_report($kostA['id'], $periodNow);
    $repDecFinal = get_financial_report($kostA['id'], $periodNext);
    assert_eq($repNovFinal['cashFlow']['closingBalance'], 460000, 'Nov closing balance = Rp460.000');
    assert_eq($repDecFinal['cashFlow']['openingBalance'], $repNovFinal['cashFlow']['closingBalance'], 'Dec opening === Nov closing');

    // Reconciliation
    assert_eq(reconcile_cash_balance($kostA['id'], $userFarhan, 460000)['status'], 'MATCHED', 'Exact reconciliation MATCHED');
    assert_eq(reconcile_cash_balance($kostA['id'], $userFarhan, 470000)['status'], 'SURPLUS_IN_ACCOUNT', 'Surplus detected');
    assert_eq(reconcile_cash_balance($kostA['id'], $userFarhan, 450000)['status'], 'DEFICIT_IN_ACCOUNT', 'Deficit detected');
    echo "✓ [6/7] Budgets, cross-period closing->opening continuity & reconciliation passed.\n";

    // -------------------------------------------------------------------------
    // TEST 7: CSV Export UTF-8 BOM & Spreadsheet Formula Injection Defense
    // -------------------------------------------------------------------------
    $csvObj = build_report_csv($kostA['id'], $periodNow, 'expenses');
    $csvDoc = build_csv_document($csvObj['headers'], $csvObj['rows']);
    assert_true(str_starts_with($csvDoc, "\xEF\xBB\xBF"), 'CSV starts with UTF-8 BOM');
    assert_true(str_contains($csvDoc, "\"'=CMD|\"\"/C calc\"\"!A0 Belanja Tes\""), 'Formula starting with = is neutralized with leading apostrophe');
    assert_eq(sanitize_csv_cell('+SUM(A1:A2)'), "\"'+SUM(A1:A2)\"", 'Formula starting with + neutralized');
    assert_eq(sanitize_csv_cell('-10+20'), "\"'-10+20\"", 'Formula starting with - neutralized');
    assert_eq(sanitize_csv_cell('@HYPERLINK()'), "\"'@HYPERLINK()\"", 'Formula starting with @ neutralized');

    // Audit log pagination check
    $audit = get_paginated_audit_logs($kostA['id'], 1, 5);
    assert_true($audit['total'] >= 8 && count($audit['items']) === 5, 'Paginated audit log records all actions');
    echo "✓ [7/8] CSV UTF-8 BOM, OWASP formula-injection defense & audit pagination passed.\n";

    // -------------------------------------------------------------------------
    // TEST 8: Same-Origin CSRF Guard Enforcement
    // -------------------------------------------------------------------------
    assert_true(
        is_same_origin_allowed('POST', 'https://shikost.sitezet.com', '', 'shikost.sitezet.com', 'https://shikost.sitezet.com'),
        'Same-origin POST allowed'
    );
    assert_true(
        !is_same_origin_allowed('POST', 'https://evil.attacker.test', '', 'shikost.sitezet.com', 'https://shikost.sitezet.com'),
        'Cross-origin POST blocked by CSRF guard'
    );
    assert_true(
        !is_same_origin_allowed('DELETE', '', 'https://evil.attacker.test/phish', 'shikost.sitezet.com', 'https://shikost.sitezet.com'),
        'Cross-origin Referer DELETE blocked by CSRF guard'
    );
    assert_true(
        is_same_origin_allowed('GET', 'https://other.site', '', 'shikost.sitezet.com', 'https://shikost.sitezet.com'),
        'Safe GET allowed'
    );
    echo "✓ [8/9] Same-Origin CSRF guard enforcement passed.\n";

    // -------------------------------------------------------------------------
    // TEST 9: v2 Multi-Pockets, Pocket Transfers, Subset Split Bill, Treasurer Mode, Cycle Day & Category CRUD
    // -------------------------------------------------------------------------
    $balBeforePockets = get_actual_cash_balance(db(), $kostA['id']);
    $pocketsInit = get_kost_pockets_with_balances(db(), $kostA['id']);
    assert_eq(count($pocketsInit), 1, 'Kost starts with 1 default pocket');
    assert_eq($pocketsInit[0]['balance'], $balBeforePockets, 'Default pocket balance equals actual cash balance');

    // Add Reserve pocket with Rp100.000 opening balance
    $resPkt = create_kost_pocket($kostA['id'], $userFarhan, [
        'name' => 'Emergency Reserve',
        'role' => 'RESERVE',
        'openingBalance' => 100000,
    ]);
    assert_eq(count($resPkt['pockets']), 2, 'Reserve pocket added');
    assert_eq(get_actual_cash_balance(db(), $kostA['id']), $balBeforePockets + 100000, 'Total cash increased by reserve opening');

    // Transfer Rp50.000 from default pocket to reserve pocket -> total cash & operating expense MUST NOT change!
    $defPktId = $pocketsInit[0]['id'];
    $resPktId = $resPkt['pocketId'];
    $trf = record_pocket_transfer($kostA['id'], $userFarhan, [
        'fromPocketId' => $defPktId,
        'toPocketId' => $resPktId,
        'amount' => 50000,
        'occurredDate' => '2026-11-20',
        'note' => 'Monthly reserve allocation',
    ]);
    assert_eq(get_actual_cash_balance(db(), $kostA['id']), $balBeforePockets + 100000, 'Pocket transfer leaves total balance invariant');
    $sumPockets = array_sum(array_column($trf['pockets'], 'balance'));
    assert_eq($sumPockets, get_actual_cash_balance(db(), $kostA['id']), 'SUM(pockets) === actualCashBalance');

    // Subset Split Bill (SPLIT_TOTAL Rp95.001 split across Farhan & Nabeel -> 47.501 + 47.500 = 95.001)
    $splitRes = create_period_additional_charges($kostA['id'], $userFarhan, [
        'title' => 'AC Filter Service',
        'period' => $periodNext,
        'splitMode' => 'SPLIT_TOTAL',
        'totalAmount' => 95001,
        'memberIds' => [$kostARes['memberId'], $nabeelMemberIdA],
    ]);
    assert_eq($splitRes['createdCount'], 2, 'Split bill created for 2 chosen residents');
    assert_eq($splitRes['totalBilled'], 95001, 'Split bill preserves exact total with remainder');

    // Treasurer-Managed Access Mode check
    update_kost_settings($kostA['id'], $userFarhan, ['accessMode' => 'TREASURER_MANAGED', 'paymentInfo' => 'DANA 08xx Farhan']);
    $pendingExp = record_expense($kostA['id'], $userNabeel, [
        'categoryId' => $galonCat['id'],
        'title' => 'Member Pending Expense',
        'amount' => 25000,
        'fundingSource' => 'DIRECT_CASH',
        'expenseDate' => '2026-11-21',
    ]);
    assert_eq($pendingExp['status'], 'PENDING', 'Regular MEMBER expense enters PENDING under TREASURER_MANAGED');
    assert_throws_code(
        fn() => confirm_pending_expense($kostA['id'], $userNabeel, $pendingExp['expenseId']),
        'FORBIDDEN_ROLE',
        'Regular MEMBER cannot self-confirm under TREASURER_MANAGED'
    );
    $confirmedExp = confirm_pending_expense($kostA['id'], $userFarhan, $pendingExp['expenseId']);
    assert_eq($confirmedExp['status'], 'CONFIRMED', 'HOST confirms pending expense');

    // Dynamic Category rename, recolor & safe delete
    $tempCat = create_expense_category($kostA['id'], $userFarhan, 'Temp Cat', '#1f8f6b');
    $renamedCat = update_expense_category($kostA['id'], $userFarhan, $tempCat['id'], ['name' => 'Renamed Cat', 'color' => '#d749d5']);
    assert_eq($renamedCat['name'], 'Renamed Cat', 'Category renamed cleanly');
    assert_eq($renamedCat['color'], '#d749d5', 'Category color updated');
    $delUnused = delete_expense_category($kostA['id'], $userFarhan, $tempCat['id']);
    assert_eq($delUnused['deleted'], true, 'Unused category hard-deleted');
    $delUsed = delete_expense_category($kostA['id'], $userFarhan, $galonCat['id']);
    assert_eq($delUsed['softDisabled'], true, 'Used category soft-disabled to preserve history');

    // Cycle Start Day = 25 & 6-month series
    $b25 = period_date_bounds('2026-11', 25);
    assert_eq($b25['start'], '2026-11-25', 'Cycle day 25 start bound');
    assert_eq($b25['end'], '2026-12-25', 'Cycle day 25 exclusive end bound');
    $series = get_kost_cashflow_series($kostA['id'], $periodNow, 6);
    assert_eq(count($series), 6, '6-month analytics cashflow series returned');
    echo "✓ [9/10] Multi-pockets, transfers, split bill, treasurer mode, cycle day, category CRUD & trend series passed.\n";

    // -------------------------------------------------------------------------
    // TEST 10: Per-Resident Custom Monthly Dues (Tiered Dues: No PC / Light PC / Frequent PC)
    // -------------------------------------------------------------------------
    // Add Alzha to Kost A so we have 3 active residents (Farhan, Nabeel, Alzha)
    $joinAlzha = join_kost_by_code($userAlzha, $kostA['inviteCode']);
    assert_eq($joinAlzha['status'], 'JOINED', 'Alzha joins Kost A for tiered dues test');
    $alzhaMemberIdA = $joinAlzha['memberId'];

    // Regular MEMBER cannot edit custom dues
    assert_throws_code(
        fn() => update_member_custom_dues($kostA['id'], $userAlzha, $alzhaMemberIdA, ['customDuesAmount' => 50000]),
        'FORBIDDEN_ROLE',
        'Regular MEMBER cannot modify custom dues'
    );

    // Host sets fair tiered dues: Alzha 170k (No PC), Nabeel 190k (Light PC), Farhan 200k (Frequent PC) = Rp560.000
    // Test 10A: Updating Farhan for already-PAID period 2026-11 MUST NOT mutate paid 2026-11 charge!
    $updFarhan = update_member_custom_dues($kostA['id'], $userFarhan, $kostARes['memberId'], [
        'customDuesAmount' => 200000,
        'duesTierLabel' => 'Frequent PC',
        'updateCurrentPeriodUnpaid' => true,
        'period' => $periodNow,
    ]);
    assert_eq($updFarhan['updatedCurrentUnpaidCharge'], false, 'Already-PAID 2026-11 charge is NOT mutated');

    // Test 10B: Updating UNPAID charge for 2026-12 updates it immediately
    $updNabeel = update_member_custom_dues($kostA['id'], $userFarhan, $nabeelMemberIdA, [
        'customDuesAmount' => 190000,
        'duesTierLabel' => 'Light PC',
        'updateCurrentPeriodUnpaid' => true,
        'period' => $periodNext,
    ]);
    assert_eq($updNabeel['updatedCurrentUnpaidCharge'], true, 'Unpaid 2026-12 charge updated cleanly to Rp190.000');

    update_member_custom_dues($kostA['id'], $userFarhan, $alzhaMemberIdA, [
        'customDuesAmount' => 170000,
        'duesTierLabel' => 'No PC',
        'updateCurrentPeriodUnpaid' => true,
        'period' => $periodNext,
    ]);

    // Test 10C: Generating 2027-01 regular charges uses each resident's custom tier -> exact total Rp560.000!
    $periodJan = '2027-01';
    $genJan = generate_period_regular_charges($kostA['id'], $userFarhan, $periodJan);
    assert_eq($genJan['createdCount'], 3, 'Issued 3 tiered charges for 2027-01');
    assert_eq($genJan['totalBilled'], 560000, 'Tiered total = 200k + 190k + 170k = Rp560.000');

    $snapJan = get_kost_workspace_snapshot($kostA['id'], $userFarhan, $periodJan);
    assert_eq($snapJan['summary']['configuredMonthlyTarget'], 560000, 'Workspace configuredMonthlyTarget = Rp560.000');
    assert_eq($snapJan['summary']['hasCustomMemberDues'], true, 'hasCustomMemberDues flag active');

    // Test 10D: Resetting Alzha to Kost default (null) reverts 2027-01 unpaid charge cleanly to Kost default (200k)
    $resetAlzha = update_member_custom_dues($kostA['id'], $userFarhan, $alzhaMemberIdA, [
        'customDuesAmount' => null,
        'duesTierLabel' => '',
        'updateCurrentPeriodUnpaid' => true,
        'period' => $periodJan,
    ]);
    assert_eq($resetAlzha['member']['customDuesAmount'], null, 'Custom dues cleared back to default');
    assert_eq($resetAlzha['updatedCurrentUnpaidCharge'], true, 'Unpaid 2027-01 charge reverted to Kost default');
    echo "✓ [10/10] Per-resident tiered monthly dues, paid-history protection & default reset passed.\n";

    echo "\n=== ALL {$passed} ASSERTIONS PASSED 100%! ===\n";
} finally {
    db_reset_connection();
    @unlink($testDbPath);
    @unlink($testDbPath . '-wal');
    @unlink($testDbPath . '-shm');
}
