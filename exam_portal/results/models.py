import random
from collections import Counter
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
    language = models.CharField(
        max_length=10, blank=True, help_text="Language the student last used for this exam.",
    )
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

    # ---- question paper -----------------------------------------------
    def assign_questions(self, rng=None):
        """
        Draw this attempt's questions from the exam's question bank and fix
        their order (and the order of each question's options).

        Questions the student has seen least often in earlier attempts of this
        exam are drawn first, so a retake gives a different set while the bank
        lasts. Called once, right after the attempt is created.
        """
        rng = rng or random.SystemRandom()
        exam = self.exam
        pool = list(exam.exam_questions().prefetch_related("choices"))
        count = min(exam.questions_per_attempt or len(pool), len(pool))

        seen = Counter(
            AttemptQuestion.objects.filter(attempt__student=self.student, attempt__exam=exam)
            .exclude(attempt=self)
            .values_list("question_id", flat=True)
        )
        rng.shuffle(pool)
        pool.sort(key=lambda q: seen[q.id])  # stable: random order among equally-seen questions
        chosen = pool[:count]
        if exam.shuffle_questions:
            rng.shuffle(chosen)
        else:
            chosen.sort(key=lambda q: (q.order, q.id))

        slots = []
        for position, q in enumerate(chosen, start=1):
            choice_ids = [c.id for c in q.choices.all()]
            if exam.shuffle_options and q.question_type == Question.Type.MCQ:
                rng.shuffle(choice_ids)
            slots.append(AttemptQuestion(attempt=self, question=q, position=position, choice_order=choice_ids))
        AttemptQuestion.objects.bulk_create(slots)
        return slots

    def ensure_paper(self):
        """Assign questions to an attempt that has none yet (e.g. one created in the shell)."""
        if not self.is_finished and not self.slots.exists():
            self.assign_questions()

    def paper(self, language=None):
        """
        The attempt's questions in order, each with ``ordered_choices`` set and
        its text localised (see Question.localise) into ``language``, by
        default the attempt's own.
        """
        slots = list(self.slots.select_related("question").prefetch_related(
            "question__choices", "question__translations",
        ))
        for slot in slots:
            choices = {c.id: c for c in slot.question.choices.all()}
            ordered = [choices.pop(cid) for cid in slot.choice_order if cid in choices]
            ordered += sorted(choices.values(), key=lambda c: c.id)  # options added after the start
            slot.question.ordered_choices = ordered
            slot.question.localise(language if language is not None else self.language)
        return slots

    def finalize(self, selected=None, expired=False):
        """
        Grade the attempt and close it.

        ``selected`` maps question id (int) -> the answer: a choice id (int) for
        multiple choice and true/false, the typed text (str) for fill in the
        blank. Only questions on this attempt's paper are graded; choices that
        do not belong to the question are ignored. Safe to call twice: an
        attempt that is already finished is left as it is.
        """
        selected = selected or {}
        with transaction.atomic():
            attempt = Attempt.objects.select_for_update().get(pk=self.pk)
            if attempt.is_finished:
                self.refresh_from_db()
                return self

            attempt.ensure_paper()
            negative = attempt.exam.negative_marks
            score = Decimal("0")
            total = correct = wrong = unanswered = 0
            answers = []

            for slot in attempt.paper():
                q = slot.question
                total += q.marks
                given = selected.get(q.id)
                choice, text = None, ""
                if q.uses_choices:
                    choice = {c.id: c for c in q.ordered_choices}.get(given) if isinstance(given, int) else None
                    answered = choice is not None
                    is_correct = answered and choice.is_correct
                else:
                    text = " ".join(given.split())[:300] if isinstance(given, str) else ""
                    answered = bool(text)
                    is_correct = answered and q.is_text_answer_correct(text)

                if not answered:
                    unanswered += 1
                    awarded = Decimal("0")
                elif is_correct:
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
                    text_answer=text,
                    is_correct=is_correct,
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


class AttemptQuestion(models.Model):
    """One question on an attempt's paper: which question, where, and its option order."""

    attempt = models.ForeignKey(Attempt, on_delete=models.CASCADE, related_name="slots")
    question = models.ForeignKey(Question, on_delete=models.CASCADE, related_name="+")
    position = models.PositiveIntegerField()
    choice_order = models.JSONField(default=list, blank=True)

    class Meta:
        ordering = ["position"]
        constraints = [
            models.UniqueConstraint(fields=["attempt", "question"], name="question_once_per_attempt"),
        ]

    def __str__(self):
        return f"{self.attempt} – #{self.position}"


class Answer(models.Model):
    attempt = models.ForeignKey(Attempt, on_delete=models.CASCADE, related_name="answers")
    question = models.ForeignKey(Question, on_delete=models.CASCADE)
    selected_choice = models.ForeignKey(Choice, on_delete=models.SET_NULL, null=True, blank=True)
    text_answer = models.CharField(max_length=300, blank=True)
    is_correct = models.BooleanField(default=False)
    marks_awarded = models.DecimalField(max_digits=6, decimal_places=2, default=Decimal("0"))

    class Meta:
        ordering = ["question__order", "question__id"]
        constraints = [
            models.UniqueConstraint(fields=["attempt", "question"], name="one_answer_per_question"),
        ]

    def __str__(self):
        return f"{self.attempt} – Q{self.question_id}"


def _verify_code():
    import secrets

    return secrets.token_hex(6).upper()


class Marksheet(models.Model):
    """
    A student's marksheet: the best result of each exam taken, grouped by
    subject, with grades and a teacher's remark written by AI. The numbers are
    a snapshot made when it is created; ``refresh`` makes them again.
    """

    class Result(models.TextChoices):
        PASS = "pass", "Pass"
        IMPROVE = "improve", "Needs improvement"

    class RemarkStatus(models.TextChoices):
        PENDING = "pending", "AI remark being written"
        AI = "ai", "Written by AI"
        AUTO = "auto", "Automatic remark (AI not available)"

    class EmailStatus(models.TextChoices):
        WAITING = "", "Not emailed yet"
        MANUAL = "manual", "Not sent automatically"
        SENDING = "sending", "Sending"
        SENT = "sent", "Emailed"
        FAILED = "failed", "Email failed"
        NO_ADDRESS = "no_address", "No email address"

    student = models.ForeignKey(settings.AUTH_USER_MODEL, on_delete=models.CASCADE, related_name="marksheets")
    title = models.CharField(max_length=200)
    board = models.ForeignKey("exams.Board", on_delete=models.SET_NULL, null=True, blank=True, related_name="+",
                              help_text="Only exams of this board. Empty: every board.")
    class_level = models.PositiveSmallIntegerField("Class", null=True, blank=True,
                                                   help_text="Only exams of this class. Empty: every class.")
    date_from = models.DateField("Exams taken from", null=True, blank=True)
    date_to = models.DateField("Exams taken until", null=True, blank=True)
    language = models.CharField("Remark language", max_length=10, default="en", choices=settings.EXAM_LANGUAGES)

    rows = models.JSONField(default=list, blank=True, help_text="One entry per subject.")
    total_score = models.DecimalField(max_digits=10, decimal_places=2, default=Decimal("0"))
    total_out_of = models.PositiveIntegerField(default=0)
    percentage = models.DecimalField(max_digits=5, decimal_places=2, default=Decimal("0"))
    grade = models.CharField(max_length=3, blank=True)
    cgpa = models.DecimalField("CGPA", max_digits=4, decimal_places=1, default=Decimal("0"))
    result = models.CharField(max_length=10, choices=Result.choices, default=Result.PASS)
    exams_counted = models.PositiveIntegerField(default=0)

    remark = models.TextField(blank=True)
    subject_comments = models.JSONField(default=dict, blank=True)
    remark_status = models.CharField(max_length=10, choices=RemarkStatus.choices, default=RemarkStatus.PENDING)
    remark_error = models.CharField(max_length=300, blank=True)

    is_published = models.BooleanField("Student can see it", default=True)
    email_status = models.CharField("Email", max_length=12, choices=EmailStatus.choices, blank=True, default="",
                                    db_index=True)
    emailed_at = models.DateTimeField("Emailed at", null=True, blank=True)
    emailed_to = models.CharField("Emailed to", max_length=300, blank=True)
    email_error = models.CharField(max_length=300, blank=True)
    verify_code = models.CharField(max_length=12, unique=True, default=_verify_code, editable=False)
    created_by = models.ForeignKey(settings.AUTH_USER_MODEL, on_delete=models.SET_NULL, null=True, blank=True,
                                   related_name="+")
    created_at = models.DateTimeField(auto_now_add=True)
    updated_at = models.DateTimeField(auto_now=True)

    class Meta:
        ordering = ["-created_at"]
        indexes = [models.Index(fields=["student", "-created_at"])]

    def __str__(self):
        return f"{self.title} – {self.student.username}"

    @property
    def serial(self):
        return f"MS-{self.created_at:%Y}-{self.pk:06d}" if self.pk and self.created_at else ""
