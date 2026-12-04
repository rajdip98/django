from datetime import timedelta
from decimal import Decimal

from django.contrib.auth.models import User
from django.core.management import call_command
from django.test import TestCase
from django.urls import reverse
from django.utils import timezone

from results.models import Attempt

from .models import Choice, Exam, Question, Subject


def make_exam(negative="0", allow_retake=False, duration=10):
    subject = Subject.objects.create(name=f"Subject {Subject.objects.count()}")
    exam = Exam.objects.create(
        title="Test exam", subject=subject, duration=duration,
        negative_marks=Decimal(negative), allow_retake=allow_retake,
    )
    questions = []
    for i, marks in enumerate([1, 2, 1]):
        q = Question.objects.create(exam=exam, question_text=f"Q{i}", marks=marks, order=i)
        right = Choice.objects.create(question=q, choice_text="right", is_correct=True)
        wrong = Choice.objects.create(question=q, choice_text="wrong")
        questions.append((q, right, wrong))
    return exam, questions


class ExamFlowTests(TestCase):
    def setUp(self):
        self.user = User.objects.create_user("stu", "s@example.com", "pw")
        self.client.force_login(self.user)
        self.exam, self.qs = make_exam(negative="0.5")

    def start(self):
        response = self.client.post(reverse("start_exam", args=[self.exam.pk]))
        attempt = Attempt.objects.get(student=self.user, status=Attempt.Status.IN_PROGRESS)
        self.assertRedirects(response, reverse("take_exam", args=[attempt.pk]))
        return attempt

    def test_dashboard_lists_exam(self):
        response = self.client.get(reverse("dashboard"))
        self.assertContains(response, "Test exam")

    def test_exam_page_does_not_leak_answers(self):
        attempt = self.start()
        response = self.client.get(reverse("take_exam", args=[attempt.pk]))
        self.assertContains(response, "Q0")
        self.assertNotContains(response, "is_correct")

    def test_full_flow_with_negative_marking(self):
        attempt = self.start()
        (q0, r0, _), (q1, _, w1), _ = self.qs
        response = self.client.post(reverse("submit_exam", args=[attempt.pk]), {
            f"question_{q0.id}": r0.id,   # +1
            f"question_{q1.id}": w1.id,   # -0.5
            # q2 unanswered: 0
        })
        self.assertRedirects(response, reverse("result_detail", args=[attempt.pk]))
        attempt.refresh_from_db()
        self.assertEqual(attempt.status, Attempt.Status.SUBMITTED)
        self.assertEqual(attempt.score, Decimal("0.5"))
        self.assertEqual(attempt.total_marks, 4)
        self.assertEqual((attempt.correct_count, attempt.wrong_count, attempt.unanswered_count), (1, 1, 1))
        self.assertEqual(attempt.answers.count(), 3)

    def test_choice_from_another_question_is_ignored(self):
        attempt = self.start()
        (q0, _, _), (_, r1, _), _ = self.qs
        self.client.post(reverse("submit_exam", args=[attempt.pk]), {f"question_{q0.id}": r1.id})
        attempt.refresh_from_db()
        self.assertEqual(attempt.score, 0)
        self.assertEqual(attempt.unanswered_count, 3)

    def test_cannot_retake_when_not_allowed(self):
        attempt = self.start()
        self.client.post(reverse("submit_exam", args=[attempt.pk]), {})
        response = self.client.post(reverse("start_exam", args=[self.exam.pk]))
        self.assertRedirects(response, reverse("result_detail", args=[attempt.pk]))
        self.assertEqual(Attempt.objects.count(), 1)

    def test_retake_allowed(self):
        self.exam.allow_retake = True
        self.exam.save()
        attempt = self.start()
        self.client.post(reverse("submit_exam", args=[attempt.pk]), {})
        self.start()
        self.assertEqual(Attempt.objects.count(), 2)

    def test_starting_twice_resumes_same_attempt(self):
        first = self.start()
        second = self.start()
        self.assertEqual(first.pk, second.pk)

    def test_double_submit_does_not_regrade(self):
        attempt = self.start()
        (q0, r0, _), _, _ = self.qs
        url = reverse("submit_exam", args=[attempt.pk])
        self.client.post(url, {f"question_{q0.id}": r0.id})
        self.client.post(url, {})
        attempt.refresh_from_db()
        self.assertEqual(attempt.score, 1)

    def test_late_submission_is_not_graded(self):
        attempt = self.start()
        Attempt.objects.filter(pk=attempt.pk).update(started_at=timezone.now() - timedelta(minutes=11))
        (q0, r0, _), _, _ = self.qs
        response = self.client.post(reverse("submit_exam", args=[attempt.pk]), {f"question_{q0.id}": r0.id})
        self.assertRedirects(response, reverse("result_detail", args=[attempt.pk]))
        attempt.refresh_from_db()
        self.assertEqual(attempt.status, Attempt.Status.EXPIRED)
        self.assertEqual(attempt.score, 0)

    def test_submission_within_grace_period_is_graded(self):
        attempt = self.start()
        Attempt.objects.filter(pk=attempt.pk).update(
            started_at=timezone.now() - timedelta(minutes=10, seconds=10))
        (q0, r0, _), _, _ = self.qs
        self.client.post(reverse("submit_exam", args=[attempt.pk]), {f"question_{q0.id}": r0.id})
        attempt.refresh_from_db()
        self.assertEqual(attempt.status, Attempt.Status.SUBMITTED)
        self.assertEqual(attempt.score, 1)

    def test_other_student_cannot_open_attempt(self):
        attempt = self.start()
        other = User.objects.create_user("other", "o@example.com", "pw")
        self.client.force_login(other)
        self.assertEqual(self.client.get(reverse("take_exam", args=[attempt.pk])).status_code, 404)
        self.assertEqual(self.client.post(reverse("submit_exam", args=[attempt.pk])).status_code, 404)

    def test_inactive_exam_cannot_be_started(self):
        self.exam.is_active = False
        self.exam.save()
        self.assertEqual(self.client.post(reverse("start_exam", args=[self.exam.pk])).status_code, 404)


class SeedCommandTests(TestCase):
    def test_seed_is_idempotent(self):
        call_command("seed_demo", stdout=open("/dev/null", "w"))
        call_command("seed_demo", stdout=open("/dev/null", "w"))
        self.assertEqual(Exam.objects.count(), 3)
        for q in Question.objects.all():
            self.assertEqual(q.choices.filter(is_correct=True).count(), 1)
