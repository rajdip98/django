<?php
/* Used by admin.php: the website check (finds and moves away files that do not belong on the
   website) and the settings (contact details in assets/site.js, contact-settings.php, the AI key). */

if (basename($_SERVER['SCRIPT_FILENAME'] ?? '') === basename(__FILE__)) {
    http_response_code(404);
    exit;
}

/* The website's own pages: name => what it is. */
const WEBSITE_PAGES = [
    'index.html' => 'Home page', 'exams.html' => 'Exams', 'about.html' => 'About us', 'faq.html' => 'Help & FAQ',
    'contact.html' => 'Contact us', 'login.html' => 'Log in', 'register.html' => 'Register',
    'privacy.html' => 'Privacy policy', 'terms.html' => 'Terms and conditions', 'refund.html' => 'Refund policy',
    '404.html' => '“Page not found” page', '403.html' => '“Access denied” page', 'admin.html' => 'Admin sign-in',
];
/* The other files the website needs. */
const WEBSITE_FILES = ['contact.php', 'register.php', 'contact-storage.php', 'admin.php', 'admin-tools.php',
                       'admin-exams.php', 'admin-extras.php', 'admin-shop.php', 'cert-store.php', 'reply-store.php', 'shop-store.php', 'school-store.php', 'admin-school.php', 'portal-store.php', 'admin-portal.php', 'pay-store.php', 'admin-pay.php', 'auto-store.php', 'admin-auto.php', 'security-store.php', 'admin-security.php', 'slides-store.php', 'admin-slides.php', 'slides.php', 'tick.php', 'admin-super.php', 'chat.php', 'chat-store.php', 'admin-chat.php', 'vault-store.php', 'admin-vault.php', 'share-store.php', 'admin-share.php', 'earn-store.php', 'admin-earn.php', 'timing-store.php', 'admin-timing.php', 'admin-tm.php', 'teacher-module-bridge.php', 'teacher_withdrawal_system.php', 'version.php', 'payment-webhook.php', 'cron.php', 'db-export.php', 'certificate.php', 'shop.php', 'order.php', 'notices.php', 'parent.php', 'marksheet.php', 'library.php', 'exam.php', 'student.php', 'exam-store.php', 'site-layout.php', 'site-db.php',
                       'contact-messages.php', 'assets/site.js', 'assets/style.css', 'assets/favicon.svg', 'assets/login-study.svg',
                       'assets/admin-exams.js', 'assets/admin-shop.js', 'assets/chat.js', 'assets/pdfjs/pdf.min.js', 'assets/pdfjs/pdf.worker.min.js',
                       '.htaccess', 'robots.txt', 'sitemap.xml'];
/* Every file of the website's own folders (assets/ and assets/pdfjs/). Anything else in them belongs to another
   program: an app unpacked into assets/ brings its own .htaccess and index.html, which then answer for the style
   sheet, the scripts and the pictures, so every page loads without them. The check moves such files away. */
const WEBSITE_ASSETS = ['admin-exams.js', 'admin-shop.js', 'apple-touch-icon.png', 'cert-logo.webp', 'chat.js', 'favicon.svg',
                        'icon-192.png', 'icon-512.png', 'icon-maskable-512.png', 'login-study.svg', 'site.js', 'style.css',
                        'pdfjs', 'pdfjs/LICENSE.txt', 'pdfjs/pdf.min.js', 'pdfjs/pdf.worker.min.js'];
/* Files and folders of the exam portal or of the setup that must never be on the public website. */
const PRIVATE_NAMES = '/^(CPANEL-SETUP\.txt|\.env.*|.+\.zip|.+\.py|.+\.pyc|.+\.sqlite3|requirements\.txt|DEPLOY\.md|' .
                      'README\.md|Procfile|Dockerfile|compose\.yaml|render\.yaml|vercel\.json|stderr\.log)$/i';
const PRIVATE_FOLDERS = ['exam_portal_app', 'exam_portal', 'deploy', 'templates', 'static', 'staticfiles',
                         'accounts', 'exams', 'portal', 'results', 'payments', 'ai_tools', 'venv', '.venv'];
const SKIP_FOLDERS = ['assets', '.well-known', 'cgi-bin', 'contact-messages', '.git', 'teacher_enterprise_module'];   // the module guards its own folders (.htaccess)

/* True when the file is a template of the exam portal (Django), which shows its code to visitors. */
function tools_is_template($path) {
    $text = @file_get_contents($path, false, null, 0, 65536);
    return is_string($text) && preg_match('/\{%-?\s*(extends|load|block|endblock|include|url|csrf_token|if|for|trans)\b/', $text);
}

function tools_relative($path) {
    return ltrim(substr($path, strlen(__DIR__)), '/');
}

/* Everything the website check found: problems (with the files the "Fix" button moves away),
   the state of each page, and settings to look at. */
function tools_check($settings) {
    $result = ['move' => [], 'broken_pages' => [], 'missing' => [], 'pages' => [], 'notes' => []];
    // Pages of the website itself.
    foreach (WEBSITE_PAGES as $name => $label) {
        $path = __DIR__ . '/' . $name;
        $state = !is_file($path) ? 'missing' : (tools_is_template($path) ? 'code' : 'ok');
        $result['pages'][] = ['name' => $name, 'label' => $label, 'state' => $state];
        if ($state === 'missing') {
            $result['missing'][] = $name;
        } elseif ($state === 'code') {
            $result['broken_pages'][] = $name;
        }
    }
    foreach (WEBSITE_FILES as $name) {
        if (!is_file(__DIR__ . '/' . $name)) {
            $result['missing'][] = $name;
        }
    }
    // Files that do not belong here: templates of the exam portal and private setup files.
    $count = 0;
    $walk = function ($folder, $depth) use (&$walk, &$result, &$count) {
        foreach (@scandir($folder) ?: [] as $name) {
            if ($name === '.' || $name === '..' || ++$count > 3000) {
                continue;
            }
            $path = $folder . '/' . $name;
            $top = $depth === 0;
            if (is_dir($path) && !is_link($path)) {
                if ($top && in_array($name, PRIVATE_FOLDERS, true)) {
                    $result['move'][] = ['path' => $path, 'why' => 'exam portal folder (program code and settings)'];
                } elseif (!($top && in_array($name, SKIP_FOLDERS, true)) && $depth < 3) {
                    $walk($path, $depth + 1);
                }
                continue;
            }
            if (!is_file($path)) {
                continue;
            }
            if (preg_match(PRIVATE_NAMES, $name)) {
                $result['move'][] = ['path' => $path, 'why' => 'private setup file (may contain passwords)'];
            } elseif (preg_match('/\.(html?|txt)$/i', $name) && !($top && isset(WEBSITE_PAGES[$name]))
                      && tools_is_template($path)) {
                $result['move'][] = ['path' => $path, 'why' => 'exam portal template (shows program code)'];
            }
        }
    };
    $walk(__DIR__, 0);
    // Another program's files in the website's own folders.
    foreach (['', 'pdfjs/'] as $sub) {
        foreach (@scandir(__DIR__ . '/assets/' . $sub) ?: [] as $name) {
            if ($name !== '.' && $name !== '..' && !in_array($sub . $name, WEBSITE_ASSETS, true)) {
                $result['move'][] = ['path' => __DIR__ . '/assets/' . $sub . $name,
                                     'why' => $name === '.htaccess' || preg_match('/^index\./i', $name)
                                         ? "another program's file: it stops the website's style, scripts and pictures from loading"
                                         : "not part of the website (another program's file in its assets folder)"];
            }
        }
    }
    // Settings worth a look.
    $htaccess = @file_get_contents(__DIR__ . '/.htaccess');
    if ($htaccess !== false && (strpos($htaccess, 'contact-settings') === false || strpos($htaccess, 'site-db') === false || strpos($htaccess, 'reply-store') === false)) {
        $result['notes'][] = ['bad', 'The .htaccess file is an old version: upload the website zip again.'];
    }
    $site = tools_site_values();
    if ($site['email'] === '' && $site['phone'] === '' && $site['whatsapp'] === '') {
        $result['notes'][] = ['warn', 'No email, phone or WhatsApp is shown on the contact page yet.', 'settings'];
    }
    if (trim((string) ($settings['to'] ?? '')) === '') {
        $result['notes'][] = ['warn', 'Contact messages are saved, but not emailed to you: set the address for form emails.', 'settings'];
    }
    if (!function_exists('mail')) {
        $result['notes'][] = ['warn', 'This server cannot send email from PHP (mail() is turned off). Messages are still saved here.'];
    }
    $result['problems'] = count($result['move']) + count($result['broken_pages']) + count($result['missing']);
    return $result;
}

/* Moves the files the check found into a private folder (nothing is deleted). Returns [moved, folder, errors]. */
function tools_fix($dir, $settings) {
    $check = tools_check($settings);
    if (!$check['move']) {
        return [0, '', []];
    }
    $target = $dir . '/removed-from-website/' . date('Y-m-d_His');
    if (!is_dir($target) && !@mkdir($target, 0700, true)) {
        return [0, '', ['The folder for moved files could not be created.']];
    }
    $home = dirname(__DIR__);
    $moved = 0;
    $errors = [];
    foreach ($check['move'] as $item) {
        $path = $item['path'];
        $rel = tools_relative($path);
        // The exam portal's folder belongs next to public_html (Setup Python App uses it there).
        $dest = basename($path) === 'exam_portal_app' && basename(__DIR__) === 'public_html'
                && !file_exists($home . '/exam_portal_app') && is_writable($home)
            ? $home . '/exam_portal_app' : $target . '/' . $rel;
        if (!is_dir(dirname($dest))) {
            @mkdir(dirname($dest), 0700, true);
        }
        if (@rename($path, $dest)) {
            $moved++;
        } else {
            $errors[] = $rel;
        }
    }
    // Folders left empty by the move go too.
    foreach (array_reverse($check['move']) as $item) {
        for ($folder = dirname($item['path']); strlen($folder) > strlen(__DIR__); $folder = dirname($folder)) {
            if (!@rmdir($folder)) {
                break;
            }
        }
    }
    return [$moved, $target, $errors];
}

/* ---- Settings shown on the website: the SITE block at the top of assets/site.js ---- */

const SITE_KEYS = ['email', 'phone', 'whatsapp', 'notice', 'logo', 'logo_name', 'developer', 'developer_phone'];   // logo: the uploaded logo's file name; logo_name: "0" hides the name beside it
const SITE_SAVED = 'site-settings.json';   // a private copy, put back when a new zip replaced assets/site.js

function tools_site_values() {
    $js = (string) @file_get_contents(__DIR__ . '/assets/site.js');
    $values = [];
    foreach (SITE_KEYS as $key) {
        $values[$key] = preg_match('/^\s*' . $key . ':\s*("(?:[^"\\\\]|\\\\.)*")/m', $js, $m)
            ? (string) json_decode($m[1]) : '';
    }
    return $values;
}

/* Writes new values into assets/site.js. Returns an error message, or '' when saved. */
function tools_save_site_values($new) {
    $file = __DIR__ . '/assets/site.js';
    $js = @file_get_contents($file);
    if ($js === false) {
        return 'assets/site.js was not found. Upload the website zip again.';
    }
    foreach (SITE_KEYS as $key) {
        if (!array_key_exists($key, $new)) {
            continue;
        }
        $value = json_encode((string) $new[$key], JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_HEX_TAG);
        $count = 0;
        $js = preg_replace_callback('/^(\s*' . $key . ':\s*)"(?:[^"\\\\]|\\\\.)*"/m',
            function ($m) use ($value) { return $m[1] . $value; }, $js, 1, $count);
        if (!$count) {
            if (!in_array($key, ['notice', 'logo', 'logo_name', 'developer', 'developer_phone'], true)) {
                return "assets/site.js is an old version (no “{$key}” line). Upload the website zip again.";
            }
            $js = preg_replace('/^(var SITE = \{\s*\n)/m', '$1  ' . $key . ': ' . $value . ",\n", $js, 1);
        }
    }
    if (@file_put_contents($file, $js, LOCK_EX) === false) {
        return 'assets/site.js could not be saved: in cPanel → File Manager, give it permission 644 and try again.';
    }
    $dir = contact_storage_dir();
    if ($dir) {
        @file_put_contents($dir . '/' . SITE_SAVED, json_encode(array_intersect_key(tools_site_values(), array_flip(SITE_KEYS))), LOCK_EX);
    }
    site_rev_bump();   // the help email, phone, notice bar, logo…: open pages and the app update
    return '';
}

/* Uploading the website zip again replaces assets/site.js with empty settings: put the saved ones back. */
function tools_restore_site_values() {
    $dir = contact_storage_dir();
    $saved = $dir ? json_decode((string) @file_get_contents($dir . '/' . SITE_SAVED), true) : null;
    if (!is_array($saved)) {
        return;
    }
    // Each value the new file left empty gets its saved value back (the zip may fill in some, such as the developer's name).
    $now = tools_site_values();
    $back = [];
    foreach (array_intersect_key($saved, array_flip(SITE_KEYS)) as $key => $value) {
        if (($now[$key] ?? '') === '' && (string) $value !== '') {
            $back[$key] = (string) $value;
        }
    }
    if ($back) {
        tools_save_site_values($back);
    }
}

/* ---- contact-settings.php: where form emails go, and the admin password ---- */

function tools_save_settings($settings) {
    $keep = [];
    foreach (['to', 'from', 'site_name', 'salt', 'password_sha256', 'password', 'anthropic_key', 'gemini_key', 'gemini_model', 'ai_first', 'ai_speed',
              'openrouter_key', 'openrouter_model', 'free_service', 'free_key', 'free_model',
              'custom_service', 'custom_url', 'custom_name', 'custom_key', 'custom_model',
              'cert_org', 'cert_title', 'cert_signer', 'cert_signer_role', 'cert_design', 'cert_auto', 'cert_mail', 'cert_participation', 'cert_ai',
              'site_logo', 'site_logo_name', 'site_logo_cert', 'grade_scale', 'level_marks',
              'addon_shop', 'addon_library', 'addon_notices', 'addon_parents', 'addon_register', 'addon_regcode', 'addon_wallet', 'addon_gateway', 'addon_phonepe', 'addon_automation', 'addon_vault', 'vault_hash', 'addon_earnings', 'teacher_share', 'payout_min',
              'wallet_min', 'wallet_max', 'wallet_cap', 'wallet_topup',
              'gw_key_id', 'gw_key_secret', 'gw_webhook_secret', 'gw_only', 'gw_mail',
              'pp_client_id', 'pp_client_secret', 'pp_client_version', 'pp_mode', 'pp_hook_user', 'pp_hook_pass',
              'ac_on', 'ac_every', 'ac_mail', 'ac_dupe', 'rf_exam_cancel', 'rf_download', 'rf_wait', 'rf_to', 'rf_days', 'rf_trust',
              'auto_off', 'auto_key', 'auto_feedback_mail', 'auto_digest_to',
              'reply_mode', 'reply_signature', 'reply_notes', 'chat_off', 'chat_name', 'chat_hello', 'chat_day_max',
              'upi_id', 'upi_name', 'upi_qr', 'shop_note', 'shop_need_shot', 'shop_notify', 'shop_notify_new',
              'shop_auto', 'shop_auto_max', 'shop_auto_day', 'shop_auto_utrdate', 'exam_fee',
              'tfa_owner', 'tfa_email', 'tfa_staff', 'tfa_trust', 'tfa_alert', 'tfa_backup', 'tfa_backup_salt', 'sess_gen',
              'slides_auto', 'slides_fit', 'super_salt', 'super_sha256', 'super_email',
              'db_driver', 'db_host', 'db_port', 'db_name', 'db_user', 'db_password'] as $key) {
        if (isset($settings[$key]) && (string) $settings[$key] !== '') {
            $keep[$key] = (string) $settings[$key];
        }
    }
    $php = "<?php\n// Website settings (private): \"to\" receives the contact and registration emails\n" .
           "// (several: separate with commas); \"gemini_key\" (Google, free), \"anthropic_key\" (Claude), \"openrouter_key\", \"free_key\", \"custom_key\" are AI keys;\n" .
           "// \"db_...\" is the MySQL database (student2_exam_portal) the website keeps its data in.\n" .
           "// Changed in the website admin, Settings.\n" .
           'return ' . var_export($keep, true) . ";\n";
    $file = __DIR__ . '/contact-settings.php';
    $before = is_file($file) ? contact_settings() : [];
    if (@file_put_contents($file, $php, LOCK_EX) === false) {
        return false;
    }
    @chmod($file, 0600);
    if (function_exists('opcache_invalidate')) {
        @opcache_invalidate($file, true);
    }
    // A setting visitors see (the name, logo, add-ons, prices, payment ways, chat, slides…): open pages and the app update.
    foreach (TOOLS_PUBLIC_SETTINGS as $key) {
        if ((string) ($before[$key] ?? '') !== (string) ($keep[$key] ?? '')) {
            site_rev_bump();
            break;
        }
    }
    return true;
}

const TOOLS_PUBLIC_SETTINGS = ['site_name', 'site_logo', 'site_logo_name', 'addon_shop', 'addon_library', 'addon_notices', 'addon_parents',
    'addon_register', 'addon_wallet', 'addon_gateway', 'addon_phonepe', 'wallet_min', 'wallet_max', 'wallet_cap', 'wallet_topup', 'gw_only',
    'upi_id', 'upi_name', 'upi_qr', 'shop_note', 'shop_need_shot', 'exam_fee', 'grade_scale', 'level_marks', 'chat_off', 'chat_name', 'chat_hello',
    'slides_auto', 'slides_fit', 'cert_org', 'cert_title', 'cert_design', 'cert_auto', 'cert_participation'];

function tools_valid_emails($list) {
    $emails = array_filter(array_map('trim', explode(',', $list)), 'strlen');
    foreach ($emails as $email) {
        if (!filter_var($email, FILTER_VALIDATE_EMAIL)) {
            return null;
        }
    }
    return implode(', ', $emails);
}
