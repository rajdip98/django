<?php
/*
 * Runs the automatic transaction check (refund-store.php: online payments, bank refunds, cancelled
 * exams, missing downloads) and the AI automation's jobs (auto-store.php) from the hosting's cron, so
 * they also run when nobody opens the website. Admin → AI Automation → "Run it even when nobody visits" shows the exact command:
 *   php -q /home/<user>/public_html/cron.php                      cPanel → Cron Jobs, every 5 minutes
 *   wget -q -O /dev/null "https://<domain>/cron.php?key=<key>"    when the cron cannot run PHP itself
 * Each job still runs only when it is on and due, and only one round runs at a time.
 * On the command line, --job=<job> runs that one job now (--job=paycheck: the transaction check), and --host=<domain> (with --http for a website
 * without https) sets the website's address for the links in emails, until the admin is next opened.
 */
require __DIR__ . '/site-layout.php';
$GLOBALS['SITE_REV_WATCH'] = true;   // jobs that publish something: open pages and the app update (contact-storage.php)

$cli = PHP_SAPI === 'cli';
$settings = contact_settings();
$say = function ($text) { echo $text, "\n"; };

if (!$cli) {
    header('Content-Type: text/plain; charset=utf-8');
    header('X-Content-Type-Options: nosniff');
    header('X-Robots-Tag: noindex, nofollow');
    header('Cache-Control: no-store');
    $dir = contact_storage_dir();
    if ($dir && form_rate_limited($dir, 'cron-key', 20, false)) {
        http_response_code(429);
        $say('Too many wrong keys. Please wait an hour.');
        exit;
    }
    $key = (string) ($settings['auto_key'] ?? '');
    if ($key === '' || !hash_equals($key, (string) ($_GET['key'] ?? ''))) {
        if ($dir) {
            form_rate_limited($dir, 'cron-key', 20);      // counts this wrong key
        }
        http_response_code(403);
        $say('This address runs the website’s automatic jobs. It needs the key shown in the admin (AI Automation).');
        exit;
    }
}

$opts = $cli ? (getopt('', ['job:', 'host:', 'http']) ?: []) : [];
$job = (string) ($opts['job'] ?? '');
if ($job !== '' && $job !== 'paycheck' && !isset(AUTO_JOBS[$job])) {
    $say('There is no job called "' . $job . '". The jobs are: paycheck, ' . implode(', ', array_keys(AUTO_JOBS)) . '.');
    exit(2);
}
if (isset($opts['host'])) {
    $host = strtolower(preg_replace('/[^A-Za-z0-9.:\-]/', '', (string) $opts['host']));
    if ($host !== '') {
        $where = ['host' => $host, 'https' => !isset($opts['http']), 'dir' => ''];
        auto_state_change(function ($s) use ($where) { $s['site'] = $where; return $s; });
    }
}
if ($cli && (string) (auto_state()['site']['host'] ?? '') === '') {
    $say('The website’s address is not known yet, so the links in emails would be wrong. Open the website’s admin once ' .
         '(or add --host=yourdomain.in to this command), then run it again.');
    exit(1);
}
// The transaction check: every run when it is on (it is not part of the AI automation), or alone with --job=paycheck.
$ac = ac_options($settings);
if ($job === 'paycheck' || ($job === '' && $ac['on'] && time() - (int) (ac_state()['last'] ?? 0) >= $ac['every'] * 60 - 30)) {
    $lines = ac_run($settings, $job === 'paycheck');
    $say('Transaction check: ' . ($lines ? implode(' ', $lines) : 'nothing new.'));
}
if ($job === 'paycheck') {
    exit(0);
}
if ($job === '' && !auto_on($settings)) {
    $say('The AI automation is off (Admin → AI Automation): only the transaction check runs.');
    exit(0);
}

$ran = auto_tick($settings, $job);
if (isset($ran[''])) {
    $say($ran['']);
} elseif (!$ran) {
    $say('No job was due just now.');
}
foreach ($ran as $name => $text) {
    if ($name !== '') {
        $say(AUTO_JOBS[$name][0] . ': ' . ($text !== '' ? $text : 'nothing to do.'));
    }
}
