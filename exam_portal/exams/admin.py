from django import forms
from django.contrib import admin, messages
from django.core.exceptions import PermissionDenied, ValidationError
from django.db.models import Count, Q
from django.forms.models import BaseInlineFormSet
from django.http import HttpResponse
from django.shortcuts import get_object_or_404, redirect, render
from django.urls import path, reverse
from django.utils.html import format_html

from .models import Chapter, Choice, Exam, ExamCategory, Question, Subject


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
    inlines = [ChoiceInline]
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
    list_display = ("title", "category", "subject", "chapter", "duration", "question_bank_count",
                    "questions_per_attempt", "negative_marks", "available_from", "available_until",
                    "is_active")
    list_filter = ("category", "subject", "is_active")
    list_editable = ("is_active",)
    search_fields = ("title",)
    readonly_fields = ("question_bank",)
    fieldsets = [
        (None, {"fields": ["title", "category", "subject", "chapter", "description", "is_active"]}),
        ("Question bank", {"fields": ["question_bank"]}),
        ("Question paper", {
            "fields": ["questions_per_attempt", "shuffle_questions", "shuffle_options"],
            "description": "Each attempt draws its questions at random from the approved multiple choice, "
                           "true / false and fill-in-the-blank questions of this exam. Short and conceptual "
                           "questions are shown to students on a revision page instead.",
        }),
        ("Rules", {"fields": ["duration", "negative_marks", "pass_percentage", "allow_retake"]}),
        ("Schedule", {"fields": ["available_from", "available_until"],
                      "description": "Optional. Students can only start the exam inside this window."}),
    ]

    def get_queryset(self, request):
        return super().get_queryset(request).select_related("category", "subject", "chapter").annotate(
            bank_count=Count("questions"),
            ready_count=Count("questions", filter=Question.exam_ready_q("questions__")),
        )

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
            '<a class="button" href="{}?exam={}">Generate with AI from a PDF</a></p>',
            counts["total"], counts["ready"], counts["revision"], counts["waiting"],
            changelist, obj.pk, changelist, obj.pk,
            reverse("admin:exams_question_add"), obj.pk,
            reverse("admin:exams_exam_import_questions", args=[obj.pk]),
            reverse("admin:questionbank_generationjob_add"), obj.pk,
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
