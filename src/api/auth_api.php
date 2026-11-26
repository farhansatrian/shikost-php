<?php
declare(strict_types=1);

function handle_api_error(Throwable $e): never
{
    if ($e instanceof ApiError) {
        json_response(['error' => $e->errorCode, 'message' => $e->getMessage()], $e->httpStatus);
    }
    if ($e instanceof InvalidArgumentException) {
        json_response(['error' => 'INVALID_INPUT', 'message' => $e->getMessage()], 400);
    }
    $msg = is_production() ? 'Terjadi kesalahan internal server.' : $e->getMessage();
    json_response(['error' => 'INTERNAL_ERROR', 'message' => $msg], 500);
}

function handle_auth_me(): never
{
    $user = get_shikost_user();
    if (!$user) {
        json_response(['user' => null, 'kosts' => [], 'pendingRequests' => []]);
    }
    json_response([
        'user' => $user,
        'kosts' => get_user_kosts($user['id']),
        'pendingRequests' => get_user_pending_join_requests($user['id']),
    ]);
}

function handle_auth_shizuku_login(): never
{
    assert_same_origin_request();
    $body = read_json_body();
    $email = (string) ($body['email'] ?? '');
    $password = (string) ($body['password'] ?? '');

    $result = shizuku_proxy_login($email, $password);
    if (!$result['ok']) {
        json_response(['error' => $result['error']], (int) $result['status']);
    }

    $user = $result['user'];
    json_response([
        'user' => $user,
        'kosts' => get_user_kosts($user['id']),
        'pendingRequests' => get_user_pending_join_requests($user['id']),
    ], 200);
}

function handle_auth_shizuku_register(): never
{
    assert_same_origin_request();
    $body = read_json_body();
    $email = (string) ($body['email'] ?? '');
    $displayName = (string) ($body['displayName'] ?? '');
    $password = (string) ($body['password'] ?? '');

    $result = shizuku_proxy_register($email, $displayName, $password);
    if (!$result['ok']) {
        json_response(['error' => $result['error']], (int) $result['status']);
    }

    $user = $result['user'];
    json_response([
        'user' => $user,
        'kosts' => get_user_kosts($user['id']),
        'pendingRequests' => get_user_pending_join_requests($user['id']),
    ], 201);
}

/**
 * Exchanges a #shizuku_token=<jwt> returned by SHIZUKU Google OAuth callback
 * by verifying it server-side against GET ${SHIZUKU_API_URL}/api/ecosystem/me.
 */
function handle_auth_shizuku_exchange(): never
{
    assert_same_origin_request();
    $body = read_json_body();
    $token = trim((string) ($body['token'] ?? get_bearer_token() ?? ''));
    if ($token === '') {
        json_response(['error' => 'TOKEN_REQUIRED', 'message' => 'Token SHIZUKU ID tidak ditemukan.'], 400);
    }

    $verified = shizuku_verify_token($token);
    if (!$verified) {
        json_response(['error' => 'INVALID_SHIZUKU_TOKEN', 'message' => 'Token SHIZUKU ID tidak valid atau kedaluwarsa.'], 401);
    }

    $localUser = upsert_local_user_from_shizuku($verified);
    issue_shikost_session($localUser);

    json_response([
        'user' => $localUser,
        'kosts' => get_user_kosts($localUser['id']),
        'pendingRequests' => get_user_pending_join_requests($localUser['id']),
    ], 200);
}

function handle_auth_logout(): never
{
    assert_same_origin_request();
    clear_shikost_session();
    json_response(['ok' => true]);
}

/**
 * Strictly local-dev-only offline simulator when APP_ENV="development" AND DEV_LOCAL_AUTH="true".
 * Returns 404 in production so it can never be abused on live hosting.
 */
function handle_auth_dev_login(): never
{
    if (!is_dev_local_auth_enabled()) {
        json_response(['error' => 'NOT_FOUND'], 404);
    }
    assert_same_origin_request();
    $body = read_json_body();
    $email = strtolower(trim((string) ($body['email'] ?? '')));
    $displayName = trim((string) ($body['displayName'] ?? ''));

    if ($email === '' || !filter_var($email, FILTER_VALIDATE_EMAIL)) {
        json_response(['error' => 'INVALID_EMAIL'], 400);
    }
    if ($displayName === '') {
        $displayName = explode('@', $email)[0] ?: 'Dev User';
    }

    $localUser = upsert_local_user_from_shizuku([
        'id' => 'dev_' . substr(hash('sha256', $email), 0, 16),
        'email' => $email,
        'displayName' => $displayName,
        'createdAt' => now_iso(),
    ]);
    issue_shikost_session($localUser);

    json_response([
        'user' => $localUser,
        'kosts' => get_user_kosts($localUser['id']),
        'pendingRequests' => get_user_pending_join_requests($localUser['id']),
    ], 200);
}
