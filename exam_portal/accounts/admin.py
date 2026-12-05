from django.contrib import admin, messages
from django.contrib.auth.admin import UserAdmin
from django.contrib.auth.models import User
from django.urls import reverse
from django.utils.html import format_html

from portal.admin_tools import csv_export_action

from .models import LoginEvent, Profile


def _profile(user, attr):
    profile = getattr(user, "profile", None)
    value = getattr(profile, attr, None) if profile else None
    return value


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
    list_display = ("username", "email", "first_name", "last_name", "learner_type", "board", "class_level",
                    "wallet_balance", "date_joined", "is_staff", "is_active", "password_link")
    list_filter = UserAdmin.list_filter + ("profile__learner_type", "profile__board", "profile__class_level",
                                           "date_joined")
    list_select_related = ("profile", "profile__board", "wallet")
    date_hierarchy = "date_joined"
    actions = ["activate", "deactivate", csv_export_action("students", [
        ("Username", lambda u: u.username), ("First name", lambda u: u.first_name),
        ("Last name", lambda u: u.last_name), ("Email", lambda u: u.email),
        ("I am a", lambda u: _profile(u, "get_learner_type_display")() if _profile(u, "get_learner_type_display") else ""),
        ("Board", lambda u: _profile(u, "board")), ("Class", lambda u: _profile(u, "class_level")),
        ("Institution", lambda u: _profile(u, "institution")), ("State", lambda u: _profile(u, "state")),
        ("Wallet ₹", lambda u: u.wallet.balance if hasattr(u, "wallet") else 0),
        ("Joined", lambda u: u.date_joined), ("Last login", lambda u: u.last_login),
        ("Active", lambda u: "yes" if u.is_active else "no"), ("Staff", lambda u: "yes" if u.is_staff else "no"),
    ], description="Download selected users as a spreadsheet (CSV)")]

    def has_change_permission(self, request, obj=None):
        # Only a super admin may edit (or set the password of) a super admin or another staff member.
        if obj is not None and not request.user.is_superuser and obj.pk != request.user.pk \
                and (obj.is_superuser or obj.is_staff):
            return False
        return super().has_change_permission(request, obj)

    @admin.display(description="Password")
    def password_link(self, obj):
        return format_html('<a href="{}">Set new password</a>',
                           reverse("admin:auth_user_password_change", args=[obj.pk]))

    def user_change_password(self, request, id, form_url=""):
        response = super().user_change_password(request, id, form_url)
        # Saved: tell the account's owner (their other sign-ins end, because the password changed).
        if request.method == "POST" and response.status_code == 302 and str(request.user.pk) != str(id):
            from portal.models import notify

            target = User.objects.filter(pk=id)
            notify(target, "Your password was changed",
                   "An administrator set a new password for your account. If you did not ask for this, "
                   "contact the school or exam office.", link="")
        return response

    @admin.display(description="Class", ordering="profile__class_level")
    def class_level(self, obj):
        return _profile(obj, "class_level") or "–"

    @admin.display(description="Wallet ₹", ordering="wallet__balance")
    def wallet_balance(self, obj):
        return obj.wallet.balance if hasattr(obj, "wallet") else "0.00"

    def _set_active(self, request, queryset, active):
        # Never lock out yourself or a super admin from here.
        qs = queryset.exclude(pk=request.user.pk)
        if not request.user.is_superuser:
            qs = qs.filter(is_staff=False, is_superuser=False)
        skipped = queryset.count() - qs.count()
        n = qs.update(is_active=active)
        self.message_user(request, f"{'Activated' if active else 'Deactivated'} {n} account(s).", messages.SUCCESS)
        if skipped:
            self.message_user(request, f"Skipped {skipped} account(s): your own, or staff you may not change.",
                              messages.WARNING)

    @admin.action(description="Activate selected accounts (allow sign-in)", permissions=["change"])
    def activate(self, request, queryset):
        self._set_active(request, queryset, True)

    @admin.action(description="Deactivate selected accounts (block sign-in, keep their data)", permissions=["change"])
    def deactivate(self, request, queryset):
        self._set_active(request, queryset, False)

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
