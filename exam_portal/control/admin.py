from django.contrib import admin

from .models import AIAction, ControlEvent, ControlSettings, Conversation, ScheduledTask


class SuperuserOnly:
    def has_module_permission(self, request):
        return request.user.is_active and request.user.is_superuser

    def has_view_permission(self, request, obj=None):
        return request.user.is_active and request.user.is_superuser


class ReadOnly(SuperuserOnly):
    def has_add_permission(self, request):
        return False

    def has_change_permission(self, request, obj=None):
        return False

    def has_delete_permission(self, request, obj=None):
        return False


@admin.register(AIAction)
class AIActionAdmin(ReadOnly, admin.ModelAdmin):
    list_display = ("id", "created_at", "summary", "risk", "status", "requested_by", "decided_by", "executed_at")
    list_filter = ("status", "risk", "tool")
    search_fields = ("summary", "result", "tool")
    readonly_fields = [f.name for f in AIAction._meta.fields]
    date_hierarchy = "created_at"


@admin.register(ControlEvent)
class ControlEventAdmin(ReadOnly, admin.ModelAdmin):
    list_display = ("created_at", "user", "description")
    search_fields = ("description",)


@admin.register(Conversation)
class ConversationAdmin(ReadOnly, admin.ModelAdmin):
    list_display = ("id", "title", "source", "user", "updated_at", "is_busy")
    list_filter = ("source",)
    exclude = ("messages",)
    readonly_fields = ("title", "source", "user", "scheduled_task", "is_busy", "error", "created_at", "updated_at")

    def has_delete_permission(self, request, obj=None):
        return request.user.is_superuser


@admin.register(ScheduledTask)
class ScheduledTaskAdmin(SuperuserOnly, admin.ModelAdmin):
    list_display = ("run_at", "instruction", "enabled", "created_by", "created_by_ai", "last_run_at")
    list_filter = ("enabled",)
    readonly_fields = ("created_by", "created_by_ai", "last_run_at", "created_at")

    def has_add_permission(self, request):
        return request.user.is_superuser

    def has_change_permission(self, request, obj=None):
        return request.user.is_superuser

    def has_delete_permission(self, request, obj=None):
        return request.user.is_superuser

    def save_model(self, request, obj, form, change):
        if not change:
            obj.created_by = request.user
        super().save_model(request, obj, form, change)


@admin.register(ControlSettings)
class ControlSettingsAdmin(ReadOnly, admin.ModelAdmin):
    """Shown for reference; change these in the control centre so the change is logged."""
    list_display = ("__str__", "mode", "ai_paused", "ai_access_revoked", "updated_by", "updated_at")
