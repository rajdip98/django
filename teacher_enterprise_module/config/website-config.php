<?php
/*
 * Teacher Enterprise Module: settings for running INSIDE the Student Cart Online
 * website (public_html/teacher_enterprise_module). The website's zip makes
 * config/config.php, which only loads this file.
 *
 *  - One sign-in: whoever is signed in on the website is signed in here
 *    (the website admin and System admins = admins; teachers = teachers;
 *    students = students). See ../../teacher-module-bridge.php.
 *  - The database: the website's MySQL database (Settings → Database in the
 *    website admin); the module only adds tables whose names start with tm_.
 *  - The secret key is made once and kept in the website's private folder
 *    (contact-messages/teacher-module-key.php, next to public_html): it is
 *    never in a zip, and a new zip does not change it.
 *  - Payment keys (Razorpay, PhonePe, RazorpayX) come from the server's
 *    environment variables, as in config.example.php.
 * No passwords or keys are written in this file.
 */

$site = dirname(__DIR__, 2);                       // public_html
$bridge = $site . '/teacher-module-bridge.php';
if (is_file($bridge)) {
    require_once $bridge;
}
$base = require __DIR__ . '/config.example.php';   // every setting and its environment variable

$base['app_key'] = function_exists('sco_tm_app_key') ? sco_tm_app_key() : '';
$base['base_path'] = getenv('TM_BASE_PATH') ?: '/' . basename(dirname(__DIR__));
$base['auth'] = array_merge($base['auth'], [
    'adapter' => 'callback',
    'callback_file' => $bridge,
    'callback' => 'sco_tm_current_user',
    'session_opener' => 'sco_tm_open_session',
    'allow_teacher_signup' => false,               // teachers are added in the website admin → Teacher
    'portal_login_url' => '/admin.html',
    'portal_logout_url' => '',
    'portal_admin_url' => '/admin.php',
        'portal_setup_url' => '/admin.php?view=tmsetup',
    'portal_home_url' => '/student.php',
]);
$base['auth']['session']['session_name'] = 'sco_student';

// Payment and payout keys typed in the website admin (Teacher Enterprise → Set up) win over the
// environment variables; the manual UPI payment uses the website's own UPI ID unless another is typed.
$saved = function_exists('sco_tm_saved_settings') ? sco_tm_saved_settings() : [];
$siteVals = function_exists('sco_tm_site_settings') ? sco_tm_site_settings() : ['upi_id' => '', 'upi_name' => '', 'to' => '', 'from' => ''];
$pick = function ($key, $current) use ($saved) {
    return isset($saved[$key]) && $saved[$key] !== '' ? $saved[$key] : $current;
};
$p = &$base['payments'];
$p['upi']['vpa'] = $pick('upi_vpa', $p['upi']['vpa'] !== '' ? $p['upi']['vpa'] : $siteVals['upi_id']);
$p['upi']['payee_name'] = $pick('upi_name', $siteVals['upi_name'] !== '' && !getenv('TM_UPI_PAYEE_NAME') ? $siteVals['upi_name'] : $p['upi']['payee_name']);
$p['razorpay']['key_id'] = $pick('rzp_key_id', $p['razorpay']['key_id']);
$p['razorpay']['key_secret'] = $pick('rzp_key_secret', $p['razorpay']['key_secret']);
$p['razorpay']['webhook_secret'] = $pick('rzp_webhook_secret', $p['razorpay']['webhook_secret']);
$p['phonepe']['merchant_id'] = $pick('pp_merchant_id', $p['phonepe']['merchant_id']);
$p['phonepe']['salt_key'] = $pick('pp_salt_key', $p['phonepe']['salt_key']);
$p['phonepe']['salt_index'] = $pick('pp_salt_index', $p['phonepe']['salt_index']);
unset($p);
$x = &$base['payouts'];
$x['provider'] = in_array($saved['payout_provider'] ?? '', ['manual', 'razorpayx'], true) ? $saved['payout_provider'] : $x['provider'];
$x['razorpayx']['key_id'] = $pick('rzpx_key_id', $x['razorpayx']['key_id']);
$x['razorpayx']['key_secret'] = $pick('rzpx_key_secret', $x['razorpayx']['key_secret']);
$x['razorpayx']['account_number'] = $pick('rzpx_account', $x['razorpayx']['account_number']);
$x['razorpayx']['webhook_secret'] = $pick('rzpx_webhook_secret', $x['razorpayx']['webhook_secret']);
unset($x);
if (($saved['mail'] ?? '') === '1' && $siteVals['to'] !== '') {      // email notices to the website's form-email address
    $base['mail'] = ['enabled' => true, 'from' => $siteVals['from'], 'admin_to' => trim(explode(',', $siteVals['to'])[0])];
}
return $base;
