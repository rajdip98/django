from decimal import Decimal

from django.conf import settings
from django.core.exceptions import ValidationError
from django.core.validators import MaxValueValidator, MinValueValidator
from django.db import models
from django.db.models import Q
from django.utils import timezone

from accounts.models import CLASS_LEVELS

LANGUAGE_NAMES = dict(settings.EXAM_LANGUAGES)


def language_name(code):
    return LANGUAGE_NAMES.get(code, code)


class Board(models.Model):
    """An education board, e.g. CBSE or TBSE (Tripura Board of Secondary Education)."""

    code = models.SlugField(max_length=20, unique=True, help_text="Short name, e.g. cbse or tbse.")
    name = models.CharField(max_length=30, unique=True, help_text="Shown to students, e.g. CBSE.")
    full_name = models.CharField(max_length=200, blank=True)
    order = models.PositiveIntegerField(default=0)

    class Meta:
        ordering = ["order", "name"]

    def __str__(self):
        return self.name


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
    board = models.ForeignKey(
        Board, on_delete=models.PROTECT, related_name="exams", null=True, blank=True,
        help_text="School exams: the board whose syllabus this follows. Leave empty for other exams.",
    )
    class_level = models.PositiveSmallIntegerField("Class", null=True, blank=True, choices=CLASS_LEVELS)
    subject = models.ForeignKey(Subject, on_delete=models.PROTECT, related_name="exams")
    chapter = models.ForeignKey(
        Chapter, on_delete=models.SET_NULL, related_name="exams", null=True, blank=True,
        help_text="Optional. The chapter this exam's question bank comes from.",
    )
    description = models.TextField(blank=True)
    language = models.CharField(
        max_length=10, choices=settings.EXAM_LANGUAGES, default="en",
        help_text="The language the questions are written in. Add translations to offer more languages.",
    )
    fee = models.DecimalField(
        "Fee (₹)", max_digits=8, decimal_places=2, default=Decimal("0"),
        validators=[MinValueValidator(Decimal("0"))],
        help_text="Paid from the student's wallet each time they start the exam. 0 = free.",
    )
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

    @property
    def is_free(self):
        return not self.fee

    def available_languages(self):
        """Codes of the languages this exam can be taken in, the original first."""
        codes = set(
            QuestionTranslation.objects.filter(question__exam=self, is_approved=True)
            .values_list("language", flat=True).distinct()
        )
        codes.discard(self.language)
        ordered = [code for code, _ in settings.EXAM_LANGUAGES if code in codes]
        return [self.language] + ordered

    def language_choices(self):
        return [(code, language_name(code)) for code in self.available_languages()]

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
        """The answer and its alternatives, in the original language and every translation."""
        texts = [self.answer_text] + [t.answer_text for t in self.translations.all() if t.is_approved]
        answers = []
        for text in texts:
            for a in text.split("|"):
                if a.strip() and a.strip() not in answers:
                    answers.append(a.strip())
        return answers

    def translation(self, language):
        """The QuestionTranslation for ``language``, or None (uses prefetched translations)."""
        for t in self.translations.all():
            if t.language == language and t.is_approved:
                return t
        return None

    def localise(self, language):
        """
        Put the text in ``language`` on this object (falling back to the original
        wording for anything not translated): ``display_text``,
        ``display_explanation``, ``display_answer`` and ``display_text`` on each
        of ``ordered_choices`` (or the choices).
        """
        t = self.translation(language) if language else None
        self.display_text = (t and t.question_text) or self.question_text
        self.display_explanation = (t and t.explanation) or self.explanation
        self.display_answer = (t and t.answer_text) or self.answer_text
        choice_texts = (t.choice_texts if t else None) or {}
        for c in getattr(self, "ordered_choices", None) or self.choices.all():
            c.display_text = choice_texts.get(str(c.id)) or c.choice_text
        return self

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


class QuestionTranslation(models.Model):
    """The same question in another language. Choices keep their ids, so answers and marking do not change."""

    question = models.ForeignKey(Question, on_delete=models.CASCADE, related_name="translations")
    language = models.CharField(max_length=10, choices=settings.EXAM_LANGUAGES)
    question_text = models.TextField()
    choice_texts = models.JSONField(
        default=dict, blank=True,
        help_text='Multiple choice and true/false: the translated options keyed by choice id, '
                  'e.g. {"12": "নতুন দিল্লি", "13": "কলকাতা"}.',
    )
    answer_text = models.TextField(
        blank=True,
        help_text="Fill in the blank: answers in this language (also accepted when marking). "
                  "Short and conceptual: the model answer.",
    )
    explanation = models.TextField(blank=True)
    is_approved = models.BooleanField(
        default=True, help_text="Only approved translations are shown to students. AI translations start "
                                "unapproved unless the teacher approved them when starting the job.",
    )
    created_by_ai = models.BooleanField(default=False)
    updated_at = models.DateTimeField(auto_now=True)

    class Meta:
        ordering = ["language"]
        constraints = [
            models.UniqueConstraint(fields=["question", "language"], name="one_translation_per_language"),
        ]

    def __str__(self):
        return f"{self.question} [{self.language}]"

    def clean(self):
        if self.question_id and self.language == self.question.exam.language:
            raise ValidationError({"language": "This is the exam's own language; edit the question instead."})
        if self.choice_texts and not isinstance(self.choice_texts, dict):
            raise ValidationError({"choice_texts": "Use an object that maps choice ids to text."})
