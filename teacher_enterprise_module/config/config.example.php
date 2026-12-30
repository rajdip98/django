<?php
/*
 * Teacher Enterprise Module: example configuration.
 *
 * Copy this file to config/config.php and change it, OR keep it as it is
 * and set the environment variables it reads (TM_APP_KEY, ...).
 * Never put real keys in this example file and never commit config.php.
 *
 * A different file can be named with the environment variable
 * TM_CONFIG_FILE (an absolute path); the tests use that.
 */

$env = function (string $name, $default = '') {
    $value = getenv($name);
    return ($value === false || $value === '') ? $default : $value;
};

return [
    // 'production', 'development' or 'testing'. Mock payments and the
    // standalone student sign-up only work outside production.
    'env' => $env('TM_ENV', 'production'),

    // A long random secret (at least 32 characters). It signs the forms,
    // encrypts bank account numbers and seals the audit log.
    // Make one with:  php -r "echo bin2hex(random_bytes(32));"
    'app_key' => $env('TM_APP_KEY'),

    // The web address of this folder, without a trailing slash, e.g.
    // '/teacher_enterprise_module'. Empty: worked out from the request.
    'base_path' => $env('TM_BASE_PATH'),

    // Pages show times in Indian Standard Time (UTC + 5:30).
    'display_offset_minutes' => 330,

    // ------------------------------------------------------------------
    // Sign-in. See docs/INTEGRATION.md.
    //   'standalone' - the module's own sign-in page (teachers and students
    //                  in the tm_ tables, admins listed below)
    //   'session'    - reuse the existing portal's PHP session
    //   'callback'   - call your own PHP function that says who is signed in
    // ------------------------------------------------------------------
    'auth' => [
        'adapter' => $env('TM_AUTH_ADAPTER', 'standalone'),

        // Standalone admins. password_hash comes from:
        //   php -r "echo password_hash('your password', PASSWORD_DEFAULT);"
        'admins' => array_values(array_filter([
            $env('TM_ADMIN_EMAIL') ? [
                'email' => $env('TM_ADMIN_EMAIL'),
                'name' => $env('TM_ADMIN_NAME', 'Administrator'),
                'password_hash' => $env('TM_ADMIN_PASSWORD_HASH'),
            ] : null,
        ])),

        // Teachers may sign up on the sign-in page (standalone only). New
        // teachers wait for the admin's approval.
        'allow_teacher_signup' => $env('TM_ALLOW_TEACHER_SIGNUP', '1') === '1',

        // 'session' and 'callback' adapters: the module shares the portal's
        // PHP session (its own data stays under $_SESSION['tm']).
        // 'session' adapter: the keys that hold who is signed in. Keys may use
        // dots for nested arrays.
        'session' => [
            'session_name' => $env('TM_PORTAL_SESSION_NAME', 'PHPSESSID'),
            'admin_flag_key' => 'admin',            // truthy = an admin is signed in
            'admin_id_key' => 'admin_email',
            'teacher_id_key' => 'teacher_id',       // the portal's teacher id
            'teacher_email_key' => 'teacher_email',
            'teacher_name_key' => 'teacher_name',
            'student_id_key' => 'student_id',
            'student_email_key' => 'student_email',
            'student_name_key' => 'student_name',
            'student_registered_key' => 'student_verified',
        ],

        // 'callback' adapter: a file that defines the function, and its name.
        // The function returns null or an array, see docs/INTEGRATION.md.
        // The file is loaded before the session starts, so it may include the
        // portal's own start-up file (session handler, session_start()).
        'callback_file' => $env('TM_AUTH_CALLBACK_FILE'),
        'callback' => $env('TM_AUTH_CALLBACK', 'portal_tm_current_user'),

        // 'session' / 'callback': the portal's sign-in and sign-out pages, for
        // the module's "Sign in" and "Sign out" links (a path such as
        // '/login.php' or an https:// address). Empty: no link.
        'portal_login_url' => $env('TM_PORTAL_LOGIN_URL'),
        'portal_logout_url' => $env('TM_PORTAL_LOGOUT_URL'),
        // Optional links in the dashboards: back to the portal's admin panel
        // (admins and teachers), back to the portal's home (students), and the
        // page where the admin makes the module's tables (shown when they are missing).
        'portal_admin_url' => $env('TM_PORTAL_ADMIN_URL'),
        'portal_home_url' => $env('TM_PORTAL_HOME_URL'),
        'portal_setup_url' => $env('TM_PORTAL_SETUP_URL'),
        // 'callback': a function (in callback_file) that opens the portal's own
        // session when the portal does not use one plain PHP session, e.g. one
        // session for admins and another for students. Empty: the module starts
        // the session named session.session_name itself.
        'session_opener' => $env('TM_AUTH_SESSION_OPENER'),

        // New teachers seen through the session/callback adapter get a
        // profile automatically ('pending' until the admin approves).
        'auto_provision_teachers' => true,
    ],

    'session' => [
        'name' => 'tm_session',          // standalone only
        'idle_minutes' => 60,
    ],

    // Keys for server-to-server calls (Authorization: Bearer <token>).
    // Store only the sha256 of each token:
    //   php -r "echo hash('sha256', 'the token');"
    // A 'service' token may read the dashboard figures (admin-api.php
    // action=stats); an 'admin' token acts as an admin. Example: ['9f86d0…' => ['role' => 'service', 'name' => 'portal-sync']]
    'api_tokens' => $env('TM_SERVICE_TOKEN_SHA256')
        ? [strtolower((string) $env('TM_SERVICE_TOKEN_SHA256')) => ['role' => 'service', 'name' => 'portal-sync']]
        : [],

    // ------------------------------------------------------------------
    // Student payments. Keys come from the environment, never from here.
    // ------------------------------------------------------------------
    'payments' => [
        'razorpay' => [
            'key_id' => $env('TM_RAZORPAY_KEY_ID'),
            'key_secret' => $env('TM_RAZORPAY_KEY_SECRET'),
            'webhook_secret' => $env('TM_RAZORPAY_WEBHOOK_SECRET'),
            'api_base' => $env('TM_RAZORPAY_API_BASE', 'https://api.razorpay.com'),
        ],
        'phonepe' => [
            'merchant_id' => $env('TM_PHONEPE_MERCHANT_ID'),
            'salt_key' => $env('TM_PHONEPE_SALT_KEY'),
            'salt_index' => $env('TM_PHONEPE_SALT_INDEX', '1'),
            'api_base' => $env('TM_PHONEPE_API_BASE', 'https://api.phonepe.com/apis/hermes'),
        ],
        // Manual UPI: the student pays to this UPI ID and types the UTR; the
        // admin checks the bank statement and verifies it.
        'upi' => [
            'vpa' => $env('TM_UPI_VPA'),
            'payee_name' => $env('TM_UPI_PAYEE_NAME', 'Exam Portal'),
        ],
        // Development and tests only: never works when env is production.
        'mock' => [
            'secret' => $env('TM_MOCK_SECRET'),
        ],
    ],

    // ------------------------------------------------------------------
    // Teacher payouts.
    //   'manual'    - the admin sends the money by UPI / bank, then confirms
    //                 it with the UTR (no automatic transfer)
    //   'razorpayx' - automatic transfer through RazorpayX Payouts
    //   'mock'      - development and tests only
    // ------------------------------------------------------------------
    'payouts' => [
        'provider' => $env('TM_PAYOUT_PROVIDER', 'manual'),
        // Admins allowed to confirm a manual transfer. Empty = every admin.
        'operators' => array_values(array_filter(explode(',', (string) $env('TM_PAYOUT_OPERATORS')))),
        'razorpayx' => [
            'key_id' => $env('TM_RAZORPAYX_KEY_ID'),
            'key_secret' => $env('TM_RAZORPAYX_KEY_SECRET'),
            'account_number' => $env('TM_RAZORPAYX_ACCOUNT_NUMBER'),
            'webhook_secret' => $env('TM_RAZORPAYX_WEBHOOK_SECRET'),
            'api_base' => $env('TM_RAZORPAYX_API_BASE', 'https://api.razorpay.com'),
        ],
    ],

    'uploads' => [
        'max_csv_bytes' => 2 * 1024 * 1024,   // question CSV files
        'max_csv_rows' => 500,
    ],

    // Optional email notices (PHP mail()). Off by default; the dashboards
    // always show notifications.
    'mail' => [
        'enabled' => $env('TM_MAIL_ENABLED', '0') === '1',
        'from' => $env('TM_MAIL_FROM'),
        'admin_to' => $env('TM_MAIL_ADMIN_TO'),
    ],
];
