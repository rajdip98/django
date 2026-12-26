# Security guide

Every rule below is enforced **on the server**, in PHP, for every request. Hidden buttons and JavaScript are only for convenience; calling the API directly gives exactly the same answers as using the pages.

## 1. Who may do what (RBAC)

| | Admin | Teacher (active) | Teacher (pending / suspended) | Student | Visitor |
|---|---|---|---|---|---|
| See all teachers, banks, questions, exams, payments, wallets, withdrawals | yes | — | — | — | — |
| Own banks, questions, exams | manage all | own only | read own profile only / signed out | — | — |
| Another teacher's bank | full | only with a granted permission, never while locked | — | — | — |
| Approve questions and exams, lock / unlock, decide any access request | yes | decide requests for own banks | — | — | — |
| Commission settings, adjustments, refunds, payouts, audit log | yes | — | — | — | — |
| Own wallet, earnings, withdrawals, payout accounts | — | own only | — | — | — |
| Pay for and take approved exams | — | — | — | yes (registered) | — |

How it is enforced:

* Every API action declares the roles that may call it; the router refuses others with 401 / 403 before the action runs.
* Every action that takes an id loads the row **together with its owner** and checks it (`tm_bank_require`, `tm_question_require`, `tm_exam_require`, the wallet and withdrawal functions). Another teacher's item answers **404**, exactly like a missing one, so ids cannot be probed.
* Lists are filtered in SQL by the signed-in teacher's id. A teacher cannot widen them with a `teacher_id` parameter (it is ignored for teachers).
* Teachers never send their own id or a balance: both come from the session and the ledger.
* Suspending a teacher ends their sessions at the next request; a pending teacher can only see their profile.

## 2. Locks and access requests

* An admin lock on a **bank, exam or teacher** wins over everything: while it is active the owner can only view, other teachers get 404, granted permissions stop working, and nothing can be edited, used in an exam or downloaded. Admins keep full access.
* Access is given per right — view, use in exams, edit, download — for a number of days or permanently. The giver may grant less than was asked, never more. Expired and revoked permissions stop at once; every grant, decision, revoke, lock and unlock is written to the audit log.
* A teacher with only "view" access sees questions **without** the correct answers and explanations; answers need the "use in exams", "edit" or "download" right.
* Students see questions only during an attempt they paid for, and never the answers.

## 3. Money safety

* A commission is created only inside the transaction that marks a payment **successful after verification** (gateway signature, gateway status check, or an admin's UTR check). The unique key `(payment_id, kind)` makes a second credit impossible even if two notifications arrive in the same millisecond (tested with 20 at once).
* Gateway notifications are stored by `(provider, event_id)` and processed once; the amount and currency must match the payment; a failure notice cannot undo a success.
* Wallet changes lock the wallet row (`SELECT … FOR UPDATE`), check the available balance, write balanced double-entry lines and an idempotency key, and bump a version number — all in one transaction. 10 parallel withdrawal requests on a balance that covers one: exactly one is accepted (tested).
* A withdrawal holds the money immediately; approval does not move money; only a confirmed payout reduces the balance. Rejected, cancelled and failed payouts give the money back once.
* Ledger, wallet transactions and audit log are append-only through database triggers. Corrections are new reversing entries.
* Bank account numbers are encrypted with AES-256-GCM; only payout operators see them in full, and every view is logged.

## 4. Web attacks

| Attack | Protection |
|---|---|
| CSRF | a random per-session token on every POST (field `_csrf` or header `X-CSRF-Token`, compared in constant time) plus an Origin / Referer same-site check; cookies are `SameSite=Lax` |
| XSS | every value is escaped when printed (`htmlspecialchars`, UTF-8); a strict Content-Security-Policy (`script-src 'self'`, no inline scripts or styles anywhere in the module); API answers are JSON with `default-src 'none'` |
| SQL injection | PDO prepared statements with real (not emulated) prepares for every query; sort columns come from fixed lists; ids must be positive whole numbers |
| Clickjacking | `X-Frame-Options: DENY` and `frame-ancestors 'none'` |
| Open redirects | `_redirect` only accepts paths inside the module; the only outside redirect is to PhonePe's own `https://*.phonepe.com/` pages |
| File uploads | CSV only, size and row limits, parsed as data (never executed), formulas at the start of cells neutralised in downloads |
| Information leaks | errors go to the server log; users see a plain message; library files in `includes/` answer 404 when opened directly; `.htaccess` closes config, database, tests and docs |
| Other headers | `X-Content-Type-Options: nosniff`, `Referrer-Policy: same-origin`, `Permissions-Policy`, and HSTS on HTTPS |

## 5. Sign-in and sessions

* Passwords are stored with `password_hash` (bcrypt or better, upgraded automatically); a wrong e-mail takes as long as a wrong password.
* 5 wrong passwords for one e-mail (or 30 from one IP address) block sign-in for 15 minutes; failures are logged.
* The session id is replaced at sign-in and sign-out; cookies are HttpOnly, SameSite=Lax and Secure on HTTPS; idle sessions end after 60 minutes (configurable).
* With the `session` or `callback` adapter the portal's own sign-in rules apply; the module adds its role and ownership checks on top.

## 6. Rate limits

Stored in the database, per person (or IP) and action: sign-in, sign-up, payment creation (30 per 10 minutes), UTR entry (10 per 10 minutes), withdrawal requests (20 per hour), payout account changes (20 per hour), CSV upload, exports, webhooks (600 per minute) and bad bearer tokens (20 per 10 minutes). Over the limit the API answers 429.

**Behind a proxy or CDN** (Cloudflare, a load balancer): the module uses `REMOTE_ADDR` and deliberately ignores `X-Forwarded-For`, which anyone can fake. Configure the web server (Apache `mod_remoteip`, Nginx `real_ip`) so that `REMOTE_ADDR` is the visitor's address, otherwise all visitors share one limit.

## 7. Audit log

Every admin action (approvals, rejections, locks, permission changes, commission changes, adjustments, refunds, payout steps, account views, exports) and the important teacher actions are logged with actor, time, IP address, browser, target and details. Each row is sealed with an HMAC of its content and the previous row's seal. **Audit logs → Check the chain** recomputes the chain and names the first row that was changed or removed. Teachers cannot read the audit log.

## 8. Secrets

* Keys and passwords come from `config/config.php` / `database.php` or environment variables, never from the code. Both files are git-ignored and closed to the web.
* Gateway secrets never reach the browser (only the Razorpay key id, which is public by design).
* `app_key` derives separate keys for the encryption of account numbers and for the audit seal (HKDF-SHA256). Keep it secret and backed up; changing it makes stored account numbers unreadable and the old audit chain unverifiable.

## 9. Checklist before going live

- [ ] `env` is `production` (mock payments and test students are then switched off)
- [ ] `app_key` is long, random and backed up
- [ ] HTTPS everywhere
- [ ] `config/`, `includes/`, `database/`, `tests/`, `docs/` answer 403 / 404 in the browser
- [ ] webhook secrets set in both the gateway dashboard and the config
- [ ] `TM_PAYOUT_OPERATORS` lists the admins who may send money
- [ ] the database user for the site is not the one used for the tests
- [ ] demo data not imported
- [ ] Audit logs → Check the chain says OK

## 10. Reporting a problem

If you find a security problem, write to the site owner privately (not in a public issue) with the steps to reproduce it.
