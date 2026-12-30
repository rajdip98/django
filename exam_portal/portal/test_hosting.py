"""Tests for running the site on live hosting: .env files, uploads kept in the
database, the health check, admin start-up and the hosting config files."""
import json
import os
import subprocess
import sys
import tempfile
from io import BytesIO, StringIO
from unittest import mock

from django.contrib.auth.models import User
from django.core.files.base import ContentFile
from django.core.management import call_command
from django.test import TestCase, override_settings
from django.urls import reverse

from portal.models import SiteSettings, StoredFile
from portal.storage import DatabaseStorage
from portal.test_deploy import PROJECT, settings_with

REPO = PROJECT.parent
DB_STORAGES = {
    "default": {"BACKEND": "portal.storage.DatabaseStorage"},
    "staticfiles": {"BACKEND": "django.contrib.staticfiles.storage.StaticFilesStorage"},
}


class EnvFileTests(TestCase):
    def write(self, text):
        handle = tempfile.NamedTemporaryFile("w", suffix=".env", delete=False, encoding="utf-8")
        handle.write(text)
        handle.close()
        self.addCleanup(os.unlink, handle.name)
        return handle.name

    def test_settings_come_from_the_env_file(self):
        path = self.write(
            "# live site\n"
            "DEBUG=0\n"
            "export DJANGO_SECRET_KEY='a-long-secret-from-the-file-0123456789'\n"
            'ALLOWED_HOSTS = "exams.example.com,www.exams.example.com"\n'
            "\n"
            "not a setting\n"
        )
        s = settings_with({"DJANGO_ENV_FILE": path})
        self.assertNotIn("error", s)
        self.assertFalse(s["DEBUG"])
        self.assertIn("exams.example.com", s["ALLOWED_HOSTS"])
        self.assertIn("https://www.exams.example.com", s["CSRF_TRUSTED_ORIGINS"])
        self.assertIn("localhost", s["ALLOWED_HOSTS"])  # health checks
        self.assertTrue(s["secure_cookies"])

    def test_the_control_panel_wins_over_the_file(self):
        path = self.write("DEBUG=0\nDJANGO_SECRET_KEY=from-the-file-0123456789abcdef\nALLOWED_HOSTS=old.example.com\n")
        s = settings_with({"DJANGO_ENV_FILE": path, "ALLOWED_HOSTS": "new.example.com"})
        self.assertIn("new.example.com", s["ALLOWED_HOSTS"])
        self.assertNotIn("old.example.com", s["ALLOWED_HOSTS"])

    def test_plain_http_testing_can_turn_secure_cookies_off(self):
        s = settings_with({"DEBUG": "0", "DJANGO_SECRET_KEY": "x" * 50, "SECURE_COOKIES": "0"})
        self.assertFalse(s["secure_cookies"])


class HostingPlatformTests(TestCase):
    def test_render_with_a_database_keeps_uploads_in_the_database(self):
        s = settings_with({"RENDER": "true", "RENDER_EXTERNAL_HOSTNAME": "exams.onrender.com",
                           "DJANGO_SECRET_KEY": "x" * 50, "DATABASE_URL": "postgres://u:p@db:5432/exams"})
        self.assertEqual(s["media"], "database")
        self.assertEqual(s["storage"], "portal.storage.DatabaseStorage")
        self.assertIn("exams.onrender.com", s["ALLOWED_HOSTS"])

    def test_own_server_and_local_keep_uploads_on_disk(self):
        self.assertEqual(settings_with({})["media"], "files")
        s = settings_with({"DEBUG": "0", "DJANGO_SECRET_KEY": "x" * 50,
                           "DATABASE_URL": "postgres://u:p@db:5432/exams", "ALLOWED_HOSTS": "exams.example.com"})
        self.assertEqual(s["media"], "files")
        s = settings_with({"RENDER": "true", "DJANGO_SECRET_KEY": "x" * 50, "MEDIA_STORAGE": "files",
                           "DATABASE_URL": "postgres://u:p@db:5432/exams"})
        self.assertEqual(s["media"], "files")
        self.assertIn("MEDIA_STORAGE", settings_with({"MEDIA_STORAGE": "s3"})["error"])

    def test_fly_and_koyeb_addresses_are_allowed(self):
        s = settings_with({"FLY_APP_NAME": "exams", "DJANGO_SECRET_KEY": "x" * 50})
        self.assertIn("exams.fly.dev", s["ALLOWED_HOSTS"])
        self.assertFalse(s["DEBUG"])
        s = settings_with({"KOYEB_PUBLIC_DOMAIN": "exams-me.koyeb.app", "DJANGO_SECRET_KEY": "x" * 50})
        self.assertIn("exams-me.koyeb.app", s["ALLOWED_HOSTS"])


class DatabaseStorageTests(TestCase):
    def test_save_open_size_list_and_delete(self):
        storage = DatabaseStorage()
        name = storage.save("upi/qr/code.png", ContentFile(b"\x89PNG data"))
        self.assertEqual(name, "upi/qr/code.png")
        self.assertTrue(storage.exists(name))
        self.assertEqual(storage.size(name), 9)
        with storage.open(name) as f:
            self.assertEqual(f.read(), b"\x89PNG data")
        second = storage.save("upi/qr/code.png", ContentFile(b"other"))
        self.assertNotEqual(second, name)  # never overwrites
        self.assertEqual(storage.listdir("upi"), (["qr"], []))
        self.assertEqual(sorted(storage.listdir("upi/qr")[1]), sorted([name.split("/")[-1], second.split("/")[-1]]))
        storage.delete(name)
        self.assertFalse(storage.exists(name))
        with self.assertRaises(FileNotFoundError):
            storage.open(name)
        with self.assertRaises(FileNotFoundError):
            storage.size(name)

    @override_settings(STORAGES=DB_STORAGES)
    def test_uploaded_qr_code_is_served_from_the_database(self):
        from PIL import Image

        from payments.models import UPIAccount

        image = BytesIO()
        Image.new("RGB", (40, 40), "white").save(image, "PNG")
        account = UPIAccount.objects.create(label="Main", payee_name="Portal", upi_id="portal@upi")
        account.qr_code.save("qr.png", ContentFile(image.getvalue()))
        self.assertTrue(StoredFile.objects.filter(name=account.qr_code.name).exists())
        user = User.objects.create_user("student", password="pw-12345-long")
        self.client.force_login(user)
        response = self.client.get(reverse("upi_qr", args=[account.pk]))
        self.assertEqual(response.status_code, 200)
        self.assertEqual(b"".join(response.streaming_content), image.getvalue())


class HealthCheckTests(TestCase):
    def test_health_check_answers_even_in_maintenance_mode(self):
        response = self.client.get("/healthz/")
        self.assertEqual(response.status_code, 200)
        self.assertEqual(response.json(), {"status": "ok"})
        site = SiteSettings.objects.first() or SiteSettings.objects.create()
        site.maintenance_mode = True
        site.save()
        self.assertEqual(self.client.get("/healthz/").status_code, 200)
        self.assertEqual(self.client.get("/").status_code, 503)


class EnsureAdminTests(TestCase):
    def test_create_only_keeps_a_changed_password(self):
        env = {"ADMIN_USERNAME": "boss", "ADMIN_PASSWORD": "First-pass-123"}
        with mock.patch.dict(os.environ, env):
            call_command("ensure_admin", create_only=True, stdout=open(os.devnull, "w"))
            boss = User.objects.get(username="boss")
            self.assertTrue(boss.is_superuser and boss.check_password("First-pass-123"))
            boss.set_password("Changed-in-panel-1")
            boss.save()
            call_command("ensure_admin", create_only=True, stdout=open(os.devnull, "w"))
            self.assertTrue(User.objects.get(username="boss").check_password("Changed-in-panel-1"))
            call_command("ensure_admin", stdout=open(os.devnull, "w"))  # the "forgot my password" reset
            self.assertTrue(User.objects.get(username="boss").check_password("First-pass-123"))

    def test_prepare_site_creates_admin_and_sample_exams_once(self):
        from exams.models import Exam

        env = {"ADMIN_USERNAME": "boss", "ADMIN_PASSWORD": "First-pass-123", "SEED_DEMO": "1"}
        with mock.patch.dict(os.environ, env):
            call_command("prepare_site", stdout=open(os.devnull, "w"))
            exams = Exam.objects.count()
            self.assertGreater(exams, 0)
            self.assertTrue(User.objects.get(username="boss").is_superuser)
            call_command("prepare_site", stdout=open(os.devnull, "w"))
            self.assertEqual(Exam.objects.count(), exams)
        with mock.patch.dict(os.environ, {}, clear=False):
            os.environ.pop("ADMIN_PASSWORD", None)
            err = StringIO()
            call_command("prepare_site", stdout=open(os.devnull, "w"), stderr=err)
            self.assertIn("ADMIN_PASSWORD is not set", err.getvalue())

    def test_prepare_site_sets_site_name_once(self):
        from portal.models import SiteSettings

        with mock.patch.dict(os.environ, {"SITE_NAME": "Student Cart Online", "SEED_DEMO": "0"}):
            call_command("prepare_site", stdout=open(os.devnull, "w"), stderr=open(os.devnull, "w"))
            self.assertEqual(SiteSettings.get().site_name, "Student Cart Online")
            site = SiteSettings.get()
            site.site_name = "Renamed in the admin"
            site.save()
            call_command("prepare_site", stdout=open(os.devnull, "w"), stderr=open(os.devnull, "w"))
            self.assertEqual(SiteSettings.get().site_name, "Renamed in the admin")

    def test_account_emails_use_site_name(self):
        from accounts.adapters import AccountAdapter
        from portal.models import SiteSettings

        site = SiteSettings.get()
        site.site_name = "Student Cart Online"
        site.save()
        self.assertEqual(AccountAdapter().format_email_subject("Confirm"), "[Student Cart Online] Confirm")


class HostingFilesTests(TestCase):
    def requirement_lines(self, path):
        return [line.split("#")[0].strip() for line in path.read_text().splitlines()
                if line.split("#")[0].strip()]

    def test_both_requirements_files_match(self):
        self.assertEqual(self.requirement_lines(REPO / "requirements.txt"),
                         self.requirement_lines(PROJECT / "requirements.txt"))

    def test_vercel_config_points_at_the_entry_point(self):
        config = json.loads((REPO / "vercel.json").read_text())
        for build in config["builds"]:
            self.assertTrue((REPO / build["src"]).is_file())
        self.assertEqual(config["routes"][-1]["dest"], "api/index.py")

    def test_cpanel_entry_point_loads(self):
        code = "import passenger_wsgi; print(callable(passenger_wsgi.application))"
        env = {k: v for k, v in os.environ.items() if k != "DJANGO_SETTINGS_MODULE"}
        env["DJANGO_ENV_FILE"] = str(PROJECT / "no-such-env-file")
        out = subprocess.run([sys.executable, "-c", code], cwd=PROJECT, capture_output=True, text=True, env=env)
        self.assertEqual(out.stdout.strip(), "True", out.stderr)

    def test_start_scripts_and_examples_exist(self):
        for path in ["Dockerfile", "Procfile", "render.yaml", "deploy/docker-compose.yml", "deploy/.env.example",
                     "exam_portal/start.sh", "exam_portal/.env.example", "run_local.sh", "run_local.bat",
                     "DEPLOY.md", ".htaccess", "exam_portal/.htaccess"]:
            self.assertTrue((REPO / path).is_file(), path)
        self.assertIn("start.sh", (REPO / "Procfile").read_text())
        self.assertIn("prepare_site", (PROJECT / "start.sh").read_text())
        # Shared hosting: the web server must refuse the settings file and the database.
        for path in (REPO / ".htaccess", PROJECT / ".htaccess"):
            text = path.read_text()
            self.assertIn("Require all denied", text)
            self.assertIn(r"\.env", text)
            self.assertIn(r"\.sqlite3", text)
