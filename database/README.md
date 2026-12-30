# The database, for eight database programs

The website keeps its data in **one** database at a time: on cPanel, MySQL / MariaDB (or the database file, SQLite,
until you connect one; PostgreSQL works too). Website admin → Settings → Database chooses it and moves the data.

The other five are **copies** of the same tables for other programs. They need servers of their own (cPanel hosting
does not have them); each folder says where to get one (most have a free plan) and how to load its file.

| Database | Folder | The website runs on it | What the file is |
|---|---|---|---|
| SQLite | [`sqlite/`](sqlite/) | yes | One database file. Open it with DB Browser for SQLite, or use it as the website’s own database file. |
| MySQL / MariaDB | [`mysql/`](mysql/) | yes | For cPanel → phpMyAdmin → Import. Everything, Teacher Enterprise and withdrawals too. |
| PostgreSQL | [`postgresql/`](postgresql/) | yes | For psql or pgAdmin → Query Tool. The website can run on it (Settings → Database above). |
| MongoDB | [`mongodb/`](mongodb/) | no: a copy | A mongosh script: one collection per table, checked by rules. MongoDB Atlas or your own server. |
| Apache Cassandra | [`cassandra/`](cassandra/) | no: a copy | A cqlsh file: keyspace, tables, search indexes and rows. Cassandra 5 or DataStax Astra DB. |
| Elasticsearch | [`elasticsearch/`](elasticsearch/) | no: a copy | A script that makes one search index per table and loads the rows. Elastic Cloud or your own server. |
| Redis | [`redis/`](redis/) | no: a copy | redis-cli commands: every row as a hash, with lists to find rows. Redis Cloud or your own server. |
| Vector database (pgvector and Qdrant) | [`vector/`](vector/) | no: a copy | Search by meaning in PostgreSQL with pgvector (Supabase, Neon or your own). The same vectors for Qdrant (Qdrant Cloud or your own server). |

Every one has the same 61 tables (the website 34, Teacher Enterprise 23, withdrawal approvals 4). No data and no passwords are in
these files. **With all the data:** website admin → Settings → Database → *Copies for other databases*: one
download for each database, made at that moment (keep them private).

## The tables

### The website (html_site/site-db.php)

- `site_meta` – The database's own notes: its version (schema), when it was made, the next exam number. (2 columns; key: name)
- `site_students` – Student accounts (register.php). Students log in with their email and password. (17 columns; key: email)
- `site_exams` – Exams written in Admin → Exams. (23 columns; key: id)
- `site_questions` – The questions of each exam. (12 columns; key: exam_id, id)
- `site_attempts` – Every exam a student started or finished, with the questions they got and their answers. (31 columns; key: id)
- `site_messages` – Messages sent with the contact page form. (9 columns; key: id)
- `site_registrations` – Every registration form sent (a copy, kept even if the account is removed). (12 columns; key: id)
- `site_certificates` – Certificates (Admin → Certificates). Anyone can check one at certificate.php with its code. (23 columns; key: code)
- `site_replies` – Replies to contact messages: the AI's drafts and the emails sent. (13 columns; key: id)
- `site_products` – Shop items: e-books, notes, question banks and video courses (Admin → Shop, Admin → Video courses). (17 columns; key: id)
- `site_orders` – Shop orders and exam fees. The download or exam opens only when the payment is approved (by the admin, by the AI when every check passed, from the wallet, or online when Razorpay or PhonePe confirms it). (30 columns; key: id)
- `site_wallets` – The wallet (Admin → Wallet): what each student has in it. (3 columns; key: email)
- `site_wallet_tx` – Every change to a wallet: money added, spent, given back or changed by the admin. (9 columns; key: id)
- `site_refunds` – Money given back for an order (Shop → Refunds & returns), asked for by the student or done by the admin or by itself. (17 columns; key: id)
- `site_slides` – The home page's sliders (Admin → Settings → Home page sliders). (12 columns; key: id)
- `site_chats` – The "Ask us" chat on the website (chat.php; Admin → AI Assistant → Website chat). (11 columns; key: id)
- `site_auto_log` – What the AI automation did by itself (Admin → AI Automation → Activity). (7 columns; key: id)
- `site_feedback` – The AI's feedback for a student on a finished exam (shown with the result). (6 columns; key: attempt_id)
- `site_signins` – The admin's sign-in history: passwords, emailed codes, trusted browsers and security changes (Settings → Security). (8 columns; key: id)
- `site_trusted` – Browsers an admin trusted for 30 days after typing the emailed code. (9 columns; key: id)
- `site_payment_claims` – UTRs and screenshots that paid for an order: each can pay for one order only. (3 columns; key: claim)
- `site_school_items` – The lists in Admin → School: classes, sections and subjects. (3 columns; key: kind, name)
- `site_groups` – Student groups (Admin → School → Groups); an exam can be given to some groups only. (4 columns; key: id)
- `site_group_members` – Who is in each group. (2 columns; key: group_id, email)
- `site_staff` – System admins, teachers and office staff who sign in to the admin with their email, and the parts each may use. (18 columns; key: email)
- `site_parents` – Parents who sign in to the parent portal (parent.php); their children give this email as the parent's. (9 columns; key: email)
- `site_library` – The study library (library.php): PDFs of books, notes and question banks the teachers upload. (14 columns; key: id)
- `site_notices` – The notice board (notices.php): notices, events, holidays and exam dates. (12 columns; key: id)
- `site_inbox` – Messages from the teachers to students (My account → Messages, and by email). (9 columns; key: id)
- `site_inbox_read` – Which student has opened which message. (3 columns; key: message_id, email)
- `site_exam_share` – Exam sharing (Exam Vault): each exam's share code and the admin's lock. (5 columns; key: exam_id)
- `site_exam_access` – Which teacher asked for, or may read, another person's exam (Exam Vault → Shared exams). (8 columns; key: exam_id, email)
- `site_earnings` – Teacher earnings: the teacher's share of each paid exam fee (and the share taken back when a fee is given back). (11 columns; key: order_id, kind)
- `site_payouts` – Payouts the teachers ask for from their earnings (Admin → Teacher earnings). (17 columns; key: id)

### Teacher Enterprise (teacher_enterprise_module): tables starting with tm_

- `tm_teacher_profiles` (13 columns; key: id)
- `tm_students` (8 columns; key: id)
- `tm_question_banks` (9 columns; key: id)
- `tm_questions` (18 columns; key: id)
- `tm_access_requests` (18 columns; key: id)
- `tm_question_permissions` (17 columns; key: id)
- `tm_question_locks` (9 columns; key: id)
- `tm_teacher_exams` (16 columns; key: id)
- `tm_exam_questions` (4 columns; key: exam_id, question_id)
- `tm_exam_payments` (18 columns; key: id)
- `tm_exam_attempts` (10 columns; key: id)
- `tm_commission_settings` (10 columns; key: id)
- `tm_teacher_commissions` (11 columns; key: id)
- `tm_wallets` (10 columns; key: id)
- `tm_wallet_transactions` (14 columns; key: id)
- `tm_wallet_ledger` (7 columns; key: id)
- `tm_payout_accounts` (15 columns; key: id)
- `tm_withdrawal_requests` (17 columns; key: id)
- `tm_payout_transactions` (13 columns; key: id)
- `tm_admin_audit_logs` (12 columns; key: id)
- `tm_notifications` (8 columns; key: id)
- `tm_webhook_events` (8 columns; key: id)
- `tm_rate_limits` (3 columns; key: bucket, window_start)

### Withdrawal approvals (html_site/teacher_withdrawal_system.php)

- `teacher_payment_details` (13 columns; key: id)
- `teacher_withdrawal_requests` (17 columns; key: id)
- `teacher_withdrawal_history` (12 columns; key: id)
- `teacher_payment_receipts` (12 columns; key: id)

## The other files here

- `studentcartonline_complete.mysql.sql`, `studentcartonline_complete.pgsql.sql`: every table for MySQL and PostgreSQL
  (`php deploy/make_complete_sql.php`).
- `student2_exam_portal.mysql.sql`, `student2_exam_portal.pgsql.sql`, `student2_exam_portal_full.mysql.sql`: the website's
  own tables only (without Teacher Enterprise and the withdrawal approvals).

Made by `php deploy/make_all_databases.php` from `html_site/db-copies.php`: write it again after a change of the tables.
