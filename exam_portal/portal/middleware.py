from django.shortcuts import render
from django.urls import reverse

from .models import SiteSettings


class MaintenanceModeMiddleware:
    """While maintenance mode is on, everyone except staff sees the maintenance page."""

    def __init__(self, get_response):
        self.get_response = get_response

    def __call__(self, request):
        site = SiteSettings.get(request)
        if site.maintenance_mode and not self._allowed(request):
            response = render(request, "portal/maintenance.html", {"site_settings": site}, status=503)
            response["Retry-After"] = "600"
            return response
        return self.get_response(request)

    @staticmethod
    def _allowed(request):
        user = getattr(request, "user", None)
        if user is not None and user.is_authenticated and user.is_staff:
            return True
        # Staff must still be able to sign in (and finish two-factor) to switch it off.
        path = request.path
        return path.startswith(("/static/", reverse("admin:index"), "/accounts/", "/healthz/"))
