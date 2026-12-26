# Teacher Enterprise Module

A separate, self-contained module for an AI examination portal that adds:

* **Teacher privacy** – every teacher sees only their own question banks, questions, exams, students' results, payments and wallet. The check is made on the server for every request; hiding buttons is never relied on.
* **Question Vault** – banks and questions with admin approval, CSV upload, access requests (view / use in exams / edit / download, temporary or permanent), revoking, expiry, and **admin locks** that always win.
* **Revenue wallet** – when a student's exam payment is *verified*, the teacher's share (30 % by default: ₹10 → teacher ₹3, platform ₹7) is credited to the teacher's wallet through an **append-only double-entry ledger**.
* **Withdrawals and payouts** – teachers request a withdrawal, the amount is held at once (no double spending), the admin approves and sends the money (by hand through UPI / bank, or automatically through RazorpayX), and the wallet goes down only when the transfer is confirmed.
* **Admin control centre** – 13 admin pages: dashboard, teachers, vault, approvals, lock manager, access permissions, exams, revenue, wallets, withdrawals, payments, commission settings and a tamper-evident audit log.

Currency is INR, amounts are stored in paise (whole numbers), and the pages show Indian Standard Time.

## In the Student Cart Online website

The website's cPanel zip includes this module, already joined to the website: the same sign-in, the same database (MySQL, PostgreSQL or the website's database file), and its pages in the website admin menu (*Teacher Enterprise*). See [docs/INTEGRATION.md](docs/INTEGRATION.md), section 8.

## Built as an add-on

Everything lives in this one folder. It **does not change, rename or delete any file, table or setting of the existing website**. Its database tables all start with `tm_` and are new; it never writes to the portal's own tables. It can share the portal's database or use its own.

## What is where

```
teacher_enterprise_module/
├── index.php                sign-in / sign-up page (standalone mode)
├── admin/                   13 admin pages
├── teacher/                 9 teacher pages
├── student/index.php        students pay for and take teachers' exams
├── api/                     8 JSON APIs (teacher, question, permission, exam,
│                            payment, wallet, withdrawal, admin)
├── includes/                engines: security, auth, permissions, validation,
│                            commission, wallet ledger, payment gateways, audit
├── assets/css, assets/js    styles and scripts (no inline code: strict CSP)
├── config/                  *.example.php – copy to config.php / database.php
├── database/                teacher_module_schema.sql, indexes.sql, demo_data.sql
├── tests/                   4 automated test suites + runner
└── docs/                    INTEGRATION, DATABASE, API, SECURITY, TEST-REPORT
```

## Quick start (about 10 minutes)

1. Copy the folder into the website (for example `public_html/teacher_enterprise_module/`).
2. The tables are made by themselves on the first visit (MySQL / MariaDB, PostgreSQL or SQLite). By hand, if the database user may not create tables: import `database/teacher_module_schema.sql`, then `database/indexes.sql` (phpMyAdmin → Import, or the `mysql` command).
3. Copy `config/config.example.php` to `config/config.php` and `config/database.example.php` to `config/database.php`, then fill them in (or set the environment variables they read).
4. Open `https://your-site/teacher_enterprise_module/` and sign in as the admin you configured.

Full steps, web-server settings and the gateway webhooks: **[INSTALLATION.md](INSTALLATION.md)**.
Connecting it to the portal's existing sign-in and payments: **[docs/INTEGRATION.md](docs/INTEGRATION.md)**.

## Features that need your own accounts or keys

These parts are complete and tested against a stand-in gateway, but they work on the live site only after you add your own credentials:

| Feature | Needs | Without it |
|---|---|---|
| Razorpay checkout and webhooks | Razorpay key id, key secret, webhook secret | students can still pay by UPI (admin checks the UTR) |
| PhonePe payments | PhonePe merchant id and salt key | as above |
| Automatic teacher payouts | RazorpayX key, secret, account number, webhook secret | the admin pays by hand (UPI / bank) and confirms with the UTR |
| Using the portal's existing logins | the portal's session keys, or a small callback function | the module's own sign-in page (standalone mode) |
| E-mail notifications | a working PHP `mail()` on the server | notifications still appear inside the dashboards |

Nothing is faked on the live site: the test payment method ("mock") only works when `env` is not `production`.

## Tests

```
TM_TEST_DB_USER=... TM_TEST_DB_PASSWORD=... php tests/run-all.php
```

The four suites (permission, payment, wallet, security) cover the 14 required checks and more — 378 checks in all, run against a real database and the module's own web pages and APIs: all pass on MySQL/MariaDB, PostgreSQL and SQLite (`TM_TEST_DB_DRIVER=mysql|pgsql|sqlite`). See **[docs/TEST-REPORT.md](docs/TEST-REPORT.md)**.

## Requirements

PHP 7.4 or newer (written for 7.4, tested on 8.3) with PDO (MySQL, PostgreSQL or SQLite), OpenSSL, cURL, mbstring and JSON; MySQL 5.7+/8.0, MariaDB 10.3+, PostgreSQL 12+ or SQLite 3.24+; Apache (the `.htaccess` files are included) or Nginx (rules in INSTALLATION.md); HTTPS on the live site.
