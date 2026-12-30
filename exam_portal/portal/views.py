import logging
from datetime import timedelta

from django import forms
from django.conf import settings
from django.contrib import messages
from django.contrib.auth.decorators import login_required
from django.core.mail import EmailMessage
from django.db import DatabaseError, connection
from django.http import JsonResponse
from django.shortcuts import get_object_or_404, redirect, render
from django.urls import reverse
from django.utils import timezone
from django.utils.http import url_has_allowed_host_and_scheme
from django.views.decorators.cache import never_cache
from django.views.decorators.http import require_GET, require_POST

from .models import ContactMessage, Notification, SiteSettings

log = logging.getLogger(__name__)


@login_required
def notifications(request):
    items = list(request.user.notifications.all()[:50])
    response = render(request, "portal/notifications.html", {"items": items})
    request.user.notifications.filter(is_read=False, pk__in=[n.pk for n in items]).update(is_read=True)
    return response


@login_required
@require_POST
def open_notification(request, pk):
    item = get_object_or_404(Notification, pk=pk, user=request.user)
    item.is_read = True
    item.save(update_fields=["is_read"])
    if item.link and url_has_allowed_host_and_scheme(item.link, allowed_hosts={request.get_host()}):
        return redirect(item.link)
    return redirect("notifications")


@never_cache
@require_GET
def healthz(request):
    """For uptime monitors and the hosting platform: 200 when the site and its database work."""
    try:
        connection.ensure_connection()
    except DatabaseError:
        response = JsonResponse({"status": "database unavailable"}, status=503)
    else:
        response = JsonResponse({"status": "ok"})
    # The separate website (html_site) asks this from its own address to find out whether the
    # exam portal is running, so that its Log in / Register buttons can open it.
    response["Access-Control-Allow-Origin"] = "*"
    return response


INFO_PAGES = {
    "about": "pages/about.html",
    "faq": "pages/faq.html",
    "privacy": "pages/privacy.html",
    "terms": "pages/terms.html",
    "refund_policy": "pages/refund.html",
}


@require_GET
def info_page(request, page):
    """About, contact, FAQ and the policy pages. Open to everyone, logged in or not."""
    return render(request, INFO_PAGES[page], {"site_name": SiteSettings.get(request).site_name})


class ContactForm(forms.ModelForm):
    # Left empty by people; robots that fill in every box are ignored.
    website = forms.CharField(required=False, label="Leave this empty",
                              widget=forms.TextInput(attrs={"autocomplete": "off", "tabindex": "-1"}))

    class Meta:
        model = ContactMessage
        fields = ["name", "email", "phone", "topic", "message"]
        labels = {"name": "Your name", "phone": "Phone (optional)"}
        widgets = {"message": forms.Textarea(attrs={"rows": 5})}


CONTACT_LIMIT_PER_HOUR = 5


def _contact_recipients(site):
    """Where new contact messages are emailed: CONTACT_EMAIL, else the support email, else ADMIN_EMAIL."""
    for value in (settings.CONTACT_EMAIL, site.support_email, settings.ADMIN_EMAIL):
        emails = [e.strip() for e in (value or "").split(",") if e.strip()]
        if emails:
            return emails
    return []


def _email_contact_message(request, site, msg):
    recipients = _contact_recipients(site)
    if not recipients:
        return
    from results import mailing

    link = mailing.site_url(site).rstrip("/") + reverse("admin:portal_contactmessage_change", args=[msg.pk])
    body = (f"{msg.message}\n\n--\nName: {msg.name}\nEmail: {msg.email}\n"
            + (f"Phone: {msg.phone}\n" if msg.phone else "")
            + (f"Account: {msg.user.username}\n" if msg.user else "")
            + f"Topic: {msg.get_topic_display()}\n\nAll messages: {link}\n"
            + "Reply to this email to answer the sender.")
    try:
        EmailMessage(f"[{site.site_name}] {msg.get_topic_display()} – {msg.name}", body,
                     settings.DEFAULT_FROM_EMAIL, recipients, reply_to=[msg.email]).send()
    except Exception:  # noqa: BLE001 - the message is saved; staff see it in the admin
        log.exception("Could not email contact message %s", msg.pk)


@never_cache
def contact(request):
    """Contact details and a form; messages are saved for staff (Admin → Contact messages) and emailed."""
    from accounts.signals import client_ip

    site = SiteSettings.get(request)
    initial = {}
    if request.user.is_authenticated:
        initial = {"name": request.user.get_full_name() or request.user.username, "email": request.user.email}
    form = ContactForm(request.POST or None, initial=initial)
    if request.method == "POST" and form.is_valid():
        ip = client_ip(request)
        if form.cleaned_data.get("website"):
            messages.success(request, "Thank you. Your message has been sent.")
            return redirect("contact")
        recent = ContactMessage.objects.filter(created_at__gte=timezone.now() - timedelta(hours=1))
        if ip and recent.filter(ip_address=ip).count() >= CONTACT_LIMIT_PER_HOUR:
            messages.error(request, "You have sent several messages in the last hour. Please wait a little "
                                    "before sending another one.")
        else:
            msg = form.save(commit=False)
            msg.ip_address = ip
            if request.user.is_authenticated:
                msg.user = request.user
            msg.save()
            _email_contact_message(request, site, msg)
            messages.success(request, "Thank you. Your message has been sent. We usually reply within one "
                                      "working day, by email.")
            return redirect("contact")
    return render(request, "pages/contact.html", {"site_name": site.site_name, "form": form})
