"""
Email marksheets to students (and a copy to their parent or guardian).

A marksheet is emailed automatically once it is ready: published, and with its
teacher's remark written (by AI, or the automatic remark when the AI is not
available). ``auto_send`` is called at those moments. Each marksheet is sent
automatically at most once; staff and students can send it again by hand.

Emails go out after the database transaction commits, in a background thread
(``MARKSHEET_EMAIL_RUN_IN_BACKGROUND``) so a page never waits for the mail server.
"""
import logging
import threading
from datetime import timedelta
from urllib.parse import urljoin

from django.conf import settings
from django.core.mail import EmailMultiAlternatives
from django.db import connection, transaction
from django.db.models import Q
from django.template.loader import render_to_string
from django.urls import reverse
from django.utils import timezone

from portal.models import SiteSettings

from .models import Marksheet

log = logging.getLogger(__name__)
Status = Marksheet.EmailStatus
LOCAL_HOSTS = {"localhost", "127.0.0.1", "testserver", ""}
STUCK_AFTER = timedelta(minutes=10)  # a "sending" mark older than this is treated as failed


def email_configured():
    """False when emails are only printed to the server log (no mail server set up)."""
    return settings.EMAIL_BACKEND not in ("django.core.mail.backends.console.EmailBackend",
                                          "django.core.mail.backends.dummy.EmailBackend")


def site_url(site=None):
    """The website's address for links in emails, e.g. https://exam.example.in/."""
    site = site or SiteSettings.get()
    if site.site_url:
        return site.site_url.rstrip("/") + "/"
    if getattr(settings, "SITE_URL", ""):
        return settings.SITE_URL.rstrip("/") + "/"
    for host in list(settings.PLATFORM_HOSTS) + list(settings.ALLOWED_HOSTS):
        host = host.strip()
        if host and not host.startswith(".") and host != "*" and host not in LOCAL_HOSTS:
            return f"https://{host}/"
    return "http://localhost:8000/"


def recipients(sheet, site=None):
    """(to, cc): the student's email, and the guardian's when that is switched on."""
    site = site or SiteSettings.get()
    student = sheet.student
    to = [student.email] if student.email else []
    cc = []
    profile = getattr(student, "profile", None)
    guardian = (getattr(profile, "guardian_email", "") or "").strip()
    if site.email_marksheets_to_guardian and guardian and guardian.lower() not in {e.lower() for e in to}:
        cc.append(guardian)
    return to, cc


def build_message(sheet, base_url=None, site=None):
    site = site or SiteSettings.get()
    base = base_url or site_url(site)
    to, cc = recipients(sheet, site)
    context = {
        "sheet": sheet, "student": sheet.student, "site_name": site.site_name,
        "support_email": site.support_email, "support_phone": site.support_phone,
        "view_url": urljoin(base, reverse("marksheet_detail", args=[sheet.pk])),
        "verify_url": urljoin(base, reverse("marksheet_verify", args=[sheet.verify_code])),
        "home_url": base,
    }
    subject = render_to_string("results/email/marksheet_subject.txt", context).strip().replace("\n", " ")
    message = EmailMultiAlternatives(
        subject=subject[:200],
        body=render_to_string("results/email/marksheet.txt", context),
        from_email=settings.DEFAULT_FROM_EMAIL, to=to, cc=cc,
        reply_to=[site.support_email] if site.support_email else None,
    )
    message.attach_alternative(render_to_string("results/email/marksheet.html", context), "text/html")
    return message


def _claim(sheet_id, allowed):
    """Mark the marksheet as being sent if its email status is one of ``allowed``. True when we got it.

    A "sending" mark older than ``STUCK_AFTER`` (the server restarted mid-send) can be claimed again.
    """
    stale = timezone.now() - STUCK_AFTER
    return bool(Marksheet.objects.filter(pk=sheet_id).filter(
        Q(email_status__in=allowed) | Q(email_status=Status.SENDING, emailed_at__lt=stale),
    ).update(email_status=Status.SENDING, emailed_at=timezone.now()))


def send_marksheet(sheet_id, *, base_url=None, manual=True):
    """
    Email one marksheet now. ``manual`` sends even if it was sent before; otherwise only a
    marksheet that has not been emailed is sent. Returns the marksheet with its email status.
    """
    allowed = [Status.WAITING, Status.MANUAL, Status.SENT, Status.FAILED, Status.NO_ADDRESS] if manual \
        else [Status.WAITING]
    if not _claim(sheet_id, allowed):
        return Marksheet.objects.filter(pk=sheet_id).first()
    sheet = Marksheet.objects.select_related("student__profile", "board").get(pk=sheet_id)
    site = SiteSettings.get()
    to, cc = recipients(sheet, site)
    if not to and not cc:
        _finish(sheet_id, Status.NO_ADDRESS, error="The student has no email address.")
    else:
        try:
            sent = build_message(sheet, base_url, site).send()
            if not sent:
                raise RuntimeError("The mail server did not accept the email.")
        except Exception as exc:  # noqa: BLE001 - shown to staff, never crashes the caller
            log.warning("Marksheet %s: email failed: %s", sheet_id, exc)
            _finish(sheet_id, Status.FAILED, error=f"{type(exc).__name__}: {exc}")
        else:
            _finish(sheet_id, Status.SENT, to=", ".join(to + cc))
    return Marksheet.objects.get(pk=sheet_id)


def _finish(sheet_id, status, to="", error=""):
    Marksheet.objects.filter(pk=sheet_id).update(
        email_status=status, emailed_at=timezone.now(), emailed_to=to[:300], email_error=error[:300])


def ready_for_auto_send(sheet, site=None):
    site = site or SiteSettings.get()
    return (site.email_marksheets and sheet.is_published and sheet.email_status == Status.WAITING
            and sheet.remark_status != Marksheet.RemarkStatus.PENDING)


def auto_send(sheet_id):
    """Send the marksheet if it is ready and has not been emailed. Safe to call more than once."""
    sheet = Marksheet.objects.filter(pk=sheet_id).first()
    if sheet is None or not ready_for_auto_send(sheet):
        return sheet
    return send_marksheet(sheet_id, manual=False)


def _in_background(func, *args, **kwargs):
    def run(own_thread):
        try:
            func(*args, **kwargs)
        except Exception:  # noqa: BLE001
            log.exception("Marksheet email job failed")
        finally:
            # A thread has its own database connection, which it must close. When run in the
            # request itself, the request's connection must stay open (PostgreSQL would lose
            # the rest of the request otherwise).
            if own_thread:
                connection.close()

    if settings.MARKSHEET_EMAIL_RUN_IN_BACKGROUND:
        transaction.on_commit(lambda: threading.Thread(target=run, args=(True,), name="marksheet-email",
                                                       daemon=True).start())
    else:
        transaction.on_commit(lambda: run(False))


def queue_auto_send(sheet_ids):
    """After the transaction commits, email each marksheet that is ready (one after another)."""
    ids = list(sheet_ids)
    if ids:
        _in_background(lambda: [auto_send(pk) for pk in ids])


def queue_send(sheet_ids, base_url=None):
    """After the transaction commits, email each marksheet again (staff 'send by email')."""
    ids = list(sheet_ids)
    if ids:
        _in_background(lambda: [send_marksheet(pk, base_url=base_url) for pk in ids])
