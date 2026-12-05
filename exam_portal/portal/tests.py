from datetime import timedelta

from django.contrib.auth.models import User
from django.test import TestCase
from django.urls import reverse
from django.utils import timezone

from exams.models import Board

from .models import Notice, Notification, SiteSettings, notify


class MaintenanceTests(TestCase):
    def setUp(self):
        site = SiteSettings.get()
        site.maintenance_mode, site.maintenance_message = True, "Back at 6 pm."
        site.save()

    def test_students_see_maintenance_page(self):
        response = self.client.get(reverse("home"))
        self.assertEqual(response.status_code, 503)
        self.assertContains(response, "Back at 6 pm.", status_code=503)
        student = User.objects.create_user("stu", "s@example.com", "pw")
        self.client.force_login(student)
        self.assertEqual(self.client.get(reverse("dashboard")).status_code, 503)

    def test_sign_in_and_staff_still_work(self):
        self.assertEqual(self.client.get(reverse("login")).status_code, 200)
        staff = User.objects.create_user("teacher", "t@example.com", "pw", is_staff=True)
        self.client.force_login(staff)
        response = self.client.get(reverse("dashboard"))
        self.assertEqual(response.status_code, 200)
        self.assertContains(response, "maintenance")


class NoticeTests(TestCase):
    def test_notices_reach_the_right_board_and_class(self):
        cbse, tbse = Board.objects.get(code="cbse"), Board.objects.get(code="tbse")
        Notice.objects.create(title="For everyone", body="x")
        Notice.objects.create(title="TBSE class 10 only", body="x", board=tbse, class_level=10)
        Notice.objects.create(title="CBSE only", body="x", board=cbse)
        Notice.objects.create(title="Expired", body="x", ends_at=timezone.now() - timedelta(days=1))
        Notice.objects.create(title="Draft", body="x", is_published=False)
        student = User.objects.create_user("stu", "s@example.com", "pw")
        student.profile.board, student.profile.class_level = tbse, 10
        student.profile.save()
        self.client.force_login(student)
        page = self.client.get(reverse("dashboard"))
        for title in ("For everyone", "TBSE class 10 only"):
            self.assertContains(page, title)
        for title in ("CBSE only", "Expired", "Draft"):
            self.assertNotContains(page, title)
        self.client.logout()
        home = self.client.get(reverse("home"))
        self.assertContains(home, "For everyone")
        self.assertNotContains(home, "TBSE class 10 only")


class NotificationTests(TestCase):
    def setUp(self):
        self.user = User.objects.create_user("stu", "s@example.com", "pw")
        self.client.force_login(self.user)

    def test_bell_count_and_reading(self):
        notify([self.user], "Result out", "See your result", link="/results/")
        self.assertContains(self.client.get(reverse("dashboard")), "notif-badge")
        page = self.client.get(reverse("notifications"))
        self.assertContains(page, "Result out")
        self.assertFalse(Notification.objects.filter(is_read=False).exists())

    def test_open_follows_only_local_links(self):
        local = Notification.objects.create(user=self.user, title="a", link="/results/")
        evil = Notification.objects.create(user=self.user, title="b", link="https://evil.example/")
        self.assertRedirects(self.client.post(reverse("open_notification", args=[local.pk])), "/results/",
                             fetch_redirect_response=False)
        self.assertRedirects(self.client.post(reverse("open_notification", args=[evil.pk])),
                             reverse("notifications"))

    def test_cannot_open_someone_elses(self):
        other = User.objects.create_user("x", "x@example.com", "pw")
        item = Notification.objects.create(user=other, title="private")
        self.assertEqual(self.client.post(reverse("open_notification", args=[item.pk])).status_code, 404)


class ContactFormTests(TestCase):
    url = "/contact/"

    def post(self, **extra):
        data = {"name": "Sita", "email": "sita@example.com", "phone": "", "topic": "exam",
                "message": "I cannot start my exam.", "website": ""}
        data.update(extra)
        return self.client.post(self.url, data, follow=True)

    def test_page_shows_form(self):
        r = self.client.get(self.url)
        self.assertContains(r, "Send us a message")
        self.assertContains(r, 'name="message"')

    def test_message_saved_and_emailed(self):
        from django.core import mail

        from .models import ContactMessage

        site = SiteSettings.get()
        site.support_email = "help@example.com"
        site.save()
        r = self.post()
        self.assertContains(r, "Your message has been sent")
        msg = ContactMessage.objects.get()
        self.assertEqual((msg.name, msg.topic, msg.is_handled), ("Sita", "exam", False))
        self.assertEqual(len(mail.outbox), 1)
        self.assertEqual(mail.outbox[0].to, ["help@example.com"])
        self.assertEqual(mail.outbox[0].reply_to, ["sita@example.com"])
        self.assertIn("I cannot start my exam.", mail.outbox[0].body)

    def test_contact_email_setting_wins(self):
        from django.core import mail

        with self.settings(CONTACT_EMAIL="a@example.com, b@example.com"):
            self.post()
        self.assertEqual(mail.outbox[0].to, ["a@example.com", "b@example.com"])

    def test_saved_without_any_email_address(self):
        from django.core import mail

        from .models import ContactMessage

        with self.settings(CONTACT_EMAIL="", ADMIN_EMAIL=""):
            self.assertContains(self.post(), "Your message has been sent")
        self.assertEqual(ContactMessage.objects.count(), 1)
        self.assertEqual(len(mail.outbox), 0)

    def test_invalid_form_shows_errors(self):
        from .models import ContactMessage

        r = self.post(email="not-an-email", message="")
        self.assertContains(r, "invalid-feedback")
        self.assertEqual(ContactMessage.objects.count(), 0)

    def test_robots_ignored(self):
        from .models import ContactMessage

        self.assertContains(self.post(website="http://spam"), "Your message has been sent")
        self.assertEqual(ContactMessage.objects.count(), 0)

    def test_limit_per_hour(self):
        from .models import ContactMessage
        from .views import CONTACT_LIMIT_PER_HOUR

        for _ in range(CONTACT_LIMIT_PER_HOUR):
            self.post()
        r = self.post()
        self.assertContains(r, "several messages in the last hour")
        self.assertEqual(ContactMessage.objects.count(), CONTACT_LIMIT_PER_HOUR)

    def test_logged_in_student_linked(self):
        from .models import ContactMessage

        user = User.objects.create_user("stu", "stu@example.com", "pw-12345-long")
        self.client.force_login(user)
        self.assertContains(self.client.get(self.url), 'value="stu@example.com"')
        self.post()
        self.assertEqual(ContactMessage.objects.get().user, user)

    def test_admin_list_and_dashboard(self):
        from .models import ContactMessage

        ContactMessage.objects.create(name="A", email="a@example.com", message="Hello")
        admin = User.objects.create_superuser("boss", "boss@example.com", "pw-12345-long")
        self.client.force_login(admin)
        from accounts.tests import set_auth_records

        set_auth_records(self.client, admin, "pw-12345-long")
        r = self.client.get(reverse("admin:portal_contactmessage_changelist"))
        self.assertContains(r, "a@example.com")
        self.assertContains(self.client.get(reverse("admin:index")), "1 contact message(s) to answer")
        r = self.client.get(reverse("admin:portal_contactmessage_change", args=[ContactMessage.objects.get().pk]))
        self.assertContains(r, "mailto:a@example.com")


class HealthzCorsTests(TestCase):
    def test_website_may_ask_whether_portal_runs(self):
        r = self.client.get("/healthz/")
        self.assertEqual(r.json(), {"status": "ok"})
        self.assertEqual(r["Access-Control-Allow-Origin"], "*")


class SendmailBackendTests(TestCase):
    def test_pipes_message_to_sendmail(self):
        import os
        import stat
        import tempfile

        from django.core.mail import EmailMessage

        from .mail_backends import SendmailBackend

        with tempfile.TemporaryDirectory() as tmp:
            out = os.path.join(tmp, "out.eml")
            script = os.path.join(tmp, "sendmail")
            with open(script, "w") as f:
                f.write(f'#!/bin/sh\necho "$@" > "{out}.args"\ncat > "{out}"\n')
            os.chmod(script, stat.S_IRWXU)
            with self.settings(SENDMAIL_PATH=script):
                sent = SendmailBackend().send_messages([EmailMessage("Hi", "Body text", "from@example.com",
                                                                      ["to@example.com"])])
            self.assertEqual(sent, 1)
            with open(out) as f:
                self.assertIn("Subject: Hi", f.read())
            with open(out + ".args") as f:
                self.assertIn("to@example.com", f.read())

    def test_failure_raises(self):
        from django.core.mail import EmailMessage

        from .mail_backends import SendmailBackend

        with self.settings(SENDMAIL_PATH="/bin/false"):
            with self.assertRaises(OSError):
                SendmailBackend().send_messages([EmailMessage("Hi", "x", "f@example.com", ["t@example.com"])])
            self.assertEqual(SendmailBackend(fail_silently=True).send_messages(
                [EmailMessage("Hi", "x", "f@example.com", ["t@example.com"])]), 0)
