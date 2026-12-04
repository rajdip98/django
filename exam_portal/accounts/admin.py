from django.contrib import admin
from django.contrib.auth.admin import UserAdmin
from django.contrib.auth.models import User

from .models import Profile


class ProfileInline(admin.StackedInline):
    model = Profile
    can_delete = False


class UserWithProfileAdmin(UserAdmin):
    inlines = [ProfileInline]
    list_display = ("username", "email", "first_name", "last_name", "learner_type", "is_staff")
    list_filter = UserAdmin.list_filter + ("profile__learner_type",)

    @admin.display(description="Learner type", ordering="profile__learner_type")
    def learner_type(self, obj):
        profile = getattr(obj, "profile", None)
        return profile.get_learner_type_display() if profile else "–"


admin.site.unregister(User)
admin.site.register(User, UserWithProfileAdmin)
