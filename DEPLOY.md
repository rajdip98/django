# Run and host the exam portal

This guide shows how to run the site on your own computer, then how to put it
on a live hosting server. Pick **one** hosting option.

| Option | Cost | Good for | Uploads (UPI QR) kept? |
|---|---|---|---|
| [1. Your own computer](#1-run-it-on-your-own-computer) | Free | Trying it out | Yes |
| [2. Render](#2-render-easiest-free-start) | Free to start | The easiest live site | Yes (stored in the database) |
| [3. Railway](#3-railway) | Small monthly fee | Easy live site | Yes (stored in the database) |
| [4. Your own server (VPS)](#4-your-own-server-vps-with-your-domain-and-https) | From about ₹400/month | A real site on your domain | Yes |
| [5. Shared hosting with cPanel](#5-shared-hosting-with-cpanel-hostinger-godaddy-namecheap) | Plan you already pay for | If you already have cPanel hosting | Yes |
| [6. PythonAnywhere](#6-pythonanywhere) | Free or small fee | Simple, no server to manage | Yes |
| [7. Vercel](#7-vercel) | Free | Demo; real site needs a database | Yes, with a database |
| [Plain HTML website](#plain-html-website-any-hosting-plan) | Plan you already pay for | Home, about, contact and policy pages on PHP-only hosting | – (no exams) |

The site needs **Python 3.10 or newer** (3.12 or newer gets the newest Django).

---

## Things every live site needs

Whatever host you choose, you will set these **settings** (also called
"environment variables"). Each host has a page for them; on cPanel,
PythonAnywhere and a VPS you can instead put them in a file named `.env`
next to `manage.py` (copy `exam_portal/.env.example`).

| Setting | What to put |
|---|---|
| `DJANGO_SECRET_KEY` | A long random text. Make one: `python -c "import secrets; print(secrets.token_urlsafe(50))"` |
| `ALLOWED_HOSTS` | Your web address without `https://`, e.g. `exam.example.com,www.exam.example.com`. Render, Railway, Vercel, Fly.io and Koyeb addresses are added automatically. |
| `DATABASE_URL` | Your PostgreSQL address, `postgres://USER:PASSWORD@HOST:5432/NAME`. Leave it out to use SQLite (fine on cPanel, PythonAnywhere and a VPS). |
| `ADMIN_USERNAME`, `ADMIN_PASSWORD` | The admin account. It is created the first time the site starts. **Never put the password in the code or on GitHub.** |
| `ANTHROPIC_API_KEY` | Optional: turns on the AI question generator (question papers in typed PDFs are read without it), AI marksheet remarks and the AI control centre. |
| `EMAIL_HOST`, `EMAIL_PORT`, `EMAIL_HOST_USER`, `EMAIL_HOST_PASSWORD`, `DEFAULT_FROM_EMAIL` | Optional but recommended: a mail server, so the site can email marksheets and password-reset links. See [Sending email](#sending-email). |
| `SITE_URL` | Optional: your site's address, e.g. `https://exam.studentcartonline.in`, used for links in emails. You can also set it in **Site settings → Website address**. |

After the site is live:

1. Open `https://YOUR-SITE/admin/` and log in with `ADMIN_USERNAME` / `ADMIN_PASSWORD`.
2. Change the password: **Change password** at the top right. The new password
   is kept; restarts do not undo it. (Forgot it? Run
   `python manage.py ensure_admin` on the server: it sets the password back to
   `ADMIN_PASSWORD`.)
3. **Wallets and fees → UPI payment accounts → Add**: enter your UPI ID and upload your UPI QR code.
4. **Website → Site settings**: site name, contact details, and under **Email** your website address.
5. If you set up email: on **Site settings**, click **send a test email** to check it works.
6. Add exams (or use the six sample exams), and try a test student account.

---

## 1. Run it on your own computer

1. Install Python from <https://www.python.org/downloads/>. On Windows, tick
   **"Add python.exe to PATH"** in the installer.
2. Unzip the project.
3. Start it:
   - **Windows:** double-click `run_local.bat`.
   - **Mac / Linux:** open a terminal in the folder and run `./run_local.sh`.
4. Open <http://127.0.0.1:8000/>. Six sample exams are already there.
5. Make your admin account (once). Stop the server with `Ctrl+C`, then run
   (Windows: `exam_portal\.venv\Scripts\python exam_portal\manage.py createsuperuser`,
   Mac/Linux: `exam_portal/.venv/bin/python exam_portal/manage.py createsuperuser`),
   start the script again and log in at <http://127.0.0.1:8000/admin/>.

Other people cannot reach this copy; for that, use one of the options below.

---

## 2. Render (easiest, free start)

Render builds the site from GitHub using the `render.yaml` file in this
project. It creates the website **and** a PostgreSQL database.

1. Put the project on GitHub (it already is, if you use this repository).
   Merge the pull request, or use the branch it is on.
2. Sign up at <https://render.com> with your GitHub account.
3. Click **New → Blueprint**, choose this repository and the branch.
4. Render shows the settings from `render.yaml`. Fill in:
   - `ADMIN_PASSWORD`: the admin password you want.
   - `ANTHROPIC_API_KEY`: optional (leave empty to skip the AI features).
5. Click **Apply**. The first build takes 5–10 minutes.
6. Open the address Render shows (like `https://exam-portal-xxxx.onrender.com`),
   then follow "After the site is live" above.

Notes:

- UPI QR codes and other uploads are saved **in the database**, because
  Render's free disk is wiped on every deploy.
- The free website sleeps after 15 minutes without visitors; the next visit
  takes about a minute to wake it. A paid plan stays awake.
- Render's free database is deleted after 30 days unless you upgrade it. For a
  free database that lasts, create one at <https://neon.tech>, copy its
  connection string, and paste it as `DATABASE_URL` in the Render service's
  **Environment** page (remove the `fromDatabase` one).
- Your own domain: Render service → **Settings → Custom Domains**. Then add
  the domain to `ALLOWED_HOSTS` in **Environment**.

---

## 3. Railway

1. Sign up at <https://railway.com> with GitHub.
2. **New Project → Deploy from GitHub repo** → choose this repository.
   Railway finds the `Dockerfile` and builds it.
3. In the project, click **New → Database → PostgreSQL**.
4. Open the web service → **Variables** and add:
   - `DATABASE_URL` = `${{Postgres.DATABASE_URL}}`
   - `DJANGO_SECRET_KEY` = a long random text
   - `ADMIN_USERNAME` = `admin`, `ADMIN_PASSWORD` = your password
   - optional: `ANTHROPIC_API_KEY`, `SEED_DEMO` = `1` (sample exams)
5. **Settings → Networking → Generate Domain**. Open it and follow "After the
   site is live".

---

## 4. Your own server (VPS) with your domain and HTTPS

Works on any Linux server: DigitalOcean, Hostinger VPS, AWS Lightsail,
Google Cloud, Azure, Contabo and others. You need a domain name.

1. Buy a small VPS (1 GB RAM is enough) with **Ubuntu**.
2. In your domain's DNS settings, add an **A record** pointing your domain
   (e.g. `exam.example.com`) to the server's IP address.
3. Connect to the server (`ssh root@SERVER-IP`) and install Docker:
   ```sh
   curl -fsSL https://get.docker.com | sh
   ```
4. Copy the project to the server, e.g. with git:
   ```sh
   git clone https://github.com/YOUR-NAME/YOUR-REPO.git exam && cd exam
   ```
   (or upload the zip and `unzip` it).
5. Create the settings file:
   ```sh
   cd deploy
   cp .env.example .env
   nano .env
   ```
   Fill in `DOMAIN`, `POSTGRES_PASSWORD`, `DJANGO_SECRET_KEY`,
   `ADMIN_PASSWORD` (and optionally `ANTHROPIC_API_KEY`, `SEED_DEMO=1`).
   Save with `Ctrl+O`, `Enter`, `Ctrl+X`.
6. Start everything:
   ```sh
   docker compose up -d --build
   ```
7. Open `https://YOUR-DOMAIN/`. The HTTPS certificate is made automatically
   (give it a minute). Follow "After the site is live".

Useful commands (run them in the `deploy` folder):

| What | Command |
|---|---|
| See the logs | `docker compose logs -f web` |
| Update after changing the code | `git pull && docker compose up -d --build` |
| Back up the database | `docker compose exec db pg_dump -U exam_portal student2_exam_portal > backup.sql` |
| Reset the admin password to `ADMIN_PASSWORD` | `docker compose exec web python manage.py ensure_admin` |
| Stop the site | `docker compose down` (data is kept) |

The database and uploads are kept in Docker volumes, so they survive restarts
and updates.

**Without Docker** (any Linux server with Python 3.10+): copy
`exam_portal/.env.example` to `exam_portal/.env`, fill it in, then run
`pip install -r exam_portal/requirements.txt` and `sh exam_portal/start.sh`.
It listens on port 8000 (`PORT` changes it); put Nginx or Caddy in front of it
for HTTPS.

---

## 5. Shared hosting with cPanel (Hostinger, GoDaddy, Namecheap…)

Your plan must have **"Setup Python App"** in cPanel (Python 3.10 or newer).
If it does not, use another option: ordinary "web hosting" plans that only run
PHP websites (such as Hostinger's hPanel shared plans) cannot run Django, and
show **403 Forbidden** for this site. You can still use your domain: host
the site on Render or a VPS and point the domain at it, see
[Use your own domain](#use-your-own-domain-for-example-studentcartonlinein).

**Easiest: a ready-made package.** With `ADMIN_PASSWORD=...` and
`CONTACT_EMAIL=...` set in your shell, `python deploy/make_cpanel_package.py
--domain yourdomain.com` builds `exam_portal_cpanel.zip`. Extracted in the cPanel
home folder it gives:

- `public_html/`: the website ([Plain HTML website](#plain-html-website-any-hosting-plan))
  at your domain, **with online exams built in** (students register, take timed
  exams in full screen with the Back button off until they finish – leaving it is counted, and after 3 times the exam is
  sent by itself – and see their results on the website; exams, questions, PDF/AI question
  import and results in the website admin at `/admin.html`, with the admin
  password), and a working contact form (`contact.php` saves each message and
  emails it to `CONTACT_EMAIL`);
- `exam_portal_app/` (optional): the separate exam portal for **Setup Python App** at
  `exam.yourdomain.com` (`--portal-domain` to change it), with a filled-in
  `.env` (new secret key, DEBUG off, email through the server, sample exams,
  the PostgreSQL lines) and `CPANEL-SETUP.txt` with every step, including the
  subdomain, the PostgreSQL database and Google sign-in.

The website does not need the portal: its exams run in PHP. The portal sets itself up when it
starts (database tables, admin account, sample exams), so steps 3 and 5 below
are not needed with it. The zip holds passwords: never commit or share it.

**PostgreSQL on cPanel.** cPanel → **PostgreSQL Databases**: create a database
and a user, and add the user to the database (cPanel puts your cPanel user name
in front of both names). Then in the app's `.env`:

```sh
DATABASE_NAME=cpaneluser_student2_exam_portal
DATABASE_USER=cpaneluser_exam
DATABASE_PASSWORD=the password you gave the user
DATABASE_HOST=localhost
DATABASE_PORT=5432
```

and click **Restart**: the tables, the admin account and the sample exams are
created in PostgreSQL on the first visit. While `DATABASE_NAME` is empty, SQLite
is used. Separate values are easier than `DATABASE_URL` because a password with
`@`, `:` or `/` needs no escaping.

**Never put the project inside `public_html`.** Upload it next to it, in your
home folder. (The project includes a `.htaccess` that blocks `.env`, the
database and the code if it does end up there, but keep it out anyway.)

1. In cPanel open **File Manager** and upload the zip into your home folder
   (not `public_html`). Extract it. You now have a folder like
   `exam_portal_site/exam_portal` containing `manage.py`.
2. Open **Setup Python App → Create Application**:
   - Python version: the newest offered (3.10 or newer)
   - Application root: `exam_portal_site/exam_portal`
   - Application URL: your domain
   - Application startup file: `passenger_wsgi.py`
   - Application Entry point: `application`
   Click **Create**.
3. In File Manager, inside `exam_portal_site/exam_portal`, copy
   `.env.example` to `.env` and edit it:
   - `DJANGO_SECRET_KEY` = a long random text
   - `ALLOWED_HOSTS` = `yourdomain.com,www.yourdomain.com`
   - `ADMIN_PASSWORD` = your admin password
   - leave `DATABASE_NAME` and `DATABASE_URL` empty for SQLite, or fill in
     the PostgreSQL lines above
   - `EMAIL_USE_SENDMAIL=1` to send email through the server
4. Back in **Setup Python App**, in the "Configuration files" box enter
   `requirements.txt`, click **Add**, then **Run Pip Install**.
5. (Done automatically when the site starts; only needed if you want to run
   them yourself.) Copy the command shown at the top of the app page ("Enter to the virtual
   environment"), open cPanel **Terminal**, paste it, then run:
   ```sh
   python manage.py migrate
   python manage.py collectstatic --noinput
   python manage.py ensure_admin --create-only
   python manage.py seed_demo        # optional: six sample exams
   ```
   No Terminal? Use **Execute python script** on the app page with the same
   commands (`manage.py migrate` and so on).
6. Click **Restart** and open your domain. Follow "After the site is live".

After changing files, click **Restart** again.

### "403 Forbidden … Proudly powered by LiteSpeed Web Server"

That page comes from the hosting server, not from the exam portal (the portal's
own error pages look like the rest of the site). The request never reached
Django. Check these in order:

1. **Does your plan run Python apps?** In the control panel look for **Setup
   Python App** (cPanel) or **Python** (some panels). Not there: the plan
   cannot run Django. Use Render or a VPS and point your domain at it (below).
   Or upload the [plain HTML website](#plain-html-website-any-hosting-plan),
   which works on any plan.
2. **Is the app attached to the domain?** In **Setup Python App** the
   application's URL must be your domain (not a sub-folder), and it must be
   **started**. Click **Restart**.
3. **Is `public_html` holding only the app's `.htaccess`?** When the app is
   created, cPanel writes a `.htaccess` into the domain's folder
   (`public_html`) with lines between
   `# DO NOT REMOVE. CLOUDLINUX PASSENGER CONFIGURATION BEGIN` and `… END`.
   If that file is missing or was overwritten, delete the app in **Setup
   Python App** and create it again. Remove any `index.html`/`index.php`
   left from the host's default page. An empty `public_html` without those
   lines gives exactly this 403.
4. **File permissions.** In File Manager, folders must be `755` and files
   `644` (not `777`). `public_html` itself is usually `750`.
5. **Is the website inside a sub-folder?** If `yourdomain/html_site/` opens the
   website but `yourdomain/` shows 403, the files were uploaded one folder too
   deep (for example the whole project was extracted into `public_html`). Either
   upload the project's top-level `.htaccess` into `public_html` (replace the
   old one; download a copy of the old one first): it shows the website at the
   domain and keeps the exam portal's code private. Or open
   `public_html/html_site` in File Manager, select everything (turn on "Show
   hidden files" so `.htaccess` is included), **Move** it to `public_html`, and
   move the rest of the project out of `public_html` into your home folder.
6. **Look at the error.** **Setup Python App** shows the app's log file
   (`stderr.log` in the application root). Errors there, such as a missing
   package or `DJANGO_SECRET_KEY`, mean the app started but failed; fix them
   and click **Restart**.

---

## Plain HTML website (any hosting plan)

The `html_site/` folder holds a ready-made website of plain HTML pages: home,
exams, about, FAQ, contact, privacy policy, terms, refund policy and the
404/403 pages. HTML works on **every** hosting plan, including PHP-only plans
that cannot run Django, so uploading it replaces the LiteSpeed "403 Forbidden"
page straight away.

1. Open `html_site/assets/site.js` and fill in `email`, `phone` and `whatsapp`
   (or set them later in the website admin → Settings).
2. Create `contact-settings.php` next to `contact.php` with the address that
   receives contact messages and the admin password (see `UPLOAD-INSTRUCTIONS.txt`).
3. Upload everything in `html_site/` (including `.htaccess` and the `assets`
   folder) into `public_html`, so `index.html` sits directly inside it.
4. Open your domain.

`html_site/UPLOAD-INSTRUCTIONS.txt` has the full steps.

**Exams on the website (PHP, no portal needed).** Students register on
`register.html` (with a password), log in on `login.html`, pick an exam on
`exams.html`, and take it on `exam.php`: a timer, answers saved as they go
(the server keeps the deadline; late answers are not counted), the exam sent by
itself when time is up, then the score and the marked answers with
explanations. `student.php` is “My account” (results, change password, forgot
password by email). In the website admin, **Exams** writes exams (time, pass
mark, attempts, negative marking, shuffling, a random set of questions per
student) and adds questions by hand, from a pasted question paper, from a PDF
read in the browser (pdf.js), or with **Read with AI**. The question paper and
its answer key are uploaded in two separate boxes: box 2 adds the answers of a
separate answer key PDF to the questions already in the exam, matched by the
paper's question numbers (typed keys are read without AI). PDFs up to 2 GB
are accepted: the page uploads a big PDF in parts of a few MB (below the
hosting's `upload_max_filesize`, so no PHP setting needs changing; a lost part
is sent again), and the server passes it on to Gemini's resumable file upload
in 16 MB parts over several short requests (hosting time limits). Claude
reads PDFs up to 20 MB. The AI is Google
Gemini (a free key from [aistudio.google.com/apikey](https://aistudio.google.com/apikey),
added in **Settings**; the newest free “Flash” model is chosen by itself) and/or
Claude: with both keys, when one fails, is out of credit or busy, the other one
reads the PDF at once, and the one that failed rests for a while. **Settings →
Speed** is “Fast” by default (Gemini Flash with little thinking, Claude Haiku).
Server-wide default keys can also be set as `GEMINI_API_KEY` / `ANTHROPIC_API_KEY`
environment variables. Questions waiting for their answer key are not shown to
students, and the exam cannot be opened until they have one; **Results** shows
every attempt with the marked answers and a CSV download; **Students** sets a
new password for a student.

**Certificates** (website admin → **Certificates**) are made by hand (for
anyone: name, email, what it is for, score or grade, date, design), from one
result (**Results** → “🏅 Certificate”), or for everyone who passed an exam at
once; each can be emailed. A student who passes also gets theirs from the
result page and sees it under “My account” (turn that off in **Certificates →
Design**). Every certificate has a number such as `SCO-7K3M-Q9XP` and its own
page, `certificate.php?code=…`, which shows that it is genuine (or cancelled)
and prints on one A4 page (“Print / Save as PDF”). **Design** sets the name at
the top, the usual title, who signs it and the colours. Each certificate carries
the Student Cart Online logo (`html_site/assets/cert-logo.webp`) and the
student's name, class, subject, chapter, marks and percentage; the AI (Gemini
first, Claude if Gemini cannot) writes its title, line and a short message from
those details (“Let the AI write the wording”, on by default when an AI key is set).

**Shop** (website admin → **Shop**; buyers use `shop.php`): sell e-books, notes
and question banks. Add an item with its price and file (any type, 0 KB to 3 GB;
a big file is uploaded in parts, so the hosting's upload limit does not matter),
and under **Payment** your UPI QR code picture and UPI ID. A buyer must log in,
presses **Buy**, scans the QR code (or taps “Open my UPI app” on a phone), pays,
and types the 12-digit **UTR** with a screenshot of the payment (`order.php`).
The UTR is checked: 12 digits, not already used for another order, not a
made-up number; the AI reads the screenshot (amount, payee, UTR, date,
“successful”) and says “looks fine”, “suspicious” or “looks fake”. **The admins
get an email for every payment** asking them to check that UTR in the UPI app,
with the AI's verdict (⚠ in the subject when something is wrong). Choose who:
**Payment → “Email these admins to check each UTR”** (several addresses,
separated by commas; empty = the address for form emails), and tick “Also email
when someone presses Buy” for an email as soon as an order is made. “Send a
test email to the admins” checks that the emails arrive; each payment in
**Payments to check** shows whether its email was sent, with “Email the admins
again”. The AI cannot see your bank account, so check your UPI app, then
**Approve** (the buyer gets an email and the download opens in “My purchases”)
or **Reject** with a reason. Nothing can be downloaded without your approval.

**Approval by the AI** (off until you turn it on: **Payment → “Let the AI
approve a payment by itself when every check passes”**). Then a payment whose
every check passes unlocks the download at once; any failed check leaves it
for you, as above. The checks: the UTR is 12 digits, not made up and never sent
for another order (rejected ones too); the very same screenshot (SHA-256) was
never sent before; the price is at most your limit (default ₹500); at most 25
approvals by the AI a day (you choose) and 3 for one buyer, none for a buyer
with a rejected order in the last 30 days; the screenshot came at least 45
seconds after Buy and is a whole screen. Then two AI looks: the first compares
the screenshot with the order, the second (by Claude when you have both keys,
else Gemini again) is not told the amount, UTR or payee and only copies what it
reads. The website compares both with the order itself: the exact amount, the
same UTR, “successful”, paid to your UPI ID or account name, a date (India time)
after the order and not in the future, no signs of editing, both at least 90%
sure, the same date in both, and (can be turned off) the UTR's first digits
fitting the payment's date (year's last digit + day of the year). Text written
in a screenshot is never followed. Each UTR and screenshot is claimed by one
order only (a primary key in `site_payment_claims`, so two orders sent at the
same moment cannot both pass). Every check is shown with the order (✓ / ✗) and
emailed to the admins; an approval by the AI is emailed as “✅ AI approved”, and
**Approved by the AI → “Lock again”** locks the download again and tells the
buyer. A screenshot is not proof that money arrived: a very good fake can pass,
so look for each approved UTR in your UPI app, and keep the price limit low.
Files, QR code and screenshots are kept in the private `contact-messages/shop/`
folder next to `public_html`, never on the website itself.

**AI replies to messages** (website admin → **Settings → AI replies**): the
AI (the same Gemini / Claude keys) reads each new contact message, writes what
the person needs, sorts it (exam, account, payment, complaint…) and writes the
reply from facts about the website, its FAQ page, the open exams and your own
notes. “Write a draft” (the default) keeps the reply in **Messages** for you to
check, change and send; “Send at once” emails it straight away, except
payments, refunds, complaints and anything the AI says a person must check,
which stay as drafts. Replies are sent with PHP mail, with the person's message
quoted and your help email as the reply-to address.

**The website's database, `student2_exam_portal`.** Students, exams and
their questions, attempts and results, contact messages and registrations are
kept in SQL tables (`site_students`, `site_exams`, `site_questions`,
`site_attempts`, `site_messages`, `site_registrations`, `site_certificates`,
`site_replies`, `site_products`, `site_orders`; `html_site/site-db.php`). New tables are added to an existing
database by themselves the first time the new website runs.
Out of the box they are in a database file (SQLite),
`contact-messages/student2_exam_portal.sqlite` next to `public_html`: nothing to
set up. For MySQL / MariaDB: cPanel → **MySQL® Databases** → create
`student2_exam_portal` (cPanel names it `youruser_student2_exam_portal`) and a
user, add the user to the database with **ALL PRIVILEGES**, then website admin
→ **Settings → Database** → **Connect and move the data**: the tables are made
and everything is copied in. (Or give the package builder `SITE_DB_NAME`,
`SITE_DB_USER` and `SITE_DB_PASSWORD`.) PostgreSQL works too. The same tables
as SQL files, for phpMyAdmin → Import, are in `database/`
(`student2_exam_portal.mysql.sql`, `student2_exam_portal.pgsql.sql`); after
changing the tables in `site-db.php`, write them again with
`cd html_site && php -r "require 'site-db.php'; echo db_schema_file('mysql');" > ../database/student2_exam_portal.mysql.sql`.
`database/student2_exam_portal_full.mysql.sql` is the whole database for
MySQL / MariaDB in one file: every table with a note on each table and column
(shown as comments in phpMyAdmin), the keys and the version row, with the cPanel
steps at the top. Import it into a new empty database, then **Connect and move
the data**: the website copies its data in. Write it again with
`cd html_site && php -r "require 'db-export.php'; echo db_mysql_export_text();" > ../database/student2_exam_portal_full.mysql.sql`.
Website admin → **Settings → Database → Download the database (.sql)** gives
the same file with all the data in it (students, exams, questions, results,
certificates, messages, shop items and orders), from whichever database the
website uses: a backup, or a way to move to another MySQL database (Import it
there, then connect to it: a database that already has data is used as it is).
It holds students' emails and scrambled passwords, so keep it private; uploaded
files (shop items, payment screenshots) are not in it.
Data that an older version kept in files (`students.json`, `exams.json`,
`attempts/`, `messages.csv`, `registrations.csv`) is copied into the database
the first time it is used; the files are left as they were.

The contact form is sent by `contact.php` (PHP, on every cPanel plan): each
message is saved privately and emailed to you. Read, answer, delete and
download messages in the website admin, `/admin.html`
(linked at the bottom of every page; password from `contact-settings.php`).
The admin's **Settings** page sets the email, phone and WhatsApp shown on the
site, a notice bar, where form emails go (with a test email) and the admin
password; **Website check** finds missing or broken pages and moves files that
do not belong on the website (exam portal templates, setup files) into a
private folder. `--website-out website_public_html.zip` on
`deploy/make_cpanel_package.py` writes a zip of only the website, to extract
inside `public_html`.

A good setup for a PHP-only plan: keep these pages at `studentcartonline.in`
and run the exam portal on Render at `exam.studentcartonline.in`. In Render
add the custom domain `exam.studentcartonline.in` (Settings → Custom Domains);
at your domain's DNS page add the `CNAME` record Render shows for `exam`; then
set `portalUrl: "https://exam.studentcartonline.in"` in `site.js`.
`render.yaml` already allows that address.

The exam portal has the same About, FAQ, Contact, Privacy, Terms and Refund
pages built in, at `/about/`, `/faq/`, `/contact/`, `/privacy/`, `/terms/` and
`/refund-policy/`. Their contact details come from **Admin → Site settings**.
Messages sent with the portal's contact form are listed in **Admin → Contact
messages** and emailed to `CONTACT_EMAIL` (else the support email, else
`ADMIN_EMAIL`).
The policies are a starting point, not legal advice: read them and change what
does not match how you run the site.

---

## Sending email

The portal emails each student their marksheet as soon as it is ready (published, with its teacher's
remark written), with a copy to the parent or guardian email in the student's profile. It also sends
password-reset links. For that it needs a mail server; without one, emails are only written to the
server log and the admin shows a red note.

**cPanel, no password needed:** set `EMAIL_USE_SENDMAIL=1`. Emails then go out through the
server's own mail program, the same way PHP's `mail()` does (the cPanel package sets this). Use
`DEFAULT_FROM_EMAIL=Student Cart Online <noreply@yourdomain>` so that the sender is your domain.

Or add these settings (on your host's settings page, or in `.env`):

| Setting | Gmail | Your hosting's email (cPanel) |
|---|---|---|
| `EMAIL_HOST` | `smtp.gmail.com` | `mail.YOUR-DOMAIN` (cPanel → Email Accounts → Connect Devices) |
| `EMAIL_PORT` | `587` | `587` (or what cPanel shows) |
| `EMAIL_HOST_USER` | your Gmail address | the full mailbox address, e.g. `results@studentcartonline.in` |
| `EMAIL_HOST_PASSWORD` | an **App password** (below), not your normal password | the mailbox password |
| `DEFAULT_FROM_EMAIL` | `Student Cart Online <you@gmail.com>` | `Student Cart Online <results@studentcartonline.in>` |

**Gmail App password:** turn on 2-Step Verification in your Google account, then open
*Security → App passwords*, create one named "Exam portal" and copy the 16 letters into
`EMAIL_HOST_PASSWORD`. Gmail sends up to about 500 emails a day; for more, use your domain's mailbox
or a service such as Brevo, Mailgun or Amazon SES (they give you the same five settings).

**Never put the password in the code or on GitHub.** It belongs only in the host's settings or `.env`.

Then, in the admin:

1. **Website → Site settings → Email**: set **Website address** (e.g.
   `https://exam.studentcartonline.in`) so the "View marksheet" button in the email opens your site.
   Leave **Email marksheets automatically** and **Also send a copy to the parent / guardian** on, or
   turn them off.
2. Click **Check that email works: send a test email** on that page and send one to yourself.
3. **Results → Marksheets** shows an *Email* column (Emailed, Email failed with the reason, No email
   address…). Select marksheets and choose **Email selected marksheets to the students (and parents)** to send
   them again. Students can press
   **Email me this marksheet** on their marksheet.

Marksheets that existed before this feature are not emailed automatically. To send them, or to retry
failed emails, run on the server (or add it to cron):

```bash
python manage.py send_marksheet_emails --failed       # retry the ones that failed
python manage.py send_marksheet_emails --all-unsent   # every published marksheet not yet emailed
python manage.py send_marksheet_emails --ids 12 15    # these marksheets, again
```

Add `--dry-run` to see the list without sending.

## Use your own domain (for example studentcartonline.in)

You can keep your domain where you bought it and run the site on Render, Railway
or a VPS.

**Render:** open the web service → **Settings → Custom Domains → Add**, enter
`studentcartonline.in` and again `www.studentcartonline.in`. Render shows the
DNS records to add. At the company where the domain is registered (its **DNS**
or **DNS zone** page) add exactly those records, and delete any old `A` record
for `@` and `www` that points at the previous hosting. When Render shows
**Verified**, it creates the HTTPS certificate by itself. `render.yaml`
already allows `studentcartonline.in` and `www.studentcartonline.in`; for
another domain change `ALLOWED_HOSTS` in the service's **Environment** page.

**VPS:** add an `A` record for `@` (and `www`) pointing to the server's IP
address and put the domain in `DOMAIN` in `deploy/.env`.

DNS changes can take from a few minutes up to a few hours to reach everyone.

---

## 6. PythonAnywhere

1. Sign up at <https://www.pythonanywhere.com>. The free plan gives
   `YOURNAME.pythonanywhere.com`.
2. Open a **Bash console** and run (replace the repository address, or upload
   the zip in **Files** and `unzip` it):
   ```sh
   git clone https://github.com/YOUR-NAME/YOUR-REPO.git exam
   cd exam/exam_portal
   python3 -m venv .venv && . .venv/bin/activate
   pip install -r requirements.txt
   cp .env.example .env && nano .env
   ```
   In `.env` set `DJANGO_SECRET_KEY`, `ALLOWED_HOSTS=YOURNAME.pythonanywhere.com`
   and `ADMIN_PASSWORD`; leave `DATABASE_URL` empty. Then:
   ```sh
   python manage.py migrate
   python manage.py collectstatic --noinput
   python manage.py ensure_admin --create-only
   python manage.py seed_demo
   ```
3. **Web → Add a new web app → Manual configuration** → the same Python
   version as your console.
4. On the Web page set **Virtualenv** to `/home/YOURNAME/exam/exam_portal/.venv`.
5. Click the **WSGI configuration file** link, delete everything in it and paste:
   ```python
   import sys
   sys.path.insert(0, "/home/YOURNAME/exam/exam_portal")
   from passenger_wsgi import application  # noqa
   ```
6. Under **Static files** add URL `/static/` → directory
   `/home/YOURNAME/exam/exam_portal/staticfiles`.
7. Click **Reload** and open your site.

The free plan can only reach some outside websites, so the AI features may
need a paid plan.

---

## 7. Vercel

Vercel runs the site using `vercel.json` and `api/index.py`.

- **Without a database** it runs as a **demo**: the sample exams are there, but
  data and accounts are lost whenever Vercel restarts the server.
- **For a real site** add a PostgreSQL database (Vercel **Storage → Neon**, or
  <https://neon.tech>) and set these in **Project → Settings → Environment
  Variables**: `DATABASE_URL`, `DJANGO_SECRET_KEY`, `ADMIN_USERNAME`,
  `ADMIN_PASSWORD`, and optionally `ANTHROPIC_API_KEY`. Then redeploy.
- In **Project → Settings → General** leave **Root Directory** empty and set
  **Framework Preset** to **Other**.

Vercel functions stop after a time limit, so very long AI jobs work better on
Render, Railway or a VPS.

---

## Fixing common errors

| You see | Cause and fix |
|---|---|
| **400 Bad Request** | The address is not in `ALLOWED_HOSTS`. Add it (without `https://`) and restart. |
| **403 "The form expired" / CSRF** when logging in | You opened the site over plain `http://` while it expects HTTPS. Use `https://`, or while testing on a server IP set `SECURE_COOKIES=0`. Behind a proxy that is not detected, set `BEHIND_HTTPS_PROXY=1`. |
| **403 Forbidden** on a LiteSpeed or Apache page ("Proudly powered by LiteSpeed Web Server") | The hosting server refused the request before it reached the site. See ["403 Forbidden … LiteSpeed"](#403-forbidden--proudly-powered-by-litespeed-web-server). |
| **404 on every page** | The host is not running the Django app (for example Netlify, which only serves static files). Use one of the options above. |
| Page has **no colours / CSS** | Run `python manage.py collectstatic --noinput` and restart (Docker, Render and Railway do this for you). |
| **500 Server Error** | Check the logs on your host. Usually `DJANGO_SECRET_KEY` or `DATABASE_URL` is missing or wrong. |
| "Set the DJANGO_SECRET_KEY environment variable" | Add `DJANGO_SECRET_KEY` in the host's settings or `.env`. |
| UPI QR code disappeared after a deploy | The host wipes its disk. With `DATABASE_URL` set on Render, Railway, Vercel, Fly.io or Koyeb uploads are stored in the database automatically; elsewhere set `MEDIA_STORAGE=database`. Upload the QR code again once. |
| Admin password not accepted after a restart | Run `python manage.py ensure_admin` on the server to set it back to `ADMIN_PASSWORD`. |
| Is the site up? | Open `/healthz/`: it shows `{"status": "ok"}` when the site and its database work. |
