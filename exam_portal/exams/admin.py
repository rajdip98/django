from django.contrib import admin
from django.core.exceptions import ValidationError
from django.forms.models import BaseInlineFormSet
from django.urls import reverse
from django.utils.html import format_html

from .models import Choice, Exam, ExamCategory, Question, Subject


class ChoiceInlineFormSet(BaseInlineFormSet):
    """Every question must have at least two options and exactly one correct one."""

    def clean(self):
        super().clean()
        if any(self.errors):
            return
        kept = [
            f.cleaned_data for f in self.forms
            if f.cleaned_data and not f.cleaned_data.get("DELETE")
        ]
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
    list_display = ("question_text", "exam", "marks", "order")
    list_filter = ("exam__subject", "exam")
    search_fields = ("question_text",)
    inlines = [ChoiceInline]


class QuestionInline(admin.TabularInline):
    model = Question
    fields = ("question_text", "marks", "order", "edit_choices")
    readonly_fields = ("edit_choices",)
    extra = 0
    show_change_link = True

    @admin.display(description="Choices")
    def edit_choices(self, obj):
        if not obj.pk:
            return "Save first, then add choices"
        url = reverse("admin:exams_question_change", args=[obj.pk])
        return format_html('<a href="{}">{} choices – edit</a>', url, obj.choices.count())


@admin.register(Exam)
class ExamAdmin(admin.ModelAdmin):
    list_display = ("title", "category", "subject", "duration", "question_count", "total_marks",
                    "negative_marks", "available_from", "available_until", "is_active")
    list_filter = ("category", "subject", "is_active")
    list_editable = ("is_active",)
    search_fields = ("title",)
    inlines = [QuestionInline]
    fieldsets = [
        (None, {"fields": ["title", "category", "subject", "description", "is_active"]}),
        ("Rules", {"fields": ["duration", "negative_marks", "pass_percentage", "allow_retake"]}),
        ("Schedule", {"fields": ["available_from", "available_until"],
                      "description": "Optional. Students can only start the exam inside this window."}),
    ]

    @admin.display(description="Questions")
    def question_count(self, obj):
        return obj.questions.count()


@admin.register(Subject)
class SubjectAdmin(admin.ModelAdmin):
    search_fields = ("name",)


@admin.register(ExamCategory)
class ExamCategoryAdmin(admin.ModelAdmin):
    list_display = ("name", "slug", "order", "exam_count")
    list_editable = ("order",)
    prepopulated_fields = {"slug": ("name",)}

    @admin.display(description="Exams")
    def exam_count(self, obj):
        return obj.exams.count()
