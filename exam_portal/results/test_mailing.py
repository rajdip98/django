"""Emailing marksheets to students and their parents."""
from datetime import timedelta
from io import StringIO
from unittest import mock

from django.contrib.auth.models import User
from django.core import mail
from django.core.mail.backends.base import BaseEmailBackend
from django.core.management import call_command
from django.test import TestCase, override_settings
from django.urls import reverse
from django.utils import timezone

from accounts.tests import set_auth_records
from exams.tests import make_exam
from portal.models import SiteSettings

from . import mailing
from . import marksheet as ms
from .models import Marksheet
from .test_marksheet import FakeAI, finished

Status = Marksheet.EmailStatus
SYNC = dict(MARKSHEET_AI_RUN_IN_BACKGROUND=False, MARKSHEET_EMAIL_RUN_IN_BACKGROUND=False)


class BrokenBackend(BaseEmailBackend):
    def send_messages(self, messages):
        raise ConnectionRefusedError("Connection refused by smtp.example.com")


@override_settings(MARKSHEET_AI_ENABLED=False, **SYNC)
class AutoEmailTests(TestCase):
    def setUp(self):
        self.stu = User.objects.create_user("rina", "rina@example.com", "pw", first_name="Rina", last_name="Das")
        self.stu.profile.guardian_email = "parent@example.com"
        self.stu.profile.save()
        self.exam, _ = make_exam(title="Motion")
        finished(self.stu, self.exam, "3", 4)
        site = SiteSettings.get()
        site.site_name = "Student Cart Online"
        site.site_url = "https://exam.example.in"
        site.support_email = "help@example.in"
        site.save()

    def make(self, **kwargs):
        with self.captureOnCommitCallbacks(execute=True):
            sheet = ms.create_marksheet(self.stu, **kwargs)
        sheet.refresh_from_db()
        return sheet

    def test_emailed_when_ready_with_parent_copy(self):
        sheet = self.make()
        self.assertEqual(len(mail.outbox), 1)
        msg = mail.outbox[0]
        self.assertEqual(msg.to, ["rina@example.com"])
        self.assertEqual(msg.cc, ["parent@example.com"])
        self.assertEqual(msg.reply_to, ["help@example.in"])
        self.assertIn(sheet.title, msg.subject)
        self.assertIn("Student Cart Online", msg.subject)
        html = msg.alternatives[0][0]
        for text in (self.exam.subject.name, "75.00", sheet.grade, sheet.serial, "Rina Das",
                     f"https://exam.example.in/results/marksheets/{sheet.pk}/",
                     f"https://exam.example.in/results/marksheets/verify/{sheet.verify_code}/"):
            self.assertIn(text, html)
            self.assertIn(text, msg.body)
        self.assertIn("Dear Rina", msg.body)
        self.assertEqual(sheet.email_status, Status.SENT)
        self.assertEqual(sheet.emailed_to, "rina@example.com, parent@example.com")
        self.assertIsNotNone(sheet.emailed_at)

    def test_sent_only_once(self):
        sheet = self.make()
        mailing.auto_send(sheet.pk)
        with self.captureOnCommitCallbacks(execute=True):
            mailing.queue_auto_send([sheet.pk])
        self.assertEqual(len(mail.outbox), 1)

    def test_waits_for_the_ai_remark(self):
        with override_settings(MARKSHEET_AI_ENABLED=True), \
                mock.patch.object(ms, "start_remark_in_background"):
            sheet = self.make()  # remark still being written
        self.assertEqual(sheet.remark_status, Marksheet.RemarkStatus.PENDING)
        self.assertEqual(len(mail.outbox), 0)
        ai = FakeAI(reply={"remark": "Rina did very well in Motion.", "subjects": []})
        ms.write_remark(sheet.pk, client=ai)
        self.assertEqual(len(mail.outbox), 1)
        self.assertIn("Rina did very well in Motion.", mail.outbox[0].body)
        self.assertEqual(Marksheet.objects.get(pk=sheet.pk).email_status, Status.SENT)

    def test_sent_with_automatic_remark_when_ai_fails(self):
        with override_settings(MARKSHEET_AI_ENABLED=True), \
                mock.patch.object(ms, "start_remark_in_background"):
            sheet = self.make()
        from questionbank.ai import GenerationError

        ms.write_remark(sheet.pk, client=FakeAI(error=GenerationError("The AI could not write the remark.")))
        self.assertEqual(len(mail.outbox), 1)
        self.assertIn("Rina scored", mail.outbox[0].body)

    def test_hidden_marksheet_waits_until_published(self):
        sheet = self.make(published=False)
        self.assertEqual(len(mail.outbox), 0)
        self.assertEqual(sheet.email_status, Status.WAITING)
        admin = User.objects.create_superuser("boss", "boss@example.com", "pw")
        self.client.force_login(admin)
        set_auth_records(self.client, admin, "password")
        with self.captureOnCommitCallbacks(execute=True):
            self.client.post(reverse("admin:results_marksheet_changelist"),
                             {"action": "publish", "_selected_action": [sheet.pk]})
        self.assertEqual(len(mail.outbox), 1)

    def test_switched_off_in_site_settings(self):
        site = SiteSettings.get()
        site.email_marksheets = False
        site.save()
        sheet = self.make()
        self.assertEqual(len(mail.outbox), 0)
        self.assertEqual(sheet.email_status, Status.WAITING)

    def test_no_parent_copy_when_switched_off(self):
        site = SiteSettings.get()
        site.email_marksheets_to_guardian = False
        site.save()
        self.make()
        self.assertEqual(mail.outbox[0].cc, [])

    def test_email_false_leaves_it_for_later(self):
        sheet = self.make(email=False)
        self.assertEqual(sheet.email_status, Status.MANUAL)
        self.assertEqual(len(mail.outbox), 0)
        mailing.send_marksheet(sheet.pk)
        self.assertEqual(len(mail.outbox), 1)

    def test_no_email_address(self):
        self.stu.email = ""
        self.stu.save()
        self.stu.profile.guardian_email = ""
        self.stu.profile.save()
        sheet = self.make()
        self.assertEqual(sheet.email_status, Status.NO_ADDRESS)
        self.assertEqual(len(mail.outbox), 0)

    def test_parent_only(self):
        self.stu.email = ""
        self.stu.save()
        self.make()
        self.assertEqual(mail.outbox[0].to, [])
        self.assertEqual(mail.outbox[0].cc, ["parent@example.com"])

    @override_settings(EMAIL_BACKEND="results.test_mailing.BrokenBackend")
    def test_mail_server_failure_is_recorded(self):
        with self.assertLogs("results.mailing", "WARNING"):
            sheet = self.make()
        self.assertEqual(sheet.email_status, Status.FAILED)
        self.assertIn("Connection refused", sheet.email_error)

    def test_stuck_send_can_be_retried(self):
        sheet = self.make(email=False)
        Marksheet.objects.filter(pk=sheet.pk).update(email_status=Status.SENDING, emailed_at=timezone.now())
        self.assertEqual(mailing.send_marksheet(sheet.pk).email_status, Status.SENDING)  # someone is sending
        Marksheet.objects.filter(pk=sheet.pk).update(emailed_at=timezone.now() - timedelta(minutes=30))
        self.assertEqual(mailing.send_marksheet(sheet.pk).email_status, Status.SENT)
        self.assertEqual(len(mail.outbox), 1)

    def test_bengali_remark(self):
        sheet = self.make(email=False)
        Marksheet.objects.filter(pk=sheet.pk).update(remark="রিনা খুব ভালো করেছে।")
        mailing.send_marksheet(sheet.pk)
        self.assertIn("রিনা খুব ভালো করেছে।", mail.outbox[0].alternatives[0][0])

    def test_remark_is_escaped_in_html(self):
        sheet = self.make(email=False)
        Marksheet.objects.filter(pk=sheet.pk).update(remark="<script>alert(1)</script>")
        mailing.send_marksheet(sheet.pk)
        self.assertNotIn("<script>", mail.outbox[0].alternatives[0][0])


class SiteUrlTests(TestCase):
    def test_order(self):
        site = SiteSettings.get()
        with override_settings(SITE_URL="", PLATFORM_HOSTS=[], ALLOWED_HOSTS=["localhost", "exam.example.in"]):
            self.assertEqual(mailing.site_url(site), "https://exam.example.in/")
        with override_settings(SITE_URL="", PLATFORM_HOSTS=["portal.onrender.com"], ALLOWED_HOSTS=["x.in"]):
            self.assertEqual(mailing.site_url(site), "https://portal.onrender.com/")
        with override_settings(SITE_URL="https://env.example.in", ALLOWED_HOSTS=["x.in"]):
            self.assertEqual(mailing.site_url(site), "https://env.example.in/")
        site.site_url = "https://set.example.in/"
        self.assertEqual(mailing.site_url(site), "https://set.example.in/")
        site.site_url = ""
        with override_settings(SITE_URL="", PLATFORM_HOSTS=[], ALLOWED_HOSTS=["localhost", ".vercel.app"]):
            self.assertEqual(mailing.site_url(site), "http://localhost:8000/")

    def test_configured(self):
        with override_settings(EMAIL_BACKEND="django.core.mail.backends.console.EmailBackend"):
            self.assertFalse(mailing.email_configured())
        with override_settings(EMAIL_BACKEND="django.core.mail.backends.smtp.EmailBackend"):
            self.assertTrue(mailing.email_configured())


@override_settings(MARKSHEET_AI_ENABLED=False, **SYNC)
class EmailButtonTests(TestCase):
    def setUp(self):
        self.stu = User.objects.create_user("rina", "rina@example.com", "pw")
        exam, _ = make_exam()
        finished(self.stu, exam, "3", 4)
        self.sheet = ms.create_marksheet(self.stu, email=False)
        self.url = reverse("marksheet_email", args=[self.sheet.pk])

    def post(self):
        with self.captureOnCommitCallbacks(execute=True):
            return self.client.post(self.url, follow=True)

    def test_student_emails_own_marksheet(self):
        self.client.force_login(self.stu)
        detail = self.client.get(reverse("marksheet_detail", args=[self.sheet.pk]))
        self.assertContains(detail, "Email me this marksheet")
        response = self.post()
        self.assertContains(response, "Sending the marksheet to rina@example.com")
        self.assertEqual(len(mail.outbox), 1)
        self.assertIn(f"http://testserver/results/marksheets/{self.sheet.pk}/", mail.outbox[0].body)
        self.assertContains(self.client.get(reverse("marksheet_detail", args=[self.sheet.pk])), "Emailed to rina@")
        again = self.post()  # within 10 minutes
        self.assertContains(again, "emailed a few minutes ago")
        self.assertEqual(len(mail.outbox), 1)

    def test_get_not_allowed_and_others_refused(self):
        self.client.force_login(self.stu)
        self.assertEqual(self.client.get(self.url).status_code, 405)
        other = User.objects.create_user("other", "o@example.com", "pw")
        self.client.force_login(other)
        self.assertEqual(self.client.post(self.url).status_code, 404)
        self.assertEqual(len(mail.outbox), 0)

    def test_hidden_marksheet(self):
        Marksheet.objects.filter(pk=self.sheet.pk).update(is_published=False)
        self.client.force_login(self.stu)
        self.assertEqual(self.client.post(self.url).status_code, 404)

    def test_no_address(self):
        self.stu.email = ""
        self.stu.save()
        self.client.force_login(self.stu)
        self.assertContains(self.post(), "no email address")
        self.assertEqual(len(mail.outbox), 0)

    def test_staff_can_send_again_and_again(self):
        admin = User.objects.create_superuser("boss", "boss@example.com", "pw")
        self.client.force_login(admin)
        set_auth_records(self.client, admin, "password")
        self.assertContains(self.client.get(reverse("marksheet_detail", args=[self.sheet.pk])), "Email to student")
        self.post()
        self.post()
        self.assertEqual(len(mail.outbox), 2)


@override_settings(MARKSHEET_AI_ENABLED=False, **SYNC)
class AdminEmailTests(TestCase):
    def setUp(self):
        self.admin = User.objects.create_superuser("boss", "boss@example.com", "pw")
        self.client.force_login(self.admin)
        set_auth_records(self.client, self.admin, "password")
        self.stu = User.objects.create_user("rina", "rina@example.com", "pw")
        exam, _ = make_exam()
        finished(self.stu, exam, "3", 4)

    def test_send_action_and_column(self):
        sheet = ms.create_marksheet(self.stu, email=False)
        hidden = ms.create_marksheet(self.stu, email=False, published=False)
        with self.captureOnCommitCallbacks(execute=True):
            response = self.client.post(reverse("admin:results_marksheet_changelist"),
                                        {"action": "send_email", "_selected_action": [sheet.pk, hidden.pk]},
                                        follow=True)
        self.assertContains(response, "Sending 1 marksheet(s) by email")
        self.assertContains(response, "1 hidden marksheet(s) not sent")
        self.assertEqual(len(mail.outbox), 1)
        page = self.client.get(reverse("admin:results_marksheet_changelist"))
        self.assertContains(page, "Emailed")
        self.assertContains(page, "Not sent automatically")

    @override_settings(EMAIL_BACKEND="django.core.mail.backends.console.EmailBackend")
    def test_warns_when_email_not_set_up(self):
        page = self.client.get(reverse("admin:results_marksheet_changelist"))
        self.assertContains(page, "Email is not set up on this server")
        self.assertContains(page, reverse("admin:portal_sitesettings_test_email"))

    def test_create_form_emails(self):
        page = self.client.get(reverse("admin:results_marksheet_create"))
        self.assertContains(page, "Email each marksheet to the student")
        with self.captureOnCommitCallbacks(execute=True):
            response = self.client.post(reverse("admin:results_marksheet_create"),
                                        {"usernames": "rina", "publish": "on", "email": "on"}, follow=True)
        self.assertContains(response, "emailed to its student as soon as it is ready")
        self.assertEqual(len(mail.outbox), 1)
        with self.captureOnCommitCallbacks(execute=True):
            self.client.post(reverse("admin:results_marksheet_create"), {"usernames": "rina", "publish": "on"})
        self.assertEqual(len(mail.outbox), 1)
        self.assertEqual(Marksheet.objects.order_by("-pk")[0].email_status, Status.MANUAL)

    def test_publishing_by_editing_sends(self):
        sheet = ms.create_marksheet(self.stu, published=False)
        url = reverse("admin:results_marksheet_change", args=[sheet.pk])
        with self.captureOnCommitCallbacks(execute=True):
            self.client.post(url, {"title": sheet.title, "is_published": "on", "language": "en",
                                   "remark": sheet.remark})
        self.assertEqual(len(mail.outbox), 1)

    def test_test_email_page(self):
        url = reverse("admin:portal_sitesettings_test_email")
        page = self.client.get(url)
        self.assertContains(page, "Send a test email")
        response = self.client.post(url, {"to": "me@example.com"}, follow=True)
        self.assertContains(response, "Test email sent to me@example.com")
        self.assertEqual(mail.outbox[0].to, ["me@example.com"])
        settings_page = self.client.get(reverse("admin:portal_sitesettings_change", args=[1]))
        self.assertContains(settings_page, "Email marksheets automatically")
        self.assertContains(settings_page, "../../test-email/")

    @override_settings(EMAIL_BACKEND="results.test_mailing.BrokenBackend")
    def test_test_email_shows_the_error(self):
        response = self.client.post(reverse("admin:portal_sitesettings_test_email"), {"to": "me@example.com"},
                                    follow=True)
        self.assertContains(response, "Connection refused")

    def test_test_email_page_super_admins_only(self):
        staff = User.objects.create_user("teacher", "t@example.com", "pw", is_staff=True)
        self.client.force_login(staff)
        set_auth_records(self.client, staff, "password")
        self.assertEqual(self.client.get(reverse("admin:portal_sitesettings_test_email")).status_code, 403)


@override_settings(MARKSHEET_AI_ENABLED=False, **SYNC)
class CommandTests(TestCase):
    def setUp(self):
        self.stu = User.objects.create_user("rina", "rina@example.com", "pw")
        exam, _ = make_exam()
        finished(self.stu, exam, "3", 4)

    def test_send_unsent(self):
        waiting = ms.create_marksheet(self.stu)  # not committed in a TestCase, so not sent yet
        manual = ms.create_marksheet(self.stu, email=False)
        out = StringIO()
        call_command("send_marksheet_emails", "--dry-run", stdout=out)
        self.assertIn("1 marksheet(s) would be sent", out.getvalue())
        call_command("send_marksheet_emails", stdout=StringIO())
        self.assertEqual(len(mail.outbox), 1)
        self.assertEqual(Marksheet.objects.get(pk=waiting.pk).email_status, Status.SENT)
        call_command("send_marksheet_emails", "--all-unsent", stdout=StringIO())
        self.assertEqual(len(mail.outbox), 2)
        self.assertEqual(Marksheet.objects.get(pk=manual.pk).email_status, Status.SENT)
        call_command("send_marksheet_emails", "--ids", str(manual.pk), stdout=StringIO())
        self.assertEqual(len(mail.outbox), 3)

    def test_create_marksheets_command_emails(self):
        with self.captureOnCommitCallbacks(execute=True):
            call_command("create_marksheets", "--no-ai", stdout=StringIO())
        self.assertEqual(len(mail.outbox), 1)
        with self.captureOnCommitCallbacks(execute=True):
            call_command("create_marksheets", "--no-ai", "--no-email", stdout=StringIO())
        self.assertEqual(len(mail.outbox), 1)


class GuardianEmailFormTests(TestCase):
    def test_profile_and_signup(self):
        from accounts.forms import ProfileForm, SignupDetailsForm

        self.assertIn("guardian_email", ProfileForm().fields)
        self.assertIn("guardian_email", SignupDetailsForm().fields)
        response = self.client.get(reverse("register"))
        self.assertContains(response, "Parent / guardian email (optional)")
