from decimal import Decimal

from django.contrib.auth.models import User
from django.test import TestCase
from django.urls import reverse

from results.models import Attempt

from .models import Board, Question, QuestionTranslation
from .tests import make_exam


def translate(exam, questions, language="bn", approved=True):
    for i, (q, right, wrong) in enumerate(questions):
        QuestionTranslation.objects.create(
            question=q, language=language, question_text=f"প্রশ্ন {i}",
            choice_texts={str(right.id): "ঠিক", str(wrong.id): "ভুল"}, is_approved=approved,
        )


class BoardTests(TestCase):
    def test_cbse_and_tbse_are_seeded(self):
        self.assertEqual(set(Board.objects.values_list("name", flat=True)), {"CBSE", "TBSE"})

    def test_dashboard_filters_by_board_and_class(self):
        user = User.objects.create_user("stu", "s@example.com", "pw")
        self.client.force_login(user)
        make_exam(title="CBSE Class 10 Science", board=Board.objects.get(code="cbse"), class_level=10)
        make_exam(title="TBSE Class 9 Maths", board=Board.objects.get(code="tbse"), class_level=9)
        page = self.client.get(reverse("dashboard"), {"board": "tbse"})
        self.assertContains(page, "TBSE Class 9 Maths")
        self.assertNotContains(page, "CBSE Class 10 Science")
        page = self.client.get(reverse("dashboard"), {"class": "10"})
        self.assertContains(page, "CBSE Class 10 Science")
        self.assertNotContains(page, "TBSE Class 9 Maths")


class LanguageTests(TestCase):
    def setUp(self):
        self.user = User.objects.create_user("stu", "s@example.com", "pw")
        self.client.force_login(self.user)
        self.exam, self.qs = make_exam(title="GK")

    def test_only_approved_translations_count(self):
        self.assertEqual(self.exam.available_languages(), ["en"])
        translate(self.exam, self.qs, "hi", approved=False)
        self.assertEqual(self.exam.available_languages(), ["en"])
        translate(self.exam, self.qs, "bn")
        self.assertEqual(self.exam.available_languages(), ["en", "bn"])

    def test_start_in_a_language_and_switch_during_the_exam(self):
        translate(self.exam, self.qs, "bn")
        detail = self.client.get(reverse("exam_detail", args=[self.exam.pk]))
        self.assertContains(detail, "switch language at any time")
        self.client.post(reverse("start_exam", args=[self.exam.pk]), {"language": "bn"})
        attempt = Attempt.objects.get(student=self.user)
        self.assertEqual(attempt.language, "bn")
        page = self.client.get(reverse("take_exam", args=[attempt.pk]))
        # Both languages are on the page; the chosen one is shown, the other hidden, for instant switching.
        self.assertContains(page, 'id="exam-language"')
        self.assertContains(page, '<p class="question-text" data-lang="bn" lang="bn">প্রশ্ন 0</p>', html=False)
        self.assertContains(page, '<p class="question-text" data-lang="en" lang="en" hidden>Q0</p>', html=False)
        self.assertContains(page, "exam-ui-strings")
        # Answers are choice ids, so switching to English before submitting changes nothing in marking.
        (q0, r0, _), (q1, r1, _), (q2, r2, _) = self.qs
        self.client.post(reverse("submit_exam", args=[attempt.pk]), {
            "language": "en", f"question_{q0.id}": r0.id, f"question_{q1.id}": r1.id, f"question_{q2.id}": r2.id,
        })
        attempt.refresh_from_db()
        self.assertEqual(attempt.score, Decimal("4"))
        self.assertEqual(attempt.language, "en")

    def test_unknown_language_falls_back(self):
        self.client.post(reverse("start_exam", args=[self.exam.pk]), {"language": "fr"})
        self.assertEqual(Attempt.objects.get(student=self.user).language, "en")

    def test_preferred_language_is_the_default(self):
        translate(self.exam, self.qs, "bn")
        self.user.profile.preferred_language = "bn"
        self.user.profile.save()
        self.client.post(reverse("start_exam", args=[self.exam.pk]))
        self.assertEqual(Attempt.objects.get(student=self.user).language, "bn")

    def test_translated_blank_answer_is_accepted(self):
        q = Question.objects.create(exam=self.exam, question_type="fill_blank", question_text="Water is H2__",
                                    answer_text="O", marks=1, is_approved=True)
        QuestionTranslation.objects.create(question=q, language="bn", question_text="জল H2__", answer_text="ও | অক্সিজেন")
        self.assertTrue(q.is_text_answer_correct("অক্সিজেন"))
        self.assertTrue(q.is_text_answer_correct("o"))
