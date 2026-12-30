from urllib.parse import urlencode

from allauth.mfa.utils import is_mfa_enabled
from allauth.socialaccount.models import SocialAccount
from django.contrib import messages
from django.contrib.auth.decorators import login_required
from django.db import transaction
from django.http import HttpResponseRedirect
from django.shortcuts import redirect, render
from django.urls import reverse
from django.utils.http import url_has_allowed_host_and_scheme

from .forms import ProfileForm, UserDetailsForm
from .models import LoginEvent, Profile


@login_required
def profile(request):
    profile_obj, _ = Profile.objects.get_or_create(user=request.user)
    if request.method == "POST":
        user_form = UserDetailsForm(request.POST, instance=request.user, prefix="user")
        profile_form = ProfileForm(request.POST, instance=profile_obj, prefix="profile")
        if user_form.is_valid() and profile_form.is_valid():
            with transaction.atomic():
                user_form.save()
                profile_form.save()
            messages.success(request, "Your profile has been updated.")
            return redirect("profile")
    else:
        user_form = UserDetailsForm(instance=request.user, prefix="user")
        profile_form = ProfileForm(instance=profile_obj, prefix="profile")
    return render(request, "accounts/profile.html", {
        "user_form": user_form,
        "profile_form": profile_form,
    })


@login_required
def security(request):
    """Sign-in methods, two-factor status and the login history of the current user."""
    events = LoginEvent.objects.filter(user=request.user)[:25]
    return render(request, "accounts/security.html", {
        "events": events,
        "google_accounts": SocialAccount.objects.filter(user=request.user, provider="google"),
        "mfa_enabled": is_mfa_enabled(request.user),
        "has_password": request.user.has_usable_password(),
    })


def admin_login(request):
    """The admin's own login page skips two-factor; send everyone to the main sign-in instead."""
    next_url = request.GET.get("next", "")
    if not url_has_allowed_host_and_scheme(next_url, allowed_hosts={request.get_host()},
                                           require_https=request.is_secure()):
        next_url = reverse("admin:index")
    if request.user.is_authenticated:
        if not request.user.is_staff:
            messages.error(request, "Your account does not have access to the admin.")
            return redirect("dashboard")
        return HttpResponseRedirect(next_url)
    return redirect(f"{reverse('login')}?{urlencode({'next': next_url})}")
