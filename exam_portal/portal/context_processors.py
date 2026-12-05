from .models import SiteSettings


def portal(request):
    user = getattr(request, "user", None)
    unread = 0
    if user is not None and user.is_authenticated:
        unread = user.notifications.filter(is_read=False).count()
    return {"site_settings": SiteSettings.get(request), "unread_notifications": unread}
