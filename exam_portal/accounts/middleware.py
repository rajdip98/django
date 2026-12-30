"""
Extra checks before staff open the admin or the AI control centre.

1. When the super admin has made two-factor authentication compulsory for
   staff (Site settings), staff without it are sent to set it up first.
2. A staff member who signed in with Google (not with their password) must
   type their password again before the admin opens, unless a super admin has
   allowed Google sign-in for them. Linking a Google account therefore never
   grants admin access by itself.
"""
from urllib.parse import urlencode

from allauth.account.authentication import get_authentication_records
from allauth.mfa.utils import is_mfa_enabled
from django.contrib import messages
from django.shortcuts import redirect
from django.urls import reverse


def staff_area_prefixes():
    return (reverse("admin:index"), reverse("control:index"))


def signed_in_with_google_only(request):
    records = get_authentication_records(request, request.user)
    methods = {r.get("method") for r in records}
    return "socialaccount" in methods and "password" not in methods


class StaffSecurityMiddleware:
    def __init__(self, get_response):
        self.get_response = get_response

    def __call__(self, request):
        response = self._check(request)
        return response or self.get_response(request)

    def _check(self, request):
        user = getattr(request, "user", None)
        if not (user and user.is_authenticated and user.is_staff):
            return None
        if not request.path.startswith(staff_area_prefixes()):
            return None
        if request.path == reverse("admin:logout"):
            return None

        from portal.models import SiteSettings

        query = urlencode({"next": request.get_full_path()})
        if SiteSettings.get(request).require_staff_2fa and not is_mfa_enabled(user):
            messages.warning(request, "Two-factor authentication is required for staff. "
                                      "Set it up to continue to the admin.")
            return redirect(f"{reverse('mfa_activate_totp')}?{query}")

        profile = getattr(user, "profile", None)
        if signed_in_with_google_only(request) and not (profile and profile.google_admin_login_allowed):
            messages.info(request, "You signed in with Google. Confirm your password to open the admin.")
            return redirect(f"{reverse('account_reauthenticate')}?{query}")
        return None
