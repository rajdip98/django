import ipaddress

from allauth.account.authentication import get_authentication_records
from allauth.account.signals import user_logged_in
from django.conf import settings
from django.contrib.auth.signals import user_login_failed
from django.db.models.signals import post_save, pre_save
from django.dispatch import receiver

from .models import LoginEvent, Profile


@receiver(pre_save, sender=settings.AUTH_USER_MODEL)
def lowercase_email(sender, instance, raw=False, **kwargs):
    """Store emails in lowercase so "Rahul@Example.com" and "rahul@example.com" are one address.
    django-allauth's uniqueness checks rely on this."""
    if instance.email and not raw:
        instance.email = instance.email.strip().lower()


@receiver(post_save, sender=settings.AUTH_USER_MODEL)
def create_profile(sender, instance, created, raw=False, **kwargs):
    if created and not raw:
        Profile.objects.get_or_create(user=instance)


def _valid_ip(value):
    try:
        return str(ipaddress.ip_address((value or "").strip()))
    except ValueError:
        return None


def client_ip(request):
    """The visitor's IP address, or None. Always a valid address (PostgreSQL rejects anything else).

    Behind the host's proxy, the proxy adds the address it saw at the END of
    X-Forwarded-For; earlier entries are whatever the visitor sent, so they are
    not trusted.
    """
    if request is None:
        return None
    if getattr(settings, "SECURE_PROXY_SSL_HEADER", None):  # behind a trusted proxy
        for part in reversed(request.META.get("HTTP_X_FORWARDED_FOR", "").split(",")):
            ip = _valid_ip(part)
            if ip:
                return ip
    return _valid_ip(request.META.get("REMOTE_ADDR"))


def _user_agent(request):
    return (request.META.get("HTTP_USER_AGENT", "") if request is not None else "")[:300]


@receiver(user_logged_in)
def record_login(sender, request, user, **kwargs):
    method = LoginEvent.Method.OTHER
    if kwargs.get("sociallogin") is not None:
        method = LoginEvent.Method.GOOGLE
    else:
        first = next(iter(get_authentication_records(request, user)), {})
        if first.get("method") == "password":
            method = LoginEvent.Method.PASSWORD
        elif first.get("method") == "socialaccount":
            method = LoginEvent.Method.GOOGLE
    LoginEvent.objects.create(
        user=user, method=method, success=True,
        ip_address=client_ip(request), user_agent=_user_agent(request),
    )


@receiver(user_login_failed)
def record_failed_login(sender, credentials, request=None, **kwargs):
    identifier = str(credentials.get("username") or credentials.get("email") or "")[:254]
    from django.contrib.auth import get_user_model

    User = get_user_model()
    user = None
    if identifier:
        user = (User.objects.filter(username__iexact=identifier).first()
                or User.objects.filter(email__iexact=identifier).first())
    LoginEvent.objects.create(
        user=user, identifier=identifier, method=LoginEvent.Method.PASSWORD, success=False,
        ip_address=client_ip(request), user_agent=_user_agent(request),
    )
