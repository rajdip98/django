"""
Rules for sign-in that django-allauth asks us about.

* New accounts can only be created while registration is open (site settings).
* A Google sign-in is accepted only when Google has verified the email address.
* A Google account is never attached to an existing account because the
  emails match (SOCIALACCOUNT_EMAIL_AUTHENTICATION is off): its owner links it
  from inside their own account, after typing their password again.
* Linking Google never changes what an account may do: staff and super admin
  status are set only in the admin by a super admin.
"""
from allauth.account.adapter import DefaultAccountAdapter
from allauth.core.exceptions import ImmediateHttpResponse
from allauth.socialaccount.adapter import DefaultSocialAccountAdapter
from django.contrib import messages
from django.shortcuts import redirect
from django.urls import reverse


def _registration_open():
    from portal.models import SiteSettings

    return SiteSettings.get().registration_open


class AccountAdapter(DefaultAccountAdapter):
    def is_open_for_signup(self, request):
        return _registration_open()

    def get_password_change_redirect_url(self, request):
        return reverse("profile")

    def format_email_subject(self, subject):
        """Emails start with the site name from Admin → Site settings, e.g. "[Student Cart Online] …"."""
        from portal.models import SiteSettings

        return f"[{SiteSettings.get().site_name}] {subject}"


class SocialAccountAdapter(DefaultSocialAccountAdapter):
    def is_open_for_signup(self, request, sociallogin):
        return _registration_open()

    def pre_social_login(self, request, sociallogin):
        if not any(address.verified for address in sociallogin.email_addresses):
            messages.error(request, "Google has not verified the email address of that account, "
                                    "so it cannot be used to sign in here.")
            target = "socialaccount_connections" if sociallogin.state.get("process") == "connect" else "login"
            raise ImmediateHttpResponse(redirect(target))

