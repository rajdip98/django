from decimal import Decimal

from django.core.exceptions import ValidationError
from django.core.validators import MaxValueValidator, MinValueValidator
from django.db import models
from django.db.models import Q, Sum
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


class Exam(models.Model):
    title = models.CharField(max_length=200)
    category = models.ForeignKey(
        ExamCategory, on_delete=models.PROTECT, related_name="exams", null=True,
    )
    subject = models.ForeignKey(Subject, on_delete=models.PROTECT, related_name="exams")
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

    @property
    def total_marks(self):
        return self.questions.aggregate(total=Sum("marks"))["total"] or 0

    @property
    def pass_marks(self):
        return Decimal(self.total_marks) * self.pass_percentage / 100


class Question(models.Model):
    exam = models.ForeignKey(Exam, on_delete=models.CASCADE, related_name="questions")
    question_text = models.TextField()
    marks = models.PositiveIntegerField(default=1, validators=[MinValueValidator(1)])
    order = models.PositiveIntegerField(default=0, help_text="Lower numbers appear first.")

    class Meta:
        ordering = ["order", "id"]

    def __str__(self):
        return self.question_text[:80]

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
