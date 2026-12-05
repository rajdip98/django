"""
Students who registered on the plain HTML website (html_site/register.php) while
the exam portal was not running yet.

register.php writes them to contact-messages/registrations.csv next to
public_html. On cPanel that folder is next to the portal's folder too, so the
portal finds the file by itself (WEBSITE_REGISTRATIONS_FILE to point elsewhere).
Importing creates an account for every new email address, without a password,
and emails the student a link to set one. Safe to run again: addresses that
already have an account are skipped.
"""
import csv
import logging
import re
from dataclasses import dataclass, field
from pathlib import Path

from django.conf import settings
from django.contrib.auth import get_user_model
from django.core.mail import send_mail
from django.core.validators import validate_email
from django.db import transaction
from django.urls import reverse

log = logging.getLogger(__name__)

COLUMNS = ["Date", "First name", "Last name", "Email", "Phone", "I am a", "Board", "Class", "School / college",
           "Guardian email"]


@dataclass
class ImportResult:
    created: list = field(default_factory=list)
    skipped: int = 0
    invalid: int = 0
    emailed: int = 0
    email_errors: int = 0

    def summary(self):
        text = f"{len(self.created)} account(s) created, {self.skipped} already had an account"
        if self.invalid:
            text += f", {self.invalid} row(s) without a valid email skipped"
        if self.created:
            text += f"; {self.emailed} set-password email(s) sent"
            if self.email_errors:
                text += f", {self.email_errors} could not be sent (they can use “Forgot password”)"
        return text + "."


def registrations_file():
    return Path(settings.WEBSITE_REGISTRATIONS_FILE)


def _clean(value, limit):
    value = " ".join(str(value or "").split())
    return value[1:] if value.startswith("'") else value[:limit]


def _username_for(email):
    User = get_user_model()
    base = re.sub(r"[^\w.+-]", "", email.split("@")[0])[:30] or "student"
    name, n = base, 1
    while User.objects.filter(username__iexact=name).exists():
        n += 1
        name = f"{base}{n}"
    return name


def _set_password_link(user):
    from allauth.account.forms import default_token_generator
    from allauth.account.utils import user_pk_to_url_str

    from results import mailing

    path = reverse("account_reset_password_from_key",
                   kwargs={"uidb36": user_pk_to_url_str(user), "key": default_token_generator.make_token(user)})
    return mailing.site_url().rstrip("/") + path


def send_set_password_email(user):
    from portal.models import SiteSettings

    from results import mailing

    site = SiteSettings.get()
    login = mailing.site_url(site).rstrip("/") + reverse("account_login")
    send_mail(
        f"[{site.site_name}] Your account is ready – set your password",
        f"Hello {user.first_name or user.username},\n\n"
        f"Thank you for registering with {site.site_name}. Online exams are now open and your account is ready.\n\n"
        f"Set your password here (the link works once):\n{_set_password_link(user)}\n\n"
        f"Then log in at {login} with your email address ({user.email}) and the new password.\n"
        f"The link has expired? Use “Forgot password” on the log in page.\n\n{site.site_name}\n",
        settings.DEFAULT_FROM_EMAIL, [user.email],
    )


def import_rows(rows, send_email=True):
    """Create accounts for the rows (dicts with the CSV's column names)."""
    from allauth.account.models import EmailAddress

    from accounts.models import Profile
    from exams.models import Board

    User = get_user_model()
    result = ImportResult()
    learner_types = {value for value, _ in Profile.LearnerType.choices}
    boards = {b.name.lower(): b for b in Board.objects.all()} | {b.code.lower(): b for b in Board.objects.all()}
    for row in rows:
        email = _clean(row.get("Email"), 254).lower()
        try:
            validate_email(email)
        except Exception:  # noqa: BLE001 - a broken row is skipped, the rest go on
            result.invalid += 1
            continue
        if User.objects.filter(email__iexact=email).exists() or EmailAddress.objects.filter(email__iexact=email).exists():
            result.skipped += 1
            continue
        with transaction.atomic():
            user = User(username=_username_for(email), email=email,
                        first_name=_clean(row.get("First name"), 150), last_name=_clean(row.get("Last name"), 150))
            user.set_unusable_password()
            user.save()
            EmailAddress.objects.create(user=user, email=email, primary=True, verified=False)
            profile, _ = Profile.objects.get_or_create(user=user)
            learner = _clean(row.get("I am a"), 20).lower()
            profile.learner_type = learner if learner in learner_types else Profile.LearnerType.OTHER
            profile.board = boards.get(_clean(row.get("Board"), 40).lower())
            level = _clean(row.get("Class"), 2)
            profile.class_level = int(level) if level.isdigit() and 1 <= int(level) <= 12 else None
            profile.institution = _clean(row.get("School / college"), 200)
            guardian = _clean(row.get("Guardian email"), 254).lower()
            try:
                validate_email(guardian)
            except Exception:  # noqa: BLE001
                guardian = ""
            profile.guardian_email = guardian
            profile.save()
        result.created.append(user)
        if send_email:
            try:
                send_set_password_email(user)
            except Exception:  # noqa: BLE001 - the account exists; "Forgot password" also works
                log.exception("Could not send the set-password email to %s", email)
                result.email_errors += 1
            else:
                result.emailed += 1
    return result


def read_csv(path_or_file):
    if hasattr(path_or_file, "read"):
        text = path_or_file.read()
        text = text.decode("utf-8-sig", errors="replace") if isinstance(text, bytes) else text
    else:
        text = Path(path_or_file).read_text(encoding="utf-8-sig", errors="replace")
    return list(csv.DictReader(text.splitlines()))


def import_file(path=None, send_email=True):
    path = Path(path) if path else registrations_file()
    if not path.is_file():
        return None
    return import_rows(read_csv(path), send_email=send_email)


def pending_count(path=None):
    """How many rows of the file have no account yet (None when there is no file)."""
    path = Path(path) if path else registrations_file()
    if not path.is_file():
        return None
    User = get_user_model()
    emails = {_clean(r.get("Email"), 254).lower() for r in read_csv(path)} - {""}
    have = set(User.objects.filter(email__in=emails).values_list("email", flat=True))
    return len(emails - have)
