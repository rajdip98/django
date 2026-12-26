# Integration guide

How to connect the module to the existing AI Examination Portal **without changing the portal's files**. Everything below is configuration inside `teacher_enterprise_module/config/config.php` (or environment variables), plus — only if you choose the callback adapter — one small new PHP file that you write.

## 1. Who is signed in (`auth.adapter`)

The module asks one question on every request: *who is this?* The answer is a principal of type `admin`, `teacher`, `student` or `service`. Three ways to answer it:

### a) `standalone` (default)

The module's own sign-in page (`index.php`) with its own accounts:

* **Admins** are listed in the config (`auth.admins`: e-mail, name, password hash). Nobody can create an admin from a web page.
* **Teachers** sign up on the page (if `allow_teacher_signup` is on) or are added by the admin; they wait as *pending* until the admin approves them.
* **Students** – the "Student (test)" tab and student sign-up work only when `env` is not `production`. On the live site students come from the portal (adapters b or c).

Use this to try the module, or if teachers should have separate logins.

### b) `session` — reuse the portal's PHP session

If the portal keeps the signed-in user in `$_SESSION`, the module can read it. Set the portal's session cookie name and the keys that hold the user (dots reach into nested arrays):

```php
'auth' => [
    'adapter' => 'session',
    'session' => [
        'session_name'           => 'PHPSESSID',        // the portal's session cookie
        'admin_flag_key'         => 'admin',            // truthy when an admin is signed in
        'admin_id_key'           => 'admin_email',
        'teacher_id_key'         => 'teacher_id',       // the portal's own teacher id
        'teacher_email_key'      => 'teacher_email',
        'teacher_name_key'       => 'teacher_name',
        'student_id_key'         => 'student_id',
        'student_email_key'      => 'student_email',
        'student_name_key'       => 'student_name',
        'student_registered_key' => 'student_verified', // truthy = registration complete
    ],
],
```

These key names are also the built-in defaults, so you only list the ones your portal names differently. The module and the portal must be on the same domain (they share the session cookie). The module keeps its own data under `$_SESSION['tm']` and never writes to the portal's keys.

### c) `callback` — ask a function of yours

Write one new file (for example `config/portal-auth.php`, outside the portal's code) with a function that returns who is signed in:

```php
<?php
function portal_tm_current_user(): ?array
{
    // Use the portal's own code here, e.g. its session or its user class.
    if (!empty($_SESSION['admin_logged_in'])) {
        return ['role' => 'admin', 'external_id' => 'admin', 'email' => $_SESSION['admin_email'] ?? '', 'name' => 'Admin'];
    }
    if (!empty($_SESSION['teacher_id'])) {
        return ['role' => 'teacher', 'external_id' => (string) $_SESSION['teacher_id'], 'email' => $_SESSION['teacher_email'], 'name' => $_SESSION['teacher_name']];
    }
    if (!empty($_SESSION['student_id'])) {
        return ['role' => 'student', 'external_id' => (string) $_SESSION['student_id'], 'email' => $_SESSION['student_email'],
                'name' => $_SESSION['student_name'], 'registered' => !empty($_SESSION['student_verified'])];
    }
    return null;   // nobody signed in
}
```

```php
'auth' => ['adapter' => 'callback', 'callback_file' => __DIR__ . '/portal-auth.php', 'callback' => 'portal_tm_current_user'],
```

With this adapter too the module joins the portal's PHP session (cookie name `auth.session.session_name`, default `PHPSESSID`), so `$_SESSION` in your function is the portal's. Your file is loaded **before** the session starts: if the portal keeps sessions somewhere special (database, Redis) or under another name, your file may include the portal's start-up file or call `session_start()` itself, and the module then uses that session.

Roles other than `admin`, `teacher` and `student`, or a teacher / student without `external_id`, count as "nobody signed in".

If the portal keeps admins and students in two different sessions (two cookie names), add `'session_opener' => 'your_function'`: a function in the same file that picks the right session and calls `session_start()`. The module calls it before your user function and then uses that session.

### Sign-in and sign-out links

With adapters b and c people sign in and out on the portal. Tell the module where:

```php
'portal_login_url'  => '/login.php',    // the module's sign-in page shows a "Sign in on the portal" button
'portal_logout_url' => '/logout.php',   // the dashboards' "Sign out" link goes here
```

(environment variables `TM_PORTAL_LOGIN_URL` and `TM_PORTAL_LOGOUT_URL`; a path on the site or an `https://` address). Three more links are optional: `portal_admin_url` (a "← Website admin panel" link at the top of the admin and teacher menus), `portal_home_url` (a "← Back to the website" link for students) and `portal_setup_url` (shown when the database or the module's tables are not ready yet). Signing out on the portal signs out of the module at the same moment, because they share the session.

### Linking portal users to module profiles

With adapters b and c, the first time a portal teacher opens the module a `tm_teacher_profiles` row is made for them (`external_user_id` = the portal's id) with status **pending**; the admin approves them once on the Teachers page. Students get a `tm_students` row the same way. Matching is by the portal's id, never by name. Turn off automatic profiles with `auto_provision_teachers => false` (then the admin adds teachers by hand, with the same e-mail).

**Registration rule:** a student can pay for and take an exam only when `registered` is true (adapter c) or the `student_registered_key` is truthy (adapter b). This is the "only after login and verified payment" rule.

## 2. Where people go

| Who | Address |
|---|---|
| Admin | `/teacher_enterprise_module/admin/index.php` |
| Teacher | `/teacher_enterprise_module/teacher/index.php` |
| Student (teachers' exams) | `/teacher_enterprise_module/student/index.php` |

Add these links to the portal's menus if you like; the pages check the role themselves, so a wrong link only shows "Not allowed".

## 3. Student payments

The student page offers every method that is configured:

* **UPI (always)** — shows the UPI ID / link; the student pays in any UPI app and types the 12-digit UTR; the admin checks the bank statement and presses *Approve* on the Payments page. A UTR can be used only once.
* **Razorpay** — set the three Razorpay values and the webhook (INSTALLATION.md §6). Flow: the module creates an order on Razorpay → Razorpay Checkout opens → the module checks Razorpay's signature (`order_id|payment_id`, HMAC-SHA256 with your key secret) → the webhook confirms again. Either confirmation alone is enough; both together still pay the teacher once.
* **PhonePe** — set the merchant id and salt key. The student is sent to PhonePe's page; PhonePe calls back with an `X-VERIFY` signature, and the return page also asks PhonePe for the status.

A teacher's share is credited **only** when a payment is verified as successful. Failed, pending, wrong-amount or wrong-currency payments credit nothing; a refund (from the admin or a Razorpay `refund.processed` notice) takes the same proportion of the teacher's share back.

### Recording payments made in the portal's own checkout

If students pay through the portal's existing payment code instead of the module's student page, keep using the module's verification path: create the payment with `api/payment-api.php action=create` for that student and exam, and let the gateway's webhook (pointed at the module) confirm it. Payments are never marked paid from a browser request without a gateway signature or an admin's check.

## 4. Commission

Default: teacher 30 %, platform 70 % (₹10 → ₹3 / ₹7). The admin can set a different share for one teacher or one exam on **Commission settings**; the most specific setting wins (exam > teacher > global). Each payment stores the rate used, so later changes never alter old payments. Shares are rounded down to the paisa for the teacher; the remainder goes to the platform, so the two always add up to the amount paid.

## 5. Teacher payouts

* **manual** (default): the admin approves a request, presses *I am sending it by hand*, sends the money from the bank / UPI app (the full account details are shown only to payout operators and every view is logged), then enters the bank reference (UTR). Only then does the wallet go down.
* **razorpayx**: the admin approves and presses *Send with RazorpayX*; RazorpayX's signed `payout.processed` notice marks it paid with the UTR; `payout.failed` / `payout.rejected` give the money back to the teacher's available balance; `payout.reversed` (returned by the bank later) puts it back too.

Teachers' bank account numbers are stored encrypted (AES-256-GCM with a key derived from `app_key`); teachers and the lists show only the last four digits.

## 6. Server-to-server calls

For scripts of the portal (for example a nightly report), create a token, store only its SHA-256 in `api_tokens` and send `Authorization: Bearer <token>`. A `service` token may read `admin-api.php?action=stats`; an `admin` token acts as an admin. Calls with a bearer token skip the session and CSRF check, so keep tokens secret and on the server.

## 7. Things the module will not do

* It does not create, change or delete any table or file of the portal.
* It does not send e-mails unless `mail.enabled` is on.
* It does not move money by itself: every payout needs an admin's approval, and manual payouts need the admin to confirm the bank reference.

## 8. Inside the Student Cart Online website (ready made)

The website's cPanel zip already puts this module in `public_html/teacher_enterprise_module/`, set up for the website:

* `config/config.php` and `config/database.php` only load `config/website-config.php` and `config/website-database.php`. There are no keys or passwords in the module's folder.
* **Sign-in:** the website's own. `../teacher-module-bridge.php` is the callback: the website's owner and System admins are module **admins**; teachers (staff with the *Exams* permission) are module **teachers**; signed-in students are **students**. Office staff without the *Exams* permission get nothing. Signing out of the website signs out of the module.
* **Database:** the website's own database, whichever it is: MySQL / MariaDB, PostgreSQL, or the database file (SQLite, shared with the website's own connection). Its tables are made by themselves the first time a module page or the set-up page opens. When the admin moves the website to a new database (Settings → Database), the `tm_` rows are copied along.
* **Set up:** nothing to press: the tables are made by themselves. Website admin → *Teacher Enterprise* → *Set up & payment keys* shows them and has **Check and repair the tables** (`includes/installer.php`, safe to press again). The module's secret key is made at the same time in the website's private folder, `contact-messages/teacher-module-key.php`: keep it in backups, because the audit log and payment checks are signed with it.
* **Payment keys:** typed on the same page and kept in `contact-messages/teacher-module-settings.php` (private). UPI uses the website's own UPI ID unless another is typed.
* **Menu:** the module's 13 admin pages are in the website admin menu under *Teacher Enterprise*; a teacher's 9 pages are in the teacher's own menu. A new teacher's profile waits for the admin's approval once (*Teacher Enterprise → Teachers*).

