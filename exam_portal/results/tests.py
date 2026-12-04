from datetime import timedelta

from django.contrib.auth.models import User
from django.test import TestCase
from django.urls import reverse
from django.utils import timezone

from exams.tests import make_exam

from .models import Attempt
from .views import _leaderboard_rows


class ResultViewTests(TestCase):
    def setUp(self):
        self.exam, self.qs = make_exam()
        self.alice = User.objects.create_user("alice", "a@example.com", "pw", first_name="Alice")
        self.bob = User.objects.create_user("bob", "b@example.com", "pw", first_name="Bob")

    def finish(self, user, correct_indexes, minutes_taken=5):
        attempt = Attempt.objects.create(
            student=user, exam=self.exam, started_at=timezone.now() - timedelta(minutes=minutes_taken))
        selected = {}
        for i, (q, right, wrong) in enumerate(self.qs):
            selected[q.id] = right.id if i in correct_indexes else wrong.id
        return attempt.finalize(selected)

    def test_result_page_and_certificate_for_pass(self):
        attempt = self.finish(self.alice, {0, 1, 2})
        self.client.force_login(self.alice)
        response = self.client.get(reverse("result_detail", args=[attempt.pk]))
        self.assertContains(response, "PASSED")
        self.assertContains(response, "100%")
        response = self.client.get(reverse("certificate", args=[attempt.pk]))
        self.assertContains(response, "Certificate of Achievement")
        self.assertContains(response, "Alice")

    def test_no_certificate_when_failed(self):
        attempt = self.finish(self.alice, set())
        self.client.force_login(self.alice)
        self.assertEqual(self.client.get(reverse("certificate", args=[attempt.pk])).status_code, 404)

    def test_result_is_private(self):
        attempt = self.finish(self.alice, {0})
        self.client.force_login(self.bob)
        self.assertEqual(self.client.get(reverse("result_detail", args=[attempt.pk])).status_code, 404)

    def test_staff_can_view_any_result(self):
        attempt = self.finish(self.alice, {0})
        staff = User.objects.create_user("teacher", "t@example.com", "pw", is_staff=True)
        self.client.force_login(staff)
        self.assertEqual(self.client.get(reverse("result_detail", args=[attempt.pk])).status_code, 200)

    def test_leaderboard_uses_best_attempt_and_time_tiebreak(self):
        self.finish(self.alice, {0}, minutes_taken=3)        # 1 mark
        best_alice = self.finish(self.alice, {0, 1}, minutes_taken=4)  # 3 marks
        bob = self.finish(self.bob, {0, 1}, minutes_taken=2)  # 3 marks, faster
        rows = _leaderboard_rows(self.exam)
        self.assertEqual([a.pk for a in rows], [bob.pk, best_alice.pk])

        self.client.force_login(self.alice)
        response = self.client.get(reverse("leaderboard", args=[self.exam.pk]))
        self.assertContains(response, "Bob")
        self.assertContains(response, "Alice")

    def test_my_results_lists_only_own(self):
        self.finish(self.alice, {0})
        self.client.force_login(self.bob)
        response = self.client.get(reverse("my_results"))
        self.assertContains(response, "No results yet")
