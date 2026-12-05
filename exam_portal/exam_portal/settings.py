"""
Django settings for the Online Examination Portal.

Values that differ between development and production are read from
environment variables, with safe-for-development defaults.
"""
import os
from pathlib import Path

from django.core.exceptions import ImproperlyConfigured

BASE_DIR = Path(__file__).resolve().parent.parent

SECRET_KEY = os.environ.get(
    "DJANGO_SECRET_KEY",
    "django-insecure-dev-only-change-me-in-production",
)

DEBUG = os.environ.get("DEBUG", "True").lower() in ("1", "true", "yes")

if not DEBUG and SECRET_KEY.startswith("django-insecure-"):
    raise ImproperlyConfigured("Set the DJANGO_SECRET_KEY environment variable when DEBUG is off.")

ALLOWED_HOSTS = [
    h.strip()
    for h in os.environ.get("ALLOWED_HOSTS", "localhost,127.0.0.1").split(",")
    if h.strip()
]
CSRF_TRUSTED_ORIGINS = [
    o.strip()
    for o in os.environ.get("CSRF_TRUSTED_ORIGINS", "").split(",")
    if o.strip()
]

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

# SQLite for development. For production, point DATABASE_* at PostgreSQL.
if os.environ.get("DATABASE_NAME"):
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
            "NAME": BASE_DIR / "db.sqlite3",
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

# Uploaded chapter PDFs for the AI question generator. They are only read by
# the server; no URL serves them.
MEDIA_ROOT = Path(os.environ.get("DJANGO_MEDIA_ROOT", BASE_DIR / "media"))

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

# Seconds allowed after the timer runs out for the browser's auto-submit
# to reach the server (network delay). Later submissions are not graded.
EXAM_SUBMIT_GRACE_SECONDS = 30

# ---- Security (production) ---------------------------------------------
if not DEBUG:
    SESSION_COOKIE_SECURE = True
    CSRF_COOKIE_SECURE = True
    SECURE_CONTENT_TYPE_NOSNIFF = True
    SECURE_REFERRER_POLICY = "same-origin"
    X_FRAME_OPTIONS = "DENY"
    # Set SECURE_SSL_REDIRECT=True when the app itself receives HTTPS traffic,
    # and BEHIND_HTTPS_PROXY=True when a load balancer terminates TLS.
    SECURE_SSL_REDIRECT = os.environ.get("SECURE_SSL_REDIRECT", "False").lower() in ("1", "true", "yes")
    if os.environ.get("BEHIND_HTTPS_PROXY", "False").lower() in ("1", "true", "yes"):
        SECURE_PROXY_SSL_HEADER = ("HTTP_X_FORWARDED_PROTO", "https")
    SECURE_HSTS_SECONDS = int(os.environ.get("SECURE_HSTS_SECONDS", "0"))

# Log students out after 8 hours of inactivity.
SESSION_COOKIE_AGE = 60 * 60 * 8
