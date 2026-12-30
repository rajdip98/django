# Database guide

All tables are **new** and start with `tm_`. The module never reads from or writes to the portal's own tables. It runs on **MySQL / MariaDB** (engine InnoDB, utf8mb4), **PostgreSQL** and **SQLite**; times are in UTC (pages convert to IST).

The tables are made by themselves on the first visit: `includes/installer.php` turns the MySQL files below into the same tables for PostgreSQL and SQLite (ENUMs become CHECK rules, `ON UPDATE CURRENT_TIMESTAMP` becomes a trigger, and the 6 append-only triggers are written in each database's own language). The website's `database/studentcartonline_complete.*.sql` files hold all of it, ready to import. `database/README.md` has the same tables for MongoDB, Cassandra, Elasticsearch, Redis and the vector databases too (`php deploy/make_all_databases.php`). Money is stored as whole **paise** (`BIGINT`, ₹10 = 1000) and percentages as **basis points** (30 % = 3000), so there is never a rounding error from decimals.

Files, imported in this order:

| File | What it does |
|---|---|
| `database/teacher_module_schema.sql` | 23 tables, foreign keys, unique keys, 6 triggers, the global default settings |
| `database/indexes.sql` | 20 extra indexes for the lists and reports (re-run with `mysql --force`) |
| `database/demo_data.sql` | optional demo accounts and content for a test site |

## Tables

### People

| Table | Purpose | Key rules |
|---|---|---|
| `tm_teacher_profiles` | one row per teacher: name, e-mail, subject, status `pending / active / suspended`, who approved them | e-mail and portal id (`external_user_id`) are unique; `password_hash` is used only by the standalone sign-in |
| `tm_students` | students known to the module (mirrored from the portal on first visit) | unique e-mail and portal id |

Admins are not stored in a table: they come from the configuration or the portal.

### Question vault

| Table | Purpose | Key rules |
|---|---|---|
| `tm_question_banks` | a teacher's bank (title, subject, class) | `teacher_id` = owner |
| `tm_questions` | questions: type (MCQ, true/false, short answer), options, correct answer, explanation, marks, difficulty, status `pending / approved / rejected`, review note | unique `(bank_id, content_hash)` stops the same question being added twice; deleting is soft (`deleted_at`) |
| `tm_access_requests` | a teacher asks another teacher's bank for view / use / edit / download, for N days or permanently | `pending_guard` + unique key: only **one waiting request** per teacher per bank |
| `tm_question_permissions` | access that was granted: the four rights, start, expiry, revoked time and reason, who granted it (owner or admin) | unique `(bank_id, grantee_teacher_id)`; expired or revoked rows give no access |
| `tm_question_locks` | admin locks on a bank, an exam or a whole teacher, with reason and the lock / unlock history | `active_guard` + unique key: only **one active lock** per item; old locks stay as history |

### Exams and students

| Table | Purpose | Key rules |
|---|---|---|
| `tm_teacher_exams` | a teacher's exam: price, duration, visibility, status `draft / pending / approved / rejected` | students see only approved + published exams that are not locked |
| `tm_exam_questions` | which questions are in an exam and in what order | primary key `(exam_id, question_id)` |
| `tm_exam_payments` | a student's payment for an exam: amount, provider (`upi / razorpay / phonepe / mock`), gateway ids, UTR, status `created / pending_verification / success / failed / refunded`, refunded amount | unique gateway payment id, unique gateway order id and unique UTR: the same payment or UTR can never be used twice |
| `tm_exam_attempts` | a student's attempt: question order, answers, score | linked to the payment that allowed it |

### Money

| Table | Purpose | Key rules |
|---|---|---|
| `tm_commission_settings` | teacher share, default price, smallest withdrawal — globally, per teacher or per exam, with full history | `is_current` + unique key: one current setting per scope; old rows are kept |
| `tm_teacher_commissions` | the split of each verified payment: gross, rate used, teacher share, platform share | unique `(payment_id, kind)`: **one credit and at most one reversal per payment**, so a duplicate webhook can never pay twice |
| `tm_wallets` | one per teacher: balance, held (reserved) amount, totals earned / withdrawn / adjusted, `version` for optimistic locking | available = balance − reserved; changed only by the wallet engine, inside a transaction with the row locked |
| `tm_wallet_transactions` | every change to a wallet: type (`commission`, `commission_reversal`, `withdrawal_hold`, `withdrawal_release`, `withdrawal_payout`, `adjustment`), change, balance after, reference, unique idempotency key | **append-only** (triggers refuse UPDATE and DELETE) |
| `tm_wallet_ledger` | the double-entry lines of each transaction (debit / credit on accounts such as `teacher:12:available`, `teacher:12:reserved`, `platform:gateway`, `platform:revenue`, `platform:payouts`, `platform:adjustments`) | **append-only**; the lines of each transaction always add up to zero |
| `tm_payout_accounts` | teachers' UPI IDs and bank accounts | the account number is stored **encrypted** (AES-256-GCM) with only the last 4 digits in clear |
| `tm_withdrawal_requests` | a teacher's withdrawal: amount, account snapshot, status `pending / approved / processing / paid / rejected / cancelled / failed`, notes, bank reference | unique idempotency key: pressing the button twice makes one request |
| `tm_payout_transactions` | each attempt to send a withdrawal (`manual / mock / razorpayx`), its status, reference and who confirmed it | unique provider payout id |

### Control

| Table | Purpose | Key rules |
|---|---|---|
| `tm_admin_audit_logs` | who did what, when, from which IP, with details; each row holds the hash of the row before it (`prev_hash`, `entry_hash`) | **append-only**; editing a row through the database breaks the hash chain, and the Audit page shows the first broken row |
| `tm_notifications` | messages for admins and teachers inside the dashboards | |
| `tm_webhook_events` | every gateway notification received (provider, event id, SHA-256 of the body, result) | unique `(provider, event_id)`: a notification is processed **once** |
| `tm_rate_limits` | counters for the rate limits | rows older than two days are cleared automatically |

## How the money moves (ledger)

Each event writes one wallet transaction and its balanced ledger lines:

| Event | Ledger lines (₹10 exam, 30 %) | Wallet |
|---|---|---|
| verified payment | `platform:gateway` debit 1000 · `teacher:T:available` credit 300 · `platform:revenue` credit 700 | balance +300 |
| refund of that payment | `teacher:T:available` debit 300 · `platform:revenue` debit 700 · `platform:gateway` credit 1000 | balance −300 |
| withdrawal request ₹200 | `teacher:T:available` debit 20000 · `teacher:T:reserved` credit 20000 | reserved +20000 (balance unchanged) |
| withdrawal rejected / cancelled / failed | the reverse of the hold | reserved −20000 |
| payout confirmed | `teacher:T:reserved` debit 20000 · `platform:payouts` credit 20000 | balance −20000, reserved −20000 |
| admin adjustment (with reason) | `platform:adjustments` ↔ `teacher:T:available` | balance ± amount |

The wallet engine refuses any step that would make the available balance negative. **Wallets → Check every wallet against the ledger** (or `wallet-api.php?action=reconcile`) recomputes each wallet from the ledger and lists any difference.

## Protective triggers

```
tm_ledger_no_update / tm_ledger_no_delete        on tm_wallet_ledger
tm_wallet_txn_no_update / tm_wallet_txn_no_delete on tm_wallet_transactions
tm_audit_no_update / tm_audit_no_delete          on tm_admin_audit_logs
```

They answer every UPDATE or DELETE with an error, so even a mistake in phpMyAdmin cannot change past money records or the audit log. Corrections are always new rows (a reversal or an adjustment), never edits.

## Backups

Back up all `tm_` tables together (for example `mysqldump DBNAME $(mysql -N -e "SHOW TABLES LIKE 'tm\_%'" DBNAME)`). Keep `app_key` with the backup in a safe place: without it the encrypted account numbers cannot be read and the audit chain cannot be checked.
