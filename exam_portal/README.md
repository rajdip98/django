# Online Examination Portal (Django)

One platform where anyone, of any age, can register and take exams: school and college
students, competitive-exam aspirants, working professionals and lifelong learners.
Exams are grouped into **School**, **College**, **Competitive**, **General Knowledge** and
**Skill Assessment** categories. Teachers manage exams from the Django admin.

It has three parts:

1. **AI question generator**: upload one chapter of a book as a PDF and AI writes 100–300
   questions with answers (multiple choice, true/false, fill in the blanks, short and
   conceptual), each with an explanation, difficulty and page reference. A teacher reviews
   and approves them before students see them. You can also upload questions you already
   have, as a CSV or JSON file.
2. **Smart online exam**: every attempt draws its questions at random from the chapter's
   question bank, in a new order with the options shuffled, so learning the paper by heart
   does not work. A retake gives the questions the student has seen least. Answers are
   marked automatically and the result is shown immediately. Exams are available for the
   **CBSE** and **TBSE (Tripura)** boards and can be taken in **English, Bengali or Hindi**,
   switching language at any moment during the exam.
3. **AI website manager**: the super admin runs the site by chat or voice ("Launch a Class 11
   Physics exam from tomorrow, fee ₹10, 30 minutes", "How many students registered today?").
   Routine changes run at once; important ones (money, fees, publishing AI-written questions,
   maintenance) wait for approval; every change is logged and most can be undone.

## Features

| Area | What it does |
|------|--------------|
| **Registration & login** | Sign up with email and password (name, "I am a…", board, class, institution, state), or with Google. Log in with username or email. One login page for students, teachers and admins (`/admin/login/` sends people there). Emails are unique, whatever the capital letters. Password reset by email. Failed logins are rate-limited. |
| **Google sign-in** | Register, log in, link and unlink a Google account (django-allauth, OAuth 2.0 with PKCE and state checks). Only Google-verified emails are accepted. A Google account is never attached to an existing account just because the email matches: its owner links it from **Security**, after typing their password again. Unlinking is refused if it would leave no way to sign in. |
| **Roles & admin security** | Student, Examiner (teacher, `Examiners` group) and Super Admin. Linking Google never makes anyone staff. Staff who signed in with Google must type their password before the admin opens, unless a super admin ticks "Google admin login allowed" for them. Two-factor authentication (authenticator app + recovery codes) for everyone; super admins can make it compulsory for staff in **Site settings**. |
| **Login history & sessions** | **Security** shows recent sign-ins (method, IP, browser, failed attempts) and lets you sign out other devices. |
| **Profile** | Edit your details, board, class and preferred exam language; change your password and email. |
| **Boards & classes** | CBSE and TBSE are built in (admins can add more). Exams and students have a board and class (1–12); the dashboard filters by them and notices can target them. |
| **Multilingual exams** | Translate an exam's questions into Bengali, Hindi or Kokborok with AI (**Translate with AI** on the exam), or type translations in the admin. Students choose the language when starting and can switch at any time during the exam without losing answers; marking does not change. Translated fill-in-the-blank answers are accepted too. |
| **Wallet & exam fees** | Each exam can have a fee (₹0 = free). Students pay from their wallet when they start; the charge and the attempt are one transaction. Admins add money (cash, bank transfer) or refund fees in **Wallet transactions**; every change is an unchangeable ledger entry. |
| **UPI QR payments** | Admins upload their UPI QR code and UPI ID in **UPI accounts**. Students scan it on the wallet page (or tap *Pay with UPI app* on a phone), then submit the amount, the UTR and an optional screenshot. An admin checks it in **UPI payments** and approves (money is added to the wallet) or rejects it; the student is notified either way. A UTR can only be used once. See below. |
| **Notices & notifications** | Notices on the home page and dashboard, for everyone or one board/class, with optional start and end dates. Notifications appear under the bell. |
| **Maintenance mode** | One switch shows students a "back soon" page; staff and sign-in keep working. |
| **AI control centre** | See below. |
| **Exam categories** | School, College, Competitive, General Knowledge and Skill Assessment. Admins can add more. |
| **Dashboard** | Category tabs, subject and chapter filters, your best score per exam, upcoming exams and your recent results. |
| **Exam schedule** | Optional open and close times for each exam. Upcoming exams show when they open; a student who has started can finish after the exam closes. |
| **Question bank** | Each exam (for example one chapter) holds a bank of questions of five types: multiple choice, true/false, fill in the blank, short answer and conceptual, each with an explanation, difficulty (easy/medium/hard) and page reference. |
| **AI question generator** | Upload a chapter PDF and choose how many questions of each type (100 MCQ, 50 true/false, 50 fill in the blanks, 50 short and 50 conceptual by default). Claude writes them in batches in the background; the job page shows progress. AI questions are saved **unapproved** for a teacher to check, because AI can get an answer wrong. |
| **Import questions** | Upload a CSV or JSON file of questions and answers (Bengali and other scripts work). Bad rows are listed with the reason and skipped. A sample CSV is provided. |
| **Review** | In **Questions**, filter by "waiting for review", AI generated, type, difficulty, subject or chapter; fix anything wrong; then approve with one click. |
| **Random question papers** | Set "questions per attempt" (for example 30 of 300). Each attempt draws its own set (unseen questions first on a retake), in its own order, with shuffled options. The paper is stored, so a page refresh shows the same paper. |
| **Revision page** | Short and conceptual questions are not auto-marked, so they appear on the exam's revision page with model answers instead. |
| **Online exam** | Multiple choice, true/false and fill-in-the-blank questions (typed answers are matched ignoring capitals and extra spaces; alternatives separated by `|` are all accepted), a live countdown timer, a question navigator, and a confirm-before-submit dialog. Answers are kept in the browser, so a page refresh does not lose them. |
| **Timer enforced on the server** | The exam auto-submits when time runs out. Submissions that arrive more than 30 s late (`EXAM_SUBMIT_GRACE_SECONDS`) are not graded. |
| **Negative marking** | Set per exam. Wrong answers lose marks; unanswered questions are never penalised. |
| **Automatic results** | Score, percentage, pass/fail, correct/wrong/unanswered counts, and a review of every question with the right answer, the explanation and the page to read again. |
| **Leaderboard** | Each student's best attempt per exam, ranked by score, with ties broken by time taken. |
| **Certificate** | A printable certificate (Print → Save as PDF) for every passed exam. |
| **AI marksheets** | Made automatically from results: each exam's best attempt, grouped by subject, CBSE grades (A1–E), total, CGPA and pass/needs-improvement, with a teacher's remark written by AI. Students make their own from **Marksheet**; staff create them for a whole board/class in the admin; the AI control centre can do it by chat. Printable, with a serial number and a public link to check it is genuine. See below. |
| **Retake control** | Each exam allows one attempt only, or unlimited retakes. |
| **Admin dashboard** | The admin home page shows today's numbers (students, live exams, attempts, fee income), a "Needs your attention" list (UPI payments to check, questions and translations to review, AI changes waiting) and buttons for common jobs. Manage categories, subjects, exams, questions and choices, and view every attempt. |
| **Admin actions & exports** | Publish, close or duplicate exams (with their questions and translations); download results, students, wallet transactions and UPI payments as CSV (opens in Excel); activate or deactivate accounts; send a notification to all students or one board/class (**Notifications → Send to students**). |
| **Information pages** | About us, FAQ, Contact us, Privacy policy, Terms and conditions and Refund policy at `/about/`, `/faq/`, `/contact/`, `/privacy/`, `/terms/` and `/refund-policy/`, linked from the footer and the sign-up page. Contact details come from site settings; the contact form saves each message in **Admin → Contact messages** and emails it to `CONTACT_EMAIL` (else the support email, else `ADMIN_EMAIL`). The policies are a starting point to adapt, not legal advice. Plain-HTML copies for any hosting plan are in `html_site/` at the top of the repository. |
| **Site settings** | Site name, footer text, support email and phone (shown in the footer and wallet page), registration on/off, maintenance mode and compulsory 2FA for staff. |
| **Examiner role** | An `Examiners` group, created automatically on `migrate`, lets teachers manage exams and view results without being superusers. |
| **Security** | Passwords are validated; the server enforces the timer; a student can see only their own results; production refuses the default secret key and uses secure cookies. |

## Project structure

```
exam_portal/
├── manage.py
├── exam_portal/        # settings, root urls, wsgi/asgi
├── accounts/           # sign-in rules (allauth adapters), staff security middleware, profile, login history
├── portal/             # site settings (maintenance, registration, staff 2FA), notices, notifications
├── payments/           # wallet, ledger, exam fees
├── control/            # AI website manager: tools, agent loop, approvals, audit log, daily tasks
├── exams/              # Subject, Chapter, Exam, Question, Choice + exam-taking views
│   └── management/commands/seed_demo.py
├── questionbank/       # CSV/JSON import, AI question generator (Claude), generation jobs
│   └── management/commands/import_questions.py, generate_questions.py
├── results/            # Attempt, its random question paper, grading, result/leaderboard/certificate views
├── templates/          # base, home, dashboard, exam, result, login, register …
└── static/             # css/style.css, js/script.js, images/
```

## Run it locally

Quickest: double-click `run_local.bat` (Windows) or run `./run_local.sh` (Mac/Linux) in the
folder above this one. To put the site online, follow **[DEPLOY.md](../DEPLOY.md)** (Render,
Railway, your own server with Docker and HTTPS, cPanel shared hosting, PythonAnywhere, Vercel).

By hand:

```bash
cd exam_portal
python -m venv venv
# Windows:  venv\Scripts\activate
# Mac/Linux: source venv/bin/activate
pip install -r requirements.txt

python manage.py migrate
python manage.py seed_demo          # optional: sample exams (CBSE/TBSE, a paid exam, one in English/Bengali/Hindi)
python manage.py createsuperuser    # your admin login (or use ensure_admin, below)
python manage.py runserver
```

Then open:
- http://127.0.0.1:8000/ for the student site (register a student account)
- http://127.0.0.1:8000/admin/ to add exams and questions
- http://127.0.0.1:8000/control/ for the AI control centre (super admins)

## The admin account

`python manage.py ensure_admin` creates the super admin account, or resets its password,
from environment variables, so the password never has to be written in the code:

```bash
export ADMIN_USERNAME=admin           # optional, default "admin"
export ADMIN_EMAIL=you@example.com    # optional
export ADMIN_PASSWORD='your-password' # required
python manage.py ensure_admin
```

Run it again to set the password back to `ADMIN_PASSWORD` (for example if you forgot it).
Hosting start-up scripts run `python manage.py ensure_admin --create-only`, which only creates
the admin when it is missing, so a password changed in the admin panel is kept after a restart.
Turn on two-factor authentication for the admin from **Security** after logging in.

## UPI QR payments

1. Admin: **Payments → UPI accounts → Add**. Enter a name, the payee name, your UPI ID
   (e.g. `name@okicici`), upload the QR code image from your UPI app (PNG, JPG or WebP,
   up to 5 MB), tick **Show to students** and save. You can add more than one and set their order.
2. Student: **Wallet** shows the QR code and UPI ID. After paying, they enter the amount and the
   UPI transaction ID (UTR, 12 digits on the receipt) and can attach a screenshot.
3. Admin: the dashboard shows "UPI payments waiting for check". Open one in **Payments → UPI
   payments**, compare the UTR and amount with your bank/UPI app, then click **Approve and add
   money** (you can correct the amount) or **Reject** with a note. Several can be approved or
   rejected at once from the list.

Approval is done once only, even if two admins click at the same time, and every approval is a
ledger entry in **Wallet transactions**. Staff who should only check payments can be put in the
**Payment checkers** group (created on `migrate`). QR codes and screenshots are stored in
`DJANGO_MEDIA_ROOT` and shown only to logged-in users (screenshots only to their owner and
payment checkers), so in production keep that folder on a persistent disk.

## Admin passwords

- **Your own password:** **Change password** at the top of every admin page, or **Change my password**
  on the admin home page. You stay signed in.
- **Someone else's password:** **Users**, then **Set new password** on their row. Their other sign-ins
  end and they get a notification. Only a super admin can change a super admin's or another staff
  member's password.

## AI marksheets

- **Students:** **Marksheet** in the menu, then **Create my marksheet** (all exams, or only their board
  and class). The marksheet appears at once with an automatic remark; the AI's remark replaces it
  within a few seconds. **Update with latest results** adds exams taken since. Print → Save as PDF.
- **Staff:** **Results → Marksheets → Create marksheets** (or **Create marksheets (AI)** on the admin
  home page): choose the board and class, optionally a title, dates and remark language. You can edit a
  remark before students see it, hide/publish marksheets, update them and download them as CSV.
- **Automatically:** ask the AI control centre ("Create half-yearly marksheets for Class 10 CBSE"), add
  it as a daily scheduled task, or run `python manage.py create_marksheets --board cbse --class 10
  --title "Term 1"` from cron.
- **By email:** each marksheet is emailed to the student (and the parent/guardian email in their profile)
  as soon as it is published and its remark is written, with a button that opens it on the site. Staff can
  resend with the action **Email selected marksheets to the students (and parents)**; students can press
  **Email me this marksheet**. Switch it off in **Site settings → Email**, or untick *Email each marksheet*
  when creating them. Needs a mail server: see DEPLOY.md, "Sending email".
  `python manage.py send_marksheet_emails --failed` retries failed emails.

Grades follow the CBSE scale (A1 91%+, A2 81%+, B1 71%+, B2 61%+, C1 51%+, C2 41%+, D 33%+, E below 33).
A subject is passed at 33%. Without `ANTHROPIC_API_KEY` the automatic remark is kept and the admin
shows why.

## Adding a teacher (examiner)

1. In the admin, go to **Users → Add**, create the account and save.
2. Tick **Staff status**, add the user to the **Examiners** group, and save.

The teacher can now log in at `/admin/` and manage exams. They cannot manage users or edit results.

## Adding an exam (admin)

1. **Subjects → Add** (for example "Class 11 Biology"), then **Chapters → Add** ("Plant Kingdom").
2. **Exams → Add**: title, category, subject, chapter, duration (minutes), negative marks,
   pass %, retakes, and (optionally) the open and close times. Under **Question paper**, set
   *questions per attempt* (for example 30) and leave the shuffle boxes ticked. Save.
3. Fill its question bank, using the buttons in the exam's **Question bank** section:
   - **Generate with AI from a PDF**: upload the chapter PDF and choose how many questions of
     each type. Wait for the job to finish (the page refreshes itself).
   - **Import a file**: a CSV or JSON file of questions you already have
     (`python manage.py import_questions <exam id> file.csv` does the same).
   - **Add a question**: type one in by hand.
4. **Review waiting questions**: read each one, correct mistakes, then select them and choose
   **Approve selected questions**. Only approved questions are used.

Only active exams with at least one approved multiple choice, true/false or fill-in-the-blank
question appear on the student dashboard.

## AI question generator setup

The generator uses Anthropic's Claude API (model `claude-opus-5-5`, set `QUESTION_AI_MODEL` to change it).

1. Create an API key at https://console.anthropic.com/ and set it on the server:
   `export ANTHROPIC_API_KEY=...` (Windows: `set ANTHROPIC_API_KEY=...`). Never put the key in the code.
2. Restart the server. Generation runs in a background thread of the web server.
   If your host stops background threads, set `QUESTION_AI_RUN_IN_BACKGROUND=0` and run
   `python manage.py generate_questions` (for example every minute from cron) instead.

A PDF can be up to 20 MB, so upload one chapter at a time. The API is billed per use:
a 300-question chapter is several requests (at most 50 questions each), and the chapter is
cached between them to keep the cost down. If a job fails, the questions already written are
kept; select the job and choose **Run again**.

## Translations

On an exam's admin page, click **Translate with AI**, choose the language and whether to
approve the translations straight away (by default they wait for a teacher, like AI
questions). Translations are listed in **Question translations**, where you can correct and
approve them. A language is offered to students as soon as the exam has approved translations
in it; a question without one is shown in the exam's original language.

## Sign in with Google

1. In Google Cloud Console, create an **OAuth client ID** of type *Web application*.
2. Add the authorised redirect URI `https://YOUR-DOMAIN/accounts/google/login/callback/`
   (for local testing `http://127.0.0.1:8000/accounts/google/login/callback/`).
3. Set `GOOGLE_OAUTH_CLIENT_ID` and `GOOGLE_OAUTH_CLIENT_SECRET` on the server. Never put
   them in the code. The Google buttons appear only when both are set.
4. Set up email sending (`EMAIL_HOST` …) so password reset and email confirmation work.

Students can then register or log in with Google, or link Google from **Security**.

## AI control centre (super admins)

Open **AI Control** in the menu (`/control/`). Type or speak an instruction (the microphone
works in Chrome and Edge, in Bengali, English or Hindi); replies can be read aloud.

What the assistant can do: answer questions about students, exams, results and revenue;
create exams (hidden until they have questions), change their schedule, duration, board,
class or fee, publish or close them; approve waiting questions; publish notices; send
notifications; deactivate or re-activate student accounts; add money to wallets or refund
fees; open or close registration; turn maintenance mode on or off; and run instructions every
day at a set time (for example a daily exam report at 22:00, sent to you as a notification).

What it can never do, in any mode, because no such tool exists: create or delete admins,
change passwords or security settings, delete students or data, run database queries or
close the site permanently.

**Modes**

| Mode | Behaviour |
|------|-----------|
| Manual | The assistant only looks things up and advises. |
| AI assisted | Every change waits for your approval. |
| Controlled autonomous (default) | Routine changes run at once. Changes to money, fees, publishing AI-written questions, maintenance mode and changes to more than 5 accounts wait for approval. |

The risk of each change is decided by the portal's code, not by the AI. Every change is in
the audit log (**AI actions** in the admin) with who asked, who approved and the result, and
most can be undone from the control centre.

**Emergency controls**: *Pause AI* (it stops answering and daily tasks stop), *Disable
autonomous mode*, *Emergency maintenance*, and *Revoke AI access* (it can still answer
questions, but cannot change anything, and waiting changes are cancelled).

Requirements: `ANTHROPIC_API_KEY` (model `claude-opus-5-5`, set `CONTROL_AI_MODEL` to
change it). Each instruction is a few API requests and is billed per use. For daily tasks,
run this every few minutes from cron:

```
*/5 * * * * cd /path/to/exam_portal && python manage.py run_scheduled_tasks
```

## Tests

```bash
python manage.py test
```

## Production settings

Set these environment variables, or put them in a file named `.env` next to `manage.py`
(copy `.env.example`; variables set by the host win over the file):

| Variable | Purpose |
|----------|---------|
| `DJANGO_SECRET_KEY` | **Required**: a long random string. The app will not start with `DEBUG=False` without it. |
| `DEBUG` | `False` |
| `ALLOWED_HOSTS` | e.g. `myexams.example.com` |
| `CSRF_TRUSTED_ORIGINS` | e.g. `https://myexams.example.com` |
| `BEHIND_HTTPS_PROXY` | `True` if a load balancer or proxy terminates HTTPS |
| `SECURE_SSL_REDIRECT` | `True` to redirect HTTP to HTTPS inside Django |
| `SECURE_HSTS_SECONDS` | e.g. `31536000`, but only once the whole site works over HTTPS |
| `ANTHROPIC_API_KEY` | Needed for the AI question generator, AI translation and the AI control centre. |
| `GOOGLE_OAUTH_CLIENT_ID`, `GOOGLE_OAUTH_CLIENT_SECRET` | Turn on Google sign-in (see above). |
| `EMAIL_HOST`, `EMAIL_PORT`, `EMAIL_HOST_USER`, `EMAIL_HOST_PASSWORD`, `EMAIL_USE_TLS`, `DEFAULT_FROM_EMAIL` | Sending email (password reset, confirmations). Without `EMAIL_HOST`, emails are printed to the console. |
| `ACCOUNT_EMAIL_VERIFICATION` | `optional` (default), `mandatory` or `none`. |
| `MFA_TOTP_ISSUER` | The name shown in authenticator apps. |
| `WALLET_TOPUP_INSTRUCTIONS` | Text on the wallet page telling students how to pay money in. |
| `MARKSHEET_AI`, `MARKSHEET_AI_MODEL` | `0` turns the AI marksheet remark off; the model it uses. |
| `CONTROL_AI_MODEL`, `CONTROL_AI_RUN_IN_BACKGROUND` | AI control centre model, and `0` to run each instruction inside the web request instead of a background thread. |
| `DJANGO_MEDIA_ROOT` | Where uploaded chapter PDFs, UPI QR codes and payment screenshots are stored (default `media/`). They are never served publicly. |
| `MEDIA_STORAGE` | `files` (default) keeps uploads in `DJANGO_MEDIA_ROOT`; `database` keeps them in the database, for hosts that wipe their disk on every deploy. It is `database` by default on Render, Railway, Vercel, Fly.io and Koyeb when `DATABASE_URL` is set. |
| `SECURE_COOKIES` | `0` only to try a live (`DEBUG=False`) site over plain `http://`; otherwise signing in fails with 403. |
| `DATABASE_SSLMODE` | PostgreSQL encryption (`prefer` by default; an `?sslmode=` in `DATABASE_URL` is used too). |
| `ADMIN_USERNAME`, `ADMIN_EMAIL`, `ADMIN_PASSWORD` | Used by `python manage.py ensure_admin` to create the admin account or reset its password. |
| `DATABASE_URL` (or `DATABASE_NAME`, `DATABASE_USER`, `DATABASE_PASSWORD`, `DATABASE_HOST`, `DATABASE_PORT`) | PostgreSQL. SQLite is used when they are not set. |

Run `python manage.py collectstatic` and serve the app with `gunicorn exam_portal.wsgi`
(`sh start.sh` does all of it). WhiteNoise serves the static files. `/healthz/` answers
`{"status": "ok"}` for uptime monitors.

## Deploying (and fixing 404 / 403 errors)

Step-by-step guides for every option are in **[DEPLOY.md](../DEPLOY.md)**. In short:

| Host | Files used |
|------|-----------|
| Render | `render.yaml` (New → Blueprint): website plus PostgreSQL |
| Railway, Fly.io, Koyeb, Google Cloud Run, any Docker host | `Dockerfile` (runs `exam_portal/start.sh`) |
| Your own server with a domain and HTTPS | `deploy/docker-compose.yml` (PostgreSQL + the site + Caddy) |
| Heroku-style hosts | `Procfile` |
| cPanel "Setup Python App", PythonAnywhere | `exam_portal/passenger_wsgi.py` and `exam_portal/.env` |
| Vercel | `vercel.json`, `api/index.py`, top-level `requirements.txt` |

On Vercel, without `DATABASE_URL` the site runs as a **demo**: sample exams, a banner, and data that
resets. With `DATABASE_URL`, `DJANGO_SECRET_KEY` and `ADMIN_PASSWORD` set, tables are created at
start-up and uploads are stored in the database.

**403 Forbidden – CSRF verification failed** when logging in on an HTTPS site: the site's address is
now trusted automatically (every `ALLOWED_HOSTS` entry, plus the Vercel/Render/Railway address); for
any other domain add it to `ALLOWED_HOSTS`. Behind a proxy that terminates HTTPS, Django now trusts
`X-Forwarded-Proto` on these platforms (`BEHIND_HTTPS_PROXY=True` elsewhere). Pages for 404, 403, an
expired form and server errors explain what to do.

**Netlify** only serves static files, so it cannot run Django; `netlify.toml` makes its address show
`studyai.html` instead of "Page not found".

