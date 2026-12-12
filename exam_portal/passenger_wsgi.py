"""
Entry point for shared hosting with cPanel's "Setup Python App" (Hostinger,
GoDaddy, Namecheap, A2 Hosting and others that use Phusion Passenger).

In cPanel set "Application root" to this folder (the one with manage.py),
"Application startup file" to passenger_wsgi.py and "Application Entry
point" to application. Settings come from the .env file in this folder (copy
.env.example). Full steps: CPANEL-SETUP.txt or DEPLOY.md, "Shared hosting
with cPanel".

The site sets itself up when it starts, so no Terminal is needed:

* a live server never runs in development mode (DEBUG defaults to 0 here);
* if .env has no DJANGO_SECRET_KEY, a random one is made and saved in .env;
* the database tables are created or updated (migrate);
* the admin account is created from ADMIN_USERNAME / ADMIN_PASSWORD the first
  time, and with SEED_DEMO=1 the sample exams are added to an empty site.

If a step fails, the page shows a short message and the details go to the
app's log (stderr.log in this folder, shown in "Setup Python App").
"""
import os
import secrets
import sys
import traceback
import warnings
from pathlib import Path

HERE = Path(__file__).resolve().parent
ENV_FILE = HERE / ".env"
sys.path.insert(0, str(HERE))
os.chdir(HERE)
os.environ.setdefault("DJANGO_SETTINGS_MODULE", "exam_portal.settings")
os.environ.setdefault("DEBUG", "0")
# CSS and images are served from the app folders (no collectstatic needed); WhiteNoise
# would otherwise warn on every start that the staticfiles folder is missing.
warnings.filterwarnings("ignore", message="No directory at")


def _env_file_has(key):
    if not ENV_FILE.exists():
        return False
    for line in ENV_FILE.read_text(encoding="utf-8", errors="replace").splitlines():
        name, _, value = line.strip().partition("=")
        if name.strip() == key and value.strip():
            return True
    return False


def _make_secret_key():
    """Save a random DJANGO_SECRET_KEY in .env when none is set anywhere."""
    if os.environ.get("DJANGO_SECRET_KEY") or _env_file_has("DJANGO_SECRET_KEY"):
        return
    text = ENV_FILE.read_text(encoding="utf-8") if ENV_FILE.exists() else ""
    lines = [line for line in text.splitlines() if not line.strip().startswith("DJANGO_SECRET_KEY=")]
    lines.append("DJANGO_SECRET_KEY=" + secrets.token_urlsafe(50))
    ENV_FILE.write_text("\n".join(lines) + "\n", encoding="utf-8")
    try:
        ENV_FILE.chmod(0o600)
    except OSError:
        pass


def _setup():
    """migrate + first admin + sample exams, once at a time (Passenger may start several copies)."""
    from django.core.management import call_command

    lock_path = HERE / ".setup.lock"
    with open(lock_path, "w") as lock:
        try:
            import fcntl

            fcntl.flock(lock, fcntl.LOCK_EX)
        except (ImportError, OSError):
            pass
        call_command("migrate", interactive=False, verbosity=0)
        call_command("prepare_site", stdout=sys.stderr, stderr=sys.stderr)


def _error_app(message):
    body = ("<!DOCTYPE html><meta charset='utf-8'><meta name='viewport' content='width=device-width'>"
            "<title>Site setup problem</title><body style='font-family:sans-serif;max-width:640px;"
            "margin:40px auto;padding:0 16px;line-height:1.5'><h1>The site could not start</h1>"
            f"<p><b>{message}</b></p><p>The full error is in the app's log file (<code>stderr.log</code>, "
            "shown in cPanel → Setup Python App). After fixing it, click <b>Restart</b>.</p>"
            "<p>Common causes: <b>Run Pip Install</b> was not clicked or failed; <code>ALLOWED_HOSTS</code> "
            "or <code>ADMIN_PASSWORD</code> missing in <code>.env</code>.</p></body>").encode()

    def app(environ, start_response):
        start_response("500 Internal Server Error", [("Content-Type", "text/html; charset=utf-8"),
                                                      ("Content-Length", str(len(body)))])
        return [body]

    return app


try:
    _make_secret_key()
    import django
    from django.core.wsgi import get_wsgi_application

    django.setup()
    _setup()
    application = get_wsgi_application()
except Exception as exc:  # noqa: BLE001 - shown as a friendly page instead of a blank 500
    traceback.print_exc(file=sys.stderr)
    from html import escape

    application = _error_app(escape(f"{type(exc).__name__}: {exc}")[:400])
