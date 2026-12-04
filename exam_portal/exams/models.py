from decimal import Decimal

from django.core.exceptions import ValidationError
from django.core.validators import MaxValueValidator, MinValueValidator
from django.db import models
from django.db.models import Q
from django.utils import timezone


class ExamCategory(models.Model):
    """Broad kind of exam, e.g. School, College, Competitive, Skill Assessment."""

    name = models.CharField(max_length=100, unique=True)
    slug = models.SlugField(max_length=100, unique=True)
    description = models.CharField(max_length=255, blank=True)
    icon = models.CharField(
        max_length=50, default="bi-journal-text",
        help_text="Bootstrap Icons class name, e.g. bi-mortarboard. See icons.getbootstrap.com",
    )
    order = models.PositiveIntegerField(default=0)

    class Meta:
        ordering = ["order", "name"]
        verbose_name_plural = "exam categories"

    def __str__(self):
        return self.name


class Subject(models.Model):
    name = models.CharField(max_length=100, unique=True)

    class Meta:
        ordering = ["name"]

    def __str__(self):
        return self.name


class Chapter(models.Model):
    """A chapter of a subject, e.g. "Plant Kingdom" in Class 11 Biology."""

    subject = models.ForeignKey(Subject, on_delete=models.CASCADE, related_name="chapters")
    name = models.CharField(max_length=200)
    order = models.PositiveIntegerField(default=0)

    class Meta:
        ordering = ["subject__name", "order", "name"]
        constraints = [
            models.UniqueConstraint(fields=["subject", "name"], name="unique_chapter_per_subject"),
        ]

    def __str__(self):
        return f"{self.subject} – {self.name}"


class Exam(models.Model):
    title = models.CharField(max_length=200)
    category = models.ForeignKey(
        ExamCategory, on_delete=models.PROTECT, related_name="exams", null=True,
    )
    subject = models.ForeignKey(Subject, on_delete=models.PROTECT, related_name="exams")
    chapter = models.ForeignKey(
        Chapter, on_delete=models.SET_NULL, related_name="exams", null=True, blank=True,
        help_text="Optional. The chapter this exam's question bank comes from.",
    )
    description = models.TextField(blank=True)
    duration = models.PositiveIntegerField(
        help_text="Duration in minutes",
        validators=[MinValueValidator(1)],
    )
    negative_marks = models.DecimalField(
        max_digits=4,
        decimal_places=2,
        default=Decimal("0"),
        validators=[MinValueValidator(Decimal("0"))],
        help_text="Marks deducted for each wrong answer (0 = no negative marking). "
                  "Unanswered questions are never penalised.",
    )
    pass_percentage = models.PositiveIntegerField(
        default=40,
        validators=[MaxValueValidator(100)],
        help_text="Minimum percentage needed to pass and receive a certificate.",
    )
    allow_retake = models.BooleanField(
        default=False,
        help_text="If off, each student can submit this exam only once.",
    )
    questions_per_attempt = models.PositiveIntegerField(
        null=True, blank=True, validators=[MinValueValidator(1)],
        help_text="How many questions each attempt draws at random from this exam's question bank. "
                  "Leave empty to use every approved question.",
    )
    shuffle_questions = models.BooleanField(
        default=True, help_text="Show the questions in a different random order in every attempt.",
    )
    shuffle_options = models.BooleanField(
        default=True, help_text="Show multiple-choice options in a different random order in every attempt.",
    )
    available_from = models.DateTimeField(
        null=True, blank=True, help_text="Leave empty to open the exam immediately.",
    )
    available_until = models.DateTimeField(
        null=True, blank=True,
        help_text="Leave empty to keep the exam open. Students who already started may finish.",
    )
    is_active = models.BooleanField(default=True)
    created_at = models.DateTimeField(auto_now_add=True)

    class Meta:
        ordering = ["-created_at"]

    def __str__(self):
        return self.title

    def clean(self):
        if self.chapter_id and self.subject_id and self.chapter.subject_id != self.subject_id:
            raise ValidationError({"chapter": "This chapter belongs to a different subject."})
        if self.available_from and self.available_until and self.available_until <= self.available_from:
            raise ValidationError({"available_until": "Must be later than 'available from'."})

    @staticmethod
    def open_filter(now=None):
        """Q object matching exams whose availability window includes ``now``."""
        now = now or timezone.now()
        return (
            (Q(available_from__isnull=True) | Q(available_from__lte=now))
            & (Q(available_until__isnull=True) | Q(available_until__gte=now))
        )

    @property
    def is_upcoming(self):
        return bool(self.available_from and self.available_from > timezone.now())

    def exam_questions(self):
        """Questions that can be drawn into an attempt (approved and auto-graded)."""
        return self.questions.filter(Question.exam_ready_q())

    @property
    def pool_size(self):
        return self.exam_questions().count()

    @property
    def attempt_question_count(self):
        """Number of questions each attempt shows."""
        pool = self.pool_size
        return min(pool, self.questions_per_attempt) if self.questions_per_attempt else pool

    @property
    def total_marks(self):
        """
        Marks available in one attempt. When an attempt draws a random subset
        and the questions carry different marks, this is None (it varies).
        """
        marks = list(self.exam_questions().values_list("marks", flat=True))
        count = self.attempt_question_count
        if count == len(marks):
            return sum(marks)
        if len(set(marks)) == 1:
            return marks[0] * count
        return None

    @property
    def revision_questions(self):
        """Approved questions with written answers, shown for revision rather than graded."""
        return self.questions.filter(
            is_approved=True, question_type__in=Question.REVISION_TYPES,
        )


def normalise_answer(text):
    """Lower-case, trim and collapse spaces so "  New  Delhi." matches "new delhi"."""
    text = " ".join(str(text).split()).casefold()
    return text.strip(" .,;:!?।\"'")


class Question(models.Model):
    class Type(models.TextChoices):
        MCQ = "mcq", "Multiple choice"
        TRUE_FALSE = "true_false", "True / False"
        FILL_BLANK = "fill_blank", "Fill in the blank"
        SHORT = "short", "Short answer"
        CONCEPTUAL = "conceptual", "Conceptual"

    class Difficulty(models.TextChoices):
        EASY = "easy", "Easy"
        MEDIUM = "medium", "Medium"
        HARD = "hard", "Hard"

    class Origin(models.TextChoices):
        MANUAL = "manual", "Typed in"
        IMPORT = "import", "Imported file"
        AI = "ai", "AI generated"

    CHOICE_TYPES = (Type.MCQ, Type.TRUE_FALSE)
    # Types the portal can mark on its own; only these appear in timed exams.
    AUTO_GRADED_TYPES = (Type.MCQ, Type.TRUE_FALSE, Type.FILL_BLANK)
    # Written-answer types: kept in the bank and shown on the revision page.
    REVISION_TYPES = (Type.SHORT, Type.CONCEPTUAL)

    exam = models.ForeignKey(Exam, on_delete=models.CASCADE, related_name="questions")
    question_type = models.CharField(max_length=20, choices=Type.choices, default=Type.MCQ)
    question_text = models.TextField()
    answer_text = models.TextField(
        blank=True,
        help_text="Fill in the blank: the accepted answer; separate alternatives with | "
                  "(e.g. New Delhi | Delhi). Short and conceptual: the model answer. "
                  "Multiple choice and True / False use the choices below instead.",
    )
    explanation = models.TextField(blank=True, help_text="Shown to students after they submit.")
    difficulty = models.CharField(max_length=10, choices=Difficulty.choices, default=Difficulty.MEDIUM)
    source_reference = models.CharField(
        max_length=200, blank=True, help_text="Where the answer is in the book, e.g. \"Page 34\".",
    )
    marks = models.PositiveIntegerField(default=1, validators=[MinValueValidator(1)])
    order = models.PositiveIntegerField(default=0, help_text="Lower numbers appear first.")
    is_approved = models.BooleanField(
        default=True,
        help_text="Only approved questions are used in exams. AI-generated questions start unapproved "
                  "so a teacher can check them first.",
    )
    origin = models.CharField(max_length=10, choices=Origin.choices, default=Origin.MANUAL)
    created_at = models.DateTimeField(auto_now_add=True, null=True)

    class Meta:
        ordering = ["order", "id"]

    def __str__(self):
        return self.question_text[:80]

    @staticmethod
    def exam_ready_q(prefix=""):
        """Q object for questions that may be drawn into an attempt."""
        return Q(**{f"{prefix}is_approved": True, f"{prefix}question_type__in": Question.AUTO_GRADED_TYPES})

    def clean(self):
        if self.question_type not in self.CHOICE_TYPES and not self.answer_text.strip():
            raise ValidationError({"answer_text": "Enter the answer for this type of question."})

    @property
    def uses_choices(self):
        return self.question_type in self.CHOICE_TYPES

    @property
    def is_auto_graded(self):
        return self.question_type in self.AUTO_GRADED_TYPES

    @property
    def accepted_answers(self):
        return [a.strip() for a in self.answer_text.split("|") if a.strip()]

    def is_text_answer_correct(self, text):
        given = normalise_answer(text)
        return bool(given) and any(given == normalise_answer(a) for a in self.accepted_answers)

    @property
    def correct_choice(self):
        return self.choices.filter(is_correct=True).first()


class Choice(models.Model):
    question = models.ForeignKey(Question, on_delete=models.CASCADE, related_name="choices")
    choice_text = models.CharField(max_length=300)
    is_correct = models.BooleanField(default=False)

    class Meta:
        ordering = ["id"]

    def __str__(self):
        return self.choice_text
