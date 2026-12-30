import csv
import io
import os
import re
import tempfile
from pathlib import Path
from unittest import mock

from django.contrib.auth.models import User
from django.core import mail
from django.core.management import call_command
from django.test import TestCase, override_settings
from django.urls import reverse

from accounts.tests import set_auth_records

from . import registrations

HEADER = registrations.COLUMNS


def csv_text(*rows):
    out = io.StringIO()
    writer = csv.writer(out)
    writer.writerow(HEADER)
    for row in rows:
        writer.writerow(row)
    return out.getvalue()


ROW_RINA = ["2026-12-05 10:00:00", "Rina", "Das", "Rina@Example.com", "+91 98765 43210", "school", "CBSE", "10",
            "Agartala School", "parent@example.com"]
ROW_AMIT = ["2026-12-05 10:05:00", "Amit", "Roy", "amit@example.com", "", "aspirant", "", "", "", "not-an-email"]


class ImportTests(TestCase):
    def setUp(self):
        self.tmp = tempfile.TemporaryDirectory()
        self.path = Path(self.tmp.name) / "registrations.csv"
        self.path.write_text(csv_text(ROW_RINA, ROW_AMIT, ["x", "No", "Email", "", "", "", "", "", "", ""]))
        self.addCleanup(self.tmp.cleanup)

    def test_accounts_created_with_profile_and_email(self):
        result = registrations.import_file(self.path)
        self.assertEqual((len(result.created), result.skipped, result.invalid, result.emailed), (2, 0, 1, 2))
        rina = User.objects.get(email="rina@example.com")
        self.assertEqual((rina.first_name, rina.last_name), ("Rina", "Das"))
        self.assertFalse(rina.has_usable_password())
        p = rina.profile
        self.assertEqual((p.learner_type, p.board.name, p.class_level, p.institution, p.guardian_email),
                         ("school", "CBSE", 10, "Agartala School", "parent@example.com"))
        amit = User.objects.get(email="amit@example.com")
        self.assertEqual((amit.profile.learner_type, amit.profile.board, amit.profile.guardian_email),
                         ("aspirant", None, ""))
        self.assertEqual(len(mail.outbox), 2)
        self.assertIn("set your password", mail.outbox[0].subject)
        self.assertEqual(mail.outbox[0].to, ["rina@example.com"])

    def test_second_import_skips_existing(self):
        registrations.import_file(self.path)
        mail.outbox.clear()
        result = registrations.import_file(self.path)
        self.assertEqual((len(result.created), result.skipped), (0, 2))
        self.assertEqual(len(mail.outbox), 0)
        self.assertEqual(registrations.pending_count(self.path), 0)

    def test_existing_account_not_touched(self):
        User.objects.create_user("rina1", "rina@example.com", "Own-pass-123")
        result = registrations.import_file(self.path)
        self.assertEqual(result.skipped, 1)
        self.assertTrue(User.objects.get(username="rina1").check_password("Own-pass-123"))

    def test_unique_usernames(self):
        User.objects.create_user("rina", "other@example.com", "x-Pass-123")
        registrations.import_file(self.path)
        self.assertEqual(User.objects.get(email="rina@example.com").username, "rina2")

    def test_link_sets_password_and_student_logs_in(self):
        registrations.import_file(self.path)
        link = re.search(r"https?://\S+/accounts/password/reset/key/\S+", mail.outbox[0].body).group(0)
        path = link.split("://", 1)[1].split("/", 1)[1]
        r = self.client.get("/" + path, follow=True)
        self.assertEqual(r.status_code, 200)
        form_url = r.redirect_chain[-1][0] if r.redirect_chain else "/" + path
        r = self.client.post(form_url, {"password1": "New-strong-pass-1", "password2": "New-strong-pass-1"})
        self.assertEqual(r.status_code, 302)
        self.assertTrue(User.objects.get(email="rina@example.com").check_password("New-strong-pass-1"))
        self.client.logout()
        r = self.client.post(reverse("account_login"), {"login": "rina@example.com", "password": "New-strong-pass-1"})
        self.assertEqual(r.status_code, 302)

    def test_no_file(self):
        self.assertIsNone(registrations.import_file(Path(self.tmp.name) / "missing.csv"))
        self.assertIsNone(registrations.pending_count(Path(self.tmp.name) / "missing.csv"))

    def test_command_and_prepare_site(self):
        out = io.StringIO()
        call_command("import_website_registrations", str(self.path), "--no-email", stdout=out)
        self.assertIn("2 account(s) created", out.getvalue())
        self.assertEqual(len(mail.outbox), 0)
        User.objects.filter(email__in=["rina@example.com", "amit@example.com"]).delete()
        with override_settings(WEBSITE_REGISTRATIONS_FILE=str(self.path)), \
                mock.patch.dict(os.environ, {"SEED_DEMO": "0", "ADMIN_PASSWORD": ""}):
            out = io.StringIO()
            call_command("prepare_site", stdout=out, stderr=io.StringIO())
        self.assertIn("2 account(s) created", out.getvalue())
        self.assertEqual(User.objects.filter(email="rina@example.com").count(), 1)

    def test_admin_page(self):
        admin = User.objects.create_superuser("boss", "boss@example.com", "pw-12345-long")
        self.client.force_login(admin)
        set_auth_records(self.client, admin, "pw-12345-long")
        url = reverse("admin:portal_import_registrations")
        with override_settings(WEBSITE_REGISTRATIONS_FILE=str(self.path)):
            self.assertContains(self.client.get(reverse("admin:index")), "2 student(s) registered on the website")
            r = self.client.get(url)
            self.assertContains(r, "<strong>2</strong> registration(s) without an account")
            r = self.client.post(url, {"source": "file"}, follow=True)
            self.assertContains(r, "2 account(s) created")
        upload = io.BytesIO(csv_text(["d", "New", "One", "new@example.com", "", "", "", "", "", ""]).encode())
        upload.name = "registrations.csv"
        r = self.client.post(url, {"source": "upload", "file": upload}, follow=True)
        self.assertContains(r, "1 account(s) created")

    def test_admin_page_needs_permission(self):
        staff = User.objects.create_user("staff", "staff@example.com", "pw-12345-long", is_staff=True)
        self.client.force_login(staff)
        set_auth_records(self.client, staff, "pw-12345-long")
        self.assertEqual(self.client.get(reverse("admin:portal_import_registrations")).status_code, 403)
