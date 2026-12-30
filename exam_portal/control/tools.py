"""
What the AI website manager can look up and change.

Every tool is a plain function on the portal's own models; the AI never gets
database or shell access. A change ("write" tool) goes through three steps:

* ``prepare(params)`` checks the request and returns a plain-language summary
  and a risk level. The risk is decided here, in code, never by the AI.
* ``execute(params, ctx)`` makes the change and returns a result plus the data
  needed to undo it.
* ``undo(undo_data, ctx)`` reverses it where that is possible.

Things the AI must never do have no tool at all: creating or deleting admin
accounts, changing passwords or security settings, deleting students or other
data, and closing the website permanently.
"""
from dataclasses import dataclass, field
from datetime import datetime, time, timedelta
from decimal import Decimal, InvalidOperation

from django.conf import settings
from django.contrib.auth import get_user_model
from django.db import transaction
from django.db.models import Avg, Count, Q, Sum
from django.utils import timezone
from django.utils.dateparse import parse_datetime, parse_time

from accounts.models import CLASS_LEVELS
from exams.models import Board, Chapter, Exam, ExamCategory, Question, Subject
from payments import services as payments
from payments.models import TopUpRequest, Wallet, WalletTransaction
from portal.models import Notice, Notification, SiteSettings, notify
from results import marksheet as marksheets
from results.models import Attempt, Marksheet

from .models import AIAction, ScheduledTask

User = get_user_model()
LOW, MEDIUM, HIGH = AIAction.Risk.LOW, AIAction.Risk.MEDIUM, AIAction.Risk.HIGH
LANGUAGE_CODES = [code for code, _ in settings.EXAM_LANGUAGES]
MAX_LIST = 100


class ToolError(Exception):
    """A problem to report back to the AI (and so to the super admin) as it is."""


@dataclass
class Plan:
    summary: str
    risk: str


@dataclass
class Context:
    user: object  # the super admin on whose behalf the AI acts
    action: AIAction | None = None


@dataclass
class Tool:
    name: str
    description: str
    properties: dict
    required: list = field(default_factory=list)
    run: object = None  # read tools: run(params) -> result
    prepare: object = None  # write tools
    execute: object = None
    undo: object = None

    @property
    def is_write(self):
        return self.execute is not None

    def schema(self):
        return {
            "name": self.name,
            "description": self.description,
            "input_schema": {
                "type": "object",
                "properties": self.properties,
                "required": self.required,
                "additionalProperties": False,
            },
        }


# ---- small helpers ------------------------------------------------------------
def _int(params, key, default=None, minimum=None, maximum=None):
    value = params.get(key, default)
    if value is None:
        return None
    try:
        value = int(value)
    except (TypeError, ValueError):
        raise ToolError(f"'{key}' must be a whole number.")
    if minimum is not None and value < minimum:
        raise ToolError(f"'{key}' must be at least {minimum}.")
    if maximum is not None and value > maximum:
        raise ToolError(f"'{key}' must be at most {maximum}.")
    return value


def _money(value, key="amount"):
    try:
        amount = Decimal(str(value)).quantize(Decimal("0.01"))
    except (InvalidOperation, TypeError, ValueError):
        raise ToolError(f"'{key}' must be an amount in rupees, e.g. 10 or 49.50.")
    if amount < 0:
        raise ToolError(f"'{key}' cannot be negative.")
    return amount


def _text(params, key, required=True, max_length=None):
    value = str(params.get(key) or "").strip()
    if required and not value:
        raise ToolError(f"'{key}' is required.")
    if max_length and len(value) > max_length:
        raise ToolError(f"'{key}' must be at most {max_length} characters.")
    return value


def _when(value, key):
    if not value:
        return None
    dt = parse_datetime(str(value))
    if dt is None:
        raise ToolError(f"'{key}' must be a date and time like 2026-12-05T09:00.")
    if timezone.is_naive(dt):
        dt = timezone.make_aware(dt)
    return dt


def _rupees(value):
    return str(Decimal(value or 0).quantize(Decimal("0.01")))


def _iso(dt):
    return timezone.localtime(dt).strftime("%Y-%m-%d %H:%M") if dt else None


def _board(code):
    if not code:
        return None
    board = Board.objects.filter(Q(code__iexact=code) | Q(name__iexact=code)).first()
    if board is None:
        names = ", ".join(Board.objects.values_list("name", flat=True)) or "none"
        raise ToolError(f"There is no board '{code}'. Boards: {names}.")
    return board


def _class_level(value):
    level = _int({"v": value}, "v") if value not in (None, "") else None
    if level is not None and level not in dict(CLASS_LEVELS):
        raise ToolError("'class_level' must be between 1 and 12.")
    return level


def _exam(exam_id):
    exam = Exam.objects.select_related("subject", "board", "chapter", "category").filter(pk=_int(
        {"exam_id": exam_id}, "exam_id")).first()
    if exam is None:
        raise ToolError(f"There is no exam with id {exam_id}. Use list_exams to find it.")
    return exam


def _student(username):
    user = User.objects.filter(Q(username__iexact=username) | Q(email__iexact=username)).first()
    if user is None:
        raise ToolError(f"There is no account '{username}'. Use list_students to find it.")
    if user.is_staff or user.is_superuser:
        raise ToolError(f"'{user.username}' is a staff account. The AI cannot change staff accounts; "
                        "use the admin panel.")
    return user


def _start_of_period(days):
    today = timezone.localdate()
    return timezone.make_aware(datetime.combine(today - timedelta(days=days - 1), time.min))


def _students():
    return User.objects.filter(is_staff=False, is_superuser=False)


def _exam_row(exam, ready=None):
    return {
        "id": exam.pk, "title": exam.title, "active": exam.is_active,
        "board": exam.board.name if exam.board else None, "class_level": exam.class_level,
        "subject": exam.subject.name, "chapter": exam.chapter.name if exam.chapter else None,
        "category": exam.category.slug if exam.category else None,
        "fee": str(exam.fee), "duration_minutes": exam.duration, "language": exam.language,
        "questions_per_attempt": exam.questions_per_attempt,
        "questions_ready": ready if ready is not None else exam.pool_size,
        "available_from": _iso(exam.available_from), "available_until": _iso(exam.available_until),
    }


# ---- read tools ---------------------------------------------------------------
def site_overview(params):
    days = _int(params, "days", 1, 1, 366)
    since = _start_of_period(days)
    students = _students()
    finished = Attempt.objects.exclude(status=Attempt.Status.IN_PROGRESS)
    money = payments.fee_income(since=since)
    return {
        "period": f"last {days} day(s), since {_iso(since)}",
        "students_total": students.count(),
        "students_registered_in_period": students.filter(date_joined__gte=since).count(),
        "students_inactive": students.filter(is_active=False).count(),
        "exams_active": Exam.objects.filter(is_active=True).count(),
        "exams_inactive": Exam.objects.filter(is_active=False).count(),
        "attempts_started_in_period": Attempt.objects.filter(started_at__gte=since).count(),
        "attempts_finished_in_period": finished.filter(submitted_at__gte=since).count(),
        "attempts_in_progress_now": Attempt.objects.filter(status=Attempt.Status.IN_PROGRESS).count(),
        "questions_waiting_for_review": Question.objects.filter(is_approved=False).count(),
        "fee_income_in_period": str(money["net"]),
        "wallet_money_held": _rupees(Wallet.objects.aggregate(s=Sum("balance"))["s"]),
        "upi_payments_waiting_for_check": TopUpRequest.objects.filter(status=TopUpRequest.Status.PENDING).count(),
        "maintenance_mode": SiteSettings.get().maintenance_mode,
        "registration_open": SiteSettings.get().registration_open,
    }


def list_students(params):
    qs = _students().select_related("profile", "profile__board", "wallet").order_by("-date_joined")
    search = str(params.get("search") or "").strip()
    if search:
        qs = qs.filter(Q(username__icontains=search) | Q(email__icontains=search)
                       | Q(first_name__icontains=search) | Q(last_name__icontains=search))
    days = _int(params, "joined_within_days", None, 1, 3660)
    if days:
        qs = qs.filter(date_joined__gte=_start_of_period(days))
    board = _board(params.get("board"))
    if board:
        qs = qs.filter(profile__board=board)
    level = _class_level(params.get("class_level"))
    if level:
        qs = qs.filter(profile__class_level=level)
    total = qs.count()
    limit = _int(params, "limit", 25, 1, MAX_LIST)
    rows = []
    for u in qs[:limit]:
        profile = getattr(u, "profile", None)
        wallet = getattr(u, "wallet", None) if hasattr(u, "wallet") else None
        rows.append({
            "username": u.username, "name": u.get_full_name(), "email": u.email, "active": u.is_active,
            "joined": _iso(u.date_joined),
            "board": profile.board.name if profile and profile.board else None,
            "class_level": profile.class_level if profile else None,
            "wallet_balance": str(wallet.balance) if wallet else "0.00",
        })
    return {"total_matching": total, "shown": len(rows), "students": rows}


def list_exams(params):
    qs = Exam.objects.select_related("subject", "board", "chapter", "category").annotate(
        ready=Count("questions", filter=Question.exam_ready_q("questions__"))
    ).order_by("-created_at")
    search = str(params.get("search") or "").strip()
    if search:
        qs = qs.filter(Q(title__icontains=search) | Q(subject__name__icontains=search)
                       | Q(chapter__name__icontains=search))
    board = _board(params.get("board"))
    if board:
        qs = qs.filter(board=board)
    level = _class_level(params.get("class_level"))
    if level:
        qs = qs.filter(class_level=level)
    status = params.get("status") or "all"
    if status == "active":
        qs = qs.filter(is_active=True)
    elif status == "inactive":
        qs = qs.filter(is_active=False)
    rows = [_exam_row(e, e.ready) for e in qs[:MAX_LIST]]
    return {"total_matching": qs.count(), "exams": rows}


def exam_results_report(params):
    days = _int(params, "days", 1, 1, 366)
    since = _start_of_period(days)
    qs = Attempt.objects.exclude(status=Attempt.Status.IN_PROGRESS).filter(submitted_at__gte=since)
    if params.get("exam_id"):
        qs = qs.filter(exam=_exam(params["exam_id"]))
    rows = []
    for exam_id in qs.values_list("exam_id", flat=True).distinct():
        attempts = list(qs.filter(exam_id=exam_id).select_related("exam", "student"))
        exam = attempts[0].exam
        best = max(attempts, key=lambda a: (a.score, -a.pk))
        percentages = [a.percentage for a in attempts]
        rows.append({
            "exam_id": exam.pk, "exam": exam.title, "attempts": len(attempts),
            "students": len({a.student_id for a in attempts}),
            "average_percent": round(float(sum(percentages)) / len(percentages), 1),
            "passed": sum(1 for a in attempts if a.passed),
            "timed_out": sum(1 for a in attempts if a.status == Attempt.Status.EXPIRED),
            "top_score": f"{best.score}/{best.total_marks} by {best.student.username}",
        })
    rows.sort(key=lambda r: -r["attempts"])
    return {"period": f"last {days} day(s), since {_iso(since)}", "finished_attempts": qs.count(),
            "by_exam": rows}


def revenue_report(params):
    days = _int(params, "days", 30, 1, 366)
    since = _start_of_period(days)
    totals = payments.fee_income(since=since)
    txns = WalletTransaction.objects.filter(created_at__gte=since)
    by_exam = (txns.filter(kind=WalletTransaction.Kind.FEE).values("exam__title")
               .annotate(paid=Count("id"), total=Sum("amount")).order_by("total"))
    by_day = {}
    for t in txns.filter(kind__in=[WalletTransaction.Kind.FEE, WalletTransaction.Kind.REFUND]):
        day = timezone.localtime(t.created_at).date().isoformat()
        by_day[day] = by_day.get(day, Decimal("0")) - t.amount
    return {
        "period": f"last {days} day(s), since {_iso(since)}",
        "fees_collected": str(totals["fees"]), "refunds": str(totals["refunds"]), "net": str(totals["net"]),
        "money_added_to_wallets": _rupees(txns.filter(kind=WalletTransaction.Kind.CREDIT)
                                          .aggregate(s=Sum("amount"))["s"]),
        "by_exam": [{"exam": r["exam__title"] or "(deleted exam)", "payments": r["paid"],
                     "amount": _rupees(-r["total"])} for r in by_exam],
        "net_by_day": {day: _rupees(v) for day, v in sorted(by_day.items())},
    }


def students_without_enough_balance(params):
    below = _money(params.get("below", "0.01"), "below")
    qs = _students().filter(is_active=True).select_related("profile", "profile__board")
    board = _board(params.get("board"))
    if board:
        qs = qs.filter(profile__board=board)
    level = _class_level(params.get("class_level"))
    if level:
        qs = qs.filter(profile__class_level=level)
    qs = qs.filter(Q(wallet__isnull=True) | Q(wallet__balance__lt=below)).order_by("username")
    rows = [{"username": u.username, "name": u.get_full_name(), "email": u.email,
             "wallet_balance": str(u.wallet.balance) if hasattr(u, "wallet") else "0.00"} for u in qs[:MAX_LIST]]
    return {"below": str(below), "total_matching": qs.count(), "students": rows}


def question_bank_status(params):
    exam = _exam(params.get("exam_id"))
    qs = exam.questions.all()
    by_type = {
        row["question_type"]: {"total": row["n"], "approved": row["ok"]}
        for row in qs.values("question_type").annotate(n=Count("id"), ok=Count("id", filter=Q(is_approved=True)))
    }
    return {
        "exam": _exam_row(exam), "by_type": by_type,
        "waiting_for_review": qs.filter(is_approved=False).count(),
        "ai_written_waiting": qs.filter(is_approved=False, origin=Question.Origin.AI).count(),
        "languages": exam.available_languages(),
        "note": "Questions are added from a chapter PDF in the admin (Exam > Generate with AI) or by import.",
    }


def reference_data(params):
    return {
        "boards": [{"code": b.code, "name": b.name, "full_name": b.full_name} for b in Board.objects.all()],
        "categories": [{"slug": c.slug, "name": c.name} for c in ExamCategory.objects.all()],
        "subjects": [{"name": s.name, "chapters": [c.name for c in s.chapters.all()]}
                     for s in Subject.objects.prefetch_related("chapters")],
        "languages": [{"code": code, "name": name} for code, name in settings.EXAM_LANGUAGES],
        "class_levels": "1 to 12",
        "today": timezone.localdate().isoformat(),
        "timezone": settings.TIME_ZONE,
    }


def upi_payments(params):
    status = params.get("status") or "pending"
    qs = TopUpRequest.objects.select_related("user", "upi_account")
    if status != "all":
        qs = qs.filter(status=status)
    return {"status": status, "total_matching": qs.count(), "payments": [{
        "id": r.pk, "student": r.user.username, "amount": str(r.amount), "utr": r.reference,
        "paid_to": r.upi_account.upi_id if r.upi_account else None, "status": r.get_status_display(),
        "submitted": _iso(r.created_at), "has_screenshot": bool(r.screenshot),
    } for r in qs[:MAX_LIST]], "note": "Payments are checked and approved by staff in the admin (UPI payment "
                                        "requests), after finding the UTR in the bank or UPI app."}


def list_notices(params):
    return {"notices": [{
        "id": n.pk, "title": n.title, "body": n.body[:300], "published": n.is_published,
        "board": n.board.name if n.board else None, "class_level": n.class_level,
        "starts": _iso(n.starts_at), "ends": _iso(n.ends_at), "by_ai": n.created_by_ai,
    } for n in Notice.objects.select_related("board")[:30]]}


def list_scheduled_tasks(params):
    return {"tasks": [{
        "id": t.pk, "every_day_at": t.run_at.strftime("%H:%M"), "instruction": t.instruction,
        "enabled": t.enabled, "last_run": _iso(t.last_run_at),
    } for t in ScheduledTask.objects.all()]}


# ---- write tools: exams -------------------------------------------------------
EXAM_FIELDS = {
    "title": {"type": "string"},
    "description": {"type": "string"},
    "board": {"type": "string", "description": "Board code or name, e.g. CBSE or TBSE."},
    "class_level": {"type": "integer", "description": "1 to 12."},
    "category": {"type": "string", "description": "Category slug, e.g. school, competitive."},
    "duration_minutes": {"type": "integer"},
    "fee": {"type": "number", "description": "Rupees paid from the wallet per attempt. 0 = free."},
    "questions_per_attempt": {"type": "integer", "description": "Random questions per attempt; omit for all."},
    "negative_marks": {"type": "number"},
    "pass_percentage": {"type": "integer"},
    "allow_retake": {"type": "boolean"},
    "language": {"type": "string", "enum": LANGUAGE_CODES},
    "available_from": {"type": "string", "description": "Local date-time like 2026-12-05T09:00."},
    "available_until": {"type": "string", "description": "Local date-time like 2026-12-05T21:00."},
}


def _exam_values(params, partial):
    """Validate exam fields; returns a dict of model field -> value for the ones given."""
    values = {}
    if "title" in params or not partial:
        values["title"] = _text(params, "title", max_length=200)
    if "description" in params:
        values["description"] = _text(params, "description", required=False)
    if "board" in params:
        values["board"] = _board(params.get("board"))
    if "class_level" in params:
        values["class_level"] = _class_level(params.get("class_level"))
    if params.get("category"):
        category = ExamCategory.objects.filter(slug=params["category"]).first()
        if category is None:
            raise ToolError(f"There is no category '{params['category']}'. Use reference_data.")
        values["category"] = category
    if "duration_minutes" in params or not partial:
        values["duration"] = _int(params, "duration_minutes", None if partial else 30, 1, 600)
    if "fee" in params:
        values["fee"] = _money(params["fee"], "fee")
    if "questions_per_attempt" in params:
        values["questions_per_attempt"] = _int(params, "questions_per_attempt", None, 1, 500)
    if "negative_marks" in params:
        values["negative_marks"] = _money(params["negative_marks"], "negative_marks")
    if "pass_percentage" in params:
        values["pass_percentage"] = _int(params, "pass_percentage", None, 0, 100)
    if "allow_retake" in params:
        values["allow_retake"] = bool(params["allow_retake"])
    if "language" in params:
        if params["language"] not in LANGUAGE_CODES:
            raise ToolError(f"'language' must be one of {', '.join(LANGUAGE_CODES)}.")
        values["language"] = params["language"]
    for key in ("available_from", "available_until"):
        if key in params:
            values[key] = _when(params[key], key)
    start, end = values.get("available_from"), values.get("available_until")
    if start and end and end <= start:
        raise ToolError("'available_until' must be later than 'available_from'.")
    return values


def _describe_values(values):
    parts = []
    for key, value in values.items():
        if key in ("title", "description"):
            continue
        if hasattr(value, "isoformat"):
            value = _iso(value)
        parts.append(f"{key.replace('_', ' ')}: {value if value not in (None, '') else '—'}")
    return ", ".join(parts)


def create_exam_prepare(params):
    values = _exam_values(params, partial=False)
    _text(params, "subject", max_length=100)
    details = _describe_values(values)
    return Plan(f"Create exam “{values['title']}” ({params['subject']}{', ' + details if details else ''}); "
                "it stays hidden until published", LOW)


def create_exam_execute(params, ctx):
    values = _exam_values(params, partial=False)
    with transaction.atomic():
        subject, _ = Subject.objects.get_or_create(name=_text(params, "subject", max_length=100))
        chapter = None
        if params.get("chapter"):
            chapter, _ = Chapter.objects.get_or_create(subject=subject, name=_text(params, "chapter", max_length=200))
        if "category" not in values and values.get("board"):
            values["category"] = ExamCategory.objects.filter(slug="school").first()
        exam = Exam.objects.create(subject=subject, chapter=chapter, is_active=False, **values)
    return ({"created_exam": _exam_row(exam),
             "next_steps": "The exam is hidden and has no questions yet. Add questions in the admin "
                           "(Generate with AI from a chapter PDF, or import a file), then publish it."},
            {"exam_id": exam.pk})


def create_exam_undo(data, ctx):
    exam = Exam.objects.filter(pk=data["exam_id"]).first()
    if exam is None:
        return "The exam was already deleted."
    if exam.attempts.exists():
        raise ToolError("Students have already taken this exam, so it cannot be removed. Close it instead.")
    exam.delete()
    return "Exam deleted."


def update_exam_prepare(params):
    exam = _exam(params.get("exam_id"))
    changes = params.get("changes") or {}
    if not isinstance(changes, dict) or not changes:
        raise ToolError("Give the fields to change in 'changes'.")
    unknown = set(changes) - set(EXAM_FIELDS)
    if unknown:
        raise ToolError(f"These fields cannot be changed here: {', '.join(sorted(unknown))}.")
    values = _exam_values(changes, partial=True)
    risk = HIGH if "fee" in values and values["fee"] != exam.fee else MEDIUM
    return Plan(f"Change exam #{exam.pk} “{exam.title}”: {_describe_values(values) or 'title/description'}", risk)


def update_exam_execute(params, ctx):
    exam = _exam(params["exam_id"])
    values = _exam_values(params["changes"], partial=True)
    old = {}
    for key, value in values.items():
        current = getattr(exam, key)
        old[key] = current.pk if hasattr(current, "pk") else (
            current.isoformat() if hasattr(current, "isoformat") else (
                str(current) if isinstance(current, Decimal) else current))
        setattr(exam, key, value)
    exam.full_clean()
    exam.save()
    return {"updated_exam": _exam_row(exam)}, {"exam_id": exam.pk, "old": old}


def update_exam_undo(data, ctx):
    exam = Exam.objects.filter(pk=data["exam_id"]).first()
    if exam is None:
        raise ToolError("The exam no longer exists.")
    for key, value in data["old"].items():
        field_obj = Exam._meta.get_field(key)
        if field_obj.is_relation:
            setattr(exam, f"{key}_id", value)
        elif key in ("available_from", "available_until"):
            setattr(exam, key, parse_datetime(value) if value else None)
        elif key in ("fee", "negative_marks"):
            setattr(exam, key, Decimal(value))
        else:
            setattr(exam, key, value)
    exam.save()
    return "Exam settings restored."


def set_exam_active_prepare(params):
    exam = _exam(params.get("exam_id"))
    active = bool(params.get("active"))
    if active:
        if not exam.exam_questions().exists():
            raise ToolError(f"Exam #{exam.pk} has no approved questions yet, so students could not take it. "
                            "Add and approve questions first.")
        ai_written = exam.exam_questions().filter(origin=Question.Origin.AI).count()
        risk = HIGH if ai_written else MEDIUM
        extra = f" (contains {ai_written} AI-written question(s))" if ai_written else ""
        return Plan(f"Publish exam #{exam.pk} “{exam.title}” for students{extra}", risk)
    return Plan(f"Close exam #{exam.pk} “{exam.title}” (students can no longer start it)", MEDIUM)


def set_exam_active_execute(params, ctx):
    exam = _exam(params["exam_id"])
    before = exam.is_active
    exam.is_active = bool(params["active"])
    exam.save(update_fields=["is_active"])
    return {"exam": _exam_row(exam)}, {"exam_id": exam.pk, "was_active": before}


def set_exam_active_undo(data, ctx):
    updated = Exam.objects.filter(pk=data["exam_id"]).update(is_active=data["was_active"])
    if not updated:
        raise ToolError("The exam no longer exists.")
    return "Exam visibility restored."


def approve_questions_prepare(params):
    exam = _exam(params.get("exam_id"))
    ids = params.get("question_ids") or []
    qs = exam.questions.filter(is_approved=False)
    if ids:
        qs = qs.filter(pk__in=ids)
    count = qs.count()
    if not count:
        raise ToolError("No questions waiting for review match.")
    return Plan(f"Approve {count} question(s) waiting for review in exam #{exam.pk} “{exam.title}” "
                "so they can appear in exams", HIGH)


def approve_questions_execute(params, ctx):
    exam = _exam(params["exam_id"])
    qs = exam.questions.filter(is_approved=False)
    if params.get("question_ids"):
        qs = qs.filter(pk__in=params["question_ids"])
    ids = list(qs.values_list("pk", flat=True))
    Question.objects.filter(pk__in=ids).update(is_approved=True)
    return {"approved": len(ids)}, {"question_ids": ids}


def approve_questions_undo(data, ctx):
    n = Question.objects.filter(pk__in=data["question_ids"]).update(is_approved=False)
    return f"{n} question(s) set back to waiting for review."


# ---- write tools: notices and notifications -------------------------------
def publish_notice_prepare(params):
    title = _text(params, "title", max_length=200)
    _text(params, "body")
    board = _board(params.get("board"))
    level = _class_level(params.get("class_level"))
    audience = " ".join(x for x in [board.name if board else "", f"Class {level}" if level else ""] if x)
    return Plan(f"Publish notice “{title}” to {audience or 'everyone'}", MEDIUM)


def publish_notice_execute(params, ctx):
    days = _int(params, "show_for_days", None, 1, 365)
    notice = Notice.objects.create(
        title=_text(params, "title", max_length=200), body=_text(params, "body"),
        board=_board(params.get("board")), class_level=_class_level(params.get("class_level")),
        ends_at=timezone.now() + timedelta(days=days) if days else None,
        created_by=ctx.user, created_by_ai=True,
    )
    return {"notice_id": notice.pk, "published": True}, {"notice_id": notice.pk}


def publish_notice_undo(data, ctx):
    Notice.objects.filter(pk=data["notice_id"]).update(is_published=False)
    return "Notice unpublished."


def _recipients(params):
    qs = _students().filter(is_active=True)
    usernames = params.get("usernames") or []
    if usernames:
        qs = qs.filter(username__in=usernames)
    board = _board(params.get("board"))
    if board:
        qs = qs.filter(profile__board=board)
    level = _class_level(params.get("class_level"))
    if level:
        qs = qs.filter(profile__class_level=level)
    if params.get("exam_id"):
        qs = qs.filter(attempts__exam=_exam(params["exam_id"])).distinct()
    return qs


def send_notification_prepare(params):
    title = _text(params, "title", max_length=200)
    _text(params, "body")
    if not any(params.get(k) for k in ("usernames", "board", "class_level", "exam_id", "all_students")):
        raise ToolError("Say who gets it: usernames, board, class_level, exam_id, or all_students=true.")
    count = _recipients(params).count()
    if not count:
        raise ToolError("No active students match.")
    return Plan(f"Send notification “{title}” to {count} student(s)", MEDIUM if count <= 1000 else HIGH)


def send_notification_execute(params, ctx):
    batch = f"ai-{timezone.now():%Y%m%d%H%M%S%f}"
    link = str(params.get("link") or "")
    if link and not link.startswith("/"):
        link = ""
    sent = notify(_recipients(params), _text(params, "title", max_length=200), _text(params, "body"),
                  link=link, batch=batch)
    return {"sent": sent}, {"batch": batch}


def send_notification_undo(data, ctx):
    n, _ = Notification.objects.filter(batch=data["batch"]).delete()
    return f"{n} notification(s) withdrawn."


# ---- write tools: students and wallets ----------------------------------------
def set_students_active_prepare(params):
    usernames = params.get("usernames") or []
    if not usernames:
        raise ToolError("Give the usernames.")
    users = [_student(u) for u in usernames]
    active = bool(params.get("active"))
    verb = "Re-activate" if active else "Deactivate (block sign-in for)"
    names = ", ".join(u.username for u in users[:10]) + ("…" if len(users) > 10 else "")
    risk = HIGH if (not active and len(users) > 5) else MEDIUM
    return Plan(f"{verb} {len(users)} student account(s): {names}", risk)


def set_students_active_execute(params, ctx):
    users = [_student(u) for u in params["usernames"]]
    before = {u.username: u.is_active for u in users}
    User.objects.filter(pk__in=[u.pk for u in users]).update(is_active=bool(params["active"]))
    return {"changed": len(users)}, {"before": before}


def set_students_active_undo(data, ctx):
    for username, was_active in data["before"].items():
        User.objects.filter(username=username, is_staff=False).update(is_active=was_active)
    return "Accounts restored."


def wallet_transaction_prepare(params):
    user = _student(_text(params, "username"))
    amount = _money(params.get("amount"))
    if amount <= 0:
        raise ToolError("'amount' must be more than zero.")
    kind = params.get("kind")
    if kind not in ("add_money", "refund"):
        raise ToolError("'kind' must be add_money or refund.")
    word = "Add" if kind == "add_money" else "Refund"
    return Plan(f"{word} ₹{amount} to the wallet of {user.username} ({_text(params, 'note')})", HIGH)


def wallet_transaction_execute(params, ctx):
    user = _student(params["username"])
    amount = _money(params["amount"])
    exam = _exam(params["exam_id"]) if params.get("exam_id") else None
    note = f"{_text(params, 'note', max_length=250)} (via AI, approved)"
    if params["kind"] == "add_money":
        txn = payments.add_money(user, amount, note=note, by=ctx.user, ai=True)
    else:
        txn = payments.refund(user, amount, note=note, exam=exam, by=ctx.user, ai=True)
    return {"new_balance": str(txn.balance_after)}, {"username": user.username, "amount": str(amount)}


def wallet_transaction_undo(data, ctx):
    user = _student(data["username"])
    try:
        txn = payments.adjust(user, -Decimal(data["amount"]), note="Reversal of an AI wallet change", by=ctx.user)
    except payments.PaymentError as exc:
        raise ToolError(f"Cannot reverse: {exc}")
    return f"Reversed. New balance ₹{txn.balance_after}."


# ---- write tools: website settings ---------------------------------------------
def set_registration_open_prepare(params):
    return Plan(("Open" if params.get("open") else "Close") + " new registrations", MEDIUM)


def set_registration_open_execute(params, ctx):
    site = SiteSettings.get()
    before = site.registration_open
    site.registration_open = bool(params["open"])
    site.save()
    return {"registration_open": site.registration_open}, {"before": before}


def set_registration_open_undo(data, ctx):
    site = SiteSettings.get()
    site.registration_open = data["before"]
    site.save()
    return "Registration setting restored."


def set_maintenance_mode_prepare(params):
    if params.get("on"):
        return Plan("Turn ON maintenance mode: students cannot use the site until it is turned off", HIGH)
    return Plan("Turn off maintenance mode", MEDIUM)


def set_maintenance_mode_execute(params, ctx):
    site = SiteSettings.get()
    before = {"on": site.maintenance_mode, "message": site.maintenance_message}
    site.maintenance_mode = bool(params["on"])
    if params.get("message"):
        site.maintenance_message = _text(params, "message", max_length=300)
    site.save()
    return {"maintenance_mode": site.maintenance_mode}, before


def set_maintenance_mode_undo(data, ctx):
    site = SiteSettings.get()
    site.maintenance_mode, site.maintenance_message = data["on"], data["message"]
    site.save()
    return "Maintenance setting restored."


def schedule_task_prepare(params):
    instruction = _text(params, "instruction", max_length=1000)
    at = parse_time(str(params.get("time") or ""))
    if at is None:
        raise ToolError("'time' must be like 22:00.")
    return Plan(f"Every day at {at:%H:%M}: {instruction}", MEDIUM)


def schedule_task_execute(params, ctx):
    task = ScheduledTask.objects.create(
        instruction=_text(params, "instruction", max_length=1000), run_at=parse_time(str(params["time"])),
        created_by=ctx.user, created_by_ai=True,
    )
    if task.due_time() <= timezone.now():
        task.last_run_at = timezone.now()  # first run is tomorrow, not straight away
        task.save(update_fields=["last_run_at"])
    return {"task_id": task.pk}, {"task_id": task.pk}


def schedule_task_undo(data, ctx):
    ScheduledTask.objects.filter(pk=data["task_id"]).delete()
    return "Scheduled task removed."


def cancel_scheduled_task_prepare(params):
    task = ScheduledTask.objects.filter(pk=_int(params, "task_id")).first()
    if task is None:
        raise ToolError("No such scheduled task. Use list_scheduled_tasks.")
    return Plan(f"Stop scheduled task #{task.pk} ({task})", LOW)


def cancel_scheduled_task_execute(params, ctx):
    task = ScheduledTask.objects.get(pk=_int(params, "task_id"))
    before = task.enabled
    task.enabled = False
    task.save(update_fields=["enabled"])
    return {"stopped": task.pk}, {"task_id": task.pk, "enabled": before}


def cancel_scheduled_task_undo(data, ctx):
    ScheduledTask.objects.filter(pk=data["task_id"]).update(enabled=data["enabled"])
    return "Scheduled task restored."


# ---- write tools: marksheets ----------------------------------------------------------
def _marksheet_students(params):
    students = marksheets.students_for(_board(params.get("board")), _class_level(params.get("class_level")))
    usernames = params.get("usernames") or []
    if usernames:
        students = students.filter(username__in=usernames)
    return students


def _date(params, key):
    value = params.get(key)
    if not value:
        return None
    from django.utils.dateparse import parse_date

    parsed = parse_date(str(value))
    if parsed is None:
        raise ToolError(f"'{key}' must be a date like 2026-12-05.")
    return parsed


def create_marksheets_prepare(params):
    if not any(params.get(k) for k in ("usernames", "board", "class_level", "all_students")):
        raise ToolError("Say whose marksheets: usernames, board, class_level, or all_students=true.")
    _date(params, "date_from"), _date(params, "date_to")
    count = _marksheet_students(params).count()
    if not count:
        raise ToolError("No active students match who have finished an exam.")
    if count > 500:
        raise ToolError(f"{count} students match; at most 500 at a time. Choose a board and class.")
    title = _text(params, "title", required=False, max_length=200) or "an automatic title"
    shown = "students see them at once" if params.get("publish", True) else "hidden until published"
    if params.get("email", True) and SiteSettings.get().email_marksheets:
        shown += "; each is emailed to the student when ready"
    return Plan(f"Create AI marksheets (“{title}”) for {count} student(s); {shown}", MEDIUM if count <= 100 else HIGH)


def create_marksheets_execute(params, ctx):
    created, skipped = marksheets.create_for_students(
        _marksheet_students(params), by=ctx.user, title=_text(params, "title", required=False, max_length=200),
        board=_board(params.get("board")), class_level=_class_level(params.get("class_level")),
        date_from=_date(params, "date_from"), date_to=_date(params, "date_to"),
        published=bool(params.get("publish", True)), email=bool(params.get("email", True)),
    )
    result = {"created": len(created), "skipped_no_results": skipped[:50],
              "average_percent": _rupees(sum(m.percentage for m in created) / len(created)) if created else None,
              "admin_page": "/admin/results/marksheet/"}
    return result, {"marksheet_ids": [m.pk for m in created]}


def create_marksheets_undo(data, ctx):
    n = Marksheet.objects.filter(pk__in=data["marksheet_ids"]).update(is_published=False)
    return f"{n} marksheet(s) hidden from students."


# ---- registry -----------------------------------------------------------------------
_BOARD = {"type": "string", "description": "Board code or name, e.g. CBSE or TBSE."}
_CLASS = {"type": "integer", "description": "Class 1 to 12."}
_DAYS = {"type": "integer", "description": "Period in days, counting today (1 = today)."}

TOOLS = [
    Tool("site_overview", "Counts for the whole portal: students (new in the period), exams, attempts, "
         "questions waiting for review, fee income, maintenance and registration status.",
         {"days": _DAYS}, run=site_overview),
    Tool("list_students", "Find student accounts (never staff). Newest first.",
         {"search": {"type": "string", "description": "Part of a name, username or email."},
          "joined_within_days": _DAYS, "board": _BOARD, "class_level": _CLASS,
          "limit": {"type": "integer", "description": "At most 100; default 25."}}, run=list_students),
    Tool("list_exams", "Find exams with their id, board, class, fee, duration, schedule and number of "
         "questions ready.",
         {"search": {"type": "string"}, "board": _BOARD, "class_level": _CLASS,
          "status": {"type": "string", "enum": ["active", "inactive", "all"]}}, run=list_exams),
    Tool("exam_results_report", "Results of finished attempts in a period: per exam attempts, average %, "
         "passes, top score. Use days=1 for today's report.",
         {"days": _DAYS, "exam_id": {"type": "integer"}}, run=exam_results_report),
    Tool("revenue_report", "Exam fee income, refunds and wallet top-ups in a period, by exam and by day.",
         {"days": _DAYS}, run=revenue_report),
    Tool("students_without_enough_balance", "Active students whose wallet balance is below an amount, e.g. "
         "the fee of an exam: these have not paid in enough money to take it.",
         {"below": {"type": "number", "description": "Rupees."}, "board": _BOARD, "class_level": _CLASS},
         ["below"], run=students_without_enough_balance),
    Tool("question_bank_status", "Questions of an exam by type, how many are approved and how many "
         "(AI-written) wait for review, and its languages.",
         {"exam_id": {"type": "integer"}}, ["exam_id"], run=question_bank_status),
    Tool("reference_data", "Boards, categories, subjects with chapters, exam languages and today's date. "
         "Look here before creating exams.", {}, run=reference_data),
    Tool("list_notices", "Notices (announcements) on the website.", {}, run=list_notices),
    Tool("upi_payments", "UPI payments students reported (amount, UTR, status). Approving them is done by staff "
         "in the admin after checking the bank or UPI app, never by you.",
         {"status": {"type": "string", "enum": ["pending", "approved", "rejected", "all"]}}, run=upi_payments),
    Tool("list_scheduled_tasks", "Daily tasks you run automatically.", {}, run=list_scheduled_tasks),

    Tool("create_exam", "Create a new exam. It is created hidden, without questions; tell the super admin to "
         "add questions (admin: Generate with AI from a chapter PDF, or import), then publish it.",
         {**EXAM_FIELDS, "subject": {"type": "string", "description": "e.g. Physics; created if new."},
          "chapter": {"type": "string", "description": "Optional chapter name; created if new."}},
         ["title", "subject", "duration_minutes"],
         prepare=create_exam_prepare, execute=create_exam_execute, undo=create_exam_undo),
    Tool("update_exam", "Change an exam's settings (schedule, duration, fee, board, class, ...). Changing a fee "
         "always waits for the super admin's approval.",
         {"exam_id": {"type": "integer"},
          "changes": {"type": "object", "properties": EXAM_FIELDS, "additionalProperties": False}},
         ["exam_id", "changes"], prepare=update_exam_prepare, execute=update_exam_execute, undo=update_exam_undo),
    Tool("set_exam_active", "Publish an exam (students can see and start it) or close it.",
         {"exam_id": {"type": "integer"}, "active": {"type": "boolean"}}, ["exam_id", "active"],
         prepare=set_exam_active_prepare, execute=set_exam_active_execute, undo=set_exam_active_undo),
    Tool("approve_questions", "Approve questions waiting for review so they are used in exams. Always waits "
         "for the super admin's approval: a teacher should have checked them.",
         {"exam_id": {"type": "integer"},
          "question_ids": {"type": "array", "items": {"type": "integer"},
                           "description": "Omit to approve all waiting questions of the exam."}},
         ["exam_id"], prepare=approve_questions_prepare, execute=approve_questions_execute,
         undo=approve_questions_undo),
    Tool("publish_notice", "Publish a notice on the home page and dashboard, for everyone or one board/class.",
         {"title": {"type": "string"}, "body": {"type": "string"}, "board": _BOARD, "class_level": _CLASS,
          "show_for_days": {"type": "integer", "description": "Hide it after this many days; omit to keep it."}},
         ["title", "body"], prepare=publish_notice_prepare, execute=publish_notice_execute,
         undo=publish_notice_undo),
    Tool("send_notification", "Send a notification to students (shown under the bell). Choose recipients with "
         "usernames, board, class_level, exam_id (students who took that exam) or all_students.",
         {"title": {"type": "string"}, "body": {"type": "string"},
          "link": {"type": "string", "description": "Optional page on this site, e.g. /dashboard/"},
          "usernames": {"type": "array", "items": {"type": "string"}}, "board": _BOARD, "class_level": _CLASS,
          "exam_id": {"type": "integer"}, "all_students": {"type": "boolean"}},
         ["title", "body"], prepare=send_notification_prepare, execute=send_notification_execute,
         undo=send_notification_undo),
    Tool("set_students_active", "Deactivate (block sign-in) or re-activate student accounts. Never deletes "
         "anything and never touches staff accounts.",
         {"usernames": {"type": "array", "items": {"type": "string"}}, "active": {"type": "boolean"},
          "reason": {"type": "string"}}, ["usernames", "active", "reason"],
         prepare=set_students_active_prepare, execute=set_students_active_execute,
         undo=set_students_active_undo),
    Tool("wallet_transaction", "Add money a student has paid (cash or bank) to their wallet, or refund an exam "
         "fee. Always waits for the super admin's approval.",
         {"username": {"type": "string"}, "kind": {"type": "string", "enum": ["add_money", "refund"]},
          "amount": {"type": "number", "description": "Rupees, more than 0."},
          "note": {"type": "string", "description": "Why, e.g. 'Cash received at office, receipt 42'."},
          "exam_id": {"type": "integer", "description": "For a refund: the exam."}},
         ["username", "kind", "amount", "note"], prepare=wallet_transaction_prepare,
         execute=wallet_transaction_execute, undo=wallet_transaction_undo),
    Tool("set_registration_open", "Open or close sign-up for new students.",
         {"open": {"type": "boolean"}}, ["open"], prepare=set_registration_open_prepare,
         execute=set_registration_open_execute, undo=set_registration_open_undo),
    Tool("set_maintenance_mode", "Turn maintenance mode on (students see a 'back soon' page) or off. "
         "Turning it on always waits for approval.",
         {"on": {"type": "boolean"}, "message": {"type": "string"}}, ["on"],
         prepare=set_maintenance_mode_prepare, execute=set_maintenance_mode_execute,
         undo=set_maintenance_mode_undo),
    Tool("create_marksheets", "Create marksheets automatically from exam results: each student's best attempt "
         "per exam, grouped by subject, CBSE grades, total, CGPA and an AI-written teacher's remark. Choose students "
         "by usernames, board and class_level (from their profile; only that board/class's exams count), or "
         "all_students. Optionally limit to exams taken between date_from and date_to.",
         {"usernames": {"type": "array", "items": {"type": "string"}}, "board": _BOARD, "class_level": _CLASS,
          "all_students": {"type": "boolean"},
          "title": {"type": "string", "description": "e.g. 'Half-yearly marksheet 2026'."},
          "date_from": {"type": "string", "description": "YYYY-MM-DD"},
          "date_to": {"type": "string", "description": "YYYY-MM-DD"},
          "publish": {"type": "boolean", "description": "Students see them at once (default true)."},
          "email": {"type": "boolean", "description": "Email each marksheet to the student (and parent) when it "
                                                      "is ready (default true; needs automatic emails on in site "
                                                      "settings)."}},
         [], prepare=create_marksheets_prepare, execute=create_marksheets_execute, undo=create_marksheets_undo),
    Tool("schedule_task", "Run an instruction for you every day at a set time (Indian time), e.g. 'Write "
         "today's exam report' at 22:00. Each run is saved as a conversation and the super admins are notified.",
         {"instruction": {"type": "string"}, "time": {"type": "string", "description": "24-hour HH:MM."}},
         ["instruction", "time"], prepare=schedule_task_prepare, execute=schedule_task_execute,
         undo=schedule_task_undo),
    Tool("cancel_scheduled_task", "Stop a daily scheduled task.", {"task_id": {"type": "integer"}}, ["task_id"],
         prepare=cancel_scheduled_task_prepare, execute=cancel_scheduled_task_execute,
         undo=cancel_scheduled_task_undo),
]
TOOLS_BY_NAME = {t.name: t for t in TOOLS}
