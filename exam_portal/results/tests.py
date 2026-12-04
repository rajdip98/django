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


class RandomPaperTests(TestCase):
    """Each attempt draws its own questions from the bank, in its own order."""

    def setUp(self):
        from decimal import Decimal

        from exams.models import Choice, Exam, ExamCategory, Question, Subject

        self.Question = Question
        self.user = User.objects.create_user("stu", "s@example.com", "pw")
        self.client.force_login(self.user)
        self.exam = Exam.objects.create(
            title="Bank exam", subject=Subject.objects.create(name="Biology"), duration=10,
            category=ExamCategory.objects.get(slug="school"), allow_retake=True,
            questions_per_attempt=4, negative_marks=Decimal("0.25"),
        )
        self.pool = []
        for i in range(10):
            q = Question.objects.create(exam=self.exam, question_text=f"Pool question {i}", order=i)
            for j in range(4):
                Choice.objects.create(question=q, choice_text=f"opt {i}-{j}", is_correct=(j == 0))
            self.pool.append(q)
        # Never drawn: unapproved, and a written-answer (revision) question.
        Question.objects.create(exam=self.exam, question_text="Hidden draft", is_approved=False,
                                question_type=Question.Type.FILL_BLANK, answer_text="x")
        Question.objects.create(exam=self.exam, question_text="Revision only",
                                question_type=Question.Type.SHORT, answer_text="model answer")

    def start(self):
        self.client.post(reverse("start_exam", args=[self.exam.pk]))
        return Attempt.objects.get(student=self.user, status=Attempt.Status.IN_PROGRESS)

    def submit(self, attempt, data=None):
        self.client.post(reverse("submit_exam", args=[attempt.pk]), data or {})
        attempt.refresh_from_db()
        return attempt

    def test_attempt_draws_requested_number_from_ready_questions(self):
        attempt = self.start()
        drawn = list(attempt.slots.values_list("question__question_text", flat=True))
        self.assertEqual(len(drawn), 4)
        self.assertNotIn("Hidden draft", drawn)
        self.assertNotIn("Revision only", drawn)
        self.assertEqual(list(attempt.slots.values_list("position", flat=True)), [1, 2, 3, 4])

        page = self.client.get(reverse("take_exam", args=[attempt.pk]))
        shown = [q.question_text for q in self.exam.questions.all() if q.question_text.encode() in page.content]
        self.assertCountEqual(shown, drawn)

    def test_only_paper_questions_are_graded(self):
        attempt = self.start()
        on_paper = {s.question_id for s in attempt.slots.all()}
        outside = next(q for q in self.pool if q.id not in on_paper)
        first = attempt.slots.first().question
        attempt = self.submit(attempt, {
            f"question_{first.id}": first.choices.get(is_correct=True).id,
            f"question_{outside.id}": outside.choices.get(is_correct=True).id,
        })
        self.assertEqual(attempt.total_marks, 4)
        self.assertEqual((attempt.correct_count, attempt.wrong_count, attempt.unanswered_count), (1, 0, 3))
        self.assertEqual(attempt.answers.count(), 4)

    def test_retakes_get_unseen_questions_first(self):
        first = self.submit(self.start())
        second = self.submit(self.start())
        third = self.start()
        q1 = set(first.slots.values_list("question_id", flat=True))
        q2 = set(second.slots.values_list("question_id", flat=True))
        q3 = set(third.slots.values_list("question_id", flat=True))
        self.assertFalse(q1 & q2, "the second attempt should not repeat questions while unseen ones remain")
        unseen_before_third = {q.id for q in self.pool} - q1 - q2
        self.assertEqual(len(unseen_before_third), 2)
        self.assertTrue(unseen_before_third <= q3)

    def test_question_and_option_order_change_between_attempts(self):
        import random

        orders, option_orders = set(), set()
        self.exam.questions_per_attempt = None
        self.exam.save()
        for seed in range(5):
            attempt = Attempt.objects.create(student=self.user, exam=self.exam)
            slots = attempt.assign_questions(rng=random.Random(seed))
            orders.add(tuple(s.question_id for s in slots))
            option_orders.add(tuple(slots[0].choice_order) if slots[0].question_id == self.pool[0].id
                              else tuple(next(s.choice_order for s in slots if s.question_id == self.pool[0].id)))
            for s in slots:
                self.assertCountEqual(s.choice_order, s.question.choices.values_list("id", flat=True))
            attempt.finalize()
        self.assertGreater(len(orders), 1)
        self.assertGreater(len(option_orders), 1)

    def test_no_shuffling_when_turned_off(self):
        self.exam.questions_per_attempt = None
        self.exam.shuffle_questions = self.exam.shuffle_options = False
        self.exam.save()
        attempt = self.start()
        slots = list(attempt.slots.all())
        self.assertEqual([s.question_id for s in slots], [q.id for q in self.pool])
        for s in slots:
            self.assertEqual(s.choice_order, sorted(s.choice_order))

    def test_options_render_in_stored_order(self):
        attempt = self.start()
        slot = attempt.slots.first()
        slot.choice_order = list(reversed(slot.choice_order))
        slot.save()
        page = self.client.get(reverse("take_exam", args=[attempt.pk])).content.decode()
        by_id = {c.id: c.choice_text for c in slot.question.choices.all()}
        texts = [by_id[cid] for cid in slot.choice_order]
        positions = [page.index(t) for t in texts]
        self.assertEqual(positions, sorted(positions))


class FillInTheBlankTests(TestCase):
    def setUp(self):
        from exams.models import Exam, ExamCategory, Question, Subject

        self.user = User.objects.create_user("stu", "s@example.com", "pw")
        self.client.force_login(self.user)
        self.exam = Exam.objects.create(
            title="Blanks", subject=Subject.objects.create(name="Maths"), duration=10,
            category=ExamCategory.objects.get(slug="school"), allow_retake=True,
        )
        self.q_num = Question.objects.create(
            exam=self.exam, question_type=Question.Type.FILL_BLANK, question_text="15 × 12 = ____",
            answer_text="180", explanation="15 × 12 = 15 × 10 + 15 × 2.")
        self.q_alt = Question.objects.create(
            exam=self.exam, question_type=Question.Type.FILL_BLANK, question_text="Capital of India: ____",
            answer_text="New Delhi | Delhi")
        self.q_tf = Question.objects.create(
            exam=self.exam, question_type=Question.Type.TRUE_FALSE, question_text="2 is prime.")
        self.tf_true = self.q_tf.choices.create(choice_text="True", is_correct=True)
        self.q_tf.choices.create(choice_text="False")

    def run_attempt(self, data):
        self.client.post(reverse("start_exam", args=[self.exam.pk]))
        attempt = Attempt.objects.get(student=self.user, status=Attempt.Status.IN_PROGRESS)
        page = self.client.get(reverse("take_exam", args=[attempt.pk]))
        self.assertContains(page, f'name="question_{self.q_num.id}"')
        self.assertContains(page, 'class="form-control blank-answer"', count=2)
        self.client.post(reverse("submit_exam", args=[attempt.pk]), data)
        attempt.refresh_from_db()
        return attempt

    def test_typed_answers_are_marked(self):
        attempt = self.run_attempt({
            f"question_{self.q_num.id}": " 180 ",            # a number is still text, not a choice id
            f"question_{self.q_alt.id}": "  new   DELHI. ",  # case, spaces and a full stop are ignored
            f"question_{self.q_tf.id}": self.tf_true.id,
        })
        self.assertEqual((attempt.correct_count, attempt.wrong_count, attempt.unanswered_count), (3, 0, 0))
        self.assertEqual(attempt.answers.get(question=self.q_alt).text_answer, "new DELHI.")

    def test_wrong_and_blank_answers(self):
        attempt = self.run_attempt({f"question_{self.q_num.id}": "190", f"question_{self.q_alt.id}": "   "})
        self.assertEqual((attempt.correct_count, attempt.wrong_count, attempt.unanswered_count), (0, 1, 2))
        page = self.client.get(reverse("result_detail", args=[attempt.pk]))
        self.assertContains(page, "Your answer: <strong>190</strong>", html=False)
        self.assertContains(page, "Correct answer: <strong>New Delhi / Delhi</strong>", html=False)
        self.assertContains(page, "15 × 12 = 15 × 10 + 15 × 2.")
