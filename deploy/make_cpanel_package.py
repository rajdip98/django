"""
Build a zip for cPanel "Setup Python App" with the settings already filled in.

    python deploy/make_cpanel_package.py --domain studentcartonline.in --out exam_portal_cpanel.zip

The zip holds one folder, exam_portal_app/, with the exam portal and:

* .env: DEBUG off, a new random DJANGO_SECRET_KEY, ALLOWED_HOSTS and SITE_URL
  for the domain, SQLite, sample exams on an empty site. The admin password is
  taken from the ADMIN_PASSWORD environment variable when it is set (it is
  never written anywhere else); otherwise .env has an empty ADMIN_PASSWORD=
  line to fill in before the first start.
* requirements.txt without the PostgreSQL and gunicorn packages, which cPanel
  does not need (fewer things that can fail in "Run Pip Install").
* CPANEL-SETUP.txt: the steps.

The zip contains secrets: give it only to the site owner, never commit it.
"""
import argparse
import os
import secrets
import subprocess
import sys
import zipfile
from pathlib import Path

ROOT = Path(__file__).resolve().parent.parent
APP = "exam_portal_app"
SKIP_PARTS = {"__pycache__", "media", "staticfiles"}
SKIP_NAMES = {"db.sqlite3", ".env", ".setup.lock", "stderr.log"}
SKIP_REQUIREMENTS = ("psycopg", "gunicorn")

SETUP_TEXT = """\
EXAM PORTAL ON cPANEL – SETUP (about 10 minutes)
================================================

Everything (home page, student registration and login, exams, results,
wallet, admin panel, Google sign-in) is ONE Python program. cPanel runs it
with "Setup Python App". Do NOT copy its files into public_html: then the
server only shows the files (raw {{% ... %}} code, 403 and 404 pages).

1. Empty public_html
   File Manager → Settings → tick "Show Hidden Files". Open public_html,
   select everything, Delete (or Move it into a folder outside public_html).
   Leftover files there are shown instead of the portal.

2. Upload this zip to your HOME folder (the folder that CONTAINS public_html,
   not public_html itself). Right-click → Extract. You get the folder
   {app}. Delete the zip afterwards (it contains your passwords).

3. cPanel → Setup Python App → CREATE APPLICATION
     Python version ............ the newest offered (3.10 or newer)
     Application root .......... {app}
     Application URL ........... {domain}   (leave the path box empty)
     Application startup file .. passenger_wsgi.py
     Application Entry point ... application
   Click CREATE.

4. On the same page, under "Configuration files": type requirements.txt,
   click Add, then click "Run Pip Install" and wait until it finishes
   (a few minutes).

5. Scroll up and click RESTART. Open https://{domain}/
   The first visit takes up to a minute: the site creates its database,
   the admin account and the sample exams by itself.

6. Admin panel: https://{domain}/admin/
     Username: {admin_user}
     Password: {password_note}
   Change it afterwards: "Change password" at the top right.

7. Free SSL (https): cPanel → SSL/TLS Status → Run AutoSSL, if the padlock
   is missing.

GOOGLE SIGN-IN (optional)
  a. https://console.cloud.google.com → APIs & Services → Credentials →
     Create credentials → OAuth client ID → Web application.
  b. Authorised redirect URIs, add exactly:
       https://{domain}/accounts/google/login/callback/
     (and the same with www. if you use www.{domain})
  c. Copy the Client ID and Client secret into {app}/.env:
       GOOGLE_OAUTH_CLIENT_ID=...
       GOOGLE_OAUTH_CLIENT_SECRET=...
  d. Setup Python App → RESTART. The "Continue with Google" button appears
     on the login and register pages.

IF SOMETHING IS WRONG
  * "The site could not start" page: it names the problem. The full error
    is in {app}/stderr.log (also shown in Setup Python App).
  * Still the old page / 403 / 404: public_html is not empty (step 1), or the
    app's URL is not {domain} (step 3). Click RESTART after every change.
  * "Bad Request (400)": add the address you opened to ALLOWED_HOSTS in
    {app}/.env and RESTART.
  * Changed .env or uploaded new files: click RESTART.
  * Email for marksheets and password reset: see DEPLOY.md, "Sending email".
"""


def build(domain, out, admin_user, admin_password):
    domain = domain.strip().lower().removeprefix("https://").removeprefix("http://").strip("/")
    hosts = [domain] if domain.startswith("www.") else [domain, "www." + domain]
    env_lines = [
        "# Settings for this site. Keep this file private. Restart the app after changing it.",
        "DEBUG=0",
        f"DJANGO_SECRET_KEY={secrets.token_urlsafe(50)}",
        f"ALLOWED_HOSTS={','.join(hosts)}",
        f"SITE_URL=https://{domain}",
        "DATABASE_URL=",
        f"ADMIN_USERNAME={admin_user}",
        f"ADMIN_PASSWORD={admin_password}",
        "ADMIN_EMAIL=",
        "SEED_DEMO=1",
        "BEHIND_HTTPS_PROXY=1",
        "SECURE_COOKIES=1",
        "",
        "# Optional: AI question generator, AI marksheet remarks, AI control centre.",
        "ANTHROPIC_API_KEY=",
        "",
        "# Optional: Google sign-in (see CPANEL-SETUP.txt).",
        "GOOGLE_OAUTH_CLIENT_ID=",
        "GOOGLE_OAUTH_CLIENT_SECRET=",
        "",
        "# Optional: real email for marksheets and password resets (DEPLOY.md, \"Sending email\").",
        "# EMAIL_HOST=mail.YOUR-DOMAIN",
        "# EMAIL_PORT=587",
        "# EMAIL_HOST_USER=",
        "# EMAIL_HOST_PASSWORD=",
        "# DEFAULT_FROM_EMAIL=",
    ]
    files = subprocess.run(["git", "ls-files", "exam_portal"], cwd=ROOT, check=True,
                           capture_output=True, text=True).stdout.split()
    requirements = "".join(
        line + "\n" for line in (ROOT / "exam_portal/requirements.txt").read_text().splitlines()
        if not line.strip().lower().startswith(SKIP_REQUIREMENTS))
    setup = SETUP_TEXT.format(app=APP, domain=domain, admin_user=admin_user,
                              password_note="the one in .env (ADMIN_PASSWORD)" if admin_password
                              else "first type one after ADMIN_PASSWORD= in .env, then RESTART")
    out = Path(out)
    with zipfile.ZipFile(out, "w", zipfile.ZIP_DEFLATED) as z:
        for name in files:
            rel = Path(name).relative_to("exam_portal")
            if SKIP_PARTS & set(rel.parts) or rel.name in SKIP_NAMES or not (ROOT / name).is_file():
                continue
            if rel.as_posix() == "requirements.txt":
                continue
            info = zipfile.ZipInfo.from_file(ROOT / name, f"{APP}/{rel.as_posix()}")
            info.compress_type = zipfile.ZIP_DEFLATED
            z.writestr(info, (ROOT / name).read_bytes())

        def add_text(name, text, mode=0o644):
            info = zipfile.ZipInfo(f"{APP}/{name}")
            info.compress_type = zipfile.ZIP_DEFLATED
            info.external_attr = (0o100000 | mode) << 16
            z.writestr(info, text)

        add_text("requirements.txt", requirements)
        add_text(".env", "\n".join(env_lines) + "\n", 0o600)
        add_text("CPANEL-SETUP.txt", setup)
    return out


def main():
    parser = argparse.ArgumentParser(description=__doc__.split("\n\n")[0])
    parser.add_argument("--domain", required=True, help="e.g. studentcartonline.in")
    parser.add_argument("--out", default="exam_portal_cpanel.zip")
    parser.add_argument("--admin-user", default="admin")
    args = parser.parse_args()
    out = build(args.domain, args.out, args.admin_user, os.environ.get("ADMIN_PASSWORD", ""))
    print(f"Wrote {out}. It contains secrets: share it only with the site owner.", file=sys.stderr)


if __name__ == "__main__":
    main()
