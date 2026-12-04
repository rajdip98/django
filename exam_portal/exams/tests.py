from datetime import timedelta
from decimal import Decimal

from django.contrib.auth.models import User
from django.core.management import call_command
from django.test import TestCase
from django.urls import reverse
from django.utils import timezone

from results.models import Attempt

from .models import Choice, Exam, ExamCategory, Question, Subject
from .roles import EXAMINER_GROUP


def make_exam(negative="0", allow_retake=False, duration=10, category="school", **extra):
    subject = Subject.objects.create(name=f"Subject {Subject.objects.count()}")
    exam = Exam.objects.create(
        title=extra.pop("title", "Test exam"), subject=subject, duration=duration,
        negative_marks=Decimal(negative), allow_retake=allow_retake,
        category=ExamCategory.objects.get(slug=category), **extra,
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
        self.assertEqual(Exam.objects.count(), 6)
        self.assertFalse(Exam.objects.filter(category__isnull=True).exists())
        for q in Question.objects.filter(question_type__in=Question.CHOICE_TYPES):
            self.assertEqual(q.choices.filter(is_correct=True).count(), 1)
        bank = Exam.objects.get(chapter__name="Plant Kingdom")
        self.assertEqual(bank.attempt_question_count, 8)
        self.assertGreater(bank.pool_size, 8)
        self.assertTrue(bank.revision_questions.exists())


class CategoryAndScheduleTests(TestCase):
    def setUp(self):
        self.user = User.objects.create_user("stu", "s@example.com", "pw")
        self.client.force_login(self.user)

    def test_default_categories_exist(self):
        self.assertEqual(
            list(ExamCategory.objects.values_list("slug", flat=True)),
            ["school", "college", "competitive", "general-knowledge", "skill-assessment"],
        )

    def test_dashboard_category_filter(self):
        make_exam(category="school", title="School test")
        make_exam(category="competitive", title="Competitive test")
        response = self.client.get(reverse("dashboard") + "?category=competitive")
        self.assertContains(response, "Competitive test")
        self.assertNotContains(response, "School test")

    def test_upcoming_exam_listed_but_cannot_start(self):
        exam, _ = make_exam(title="Future test", available_from=timezone.now() + timedelta(days=1))
        response = self.client.get(reverse("dashboard"))
        self.assertContains(response, "Upcoming exams")
        self.assertContains(response, "Future test")
        response = self.client.get(reverse("exam_detail", args=[exam.pk]))
        self.assertContains(response, "This exam opens on")
        response = self.client.post(reverse("start_exam", args=[exam.pk]))
        self.assertRedirects(response, reverse("exam_detail", args=[exam.pk]))
        self.assertFalse(Attempt.objects.exists())

    def test_closed_exam_cannot_start(self):
        exam, _ = make_exam(available_until=timezone.now() - timedelta(minutes=1))
        self.client.post(reverse("start_exam", args=[exam.pk]))
        self.assertFalse(Attempt.objects.exists())

    def test_attempt_in_progress_can_finish_after_window_closes(self):
        exam, qs = make_exam(available_until=timezone.now() + timedelta(minutes=5))
        self.client.post(reverse("start_exam", args=[exam.pk]))
        attempt = Attempt.objects.get()
        Exam.objects.filter(pk=exam.pk).update(available_until=timezone.now() - timedelta(seconds=1))
        self.assertEqual(self.client.get(reverse("take_exam", args=[attempt.pk])).status_code, 200)
        q0, r0, _ = qs[0]
        self.client.post(reverse("submit_exam", args=[attempt.pk]), {f"question_{q0.id}": r0.id})
        attempt.refresh_from_db()
        self.assertEqual(attempt.score, 1)

    def test_window_must_be_in_order(self):
        from django.core.exceptions import ValidationError
        exam, _ = make_exam()
        exam.available_from = timezone.now()
        exam.available_until = exam.available_from - timedelta(hours=1)
        with self.assertRaises(ValidationError):
            exam.full_clean()


class ExaminerRoleTests(TestCase):
    def test_examiner_group_permissions(self):
        from django.contrib.auth.models import Group
        group = Group.objects.get(name=EXAMINER_GROUP)
        codenames = set(group.permissions.values_list("codename", flat=True))
        self.assertIn("add_exam", codenames)
        self.assertIn("add_question", codenames)
        self.assertIn("view_attempt", codenames)
        self.assertNotIn("change_attempt", codenames)
        self.assertNotIn("delete_attempt", codenames)

    def test_examiner_can_use_exam_admin_but_not_users(self):
        from django.contrib.auth.models import Group
        teacher = User.objects.create_user("teacher", "t@example.com", "pw", is_staff=True)
        teacher.groups.add(Group.objects.get(name=EXAMINER_GROUP))
        self.client.force_login(teacher)
        self.assertEqual(self.client.get("/admin/exams/exam/add/").status_code, 200)
        self.assertEqual(self.client.get("/admin/results/attempt/").status_code, 200)
        self.assertEqual(self.client.get("/admin/auth/user/").status_code, 403)


class CategoryOrderTests(TestCase):
    def test_home_lists_categories_in_configured_order(self):
        response = self.client.get(reverse("home"))
        names = [c.slug for c in response.context["categories"]]
        self.assertEqual(names, ["school", "college", "competitive", "general-knowledge", "skill-assessment"])
