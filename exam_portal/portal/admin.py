from urllib.parse import quote, urlencode

from django import forms
from django.contrib import admin, messages
from django.core.exceptions import PermissionDenied
from django.shortcuts import redirect
from django.template.response import TemplateResponse
from django.urls import path
from django.utils import timezone
from django.utils.html import format_html

from accounts.models import CLASS_LEVELS

from .models import ContactMessage, Notice, Notification, SiteSettings, notify


@admin.register(SiteSettings)
class SiteSettingsAdmin(admin.ModelAdmin):
    fieldsets = [
        ("Website", {"fields": ["site_name", "footer_text", "registration_open"]}),
        ("Contact details", {"fields": ["support_email", "support_phone"]}),
        ("Maintenance", {"fields": ["maintenance_mode", "maintenance_message"]}),
        ("Staff security", {"fields": ["require_staff_2fa"]}),
        ("Email", {"fields": ["site_url", "email_marksheets", "email_marksheets_to_guardian"],
                   "description": 'Marksheets are emailed to students when they are ready. '
                                  '<a href="../../test-email/">Check that email works: send a test email</a>.'}),
    ]

    def has_add_permission(self, request):
        return not SiteSettings.objects.exists()

    def has_delete_permission(self, request, obj=None):
        return False

    def has_module_permission(self, request):
        return request.user.is_superuser

    def has_view_permission(self, request, obj=None):
        return request.user.is_superuser

    def has_change_permission(self, request, obj=None):
        return request.user.is_superuser

    def changelist_view(self, request, extra_context=None):
        from django.shortcuts import redirect

        obj = SiteSettings.get()
        return redirect("admin:portal_sitesettings_change", obj.pk)

    def get_urls(self):
        return [path("test-email/", self.admin_site.admin_view(self.test_email_view),
                     name="portal_sitesettings_test_email")] + super().get_urls()

    def test_email_view(self, request):
        """Show how email is set up and send a test email to the signed-in super admin."""
        from django.conf import settings
        from django.core.mail import send_mail

        from results import mailing

        if not request.user.is_superuser:
            raise PermissionDenied
        site = SiteSettings.get(request)
        to = (request.POST.get("to") or request.user.email or "").strip()
        if request.method == "POST":
            if not to:
                messages.error(request, "Enter an email address.")
            else:
                try:
                    send_mail(f"Test email from {site.site_name}",
                              f"This is a test email from {site.site_name}. Email works: marksheets can be "
                              f"sent to students.\n\n{mailing.site_url(site)}",
                              settings.DEFAULT_FROM_EMAIL, [to])
                except Exception as exc:  # noqa: BLE001 - the admin needs to see the reason
                    messages.error(request, f"The email could not be sent: {type(exc).__name__}: {exc}")
                else:
                    if mailing.email_configured():
                        messages.success(request, f"Test email sent to {to}. Check the inbox (and the spam folder).")
                    else:
                        messages.warning(request, "Email is not set up, so the test email was only written to "
                                                  "the server log.")
            return redirect("admin:portal_sitesettings_test_email")
        context = {
            **self.admin_site.each_context(request), "title": "Send a test email", "opts": SiteSettings._meta,
            "configured": mailing.email_configured(), "backend": settings.EMAIL_BACKEND,
            "host": getattr(settings, "EMAIL_HOST", ""), "port": getattr(settings, "EMAIL_PORT", ""),
            "user": getattr(settings, "EMAIL_HOST_USER", ""), "from_email": settings.DEFAULT_FROM_EMAIL,
            "site_url": mailing.site_url(site), "to": to,
        }
        return TemplateResponse(request, "admin/portal/sitesettings/test_email.html", context)


@admin.register(Notice)
class NoticeAdmin(admin.ModelAdmin):
    list_display = ("title", "board", "class_level", "is_published", "starts_at", "ends_at", "created_by",
                    "created_by_ai", "created_at")
    list_filter = ("is_published", "board", "class_level", "created_by_ai")
    list_editable = ("is_published",)
    search_fields = ("title", "body")
    readonly_fields = ("created_by", "created_by_ai")

    def save_model(self, request, obj, form, change):
        if not change:
            obj.created_by = request.user
        super().save_model(request, obj, form, change)


@admin.register(Notification)
class NotificationAdmin(admin.ModelAdmin):
    list_display = ("title", "user", "is_read", "created_at", "batch")
    list_filter = ("is_read", "created_at")
    search_fields = ("title", "user__username", "batch")
    raw_id_fields = ("user",)
    change_list_template = "admin/portal/notification/change_list.html"

    def get_urls(self):
        return [path("send/", self.admin_site.admin_view(lambda request: broadcast_view(self, request)),
                     name="portal_notification_broadcast")] + super().get_urls()


class BroadcastForm(forms.Form):
    title = forms.CharField(max_length=200)
    body = forms.CharField(widget=forms.Textarea(attrs={"rows": 4, "cols": 70}), required=False)
    link = forms.CharField(required=False, max_length=300,
                           help_text="Optional page on this site to open, e.g. /dashboard/ or /exams/12/")
    board = forms.ModelChoiceField(queryset=None, required=False, empty_label="All boards")
    class_level = forms.TypedChoiceField(choices=[("", "All classes")] + list(CLASS_LEVELS), coerce=int,
                                         empty_value=None, required=False, label="Class")
    include_inactive = forms.BooleanField(required=False, label="Also send to deactivated accounts")

    def __init__(self, *args, **kwargs):
        super().__init__(*args, **kwargs)
        from exams.models import Board

        self.fields["board"].queryset = Board.objects.all()

    def clean_link(self):
        link = self.cleaned_data["link"].strip()
        if link and (not link.startswith("/") or link.startswith("//")):
            raise forms.ValidationError("Use a page on this site, starting with /.")
        return link

    def recipients(self):
        from django.contrib.auth import get_user_model

        qs = get_user_model().objects.filter(is_staff=False, is_superuser=False)
        if not self.cleaned_data.get("include_inactive"):
            qs = qs.filter(is_active=True)
        if self.cleaned_data.get("board"):
            qs = qs.filter(profile__board=self.cleaned_data["board"])
        if self.cleaned_data.get("class_level"):
            qs = qs.filter(profile__class_level=self.cleaned_data["class_level"])
        return qs


def broadcast_view(model_admin, request):
    if not request.user.has_perm("portal.add_notification"):
        raise PermissionDenied
    form = BroadcastForm(request.POST or None)
    if request.method == "POST" and form.is_valid():
        batch = f"admin-{timezone.now():%Y%m%d%H%M%S%f}"
        n = notify(form.recipients(), form.cleaned_data["title"], form.cleaned_data["body"],
                   link=form.cleaned_data["link"], batch=batch)
        messages.success(request, f"Sent to {n} student(s).")
        return redirect("admin:portal_notification_changelist")
    context = {**model_admin.admin_site.each_context(request), "title": "Send a notification to students",
               "form": form, "opts": model_admin.model._meta}
    return TemplateResponse(request, "admin/portal/notification/broadcast.html", context)


@admin.register(ContactMessage)
class ContactMessageAdmin(admin.ModelAdmin):
    list_display = ("created_at", "name", "email", "phone", "topic", "short_message", "is_handled")
    list_filter = ("is_handled", "topic", "created_at")
    list_editable = ("is_handled",)
    search_fields = ("name", "email", "phone", "message")
    readonly_fields = ("name", "email", "phone", "topic", "message", "user", "ip_address", "created_at",
                       "reply_link")
    fields = ("created_at", "name", "email", "reply_link", "phone", "topic", "message", "user", "ip_address",
              "is_handled", "notes")
    actions = ["mark_handled"]
    date_hierarchy = "created_at"

    def has_add_permission(self, request):
        return False  # messages come from the contact form

    @admin.display(description="Message")
    def short_message(self, obj):
        return obj.message if len(obj.message) <= 80 else obj.message[:77] + "…"

    @admin.display(description="Reply")
    def reply_link(self, obj):
        query = urlencode({"subject": f"Re: {obj.get_topic_display()}"}, quote_via=quote)
        return format_html('<a class="button" href="mailto:{}?{}">Reply by email</a>', obj.email, query)

    def get_urls(self):
        return [path("import-registrations/", self.admin_site.admin_view(self.import_registrations_view),
                     name="portal_import_registrations")] + super().get_urls()

    def import_registrations_view(self, request):
        from results import mailing

        from . import registrations

        if not request.user.has_perm("auth.add_user"):
            raise PermissionDenied
        if request.method == "POST":
            try:
                if request.POST.get("source") == "upload" and request.FILES.get("file"):
                    result = registrations.import_rows(registrations.read_csv(request.FILES["file"]))
                else:
                    result = registrations.import_file()
            except Exception as exc:  # noqa: BLE001 - shown to the admin
                messages.error(request, f"The registrations could not be imported: {type(exc).__name__}: {exc}")
            else:
                if result is None:
                    messages.warning(request, "There is no registrations file yet.")
                else:
                    messages.success(request, result.summary())
            return redirect("admin:portal_import_registrations")
        context = {
            **self.admin_site.each_context(request), "title": "Website registrations",
            "path": registrations.registrations_file(), "pending": registrations.pending_count(),
            "email_configured": mailing.email_configured(),
        }
        return TemplateResponse(request, "admin/portal/contactmessage/import_registrations.html", context)

    @admin.action(description="Mark as answered", permissions=["change"])
    def mark_handled(self, request, queryset):
        n = queryset.update(is_handled=True)
        self.message_user(request, f"{n} message(s) marked as answered.", messages.SUCCESS)
