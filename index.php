<?php
declare(strict_types=1);

require_once __DIR__ . '/src/config.php';
require_once __DIR__ . '/src/http.php';
require_once __DIR__ . '/src/jwt.php';
require_once __DIR__ . '/src/db.php';
require_once __DIR__ . '/src/auth.php';
require_once __DIR__ . '/src/kost_service.php';
require_once __DIR__ . '/src/ledger_service.php';
require_once __DIR__ . '/src/api/auth_api.php';
require_once __DIR__ . '/src/api/kost_api.php';
require_once __DIR__ . '/src/api/ledger_api.php';
require_once __DIR__ . '/src/views/layout.php';
require_once __DIR__ . '/src/views/auth_page.php';
require_once __DIR__ . '/src/views/onboarding_page.php';
require_once __DIR__ . '/src/views/app_page.php';

shikost_load_env();

$method = request_method();
$path = request_path();

// 0. Serve /public static assets when running via PHP built-in server (`php -S 127.0.0.1:8089 index.php`)
if (PHP_SAPI === 'cli-server') {
    $staticCandidate = SHIKOST_ROOT . '/public' . $path;
    if ($path !== '/' && is_file($staticCandidate)) {
        $ext = strtolower(pathinfo($staticCandidate, PATHINFO_EXTENSION));
        $mime = match ($ext) {
            'css' => 'text/css; charset=utf-8',
            'js' => 'application/javascript; charset=utf-8',
            'svg' => 'image/svg+xml',
            'png' => 'image/png',
            'jpg', 'jpeg' => 'image/jpeg',
            'webp' => 'image/webp',
            'ico' => 'image/x-icon',
            default => 'application/octet-stream',
        };
        header('Content-Type: ' . $mime);
        readfile($staticCandidate);
        exit;
    }
}

// 1. Healthcheck
if ($path === '/api/health' && $method === 'GET') {
    try {
        db()->query('SELECT 1');
        json_response([
            'status' => 'ok',
            'app' => 'shikost-php',
            'timestamp' => now_iso(),
        ]);
    } catch (Throwable) {
        json_response(['status' => 'error', 'app' => 'shikost-php'], 500);
    }
}

// 2. Auth API (SHIZUKU ID)
if ($path === '/api/auth/me' && $method === 'GET') {
    handle_auth_me();
}
if ($path === '/api/auth/shizuku/login' && $method === 'POST') {
    handle_auth_shizuku_login();
}
if ($path === '/api/auth/shizuku/register' && $method === 'POST') {
    handle_auth_shizuku_register();
}
if ($path === '/api/auth/shizuku/exchange' && $method === 'POST') {
    handle_auth_shizuku_exchange();
}
if ($path === '/api/auth/logout' && $method === 'POST') {
    handle_auth_logout();
}
if ($path === '/api/auth/dev-login' && $method === 'POST') {
    handle_auth_dev_login();
}

// 3. Multi-Kost API
if ($path === '/api/kosts' && $method === 'GET') {
    handle_kosts_list();
}
if ($path === '/api/kosts' && $method === 'POST') {
    handle_kosts_create();
}
if ($path === '/api/kosts/preview' && $method === 'GET') {
    handle_kosts_preview();
}
if ($path === '/api/kosts/join' && $method === 'POST') {
    handle_kosts_join();
}
if ($path === '/api/kosts/select' && $method === 'POST') {
    handle_kosts_select();
}

// 4. Scoped Kost & Ledger API (/api/kosts/{kostId}/...)
if (preg_match('#^/api/kosts/([^/]+)/workspace$#', $path, $m) && $method === 'GET') {
    handle_workspace_get(rawurldecode($m[1]));
}
if (preg_match('#^/api/kosts/([^/]+)/settings$#', $path, $m) && $method === 'PATCH') {
    handle_kost_settings_patch(rawurldecode($m[1]));
}
if (preg_match('#^/api/kosts/([^/]+)/invite$#', $path, $m) && $method === 'POST') {
    handle_kost_invite_post(rawurldecode($m[1]));
}
if (preg_match('#^/api/kosts/([^/]+)/members$#', $path, $m) && $method === 'GET') {
    handle_kost_members_get(rawurldecode($m[1]));
}
if (preg_match('#^/api/kosts/([^/]+)/members/([^/]+)/role$#', $path, $m) && $method === 'PATCH') {
    handle_kost_member_role_patch(rawurldecode($m[1]), rawurldecode($m[2]));
}
if (preg_match('#^/api/kosts/([^/]+)/members/([^/]+)/deactivate$#', $path, $m) && $method === 'POST') {
    handle_kost_member_deactivate_post(rawurldecode($m[1]), rawurldecode($m[2]));
}
if (preg_match('#^/api/kosts/([^/]+)/transfer-host$#', $path, $m) && $method === 'POST') {
    handle_kost_transfer_host_post(rawurldecode($m[1]));
}
if (preg_match('#^/api/kosts/([^/]+)/requests/([^/]+)/decide$#', $path, $m) && $method === 'POST') {
    handle_kost_request_decide_post(rawurldecode($m[1]), rawurldecode($m[2]));
}
if (preg_match('#^/api/kosts/([^/]+)/charges/generate$#', $path, $m) && $method === 'POST') {
    handle_charges_generate_post(rawurldecode($m[1]));
}
if (preg_match('#^/api/kosts/([^/]+)/charges/additional$#', $path, $m) && $method === 'POST') {
    handle_charges_additional_post(rawurldecode($m[1]));
}
if (preg_match('#^/api/kosts/([^/]+)/payments$#', $path, $m) && $method === 'POST') {
    handle_payments_post(rawurldecode($m[1]));
}
if (preg_match('#^/api/kosts/([^/]+)/payments/([^/]+)/confirm$#', $path, $m) && $method === 'POST') {
    handle_payment_confirm_post(rawurldecode($m[1]), rawurldecode($m[2]));
}
if (preg_match('#^/api/kosts/([^/]+)/expenses$#', $path, $m) && $method === 'POST') {
    handle_expenses_post(rawurldecode($m[1]));
}
if (preg_match('#^/api/kosts/([^/]+)/expenses/([^/]+)/confirm$#', $path, $m) && $method === 'POST') {
    handle_expense_confirm_post(rawurldecode($m[1]), rawurldecode($m[2]));
}
if (preg_match('#^/api/kosts/([^/]+)/expenses/([^/]+)/void$#', $path, $m) && $method === 'POST') {
    handle_expense_void_post(rawurldecode($m[1]), rawurldecode($m[2]));
}
if (preg_match('#^/api/kosts/([^/]+)/categories$#', $path, $m) && $method === 'POST') {
    handle_categories_post(rawurldecode($m[1]));
}
if (preg_match('#^/api/kosts/([^/]+)/categories/([^/]+)$#', $path, $m) && $method === 'PATCH') {
    handle_category_patch(rawurldecode($m[1]), rawurldecode($m[2]));
}
if (preg_match('#^/api/kosts/([^/]+)/reimbursements/([^/]+)/settle$#', $path, $m) && $method === 'POST') {
    handle_reimbursement_settle_post(rawurldecode($m[1]), rawurldecode($m[2]));
}
if (preg_match('#^/api/kosts/([^/]+)/budgets$#', $path, $m) && $method === 'PUT') {
    handle_budgets_put(rawurldecode($m[1]));
}
if (preg_match('#^/api/kosts/([^/]+)/reconcile$#', $path, $m) && $method === 'POST') {
    handle_reconcile_post(rawurldecode($m[1]));
}
if (preg_match('#^/api/kosts/([^/]+)/adjustments$#', $path, $m) && $method === 'POST') {
    handle_adjustments_post(rawurldecode($m[1]));
}
if (preg_match('#^/api/kosts/([^/]+)/reports/export\.csv$#', $path, $m) && $method === 'GET') {
    handle_report_csv_export(rawurldecode($m[1]));
}
if (preg_match('#^/api/kosts/([^/]+)/audit$#', $path, $m) && $method === 'GET') {
    handle_audit_get(rawurldecode($m[1]));
}

// 5. HTML Routes
$user = get_shikost_user();
$joinCode = strtoupper(trim((string) ($_GET['join'] ?? '')));
$oauthError = trim((string) ($_GET['oauthError'] ?? ''));

if ($path === '/login' || $path === '/register') {
    if ($user && $joinCode === '') {
        redirect_to('/');
    }
    $mode = $path === '/register' ? 'register' : 'login';
    render_auth_page($mode, $joinCode, $oauthError);
    exit;
}

if ($path === '/kosts' || $path === '/onboarding') {
    if (!$user) {
        $q = $joinCode !== '' ? '?join=' . rawurlencode($joinCode) : '';
        redirect_to('/login' . $q);
    }
    $userKosts = get_user_kosts($user['id']);
    $pendingReqs = get_user_pending_join_requests($user['id']);
    render_onboarding_page($user, $userKosts, $pendingReqs, $joinCode);
    exit;
}

if ($path === '/') {
    if (!$user) {
        render_auth_page('login', $joinCode, $oauthError);
        exit;
    }

    $userKosts = get_user_kosts($user['id']);
    $pendingReqs = get_user_pending_join_requests($user['id']);

    // If user clicked an invite link (/?join=SHK-XXXX) or has no kosts yet -> show onboarding / join screen
    if ($joinCode !== '' || empty($userKosts)) {
        render_onboarding_page($user, $userKosts, $pendingReqs, $joinCode);
        exit;
    }

    // Resolve active kost from ?kost= query, cookie, or first kost
    $requestedKostId = trim((string) ($_GET['kost'] ?? get_active_kost_cookie()));
    $activeKost = null;
    foreach ($userKosts as $k) {
        if ($k['id'] === $requestedKostId) {
            $activeKost = $k;
            break;
        }
    }
    if (!$activeKost) {
        $activeKost = $userKosts[0];
    }
    set_active_kost_cookie($activeKost['id']);

    $period = trim((string) ($_GET['period'] ?? jakarta_current_period()));
    if (!is_valid_period($period)) {
        $period = jakarta_current_period();
    }

    $snapshot = get_kost_workspace_snapshot($activeKost['id'], $user, $period);
    render_app_page($user, $userKosts, $snapshot);
    exit;
}

http_response_code(404);
header('Content-Type: text/html; charset=utf-8');
echo '<!doctype html><html lang="id"><body style="font-family:monospace;padding:48px;text-align:center;background:#fdf9ff;color:#745bc7"><h1>404 — SHIKOST (雫)</h1><p><a href="/" style="color:#745bc7">Kembali ke Beranda</a></p></body></html>';
