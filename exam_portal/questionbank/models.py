from django.conf import settings
from django.core.exceptions import ValidationError
from django.core.validators import FileExtensionValidator, MaxValueValidator
from django.db import models

from exams.models import Exam, Question


def validate_pdf(file):
    limit = settings.QUESTION_AI_MAX_PDF_MB
    if file.size > limit * 1024 * 1024:
        raise ValidationError(f"The PDF must be at most {limit} MB. Split a large book into one PDF per chapter.")
    head = file.read(5)
    file.seek(0)
    if head != b"%PDF-":
        raise ValidationError("This file is not a PDF.")


class GenerationJob(models.Model):
    """One request to have AI write questions for an exam from a chapter PDF."""

    class Status(models.TextChoices):
        PENDING = "pending", "Waiting to start"
        RUNNING = "running", "Generating…"
        DONE = "done", "Finished"
        FAILED = "failed", "Failed"

    # (question type, field holding how many to ask for)
    TYPE_FIELDS = [
        (Question.Type.MCQ, "mcq_count"),
        (Question.Type.TRUE_FALSE, "true_false_count"),
        (Question.Type.FILL_BLANK, "fill_blank_count"),
        (Question.Type.SHORT, "short_count"),
        (Question.Type.CONCEPTUAL, "conceptual_count"),
    ]

    exam = models.ForeignKey(
        Exam, on_delete=models.CASCADE, related_name="generation_jobs",
        help_text="The questions are added to this exam's question bank, waiting for review.",
    )
    pdf = models.FileField(
        "chapter PDF", upload_to="question_pdfs/%Y/%m/",
        validators=[FileExtensionValidator(["pdf"]), validate_pdf],
        help_text="One chapter of the book. Text-based PDFs work best; scanned pages are read too.",
    )
    mcq_count = models.PositiveIntegerField("multiple choice", default=100, validators=[MaxValueValidator(300)])
    true_false_count = models.PositiveIntegerField("true / false", default=50, validators=[MaxValueValidator(300)])
    fill_blank_count = models.PositiveIntegerField("fill in the blanks", default=50, validators=[MaxValueValidator(300)])
    short_count = models.PositiveIntegerField("short answer", default=50, validators=[MaxValueValidator(300)])
    conceptual_count = models.PositiveIntegerField("conceptual", default=50, validators=[MaxValueValidator(300)])
    language = models.CharField(
        max_length=50, default="Same as the PDF",
        help_text="Language of the questions, e.g. English or Bengali.",
    )
    instructions = models.TextField(
        "extra instructions", blank=True,
        help_text="Optional, e.g. \"Class 11 level. Focus on the classification of algae.\"",
    )

    status = models.CharField(max_length=10, choices=Status.choices, default=Status.PENDING)
    progress = models.CharField(max_length=200, blank=True)
    questions_created = models.PositiveIntegerField(default=0)
    questions_skipped = models.PositiveIntegerField(default=0)
    error = models.TextField(blank=True)
    created_by = models.ForeignKey(
        settings.AUTH_USER_MODEL, on_delete=models.SET_NULL, null=True, blank=True, related_name="+",
    )
    created_at = models.DateTimeField(auto_now_add=True)
    finished_at = models.DateTimeField(null=True, blank=True)

    class Meta:
        ordering = ["-created_at"]
        verbose_name = "AI question generation"
        verbose_name_plural = "AI question generation"

    def __str__(self):
        return f"{self.exam} – {self.pdf.name.rsplit('/', 1)[-1]}"

    def clean(self):
        if self.total_requested == 0:
            raise ValidationError("Ask for at least one question.")

    def requested_counts(self):
        return [(q_type, getattr(self, name)) for q_type, name in self.TYPE_FIELDS if getattr(self, name)]

    @property
    def total_requested(self):
        return sum(count for _, count in self.requested_counts())


class TranslationJob(models.Model):
    """One request to have AI translate an exam's questions into another language."""

    Status = GenerationJob.Status

    exam = models.ForeignKey(Exam, on_delete=models.CASCADE, related_name="translation_jobs")
    language = models.CharField(
        max_length=10, choices=settings.EXAM_LANGUAGES,
        help_text="Translate every question of the exam into this language.",
    )
    overwrite = models.BooleanField(
        "replace existing translations", default=False,
        help_text="Leave off to translate only questions that have no translation in this language yet.",
    )
    approve = models.BooleanField(
        "show the translations to students straight away", default=False,
        help_text="Leave off to check them first (Exams > Question translations, filter by exam).",
    )
    status = models.CharField(max_length=10, choices=Status.choices, default=Status.PENDING)
    progress = models.CharField(max_length=200, blank=True)
    translated = models.PositiveIntegerField(default=0)
    error = models.TextField(blank=True)
    created_by = models.ForeignKey(
        settings.AUTH_USER_MODEL, on_delete=models.SET_NULL, null=True, blank=True, related_name="+",
    )
    created_at = models.DateTimeField(auto_now_add=True)
    finished_at = models.DateTimeField(null=True, blank=True)

    class Meta:
        ordering = ["-created_at"]
        verbose_name = "AI translation"
        verbose_name_plural = "AI translation"

    def __str__(self):
        return f"{self.exam} → {self.get_language_display()}"

    def clean(self):
        if self.exam_id and self.language == self.exam.language:
            raise ValidationError({"language": "The exam is already written in this language."})
