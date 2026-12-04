from datetime import timedelta
from decimal import Decimal

from django.conf import settings
from django.db import models, transaction
from django.utils import timezone

from exams.models import Choice, Exam, Question


class Attempt(models.Model):
    class Status(models.TextChoices):
        IN_PROGRESS = "in_progress", "In progress"
        SUBMITTED = "submitted", "Submitted"
        EXPIRED = "expired", "Time expired"

    student = models.ForeignKey(
        settings.AUTH_USER_MODEL, on_delete=models.CASCADE, related_name="attempts"
    )
    exam = models.ForeignKey(Exam, on_delete=models.CASCADE, related_name="attempts")
    status = models.CharField(max_length=20, choices=Status.choices, default=Status.IN_PROGRESS)
    started_at = models.DateTimeField(default=timezone.now)
    submitted_at = models.DateTimeField(null=True, blank=True)

    # Filled in when the attempt is graded. total_marks is a snapshot, so
    # later edits to the exam do not change old results.
    score = models.DecimalField(max_digits=8, decimal_places=2, default=Decimal("0"))
    total_marks = models.PositiveIntegerField(default=0)
    correct_count = models.PositiveIntegerField(default=0)
    wrong_count = models.PositiveIntegerField(default=0)
    unanswered_count = models.PositiveIntegerField(default=0)

    class Meta:
        ordering = ["-started_at"]
        constraints = [
            # At most one unfinished attempt per student per exam.
            models.UniqueConstraint(
                fields=["student", "exam"],
                condition=models.Q(status="in_progress"),
                name="one_open_attempt_per_exam",
            ),
        ]

    def __str__(self):
        return f"{self.student.username} – {self.exam.title}"

    # ---- timing -------------------------------------------------------
    @property
    def deadline(self):
        return self.started_at + timedelta(minutes=self.exam.duration)

    @property
    def seconds_left(self):
        return max(0, int((self.deadline - timezone.now()).total_seconds()))

    def is_past_deadline(self, grace_seconds=0):
        return timezone.now() > self.deadline + timedelta(seconds=grace_seconds)

    @property
    def time_taken(self):
        if not self.submitted_at:
            return None
        return min(self.submitted_at, self.deadline) - self.started_at

    # ---- results ------------------------------------------------------
    @property
    def is_finished(self):
        return self.status != self.Status.IN_PROGRESS

    @property
    def percentage(self):
        if not self.total_marks:
            return Decimal("0")
        pct = self.score * 100 / self.total_marks
        return max(Decimal("0"), pct).quantize(Decimal("0.01"))

    @property
    def passed(self):
        return self.is_finished and self.percentage >= self.exam.pass_percentage

    def finalize(self, selected=None, expired=False):
        """
        Grade the attempt and close it.

        ``selected`` maps question id -> choice id (both ints). Choices that do
        not belong to the question are ignored. Safe to call twice: an attempt
        that is already finished is left as it is.
        """
        selected = selected or {}
        with transaction.atomic():
            attempt = Attempt.objects.select_for_update().get(pk=self.pk)
            if attempt.is_finished:
                self.refresh_from_db()
                return self

            questions = list(Question.objects.filter(exam=attempt.exam).prefetch_related("choices"))
            negative = attempt.exam.negative_marks
            score = Decimal("0")
            total = correct = wrong = unanswered = 0
            answers = []

            for q in questions:
                total += q.marks
                choices = {c.id: c for c in q.choices.all()}
                choice = choices.get(selected.get(q.id))
                if choice is None:
                    unanswered += 1
                    awarded = Decimal("0")
                elif choice.is_correct:
                    correct += 1
                    awarded = Decimal(q.marks)
                else:
                    wrong += 1
                    awarded = -negative
                score += awarded
                answers.append(Answer(
                    attempt=attempt,
                    question=q,
                    selected_choice=choice,
                    is_correct=bool(choice and choice.is_correct),
                    marks_awarded=awarded,
                ))

            Answer.objects.bulk_create(answers)
            attempt.score = score
            attempt.total_marks = total
            attempt.correct_count = correct
            attempt.wrong_count = wrong
            attempt.unanswered_count = unanswered
            attempt.submitted_at = timezone.now()
            attempt.status = self.Status.EXPIRED if expired else self.Status.SUBMITTED
            attempt.save()

        self.refresh_from_db()
        return self


class Answer(models.Model):
    attempt = models.ForeignKey(Attempt, on_delete=models.CASCADE, related_name="answers")
    question = models.ForeignKey(Question, on_delete=models.CASCADE)
    selected_choice = models.ForeignKey(Choice, on_delete=models.SET_NULL, null=True, blank=True)
    is_correct = models.BooleanField(default=False)
    marks_awarded = models.DecimalField(max_digits=6, decimal_places=2, default=Decimal("0"))

    class Meta:
        ordering = ["question__order", "question__id"]
        constraints = [
            models.UniqueConstraint(fields=["attempt", "question"], name="one_answer_per_question"),
        ]

    def __str__(self):
        return f"{self.attempt} – Q{self.question_id}"
