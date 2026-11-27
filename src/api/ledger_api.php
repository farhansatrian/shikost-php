<?php
declare(strict_types=1);

function handle_workspace_get(string $kostId): never
{
    $user = require_auth_user();
    $period = trim((string) ($_GET['period'] ?? jakarta_current_period()));
    try {
        $snapshot = get_kost_workspace_snapshot($kostId, $user, $period);
        set_active_kost_cookie($kostId);
        json_response($snapshot);
    } catch (Throwable $e) {
        handle_api_error($e);
    }
}

function handle_charges_generate_post(string $kostId): never
{
    $user = require_auth_user();
    $body = read_json_body();
    $period = trim((string) ($body['period'] ?? jakarta_current_period()));
    try {
        json_response(generate_period_regular_charges($kostId, $user, $period), 201);
    } catch (Throwable $e) {
        handle_api_error($e);
    }
}

function handle_charges_additional_post(string $kostId): never
{
    $user = require_auth_user();
    try {
        json_response(create_period_additional_charges($kostId, $user, read_json_body()), 201);
    } catch (Throwable $e) {
        handle_api_error($e);
    }
}

function handle_payments_post(string $kostId): never
{
    $user = require_auth_user();
    try {
        json_response(record_contribution_payment($kostId, $user, read_json_body()), 201);
    } catch (Throwable $e) {
        handle_api_error($e);
    }
}

function handle_payment_confirm_post(string $kostId, string $paymentId): never
{
    $user = require_auth_user();
    try {
        json_response(confirm_pending_payment($kostId, $user, $paymentId));
    } catch (Throwable $e) {
        handle_api_error($e);
    }
}

function handle_expenses_post(string $kostId): never
{
    $user = require_auth_user();
    try {
        json_response(record_expense($kostId, $user, read_json_body()), 201);
    } catch (Throwable $e) {
        handle_api_error($e);
    }
}

function handle_expense_confirm_post(string $kostId, string $expenseId): never
{
    $user = require_auth_user();
    try {
        json_response(confirm_pending_expense($kostId, $user, $expenseId));
    } catch (Throwable $e) {
        handle_api_error($e);
    }
}

function handle_expense_void_post(string $kostId, string $expenseId): never
{
    $user = require_auth_user();
    $body = read_json_body();
    try {
        json_response(void_expense($kostId, $user, $expenseId, (string) ($body['reason'] ?? '')));
    } catch (Throwable $e) {
        handle_api_error($e);
    }
}

function handle_categories_post(string $kostId): never
{
    $user = require_auth_user();
    $body = read_json_body();
    try {
        json_response([
            'category' => create_expense_category($kostId, $user, (string) ($body['name'] ?? ''), (string) ($body['color'] ?? '#745bc7')),
        ], 201);
    } catch (Throwable $e) {
        handle_api_error($e);
    }
}

function handle_category_patch(string $kostId, string $categoryId): never
{
    $user = require_auth_user();
    $body = read_json_body();
    try {
        json_response(['category' => update_expense_category($kostId, $user, $categoryId, $body)]);
    } catch (Throwable $e) {
        handle_api_error($e);
    }
}

function handle_category_delete(string $kostId, string $categoryId): never
{
    $user = require_auth_user();
    try {
        json_response(delete_expense_category($kostId, $user, $categoryId));
    } catch (Throwable $e) {
        handle_api_error($e);
    }
}

function handle_series_get(string $kostId): never
{
    $user = require_auth_user();
    $period = trim((string) ($_GET['period'] ?? jakarta_current_period()));
    $months = max(1, min(12, (int) ($_GET['months'] ?? 6)));
    try {
        require_kost_member($kostId, $user);
        json_response(['series' => get_kost_cashflow_series($kostId, $period, $months)]);
    } catch (Throwable $e) {
        handle_api_error($e);
    }
}

function handle_reimbursement_settle_post(string $kostId, string $reimbursementId): never
{
    $user = require_auth_user();
    try {
        json_response(settle_reimbursement($kostId, $user, $reimbursementId, read_json_body()), 201);
    } catch (Throwable $e) {
        handle_api_error($e);
    }
}

function handle_budgets_put(string $kostId): never
{
    $user = require_auth_user();
    try {
        json_response(['budget' => upsert_monthly_budget($kostId, $user, read_json_body())]);
    } catch (Throwable $e) {
        handle_api_error($e);
    }
}

function handle_reconcile_post(string $kostId): never
{
    $user = require_auth_user();
    $body = read_json_body();
    if (!isset($body['reportedBalance']) || !is_numeric($body['reportedBalance'])) {
        json_response(['error' => 'INVALID_AMOUNT', 'message' => 'Masukkan nominal saldo aktual rekening kas.'], 400);
    }
    try {
        json_response(reconcile_cash_balance($kostId, $user, (int) round((float) $body['reportedBalance'])));
    } catch (Throwable $e) {
        handle_api_error($e);
    }
}

function handle_adjustments_post(string $kostId): never
{
    $user = require_auth_user();
    try {
        json_response(record_cash_adjustment($kostId, $user, read_json_body()), 201);
    } catch (Throwable $e) {
        handle_api_error($e);
    }
}

function handle_report_csv_export(string $kostId): never
{
    $user = require_auth_user();
    $period = trim((string) ($_GET['period'] ?? jakarta_current_period()));
    $type = trim((string) ($_GET['type'] ?? 'cash-ledger'));
    if (!in_array($type, ['cash-ledger', 'expenses', 'contributions'], true)) {
        $type = 'cash-ledger';
    }
    try {
        require_kost_member($kostId, $user);
        $csv = build_report_csv($kostId, $period, $type);
        csv_response($csv['filename'], $csv['headers'], $csv['rows']);
    } catch (Throwable $e) {
        handle_api_error($e);
    }
}

function handle_audit_get(string $kostId): never
{
    $user = require_auth_user();
    $page = max(1, (int) ($_GET['page'] ?? 1));
    $perPage = max(5, min(50, (int) ($_GET['perPage'] ?? 25)));
    try {
        require_kost_member($kostId, $user);
        json_response(get_paginated_audit_logs($kostId, $page, $perPage));
    } catch (Throwable $e) {
        handle_api_error($e);
    }
}
