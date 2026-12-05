import json
import os
import subprocess
import sys
from pathlib import Path

from django.contrib.auth.models import Group, User
from django.test import Client, TestCase
from django.urls import reverse

from accounts.tests import set_auth_records

PROJECT = Path(__file__).resolve().parent.parent


def settings_with(env):
    """Load the settings in a fresh Python with these environment variables; return a few values."""
    code = (
        "import json, django; from django.conf import settings; "
        "print(json.dumps({k: str(getattr(settings, k)) if k in ('DATABASES',) else getattr(settings, k) "
        "for k in ('DEBUG', 'DEMO_MODE', 'ALLOWED_HOSTS', 'CSRF_TRUSTED_ORIGINS', 'WHITENOISE_USE_FINDERS')} | "
        "{'db': settings.DATABASES['default'].get('ENGINE'), 'db_name': str(settings.DATABASES['default']['NAME']), "
        "'db_host': settings.DATABASES['default'].get('HOST', ''), "
        "'proxy': list(getattr(settings, 'SECURE_PROXY_SSL_HEADER', None) or []), "
        "'media': settings.MEDIA_STORAGE, 'storage': settings.STORAGES['default']['BACKEND'], "
        "'secure_cookies': getattr(settings, 'SESSION_COOKIE_SECURE', False)}))"
    )
    clean = {k: v for k, v in os.environ.items() if not k.startswith(("VERCEL", "RENDER", "RAILWAY", "DATABASE",
                                                                         "DJANGO_SECRET", "DEBUG", "ALLOWED",
                                                                         "CSRF", "POSTGRES", "FLY_", "KOYEB",
                                                                         "MEDIA_STORAGE", "SECURE_",
                                                                         "DJANGO_ENV_FILE"))}
    # A developer's own exam_portal/.env must not change what these tests see.
    env = {"DJANGO_ENV_FILE": str(PROJECT / "no-such-env-file"), **env}
    out = subprocess.run([sys.executable, "-c", code], cwd=PROJECT, capture_output=True, text=True,
                         env={**clean, "DJANGO_SETTINGS_MODULE": "exam_portal.settings", **env})
    if out.returncode:
        return {"error": out.stderr.strip().splitlines()[-1]}
    return json.loads(out.stdout)


class DeploymentSettingsTests(TestCase):
    def test_local_development_is_unchanged(self):
        s = settings_with({})
        self.assertTrue(s["DEBUG"])
        self.assertFalse(s["DEMO_MODE"])
        self.assertEqual(s["ALLOWED_HOSTS"], ["localhost", "127.0.0.1"])
        self.assertTrue(s["db_name"].endswith("db.sqlite3"))

    def test_vercel_preview_runs_as_a_demo(self):
        s = settings_with({"VERCEL": "1", "VERCEL_BRANCH_URL": "django-git-x.vercel.app"})
        self.assertFalse(s["DEBUG"])
        self.assertTrue(s["DEMO_MODE"])
        self.assertIn("django-git-x.vercel.app", s["ALLOWED_HOSTS"])
        self.assertIn("https://django-git-x.vercel.app", s["CSRF_TRUSTED_ORIGINS"])
        self.assertIn("https://*.vercel.app", s["CSRF_TRUSTED_ORIGINS"])
        self.assertEqual(s["db_name"], "/tmp/exam_portal.sqlite3")
        self.assertTrue(s["WHITENOISE_USE_FINDERS"])
        self.assertEqual(s["proxy"], ["HTTP_X_FORWARDED_PROTO", "https"])

    def test_real_deployment_needs_a_secret_key(self):
        s = settings_with({"VERCEL": "1", "DATABASE_URL": "postgres://u:p%40ss@db.example.com:6543/exams"})
        self.assertIn("DJANGO_SECRET_KEY", s["error"])
        s = settings_with({"RENDER": "true", "RENDER_EXTERNAL_HOSTNAME": "exams.onrender.com"})
        self.assertIn("DJANGO_SECRET_KEY", s["error"])

    def test_database_url_and_custom_domain(self):
        s = settings_with({"RENDER": "true", "RENDER_EXTERNAL_HOSTNAME": "exams.onrender.com",
                           "DJANGO_SECRET_KEY": "x" * 50, "ALLOWED_HOSTS": "exams.example.in",
                           "DATABASE_URL": "postgres://u:p%40ss@db.example.com:6543/exams"})
        self.assertEqual((s["db"], s["db_name"], s["db_host"]),
                         ("django.db.backends.postgresql", "exams", "db.example.com"))
        self.assertEqual(s["ALLOWED_HOSTS"], ["exams.example.in", "exams.onrender.com", "localhost", "127.0.0.1"])
        self.assertEqual(s["CSRF_TRUSTED_ORIGINS"], ["https://exams.example.in", "https://exams.onrender.com"])
        self.assertFalse(s["DEMO_MODE"])


class ErrorPageTests(TestCase):
    def test_friendly_404(self):
        response = self.client.get("/no-such-page/")
        self.assertEqual(response.status_code, 404)
        self.assertContains(response, "Page not found", status_code=404)
        self.assertContains(response, "Home page", status_code=404)

    def test_friendly_403_in_the_admin(self):
        teacher = User.objects.create_user("teacher", "t@example.com", "pw", is_staff=True)
        teacher.groups.add(Group.objects.get(name="Examiners"))
        self.client.force_login(teacher)
        set_auth_records(self.client, teacher, "password")
        response = self.client.get(reverse("admin:portal_sitesettings_change", args=[1]))
        self.assertEqual(response.status_code, 403)
        self.assertContains(response, "You cannot open this page", status_code=403)

    def test_expired_form_explains_what_to_do(self):
        client = Client(enforce_csrf_checks=True)
        response = client.post(reverse("account_login"), {"login": "x", "password": "y"})
        self.assertEqual(response.status_code, 403)
        self.assertContains(response, "The form expired", status_code=403)


class StartupTests(TestCase):
    def test_demo_start_creates_tables_exams_and_admin(self):
        from django.core.management import call_command  # noqa: F401
        from django.test import override_settings
        from unittest import mock

        from exam_portal import startup

        startup._done = False
        with override_settings(DEMO_MODE=True, ON_VERCEL=True), \
                mock.patch.dict(os.environ, {"ADMIN_PASSWORD": "Demo-admin-pass-1"}), \
                mock.patch.object(startup, "call_command") as call:
            startup.prepare()
            startup.prepare()  # only once per process
        names = [c.args[0] for c in call.call_args_list]
        self.assertEqual(names, ["migrate", "seed_demo", "ensure_admin"])
        # Start-up never resets a password that was changed in the admin panel.
        self.assertEqual(call.call_args_list[-1].kwargs.get("create_only"), True)
        startup._done = False
        with override_settings(DEMO_MODE=False, ON_VERCEL=False), mock.patch.object(startup, "call_command") as call:
            startup.prepare()
        call.assert_not_called()
