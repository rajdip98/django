"""
Build a zip for cPanel with the settings already filled in.

    python deploy/make_cpanel_package.py --domain studentcartonline.in --out exam_portal_cpanel.zip

The zip is extracted in the cPanel home folder and holds these folders:

* public_html/: the website (html_site) for the domain, with a working contact
  form (contact.php saves each message and emails it) and contact-settings.php.
  public_html/teacher_enterprise_module/: the Teacher Enterprise Module (teachers'
  question vaults, paid exams, wallets, withdrawals), signed in through the
  website admin; its config/config.php and config/database.php only load the
  website settings (config/website-*.php): no keys in the zip.
* exam_portal_app/: the exam portal for cPanel "Setup Python App", served at
  the portal address (exam.DOMAIN unless --portal-domain says otherwise), with
  - .env: DEBUG off, a new random DJANGO_SECRET_KEY, ALLOWED_HOSTS and SITE_URL,
    email through the server (sendmail), sample exams on an empty site, and the
    PostgreSQL lines (DATABASE_NAME / DATABASE_USER / DATABASE_PASSWORD) to fill
    in once the database exists in cPanel; until then SQLite is used;
  - requirements.txt without gunicorn, which cPanel does not need;
  - CPANEL-SETUP.txt: the steps.
* database/: the tables of the website's database (student2_exam_portal) as
  SQL files, for phpMyAdmin (optional: the website makes them by itself).

Secrets come from the environment and are written only into the zip:
ADMIN_PASSWORD (admin account, also opens the website's message list),
CONTACT_EMAIL (where contact messages are emailed), SUPER_ADMIN_PASSWORD and SUPER_ADMIN_EMAIL
(the super admin: only they can change the admin password, with a code emailed to that address) and, optionally,
DATABASE_NAME / DATABASE_USER / DATABASE_PASSWORD (the portal's PostgreSQL) and
SITE_DB_NAME / SITE_DB_USER / SITE_DB_PASSWORD (the website's MySQL database,
student2_exam_portal; without them the website uses a database file until the
admin connects one in Settings → Database).
DEVELOPER_NAME / DEVELOPER_PHONE (optional) are written into assets/site.js in
the zip: "Website developed by …" at the bottom of every page and on the About
page (the admin can change them in Settings).

The zip contains secrets: give it only to the site owner, never commit it.
"""
import argparse
import hashlib
import json
import os
import re
import secrets
import subprocess
import sys
import zipfile
from pathlib import Path

ROOT = Path(__file__).resolve().parent.parent
APP = "exam_portal_app"
SKIP_PARTS = {"__pycache__", "media", "staticfiles"}
SKIP_NAMES = {"db.sqlite3", ".env", ".setup.lock", "stderr.log"}
SKIP_REQUIREMENTS = ("gunicorn",)
SITE = "public_html"
SITE_SKIP = {"UPLOAD-INSTRUCTIONS.txt", "contact-settings.php"}
MODULE = "teacher_enterprise_module"
# Not on a live website: the module's tests (they need a test database), its demo accounts and any local settings.
MODULE_SKIP_PREFIXES = (f"{MODULE}/tests/", f"{MODULE}/database/demo_data.sql", f"{MODULE}/config/config.php", f"{MODULE}/config/database.php")
MODULE_STUBS = {
    "config/config.php": "<?php\n// Teacher Enterprise Module inside the website: the settings are in website-config.php (no keys here).\n"
                         "return require __DIR__ . '/website-config.php';\n",
    "config/database.php": "<?php\n// Teacher Enterprise Module inside the website: the website's own database (website-database.php).\n"
                           "return require __DIR__ . '/website-database.php';\n",
}


def _module_files():
    """The module's files for the website (paths from the project root)."""
    names = subprocess.run(["git", "ls-files", MODULE], cwd=ROOT, check=True, capture_output=True, text=True).stdout.split()
    return [n for n in names if (ROOT / n).is_file() and not n.startswith(MODULE_SKIP_PREFIXES)]

SETUP_TEXT = """\
STUDENT CART ONLINE ON cPANEL – SETUP
=====================================

The zip has two folders:
  public_html/       the website for {domain}, WITH ONLINE EXAMS: students
                     register, log in, take timed exams and see their results
                     right on the website. Needs nothing but PHP (every cPanel).
  {app}/   the separate exam portal (wallet, marksheets, Google sign-in)
                     for {portal}. OPTIONAL: steps B to E only if you want it.

Most sites need only step A.

A. WEBSITE AND CONTACT FORM (2 minutes)
   1. cPanel → File Manager → open your HOME folder (the one that CONTAINS
      public_html). Upload this zip there. Right-click → Extract.
      The website files in public_html are updated. Delete the zip afterwards
      (it contains your passwords).
      (Only updating the website? Upload website_public_html.zip INTO
      public_html and Extract it there instead.)
      Never upload single files from the exam_portal folder into public_html:
      they show program code to visitors. The website admin → "Website check"
      finds such files and moves them away.
   2. Open https://{domain}/contact.html and send a test message.
      It is saved and emailed to: {contact_to}
      Website admin: https://{domain}/admin.html (not linked from the website:
      type this address or bookmark it)
      (password: {password_note})
      Not in your inbox? Look in the spam folder. To change the address,
      edit public_html/contact-settings.php.
   3. DATABASE "student2_exam_portal": the website keeps students, exams,
      results and messages in an SQL database. It works straight away with a
      database file in the private contact-messages folder. To use MySQL
      (recommended: phpMyAdmin, cPanel backups):
        cPanel → MySQL® Databases → Create New Database: student2_exam_portal
        (cPanel names it CPANELUSER_student2_exam_portal) → add a MySQL user
        with a strong password → "Add User To Database" with ALL PRIVILEGES.
        Then website admin → Settings → Database: fill in the two names and
        the password → "Connect and move the data". The tables are made and
        everything is copied in. (database/student2_exam_portal.mysql.sql in
        the project is the same tables, for phpMyAdmin → Import: optional;
        database/student2_exam_portal_full.mysql.sql has a note on every
        table and column.) Backup: Settings → Database → "Download the
        database (.sql)": all the data as one MySQL file. Keep it private.
        Other database programs (SQLite, PostgreSQL, MongoDB, Cassandra,
        Elasticsearch, Redis, vector databases): database/README.md in this
        zip has the tables for each and the steps; Settings → Database →
        "Copies for other databases" gives each one with all the data. The
        website itself runs on one database (above); the others need servers
        of their own, which cPanel hosting does not have.
   4. EXAMS: website admin → Exams → "+ New exam". Give it a title and a time,
      then add its questions: type them, paste a question paper, or upload
      PDFs: box 1 is the question paper, box 2 its answer key when the answers
      are in a separate PDF ("Read the questions/answers" for typed PDFs; "Read
      with AI" for any PDF, scanned ones too, after you add a free Google
      Gemini key in Settings – sign in at https://aistudio.google.com/apikey
      with a Google account → "Create API key". A Claude key can be added too:
      when one AI fails or is busy, the other one takes over). PDFs up to 2 GB
      (a big one is uploaded in parts: keep the page open). Check the questions,
      then click "Open for students". Students see it on
      https://{domain}/exams.html, register, and take it. Every result is in
      the admin → Results (with each student's marked answers, and a download).
      Exams run in FULL SCREEN: the questions show only in full screen, and
      leaving it (Esc, another tab, window or app) is counted; after 3 times
      (each exam's settings → "Full-screen exam") the exam is sent by itself.
   5. CERTIFICATES and AI REPLIES: admin → Certificates makes certificates (by
      hand, or for everyone who passed an exam; students who pass also get
      theirs on the result page). Admin → Settings → AI replies: the AI writes
      the reply to each contact message for you to check and send ("Write a
      draft"), or sends it itself ("Send at once"; payments and complaints
      always wait for you).
   6. SHOP: admin → Shop → Payment: upload your UPI QR code, type your UPI
      ID and the admin emails that are asked to check each UTR. Then "Add an item" (e-book, notes or question bank; files up to 3 GB).
      Buyers pay by UPI and send the UTR with a screenshot; the AI checks it
      and you get an email for every payment (marked ⚠ when it looks fake).
      Check your UPI app, then Approve: only then can the buyer download.
      Optional: Payment → "Let the AI approve a payment by itself when every
      check passes" (two AI looks and many rules; a price limit; you can
      "Lock again"). Keep the limit low: a screenshot is not proof of payment.
   7. TEACHER ENTERPRISE (teachers' private question vaults, exams students
      pay for, each teacher's share in a wallet, withdrawals): it uses the
      website's own database (MySQL, PostgreSQL or the database file) and
      makes its tables by itself. Website admin → menu "Teacher Enterprise" →
      "Set up & payment keys" shows it is ready. All its pages are in the
      same menu; teachers find it in their own menu after you approve them
      once (Teacher Enterprise → Teachers). Its secret key is made in the
      private folder (contact-messages/teacher-module-key.php): keep it in
      your backups.

B. SEPARATE EXAM PORTAL – OPTIONAL (about 10 minutes)
   1. Create the address {portal}:
      cPanel → Domains → Create A New Domain (older cPanel: Subdomains)
        Domain ............ {portal}
        Untick "Share document root"; leave the folder it suggests.
      Click Submit. (If your domain's DNS is not managed in this cPanel, add an
      A record for "{portal_label}" pointing to the same IP as {domain}.)
   2. cPanel → Setup Python App → CREATE APPLICATION
        Python version ............ the newest offered (3.10 or newer)
        Application root .......... {app}
        Application URL ........... {portal}   (leave the path box empty)
        Application startup file .. passenger_wsgi.py
        Application Entry point ... application
      Click CREATE.
   3. On the same page, under "Configuration files": type requirements.txt,
      click Add, then click "Run Pip Install" and wait until it finishes.
   4. Scroll up and click RESTART. Open https://{portal}/
      The first visit takes up to a minute: the site creates its database,
      the admin account and the sample exams by itself.
   5. Admin panel: https://{portal}/admin/
        Username: {admin_user}
        Password: {password_note}
      Change it afterwards: "Change password" at the top right.
   6. Free SSL: cPanel → SSL/TLS Status → tick {portal} → Run AutoSSL.

C. POSTGRESQL DATABASE (recommended; until it is set up the portal uses a
   simple SQLite file, which also works)
   1. cPanel → PostgreSQL Databases (under "Databases").
        Create New Database: student2_exam_portal → Create Database.
        Add New User: user name exam, password: copy it from
          exam_portal_app/.env (the line DATABASE_PASSWORD=…) → Create User.
        Add User To Database: pick the user and the database → Submit.
      cPanel puts your cPanel user name in front of both names, e.g.
      CPANELUSER_student2_exam_portal and CPANELUSER_exam. The page shows them.
   2. File Manager → {app}/.env → Edit. Fill in the two names exactly as
      cPanel shows them:
        DATABASE_NAME=CPANELUSER_student2_exam_portal
        DATABASE_USER=CPANELUSER_exam
      (DATABASE_PASSWORD is already filled in.) Save.
   3. Setup Python App → RESTART, open https://{portal}/ (the first visit takes
      up to a minute: the tables, admin account and sample exams are created in
      PostgreSQL). Anything made while SQLite was used stays in db.sqlite3.
   No "PostgreSQL Databases" in your cPanel? Leave DATABASE_NAME empty: the
   portal keeps working with SQLite.

D. GOOGLE SIGN-IN (optional)
   a. https://console.cloud.google.com → APIs & Services → Credentials →
      Create credentials → OAuth client ID → Web application.
   b. Authorised redirect URIs, add exactly:
        https://{portal}/accounts/google/login/callback/
   c. Copy the Client ID and Client secret into {app}/.env:
        GOOGLE_OAUTH_CLIENT_ID=...
        GOOGLE_OAUTH_CLIENT_SECRET=...
   d. Setup Python App → RESTART. "Continue with Google" appears on the
      login and register pages.

E. AI PDF QUESTION UPLOAD IN THE PORTAL (portal admin panel → "AI: upload a PDF of
   questions"; exams on the website use the website admin, A3)
   * A question paper (exam paper, worksheet): choose "Copy the questions of a
     question paper", pick the exam, upload the PDF. Every question is added,
     with the answer from the paper's answer key. Works without an AI key for
     typed papers written like "1. Question (a) .. (b) .. Answer: b".
   * A chapter or notes: choose "Write new questions" and the counts; the AI
     writes the questions. This, and scanned papers, need an AI key:
       get one at https://console.anthropic.com → API keys, put it in
       {app}/.env as ANTHROPIC_API_KEY=... and RESTART.
   * New questions wait for your check (Questions → filter "not approved"),
     unless you tick "Show the questions to students straight away".
   Students then see the exam on https://{portal}/ → Start exam.

IF SOMETHING IS WRONG
  * "The site could not start" page: it names the problem. The full error
    is in {app}/stderr.log (also shown in Setup Python App).
  * PostgreSQL error on that page: check DATABASE_NAME, DATABASE_USER and the
    password in {app}/.env against cPanel → PostgreSQL Databases, and that the
    user was added to the database (C1). RESTART after every change.
  * {portal} shows a 403 / 404 / old page: the app's URL is not {portal}
    (B2), or the subdomain was just created (wait a few minutes). RESTART.
  * "Bad Request (400)": add the address you opened to ALLOWED_HOSTS in
    {app}/.env and RESTART.
  * Emails (contact messages, marksheets, password reset) go out through the
    server's mail program. To use Gmail or another mail server instead, see
    DEPLOY.md, "Sending email".
"""


def _clean_domain(value):
    return value.strip().lower().removeprefix("https://").removeprefix("http://").strip("/")


def build(domain, out, admin_user, admin_password, portal_domain=None, contact_email="", database=None, site_db=None):
    domain = _clean_domain(domain)
    bare = domain.removeprefix("www.")
    portal = _clean_domain(portal_domain or f"exam.{bare}")
    hosts = list(dict.fromkeys([portal, bare, "www." + bare]))
    database = database or {}
    db_password = database.get("password") or secrets.token_urlsafe(18)
    env_lines = [
        "# Settings for this site. Keep this file private. Restart the app after changing it.",
        "DEBUG=0",
        "SITE_NAME=Student Cart Online",
        "MFA_TOTP_ISSUER=Student Cart Online",
        f"DJANGO_SECRET_KEY={secrets.token_urlsafe(50)}",
        f"ALLOWED_HOSTS={','.join(hosts)}",
        f"SITE_URL=https://{portal}",
        "",
        "# PostgreSQL (cPanel → PostgreSQL Databases; see CPANEL-SETUP.txt, part C).",
        "# While DATABASE_NAME is empty, a SQLite file (db.sqlite3) is used.",
        f"DATABASE_NAME={database.get('name', '')}",
        f"DATABASE_USER={database.get('user', '')}",
        f"DATABASE_PASSWORD={db_password}",
        "DATABASE_HOST=localhost",
        "DATABASE_PORT=5432",
        "",
        f"ADMIN_USERNAME={admin_user}",
        f"ADMIN_PASSWORD={admin_password}",
        f"ADMIN_EMAIL={contact_email}",
        "SEED_DEMO=1",
        "BEHIND_HTTPS_PROXY=1",
        "SECURE_COOKIES=1",
        "",
        "# Email (contact messages, marksheets, password reset) through the server's mail program.",
        "EMAIL_USE_SENDMAIL=1",
        f"DEFAULT_FROM_EMAIL=Student Cart Online <noreply@{bare}>",
        f"CONTACT_EMAIL={contact_email}",
        "# Or a mail server (DEPLOY.md, \"Sending email\"):",
        "# EMAIL_HOST=mail.YOUR-DOMAIN",
        "# EMAIL_PORT=587",
        "# EMAIL_HOST_USER=",
        "# EMAIL_HOST_PASSWORD=",
        "",
        "# Optional: AI question generator, AI marksheet remarks, AI control centre.",
        "ANTHROPIC_API_KEY=",
        "",
        "# Optional: Google sign-in (see CPANEL-SETUP.txt, part D).",
        "GOOGLE_OAUTH_CLIENT_ID=",
        "GOOGLE_OAUTH_CLIENT_SECRET=",
    ]
    contact_settings = _contact_settings(bare, admin_password, contact_email, site_db)
    files = subprocess.run(["git", "ls-files", "exam_portal", "html_site", "database"], cwd=ROOT, check=True,
                           capture_output=True, text=True).stdout.split()
    requirements = "".join(
        line + "\n" for line in (ROOT / "exam_portal/requirements.txt").read_text().splitlines()
        if not line.strip().lower().startswith(SKIP_REQUIREMENTS))
    setup = SETUP_TEXT.format(
        app=APP, domain=bare, portal=portal, portal_label=portal.removesuffix("." + bare),
        admin_user=admin_user,
        contact_to=contact_email or "(nobody yet: add an address in public_html/contact-settings.php)",
        password_note="the one in exam_portal_app/.env (ADMIN_PASSWORD)" if admin_password
        else "first type one after ADMIN_PASSWORD= in exam_portal_app/.env, then RESTART")
    out = Path(out)
    with zipfile.ZipFile(out, "w", zipfile.ZIP_DEFLATED) as z:
        def add_file(name, arcname):
            info = zipfile.ZipInfo.from_file(ROOT / name, arcname)
            info.compress_type = zipfile.ZIP_DEFLATED
            z.writestr(info, _site_file(name))

        def add_text(arcname, text, mode=0o644):
            info = zipfile.ZipInfo(arcname)
            info.compress_type = zipfile.ZIP_DEFLATED
            info.external_attr = (0o100000 | mode) << 16
            z.writestr(info, text)

        for name in files:
            if not (ROOT / name).is_file():
                continue
            top, rel = name.split("/", 1)
            rel = Path(rel)
            if top == "database":
                add_file(name, name)
                continue
            if top == "html_site":
                if rel.name not in SITE_SKIP:
                    add_file(name, f"{SITE}/{rel.as_posix()}")
                continue
            if SKIP_PARTS & set(rel.parts) or rel.name in SKIP_NAMES or rel.as_posix() == "requirements.txt":
                continue
            add_file(name, f"{APP}/{rel.as_posix()}")

        for name in _module_files():
            add_file(name, f"{SITE}/{name}")
        for rel, text in MODULE_STUBS.items():
            add_text(f"{SITE}/{MODULE}/{rel}", text)
        add_text(f"{SITE}/contact-settings.php", contact_settings, 0o600)
        add_text(f"{APP}/requirements.txt", requirements)
        add_text(f"{APP}/.env", "\n".join(env_lines) + "\n", 0o600)
        add_text(f"{APP}/CPANEL-SETUP.txt", setup)
        add_text("CPANEL-SETUP.txt", setup)
    return out


def _site_file(name):
    """A file's bytes for the zip; assets/site.js gets the developer's name and phone (DEVELOPER_NAME / _PHONE)."""
    data = (ROOT / name).read_bytes()
    if name != "html_site/assets/site.js":
        return data
    text = data.decode("utf-8")
    for key, env in (("developer", "DEVELOPER_NAME"), ("developer_phone", "DEVELOPER_PHONE")):
        value = " ".join(os.environ.get(env, "").split())[:80]
        if value:
            quoted = json.dumps(value, ensure_ascii=False).replace("<", "\\u003c").replace(">", "\\u003e")
            text = re.sub(rf'^(\s*{key}:\s*)""', lambda m: m.group(1) + quoted, text, count=1, flags=re.M)
    return text.encode("utf-8")


def _contact_settings(bare, admin_password, contact_email, site_db=None):
    salt = secrets.token_hex(8)
    fingerprint = hashlib.sha256((salt + admin_password).encode()).hexdigest() if admin_password else ""
    db_lines = "".join(f"    \"db_{key}\" => {_php_string(value)},\n"
                       for key, value in (site_db or {}).items() if value)
    if db_lines:
        db_lines = "    \"db_driver\" => \"mysql\",\n    \"db_host\" => \"localhost\",\n" + db_lines
    super_lines = ""
    super_password = os.environ.get("SUPER_ADMIN_PASSWORD", "")
    super_email = " ".join(os.environ.get("SUPER_ADMIN_EMAIL", "").split())
    if super_password and super_email:       # only the super admin may change the admin password (with an emailed code)
        super_salt = secrets.token_hex(8)
        super_lines = (f"    \"super_salt\" => {_php_string(super_salt)},\n"
                       f"    \"super_sha256\" => {_php_string(hashlib.sha256((super_salt + super_password).encode()).hexdigest())},\n"
                       f"    \"super_email\" => {_php_string(super_email)},\n")
    return (
        "<?php\n// Website settings (private). \"to\": where contact and registration emails go (several:\n"
        "// separate with commas). The password opens the website admin, /admin.html (stored as a\n"
        "// fingerprint). \"db_...\": the MySQL database student2_exam_portal (without it, a database\n"
        "// file is used). Change them in the website admin → Settings.\n"
        "return [\n"
        f"    \"to\" => {_php_string(contact_email)},\n"
        f"    \"from\" => {_php_string('noreply@' + bare)},\n"
        "    \"site_name\" => \"Student Cart Online\",\n"
        f"    \"salt\" => {_php_string(salt)},\n"
        f"    \"password_sha256\" => {_php_string(fingerprint)},\n"
        + super_lines + db_lines +
        "];\n"
    )


def build_website(domain, out, admin_password, contact_email="", site_db=None):
    """Only the website, with every file at the top of the zip: extract it INSIDE public_html."""
    bare = _clean_domain(domain).removeprefix("www.")
    files = subprocess.run(["git", "ls-files", "html_site"], cwd=ROOT, capture_output=True, text=True,
                           check=True).stdout.split()
    out = Path(out)
    with zipfile.ZipFile(out, "w", zipfile.ZIP_DEFLATED) as z:
        for name in files:
            rel = Path(name).relative_to("html_site")
            if (ROOT / name).is_file() and rel.name not in SITE_SKIP:
                info = zipfile.ZipInfo.from_file(ROOT / name, rel.as_posix())
                info.compress_type = zipfile.ZIP_DEFLATED
                z.writestr(info, _site_file(name))
        for name in _module_files():
            info = zipfile.ZipInfo.from_file(ROOT / name, name)
            info.compress_type = zipfile.ZIP_DEFLATED
            z.writestr(info, (ROOT / name).read_bytes())
        for rel, text in MODULE_STUBS.items():
            info = zipfile.ZipInfo(f"{MODULE}/{rel}")
            info.compress_type = zipfile.ZIP_DEFLATED
            info.external_attr = (0o100000 | 0o644) << 16
            z.writestr(info, text)
        info = zipfile.ZipInfo("contact-settings.php")
        info.compress_type = zipfile.ZIP_DEFLATED
        info.external_attr = (0o100000 | 0o600) << 16
        z.writestr(info, _contact_settings(bare, admin_password, contact_email, site_db))
    return out


def _php_string(value):
    return "'" + str(value).replace("\\", "\\\\").replace("'", "\\'") + "'"


def main():
    parser = argparse.ArgumentParser(description=__doc__.split("\n\n")[0])
    parser.add_argument("--domain", required=True, help="e.g. studentcartonline.in")
    parser.add_argument("--out", default="exam_portal_cpanel.zip")
    parser.add_argument("--portal-domain", help="address of the exam portal (default: exam.DOMAIN)")
    parser.add_argument("--admin-user", default="admin")
    parser.add_argument("--website-out", help="also write a zip of only the website, to extract inside public_html")
    args = parser.parse_args()
    database = {key: os.environ.get(f"DATABASE_{key.upper()}", "") for key in ("name", "user", "password")}
    site_db = {key: os.environ.get(f"SITE_DB_{key.upper()}", "") for key in ("name", "user", "password")}
    site_db = site_db if site_db["name"] else None
    out = build(args.domain, args.out, args.admin_user, os.environ.get("ADMIN_PASSWORD", ""),
                portal_domain=args.portal_domain, contact_email=os.environ.get("CONTACT_EMAIL", ""),
                database=database, site_db=site_db)
    print(f"Wrote {out}. It contains secrets: share it only with the site owner.", file=sys.stderr)
    if args.website_out:
        site = build_website(args.domain, args.website_out, os.environ.get("ADMIN_PASSWORD", ""),
                             contact_email=os.environ.get("CONTACT_EMAIL", ""), site_db=site_db)
        print(f"Wrote {site} (extract it inside public_html).", file=sys.stderr)


if __name__ == "__main__":
    main()
