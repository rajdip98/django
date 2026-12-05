from django.contrib.auth.decorators import login_required
from django.db import DatabaseError, connection
from django.http import JsonResponse
from django.shortcuts import get_object_or_404, redirect, render
from django.utils.http import url_has_allowed_host_and_scheme
from django.views.decorators.cache import never_cache
from django.views.decorators.http import require_GET, require_POST

from .models import Notification, SiteSettings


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
        return JsonResponse({"status": "database unavailable"}, status=503)
    return JsonResponse({"status": "ok"})


INFO_PAGES = {
    "about": "pages/about.html",
    "contact": "pages/contact.html",
    "faq": "pages/faq.html",
    "privacy": "pages/privacy.html",
    "terms": "pages/terms.html",
    "refund_policy": "pages/refund.html",
}


@require_GET
def info_page(request, page):
    """About, contact, FAQ and the policy pages. Open to everyone, logged in or not."""
    return render(request, INFO_PAGES[page], {"site_name": SiteSettings.get(request).site_name})
