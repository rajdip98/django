<?php
/*
 * Teacher Enterprise Module: bootstrap and shared helpers.
 * Every page, API endpoint and test loads this file first; it loads the
 * other includes. Works on PHP 7.4 and newer.
 */
declare(strict_types=1);
if (PHP_SAPI !== 'cli' && isset($_SERVER['SCRIPT_FILENAME']) && realpath((string) $_SERVER['SCRIPT_FILENAME']) === __FILE__) {
    http_response_code(404);   // a library file, never a page of its own
    exit;
}

if (defined('TM_LOADED')) {
    return;
}
define('TM_LOADED', true);
define('TM_ROOT', dirname(__DIR__));
const TM_VERSION = '1.0.0';

/* ----------------------------------------------------------------------
 * Errors. Handlers turn them into the right HTTP status.
 * -------------------------------------------------------------------- */
/* The module cannot work yet: no database settings, or the tables are not made (not a user error). */
class TmNotReady extends RuntimeException
{
}

class TmError extends RuntimeException
{
    public $status = 400;
    public $field = null;
    public function __construct(string $message, ?string $field = null)
    {
        parent::__construct($message);
        $this->field = $field;
    }
}
class TmValidationError extends TmError { public $status = 422; }
class TmUnauthorized extends TmError { public $status = 401; }
class TmForbidden extends TmError { public $status = 403; }
class TmNotFound extends TmError { public $status = 404; }
class TmConflict extends TmError { public $status = 409; }
class TmRateLimited extends TmError { public $status = 429; }

/* ----------------------------------------------------------------------
 * Configuration
 * -------------------------------------------------------------------- */
function tm_config_file(string $kind): string
{
    $envName = $kind === 'database' ? 'TM_DATABASE_FILE' : 'TM_CONFIG_FILE';
    $fromEnv = getenv($envName);
    if ($fromEnv) {
        return $fromEnv;
    }
    $real = TM_ROOT . '/config/' . $kind . '.php';
    return is_file($real) ? $real : TM_ROOT . '/config/' . $kind . '.example.php';
}

function tm_config(?string $key = null, $default = null)
{
    static $config = null;
    if ($config === null) {
        $loaded = require tm_config_file('config');
        if (!is_array($loaded)) {
            throw new RuntimeException('The configuration file must return an array.');
        }
        $config = $loaded;
    }
    if ($key === null) {
        return $config;
    }
    return tm_array_get($config, $key, $default);
}

/* Reads a.b.c from nested arrays. */
function tm_array_get($array, string $path, $default = null)
{
    foreach (explode('.', $path) as $part) {
        if (!is_array($array) || !array_key_exists($part, $array)) {
            return $default;
        }
        $array = $array[$part];
    }
    return $array;
}

function tm_env(): string
{
    $env = (string) tm_config('env', 'production');
    return in_array($env, ['production', 'development', 'testing'], true) ? $env : 'production';
}

function tm_is_production(): bool
{
    return tm_env() === 'production';
}

function tm_app_key(): string
{
    $key = (string) tm_config('app_key', '');
    if (strlen($key) < 32) {
        throw new RuntimeException('Set app_key (TM_APP_KEY) to a random secret of at least 32 characters.');
    }
    return $key;
}

/* ----------------------------------------------------------------------
 * Database (MySQL / MariaDB through PDO)
 * -------------------------------------------------------------------- */
function tm_db(?PDO $replace = null): PDO
{
    static $pdo = null;
    if ($replace !== null) {
        $pdo = $replace;
    }
    if ($pdo === null) {
        $c = require tm_config_file('database');
        if (is_array($c) && !empty($c['error'])) {
            throw new TmNotReady((string) $c['error']);   // e.g. the website uses no MySQL database yet
        }
        if (!is_array($c) || empty($c['name']) || empty($c['user'])) {
            throw new TmNotReady('Database not configured: copy config/database.example.php to config/database.php or set TM_DB_* variables.');
        }
        $charset = 'utf8mb4';
        $dsn = !empty($c['socket'])
            ? sprintf('mysql:unix_socket=%s;dbname=%s;charset=%s', $c['socket'], $c['name'], $charset)
            : sprintf('mysql:host=%s;port=%d;dbname=%s;charset=%s', $c['host'] ?? '127.0.0.1', (int) ($c['port'] ?? 0) ?: 3306, $c['name'], $charset);
        $pdo = new PDO($dsn, (string) $c['user'], (string) ($c['password'] ?? ''), [
            PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
            PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
            PDO::ATTR_EMULATE_PREPARES => false,
        ]);
        $pdo->exec("SET time_zone = '+00:00'");
        $pdo->exec("SET SESSION sql_mode = 'STRICT_TRANS_TABLES,NO_ZERO_IN_DATE,NO_ZERO_DATE,ERROR_FOR_DIVISION_BY_ZERO,NO_ENGINE_SUBSTITUTION'");
    }
    return $pdo;
}

function tm_q(string $sql, array $params = []): PDOStatement
{
    $st = tm_db()->prepare($sql);
    $st->execute(array_values($params));
    return $st;
}

function tm_one(string $sql, array $params = []): ?array
{
    $row = tm_q($sql, $params)->fetch();
    return $row === false ? null : $row;
}

function tm_all(string $sql, array $params = []): array
{
    return tm_q($sql, $params)->fetchAll();
}

function tm_val(string $sql, array $params = [])
{
    $v = tm_q($sql, $params)->fetchColumn();
    return $v === false ? null : $v;
}

function tm_exec(string $sql, array $params = []): int
{
    return tm_q($sql, $params)->rowCount();
}

function tm_ident(string $name): string
{
    if (!preg_match('/^[a-z_][a-z0-9_]*$/', $name)) {
        throw new InvalidArgumentException('Bad identifier');
    }
    return '`' . $name . '`';
}

function tm_insert(string $table, array $row): int
{
    $cols = array_map('tm_ident', array_keys($row));
    $sql = 'INSERT INTO ' . tm_ident($table) . ' (' . implode(', ', $cols) . ') VALUES (' . implode(', ', array_fill(0, count($row), '?')) . ')';
    tm_q($sql, array_values($row));
    return (int) tm_db()->lastInsertId();
}

function tm_update(string $table, array $row, array $where): int
{
    $set = [];
    foreach (array_keys($row) as $col) {
        $set[] = tm_ident($col) . ' = ?';
    }
    $cond = [];
    foreach (array_keys($where) as $col) {
        $cond[] = tm_ident($col) . ' = ?';
    }
    $sql = 'UPDATE ' . tm_ident($table) . ' SET ' . implode(', ', $set) . ' WHERE ' . implode(' AND ', $cond);
    return tm_exec($sql, array_merge(array_values($row), array_values($where)));
}

/* Runs $fn inside one database transaction (joins an open one). Retries a
 * deadlock up to three times. */
function tm_tx(callable $fn)
{
    $db = tm_db();
    if ($db->inTransaction()) {
        return $fn($db);
    }
    for ($try = 1; ; $try++) {
        $db->beginTransaction();
        try {
            $result = $fn($db);
            $db->commit();
            return $result;
        } catch (Throwable $e) {
            if ($db->inTransaction()) {
                $db->rollBack();
            }
            $deadlock = $e instanceof PDOException && in_array((string) ($e->errorInfo[1] ?? ''), ['1213', '1205'], true);
            if (!$deadlock || $try >= 3) {
                throw $e;
            }
            usleep(50000 * $try);
        }
    }
}

function tm_is_duplicate(Throwable $e): bool
{
    return $e instanceof PDOException && (string) ($e->errorInfo[1] ?? '') === '1062';
}

/* ----------------------------------------------------------------------
 * Time, money, text
 * -------------------------------------------------------------------- */
function tm_now(int $offsetSeconds = 0): string
{
    return gmdate('Y-m-d H:i:s', time() + $offsetSeconds);
}

function tm_offset_minutes(): int
{
    return (int) tm_config('display_offset_minutes', 330);
}

/* UTC database time -> Indian time text. */
function tm_time(?string $utc, string $format = 'd M Y, h:i A'): string
{
    if (!$utc) {
        return '—';
    }
    $ts = strtotime($utc . ' UTC');
    return $ts ? gmdate($format, $ts + tm_offset_minutes() * 60) : '—';
}

/* SQL for "the Indian calendar date of this UTC column". */
function tm_local_date_sql(string $column): string
{
    return 'DATE(DATE_ADD(' . $column . ', INTERVAL ' . tm_offset_minutes() . ' MINUTE))';
}

/* Start of today / this week (Monday) / this month in Indian time, as UTC. */
function tm_period_start(string $period): string
{
    $offset = tm_offset_minutes() * 60;
    $local = time() + $offset;
    $day = gmmktime(0, 0, 0, (int) gmdate('n', $local), (int) gmdate('j', $local), (int) gmdate('Y', $local));
    if ($period === 'week') {
        $day -= ((int) gmdate('N', $day) - 1) * 86400;
    } elseif ($period === 'month') {
        $day = gmmktime(0, 0, 0, (int) gmdate('n', $local), 1, (int) gmdate('Y', $local));
    }
    return gmdate('Y-m-d H:i:s', $day - $offset);
}

/* 123456 paise -> "₹1,234.56" with Indian digit grouping. */
function tm_money($paise, bool $symbol = true): string
{
    $paise = (int) $paise;
    $neg = $paise < 0;
    $abs = abs($paise);
    $rupees = (string) intdiv($abs, 100);
    if (strlen($rupees) > 3) {
        $rest = substr($rupees, 0, -3);
        $rest = preg_replace('/\B(?=(\d{2})+(?!\d))/', ',', $rest);
        $rupees = $rest . ',' . substr($rupees, -3);
    }
    return ($neg ? '-' : '') . ($symbol ? '₹' : '') . $rupees . '.' . str_pad((string) ($abs % 100), 2, '0', STR_PAD_LEFT);
}

function tm_percent_text(int $bp): string
{
    return rtrim(rtrim(number_format($bp / 100, 2, '.', ''), '0'), '.') . '%';
}

function tm_h($value): string
{
    return htmlspecialchars((string) $value, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
}

function tm_json_decode(?string $json): array
{
    $v = json_decode((string) $json, true);
    return is_array($v) ? $v : [];
}

function tm_json_encode($value): string
{
    return (string) json_encode($value, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
}

function tm_random_id(int $bytes = 16): string
{
    return bin2hex(random_bytes($bytes));
}

/* ----------------------------------------------------------------------
 * URLs, input, output
 * -------------------------------------------------------------------- */
function tm_base(): string
{
    static $base = null;
    if ($base !== null) {
        return $base;
    }
    $configured = rtrim((string) tm_config('base_path', ''), '/');
    if ($configured !== '') {
        return $base = $configured;
    }
    $script = (string) ($_SERVER['SCRIPT_NAME'] ?? '');
    $file = realpath((string) ($_SERVER['SCRIPT_FILENAME'] ?? '')) ?: '';
    $root = realpath(TM_ROOT) ?: TM_ROOT;
    if ($file !== '' && strpos($file, $root) === 0) {
        $relative = str_replace('\\', '/', substr($file, strlen($root)));
        if ($relative !== '' && substr($script, -strlen($relative)) === $relative) {
            return $base = rtrim(substr($script, 0, -strlen($relative)), '/');
        }
    }
    return $base = '';
}

function tm_url(string $path = '', array $query = []): string
{
    $url = tm_base() . '/' . ltrim($path, '/');
    return $query ? $url . '?' . http_build_query($query) : $url;
}

function tm_method(): string
{
    return strtoupper((string) ($_SERVER['REQUEST_METHOD'] ?? 'GET'));
}

function tm_is_cli(): bool
{
    return PHP_SAPI === 'cli';
}

/* The request's fields: JSON body or form fields (POST), plus the query. */
function tm_input(): array
{
    static $input = null;
    if ($input !== null) {
        return $input;
    }
    $input = [];
    $type = strtolower((string) ($_SERVER['CONTENT_TYPE'] ?? ''));
    if (strpos($type, 'application/json') !== false) {
        $raw = (string) file_get_contents('php://input');
        if (strlen($raw) > 1048576) {
            throw new TmValidationError('The request is too large.');
        }
        $json = json_decode($raw, true);
        if ($raw !== '' && !is_array($json)) {
            throw new TmValidationError('The request body is not valid JSON.');
        }
        $input = is_array($json) ? $json : [];
    } elseif (tm_method() === 'POST') {
        $input = $_POST;
    }
    foreach ($_GET as $k => $v) {
        if (!array_key_exists($k, $input)) {
            $input[$k] = $v;
        }
    }
    return $input;
}

function tm_wants_json(): bool
{
    $accept = strtolower((string) ($_SERVER['HTTP_ACCEPT'] ?? ''));
    $type = strtolower((string) ($_SERVER['CONTENT_TYPE'] ?? ''));
    return strpos($accept, 'application/json') !== false || strpos($type, 'application/json') !== false
        || !empty($_SERVER['HTTP_AUTHORIZATION']) || !isset($_POST['_redirect']);
}

function tm_json_response($data, int $status = 200): void
{
    if (!headers_sent()) {
        http_response_code($status);
        header('Content-Type: application/json; charset=utf-8');
    }
    echo tm_json_encode($data);
}

function tm_redirect(string $url): void
{
    header('Location: ' . $url, true, 303);
    exit;
}

function tm_flash(?string $message = null, string $kind = 'ok'): ?array
{
    if (session_status() !== PHP_SESSION_ACTIVE) {
        return null;
    }
    if ($message !== null) {
        $_SESSION['tm']['flash'] = ['text' => $message, 'kind' => $kind];
        return null;
    }
    $flash = $_SESSION['tm']['flash'] ?? null;
    unset($_SESSION['tm']['flash']);
    return $flash;
}

/* ----------------------------------------------------------------------
 * Notifications and email
 * -------------------------------------------------------------------- */
function tm_notify(string $recipientType, int $recipientId, string $title, string $body = '', string $link = ''): void
{
    tm_insert('tm_notifications', [
        'recipient_type' => $recipientType,
        'recipient_id' => $recipientId,
        'title' => mb_substr($title, 0, 160),
        'body' => mb_substr($body, 0, 500),
        'link' => mb_substr($link, 0, 255),
    ]);
    if (tm_config('mail.enabled')) {
        $to = $recipientType === 'admin'
            ? (string) tm_config('mail.admin_to', '')
            : (string) tm_val('SELECT email FROM tm_teacher_profiles WHERE id = ?', [$recipientId]);
        tm_mail($to, $title, $body);
    }
}

function tm_mail(string $to, string $subject, string $body): bool
{
    $from = (string) tm_config('mail.from', '');
    if (!filter_var($to, FILTER_VALIDATE_EMAIL) || !filter_var($from, FILTER_VALIDATE_EMAIL)) {
        return false;
    }
    $subject = preg_replace('/[\r\n]+/', ' ', $subject);
    $headers = 'From: ' . $from . "\r\nContent-Type: text/plain; charset=UTF-8";
    return @mail($to, '=?UTF-8?B?' . base64_encode($subject) . '?=', $body, $headers);
}

function tm_notifications_for(array $user, int $limit = 10): array
{
    if ($user['type'] === 'admin') {
        return tm_all('SELECT * FROM tm_notifications WHERE recipient_type = ? ORDER BY id DESC LIMIT ' . (int) $limit, ['admin']);
    }
    if ($user['type'] === 'teacher') {
        return tm_all('SELECT * FROM tm_notifications WHERE recipient_type = ? AND recipient_id = ? ORDER BY id DESC LIMIT ' . (int) $limit, ['teacher', (int) $user['id']]);
    }
    return [];
}

/* ----------------------------------------------------------------------
 * Lists: search, sort, pagination (column names from a whitelist only)
 * -------------------------------------------------------------------- */
function tm_list_params(array $sortable, string $defaultSort, string $defaultDir = 'desc', int $perPage = 20): array
{
    $sort = (string) ($_GET['sort'] ?? $defaultSort);
    if (!array_key_exists($sort, $sortable)) {
        $sort = $defaultSort;
    }
    $dir = strtolower((string) ($_GET['dir'] ?? $defaultDir)) === 'asc' ? 'ASC' : 'DESC';
    $page = max(1, min(100000, (int) ($_GET['page'] ?? 1)));
    $q = trim(mb_substr((string) ($_GET['q'] ?? ''), 0, 100));
    return ['sort' => $sort, 'order_sql' => $sortable[$sort] . ' ' . $dir, 'dir' => strtolower($dir), 'page' => $page,
            'per' => $perPage, 'offset' => ($page - 1) * $perPage, 'q' => $q];
}

function tm_like(string $q): string
{
    return '%' . addcslashes($q, '%_\\') . '%';
}

/* ----------------------------------------------------------------------
 * Loads the rest of the module.
 * -------------------------------------------------------------------- */
require_once __DIR__ . '/security.php';
require_once __DIR__ . '/validation.php';
require_once __DIR__ . '/audit-logger.php';
require_once __DIR__ . '/auth.php';
require_once __DIR__ . '/permissions.php';
require_once __DIR__ . '/commission-engine.php';
require_once __DIR__ . '/wallet-engine.php';
require_once __DIR__ . '/payment-gateways.php';

/* ----------------------------------------------------------------------
 * JSON API router used by every file in api/.
 *
 * $routes = ['action_name' => [
 *     'roles'   => ['admin', 'teacher', 'student', 'service'],  // who may call
 *     'method'  => 'POST' | 'GET',
 *     'handler' => function (array $in, ?array $user) { return [...]; },
 *     'csrf'    => true,           // POST from a browser session needs the token (default)
 *     'pending' => false,          // let a teacher waiting for approval call it
 *     'rate'    => [max, seconds], // per user (or IP) and action
 *     'raw'     => false,          // handler writes its own response (downloads)
 *     'public'  => false,          // no sign-in needed (gateway webhooks)
 * ]]
 * -------------------------------------------------------------------- */
function tm_api(array $routes): void
{
    $status = 200;
    $redirect = null;
    try {
        tm_security_headers(true);
        $usesBearer = tm_bearer_token() !== null;
        if (!$usesBearer) {
            tm_session_start();
        }
        $in = tm_input();
        $action = (string) ($in['action'] ?? '');
        if ($action === 'csrf' && tm_method() === 'GET' && !$usesBearer) {
            // For scripts of the portal that call the API: the session's form token
            // (readable only by pages of this same site).
            tm_json_response(['ok' => true, 'data' => ['csrf' => tm_csrf_token(), 'signed_in' => tm_user() !== null]]);
            return;
        }
        if (!isset($routes[$action])) {
            throw new TmNotFound('Unknown action.');
        }
        $route = $routes[$action] + ['roles' => [], 'method' => 'POST', 'csrf' => true, 'pending' => false, 'rate' => null, 'raw' => false, 'public' => false];
        if (tm_method() !== $route['method'] && !(tm_method() === 'HEAD' && $route['method'] === 'GET')) {
            header('Allow: ' . $route['method']);
            throw new class ('Use ' . $route['method'] . ' for this action.') extends TmError { public $status = 405; };
        }
        $user = $route['public'] ? null : tm_user();
        if (!$route['public']) {
            if (!$user) {
                throw new TmUnauthorized('Please sign in.');
            }
            if (!in_array($user['type'], $route['roles'], true)) {
                throw new TmForbidden('You may not do this.');
            }
            if ($user['type'] === 'teacher' && ($user['status'] ?? '') !== 'active' && !$route['pending']) {
                throw new TmForbidden('Your teacher account is waiting for the admin\'s approval.');
            }
            if ($user['type'] === 'student' && empty($user['registered'])) {
                throw new TmForbidden('Please complete your registration first.');
            }
        }
        if ($route['method'] === 'POST' && $route['csrf'] && !$usesBearer && !$route['public']) {
            tm_csrf_check($in);
        }
        if ($route['rate']) {
            list($max, $seconds) = $route['rate'];
            $who = $user ? ($user['actor'] ?? 'x') : 'ip:' . tm_client_ip();
            tm_rate_limit('api|' . $action . '|' . $who, (int) $max, (int) $seconds);
        }
        if (!$usesBearer && isset($in['_redirect'])) {
            $redirect = tm_safe_redirect((string) $in['_redirect']);
        }
        $result = $route['handler']($in, $user);
        if ($route['raw']) {
            return;
        }
        if ($redirect !== null && !tm_wants_json_strict()) {
            if (is_array($result) && isset($result['external_redirect']) && preg_match('#^https://[a-z0-9.\-]+\.phonepe\.com/#', (string) $result['external_redirect'])) {
                tm_redirect((string) $result['external_redirect']);   // only the payment gateway's own pages
                return;
            }
            tm_flash(is_array($result) && isset($result['message']) ? (string) $result['message'] : 'Done.', 'ok');
            if (is_array($result) && (isset($result['preview']) || !empty($result['errors']))) {
                // Details for the page that sent the form (CSV preview and row problems).
                $_SESSION['tm']['result'] = ['action' => $action, 'preview' => array_slice((array) ($result['preview'] ?? []), 0, 50),
                                             'errors' => array_slice((array) ($result['errors'] ?? []), 0, 50)];
            }
            tm_redirect($redirect);
        }
        tm_json_response(['ok' => true, 'data' => $result], $status);
    } catch (TmError $e) {
        if ($redirect !== null && !tm_wants_json_strict() && $e->status !== 401) {
            tm_flash($e->getMessage(), 'error');
            tm_redirect($redirect);
        }
        tm_json_response(['ok' => false, 'error' => $e->getMessage(), 'field' => $e->field], $e->status);
    } catch (Throwable $e) {
        error_log('[teacher_enterprise_module] ' . get_class($e) . ': ' . $e->getMessage() . ' @ ' . $e->getFile() . ':' . $e->getLine());
        if ($redirect !== null && !tm_wants_json_strict()) {
            tm_flash('Something went wrong. Nothing was changed. Please try again.', 'error');
            tm_redirect($redirect);
        }
        tm_json_response(['ok' => false, 'error' => 'Something went wrong. Nothing was changed.'], 500);
    }
}

/* An API file defines its functions and routes; the router runs only when
 * that file is the requested script, so pages can reuse its functions. */
function tm_api_main(string $file, callable $routes): void
{
    $script = realpath((string) ($_SERVER['SCRIPT_FILENAME'] ?? '')) ?: '';
    if (!tm_is_cli() && $script !== '' && $script === realpath($file)) {
        tm_api($routes());
    }
}

/* Page/list results: ['rows' => [...], 'total' => n]. */
function tm_paged(string $selectSql, string $fromWhereSql, array $params, array $list): array
{
    $total = (int) tm_val('SELECT COUNT(*) ' . $fromWhereSql, $params);
    $rows = tm_all($selectSql . ' ' . $fromWhereSql . ' ORDER BY ' . $list['order_sql'] . ' LIMIT ' . (int) $list['per'] . ' OFFSET ' . (int) $list['offset'], $params);
    return ['rows' => $rows, 'total' => $total, 'page' => $list['page'], 'per_page' => $list['per']];
}

/* A form posted by a page (with _redirect) gets a redirect; fetch() calls
 * that ask for JSON get JSON. */
function tm_wants_json_strict(): bool
{
    $accept = strtolower((string) ($_SERVER['HTTP_ACCEPT'] ?? ''));
    $type = strtolower((string) ($_SERVER['CONTENT_TYPE'] ?? ''));
    return strpos($accept, 'application/json') !== false || strpos($type, 'application/json') !== false;
}

/* ----------------------------------------------------------------------
 * Page layout (admin and teacher dashboards)
 * -------------------------------------------------------------------- */
function tm_page_guard(string $role): array
{
    tm_security_headers(false);
    tm_session_start();
    try {
        $user = tm_user();
    } catch (TmError $e) {
        $user = null;
    } catch (Throwable $e) {
        tm_setup_problem_page($e);   // no database, or its tables are not made yet
    }
    if (!$user) {
        tm_redirect(tm_url('index.php', ['next' => (string) ($_SERVER['REQUEST_URI'] ?? '')]));
    }
    if ($user['type'] !== $role) {
        http_response_code(403);
        tm_page_start($user, $role, 'Not allowed', '');
        echo '<div class="tm-empty"><h2>Not allowed</h2><p>This page is for ' . tm_h($role) . 's only.</p><p><a class="tm-btn" href="' . tm_h(tm_url('index.php')) . '">Go to my dashboard</a></p></div>';
        tm_page_end();
        exit;
    }
    if ($role === 'teacher' && $user['status'] !== 'active') {
        tm_page_start($user, $role, 'Waiting for approval', '');
        echo '<div class="tm-empty"><h2>Your account is waiting for approval</h2><p>The admin has to approve new teacher accounts. You will be able to use your vault, exams and wallet as soon as that happens.</p></div>';
        tm_page_end();
        exit;
    }
    set_exception_handler(function (Throwable $e) use ($user, $role) {
        if (($e instanceof TmNotReady || ($e instanceof PDOException && (string) $e->getCode() === '42S02')) && !headers_sent()) {
            tm_setup_problem_page($e);   // an admin signed in before the tables were made
        }
        $status = $e instanceof TmError ? $e->status : 500;
        if (!($e instanceof TmError)) {
            error_log('[teacher_enterprise_module] ' . get_class($e) . ': ' . $e->getMessage() . ' @ ' . $e->getFile() . ':' . $e->getLine());
        }
        if (!headers_sent()) {
            http_response_code($status);
        }
        $msg = $e instanceof TmError ? $e->getMessage() : 'Something went wrong while loading this page.';
        echo '<div class="tm-empty"><h2>' . ($status === 404 ? 'Not found' : 'Sorry') . '</h2><p>' . tm_h($msg) . '</p></div>';
    });
    return $user;
}

/* The database cannot be reached or the module's tables are missing: say so plainly (the
 * details go to the error log only) and point to the set-up page when the portal has one. */
function tm_setup_problem_page(Throwable $e): void
{
    error_log('[teacher_enterprise_module] not ready: ' . get_class($e) . ': ' . $e->getMessage());
    if (!headers_sent()) {
        http_response_code(503);
        header('Content-Type: text/html; charset=utf-8');
        header('Retry-After: 300');
    }
    $setup = tm_portal_url('setup');
    $back = tm_portal_url('admin');
    echo '<!DOCTYPE html><html lang="en"><head><meta charset="utf-8"><meta name="viewport" content="width=device-width, initial-scale=1">'
        . '<title>Not set up yet · Teacher Enterprise</title><link rel="stylesheet" href="' . tm_h(tm_url('assets/css/dashboard.css')) . '"></head>'
        . '<body class="tm-login-page"><main class="tm-login"><div class="tm-login-card"><h1>Teacher Enterprise is not set up yet</h1>'
        . '<p>Its database tables are missing or the database cannot be reached.</p>'
        . ($setup !== '' ? '<p>The admin sets it up in the website admin: <strong>Teacher Enterprise → Set up &amp; payment keys → Create the tables</strong>.</p>'
            . '<p><a class="tm-btn tm-btn-block" href="' . tm_h($setup) . '">Open the set-up page</a></p>' : '<p>Please tell the site\'s admin.</p>')
        . ($back !== '' && $back !== $setup ? '<p><a href="' . tm_h($back) . '">← Back</a></p>' : '')
        . '</div></main></body></html>';
    exit;
}

function tm_nav(string $role): array
{
    if ($role === 'admin') {
        return [
            ['Dashboard', 'admin/index.php', 'dashboard'],
            ['Teachers', 'admin/teachers.php', 'teachers'],
            ['Question vault', 'admin/question-vault.php', 'vault'],
            ['Question approval', 'admin/question-approval.php', 'approval'],
            ['Lock manager', 'admin/question-lock-manager.php', 'locks'],
            ['Access permissions', 'admin/access-permissions.php', 'access'],
            ['Exams', 'admin/exam-management.php', 'exams'],
            ['Revenue', 'admin/revenue-management.php', 'revenue'],
            ['Wallets', 'admin/wallet-management.php', 'wallets'],
            ['Withdrawals', 'admin/withdrawal-requests.php', 'withdrawals'],
            ['Payments', 'admin/payment-management.php', 'payments'],
            ['Commission settings', 'admin/commission-settings.php', 'commission'],
            ['Audit logs', 'admin/audit-logs.php', 'audit'],
        ];
    }
    if ($role === 'student') {
        return [['My exams', 'student/index.php', 'exams']];
    }
    return [
        ['Dashboard', 'teacher/index.php', 'dashboard'],
        ['My question vault', 'teacher/question-vault.php', 'vault'],
        ['Upload questions', 'teacher/upload-questions.php', 'upload'],
        ['My exams', 'teacher/my-exams.php', 'exams'],
        ['Access requests', 'teacher/access-requests.php', 'access'],
        ['Revenue', 'teacher/revenue-dashboard.php', 'revenue'],
        ['My wallet', 'teacher/my-wallet.php', 'wallet'],
        ['Withdraw money', 'teacher/withdraw.php', 'withdraw'],
        ['Transactions', 'teacher/transactions.php', 'transactions'],
    ];
}

function tm_page_start(array $user, string $role, string $title, string $active): void
{
    $css = $role === 'admin' ? 'admin.css' : 'teacher.css';
    $unread = 0;
    try {
        if ($role === 'admin' && $user['type'] === 'admin') {
            $unread = (int) tm_val('SELECT COUNT(*) FROM tm_notifications WHERE recipient_type = ? AND read_at IS NULL', ['admin']);
        } elseif ($user['type'] === 'teacher') {
            $unread = (int) tm_val('SELECT COUNT(*) FROM tm_notifications WHERE recipient_type = ? AND recipient_id = ? AND read_at IS NULL', ['teacher', (int) $user['id']]);
        }
    } catch (Throwable $e) {
        $unread = 0;
    }
    $v = rawurlencode(TM_VERSION);
    echo '<!DOCTYPE html><html lang="en"><head><meta charset="utf-8">'
        . '<meta name="viewport" content="width=device-width, initial-scale=1">'
        . '<meta name="csrf-token" content="' . tm_h(tm_csrf_token()) . '">'
        . '<meta name="tm-api" content="' . tm_h(tm_url('api/')) . '">'
        . '<title>' . tm_h($title) . ' · ' . ['admin' => 'Admin', 'teacher' => 'Teacher', 'student' => 'Student'][$role] . ' · Teacher Enterprise</title>'
        . '<link rel="stylesheet" href="' . tm_h(tm_url('assets/css/dashboard.css')) . '?v=' . $v . '">'
        . '<link rel="stylesheet" href="' . tm_h(tm_url('assets/css/' . $css)) . '?v=' . $v . '">'
        . '<link rel="stylesheet" href="' . tm_h(tm_url('assets/css/responsive.css')) . '?v=' . $v . '">'
        . '</head><body class="tm-role-' . tm_h($role) . '">';
    echo '<a class="tm-skip" href="#tm-main">Skip to content</a><div class="tm-shell">';
    echo '<aside class="tm-sidebar" id="tm-sidebar"><div class="tm-brand"><span class="tm-logo" aria-hidden="true">TE</span><span>'
        . ['admin' => 'Admin console', 'teacher' => 'Teacher space', 'student' => 'Exams'][$role] . '</span></div><nav aria-label="Main"><ul>';
    // Inside a website: the way back to its own admin panel (admins, teachers) or its pages (students).
    $portalBack = tm_portal_url($role === 'student' ? 'home' : 'admin');
    if ($portalBack !== '') {
        echo '<li><a class="tm-portal-back" href="' . tm_h($portalBack) . '">← ' . ($role === 'student' ? 'Back to the website' : 'Website admin panel') . '</a></li>';
    }
    foreach (tm_nav($role) as $item) {
        list($label, $path, $key) = $item;
        $current = $key === $active ? ' aria-current="page" class="is-active"' : '';
        echo '<li><a href="' . tm_h(tm_url($path)) . '"' . $current . '>' . tm_h($label) . '</a></li>';
    }
    if (tm_config('auth.adapter', 'standalone') === 'standalone') {
        $signOut = '<form method="post" action="' . tm_h(tm_url('index.php')) . '">'
            . '<input type="hidden" name="_csrf" value="' . tm_h(tm_csrf_token()) . '"><input type="hidden" name="do" value="logout">'
            . '<button class="tm-link-btn" type="submit">Sign out</button></form>';
    } else {
        // Signed in through the portal: signing out happens on the portal.
        $portalOut = tm_portal_url('logout');
        $signOut = $portalOut !== '' ? '<a class="tm-link-btn" href="' . tm_h($portalOut) . '">Sign out</a>' : '<span class="tm-small">Signed in through the portal</span>';
    }
    echo '</ul></nav><div class="tm-sidebar-foot">' . $signOut . '</div></aside>';
    echo '<div class="tm-main-wrap"><header class="tm-topbar"><button class="tm-menu-btn" type="button" data-toggle-sidebar aria-controls="tm-sidebar" aria-expanded="false">☰<span class="tm-sr"> Menu</span></button>'
        . '<h1>' . tm_h($title) . '</h1><div class="tm-top-right">'
        . ($role === 'student' ? '' : '<a class="tm-bell" href="' . tm_h(tm_url($role . '/index.php#notifications')) . '" title="Notifications">🔔'
        . ($unread ? '<span class="tm-badge-count">' . $unread . '</span>' : '') . '</a>')
        . '<span class="tm-user">' . tm_h($user['name'] ?? '') . '</span></div></header>';
    echo '<main id="tm-main" class="tm-main">';
    $flash = tm_flash();
    if ($flash) {
        echo '<div class="tm-flash tm-flash-' . tm_h($flash['kind']) . '" role="status">' . tm_h($flash['text']) . '</div>';
    }
}

function tm_page_end(array $scripts = []): void
{
    $v = rawurlencode(TM_VERSION);
    echo '</main><footer class="tm-footer">Teacher Enterprise Module ' . tm_h(TM_VERSION) . ' · times in Indian Standard Time</footer></div></div>';
    foreach (array_merge(['admin.js'], $scripts) as $s) {
        // admin.js holds the shared behaviour (forms, confirm, tables) for both roles
        echo '<script src="' . tm_h(tm_url('assets/js/' . $s)) . '?v=' . $v . '" defer></script>';
    }
    echo '</body></html>';
}

/* A form that posts to an API action and comes back to this page. */
function tm_form_open(string $api, string $action, array $attrs = []): string
{
    $extra = '';
    foreach ($attrs as $k => $v) {
        $extra .= ' ' . tm_h($k) . '="' . tm_h($v) . '"';
    }
    $multipart = !empty($attrs['enctype']) ? '' : '';
    return '<form method="post" action="' . tm_h(tm_url('api/' . $api)) . '"' . $extra . $multipart . '>'
        . '<input type="hidden" name="_csrf" value="' . tm_h(tm_csrf_token()) . '">'
        . '<input type="hidden" name="action" value="' . tm_h($action) . '">'
        . '<input type="hidden" name="_redirect" value="' . tm_h((string) ($_SERVER['REQUEST_URI'] ?? tm_url())) . '">';
}

/* A one-button form (approve, lock, revoke …). */
function tm_button_form(string $api, string $action, array $fields, string $label, string $class = 'tm-btn', string $confirm = ''): string
{
    $html = tm_form_open($api, $action, $confirm !== '' ? ['class' => 'tm-inline', 'data-confirm' => $confirm] : ['class' => 'tm-inline']);
    foreach ($fields as $k => $v) {
        $html .= '<input type="hidden" name="' . tm_h($k) . '" value="' . tm_h($v) . '">';
    }
    return $html . '<button type="submit" class="' . tm_h($class) . '">' . tm_h($label) . '</button></form>';
}

function tm_badge(string $text, string $kind = ''): string
{
    $map = ['approved' => 'ok', 'active' => 'ok', 'success' => 'ok', 'paid' => 'ok', 'processed' => 'ok',
            'pending' => 'warn', 'pending_verification' => 'warn', 'processing' => 'warn', 'created' => 'muted', 'draft' => 'muted',
            'rejected' => 'bad', 'failed' => 'bad', 'suspended' => 'bad', 'cancelled' => 'muted', 'refunded' => 'muted',
            'locked' => 'bad', 'revoked' => 'muted', 'expired' => 'muted', 'initiated' => 'warn'];
    $kind = $kind !== '' ? $kind : ($map[$text] ?? 'muted');
    return '<span class="tm-badge tm-badge-' . tm_h($kind) . '">' . tm_h(str_replace('_', ' ', $text)) . '</span>';
}

/* Sortable column header link. */
function tm_sort_link(string $label, string $key, array $list): string
{
    $dir = ($list['sort'] === $key && $list['dir'] === 'asc') ? 'desc' : 'asc';
    $query = array_merge($_GET, ['sort' => $key, 'dir' => $dir, 'page' => 1]);
    $arrow = $list['sort'] === $key ? ($list['dir'] === 'asc' ? ' ▲' : ' ▼') : '';
    return '<a href="?' . tm_h(http_build_query($query)) . '">' . tm_h($label) . $arrow . '</a>';
}

function tm_pager(int $total, array $list): string
{
    $pages = max(1, (int) ceil($total / $list['per']));
    if ($pages <= 1) {
        return '<p class="tm-muted tm-small">' . $total . ' in all</p>';
    }
    $html = '<nav class="tm-pager" aria-label="Pages"><span class="tm-muted">' . $total . ' in all · page ' . $list['page'] . ' of ' . $pages . '</span>';
    if ($list['page'] > 1) {
        $html .= '<a class="tm-btn tm-btn-small tm-btn-ghost" href="?' . tm_h(http_build_query(array_merge($_GET, ['page' => $list['page'] - 1]))) . '">← Previous</a>';
    }
    if ($list['page'] < $pages) {
        $html .= '<a class="tm-btn tm-btn-small tm-btn-ghost" href="?' . tm_h(http_build_query(array_merge($_GET, ['page' => $list['page'] + 1]))) . '">Next →</a>';
    }
    return $html . '</nav>';
}

/* Search box + extra filters (select fields) for a list page. */
function tm_filter_bar(array $list, array $selects = [], string $placeholder = 'Search…'): string
{
    $html = '<form class="tm-filters" method="get" role="search">'
        . '<input type="search" name="q" value="' . tm_h($list['q']) . '" placeholder="' . tm_h($placeholder) . '" aria-label="Search">';
    foreach ($selects as $name => $options) {
        $current = (string) ($_GET[$name] ?? '');
        $html .= '<select name="' . tm_h($name) . '" aria-label="' . tm_h($name) . '">';
        foreach ($options as $value => $label) {
            $html .= '<option value="' . tm_h($value) . '"' . ((string) $value === $current ? ' selected' : '') . '>' . tm_h($label) . '</option>';
        }
        $html .= '</select>';
    }
    $html .= '<input type="hidden" name="sort" value="' . tm_h($list['sort']) . '"><input type="hidden" name="dir" value="' . tm_h($list['dir']) . '">';
    // Keep the page's context (which tab, bank, exam or teacher is open).
    foreach (['view', 'bank', 'exam', 'teacher_id', 'state', 'box'] as $keep) {
        if (!isset($selects[$keep]) && isset($_GET[$keep]) && is_string($_GET[$keep]) && preg_match('/^[a-z0-9_]{1,20}$/', $_GET[$keep])) {
            $html .= '<input type="hidden" name="' . $keep . '" value="' . tm_h($_GET[$keep]) . '">';
        }
    }
    return $html . '<button class="tm-btn tm-btn-small" type="submit">Filter</button></form>';
}

function tm_stat(string $label, string $value, string $hint = '', string $kind = ''): string
{
    return '<div class="tm-stat' . ($kind ? ' tm-stat-' . tm_h($kind) : '') . '"><span class="tm-stat-label">' . tm_h($label) . '</span>'
        . '<strong class="tm-stat-value">' . tm_h($value) . '</strong>' . ($hint !== '' ? '<span class="tm-stat-hint">' . tm_h($hint) . '</span>' : '') . '</div>';
}

/* Bar chart as inline SVG (no outside scripts). $points = [[label, value], …]. */
function tm_chart_bars(array $points, string $title, bool $money = true): string
{
    $w = 640;
    $h = 220;
    $pad = 28;
    $n = max(1, count($points));
    $max = 0;
    foreach ($points as $p) {
        $max = max($max, (int) $p[1]);
    }
    $max = max($max, 1);
    $bw = ($w - $pad * 2) / $n;
    $svg = '<figure class="tm-chart"><figcaption>' . tm_h($title) . '</figcaption>'
        . '<svg viewBox="0 0 ' . $w . ' ' . $h . '" role="img" aria-label="' . tm_h($title) . '" preserveAspectRatio="none">'
        . '<line x1="' . $pad . '" y1="' . ($h - $pad) . '" x2="' . ($w - $pad) . '" y2="' . ($h - $pad) . '" class="tm-axis"/>';
    foreach (array_values($points) as $i => $p) {
        $value = (int) $p[1];
        $bh = ($h - $pad * 2) * $value / $max;
        $x = $pad + $i * $bw + $bw * 0.15;
        $y = $h - $pad - $bh;
        $text = $money ? tm_money($value) : (string) $value;
        $svg .= '<rect class="tm-bar" x="' . round($x, 1) . '" y="' . round($y, 1) . '" width="' . round($bw * 0.7, 1) . '" height="' . round(max($bh, 0.5), 1) . '" data-tip="' . tm_h($p[0] . ': ' . $text) . '"><title>' . tm_h($p[0] . ': ' . $text) . '</title></rect>';
        if ($n <= 12 || $i % (int) ceil($n / 10) === 0) {
            $svg .= '<text class="tm-chart-label" x="' . round($x + $bw * 0.35, 1) . '" y="' . ($h - 8) . '" text-anchor="middle">' . tm_h($p[0]) . '</text>';
        }
    }
    return $svg . '</svg><p class="tm-chart-tip" aria-live="polite"></p></figure>';
}
