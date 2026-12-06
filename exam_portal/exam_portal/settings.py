"""
Django settings for the Online Examination Portal.

Values that differ between development and production are read from
environment variables, with safe-for-development defaults. On hosts where
setting environment variables is awkward (cPanel, PythonAnywhere, a VPS), put
them in a file named .env next to manage.py instead (see .env.example).
"""
import os
import secrets
from pathlib import Path
from urllib.parse import parse_qs, unquote, urlparse

from django.core.exceptions import ImproperlyConfigured

BASE_DIR = Path(__file__).resolve().parent.parent


def _env_bool(name, default=False):
    return os.environ.get(name, str(default)).strip().lower() in ("1", "true", "yes", "on")


def _env_list(name, default=""):
    return [item.strip() for item in os.environ.get(name, default).split(",") if item.strip()]


def load_env_file(path):
    """Copy KEY=value lines from a .env file into os.environ.

    Variables that are already set (by the host's control panel or the shell)
    win over the file. Blank lines and lines starting with # are skipped;
    values may be wrapped in single or double quotes.
    """
    try:
        lines = Path(path).read_text(encoding="utf-8-sig").splitlines()
    except (FileNotFoundError, NotADirectoryError, IsADirectoryError):
        return
    for line in lines:
        line = line.strip()
        if line.startswith("export "):
            line = line[len("export "):].lstrip()
        if not line or line.startswith("#") or "=" not in line:
            continue
        key, value = (part.strip() for part in line.split("=", 1))
        if len(value) >= 2 and value[0] == value[-1] and value[0] in "'\"":
            value = value[1:-1]
        if key:
            os.environ.setdefault(key, value)


load_env_file(os.environ.get("DJANGO_ENV_FILE") or BASE_DIR / ".env")


# ---- Hosting platform --------------------------------------------------------
# Vercel, Render, Railway, Fly.io and Koyeb set these themselves. On them the
# site runs behind an HTTPS proxy and its own address is allowed automatically.
ON_VERCEL = bool(os.environ.get("VERCEL"))
PLATFORM_HOSTS = [h for h in (os.environ.get(k, "").strip() for k in (
    "VERCEL_URL", "VERCEL_BRANCH_URL", "VERCEL_PROJECT_PRODUCTION_URL",
    "RENDER_EXTERNAL_HOSTNAME", "RAILWAY_PUBLIC_DOMAIN", "KOYEB_PUBLIC_DOMAIN",
)) if h]
if os.environ.get("FLY_APP_NAME"):
    PLATFORM_HOSTS.append(os.environ["FLY_APP_NAME"] + ".fly.dev")
ON_PLATFORM = ON_VERCEL or any(os.environ.get(k) for k in (
    "RENDER", "RAILWAY_ENVIRONMENT", "FLY_APP_NAME", "KOYEB_PUBLIC_DOMAIN"))

# A database given as one URL (DATABASE_URL, as Render, Railway, Neon and
# Vercel Postgres provide), or as separate DATABASE_* variables.
DATABASE_URL = os.environ.get("DATABASE_URL") or os.environ.get("POSTGRES_URL", "")
HAS_DATABASE = bool(DATABASE_URL or os.environ.get("DATABASE_NAME"))

# Demo mode: on Vercel without a database. Each server instance gets a fresh
# SQLite database in /tmp with the demo exams; data does not last.
DEMO_MODE = ON_VERCEL and not HAS_DATABASE

DEBUG = _env_bool("DEBUG", default=not ON_PLATFORM)

SECRET_KEY = os.environ.get("DJANGO_SECRET_KEY", "")
if not SECRET_KEY:
    if DEBUG:
        SECRET_KEY = "django-insecure-dev-only-change-me-in-production"
    elif DEMO_MODE:
        SECRET_KEY = secrets.token_urlsafe(50)  # demo data is thrown away with the instance anyway
    else:
        raise ImproperlyConfigured("Set the DJANGO_SECRET_KEY environment variable when DEBUG is off.")
elif not DEBUG and SECRET_KEY.startswith("django-insecure-"):
    raise ImproperlyConfigured("Set the DJANGO_SECRET_KEY environment variable when DEBUG is off.")

ALLOWED_HOSTS = _env_list("ALLOWED_HOSTS") + PLATFORM_HOSTS
# Always answer on localhost too: health checks and the server's own tools use it.
ALLOWED_HOSTS += [h for h in ("localhost", "127.0.0.1") if h not in ALLOWED_HOSTS]
if ON_VERCEL:
    ALLOWED_HOSTS.append(".vercel.app")  # preview and branch addresses change with every push

# Forms posted from these addresses are accepted. Without it, logging in on an
# HTTPS address fails with "403 Forbidden – CSRF verification failed".
CSRF_TRUSTED_ORIGINS = _env_list("CSRF_TRUSTED_ORIGINS")
for _host in ALLOWED_HOSTS:
    if _host in ("*", "localhost", "127.0.0.1"):
        continue
    _origin = "https://*" + _host if _host.startswith(".") else "https://" + _host
    if _origin not in CSRF_TRUSTED_ORIGINS:
        CSRF_TRUSTED_ORIGINS.append(_origin)

INSTALLED_APPS = [
    "django.contrib.admin",
    "django.contrib.auth",
    "django.contrib.contenttypes",
    "django.contrib.sessions",
    "django.contrib.messages",
    "django.contrib.staticfiles",
    "django.contrib.humanize",

    # Sign-in: email/username + password, Google, two-factor, session list.
    "allauth",
    "allauth.account",
    "allauth.socialaccount",
    "allauth.socialaccount.providers.google",
    "allauth.mfa",
    "allauth.usersessions",

    "accounts",
    "exams",
    "results",
    "questionbank",
    "payments",
    "portal",
    "control",
]

MIDDLEWARE = [
    "django.middleware.security.SecurityMiddleware",
    "whitenoise.middleware.WhiteNoiseMiddleware",
    "django.contrib.sessions.middleware.SessionMiddleware",
    "django.middleware.common.CommonMiddleware",
    "django.middleware.csrf.CsrfViewMiddleware",
    "django.contrib.auth.middleware.AuthenticationMiddleware",
    "django.contrib.messages.middleware.MessageMiddleware",
    "django.middleware.clickjacking.XFrameOptionsMiddleware",
    "allauth.account.middleware.AccountMiddleware",
    "allauth.usersessions.middleware.UserSessionsMiddleware",
    "accounts.middleware.StaffSecurityMiddleware",
    "portal.middleware.MaintenanceModeMiddleware",
]

ROOT_URLCONF = "exam_portal.urls"

TEMPLATES = [
    {
        "BACKEND": "django.template.backends.django.DjangoTemplates",
        "DIRS": [BASE_DIR / "templates"],
        "APP_DIRS": True,
        "OPTIONS": {
            "context_processors": [
                "django.template.context_processors.request",
                "django.contrib.auth.context_processors.auth",
                "django.contrib.messages.context_processors.messages",
                "portal.context_processors.portal",
            ],
        },
    },
]

WSGI_APPLICATION = "exam_portal.wsgi.application"

# SQLite for development. For production, set DATABASE_URL (or DATABASE_*) to PostgreSQL.
if DATABASE_URL:
    _db = urlparse(DATABASE_URL)
    if _db.scheme not in ("postgres", "postgresql"):
        raise ImproperlyConfigured("DATABASE_URL must be a postgres:// address.")
    DATABASES = {
        "default": {
            "ENGINE": "django.db.backends.postgresql",
            "NAME": unquote(_db.path.lstrip("/")),
            "USER": unquote(_db.username or ""),
            "PASSWORD": unquote(_db.password or ""),
            "HOST": _db.hostname or "localhost",
            "PORT": str(_db.port or 5432),
            "CONN_MAX_AGE": 60,
            # Encrypted when the database server offers it. An ?sslmode= in the
            # address (Neon adds sslmode=require) or DATABASE_SSLMODE decides.
            "OPTIONS": {"sslmode": os.environ.get("DATABASE_SSLMODE")
                        or (parse_qs(_db.query).get("sslmode") or ["prefer"])[0]},
        }
    }
elif os.environ.get("DATABASE_NAME"):
    DATABASES = {
        "default": {
            "ENGINE": "django.db.backends.postgresql",
            "NAME": os.environ["DATABASE_NAME"],
            "USER": os.environ.get("DATABASE_USER", ""),
            "PASSWORD": os.environ.get("DATABASE_PASSWORD", ""),
            "HOST": os.environ.get("DATABASE_HOST", "localhost"),
            "PORT": os.environ.get("DATABASE_PORT", "5432"),
        }
    }
else:
    DATABASES = {
        "default": {
            "ENGINE": "django.db.backends.sqlite3",
            "NAME": Path(os.environ.get("DJANGO_SQLITE_PATH",
                                        "/tmp/exam_portal.sqlite3" if DEMO_MODE else BASE_DIR / "db.sqlite3")),
        }
    }

AUTH_PASSWORD_VALIDATORS = [
    {"NAME": "django.contrib.auth.password_validation.UserAttributeSimilarityValidator"},
    {"NAME": "django.contrib.auth.password_validation.MinimumLengthValidator"},
    {"NAME": "django.contrib.auth.password_validation.CommonPasswordValidator"},
    {"NAME": "django.contrib.auth.password_validation.NumericPasswordValidator"},
]

LANGUAGE_CODE = "en-us"
TIME_ZONE = "Asia/Kolkata"
USE_I18N = True
USE_TZ = True

STATIC_URL = "static/"
STATICFILES_DIRS = [BASE_DIR / "static"]
STATIC_ROOT = BASE_DIR / "staticfiles"
# Serve CSS and images straight from the app folders when collectstatic has not
# been run (always the case on Vercel); otherwise every stylesheet is a 404.
WHITENOISE_USE_FINDERS = DEBUG or ON_VERCEL or not STATIC_ROOT.exists()

# Uploaded files: UPI QR codes, payment screenshots and chapter PDFs for the
# AI question generator. The site serves the images through its own views
# (only to signed-in users); no public URL serves them.
MEDIA_ROOT = Path(os.environ.get("DJANGO_MEDIA_ROOT", "/tmp/media" if ON_VERCEL else BASE_DIR / "media"))
# "files" keeps uploads in MEDIA_ROOT. "database" keeps them in the database,
# for hosts whose disk is wiped on every deploy or restart (Render, Railway,
# Vercel, Fly.io and Koyeb without a volume); it is the default there when a
# database is set up.
MEDIA_STORAGE = os.environ.get("MEDIA_STORAGE", "database" if ON_PLATFORM and HAS_DATABASE else "files")
if MEDIA_STORAGE not in ("files", "database"):
    raise ImproperlyConfigured('MEDIA_STORAGE must be "files" or "database".')
STORAGES = {
    "default": {"BACKEND": "portal.storage.DatabaseStorage" if MEDIA_STORAGE == "database"
                else "django.core.files.storage.FileSystemStorage"},
    "staticfiles": {"BACKEND": "django.contrib.staticfiles.storage.StaticFilesStorage"},
}

# ---- AI question generator ---------------------------------------------------
# Needs the ANTHROPIC_API_KEY environment variable (or an `ant auth login` profile).
QUESTION_AI_MODEL = os.environ.get("QUESTION_AI_MODEL", "claude-opus-5-5")
QUESTION_AI_MAX_PDF_MB = 20
# Generation runs in a background thread started from the admin. Set this to
# "0" to leave new jobs pending and run them with `manage.py generate_questions`
# (for example from cron) instead.
QUESTION_AI_RUN_IN_BACKGROUND = os.environ.get("QUESTION_AI_RUN_IN_BACKGROUND", "1") == "1"

DEFAULT_AUTO_FIELD = "django.db.models.BigAutoField"

LOGIN_URL = "login"
LOGIN_REDIRECT_URL = "dashboard"
LOGOUT_REDIRECT_URL = "home"

# ---- Sign-in (django-allauth) -------------------------------------------
AUTHENTICATION_BACKENDS = [
    "django.contrib.auth.backends.ModelBackend",
    "allauth.account.auth_backends.AuthenticationBackend",
]
ACCOUNT_ADAPTER = "accounts.adapters.AccountAdapter"
SOCIALACCOUNT_ADAPTER = "accounts.adapters.SocialAccountAdapter"
ACCOUNT_LOGIN_METHODS = {"email", "username"}
ACCOUNT_SIGNUP_FIELDS = ["email*", "username*", "password1*", "password2*"]
ACCOUNT_SIGNUP_FORM_CLASS = "accounts.forms.SignupDetailsForm"
ACCOUNT_UNIQUE_EMAIL = True
# No mail server is needed to sign up; addresses can still be confirmed later.
ACCOUNT_EMAIL_VERIFICATION = os.environ.get("ACCOUNT_EMAIL_VERIFICATION", "optional")
ACCOUNT_LOGIN_ON_PASSWORD_RESET = False
# Failed sign-ins: at most 10 a minute from one IP address and 5 per 5 minutes for one account.
ACCOUNT_RATE_LIMITS = {"login_failed": "10/m/ip,5/5m/key"}
# Linking or removing a Google account asks for the password again first.
SOCIALACCOUNT_REAUTHENTICATION_REQUIRED = True
# Never join a Google sign-in to an existing account just because the emails
# match: the owner links Google themselves, from their own logged-in account.
SOCIALACCOUNT_EMAIL_AUTHENTICATION = False
SOCIALACCOUNT_EMAIL_AUTHENTICATION_AUTO_CONNECT = False
SOCIALACCOUNT_AUTO_SIGNUP = True
SOCIALACCOUNT_QUERY_EMAIL = True
SOCIALACCOUNT_STORE_TOKENS = False
# Google sign-in is shown only when both values are set (Google Cloud console:
# APIs & Services > Credentials > OAuth client ID, type "Web application",
# redirect URI https://YOUR-DOMAIN/accounts/google/login/callback/).
GOOGLE_OAUTH_CLIENT_ID = os.environ.get("GOOGLE_OAUTH_CLIENT_ID", "")
GOOGLE_OAUTH_CLIENT_SECRET = os.environ.get("GOOGLE_OAUTH_CLIENT_SECRET", "")
SOCIALACCOUNT_PROVIDERS = {
    "google": {
        "APPS": [{"client_id": GOOGLE_OAUTH_CLIENT_ID, "secret": GOOGLE_OAUTH_CLIENT_SECRET, "key": ""}]
        if GOOGLE_OAUTH_CLIENT_ID and GOOGLE_OAUTH_CLIENT_SECRET else [],
        "SCOPE": ["profile", "email"],
        "AUTH_PARAMS": {"access_type": "online", "prompt": "select_account"},
        "OAUTH_PKCE_ENABLED": True,
    },
}
MFA_SUPPORTED_TYPES = ["totp", "recovery_codes"]
MFA_TOTP_ISSUER = os.environ.get("MFA_TOTP_ISSUER", "Exam Portal")
USERSESSIONS_TRACK_ACTIVITY = True

EMAIL_BACKEND = os.environ.get("EMAIL_BACKEND", "django.core.mail.backends.console.EmailBackend")
DEFAULT_FROM_EMAIL = os.environ.get("DEFAULT_FROM_EMAIL", "Exam Portal <noreply@localhost>")
# New contact-form messages are emailed here (comma-separated). Empty: the support email
# from Admin → Site settings, else ADMIN_EMAIL.
CONTACT_EMAIL = os.environ.get("CONTACT_EMAIL", "")
# Students who registered on the plain HTML website (html_site/register.php) are saved here;
# the portal creates their accounts (portal/registrations.py). On cPanel the website's
# contact-messages folder sits next to the portal's folder, which is the default.
WEBSITE_REGISTRATIONS_FILE = os.environ.get("WEBSITE_REGISTRATIONS_FILE") or str(
    BASE_DIR.parent / "contact-messages" / "registrations.csv")
ADMIN_EMAIL = os.environ.get("ADMIN_EMAIL", "")
if os.environ.get("EMAIL_USE_SENDMAIL", "").lower() in ("1", "true", "yes"):
    # Shared hosting (cPanel): hand mail to the server's own mail program, like PHP's mail().
    EMAIL_BACKEND = "portal.mail_backends.SendmailBackend"
    SENDMAIL_PATH = os.environ.get("SENDMAIL_PATH", "/usr/sbin/sendmail")
if os.environ.get("EMAIL_HOST"):
    EMAIL_BACKEND = "django.core.mail.backends.smtp.EmailBackend"
    EMAIL_HOST = os.environ["EMAIL_HOST"]
    EMAIL_PORT = int(os.environ.get("EMAIL_PORT", "587"))
    EMAIL_HOST_USER = os.environ.get("EMAIL_HOST_USER", "")
    EMAIL_HOST_PASSWORD = os.environ.get("EMAIL_HOST_PASSWORD", "")
    EMAIL_USE_TLS = os.environ.get("EMAIL_USE_TLS", "True").lower() in ("1", "true", "yes")

# ---- Exam languages ----------------------------------------------------------
# Languages an exam's questions can be written or translated into. Students
# pick one before starting and can switch at any time during the exam.
EXAM_LANGUAGES = [
    ("en", "English"),
    ("bn", "বাংলা (Bengali)"),
    ("hi", "हिन्दी (Hindi)"),
    ("trp", "Kokborok"),
]

# ---- Wallet ------------------------------------------------------------------
# Shown on the wallet page. Money is added by staff in the admin (Wallets and
# fees > Wallet transactions) once a payment has been received.
WALLET_TOPUP_INSTRUCTIONS = os.environ.get(
    "WALLET_TOPUP_INSTRUCTIONS",
    "To add money, pay at your school or exam centre office. Staff will add it to your wallet.",
)

# ---- AI control centre (super admin) ----------------------------------------
CONTROL_AI_MODEL = os.environ.get("CONTROL_AI_MODEL", "claude-opus-5-5")
# The assistant answers in a background thread and the page polls for the
# reply. "0" answers inside the request instead (used by the tests).
CONTROL_AI_RUN_IN_BACKGROUND = os.environ.get("CONTROL_AI_RUN_IN_BACKGROUND", "1") == "1"

# ---- AI marksheets ----------------------------------------------------------
# Marksheets get an automatic remark at once; Claude then writes a personal
# remark in the background. "0" for MARKSHEET_AI turns the AI remark off.
MARKSHEET_AI_ENABLED = os.environ.get("MARKSHEET_AI", "1") == "1"
MARKSHEET_AI_MODEL = os.environ.get("MARKSHEET_AI_MODEL", "claude-opus-5-5")
MARKSHEET_AI_RUN_IN_BACKGROUND = os.environ.get("MARKSHEET_AI_RUN_IN_BACKGROUND", "1") == "1"
# Marksheets are emailed in a background thread so pages never wait for the mail server.
MARKSHEET_EMAIL_RUN_IN_BACKGROUND = os.environ.get("MARKSHEET_EMAIL_RUN_IN_BACKGROUND", "1") == "1"
# The website's address for links in emails. Site settings → "Website address" takes priority.
SITE_URL = os.environ.get("SITE_URL", "").strip()

# Seconds allowed after the timer runs out for the browser's auto-submit
# to reach the server (network delay). Later submissions are not graded.
EXAM_SUBMIT_GRACE_SECONDS = 30

# ---- Security (production) ---------------------------------------------
if not DEBUG:
    # Browsers only send these cookies back over HTTPS. To try the site on a
    # plain http:// address (a server's IP before the domain and HTTPS are set
    # up), set SECURE_COOKIES=0, or signing in fails with a 403 CSRF error.
    SESSION_COOKIE_SECURE = CSRF_COOKIE_SECURE = _env_bool("SECURE_COOKIES", default=True)
    SECURE_CONTENT_TYPE_NOSNIFF = True
    SECURE_REFERRER_POLICY = "same-origin"
    X_FRAME_OPTIONS = "DENY"
    # Set SECURE_SSL_REDIRECT=True when the app itself receives HTTPS traffic,
    # and BEHIND_HTTPS_PROXY=True when a load balancer terminates TLS.
    SECURE_SSL_REDIRECT = os.environ.get("SECURE_SSL_REDIRECT", "False").lower() in ("1", "true", "yes")
    SECURE_REDIRECT_EXEMPT = [r"^healthz/$"]  # health checks call the server over plain HTTP
    if _env_bool("BEHIND_HTTPS_PROXY", default=ON_PLATFORM):
        SECURE_PROXY_SSL_HEADER = ("HTTP_X_FORWARDED_PROTO", "https")
    SECURE_HSTS_SECONDS = int(os.environ.get("SECURE_HSTS_SECONDS", "0"))

# Log students out after 8 hours of inactivity.
SESSION_COOKIE_AGE = 60 * 60 * 8
