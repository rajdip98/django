# Installation guide

This guide installs the Teacher Enterprise Module next to an existing website without touching any of the website's files or tables.

## 1. What you need

* PHP 7.4 or newer with the extensions **pdo_mysql, openssl, curl, mbstring, json** (all are standard on Indian shared hosting such as Hostinger, BigRock, GoDaddy).
* One of: MySQL 5.7+ / 8.0 or MariaDB 10.3+ (extension `pdo_mysql`), PostgreSQL 12+ (`pdo_pgsql`), or a SQLite database file (`pdo_sqlite`). The database user needs `CREATE`, `ALTER`, `INDEX`, `INSERT`, `SELECT`, `UPDATE`, `DELETE` and, for the protective triggers, `TRIGGER`.
* **The tables are made by themselves** on the first visit (`includes/installer.php`), in the right form for each of the three databases. Importing the SQL files below by hand is only needed when the database user may not create tables.
* HTTPS on the live site (the session cookie is marked Secure automatically on HTTPS).

## 2. Upload the folder

Upload `teacher_enterprise_module/` into the web root, e.g.

```
public_html/
├── (your existing website — unchanged)
└── teacher_enterprise_module/
```

The address will be `https://your-site/teacher_enterprise_module/`. Another folder name works too; set `base_path` if the module cannot work out its own address (rare).

## 3. Create the tables

In phpMyAdmin choose the database (the portal's own database is fine — every table starts with `tm_`), then **Import** these files in this order:

1. `database/teacher_module_schema.sql` — 23 tables, 6 protective triggers, the default commission settings (teacher 30 %, exam price ₹10, smallest withdrawal ₹100).
2. `database/indexes.sql` — extra indexes for fast dashboards.
3. *(optional, test sites only)* `database/demo_data.sql` — three demo teachers, two demo students, three question banks and four exams. All demo accounts use the password written at the top of the file. Do not import it on the live site.

From a terminal:

```
mysql -u DBUSER -p DBNAME < database/teacher_module_schema.sql
mysql -u DBUSER -p DBNAME < database/indexes.sql
```

If phpMyAdmin says the triggers could not be created (some shared hosts do not give the `TRIGGER` right), the module still works; the triggers are an extra guard that makes the ledger and audit tables append-only at database level. Ask your host to enable `TRIGGER` for your user and import the last part of the schema file again.

## 4. Configure

Copy the two example files and fill them in:

```
config/config.example.php   →  config/config.php
config/database.example.php →  config/database.php
```

Every setting can instead come from an environment variable (the example files read them), which keeps secrets out of files. The most important settings:

| Setting | Environment variable | What to put |
|---|---|---|
| `env` | `TM_ENV` | `production` on the live site |
| `app_key` | `TM_APP_KEY` | a long random secret: `php -r "echo bin2hex(random_bytes(32));"` — keep it safe; it encrypts teachers' bank account numbers and seals the audit log, so **never change it after going live** |
| database | `TM_DB_DRIVER` (`mysql`, `pgsql` or `sqlite`), `TM_DB_HOST`, `TM_DB_PORT`, `TM_DB_NAME`, `TM_DB_USER`, `TM_DB_PASSWORD` (or `TM_DB_SOCKET`); for SQLite `TM_DB_PATH` | your database details |
| `auth.adapter` | `TM_AUTH_ADAPTER` | `standalone` (own sign-in page), `session` or `callback` (use the portal's logins — see docs/INTEGRATION.md) |
| admin (standalone) | `TM_ADMIN_EMAIL`, `TM_ADMIN_NAME`, `TM_ADMIN_PASSWORD_HASH` | the hash comes from `php -r "echo password_hash('your password', PASSWORD_DEFAULT);"` — the password itself is never stored |
| portal pages | `TM_PORTAL_LOGIN_URL`, `TM_PORTAL_LOGOUT_URL` | with `session` / `callback`: the portal's sign-in and sign-out pages |
| teacher sign-up | `TM_ALLOW_TEACHER_SIGNUP` | `1` lets teachers register themselves (they wait for approval); `0` = only the admin adds teachers |
| UPI | `TM_UPI_VPA`, `TM_UPI_PAYEE_NAME` | the UPI ID students pay exam fees to |
| Razorpay | `TM_RAZORPAY_KEY_ID`, `TM_RAZORPAY_KEY_SECRET`, `TM_RAZORPAY_WEBHOOK_SECRET` | from the Razorpay dashboard (optional) |
| PhonePe | `TM_PHONEPE_MERCHANT_ID`, `TM_PHONEPE_SALT_KEY`, `TM_PHONEPE_SALT_INDEX` | from PhonePe for Business (optional) |
| payouts | `TM_PAYOUT_PROVIDER` | `manual` (admin pays by UPI / bank) or `razorpayx` |
| RazorpayX | `TM_RAZORPAYX_KEY_ID`, `TM_RAZORPAYX_KEY_SECRET`, `TM_RAZORPAYX_ACCOUNT_NUMBER`, `TM_RAZORPAYX_WEBHOOK_SECRET` | only for automatic payouts |
| payout operators | `TM_PAYOUT_OPERATORS` | comma-separated admin e-mails allowed to send and confirm payouts; empty = every admin |
| e-mail | `TM_MAIL_ENABLED`, `TM_MAIL_FROM`, `TM_MAIL_ADMIN_TO` | optional e-mail copies of notifications |

The real `config.php` and `database.php` are listed in `.gitignore` and are closed to the web by `config/.htaccess`.

## 5. Web server

### Apache (most shared hosting)

Nothing to do: the `.htaccess` files in the module close `config/`, `includes/`, `database/`, `tests/` and `docs/`, and stop `.sql`, `.md` and example files from being downloaded.

### Nginx

Add inside the site's `server { }` block (adjust the folder name):

```
location ~ ^/teacher_enterprise_module/(config|includes|database|tests|docs)/ { deny all; return 404; }
location ~ ^/teacher_enterprise_module/.*\.(sql|md|example\.php|log)$       { deny all; return 404; }
location ~ ^/teacher_enterprise_module/.*\.php$ {
    include fastcgi_params;
    fastcgi_param SCRIPT_FILENAME $document_root$fastcgi_script_name;
    fastcgi_pass unix:/run/php/php-fpm.sock;
}
```

As a second safety net, the files in `includes/` answer "404" if they are ever opened directly.

## 6. Payment gateway webhooks

Set these addresses in the gateway dashboards (replace the domain):

| Gateway | Webhook URL | Events | Secret |
|---|---|---|---|
| Razorpay | `https://your-site/teacher_enterprise_module/api/payment-api.php?action=webhook_razorpay` | `payment.captured`, `order.paid`, `payment.failed`, `refund.processed` | the same value as `TM_RAZORPAY_WEBHOOK_SECRET` |
| RazorpayX | `https://your-site/teacher_enterprise_module/api/payment-api.php?action=webhook_razorpayx` | `payout.processed`, `payout.failed`, `payout.rejected`, `payout.reversed` | `TM_RAZORPAYX_WEBHOOK_SECRET` |
| PhonePe | sent automatically with every payment (`action=webhook_phonepe`) | — | checked with your salt key (X-VERIFY) |

Every notification is checked with its signature, stored once (a repeat is answered "duplicate" and changes nothing) and processed inside one database transaction. No cron job is needed.

## 7. First sign-in and checks

1. Open `https://your-site/teacher_enterprise_module/`, choose **Admin**, sign in.
2. **Commission settings** — check the teacher share (30 %), the default exam price and the smallest withdrawal.
3. **Teachers** — approve waiting teachers or add one.
4. **Audit logs → Check the chain** — should say the chain is complete.
5. **Wallets → Check every wallet against the ledger** — should report no differences.

## 8. Running the tests (optional, on a test server)

The tests create and delete their own throwaway databases named `tm_test_…`; never point them at the live database server unless that user can only touch `tm_test_%` databases.

```
export TM_TEST_DB_HOST=127.0.0.1 TM_TEST_DB_USER=tmtest TM_TEST_DB_PASSWORD=...
php tests/run-all.php
```

## 9. Updating and removing

* **Updating**: replace the module's files except `config/config.php` and `config/database.php`. New database changes, if any, come as a separate SQL file.
* **Removing**: delete the folder, then drop the tables whose names start with `tm_` (only after exporting them — they hold teachers' earnings and the payout history).

## Troubleshooting

| You see | Do this |
|---|---|
| An error page right after installing | the server error log names the cause: usually `config/config.php` / `database.php` missing, wrong database details, or "Set app_key … at least 32 characters" |
| Payment method missing on the student page | its keys are not set; UPI needs `TM_UPI_VPA` |
| Razorpay webhook shows "403" in the dashboard | the webhook secret differs from `TM_RAZORPAY_WEBHOOK_SECRET` |
| "Too many requests" | a rate limit (sign-in: 5 wrong passwords per e-mail per 15 minutes); wait and try again |
| PHP errors | they go to the server's error log, never to the page; look for lines starting `[teacher_enterprise_module]` |
