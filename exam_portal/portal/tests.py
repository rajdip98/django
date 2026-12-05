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
