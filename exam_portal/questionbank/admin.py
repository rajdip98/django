from django.contrib import admin, messages
from django.shortcuts import redirect
from django.urls import reverse
from django.utils.html import format_html

from exams.models import Question

from .ai import start_in_background
from .models import GenerationJob, TranslationJob
from .translate import run_translation_job


@admin.register(GenerationJob)
class GenerationJobAdmin(admin.ModelAdmin):
    list_display = ("__str__", "exam", "status", "questions_created", "review_link", "created_at")
    list_filter = ("status", "exam__subject")
    list_select_related = ("exam",)
    actions = ["run_again"]
    change_form_template = "admin/questionbank/generationjob/change_form.html"
    add_fieldsets = [
        (None, {
            "fields": ["exam", "pdf"],
            "description": "Upload one chapter of the book. The AI reads it and writes questions with answers, "
                           "explanations, a difficulty level and the page each answer is on. The questions are "
                           "added to the exam unapproved: check them in the question list, fix any mistakes, "
                           "then approve them. Large jobs take several minutes; this page shows the progress.",
        }),
        ("How many questions of each type", {
            "fields": [("mcq_count", "true_false_count", "fill_blank_count"), ("short_count", "conceptual_count")],
        }),
        ("Options", {"fields": ["language", "instructions"]}),
    ]
    result_fields = ["status", "progress", "questions_created", "questions_skipped", "error",
                     "review_link", "created_by", "created_at", "finished_at"]

    def get_fieldsets(self, request, obj=None):
        if obj is None:
            return self.add_fieldsets
        return [
            ("Result", {"fields": self.result_fields}),
            ("Request", {"fields": ["exam", "pdf", "mcq_count", "true_false_count", "fill_blank_count",
                                    "short_count", "conceptual_count", "language", "instructions"]}),
        ]

    def get_readonly_fields(self, request, obj=None):
        if obj is None:
            return ()
        # A job is a record of what was asked and what happened: it is not edited.
        return [f.name for f in GenerationJob._meta.fields] + ["review_link"]

    def has_change_permission(self, request, obj=None):
        # A saved job is only viewed; "Run again" (a list action) is how it is changed.
        return obj is None and super().has_change_permission(request, obj)

    @admin.display(description="Review")
    def review_link(self, obj):
        waiting = obj.exam.questions.filter(origin=Question.Origin.AI, is_approved=False).count()
        if not waiting:
            return "–"
        url = reverse("admin:exams_question_changelist")
        return format_html(
            '<a href="{}?exam__id__exact={}&amp;origin__exact=ai&amp;is_approved__exact=0">{} waiting for review</a>',
            url, obj.exam_id, waiting,
        )

    def save_model(self, request, obj, form, change):
        if not change:
            obj.created_by = request.user
        super().save_model(request, obj, form, change)
        if not change:
            if start_in_background(obj):
                self.message_user(request, f"Generating {obj.total_requested} questions. This page updates "
                                           "itself; you can leave it and come back.", messages.INFO)
            else:
                self.message_user(request, "The job is waiting. Run `python manage.py generate_questions` "
                                           "on the server to process it.", messages.WARNING)

    def response_post_save_add(self, request, obj):
        # Show the job's progress page rather than the list.
        return redirect("admin:questionbank_generationjob_change", obj.pk)

    @admin.action(description="Run again (failed or stuck jobs)", permissions=["add"])
    def run_again(self, request, queryset):
        jobs = list(queryset.exclude(status=GenerationJob.Status.DONE))
        for job in jobs:
            job.status = GenerationJob.Status.PENDING
            job.error = ""
            job.save(update_fields=["status", "error"])
            start_in_background(job)
        self.message_user(request, f"{len(jobs)} job(s) started again. Questions already written are kept, "
                                   "so the counts may add up to more than you asked for.", messages.INFO)


@admin.register(TranslationJob)
class TranslationJobAdmin(admin.ModelAdmin):
    list_display = ("__str__", "status", "translated", "created_by", "created_at")
    list_filter = ("status", "language")
    list_select_related = ("exam",)
    change_form_template = "admin/questionbank/generationjob/change_form.html"
    add_fields = ["exam", "language", "overwrite", "approve"]

    def get_fields(self, request, obj=None):
        if obj is None:
            return self.add_fields
        return ["exam", "language", "overwrite", "approve", "status", "progress", "translated", "error", "created_by",
                "created_at", "finished_at"]

    def get_readonly_fields(self, request, obj=None):
        return self.get_fields(request, obj) if obj else ()

    def has_change_permission(self, request, obj=None):
        return obj is None and super().has_change_permission(request, obj)

    def get_changeform_initial_data(self, request):
        initial = super().get_changeform_initial_data(request)
        initial.setdefault("language", "bn")
        return initial

    def save_model(self, request, obj, form, change):
        if not change:
            obj.created_by = request.user
        super().save_model(request, obj, form, change)
        if not change:
            if start_in_background(obj, run_translation_job):
                self.message_user(request, "Translating. This page updates itself; you can leave it and "
                                           "come back.", messages.INFO)
            else:
                self.message_user(request, "The job is waiting. Run `python manage.py generate_questions` "
                                           "on the server to process it.", messages.WARNING)

    def response_post_save_add(self, request, obj):
        return redirect("admin:questionbank_translationjob_change", obj.pk)
