<?php
declare(strict_types=1);

const SHIKOST_SESSION_COOKIE = 'shikost_session';
const SHIKOST_ACTIVE_KOST_COOKIE = 'shikost_active_kost';
const SHIZUKU_ECO_SSO_COOKIE = 'shizuku_eco_session';

function shikost_auth_secret(): string
{
    return env_str('AUTH_SECRET', 'shikost-fallback-dev-secret-please-set-auth-secret-in-env-32');
}

/**
 * Verifies a SHIZUKU ID Bearer token directly against GET ${SHIZUKU_API_URL}/api/ecosystem/me.
 * Never trusts client-supplied user claims without server-side confirmation.
 */
function shizuku_verify_token(string $token): ?array
{
    $clean = trim($token);
    if ($clean === '') {
        return null;
    }

    $resp = http_json_request(
        shizuku_api_url() . '/api/ecosystem/me',
        'GET',
        ['Authorization: Bearer ' . $clean]
    );

    if (!$resp['ok'] || !is_array($resp['body'])) {
        return null;
    }

    $user = $resp['body']['user'] ?? null;
    if (!is_array($user) || empty($user['id']) || empty($user['email'])) {
        return null;
    }

    return [
        'id' => (string) $user['id'],
        'email' => strtolower(trim((string) $user['email'])),
        'displayName' => trim((string) ($user['displayName'] ?? '')) ?: explode('@', (string) $user['email'])[0],
        'createdAt' => (string) ($user['createdAt'] ?? now_iso()),
    ];
}

/**
 * Proxies email/password login to SHIZUKU ID, then strictly verifies the issued token via /api/ecosystem/me.
 */
function shizuku_proxy_login(string $email, string $password): array
{
    $email = strtolower(trim($email));
    if ($email === '' || !filter_var($email, FILTER_VALIDATE_EMAIL)) {
        return ['ok' => false, 'status' => 400, 'error' => 'INVALID_EMAIL'];
    }
    if (strlen($password) < 6) {
        return ['ok' => false, 'status' => 400, 'error' => 'SHORT_PASSWORD'];
    }

    $resp = http_json_request(
        shizuku_api_url() . '/api/ecosystem/login',
        'POST',
        [],
        ['email' => $email, 'password' => $password]
    );

    if ($resp['status'] === 0) {
        return ['ok' => false, 'status' => 502, 'error' => 'SHIZUKU_UNREACHABLE'];
    }

    if (!$resp['ok'] || !is_array($resp['body'])) {
        $err = is_array($resp['body']) && !empty($resp['body']['error'])
            ? (string) $resp['body']['error']
            : 'INVALID_CREDENTIALS';
        return ['ok' => false, 'status' => $resp['status'] ?: 401, 'error' => $err];
    }

    $token = (string) ($resp['body']['token'] ?? '');
    if ($token === '') {
        return ['ok' => false, 'status' => 502, 'error' => 'TOKEN_MISSING'];
    }

    $verified = shizuku_verify_token($token);
    if (!$verified) {
        return ['ok' => false, 'status' => 401, 'error' => 'TOKEN_VERIFICATION_FAILED'];
    }

    $localUser = upsert_local_user_from_shizuku($verified);
    issue_shikost_session($localUser);

    return ['ok' => true, 'status' => 200, 'user' => $localUser];
}

/**
 * Proxies account registration to SHIZUKU ID, then strictly verifies the issued token via /api/ecosystem/me.
 */
function shizuku_proxy_register(string $email, string $displayName, string $password): array
{
    $email = strtolower(trim($email));
    $displayName = trim($displayName);

    if ($email === '' || !filter_var($email, FILTER_VALIDATE_EMAIL)) {
        return ['ok' => false, 'status' => 400, 'error' => 'INVALID_EMAIL'];
    }
    if (strlen($password) < 6 || strlen($password) > 128) {
        return ['ok' => false, 'status' => 400, 'error' => 'SHORT_PASSWORD'];
    }

    $payload = ['email' => $email, 'password' => $password];
    if ($displayName !== '') {
        $payload['displayName'] = mb_substr($displayName, 0, 60);
    }

    $resp = http_json_request(
        shizuku_api_url() . '/api/ecosystem/register',
        'POST',
        [],
        $payload
    );

    if ($resp['status'] === 0) {
        return ['ok' => false, 'status' => 502, 'error' => 'SHIZUKU_UNREACHABLE'];
    }

    if (!$resp['ok'] || !is_array($resp['body'])) {
        $err = is_array($resp['body']) && !empty($resp['body']['error'])
            ? (string) $resp['body']['error']
            : 'REGISTER_FAILED';
        return ['ok' => false, 'status' => $resp['status'] ?: 400, 'error' => $err];
    }

    $token = (string) ($resp['body']['token'] ?? '');
    if ($token === '') {
        return ['ok' => false, 'status' => 502, 'error' => 'TOKEN_MISSING'];
    }

    $verified = shizuku_verify_token($token);
    if (!$verified) {
        return ['ok' => false, 'status' => 401, 'error' => 'TOKEN_VERIFICATION_FAILED'];
    }

    $localUser = upsert_local_user_from_shizuku($verified);
    issue_shikost_session($localUser);

    return ['ok' => true, 'status' => 201, 'user' => $localUser];
}

function upsert_local_user_from_shizuku(array $shizukuUser): array
{
    $pdo = db();
    $now = now_iso();
    $shizukuId = (string) $shizukuUser['id'];
    $email = strtolower(trim((string) $shizukuUser['email']));
    $displayName = mb_substr(trim((string) ($shizukuUser['displayName'] ?? '')) ?: (explode('@', $email)[0] ?: 'Penghuni'), 0, 60);

    $stmt = $pdo->prepare('SELECT * FROM "users" WHERE "shizuku_user_id" = ? OR "email" = ? LIMIT 1');
    $stmt->execute([$shizukuId, $email]);
    $existing = $stmt->fetch();

    if ($existing) {
        $upd = $pdo->prepare(
            'UPDATE "users" SET "shizuku_user_id" = ?, "email" = ?, "display_name" = ?, "updated_at" = ? WHERE "id" = ?'
        );
        $upd->execute([$shizukuId, $email, $displayName, $now, $existing['id']]);

        // Keep active member display_name fresh if they haven't customized it differently
        return [
            'id' => (string) $existing['id'],
            'shizukuUserId' => $shizukuId,
            'email' => $email,
            'displayName' => $displayName,
            'createdAt' => (string) $existing['created_at'],
        ];
    }

    $id = make_id('usr_');
    $ins = $pdo->prepare(
        'INSERT INTO "users" ("id", "shizuku_user_id", "email", "display_name", "created_at", "updated_at")
         VALUES (?, ?, ?, ?, ?, ?)'
    );
    $ins->execute([$id, $shizukuId, $email, $displayName, $now, $now]);

    return [
        'id' => $id,
        'shizukuUserId' => $shizukuId,
        'email' => $email,
        'displayName' => $displayName,
        'createdAt' => $now,
    ];
}

function issue_shikost_session(array $localUser): string
{
    $token = jwt_sign([
        'userId' => (string) $localUser['id'],
        'shizukuUserId' => (string) $localUser['shizukuUserId'],
        'email' => (string) $localUser['email'],
        'displayName' => (string) $localUser['displayName'],
    ], shikost_auth_secret(), 60 * 60 * 24 * 14);

    set_cookie_safe(SHIKOST_SESSION_COOKIE, $token, 60 * 60 * 24 * 14, '/', true);
    return $token;
}

function clear_shikost_session(): void
{
    set_cookie_safe(SHIKOST_SESSION_COOKIE, '', 0, '/', true);
    set_cookie_safe(SHIKOST_ACTIVE_KOST_COOKIE, '', 0, '/', true);
}

function set_active_kost_cookie(string $kostId): void
{
    set_cookie_safe(SHIKOST_ACTIVE_KOST_COOKIE, $kostId, 60 * 60 * 24 * 30, '/', true);
}

function get_active_kost_cookie(): string
{
    return trim((string) ($_COOKIE[SHIKOST_ACTIVE_KOST_COOKIE] ?? ''));
}

function get_shikost_user(): ?array
{
    $token = get_bearer_token() ?? ($_COOKIE[SHIKOST_SESSION_COOKIE] ?? null);
    if (is_string($token) && $token !== '') {
        $claims = jwt_verify($token, shikost_auth_secret());
        if ($claims && !empty($claims['userId']) && is_string($claims['userId'])) {
            $stmt = db()->prepare('SELECT * FROM "users" WHERE "id" = ? LIMIT 1');
            $stmt->execute([$claims['userId']]);
            $row = $stmt->fetch();
            if ($row) {
                return [
                    'id' => (string) $row['id'],
                    'shizukuUserId' => (string) $row['shizuku_user_id'],
                    'email' => (string) $row['email'],
                    'displayName' => (string) $row['display_name'],
                    'createdAt' => (string) $row['created_at'],
                ];
            }
        }
    }

    // Seamless cross-subdomain SSO on *.sitezet.com if shizuku_eco_session cookie exists
    $ecoCookie = $_COOKIE[SHIZUKU_ECO_SSO_COOKIE] ?? null;
    if (is_string($ecoCookie) && $ecoCookie !== '') {
        $verified = shizuku_verify_token($ecoCookie);
        if ($verified) {
            $localUser = upsert_local_user_from_shizuku($verified);
            issue_shikost_session($localUser);
            return $localUser;
        }
    }

    return null;
}

function require_auth_user(): array
{
    assert_same_origin_request();
    $user = get_shikost_user();
    if (!$user) {
        json_response(['error' => 'UNAUTHORIZED', 'message' => 'Silakan masuk menggunakan SHIZUKU ID terlebih dahulu.'], 401);
    }
    return $user;
}

function build_google_oauth_start_url(?string $joinCode = null): string
{
    $callback = resolve_public_base_url() . '/';
    if ($joinCode !== null && trim($joinCode) !== '') {
        $callback .= '?join=' . rawurlencode(strtoupper(trim($joinCode)));
    }
    return shizuku_public_url() . '/api/ecosystem/google?redirect=' . rawurlencode($callback);
}
