from django.contrib import admin

from .models import Notice, Notification, SiteSettings


@admin.register(SiteSettings)
class SiteSettingsAdmin(admin.ModelAdmin):
    fieldsets = [
        ("Website", {"fields": ["maintenance_mode", "maintenance_message", "registration_open"]}),
        ("Staff security", {"fields": ["require_staff_2fa"]}),
    ]

    def has_add_permission(self, request):
        return not SiteSettings.objects.exists()

    def has_delete_permission(self, request, obj=None):
        return False

    def has_module_permission(self, request):
        return request.user.is_superuser

    def has_view_permission(self, request, obj=None):
        return request.user.is_superuser

    def has_change_permission(self, request, obj=None):
        return request.user.is_superuser

    def changelist_view(self, request, extra_context=None):
        from django.shortcuts import redirect

        obj = SiteSettings.get()
        return redirect("admin:portal_sitesettings_change", obj.pk)


@admin.register(Notice)
class NoticeAdmin(admin.ModelAdmin):
    list_display = ("title", "board", "class_level", "is_published", "starts_at", "ends_at", "created_by",
                    "created_by_ai", "created_at")
    list_filter = ("is_published", "board", "class_level", "created_by_ai")
    list_editable = ("is_published",)
    search_fields = ("title", "body")
    readonly_fields = ("created_by", "created_by_ai")

    def save_model(self, request, obj, form, change):
        if not change:
            obj.created_by = request.user
        super().save_model(request, obj, form, change)


@admin.register(Notification)
class NotificationAdmin(admin.ModelAdmin):
    list_display = ("title", "user", "is_read", "created_at")
    list_filter = ("is_read", "created_at")
    search_fields = ("title", "user__username")
    raw_id_fields = ("user",)
