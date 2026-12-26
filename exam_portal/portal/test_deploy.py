import json
import os
import shutil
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


class CpanelPackageTests(TestCase):
    """deploy/make_cpanel_package.py: the zip extracted in the cPanel home folder."""

    def module(self):
        import importlib.util

        root = Path(__file__).resolve().parents[2]
        spec = importlib.util.spec_from_file_location("make_cpanel_package", root / "deploy/make_cpanel_package.py")
        module = importlib.util.module_from_spec(spec)
        spec.loader.exec_module(module)
        return module

    def build(self, website=False, **kwargs):
        import tempfile
        import zipfile

        tmp = tempfile.mkdtemp()
        if website:
            out = self.module().build_website("studentcartonline.in", Path(tmp) / "site.zip", "Adm'in-pw-1",
                                              contact_email="owner@example.com")
        else:
            out = self.module().build("https://studentcartonline.in/", Path(tmp) / "pkg.zip", "admin", "Adm'in-pw-1",
                                      contact_email="owner@example.com", **kwargs)
        with zipfile.ZipFile(out) as z:
            return {name: z.read(name).decode("utf-8", "replace") for name in z.namelist()}

    def test_website_and_portal(self):
        files = self.build()
        self.assertIn("public_html/index.html", files)
        self.assertIn("public_html/contact.php", files)
        self.assertIn("public_html/.htaccess", files)
        self.assertNotIn("public_html/UPLOAD-INSTRUCTIONS.txt", files)
        self.assertIn("exam_portal_app/passenger_wsgi.py", files)
        self.assertIn("exam_portal_app/manage.py", files)
        self.assertFalse([n for n in files if "__pycache__" in n or n.endswith(("db.sqlite3", "stderr.log"))])
        self.check_teacher_module(files, "public_html/")
        self.assertIn("TEACHER ENTERPRISE", files["CPANEL-SETUP.txt"])
        env = files["exam_portal_app/.env"]
        self.assertIn("ALLOWED_HOSTS=exam.studentcartonline.in,studentcartonline.in,www.studentcartonline.in", env)
        self.assertIn("SITE_URL=https://exam.studentcartonline.in", env)
        self.assertIn("ADMIN_PASSWORD=Adm'in-pw-1", env)
        self.assertIn("EMAIL_USE_SENDMAIL=1", env)
        self.assertIn("CONTACT_EMAIL=owner@example.com", env)
        self.assertIn("SITE_NAME=Student Cart Online", env)
        self.assertRegex(env, r"(?m)^DATABASE_NAME=$")  # SQLite until the PostgreSQL names are filled in
        self.assertRegex(env, r"(?m)^DATABASE_PASSWORD=\S{20,}$")
        reqs = files["exam_portal_app/requirements.txt"]
        self.assertIn("psycopg[binary]", reqs)
        self.assertNotIn("gunicorn", reqs)
        php = files["public_html/contact-settings.php"]
        self.assertIn("'owner@example.com'", php)
        self.assertNotIn("Adm", php)  # only a fingerprint of the password
        self.assertIn("password_sha256", php)
        setup = files["CPANEL-SETUP.txt"]
        self.assertIn("https://exam.studentcartonline.in/accounts/google/login/callback/", setup)
        self.assertIn("PostgreSQL Databases", setup)
        self.assertIn("https://studentcartonline.in/admin.html", setup)
        # The setup text holds no password: it was once found readable on a live website.
        db_password = env.split("DATABASE_PASSWORD=", 1)[1].split()[0]
        self.assertNotIn(db_password, setup)
        self.assertNotIn("Adm'in-pw-1", setup)

    def check_teacher_module(self, files, top):
        """The Teacher Enterprise Module rides along inside the website, with its website settings and no keys."""
        m = top + "teacher_enterprise_module/"
        for name in ("index.php", "admin/index.php", "teacher/index.php", "student/index.php", "api/admin-api.php",
                     "includes/installer.php", "database/teacher_module_schema.sql", "config/website-config.php", ".htaccess"):
            self.assertIn(m + name, files)
        self.assertIn(top + "teacher-module-bridge.php", files)
        self.assertIn(top + "admin-tm.php", files)
        self.assertIn("website-config.php", files[m + "config/config.php"])
        self.assertIn("website-database.php", files[m + "config/database.php"])
        self.assertFalse([n for n in files if n.startswith((m + "tests/", m + "database/demo_data.sql"))], "no tests or demo accounts")
        self.assertNotRegex(files[m + "config/config.php"] + files[m + "config/database.php"], r"app_key'\s*=>\s*'[0-9a-f]{20}")

    def test_website_zip_for_public_html(self):
        files = self.build(website=True)
        for name in ("index.html", "contact.html", "admin.html", "admin.php", "admin-tools.php", "contact.php",
                     "register.php", ".htaccess", "assets/site.js", "assets/style.css", "contact-settings.php"):
            self.assertIn(name, files)
        self.assertFalse([n for n in files if n.startswith(("public_html/", "exam_portal")) or "/" in n.strip("/")
                          and not n.startswith(("assets/", "teacher_enterprise_module/"))], "everything at the top of the zip, website only")
        self.check_teacher_module(files, "")
        self.assertNotIn("UPLOAD-INSTRUCTIONS.txt", files)
        self.assertNotIn("CPANEL-SETUP.txt", files)
        self.assertFalse([n for n, text in files.items() if n.endswith(".html") and "{%" in text])
        php = files["contact-settings.php"]
        self.assertIn("'owner@example.com'", php)
        self.assertIn("password_sha256", php)
        self.assertNotIn("Adm", php)

    def test_database_names_from_environment(self):
        files = self.build(database={"name": "cp_student2_exam_portal", "user": "cp_exam", "password": "pw#1"})
        env = files["exam_portal_app/.env"]
        self.assertIn("DATABASE_NAME=cp_student2_exam_portal", env)
        self.assertIn("DATABASE_USER=cp_exam", env)
        self.assertIn("DATABASE_PASSWORD=pw#1", env)

    def test_website_database_from_environment(self):
        files = self.build(site_db={"name": "cp_student2_exam_portal", "user": "cp_web", "password": "p'w#1"})
        php = files["public_html/contact-settings.php"]
        for line in ('"db_driver" => "mysql"', '"db_name" => \'cp_student2_exam_portal\'', '"db_user" => \'cp_web\'',
                     '"db_password" => \'p\\\'w#1\''):
            self.assertIn(line, php)
        self.assertIn("database/student2_exam_portal.mysql.sql", files)
        self.assertIn("public_html/site-db.php", files)
        self.assertIn("student2_exam_portal", files["CPANEL-SETUP.txt"])
        self.assertNotIn("db_name", self.build()["public_html/contact-settings.php"])  # a database file until then

    def test_super_admin_from_environment(self):
        """SUPER_ADMIN_PASSWORD and SUPER_ADMIN_EMAIL go into contact-settings.php as a fingerprint, never as text."""
        import hashlib
        import re as re_
        from unittest import mock
        with mock.patch.dict(os.environ, {"SUPER_ADMIN_PASSWORD": "Super-test-pass-9", "SUPER_ADMIN_EMAIL": "boss@example.com"}):
            php = self.build()["public_html/contact-settings.php"]
        self.assertNotIn("Super-test-pass-9", php)
        self.assertIn("\"super_email\" => 'boss@example.com'", php)
        salt = re_.search(r'"super_salt" => \'([0-9a-f]+)\'', php).group(1)
        self.assertIn(hashlib.sha256((salt + "Super-test-pass-9").encode()).hexdigest(), php)
        with mock.patch.dict(os.environ, {"SUPER_ADMIN_PASSWORD": "", "SUPER_ADMIN_EMAIL": ""}):
            self.assertNotIn("super_", self.build()["public_html/contact-settings.php"])   # set up later in the admin

    def test_env_file_is_read_by_settings(self):
        """The .env written by the package parses as the settings expect (quotes, #, spaces)."""
        import tempfile

        files = self.build(database={"name": "db", "user": "u", "password": "p@ss:w/rd#1"})
        with tempfile.NamedTemporaryFile("w", suffix=".env", delete=False) as f:
            f.write(files["exam_portal_app/.env"])
        code = ("import os; from exam_portal.settings import DATABASES as D, DEFAULT_FROM_EMAIL as F, EMAIL_BACKEND as B;"
                "print(D['default']['PASSWORD'], '|', F, '|', B)")
        env = {k: v for k, v in os.environ.items() if not k.startswith(("DATABASE", "EMAIL", "DEFAULT_FROM"))}
        env["DJANGO_ENV_FILE"] = f.name
        out = subprocess.run([sys.executable, "-c", code], cwd=Path(__file__).resolve().parents[1], env=env,
                             capture_output=True, text=True, check=True).stdout.strip()
        self.assertEqual(out, "p@ss:w/rd#1 | Student Cart Online <noreply@studentcartonline.in> | "
                              "portal.mail_backends.SendmailBackend")


class UnzipInstallerTests(TestCase):
    """deploy/unzip-site.php: checks the zip, extracts it, then deletes the zip and itself."""

    def test_installer_guards(self):
        code = (Path(__file__).resolve().parents[2] / "deploy" / "unzip-site.php").read_text(encoding="utf-8")
        for needle in ("ZipArchive::CHECKCONS", "USABLE_SECONDS = 2 * 3600", "@unlink($zipPath);", "@unlink($self);",
                       "'index.html', 'admin.php', 'site-db.php', 'assets/site.js', '.htaccess'", "!== 'POST'"):
            self.assertIn(needle, code)

    def test_another_programs_files_in_assets_are_moved_out(self):
        """An app unpacked into public_html/assets brings its own .htaccess and index.html, which answer for the
        style sheet and scripts. The installer names them, moves them to the private folder and keeps the rest."""
        import tempfile
        import zipfile
        if subprocess.run(["php", "-r", "exit(class_exists('ZipArchive') ? 0 : 1);"]).returncode:
            self.skipTest("PHP has no ZipArchive")
        installer = Path(__file__).resolve().parents[2] / "deploy" / "unzip-site.php"
        with tempfile.TemporaryDirectory() as tmp:
            home = Path(tmp)
            pub = home / "public_html"
            (pub / "assets" / "assets").mkdir(parents=True)
            (pub / "assets" / "pdfjs").mkdir()
            foreign = {"assets/.htaccess": "RewriteEngine On\nRewriteRule . index.html [L]\n",
                       "assets/index.html": "<title>FLOOD AI</title>", "assets/manifest.webmanifest": "{}",
                       "assets/assets/index-CPJO_c-S.js": "app()", "assets/pdfjs/extra.js": "x"}
            for name, text in foreign.items():
                (pub / name).write_text(text, encoding="utf-8")
            (pub / "assets" / "style.css").write_text("old style", encoding="utf-8")
            (pub / "my-other-page.html").write_text("mine", encoding="utf-8")       # the owner's own file: stays
            with zipfile.ZipFile(pub / "website_public_html.zip", "w") as z:
                for name in ("index.html", "admin.php", "site-db.php", ".htaccess", "assets/site.js", "assets/style.css",
                             "assets/pdfjs/pdf.min.js"):
                    z.writestr(name, "new " + name)
            shutil.copy(installer, pub / "unzip-site.php")
            run = lambda method: subprocess.run(
                ["php", "-r", f"$_SERVER['REQUEST_METHOD'] = '{method}'; $_SERVER['HTTP_HOST'] = 'example.test'; "
                              "$_SERVER['SCRIPT_NAME'] = '/unzip-site.php'; include 'unzip-site.php';"],
                cwd=pub, capture_output=True, text=True, timeout=60)
            ready = run("GET")
            self.assertEqual(ready.returncode, 0, ready.stderr)
            self.assertIn("Files of another program are in the website", ready.stdout)
            for name in ("assets/.htaccess", "assets/assets", "assets/index.html", "assets/manifest.webmanifest", "assets/pdfjs/extra.js"):
                self.assertIn("<code>" + name + "</code>", ready.stdout)        # a foreign folder is named as one
            for name in foreign:
                self.assertTrue((pub / name).exists(), name)                     # nothing moves before Install
            done = run("POST")
            self.assertEqual(done.returncode, 0, done.stderr)
            self.assertEqual(done.stderr, "")
            self.assertIn("The website is installed", done.stdout)
            self.assertIn("5 file(s) of another program were moved out", done.stdout)
            self.assertIn("assets-check", done.stdout)                         # the browser checks the style sheet arrives
            moved = list((home / "contact-messages" / "removed-from-website").iterdir())
            self.assertEqual(len(moved), 1)
            for name, text in foreign.items():
                self.assertFalse((pub / name).exists(), name)
                self.assertEqual((moved[0] / name).read_text(encoding="utf-8"), text)   # kept, not deleted
            self.assertFalse((pub / "assets" / "assets").exists())
            self.assertEqual((pub / "assets" / "style.css").read_text(encoding="utf-8"), "new assets/style.css")
            self.assertEqual((pub / "assets" / "pdfjs" / "pdf.min.js").read_text(encoding="utf-8"), "new assets/pdfjs/pdf.min.js")
            self.assertEqual((pub / "my-other-page.html").read_text(encoding="utf-8"), "mine")
            self.assertTrue((home / "contact-messages" / ".htaccess").exists())
            self.assertFalse((pub / "unzip-site.php").exists())
            self.assertFalse((pub / "website_public_html.zip").exists())
