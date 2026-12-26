<?php
/*
 * Test bootstrap shared by the four test suites.
 *
 * Each suite:
 *  1. creates a fresh MySQL/MariaDB database named tm_test_<random>,
 *  2. imports database/teacher_module_schema.sql and indexes.sql,
 *  3. writes a throwaway test configuration (random keys, mock gateway),
 *  4. starts PHP's built-in web server on a free local port,
 *  5. talks to the module over HTTP like a browser (cookies, CSRF tokens)
 *     and also calls the engines directly,
 *  6. drops the database at the end (keep it with TM_TEST_KEEP=1).
 *
 * Database for tests (environment variables):
 *   TM_TEST_DB_HOST (127.0.0.1)  TM_TEST_DB_PORT (3306)  TM_TEST_DB_SOCKET
 *   TM_TEST_DB_USER (root)       TM_TEST_DB_PASSWORD ('')
 * The user needs CREATE/DROP on databases named tm_test_*.
 * Run:  php tests/security-tests.php   (exit code 0 = all passed)
 */
declare(strict_types=1);

if (PHP_SAPI !== 'cli') {
    http_response_code(404);
    exit;
}

const TM_TEST_ADMIN_EMAIL = 'admin@example.test';
const TM_TEST_ADMIN_PASSWORD = 'admin-test-pass-1';
const TM_TEST_PASSWORD = 'teacher-test-pass-1';

final class TmTest
{
    public static $pass = 0;
    public static $fail = 0;
    public static $failures = [];
    public static $suite = '';
    public static $db = '';
    public static $tmp = '';
    public static $port = 0;
    public static $server = null;
    public static $config = [];
    public static $serverLog = '';
    public static $mockSecret = '';
    public static $extra = [];       // other processes started by a test (fake gateway)
    public static $t0 = 0.0;
}

function t_ok($cond, string $name, string $detail = ''): bool
{
    if ($cond) {
        TmTest::$pass++;
        echo "PASS  $name\n";
        return true;
    }
    TmTest::$fail++;
    TmTest::$failures[] = $name . ($detail !== '' ? ' — ' . $detail : '');
    echo "FAIL  $name" . ($detail !== '' ? "  ($detail)" : '') . "\n";
    return false;
}

function t_eq($expected, $actual, string $name): bool
{
    return t_ok($expected === $actual, $name, 'expected ' . var_export($expected, true) . ', got ' . var_export($actual, true));
}

function t_section(string $title): void
{
    echo "\n== $title ==\n";
}

function t_throws(callable $fn, string $class, string $name): bool
{
    try {
        $fn();
    } catch (Throwable $e) {
        return t_ok($e instanceof $class, $name, get_class($e) . ': ' . $e->getMessage());
    }
    return t_ok(false, $name, 'no exception');
}

/* The database the tests run on: TM_TEST_DB_DRIVER = mysql (default), pgsql or sqlite. */
function t_driver(): string
{
    $d = getenv('TM_TEST_DB_DRIVER') ?: 'mysql';
    return in_array($d, ['mysql', 'pgsql', 'sqlite'], true) ? $d : 'mysql';
}

function t_sqlite_file(string $dbName): string
{
    return TmTest::$tmp . '/' . $dbName . '.sqlite';
}

function t_pdo_admin(?string $dbName = null): PDO
{
    $opts = [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION];
    if (t_driver() === 'sqlite') {
        $pdo = new PDO('sqlite:' . t_sqlite_file($dbName ?? TmTest::$db), null, null, $opts + [PDO::ATTR_TIMEOUT => 10]);
        $pdo->exec('PRAGMA foreign_keys = ON');
        return $pdo;
    }
    if (t_driver() === 'pgsql') {
        $dsn = 'pgsql:host=' . (getenv('TM_TEST_DB_HOST') ?: '127.0.0.1') . ';port=' . (getenv('TM_TEST_DB_PORT') ?: '5432') . ';dbname=' . ($dbName ?: 'postgres');
        return new PDO($dsn, getenv('TM_TEST_DB_USER') ?: 'postgres', getenv('TM_TEST_DB_PASSWORD') ?: '', $opts);
    }
    $socket = getenv('TM_TEST_DB_SOCKET') ?: '';
    $dsn = $socket !== ''
        ? 'mysql:unix_socket=' . $socket . ($dbName ? ';dbname=' . $dbName : '') . ';charset=utf8mb4'
        : 'mysql:host=' . (getenv('TM_TEST_DB_HOST') ?: '127.0.0.1') . ';port=' . (getenv('TM_TEST_DB_PORT') ?: '3306') . ($dbName ? ';dbname=' . $dbName : '') . ';charset=utf8mb4';
    return new PDO($dsn, getenv('TM_TEST_DB_USER') ?: 'root', getenv('TM_TEST_DB_PASSWORD') ?: '', $opts);
}

/* Removes one of the safety triggers (only in a throwaway test database). */
function t_drop_trigger(string $name, string $table): void
{
    $sql = t_driver() === 'pgsql' ? "DROP TRIGGER IF EXISTS $name ON $table" : "DROP TRIGGER IF EXISTS $name";
    t_pdo_admin(TmTest::$db)->exec($sql);
}

/* Splits an SQL file into statements (quotes and comments respected). */
function t_sql_statements(string $sql): array
{
    $out = [];
    $buf = '';
    $len = strlen($sql);
    $quote = null;
    for ($i = 0; $i < $len; $i++) {
        $ch = $sql[$i];
        if ($quote !== null) {
            $buf .= $ch;
            if ($ch === '\\') {
                $buf .= $sql[++$i] ?? '';
            } elseif ($ch === $quote) {
                $quote = null;
            }
            continue;
        }
        if ($ch === '-' && substr($sql, $i, 3) === '-- ') {
            $end = strpos($sql, "\n", $i);
            $i = $end === false ? $len : $end;
            $buf .= "\n";
            continue;
        }
        if ($ch === "'" || $ch === '"' || $ch === '`') {
            $quote = $ch;
        }
        if ($ch === ';') {
            if (trim($buf) !== '') {
                $out[] = trim($buf);
            }
            $buf = '';
            continue;
        }
        $buf .= $ch;
    }
    if (trim($buf) !== '') {
        $out[] = trim($buf);
    }
    return $out;
}

function t_import(PDO $pdo, string $file): array
{
    $warnings = [];
    foreach (t_sql_statements((string) file_get_contents($file)) as $stmt) {
        try {
            $pdo->exec($stmt);
        } catch (PDOException $e) {
            $code = (string) ($e->errorInfo[1] ?? '');
            if ($code === '1061') {
                continue;   // index exists already
            }
            if (stripos($stmt, 'TRIGGER') !== false) {
                $warnings[] = 'trigger not created: ' . $e->getMessage();
                continue;
            }
            throw new RuntimeException('SQL failed in ' . basename($file) . ': ' . $e->getMessage() . "\n" . substr($stmt, 0, 300));
        }
    }
    return $warnings;
}

function t_free_port(): int
{
    $s = stream_socket_server('tcp://127.0.0.1:0', $errno, $errstr);
    $name = stream_socket_get_name($s, false);
    fclose($s);
    return (int) substr((string) $name, strrpos((string) $name, ':') + 1);
}

/* Sets everything up and loads the module. */
function t_setup(string $suite, array $configOverrides = []): void
{
    TmTest::$suite = $suite;
    TmTest::$t0 = microtime(true);
    echo "Teacher Enterprise Module — $suite\n";
    $root = dirname(__DIR__);
    TmTest::$db = 'tm_test_' . bin2hex(random_bytes(5));
    TmTest::$tmp = rtrim(getenv('TM_TEST_TMP') ?: sys_get_temp_dir(), '/') . '/' . TmTest::$db;
    @mkdir(TmTest::$tmp, 0700, true);
    if (t_driver() === 'mysql') {
        t_pdo_admin()->exec('CREATE DATABASE `' . TmTest::$db . '` CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci');
    } elseif (t_driver() === 'pgsql') {
        t_pdo_admin()->exec('CREATE DATABASE "' . TmTest::$db . '"');
    }
    register_shutdown_function('t_teardown');
    $pdo = t_pdo_admin(TmTest::$db);
    if (t_driver() === 'mysql') {
        $warnings = array_merge(t_import($pdo, $root . '/database/teacher_module_schema.sql'), t_import($pdo, $root . '/database/indexes.sql'));
    } else {
        require_once $root . '/includes/installer.php';   // the same translated tables the module makes by itself
        $warnings = tm_install_schema($pdo)['warnings'];
    }
    $pdo = null;
    foreach ($warnings as $w) {
        echo "NOTE  $w\n";
    }
    TmTest::$mockSecret = bin2hex(random_bytes(16));
    $config = array_replace_recursive([
        'env' => 'testing',
        'app_key' => bin2hex(random_bytes(32)),
        'base_path' => '',
        'display_offset_minutes' => 330,
        'auth' => [
            'adapter' => 'standalone',
            'admins' => [['email' => TM_TEST_ADMIN_EMAIL, 'name' => 'Test Admin', 'password_hash' => password_hash(TM_TEST_ADMIN_PASSWORD, PASSWORD_DEFAULT)]],
            'allow_teacher_signup' => true,
            'auto_provision_teachers' => true,
        ],
        'session' => ['name' => 'tm_test_session', 'idle_minutes' => 60],
        'api_tokens' => [],
        'payments' => [
            'razorpay' => ['key_id' => '', 'key_secret' => '', 'webhook_secret' => '', 'api_base' => 'https://api.razorpay.com'],
            'phonepe' => ['merchant_id' => '', 'salt_key' => '', 'salt_index' => '1', 'api_base' => ''],
            'upi' => ['vpa' => 'exam-fees@upi', 'payee_name' => 'Test Exams'],
            'mock' => ['secret' => TmTest::$mockSecret],
        ],
        'payouts' => ['provider' => 'mock', 'operators' => [], 'razorpayx' => ['key_id' => '', 'key_secret' => '', 'account_number' => '', 'webhook_secret' => '']],
        'uploads' => ['max_csv_bytes' => 2097152, 'max_csv_rows' => 500],
        'mail' => ['enabled' => false, 'from' => '', 'admin_to' => ''],
    ], $configOverrides);
    $socket = getenv('TM_TEST_DB_SOCKET') ?: '';
    if (t_driver() === 'sqlite') {
        $dbConfig = ['driver' => 'sqlite', 'path' => t_sqlite_file(TmTest::$db)];
    } elseif (t_driver() === 'pgsql') {
        $dbConfig = ['driver' => 'pgsql', 'host' => getenv('TM_TEST_DB_HOST') ?: '127.0.0.1', 'port' => (int) (getenv('TM_TEST_DB_PORT') ?: 5432),
                     'name' => TmTest::$db, 'user' => getenv('TM_TEST_DB_USER') ?: 'postgres', 'password' => getenv('TM_TEST_DB_PASSWORD') ?: ''];
    } else {
        $dbConfig = ['host' => getenv('TM_TEST_DB_HOST') ?: '127.0.0.1', 'port' => (int) (getenv('TM_TEST_DB_PORT') ?: 3306), 'socket' => $socket,
                     'name' => TmTest::$db, 'user' => getenv('TM_TEST_DB_USER') ?: 'root', 'password' => getenv('TM_TEST_DB_PASSWORD') ?: '', 'charset' => 'utf8mb4'];
    }
    TmTest::$config = $config;
    file_put_contents(TmTest::$tmp . '/config.php', "<?php\nreturn " . var_export($config, true) . ";\n");
    file_put_contents(TmTest::$tmp . '/database.php', "<?php\nreturn " . var_export($dbConfig, true) . ";\n");
    putenv('TM_CONFIG_FILE=' . TmTest::$tmp . '/config.php');
    putenv('TM_DATABASE_FILE=' . TmTest::$tmp . '/database.php');
    require_once $root . '/includes/helpers.php';
    t_start_server();
}

/* Loads every API file so tests can call their functions directly
   (the files only answer requests when they are the script being run). */
function t_load_apis(): void
{
    foreach (glob(dirname(__DIR__) . '/api/*.php') as $f) {
        require_once $f;
    }
}

function t_start_server(): void
{
    $root = dirname(__DIR__);
    TmTest::$port = t_free_port();
    TmTest::$serverLog = TmTest::$tmp . '/server.log';
    $env = array_merge(getenv(), ['TM_CONFIG_FILE' => TmTest::$tmp . '/config.php', 'TM_DATABASE_FILE' => TmTest::$tmp . '/database.php', 'PHP_CLI_SERVER_WORKERS' => '4']);
    $cmd = [PHP_BINARY, '-d', 'display_errors=0', '-d', 'log_errors=1', '-d', 'error_log=' . TmTest::$tmp . '/php-errors.log', '-d', 'error_reporting=-1',
            '-S', '127.0.0.1:' . TmTest::$port, '-t', $root];
    TmTest::$server = proc_open($cmd, [0 => ['file', '/dev/null', 'r'], 1 => ['file', TmTest::$serverLog, 'a'], 2 => ['file', TmTest::$serverLog, 'a']], $pipes, $root, $env);
    for ($i = 0; $i < 100; $i++) {
        $fp = @fsockopen('127.0.0.1', TmTest::$port, $errno, $errstr, 0.2);
        if ($fp) {
            fclose($fp);
            return;
        }
        usleep(100000);
    }
    throw new RuntimeException('The PHP test server did not start.');
}

/* Fires POST requests together with curl_multi. Each item: url (path),
   body, headers, cookies (optional cookie file, read only). */
function t_parallel(array $items): array
{
    $mh = curl_multi_init();
    $handles = [];
    foreach ($items as $i => $it) {
        $ch = curl_init('http://127.0.0.1:' . TmTest::$port . '/' . ltrim($it['url'], '/'));
        curl_setopt_array($ch, [CURLOPT_POST => true, CURLOPT_POSTFIELDS => $it['body'], CURLOPT_HTTPHEADER => $it['headers'] ?? [],
            CURLOPT_RETURNTRANSFER => true, CURLOPT_TIMEOUT => 60, CURLOPT_USERAGENT => 'tm-test-client']);
        if (!empty($it['cookies'])) {
            curl_setopt($ch, CURLOPT_COOKIEFILE, $it['cookies']);
        }
        curl_multi_add_handle($mh, $ch);
        $handles[$i] = $ch;
    }
    do {
        $st = curl_multi_exec($mh, $running);
        if ($running) {
            curl_multi_select($mh, 1.0);
        }
    } while ($running && $st === CURLM_OK);
    $out = [];
    foreach ($handles as $i => $ch) {
        $out[$i] = ['status' => (int) curl_getinfo($ch, CURLINFO_RESPONSE_CODE), 'json' => json_decode((string) curl_multi_getcontent($ch), true)];
        curl_multi_remove_handle($mh, $ch);
        curl_close($ch);
    }
    curl_multi_close($mh);
    return $out;
}

/* Starts tests/fake-gateway.php and returns its base URL. Call it before
   t_setup() and pass the URL in the configuration overrides. */
function t_start_fake_gateway(): string
{
    $port = t_free_port();
    $log = sys_get_temp_dir() . '/tm-fake-gateway-' . $port . '.log';
    $env = getenv();
    TmTest::$extra[] = proc_open([PHP_BINARY, '-S', '127.0.0.1:' . $port, __DIR__ . '/fake-gateway.php'],
        [0 => ['file', '/dev/null', 'r'], 1 => ['file', $log, 'a'], 2 => ['file', $log, 'a']], $pipes, __DIR__, $env);
    for ($i = 0; $i < 100; $i++) {
        $fp = @fsockopen('127.0.0.1', $port, $errno, $errstr, 0.2);
        if ($fp) {
            fclose($fp);
            return 'http://127.0.0.1:' . $port;
        }
        usleep(100000);
    }
    throw new RuntimeException('The fake gateway did not start.');
}

/* Starts a second copy of the module on its own port, on the same test
   database, with some settings changed (e.g. another sign-in adapter).
   Returns the port; give it to new TmClient($name, $port). */
function t_start_module_server(array $configOverrides): int
{
    $root = dirname(__DIR__);
    $port = t_free_port();
    $file = TmTest::$tmp . '/config-' . $port . '.php';
    file_put_contents($file, "<?php\nreturn " . var_export(array_replace_recursive(TmTest::$config, $configOverrides), true) . ";\n");
    $env = array_merge(getenv(), ['TM_CONFIG_FILE' => $file, 'TM_DATABASE_FILE' => TmTest::$tmp . '/database.php', 'PHP_CLI_SERVER_WORKERS' => '2']);
    $cmd = [PHP_BINARY, '-d', 'display_errors=0', '-d', 'log_errors=1', '-d', 'error_log=' . TmTest::$tmp . '/php-errors.log', '-d', 'error_reporting=-1',
            '-S', '127.0.0.1:' . $port, '-t', $root];
    TmTest::$extra[] = proc_open($cmd, [0 => ['file', '/dev/null', 'r'], 1 => ['file', TmTest::$serverLog, 'a'], 2 => ['file', TmTest::$serverLog, 'a']], $pipes, $root, $env);
    for ($i = 0; $i < 100; $i++) {
        $fp = @fsockopen('127.0.0.1', $port, $errno, $errstr, 0.2);
        if ($fp) {
            fclose($fp);
            return $port;
        }
        usleep(100000);
    }
    throw new RuntimeException('The second module server did not start.');
}

function t_teardown(): void
{
    static $done = false;
    if ($done) {
        return;
    }
    $done = true;
    foreach (TmTest::$extra as $proc) {
        if (is_resource($proc)) {
            proc_terminate($proc);
            proc_close($proc);
        }
    }
    if (is_resource(TmTest::$server)) {
        $status = proc_get_status(TmTest::$server);
        if (!empty($status['pid'])) {
            // the built-in server may run worker processes: stop the whole group
            @exec('pkill -P ' . (int) $status['pid'] . ' 2>/dev/null');
        }
        proc_terminate(TmTest::$server);
        proc_close(TmTest::$server);
    }
    if (TmTest::$db !== '' && !getenv('TM_TEST_KEEP')) {
        try {
            if (function_exists('tm_db')) {
                tm_db_close();
            }
            if (t_driver() === 'sqlite') {
                @unlink(t_sqlite_file(TmTest::$db));
            } elseif (t_driver() === 'pgsql') {
                t_pdo_admin()->exec('DROP DATABASE IF EXISTS "' . TmTest::$db . '" WITH (FORCE)');
            } else {
                t_pdo_admin()->exec('DROP DATABASE IF EXISTS `' . TmTest::$db . '`');
            }
        } catch (Throwable $e) {
            echo "NOTE  could not drop the test database: " . $e->getMessage() . "\n";
        }
    }
}

/* PHP errors written by the server while the suite ran (should be none). */
function t_php_errors(): array
{
    $f = TmTest::$tmp . '/php-errors.log';
    if (!is_file($f)) {
        return [];
    }
    return array_values(array_filter(file($f, FILE_IGNORE_NEW_LINES) ?: [], function ($l) {
        return trim($l) !== '';
    }));
}

function t_finish(): void
{
    $errors = t_php_errors();
    t_ok(!$errors, 'no PHP warnings or errors were logged by the server', $errors ? implode(' | ', array_slice($errors, 0, 3)) : '');
    $secs = round(microtime(true) - TmTest::$t0, 1);
    echo "\n" . TmTest::$suite . ': ' . TmTest::$pass . ' passed, ' . TmTest::$fail . " failed ({$secs}s)\n";
    if (TmTest::$failures) {
        echo "Failures:\n - " . implode("\n - ", TmTest::$failures) . "\n";
    }
    if (getenv('TM_TEST_REPORT')) {
        file_put_contents((string) getenv('TM_TEST_REPORT'), TmTest::$suite . '|' . TmTest::$pass . '|' . TmTest::$fail . '|' . $secs . "\n", FILE_APPEND);
    }
    t_teardown();
    exit(TmTest::$fail ? 1 : 0);
}

/* ----------------------------------------------------------------------
 * HTTP client that behaves like a browser
 * -------------------------------------------------------------------- */
final class TmClient
{
    public $cookies;
    public $csrf = '';
    public $name;
    public $lastStatus = 0;
    public $port = 0;

    public function __construct(string $name, int $port = 0)
    {
        $this->name = $name;
        $this->port = $port;
        $this->cookies = TmTest::$tmp . '/cookies-' . preg_replace('/\W/', '', $name) . '-' . bin2hex(random_bytes(3)) . '.txt';
    }

    public function request(string $method, string $path, array $opts = []): array
    {
        $url = 'http://127.0.0.1:' . ($this->port ?: TmTest::$port) . '/' . ltrim($path, '/');
        if (!empty($opts['query'])) {
            $url .= (strpos($url, '?') === false ? '?' : '&') . http_build_query($opts['query']);
        }
        $ch = curl_init($url);
        $headers = $opts['headers'] ?? [];
        curl_setopt_array($ch, [CURLOPT_CUSTOMREQUEST => $method, CURLOPT_RETURNTRANSFER => true, CURLOPT_HEADER => true,
            CURLOPT_COOKIEJAR => $this->cookies, CURLOPT_COOKIEFILE => $this->cookies, CURLOPT_TIMEOUT => 60, CURLOPT_FOLLOWLOCATION => false,
            CURLOPT_USERAGENT => 'tm-test-client']);
        if (isset($opts['json'])) {
            $headers[] = 'Content-Type: application/json';
            $headers[] = 'Accept: application/json';
            curl_setopt($ch, CURLOPT_POSTFIELDS, json_encode($opts['json']));
        } elseif (isset($opts['raw'])) {
            curl_setopt($ch, CURLOPT_POSTFIELDS, $opts['raw']);
        } elseif (isset($opts['form'])) {
            curl_setopt($ch, CURLOPT_POSTFIELDS, $opts['multipart'] ?? false ? $opts['form'] : http_build_query($opts['form']));
        }
        if (!empty($opts['accept_json'])) {
            $headers[] = 'Accept: application/json';
        }
        curl_setopt($ch, CURLOPT_HTTPHEADER, $headers);
        $resp = (string) curl_exec($ch);
        $status = (int) curl_getinfo($ch, CURLINFO_RESPONSE_CODE);
        $hsize = (int) curl_getinfo($ch, CURLINFO_HEADER_SIZE);
        curl_close($ch);
        $this->lastStatus = $status;
        $head = substr($resp, 0, $hsize);
        $body = substr($resp, $hsize);
        $location = preg_match('/^Location:\s*(.+)$/mi', $head, $m) ? trim($m[1]) : '';
        if (preg_match('/<meta name="csrf-token" content="([a-f0-9]+)"/', $body, $m) || preg_match('/name="_csrf" value="([a-f0-9]+)"/', $body, $m)) {
            $this->csrf = $m[1];
        }
        $json = json_decode($body, true);
        return ['status' => $status, 'headers' => $head, 'body' => $body, 'json' => is_array($json) ? $json : null, 'location' => $location];
    }

    /* Sends many API calls at the same moment (race tests). Each call is
       [action, data]. Returns the HTTP status of each, in order. */
    public function apiParallel(string $file, array $calls): array
    {
        return t_parallel(array_map(function ($c) use ($file) {
            return ['url' => 'api/' . $file, 'body' => json_encode(['action' => $c[0]] + $c[1]),
                    'headers' => ['Content-Type: application/json', 'Accept: application/json', 'X-CSRF-Token: ' . $this->csrf], 'cookies' => $this->cookies];
        }, $calls));
    }

    public function get(string $path, array $query = []): array
    {
        return $this->request('GET', $path, ['query' => $query]);
    }

    /* Calls an API action with JSON (CSRF header added). */
    public function api(string $file, string $action, array $data = [], string $method = 'POST'): array
    {
        if ($method === 'GET') {
            return $this->request('GET', 'api/' . $file, ['query' => ['action' => $action] + $data, 'accept_json' => true]);
        }
        return $this->request('POST', 'api/' . $file, ['json' => ['action' => $action] + $data, 'headers' => ['X-CSRF-Token: ' . $this->csrf]]);
    }

    /* Posts a page form (as a browser would, with _redirect). */
    public function form(string $file, string $action, array $fields, string $back = '/index.php'): array
    {
        return $this->request('POST', 'api/' . $file, ['form' => ['action' => $action, '_csrf' => $this->csrf, '_redirect' => $back] + $fields]);
    }

    public function login(string $role, string $email, string $password): bool
    {
        $this->get('index.php', ['tab' => $role]);
        $r = $this->request('POST', 'index.php', ['form' => ['do' => 'login', 'role' => $role, 'email' => $email, 'password' => $password, '_csrf' => $this->csrf]]);
        if ($r['status'] !== 303) {
            return false;
        }
        $this->refreshCsrf();
        return true;
    }

    /* The session's form token (it changes at sign-in). */
    public function refreshCsrf(): void
    {
        $r = $this->request('GET', 'api/teacher-api.php', ['query' => ['action' => 'csrf'], 'accept_json' => true]);
        if (!empty($r['json']['data']['csrf'])) {
            $this->csrf = $r['json']['data']['csrf'];
        }
    }
}

/* ----------------------------------------------------------------------
 * Data builders (through the module's own functions)
 * -------------------------------------------------------------------- */
function t_admin(): array
{
    return tm_principal('admin', TM_TEST_ADMIN_EMAIL, 'Test Admin', TM_TEST_ADMIN_EMAIL);
}

function t_teacher(string $name, string $email, string $status = 'active'): array
{
    $id = tm_insert('tm_teacher_profiles', ['name' => $name, 'email' => $email, 'password_hash' => password_hash(TM_TEST_PASSWORD, PASSWORD_DEFAULT), 'status' => $status]);
    tm_wallet_get($id);
    return tm_teacher_principal(tm_one('SELECT * FROM tm_teacher_profiles WHERE id = ?', [$id]));
}

function t_student(string $name, string $email): array
{
    $id = tm_insert('tm_students', ['name' => $name, 'email' => $email, 'password_hash' => password_hash(TM_TEST_PASSWORD, PASSWORD_DEFAULT), 'status' => 'active']);
    return tm_student_principal(tm_one('SELECT * FROM tm_students WHERE id = ?', [$id]), true);
}

function t_bank(array $teacher, string $title, int $questions = 3, bool $approve = true): array
{
    $bankId = tm_insert('tm_question_banks', ['teacher_id' => (int) $teacher['id'], 'title' => $title, 'subject' => 'Science']);
    $ids = [];
    for ($i = 1; $i <= $questions; $i++) {
        $q = tm_validate_question(['qtype' => 'mcq', 'question_text' => "$title question $i: what is $i + $i?", 'options' => [(string) (2 * $i), (string) (2 * $i + 1), 'none'], 'correct_answer' => 'A', 'marks' => '1']);
        $ids[] = tm_insert('tm_questions', ['bank_id' => $bankId, 'teacher_id' => (int) $teacher['id'], 'qtype' => 'mcq', 'question_text' => $q['question_text'],
            'options_json' => tm_json_encode($q['options']), 'correct_answer' => $q['correct_answer'], 'marks' => $q['marks'], 'difficulty' => 'easy',
            'status' => $approve ? 'approved' : 'pending', 'content_hash' => tm_question_hash($q['question_text'], 'mcq', $q['options'])]);
    }
    return ['id' => $bankId, 'question_ids' => $ids];
}

function t_exam(array $teacher, string $title, array $questionIds, int $pricePaise = 1000, bool $live = true): int
{
    $id = tm_insert('tm_teacher_exams', ['teacher_id' => (int) $teacher['id'], 'title' => $title, 'price_paise' => $pricePaise, 'duration_minutes' => 30,
        'status' => $live ? 'approved' : 'draft', 'visibility' => $live ? 'published' : 'private']);
    $pos = 0;
    foreach ($questionIds as $q) {
        tm_insert('tm_exam_questions', ['exam_id' => $id, 'question_id' => $q, 'position' => ++$pos]);
    }
    return $id;
}

/* A signed test-gateway notification. */
function t_mock_webhook(array $event): array
{
    $raw = json_encode($event);
    $c = new TmClient('gateway');
    return $c->request('POST', 'api/payment-api.php?action=webhook_mock', ['raw' => $raw, 'headers' => ['Content-Type: application/json', 'X-Mock-Signature: ' . hash_hmac('sha256', $raw, TmTest::$mockSecret)]]);
}

function t_wallet(int $teacherId): array
{
    return tm_one('SELECT * FROM tm_wallets WHERE teacher_id = ?', [$teacherId]);
}
