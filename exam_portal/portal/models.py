from django.conf import settings
from django.db import models
from django.db.models import Q
from django.utils import timezone

from accounts.models import CLASS_LEVELS


class SiteSettings(models.Model):
    """Website-wide switches. There is only ever one row (pk=1)."""

    site_name = models.CharField(max_length=80, default="Exam Portal",
                                 help_text="Shown in the menu bar, page titles and emails.")
    support_email = models.EmailField(blank=True, help_text="Shown in the footer and on the wallet page.")
    support_phone = models.CharField(max_length=30, blank=True, help_text="Phone or WhatsApp number for help.")
    footer_text = models.CharField(max_length=200, blank=True, help_text="Optional line at the bottom of every page.")
    maintenance_mode = models.BooleanField(
        default=False,
        help_text="Students see a maintenance page. Staff can still use the site and the admin.",
    )
    maintenance_message = models.CharField(
        max_length=300, blank=True,
        default="The exam portal is being updated. Please come back in a little while.",
    )
    registration_open = models.BooleanField(
        default=True, help_text="When off, nobody can create a new account (with a password or with Google).",
    )
    require_staff_2fa = models.BooleanField(
        "Require two-factor authentication for staff", default=False,
        help_text="Staff must set up an authenticator app before they can open the admin or the AI control centre.",
    )
    site_url = models.URLField(
        "Website address", blank=True,
        help_text="Used for links in emails, e.g. https://exam.studentcartonline.in. "
                  "Leave empty to use the hosting address.",
    )
    email_marksheets = models.BooleanField(
        "Email marksheets automatically", default=True,
        help_text="When a marksheet is ready (and students can see it), email it to the student.",
    )
    email_marksheets_to_guardian = models.BooleanField(
        "Also send a copy to the parent / guardian", default=True,
        help_text="If the student has added a parent or guardian email in their profile.",
    )
    updated_at = models.DateTimeField(auto_now=True)

    class Meta:
        verbose_name = verbose_name_plural = "site settings"

    def __str__(self):
        return "Site settings"

    def save(self, *args, **kwargs):
        self.pk = 1
        super().save(*args, **kwargs)

    def delete(self, *args, **kwargs):
        pass  # the settings row is permanent

    @classmethod
    def get(cls, request=None):
        """The settings row; read once per request when ``request`` is given."""
        if request is not None and hasattr(request, "_site_settings"):
            return request._site_settings
        obj, _ = cls.objects.get_or_create(pk=1)
        if request is not None:
            request._site_settings = obj
        return obj


class NoticeQuerySet(models.QuerySet):
    def visible(self, user=None, now=None):
        now = now or timezone.now()
        qs = self.filter(is_published=True).filter(
            Q(starts_at__isnull=True) | Q(starts_at__lte=now),
            Q(ends_at__isnull=True) | Q(ends_at__gt=now),
        )
        profile = getattr(user, "profile", None) if user is not None and user.is_authenticated else None
        if profile is None:
            return qs.filter(board__isnull=True, class_level__isnull=True)
        return qs.filter(
            Q(board__isnull=True) | Q(board_id=profile.board_id),
            Q(class_level__isnull=True) | Q(class_level=profile.class_level),
        )


class Notice(models.Model):
    """An announcement shown on the home page and the dashboard."""

    title = models.CharField(max_length=200)
    body = models.TextField()
    board = models.ForeignKey(
        "exams.Board", on_delete=models.CASCADE, null=True, blank=True, related_name="+",
        help_text="Show only to students of this board. Leave empty for everyone.",
    )
    class_level = models.PositiveSmallIntegerField(
        "Class", null=True, blank=True, choices=CLASS_LEVELS,
        help_text="Show only to students of this class. Leave empty for everyone.",
    )
    is_published = models.BooleanField(default=True)
    starts_at = models.DateTimeField(null=True, blank=True, help_text="Leave empty to show it now.")
    ends_at = models.DateTimeField(null=True, blank=True, help_text="Leave empty to keep showing it.")
    created_by = models.ForeignKey(
        settings.AUTH_USER_MODEL, on_delete=models.SET_NULL, null=True, blank=True, related_name="+",
    )
    created_by_ai = models.BooleanField(default=False, editable=False)
    created_at = models.DateTimeField(auto_now_add=True)

    objects = NoticeQuerySet.as_manager()

    class Meta:
        ordering = ["-created_at"]

    def __str__(self):
        return self.title


class Notification(models.Model):
    """A message to one user, shown under the bell in the menu."""

    user = models.ForeignKey(settings.AUTH_USER_MODEL, on_delete=models.CASCADE, related_name="notifications")
    title = models.CharField(max_length=200)
    body = models.TextField(blank=True)
    link = models.CharField(max_length=300, blank=True, help_text="Optional page on this site, e.g. /dashboard/")
    is_read = models.BooleanField(default=False)
    created_at = models.DateTimeField(auto_now_add=True)
    batch = models.CharField(
        max_length=40, blank=True, db_index=True, editable=False,
        help_text="Groups notifications sent together, so they can be withdrawn together.",
    )

    class Meta:
        ordering = ["-created_at"]

    def __str__(self):
        return f"{self.user} – {self.title}"


def notify(users, title, body="", link="", batch=""):
    """Send the same notification to several users. Returns how many were created."""
    objs = [Notification(user=u, title=title[:200], body=body, link=link, batch=batch) for u in users]
    Notification.objects.bulk_create(objs, batch_size=500)
    return len(objs)


class StoredFile(models.Model):
    """An uploaded file kept in the database (MEDIA_STORAGE=database).

    Used on hosts whose disk is wiped on every deploy, so that UPI QR codes,
    payment screenshots and chapter PDFs survive. See portal/storage.py.
    """

    name = models.CharField(max_length=255, unique=True)
    content = models.BinaryField()
    size = models.PositiveIntegerField(default=0)
    created_at = models.DateTimeField(auto_now_add=True)

    class Meta:
        ordering = ["name"]

    def __str__(self):
        return self.name


class ContactMessage(models.Model):
    """A message sent with the form on the contact page."""

    class Topic(models.TextChoices):
        EXAM = "exam", "Exam or result"
        PAYMENT = "payment", "Payment or wallet"
        ACCOUNT = "account", "Account or login"
        OTHER = "other", "Something else"

    name = models.CharField(max_length=100)
    email = models.EmailField()
    phone = models.CharField(max_length=30, blank=True)
    topic = models.CharField(max_length=20, choices=Topic.choices, default=Topic.OTHER)
    message = models.TextField(max_length=5000)
    user = models.ForeignKey(settings.AUTH_USER_MODEL, on_delete=models.SET_NULL, null=True, blank=True,
                             related_name="+", help_text="The account that sent it, if the visitor was logged in.")
    ip_address = models.GenericIPAddressField(null=True, blank=True, editable=False)
    is_handled = models.BooleanField("Answered", default=False, db_index=True)
    notes = models.TextField("Staff notes", blank=True)
    created_at = models.DateTimeField(auto_now_add=True, db_index=True)

    class Meta:
        ordering = ["-created_at"]

    def __str__(self):
        return f"{self.name} – {self.get_topic_display()}"
