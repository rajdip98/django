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
    list_display = ("__str__", "exam", "mode", "status", "questions_created", "review_link", "created_at")
    list_filter = ("status", "mode", "exam__subject")
    radio_fields = {"mode": admin.VERTICAL}
    list_select_related = ("exam",)
    actions = ["run_again"]
    change_form_template = "admin/questionbank/generationjob/change_form.html"
    add_fieldsets = [
        (None, {
            "fields": ["exam", "mode", "pdf"],
            "description": "Upload a PDF and choose what is in it. <b>A chapter or notes</b>: the AI writes new "
                           "questions with answers, explanations, a difficulty level and the page each answer is "
                           "on. <b>A question paper</b>: every question in it is copied into the exam, with the "
                           "answer from its answer key (the AI works out answers the paper does not give). "
                           "Students see the questions once they are approved (or straight away, if you tick "
                           "that below). Large PDFs take several minutes; this page shows the progress.",
        }),
        ("How many questions of each type (only for “Write new questions”)", {
            "fields": [("mcq_count", "true_false_count", "fill_blank_count"), ("short_count", "conceptual_count")],
            "description": "Timed exams use multiple-choice and true/false questions, which the portal marks "
                           "by itself. The other types are for practice and printed papers.",
        }),
        ("Options", {"fields": ["language", "instructions", "approve"]}),
    ]
    result_fields = ["status", "progress", "questions_created", "questions_skipped", "error",
                     "review_link", "created_by", "created_at", "finished_at"]

    def get_fieldsets(self, request, obj=None):
        if obj is None:
            return self.add_fieldsets
        return [
            ("Result", {"fields": self.result_fields}),
            ("Request", {"fields": ["exam", "mode", "pdf", "mcq_count", "true_false_count", "fill_blank_count",
                                    "short_count", "conceptual_count", "language", "instructions", "approve"]}),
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
        url = reverse("admin:exams_question_changelist")
        waiting = obj.exam.questions.filter(
            origin__in=[Question.Origin.AI, Question.Origin.IMPORT], is_approved=False).count()
        if not waiting:
            if not obj.questions_created:
                return "–"
            return format_html('<a href="{}?exam__id__exact={}">See the exam’s questions</a>', url, obj.exam_id)
        return format_html(
            '<a href="{}?exam__id__exact={}&amp;is_approved__exact=0">{} waiting for review</a>',
            url, obj.exam_id, waiting,
        )

    def save_model(self, request, obj, form, change):
        if not change:
            obj.created_by = request.user
        super().save_model(request, obj, form, change)
        if not change:
            if start_in_background(obj):
                what = ("Copying the questions of the paper" if obj.is_extract
                        else f"Generating {obj.total_requested} questions")
                self.message_user(request, f"{what}. This page updates itself; you can leave it and come back.",
                                  messages.INFO)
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
