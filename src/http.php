<?php
declare(strict_types=1);

function h(string|int|float|null $value): string
{
    return htmlspecialchars((string) ($value ?? ''), ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
}

function now_iso(): string
{
    return gmdate('Y-m-d\TH:i:s.000\Z');
}

function jakarta_tz(): DateTimeZone
{
    static $tz = null;
    if (!$tz instanceof DateTimeZone) {
        $tz = new DateTimeZone('Asia/Jakarta');
    }
    return $tz;
}

function jakarta_now(): DateTimeImmutable
{
    return new DateTimeImmutable('now', jakarta_tz());
}

function jakarta_today(): string
{
    return jakarta_now()->format('Y-m-d');
}

function jakarta_current_period(): string
{
    return jakarta_now()->format('Y-m');
}

function is_valid_period(string $period): bool
{
    return (bool) preg_match('/^\d{4}-(0[1-9]|1[0-2])$/', $period);
}

function is_valid_date_ymd(string $date): bool
{
    if (!preg_match('/^\d{4}-(0[1-9]|1[0-2])-(0[1-9]|[12]\d|3[01])$/', $date)) {
        return false;
    }
    $dt = DateTimeImmutable::createFromFormat('!Y-m-d', $date, jakarta_tz());
    return $dt !== false && $dt->format('Y-m-d') === $date;
}

function shift_period(string $period, int $monthDelta): string
{
    if (!is_valid_period($period)) {
        $period = jakarta_current_period();
    }
    [$y, $m] = array_map('intval', explode('-', $period));
    $total = ($y * 12 + ($m - 1)) + $monthDelta;
    $newY = intdiv($total, 12);
    $newM = ($total % 12) + 1;
    if ($newM <= 0) {
        $newM += 12;
        $newY -= 1;
    }
    return sprintf('%04d-%02d', $newY, $newM);
}

function clamp_cycle_start_day(int $day): int
{
    return max(1, min(28, $day));
}

function period_date_bounds(string $period, int $cycleStartDay = 1): array
{
    if (!is_valid_period($period)) {
        throw new InvalidArgumentException('Period format must be YYYY-MM.');
    }
    $day = clamp_cycle_start_day($cycleStartDay);
    $dd = sprintf('%02d', $day);
    $start = $period . '-' . $dd;
    $end = shift_period($period, 1) . '-' . $dd;
    return ['period' => $period, 'start' => $start, 'end' => $end, 'cycleStartDay' => $day];
}

function jakarta_current_cycle(int $cycleStartDay = 1): string
{
    $day = clamp_cycle_start_day($cycleStartDay);
    $today = jakarta_today();
    $monthKey = substr($today, 0, 7);
    if ($day === 1) {
        return $monthKey;
    }
    $todayDay = (int) substr($today, 8, 2);
    return $todayDay >= $day ? $monthKey : shift_period($monthKey, -1);
}

function format_period_label(string $period, string $locale = 'en', int $cycleStartDay = 1): string
{
    if (!is_valid_period($period)) {
        return $period;
    }
    $day = clamp_cycle_start_day($cycleStartDay);
    $monthsId = [1 => 'Januari', 'Februari', 'Maret', 'April', 'Mei', 'Juni', 'Juli', 'Agustus', 'September', 'Oktober', 'November', 'Desember'];
    $monthsEn = [1 => 'January', 'February', 'March', 'April', 'May', 'June', 'July', 'August', 'September', 'October', 'November', 'December'];
    $shortId = [1 => 'Jan', 'Feb', 'Mar', 'Apr', 'Mei', 'Jun', 'Jul', 'Agu', 'Sep', 'Okt', 'Nov', 'Des'];
    $shortEn = [1 => 'Jan', 'Feb', 'Mar', 'Apr', 'May', 'Jun', 'Jul', 'Aug', 'Sep', 'Oct', 'Nov', 'Dec'];

    if ($day === 1) {
        [$year, $month] = explode('-', $period);
        $m = (int) $month;
        $label = $locale === 'id' ? ($monthsId[$m] ?? $month) : ($monthsEn[$m] ?? $month);
        return $label . ' ' . $year;
    }

    $nextPeriod = shift_period($period, 1);
    [$sY, $sM] = array_map('intval', explode('-', $period));
    [$eY, $eM] = array_map('intval', explode('-', $nextPeriod));
    $sMon = $locale === 'id' ? ($shortId[$sM] ?? (string) $sM) : ($shortEn[$sM] ?? (string) $sM);
    $eMon = $locale === 'id' ? ($shortId[$eM] ?? (string) $eM) : ($shortEn[$eM] ?? (string) $eM);
    $endDay = $day - 1;
    if ($sY === $eY) {
        return "{$day} {$sMon} – {$endDay} {$eMon} {$eY}";
    }
    $sYr = substr((string) $sY, -2);
    $eYr = substr((string) $eY, -2);
    return "{$day} {$sMon} {$sYr} – {$endDay} {$eMon} {$eYr}";
}

function format_rupiah(int $amount): string
{
    $neg = $amount < 0;
    $abs = abs($amount);
    return ($neg ? '-Rp' : 'Rp') . number_format($abs, 0, ',', '.');
}

function make_id(string $prefix = 'id_'): string
{
    return $prefix . base_convert((string) (int) (microtime(true) * 1000), 10, 36) . bin2hex(random_bytes(6));
}

function make_invite_code(): string
{
    // Unambiguous uppercase alphanumeric characters (excludes 0/O, 1/I/L)
    $alphabet = '23456789ABCDEFGHJKMNPQRSTUVWXYZ';
    $len = strlen($alphabet);
    $part = '';
    for ($i = 0; $i < 6; $i++) {
        $part .= $alphabet[random_int(0, $len - 1)];
    }
    return 'SHK-' . $part;
}

function slugify(string $text): string
{
    $clean = strtolower(trim($text));
    $clean = preg_replace('/[^a-z0-9]+/', '-', $clean) ?? '';
    $clean = trim($clean, '-');
    return $clean !== '' ? substr($clean, 0, 50) : 'kategori-' . bin2hex(random_bytes(3));
}

function request_method(): string
{
    return strtoupper($_SERVER['REQUEST_METHOD'] ?? 'GET');
}

function request_path(): string
{
    $uri = $_SERVER['REQUEST_URI'] ?? '/';
    $path = parse_url($uri, PHP_URL_PATH);
    if (!is_string($path) || $path === '') {
        return '/';
    }
    $path = '/' . trim($path, '/');
    return $path === '' ? '/' : $path;
}

function read_json_body(): array
{
    $raw = file_get_contents('php://input');
    if ($raw === false || trim($raw) === '') {
        return [];
    }
    $decoded = json_decode($raw, true);
    return is_array($decoded) ? $decoded : [];
}

function get_authorization_header(): string
{
    if (!empty($_SERVER['HTTP_AUTHORIZATION'])) {
        return (string) $_SERVER['HTTP_AUTHORIZATION'];
    }
    if (!empty($_SERVER['REDIRECT_HTTP_AUTHORIZATION'])) {
        return (string) $_SERVER['REDIRECT_HTTP_AUTHORIZATION'];
    }
    if (function_exists('apache_request_headers')) {
        $headers = apache_request_headers();
        if (is_array($headers)) {
            foreach ($headers as $k => $v) {
                if (strtolower((string) $k) === 'authorization') {
                    return (string) $v;
                }
            }
        }
    }
    return '';
}

function get_bearer_token(): ?string
{
    $auth = trim(get_authorization_header());
    if ($auth !== '' && stripos($auth, 'bearer ') === 0) {
        $token = trim(substr($auth, 7));
        return $token !== '' ? $token : null;
    }
    return null;
}

function is_same_origin_allowed(string $method, string $origin, string $referer, string $expectedHost, string $publicBase): bool
{
    if (in_array(strtoupper($method), ['GET', 'HEAD', 'OPTIONS'], true)) {
        return true;
    }
    $origin = trim($origin);
    if ($origin === '') {
        $referer = trim($referer);
        if ($referer === '') {
            return true;
        }
        $refParts = parse_url($referer);
        if (!is_array($refParts) || empty($refParts['host'])) {
            return false;
        }
        $origin = strtolower((string) ($refParts['scheme'] ?? 'http')) . '://'
            . strtolower((string) $refParts['host'])
            . (isset($refParts['port']) ? ':' . $refParts['port'] : '');
    }

    $expectedHost = strtolower($expectedHost);
    $parsedHost = strtolower((string) (parse_url($origin, PHP_URL_HOST) ?? ''));
    $parsedPort = parse_url($origin, PHP_URL_PORT);
    $originHostPort = $parsedHost . ($parsedPort ? ':' . $parsedPort : '');

    $pubParts = parse_url($publicBase);
    $publicOrigin = '';
    if (is_array($pubParts) && !empty($pubParts['host'])) {
        $publicOrigin = strtolower((string) ($pubParts['scheme'] ?? 'https')) . '://'
            . strtolower((string) $pubParts['host'])
            . (isset($pubParts['port']) ? ':' . $pubParts['port'] : '');
    }

    return $originHostPort === $expectedHost || strtolower($origin) === $publicOrigin;
}

function assert_same_origin_request(): void
{
    $allowed = is_same_origin_allowed(
        request_method(),
        (string) ($_SERVER['HTTP_ORIGIN'] ?? ''),
        (string) ($_SERVER['HTTP_REFERER'] ?? ''),
        (string) ($_SERVER['HTTP_HOST'] ?? ''),
        resolve_public_base_url()
    );
    if (!$allowed) {
        json_response(['error' => 'FORBIDDEN_ORIGIN', 'message' => 'Permintaan lintas origin ditolak (CSRF Guard).'], 403);
    }
}

function json_response(array $data, int $status = 200): never
{
    http_response_code($status);
    header('Content-Type: application/json; charset=utf-8');
    header('Cache-Control: no-store');
    echo json_encode($data, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
    exit;
}

function redirect_to(string $url, int $status = 302): never
{
    http_response_code($status);
    header('Location: ' . $url);
    exit;
}

function set_cookie_safe(
    string $name,
    string $value,
    int $maxAgeSeconds,
    string $path = '/',
    bool $httpOnly = true
): void {
    $opts = [
        'expires' => $maxAgeSeconds > 0 ? time() + $maxAgeSeconds : time() - 3600,
        'path' => $path,
        'secure' => env_bool('COOKIE_SECURE', false),
        'httponly' => $httpOnly,
        'samesite' => 'Lax',
    ];
    if (!headers_sent()) {
        setcookie($name, $value, $opts);
    }
    if ($maxAgeSeconds > 0) {
        $_COOKIE[$name] = $value;
    } else {
        unset($_COOKIE[$name]);
    }
}

/**
 * OWASP Spreadsheet Formula Injection guard:
 * Prefix cells beginning with =, +, -, @, tab, or CR with a single quote.
 */
function sanitize_csv_cell(string|int|float|null $value): string
{
    if ($value === null) {
        return '""';
    }
    if (is_int($value)) {
        return (string) $value;
    }
    if (is_float($value)) {
        return is_finite($value) ? (string) (int) round($value) : '0';
    }
    $raw = (string) $value;
    if (preg_match('/^[\=\+\-\@\t\r]/', $raw) === 1) {
        $raw = "'" . $raw;
    }
    $escaped = str_replace('"', '""', $raw);
    return '"' . $escaped . '"';
}

function build_csv_document(array $headers, array $rows): string
{
    $lines = [];
    $lines[] = implode(',', array_map('sanitize_csv_cell', $headers));
    foreach ($rows as $row) {
        $lines[] = implode(',', array_map('sanitize_csv_cell', $row));
    }
    // UTF-8 BOM so Microsoft Excel / Google Sheets render Indonesian text cleanly
    return "\xEF\xBB\xBF" . implode("\r\n", $lines) . "\r\n";
}

function csv_response(string $filename, array $headers, array $rows): never
{
    $safeName = preg_replace('/[^a-zA-Z0-9._-]/', '_', $filename) ?? 'shikost-report.csv';
    http_response_code(200);
    header('Content-Type: text/csv; charset=utf-8');
    header('Content-Disposition: attachment; filename="' . $safeName . '"');
    header('Cache-Control: no-store');
    echo build_csv_document($headers, $rows);
    exit;
}

/**
 * Lightweight zero-dependency HTTP client for calling SHIZUKU ID APIs (cURL with stream fallback).
 */
function http_json_request(string $url, string $method = 'GET', array $headers = [], ?array $jsonBody = null, int $timeout = 12): array
{
    if (defined('SHIKOST_TEST_MODE') && isset($GLOBALS['__shikost_http_mock']) && is_callable($GLOBALS['__shikost_http_mock'])) {
        return ($GLOBALS['__shikost_http_mock'])($url, $method, $headers, $jsonBody);
    }

    $body = null;
    if ($jsonBody !== null) {
        $body = json_encode($jsonBody, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
        $headers[] = 'Content-Type: application/json';
    }
    $headers[] = 'Accept: application/json';

    if (function_exists('curl_init')) {
        $ch = curl_init($url);
        curl_setopt_array($ch, [
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_CUSTOMREQUEST => $method,
            CURLOPT_TIMEOUT => $timeout,
            CURLOPT_CONNECTTIMEOUT => 6,
            CURLOPT_HTTPHEADER => $headers,
            CURLOPT_FOLLOWLOCATION => false,
        ]);
        if ($body !== null) {
            curl_setopt($ch, CURLOPT_POSTFIELDS, $body);
        }
        $resp = curl_exec($ch);
        $err = curl_error($ch);
        $status = (int) curl_getinfo($ch, CURLINFO_HTTP_CODE);
        curl_close($ch);

        if ($resp === false) {
            return ['ok' => false, 'status' => 0, 'body' => null, 'raw' => '', 'error' => $err ?: 'CURL_ERROR'];
        }
        $decoded = json_decode((string) $resp, true);
        return [
            'ok' => $status >= 200 && $status < 300,
            'status' => $status,
            'body' => is_array($decoded) ? $decoded : null,
            'raw' => (string) $resp,
            'error' => null,
        ];
    }

    $ctx = stream_context_create([
        'http' => [
            'method' => $method,
            'header' => implode("\r\n", $headers),
            'content' => $body ?? '',
            'timeout' => $timeout,
            'ignore_errors' => true,
        ],
    ]);
    $resp = @file_get_contents($url, false, $ctx);
    if ($resp === false) {
        return ['ok' => false, 'status' => 0, 'body' => null, 'raw' => '', 'error' => 'STREAM_ERROR'];
    }
    $status = 0;
    if (isset($http_response_header[0]) && preg_match('/\s(\d{3})\s/', $http_response_header[0], $m)) {
        $status = (int) $m[1];
    }
    $decoded = json_decode((string) $resp, true);
    return [
        'ok' => $status >= 200 && $status < 300,
        'status' => $status,
        'body' => is_array($decoded) ? $decoded : null,
        'raw' => (string) $resp,
        'error' => null,
    ];
}
