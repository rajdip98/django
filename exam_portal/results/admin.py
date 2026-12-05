from django.contrib import admin

from portal.admin_tools import csv_export_action

from .models import Answer, Attempt

ATTEMPT_COLUMNS = [
    ("Student", lambda a: a.student.username), ("Name", lambda a: a.student.get_full_name()),
    ("Email", lambda a: a.student.email), ("Exam", lambda a: a.exam.title), ("Status", lambda a: a.get_status_display()),
    ("Score", lambda a: a.score), ("Out of", lambda a: a.total_marks), ("Percent", lambda a: a.percentage),
    ("Passed", lambda a: "yes" if a.passed else "no"), ("Correct", lambda a: a.correct_count),
    ("Wrong", lambda a: a.wrong_count), ("Unanswered", lambda a: a.unanswered_count),
    ("Language", lambda a: a.language), ("Started", lambda a: a.started_at), ("Submitted", lambda a: a.submitted_at),
]


class AnswerInline(admin.TabularInline):
    model = Answer
    extra = 0
    can_delete = False
    readonly_fields = ("question", "selected_choice", "is_correct", "marks_awarded")

    def has_add_permission(self, request, obj=None):
        return False


@admin.register(Attempt)
class AttemptAdmin(admin.ModelAdmin):
    list_display = ("student", "exam", "status", "score", "total_marks", "percentage",
                    "started_at", "submitted_at")
    list_filter = ("status", "exam__board", "exam__class_level", "exam__subject", "exam", "submitted_at")
    date_hierarchy = "started_at"
    list_select_related = ("student", "exam")
    actions = [csv_export_action("results", ATTEMPT_COLUMNS, "Download selected results as a spreadsheet (CSV)")]
    search_fields = ("student__username", "student__email", "exam__title")
    readonly_fields = ("student", "exam", "status", "started_at", "submitted_at", "score",
                       "total_marks", "correct_count", "wrong_count", "unanswered_count")
    inlines = [AnswerInline]

    def has_add_permission(self, request):
        return False
