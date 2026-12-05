from django.contrib import admin
from django.contrib.auth.admin import UserAdmin
from django.contrib.auth.models import User

from .models import LoginEvent, Profile


class ProfileInline(admin.StackedInline):
    model = Profile
    can_delete = False

    def get_readonly_fields(self, request, obj=None):
        # Only a super admin decides whether Google sign-in may open the admin.
        if not request.user.is_superuser:
            return ("google_admin_login_allowed",)
        return ()


class UserWithProfileAdmin(UserAdmin):
    inlines = [ProfileInline]
    list_display = ("username", "email", "first_name", "last_name", "learner_type", "board", "is_staff",
                    "is_active")
    list_filter = UserAdmin.list_filter + ("profile__learner_type", "profile__board", "profile__class_level")
    list_select_related = ("profile", "profile__board")

    @admin.display(description="Learner type", ordering="profile__learner_type")
    def learner_type(self, obj):
        profile = getattr(obj, "profile", None)
        return profile.get_learner_type_display() if profile else "–"

    @admin.display(description="Board", ordering="profile__board__name")
    def board(self, obj):
        profile = getattr(obj, "profile", None)
        return profile.board if profile and profile.board else "–"


@admin.register(LoginEvent)
class LoginEventAdmin(admin.ModelAdmin):
    list_display = ("created_at", "user", "identifier", "method", "success", "ip_address")
    list_filter = ("success", "method", "created_at")
    search_fields = ("user__username", "user__email", "identifier", "ip_address")
    date_hierarchy = "created_at"

    def has_add_permission(self, request):
        return False

    def has_change_permission(self, request, obj=None):
        return False


admin.site.unregister(User)
admin.site.register(User, UserWithProfileAdmin)
