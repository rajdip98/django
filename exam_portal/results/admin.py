from django.contrib import admin

from .models import Answer, Attempt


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
    list_filter = ("status", "exam__subject", "exam")
    search_fields = ("student__username", "student__email", "exam__title")
    readonly_fields = ("student", "exam", "status", "started_at", "submitted_at", "score",
                       "total_marks", "correct_count", "wrong_count", "unanswered_count")
    inlines = [AnswerInline]

    def has_add_permission(self, request):
        return False
