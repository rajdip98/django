<?php
/* Shared by contact.php and contact-messages.php: settings and the private folder for messages. */

if (basename($_SERVER['SCRIPT_FILENAME'] ?? '') === basename(__FILE__)) {
    http_response_code(404);
    exit;
}

function contact_settings() {
    $file = __DIR__ . '/contact-settings.php';
    if (is_file($file)) {
        $settings = include $file;
        if (is_array($settings)) {
            return $settings;
        }
    }
    return [];
}

/* True when $given matches the password in contact-settings.php: "password" (plain) or
   "password_sha256" + "salt" (sha256 of salt followed by the password). */
function contact_password_ok($settings, $given) {
    if ($given === '') {
        return false;
    }
    if (!empty($settings['password_sha256'])) {
        return hash_equals(strtolower($settings['password_sha256']), hash('sha256', ($settings['salt'] ?? '') . $given));
    }
    $plain = (string) ($settings['password'] ?? '');
    return $plain !== '' && hash_equals($plain, $given);
}

function contact_password_set($settings) {
    return !empty($settings['password_sha256']) || (string) ($settings['password'] ?? '') !== '';
}

/* A writable folder the web cannot reach: next to public_html when possible. */
function contact_storage_dir() {
    $candidates = [dirname(__DIR__) . '/contact-messages', __DIR__ . '/contact-messages'];
    foreach ($candidates as $dir) {
        if (!is_dir($dir)) {
            @mkdir($dir, 0700, true);
        }
        if (is_dir($dir) && is_writable($dir)) {
            // Harmless outside the web folder; inside it, the web server refuses the files.
            if (!file_exists($dir . '/.htaccess')) {
                @file_put_contents($dir . '/.htaccess', "Require all denied\nDeny from all\n");
            }
            return $dir;
        }
    }
    return null;
}
