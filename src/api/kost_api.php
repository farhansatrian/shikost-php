<?php
declare(strict_types=1);

function handle_kosts_list(): never
{
    $user = require_auth_user();
    json_response([
        'kosts' => get_user_kosts($user['id']),
        'pendingRequests' => get_user_pending_join_requests($user['id']),
    ]);
}

function handle_kosts_create(): never
{
    $user = require_auth_user();
    try {
        $result = create_kost($user, read_json_body());
        json_response($result, 201);
    } catch (Throwable $e) {
        handle_api_error($e);
    }
}

function handle_kosts_preview(): never
{
    $code = trim((string) ($_GET['code'] ?? ''));
    $preview = preview_kost_by_invite_code($code);
    if (!$preview) {
        json_response(['error' => 'INVITE_NOT_FOUND', 'message' => 'Kode undangan tidak ditemukan.'], 404);
    }
    json_response(['kost' => $preview]);
}

function handle_kosts_join(): never
{
    $user = require_auth_user();
    $body = read_json_body();
    try {
        $result = join_kost_by_code($user, (string) ($body['inviteCode'] ?? ''));
        json_response($result, 200);
    } catch (Throwable $e) {
        handle_api_error($e);
    }
}

function handle_kosts_select(): never
{
    $user = require_auth_user();
    $body = read_json_body();
    $kostId = trim((string) ($body['kostId'] ?? ''));
    try {
        require_kost_member($kostId, $user);
        set_active_kost_cookie($kostId);
        json_response(['ok' => true, 'kostId' => $kostId]);
    } catch (Throwable $e) {
        handle_api_error($e);
    }
}

function handle_kost_settings_patch(string $kostId): never
{
    $user = require_auth_user();
    try {
        $updated = update_kost_settings($kostId, $user, read_json_body());
        json_response(['kost' => $updated]);
    } catch (Throwable $e) {
        handle_api_error($e);
    }
}

function handle_kost_invite_post(string $kostId): never
{
    $user = require_auth_user();
    try {
        $updated = manage_kost_invite($kostId, $user, read_json_body());
        json_response(['kost' => $updated]);
    } catch (Throwable $e) {
        handle_api_error($e);
    }
}

function handle_kost_members_get(string $kostId): never
{
    $user = require_auth_user();
    try {
        json_response(list_kost_members_and_requests($kostId, $user));
    } catch (Throwable $e) {
        handle_api_error($e);
    }
}

function handle_kost_member_role_patch(string $kostId, string $memberId): never
{
    $user = require_auth_user();
    $body = read_json_body();
    try {
        $member = update_member_role($kostId, $user, $memberId, (string) ($body['role'] ?? ''));
        json_response(['member' => $member]);
    } catch (Throwable $e) {
        handle_api_error($e);
    }
}

function handle_kost_member_dues_patch(string $kostId, string $memberId): never
{
    $user = require_auth_user();
    try {
        $res = update_member_custom_dues($kostId, $user, $memberId, read_json_body());
        json_response($res);
    } catch (Throwable $e) {
        handle_api_error($e);
    }
}

function handle_kost_member_deactivate_post(string $kostId, string $memberId): never
{
    $user = require_auth_user();
    try {
        $res = deactivate_kost_member($kostId, $user, $memberId);
        json_response($res);
    } catch (Throwable $e) {
        handle_api_error($e);
    }
}

function handle_kost_transfer_host_post(string $kostId): never
{
    $user = require_auth_user();
    $body = read_json_body();
    try {
        $res = transfer_kost_host($kostId, $user, (string) ($body['targetMemberId'] ?? ''));
        json_response($res);
    } catch (Throwable $e) {
        handle_api_error($e);
    }
}

function handle_kost_request_decide_post(string $kostId, string $requestId): never
{
    $user = require_auth_user();
    $body = read_json_body();
    try {
        $res = decide_join_request($kostId, $user, $requestId, (string) ($body['decision'] ?? ''));
        json_response($res);
    } catch (Throwable $e) {
        handle_api_error($e);
    }
}

function handle_kost_pockets_post(string $kostId): never
{
    $user = require_auth_user();
    try {
        json_response(create_kost_pocket($kostId, $user, read_json_body()), 201);
    } catch (Throwable $e) {
        handle_api_error($e);
    }
}

function handle_kost_pocket_patch(string $kostId, string $pocketId): never
{
    $user = require_auth_user();
    try {
        json_response(update_kost_pocket($kostId, $user, $pocketId, read_json_body()));
    } catch (Throwable $e) {
        handle_api_error($e);
    }
}

function handle_kost_pocket_delete(string $kostId, string $pocketId): never
{
    $user = require_auth_user();
    try {
        json_response(delete_kost_pocket($kostId, $user, $pocketId));
    } catch (Throwable $e) {
        handle_api_error($e);
    }
}

function handle_kost_transfer_post(string $kostId): never
{
    $user = require_auth_user();
    try {
        json_response(record_pocket_transfer($kostId, $user, read_json_body()), 201);
    } catch (Throwable $e) {
        handle_api_error($e);
    }
}
