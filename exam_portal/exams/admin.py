from django import forms
from django.contrib import admin, messages
from django.core.exceptions import PermissionDenied, ValidationError
from django.db.models import Count, Q
from django.forms.models import BaseInlineFormSet
from django.http import HttpResponse
from django.shortcuts import get_object_or_404, redirect, render
from django.urls import path, reverse
from django.utils.html import format_html
from django.utils.safestring import mark_safe

from django.db import transaction

from portal.admin_tools import csv_export_action

from .models import Board, Chapter, Choice, Exam, ExamCategory, Question, QuestionTranslation, Subject


def format_html_join_safe(parts):
    """Join already-escaped HTML fragments."""
    return mark_safe("".join(str(p) for p in parts))


class ChoiceInlineFormSet(BaseInlineFormSet):
    """
    Multiple choice and True / False questions need at least two options and
    exactly one correct one. Other types are answered in text and take none.
    """

    def clean(self):
        super().clean()
        if any(self.errors):
            return
        kept = [
            f.cleaned_data for f in self.forms
            if f.cleaned_data and not f.cleaned_data.get("DELETE")
        ]
        if self.instance.question_type not in Question.CHOICE_TYPES:
            if kept:
                raise ValidationError("This type of question is answered in text: remove the choices "
                                      "and put the answer in the 'Answer text' field.")
            return
        if len(kept) < 2:
            raise ValidationError("Add at least two choices.")
        correct = sum(1 for c in kept if c.get("is_correct"))
        if correct != 1:
            raise ValidationError("Mark exactly one choice as correct.")


class ChoiceInline(admin.TabularInline):
    model = Choice
    formset = ChoiceInlineFormSet
    extra = 4


class TranslationInline(admin.StackedInline):
    model = QuestionTranslation
    extra = 0
    fields = ("language", "question_text", "choice_texts", "answer_text", "explanation", "is_approved",
              "created_by_ai")
    readonly_fields = ("created_by_ai",)


@admin.register(Question)
class QuestionAdmin(admin.ModelAdmin):
    list_display = ("short_text", "question_type", "difficulty", "exam", "marks", "is_approved", "origin")
    list_display_links = ("short_text",)
    list_editable = ("is_approved",)
    list_filter = ("is_approved", "question_type", "difficulty", "origin",
                   "exam__subject", "exam__chapter", "exam")
    list_per_page = 50
    list_select_related = ("exam",)
    search_fields = ("question_text", "answer_text")
    readonly_fields = ("origin",)
    actions = ["approve", "unapprove"]
    inlines = [ChoiceInline, TranslationInline]
    fieldsets = [
        (None, {"fields": ["exam", "question_type", "question_text", "answer_text", "explanation"]}),
        ("Details", {"fields": [("difficulty", "marks", "order"), "source_reference", ("is_approved", "origin")]}),
    ]

    @admin.display(description="Question", ordering="question_text")
    def short_text(self, obj):
        return obj.question_text if len(obj.question_text) <= 90 else obj.question_text[:90] + "…"

    @admin.action(description="Approve selected questions (use them in exams)")
    def approve(self, request, queryset):
        updated = queryset.update(is_approved=True)
        self.message_user(request, f"{updated} question(s) approved.", messages.SUCCESS)

    @admin.action(description="Unapprove selected questions (keep them out of exams)")
    def unapprove(self, request, queryset):
        updated = queryset.update(is_approved=False)
        self.message_user(request, f"{updated} question(s) taken out of exams.", messages.SUCCESS)


class ImportQuestionsForm(forms.Form):
    file = forms.FileField(help_text="A .csv or .json file, at most 5 MB.")
    approve = forms.BooleanField(
        required=False, label="Approve the questions now",
        help_text="Leave unticked to check them first in the question list.",
    )

    def clean_file(self):
        f = self.cleaned_data["file"]
        if f.size > 5 * 1024 * 1024:
            raise ValidationError("The file must be at most 5 MB.")
        return f


@admin.register(Exam)
class ExamAdmin(admin.ModelAdmin):
    list_display = ("title", "category", "board", "class_level", "subject", "chapter", "duration", "fee",
                    "question_bank_count", "questions_per_attempt", "available_from", "available_until",
                    "is_active")
    list_filter = ("category", "board", "class_level", "subject", "language", "is_active")
    list_editable = ("is_active",)
    search_fields = ("title", "subject__name", "chapter__name")
    readonly_fields = ("question_bank",)
    actions = ["publish", "close", "duplicate", "download_results"]
    fieldsets = [
        (None, {"fields": ["title", "category", ("board", "class_level"), "subject", "chapter", "description",
                           "language", "is_active"]}),
        ("Question bank", {"fields": ["question_bank"]}),
        ("Question paper", {
            "fields": ["questions_per_attempt", "shuffle_questions", "shuffle_options"],
            "description": "Each attempt draws its questions at random from the approved multiple choice, "
                           "true / false and fill-in-the-blank questions of this exam. Short and conceptual "
                           "questions are shown to students on a revision page instead.",
        }),
        ("Rules", {"fields": ["duration", "fee", "negative_marks", "pass_percentage", "allow_retake"]}),
        ("Schedule", {"fields": ["available_from", "available_until"],
                      "description": "Optional. Students can only start the exam inside this window."}),
    ]

    def get_queryset(self, request):
        return super().get_queryset(request).select_related("category", "subject", "chapter", "board").annotate(
            bank_count=Count("questions"),
            ready_count=Count("questions", filter=Question.exam_ready_q("questions__")),
        )

    @admin.action(description="Publish selected exams (students can see and start them)", permissions=["change"])
    def publish(self, request, queryset):
        ready = [e for e in queryset if e.ready_count]
        Exam.objects.filter(pk__in=[e.pk for e in ready]).update(is_active=True)
        self.message_user(request, f"Published {len(ready)} exam(s).", messages.SUCCESS)
        empty = [e.title for e in queryset if not e.ready_count]
        if empty:
            self.message_user(request, "Not published, no approved questions yet: " + ", ".join(empty),
                              messages.WARNING)

    @admin.action(description="Close selected exams (hide them from students)", permissions=["change"])
    def close(self, request, queryset):
        n = queryset.update(is_active=False)
        self.message_user(request, f"Closed {n} exam(s). Results and attempts are kept.", messages.SUCCESS)

    @admin.action(description="Duplicate selected exams with their questions (copies are hidden)",
                  permissions=["add"])
    def duplicate(self, request, queryset):
        for exam in queryset:
            with transaction.atomic():
                questions = list(exam.questions.prefetch_related("choices", "translations"))
                copy = Exam.objects.get(pk=exam.pk)
                copy.pk, copy.id, copy.is_active, copy.title = None, None, False, f"{exam.title} (copy)"[:200]
                copy.save()
                for q in questions:
                    choices, translations = list(q.choices.all()), list(q.translations.all())
                    q.pk, q.id, q.exam = None, None, copy
                    q.save()
                    id_map = {}
                    for c in choices:
                        old = c.pk
                        c.pk, c.id, c.question = None, None, q
                        c.save()
                        id_map[str(old)] = str(c.pk)
                    for t in translations:
                        t.pk, t.id, t.question = None, None, q
                        t.choice_texts = {id_map.get(k, k): v for k, v in (t.choice_texts or {}).items()}
                        t.save()
        self.message_user(request, f"Duplicated {queryset.count()} exam(s). The copies are hidden until you "
                                   "publish them.", messages.SUCCESS)

    @admin.action(description="Download results of selected exams (CSV)", permissions=["view"])
    def download_results(self, request, queryset):
        from results.admin import ATTEMPT_COLUMNS
        from results.models import Attempt

        attempts = (Attempt.objects.filter(exam__in=queryset).exclude(status=Attempt.Status.IN_PROGRESS)
                    .select_related("student", "exam").order_by("exam__title", "-score"))
        return csv_export_action("exam-results", ATTEMPT_COLUMNS)(self, request, attempts)

    @admin.display(description="Questions (ready / all)", ordering="bank_count")
    def question_bank_count(self, obj):
        return f"{obj.ready_count} / {obj.bank_count}"

    @admin.display(description="Questions")
    def question_bank(self, obj):
        if not obj.pk:
            return "Save the exam first, then add questions."
        counts = obj.questions.aggregate(
            total=Count("id"),
            ready=Count("id", filter=Question.exam_ready_q()),
            waiting=Count("id", filter=Q(is_approved=False)),
            revision=Count("id", filter=Q(is_approved=True, question_type__in=Question.REVISION_TYPES)),
        )
        changelist = reverse("admin:exams_question_changelist")
        return format_html(
            '<p><strong>{}</strong> question(s): {} ready for exams, {} for revision, '
            '<strong>{}</strong> waiting for review.</p>'
            '<p><a class="button" href="{}?exam__id__exact={}">Open the question bank</a> '
            '<a class="button" href="{}?exam__id__exact={}&amp;is_approved__exact=0">Review waiting questions</a> '
            '<a class="button" href="{}?exam={}">Add a question</a> '
            '<a class="button" href="{}">Import a file</a> '
            '<a class="button" href="{}?exam={}">Generate with AI from a PDF</a> '
            '<a class="button" href="{}?exam={}">Translate with AI</a></p>'
            '<p>Languages: {}</p>',
            counts["total"], counts["ready"], counts["revision"], counts["waiting"],
            changelist, obj.pk, changelist, obj.pk,
            reverse("admin:exams_question_add"), obj.pk,
            reverse("admin:exams_exam_import_questions", args=[obj.pk]),
            reverse("admin:questionbank_generationjob_add"), obj.pk,
            reverse("admin:questionbank_translationjob_add"), obj.pk,
            ", ".join(name for _, name in obj.language_choices()),
        )

    # ---- importing a file ------------------------------------------------
    def get_urls(self):
        return [
            path("import-questions/sample.csv", self.admin_site.admin_view(self.sample_csv_view),
                 name="exams_exam_import_sample"),
            path("<int:object_id>/import-questions/", self.admin_site.admin_view(self.import_questions_view),
                 name="exams_exam_import_questions"),
        ] + super().get_urls()

    def sample_csv_view(self, request):
        from questionbank.importer import sample_csv

        response = HttpResponse(sample_csv(), content_type="text/csv; charset=utf-8")
        response["Content-Disposition"] = 'attachment; filename="questions-sample.csv"'
        return response

    def import_questions_view(self, request, object_id):
        from questionbank.importer import ImportFileError, import_items, read_file

        exam = get_object_or_404(Exam, pk=object_id)
        if not (self.has_change_permission(request, exam) and request.user.has_perm("exams.add_question")):
            raise PermissionDenied
        result = None
        form = ImportQuestionsForm(request.POST or None, request.FILES or None)
        if request.method == "POST" and form.is_valid():
            upload = form.cleaned_data["file"]
            try:
                items = read_file(upload.name, upload.read())
            except ImportFileError as exc:
                form.add_error("file", str(exc))
            else:
                result = import_items(exam, items, approved=form.cleaned_data["approve"])
                level = messages.SUCCESS if result.created else messages.WARNING
                self.message_user(request, f"{exam}: {result.summary}.", level)
                if not result.skipped:
                    return redirect("admin:exams_exam_change", exam.pk)
        return render(request, "admin/exams/exam/import_questions.html", {
            **self.admin_site.each_context(request),
            "opts": self.model._meta,
            "original": exam,
            "title": f"Import questions into “{exam}”",
            "form": form,
            "result": result,
        })


@admin.register(QuestionTranslation)
class QuestionTranslationAdmin(admin.ModelAdmin):
    list_display = ("short_text", "language", "question_exam", "is_approved", "created_by_ai", "updated_at")
    list_editable = ("is_approved",)
    list_filter = ("is_approved", "language", "created_by_ai", "question__exam")
    list_select_related = ("question__exam",)
    search_fields = ("question_text", "question__question_text")
    raw_id_fields = ("question",)
    actions = ["approve"]
    readonly_fields = ("created_by_ai", "original")
    fields = ("question", "original", "language", "question_text", "choice_texts", "answer_text", "explanation",
              "is_approved", "created_by_ai")

    @admin.display(description="Translation")
    def short_text(self, obj):
        return obj.question_text if len(obj.question_text) <= 80 else obj.question_text[:80] + "…"

    @admin.display(description="Exam", ordering="question__exam__title")
    def question_exam(self, obj):
        return obj.question.exam

    @admin.display(description="Original question and options")
    def original(self, obj):
        if not obj.pk:
            return "–"
        q = obj.question
        rows = [format_html("<p><strong>{}</strong></p>", q.question_text)]
        for c in q.choices.all():
            rows.append(format_html("<div>#{}: {}{}</div>", c.id, c.choice_text, " ✔" if c.is_correct else ""))
        if q.answer_text:
            rows.append(format_html("<div>Answer: {}</div>", q.answer_text))
        return format_html_join_safe(rows)

    @admin.action(description="Approve selected translations (show them to students)")
    def approve(self, request, queryset):
        updated = queryset.update(is_approved=True)
        self.message_user(request, f"{updated} translation(s) approved.", messages.SUCCESS)


@admin.register(Board)
class BoardAdmin(admin.ModelAdmin):
    list_display = ("name", "code", "full_name", "order")
    list_editable = ("order",)
    prepopulated_fields = {"code": ("name",)}


@admin.register(Subject)
class SubjectAdmin(admin.ModelAdmin):
    search_fields = ("name",)


@admin.register(Chapter)
class ChapterAdmin(admin.ModelAdmin):
    list_display = ("name", "subject", "order")
    list_filter = ("subject",)
    list_editable = ("order",)
    search_fields = ("name", "subject__name")


@admin.register(ExamCategory)
class ExamCategoryAdmin(admin.ModelAdmin):
    list_display = ("name", "slug", "order", "exam_count")
    list_editable = ("order",)
    prepopulated_fields = {"slug": ("name",)}

    @admin.display(description="Exams")
    def exam_count(self, obj):
        return obj.exams.count()
