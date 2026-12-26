<?php
/*
 * Teacher Enterprise Module: sessions, security headers, CSRF tokens,
 * rate limits, encryption of bank details, safe redirects and uploads.
 */
declare(strict_types=1);
if (PHP_SAPI !== 'cli' && isset($_SERVER['SCRIPT_FILENAME']) && realpath((string) $_SERVER['SCRIPT_FILENAME']) === __FILE__) {
    http_response_code(404);   // a library file, never a page of its own
    exit;
}

/* Starts the PHP session safely. With the 'session' and 'callback' adapters
 * the portal's own session is reused; the module keeps its data under
 * $_SESSION['tm']. The callback file is loaded first, so it can register the
 * portal's session handler or start the portal's session itself. */
function tm_session_start(): void
{
    if (session_status() === PHP_SESSION_ACTIVE) {
        tm_session_idle_check();
        return;
    }
    if (tm_is_cli() && !getenv('TM_CLI_SESSION')) {
        $_SESSION = $_SESSION ?? [];
        return;
    }
    $adapter = (string) tm_config('auth.adapter', 'standalone');
    if ($adapter === 'callback') {
        tm_load_auth_callback_file();
        // A portal with several sessions (say one for admins, one for students)
        // names a function in its callback file that opens the right one.
        $opener = (string) tm_config('auth.session_opener', '');
        if ($opener !== '' && function_exists($opener) && session_status() !== PHP_SESSION_ACTIVE) {
            $opener();
        }
        if (session_status() === PHP_SESSION_ACTIVE) {
            tm_session_idle_check();
            return;
        }
    }
    $name = in_array($adapter, ['session', 'callback'], true)
        ? (string) tm_config('auth.session.session_name', 'PHPSESSID')
        : (string) tm_config('session.name', 'tm_session');
    if (preg_match('/^[A-Za-z0-9_]{1,64}$/', $name)) {
        session_name($name);
    }
    $secure = tm_is_https();
    ini_set('session.use_strict_mode', '1');
    ini_set('session.use_only_cookies', '1');
    ini_set('session.cookie_httponly', '1');
    if (PHP_VERSION_ID >= 70300) {
        session_set_cookie_params(['lifetime' => 0, 'path' => '/', 'secure' => $secure, 'httponly' => true, 'samesite' => 'Lax']);
    } else {
        session_set_cookie_params(0, '/; samesite=Lax', '', $secure, true);
    }
    session_start();
    tm_session_idle_check();
}

function tm_load_auth_callback_file(): void
{
    $file = (string) tm_config('auth.callback_file', '');
    if ($file !== '' && is_file($file)) {
        require_once $file;
    }
}

/* The portal's sign-in / sign-out page from the config, or '' when it is not
 * a safe address (a path on this site or an https:// address). */
function tm_portal_url(string $which): string
{
    $url = trim((string) tm_config('auth.portal_' . $which . '_url', ''));
    return preg_match('#^(/(?![/\\\\])|https://)[^\s"\'<>]*$#', $url) ? $url : '';
}

function tm_session_idle_check(): void
{
    if (!isset($_SESSION['tm']) || !is_array($_SESSION['tm'])) {
        $_SESSION['tm'] = [];
    }
    $idle = max(5, (int) tm_config('session.idle_minutes', 60)) * 60;
    $seen = (int) ($_SESSION['tm']['seen'] ?? 0);
    if (!empty($_SESSION['tm']['auth']) && $seen && time() - $seen > $idle) {
        unset($_SESSION['tm']['auth']);
        $_SESSION['tm']['flash'] = ['text' => 'You were signed out after a time without activity.', 'kind' => 'error'];
    }
    $_SESSION['tm']['seen'] = time();
}

function tm_is_https(): bool
{
    return (!empty($_SERVER['HTTPS']) && strtolower((string) $_SERVER['HTTPS']) !== 'off')
        || (string) ($_SERVER['SERVER_PORT'] ?? '') === '443';
}

function tm_security_headers(bool $json): void
{
    if (headers_sent() || tm_is_cli()) {
        return;
    }
    header('X-Content-Type-Options: nosniff');
    header('X-Frame-Options: DENY');
    header('Referrer-Policy: same-origin');
    header('Permissions-Policy: camera=(), microphone=(), geolocation=()');
    header('Cache-Control: no-store, max-age=0');
    if ($json) {
        header("Content-Security-Policy: default-src 'none'; frame-ancestors 'none'");
    } else {
        // A page may allow one payment gateway's checkout script (Razorpay Checkout on the student page).
        $extra = isset($GLOBALS['tm_csp_gateway']) && $GLOBALS['tm_csp_gateway'] === 'razorpay'
            ? ['script' => ' https://checkout.razorpay.com', 'frame' => "; frame-src https://api.razorpay.com https://checkout.razorpay.com", 'connect' => ' https://lumberjack.razorpay.com https://api.razorpay.com']
            : ['script' => '', 'frame' => '', 'connect' => ''];
        header("Content-Security-Policy: default-src 'self'; script-src 'self'" . $extra['script'] . "; style-src 'self'; img-src 'self' data:; "
            . "connect-src 'self'" . $extra['connect'] . "; form-action 'self' https://*.phonepe.com; frame-ancestors 'none'; base-uri 'none'; object-src 'none'" . $extra['frame']);
    }
    if (tm_is_https()) {
        header('Strict-Transport-Security: max-age=31536000');
    }
}

/* ----------------------------------------------------------------------
 * CSRF: one random token per session, sent back as the _csrf field or the
 * X-CSRF-Token header, plus a same-origin check.
 * -------------------------------------------------------------------- */
function tm_csrf_token(): string
{
    if (session_status() !== PHP_SESSION_ACTIVE && !tm_is_cli()) {
        tm_session_start();
    }
    if (empty($_SESSION['tm']['csrf']) || !is_string($_SESSION['tm']['csrf'])) {
        $_SESSION['tm']['csrf'] = tm_random_id(32);
    }
    return $_SESSION['tm']['csrf'];
}

function tm_csrf_check(array $in): void
{
    $sent = (string) ($_SERVER['HTTP_X_CSRF_TOKEN'] ?? ($in['_csrf'] ?? ''));
    $expected = (string) ($_SESSION['tm']['csrf'] ?? '');
    if ($expected === '' || $sent === '' || !hash_equals($expected, $sent)) {
        throw new TmForbidden('The form has expired. Please reload the page and try again.');
    }
    if (!tm_same_origin()) {
        throw new TmForbidden('This request did not come from this website.');
    }
}

function tm_same_origin(): bool
{
    $host = strtolower((string) ($_SERVER['HTTP_HOST'] ?? ''));
    foreach (['HTTP_ORIGIN', 'HTTP_REFERER'] as $header) {
        $value = (string) ($_SERVER[$header] ?? '');
        if ($value === '') {
            continue;
        }
        $parts = parse_url($value);
        $origin = strtolower(($parts['host'] ?? '') . (isset($parts['port']) ? ':' . $parts['port'] : ''));
        return $origin === $host;
    }
    return true;   // neither header: the token alone decides (old browsers, privacy add-ons)
}

/* A redirect target must stay inside this module. */
function tm_safe_redirect(string $target): string
{
    $base = tm_base() . '/';
    if ($target === '' || strpos($target, $base) !== 0 || strpos($target, '//', 1) !== false
        || preg_match('/[\x00-\x1f\\\\]/', $target)) {
        return tm_url('index.php');
    }
    return $target;
}

/* ----------------------------------------------------------------------
 * Rate limits (stored in tm_rate_limits, fixed windows).
 * -------------------------------------------------------------------- */
function tm_rate_hit(string $key, int $windowSeconds, bool $record = true): int
{
    $bucket = hash('sha256', $key);
    $window = intdiv(time(), $windowSeconds) * $windowSeconds;
    if ($record) {
        tm_exec('INSERT INTO tm_rate_limits (bucket, window_start, hits) VALUES (?, ?, 1) ON DUPLICATE KEY UPDATE hits = hits + 1', [$bucket, $window]);
        if (random_int(1, 200) === 1) {
            tm_exec('DELETE FROM tm_rate_limits WHERE window_start < ?', [time() - 2 * 86400]);
        }
    }
    return (int) tm_val('SELECT hits FROM tm_rate_limits WHERE bucket = ? AND window_start = ?', [$bucket, $window]);
}

function tm_rate_limit(string $key, int $max, int $windowSeconds): void
{
    if (tm_rate_hit($key, $windowSeconds) > $max) {
        throw new TmRateLimited('Too many requests. Please wait a little and try again.');
    }
}

function tm_rate_exceeded(string $key, int $max, int $windowSeconds): bool
{
    return tm_rate_hit($key, $windowSeconds, false) >= $max;
}

function tm_client_ip(): string
{
    $ip = (string) ($_SERVER['REMOTE_ADDR'] ?? '');
    return filter_var($ip, FILTER_VALIDATE_IP) ? $ip : '0.0.0.0';
}

function tm_user_agent(): string
{
    return mb_substr(preg_replace('/[\x00-\x1f]/', '', (string) ($_SERVER['HTTP_USER_AGENT'] ?? '')), 0, 255);
}

/* ----------------------------------------------------------------------
 * Secrets: HMAC and AES-256-GCM encryption with keys derived from app_key.
 * -------------------------------------------------------------------- */
function tm_derived_key(string $purpose): string
{
    return hash_hkdf('sha256', tm_app_key(), 32, 'tm:' . $purpose);
}

function tm_hmac(string $data, string $purpose): string
{
    return hash_hmac('sha256', $data, tm_derived_key($purpose));
}

function tm_encrypt(string $plain): string
{
    $iv = random_bytes(12);
    $tag = '';
    $cipher = openssl_encrypt($plain, 'aes-256-gcm', tm_derived_key('encrypt-v1'), OPENSSL_RAW_DATA, $iv, $tag, 'tm', 16);
    if ($cipher === false) {
        throw new RuntimeException('Encryption failed.');
    }
    return 'v1:' . base64_encode($iv . $tag . $cipher);
}

function tm_decrypt(?string $stored): ?string
{
    if (!$stored || strpos($stored, 'v1:') !== 0) {
        return null;
    }
    $raw = base64_decode(substr($stored, 3), true);
    if ($raw === false || strlen($raw) < 29) {
        return null;
    }
    $plain = openssl_decrypt(substr($raw, 28), 'aes-256-gcm', tm_derived_key('encrypt-v1'), OPENSSL_RAW_DATA, substr($raw, 0, 12), substr($raw, 12, 16), 'tm');
    return $plain === false ? null : $plain;
}

function tm_mask(string $value, int $keep = 4): string
{
    $len = strlen($value);
    return $len <= $keep ? $value : str_repeat('•', min(8, $len - $keep)) . substr($value, -$keep);
}

/* ----------------------------------------------------------------------
 * Uploads: only small CSV text files; the file is read where PHP put it
 * and never stored inside the web folder.
 * -------------------------------------------------------------------- */
function tm_checked_csv_upload(string $field): string
{
    $file = $_FILES[$field] ?? null;
    if (!is_array($file) || is_array($file['error'] ?? null)) {
        throw new TmValidationError('Please choose one CSV file.', $field);
    }
    $error = (int) ($file['error'] ?? UPLOAD_ERR_NO_FILE);
    if ($error === UPLOAD_ERR_INI_SIZE || $error === UPLOAD_ERR_FORM_SIZE) {
        throw new TmValidationError('The file is too big.', $field);
    }
    if ($error !== UPLOAD_ERR_OK || !is_uploaded_file((string) $file['tmp_name'])) {
        throw new TmValidationError('The file did not arrive. Please try again.', $field);
    }
    $max = (int) tm_config('uploads.max_csv_bytes', 2097152);
    $size = (int) filesize((string) $file['tmp_name']);
    if ($size <= 0 || $size > $max) {
        throw new TmValidationError('The file must be a CSV file smaller than ' . round($max / 1048576, 1) . ' MB.', $field);
    }
    $ext = strtolower(pathinfo((string) ($file['name'] ?? ''), PATHINFO_EXTENSION));
    if ($ext !== 'csv') {
        throw new TmValidationError('Only .csv files can be uploaded.', $field);
    }
    $head = (string) file_get_contents((string) $file['tmp_name'], false, null, 0, 8192);
    if (strpos($head, "\0") !== false || !mb_check_encoding($head, 'UTF-8') && !mb_check_encoding(substr($head, 0, -4), 'UTF-8')) {
        throw new TmValidationError('The file is not a plain-text UTF-8 CSV file.', $field);
    }
    if (function_exists('finfo_open')) {
        $mime = (string) finfo_file(finfo_open(FILEINFO_MIME_TYPE), (string) $file['tmp_name']);
        if (!in_array($mime, ['text/plain', 'text/csv', 'application/csv', 'text/x-csv', 'application/vnd.ms-excel', 'application/octet-stream', 'text/x-Algol68'], true)) {
            throw new TmValidationError('The file is not a CSV file.', $field);
        }
    }
    return (string) $file['tmp_name'];
}

/* Stops spreadsheet formula injection when a cell is opened in Excel. */
function tm_csv_cell($value): string
{
    $value = (string) $value;
    return preg_match('/^[=+\-@\t\r]/', $value) ? "'" . $value : $value;
}
