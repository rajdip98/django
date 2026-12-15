import os
from datetime import timedelta
from unittest import mock

from django.contrib.auth.models import User
from django.core.management import call_command
from django.core.management.base import CommandError
from django.test import TestCase
from django.urls import reverse
from django.utils import timezone

from accounts.tests import set_auth_records
from exams.models import Board, Exam
from exams.tests import make_exam
from results.models import Attempt

from .models import Notification, SiteSettings


class AdminFeatureTests(TestCase):
    def setUp(self):
        self.boss = User.objects.create_superuser("boss", "boss@example.com", "pw")
        self.client.force_login(self.boss)
        set_auth_records(self.client, self.boss, "password")

    def test_dashboard(self):
        site = SiteSettings.get()
        site.maintenance_mode, site.site_name = True, "Tripura Exams"
        site.save()
        page = self.client.get(reverse("admin:index"))
        for text in ("Students", "Live exams", "Maintenance mode is ON", "Add exam", "UPI QR code",
                     "Notify students", "Tripura Exams admin"):
            self.assertContains(page, text)

    def test_site_name_and_contacts_on_the_site(self):
        site = SiteSettings.get()
        site.site_name, site.support_phone, site.support_email = "Tripura Exams", "+91 98765 43210", "help@example.com"
        site.save()
        self.client.logout()
        home = self.client.get(reverse("home"))
        self.assertContains(home, "Tripura Exams")
        self.assertContains(home, 'href="tel:+919876543210"')
        self.assertContains(home, "help@example.com")

    def test_broadcast_notification(self):
        tbse = Board.objects.get(code="tbse")
        a = User.objects.create_user("a", "a@example.com", "pw")
        a.profile.board = tbse
        a.profile.save()
        User.objects.create_user("b", "b@example.com", "pw")
        self.client.post(reverse("admin:portal_notification_broadcast"),
                         {"title": "Exam tomorrow", "body": "10 am", "link": "/dashboard/", "board": tbse.pk})
        self.assertEqual(list(Notification.objects.values_list("user__username", flat=True)), ["a"])
        response = self.client.post(reverse("admin:portal_notification_broadcast"),
                                    {"title": "x", "link": "https://evil.example/"})
        self.assertContains(response, "Use a page on this site")

    def test_user_actions_and_export(self):
        stu = User.objects.create_user("stu", "s@example.com", "pw", first_name="রাহুল")
        url = reverse("admin:auth_user_changelist")
        self.client.post(url, {"action": "deactivate", "_selected_action": [stu.pk, self.boss.pk]})
        stu.refresh_from_db()
        self.boss.refresh_from_db()
        self.assertFalse(stu.is_active)
        self.assertTrue(self.boss.is_active)  # never yourself
        csv = self.client.post(url, {"action": "export_students", "_selected_action": [stu.pk]})
        text = csv.content.decode("utf-8-sig")
        self.assertIn("রাহুল", text)
        self.assertNotIn("pbkdf2", text)  # password hashes are never exported

    def test_csv_cells_cannot_run_formulas(self):
        stu = User.objects.create_user("stu", "s@example.com", "pw", first_name="=HYPERLINK(1)")
        csv = self.client.post(reverse("admin:auth_user_changelist"),
                               {"action": "export_students", "_selected_action": [stu.pk]})
        self.assertIn("'=HYPERLINK(1)", csv.content.decode("utf-8-sig"))

    def test_exam_actions(self):
        exam, _ = make_exam(title="Physics", is_active=False)
        empty = Exam.objects.create(title="Empty", subject=exam.subject, duration=5, is_active=False)
        url = reverse("admin:exams_exam_changelist")
        self.client.post(url, {"action": "publish", "_selected_action": [exam.pk, empty.pk]})
        exam.refresh_from_db()
        empty.refresh_from_db()
        self.assertTrue(exam.is_active)
        self.assertFalse(empty.is_active)
        self.client.post(url, {"action": "duplicate", "_selected_action": [exam.pk]})
        copy = Exam.objects.get(title="Physics (copy)")
        self.assertFalse(copy.is_active)
        self.assertEqual(copy.questions.count(), 3)
        self.assertEqual(sum(q.choices.count() for q in copy.questions.all()), 6)
        self.client.post(url, {"action": "close", "_selected_action": [exam.pk]})
        exam.refresh_from_db()
        self.assertFalse(exam.is_active)
        csv = self.client.post(url, {"action": "download_results", "_selected_action": [exam.pk]})
        self.assertIn("Student,Name,Email,Exam", csv.content.decode("utf-8-sig"))


class EnsureAdminTests(TestCase):
    def test_creates_and_updates_the_super_admin(self):
        with mock.patch.dict(os.environ, {"ADMIN_USERNAME": "rajdip", "ADMIN_PASSWORD": "first-pass-1"}):
            call_command("ensure_admin", stdout=open(os.devnull, "w"))
        user = User.objects.get(username="rajdip")
        self.assertTrue(user.is_superuser and user.is_staff and user.check_password("first-pass-1"))
        with mock.patch.dict(os.environ, {"ADMIN_USERNAME": "rajdip", "ADMIN_PASSWORD": "second-pass-2"}):
            call_command("ensure_admin", stdout=open(os.devnull, "w"))
        user.refresh_from_db()
        self.assertTrue(user.check_password("second-pass-2"))
        self.assertEqual(User.objects.filter(username="rajdip").count(), 1)

    def test_needs_a_password(self):
        with mock.patch.dict(os.environ, {"ADMIN_PASSWORD": ""}):
            with self.assertRaises(CommandError):
                call_command("ensure_admin")


class ResultPageTests(TestCase):
    def test_in_progress_attempt_goes_back_to_the_exam_or_is_finished(self):
        student = User.objects.create_user("stu", "s@example.com", "pw")
        self.client.force_login(student)
        exam, _ = make_exam(duration=10)
        self.client.post(reverse("start_exam", args=[exam.pk]))
        attempt = Attempt.objects.get()
        self.assertRedirects(self.client.get(reverse("result_detail", args=[attempt.pk])),
                             reverse("take_exam", args=[attempt.pk]))
        Attempt.objects.filter(pk=attempt.pk).update(started_at=timezone.now() - timedelta(hours=1))
        self.assertEqual(self.client.get(reverse("result_detail", args=[attempt.pk])).status_code, 200)
        attempt.refresh_from_db()
        self.assertEqual(attempt.status, Attempt.Status.EXPIRED)
