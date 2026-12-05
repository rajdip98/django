from datetime import timedelta

from django.conf import settings
from django.contrib import messages
from django.contrib.auth.decorators import login_required
from django.http import Http404
from django.shortcuts import get_object_or_404, redirect, render
from django.urls import reverse
from django.utils import timezone
from django.views.decorators.cache import never_cache
from django.views.decorators.http import require_POST

from exams.models import Exam

from . import mailing
from . import marksheet as ms
from .models import Attempt, Marksheet

FINISHED = [Attempt.Status.SUBMITTED, Attempt.Status.EXPIRED]


class _StillRunning(Exception):
    pass


def _finished_attempt_for(request, attempt_id):
    attempt = get_object_or_404(Attempt.objects.select_related("exam__subject", "student"), pk=attempt_id)
    if attempt.student != request.user and not request.user.is_staff:
        raise Http404
    if attempt.status == Attempt.Status.IN_PROGRESS:
        # Time already up (the student closed the page): mark it now, so the result can be shown.
        if attempt.is_past_deadline(settings.EXAM_SUBMIT_GRACE_SECONDS):
            attempt.finalize(expired=True)
        elif attempt.student == request.user:
            raise _StillRunning
        else:
            raise Http404
    return attempt


def _resume(attempt_id):
    return redirect("take_exam", attempt_id=attempt_id)


@login_required
def result_detail(request, attempt_id):
    try:
        attempt = _finished_attempt_for(request, attempt_id)
    except _StillRunning:
        return _resume(attempt_id)
    answers = {a.question_id: a for a in attempt.answers.all()}
    review = []
    for slot in attempt.paper():
        slot.answer = answers.get(slot.question_id)
        if slot.answer:
            review.append(slot)
    return render(request, "result.html", {
        "attempt": attempt,
        "review": review,
        "rank": _rank_of(attempt),
    })


@login_required
def my_results(request):
    attempts = (
        Attempt.objects.filter(student=request.user, status__in=FINISHED)
        .select_related("exam__subject")
    )
    return render(request, "results/my_results.html", {"attempts": attempts})


def _leaderboard_rows(exam):
    """Best finished attempt per student, ranked by score then by time taken."""
    best = {}
    attempts = Attempt.objects.filter(exam=exam, status__in=FINISHED).select_related("student")
    for a in attempts:
        key = (-a.score, a.time_taken, a.submitted_at)
        current = best.get(a.student_id)
        if current is None or key < current[0]:
            best[a.student_id] = (key, a)
    return [a for _, a in sorted(best.values(), key=lambda pair: pair[0])]


def _rank_of(attempt):
    for position, a in enumerate(_leaderboard_rows(attempt.exam), start=1):
        if a.pk == attempt.pk:
            return position
    return None


@login_required
def leaderboard_index(request):
    exams = Exam.objects.filter(is_active=True).select_related("subject")
    return render(request, "results/leaderboard_index.html", {"exams": exams})


@login_required
def leaderboard(request, exam_id):
    exam = get_object_or_404(Exam, pk=exam_id, is_active=True)
    rows = _leaderboard_rows(exam)[:50]
    return render(request, "results/leaderboard.html", {"exam": exam, "rows": rows})


@login_required
def certificate(request, attempt_id):
    try:
        attempt = _finished_attempt_for(request, attempt_id)
    except _StillRunning:
        return _resume(attempt_id)
    if not attempt.passed:
        raise Http404("A certificate is only issued for a passed exam.")
    return render(request, "results/certificate.html", {"attempt": attempt})


# ---- marksheets ------------------------------------------------------------------
MARKSHEETS_PER_DAY = 10  # made or refreshed by a student themself (each asks the AI once)


def _made_today(user):
    since = timezone.now() - timedelta(days=1)
    return Marksheet.objects.filter(student=user, created_by=user, updated_at__gte=since).count()


@login_required
def my_marksheets(request):
    profile = getattr(request.user, "profile", None)
    if request.method == "POST":
        if _made_today(request.user) >= MARKSHEETS_PER_DAY:
            messages.error(request, "You have made enough marksheets for today. Please try again tomorrow.")
            return redirect("my_marksheets")
        scoped = request.POST.get("scope") == "class" and profile is not None
        try:
            sheet = ms.create_marksheet(
                request.user, by=request.user,
                board=profile.board if scoped else None,
                class_level=profile.class_level if scoped else None,
            )
        except ms.MarksheetError:
            messages.error(request, "Finish at least one exam first: the marksheet is made from your results.")
            return redirect("my_marksheets")
        return redirect("marksheet_detail", pk=sheet.pk)
    sheets = Marksheet.objects.filter(student=request.user, is_published=True)
    has_results = Attempt.objects.filter(student=request.user, status__in=FINISHED).exists()
    can_scope = bool(profile and (profile.board_id or profile.class_level))
    return render(request, "results/marksheets.html", {
        "sheets": sheets, "has_results": has_results, "can_scope": can_scope, "profile": profile,
    })


def _sheet_for(request, pk):
    sheet = get_object_or_404(Marksheet.objects.select_related("student__profile", "board"), pk=pk)
    is_owner = sheet.student_id == request.user.id and sheet.is_published
    if not (is_owner or request.user.has_perm("results.view_marksheet")):
        raise Http404
    return sheet, is_owner


@never_cache
@login_required
def marksheet_detail(request, pk):
    sheet, is_owner = _sheet_for(request, pk)
    waiting = (sheet.remark_status == Marksheet.RemarkStatus.PENDING
               and sheet.updated_at > timezone.now() - timedelta(minutes=3))
    newer = ms.attempts_for(sheet.student, sheet.board, sheet.class_level, sheet.date_from, sheet.date_to).filter(
        submitted_at__gt=sheet.updated_at).count() if not sheet.date_to else 0
    return render(request, "results/marksheet.html", {
        "sheet": sheet, "is_owner": is_owner, "waiting": waiting, "newer": newer,
        "verify_url": request.build_absolute_uri(reverse("marksheet_verify", args=[sheet.verify_code])),
        "grades": ms.GRADES, "grade_words": ms.GRADE_WORDS,
    })


@require_POST
@login_required
def marksheet_refresh(request, pk):
    sheet, is_owner = _sheet_for(request, pk)
    if not (is_owner or request.user.has_perm("results.change_marksheet")):
        raise Http404
    recently = sheet.updated_at > timezone.now() - timedelta(minutes=10)
    if is_owner and (recently or _made_today(request.user) >= MARKSHEETS_PER_DAY):
        messages.info(request, "This marksheet was updated a short while ago. Try again later.")
        return redirect("marksheet_detail", pk=pk)
    try:
        ms.refresh(sheet)
        messages.success(request, "Marksheet updated with your latest results.")
    except ms.MarksheetError as exc:
        messages.error(request, str(exc))
    return redirect("marksheet_detail", pk=pk)


EMAIL_AGAIN_AFTER = timedelta(minutes=10)


@require_POST
@login_required
def marksheet_email(request, pk):
    """Email the marksheet to the student (and their parent / guardian) now."""
    sheet, is_owner = _sheet_for(request, pk)
    if not (is_owner or request.user.has_perm("results.change_marksheet")):
        raise Http404
    if not sheet.is_published:
        messages.error(request, "Let the student see this marksheet before emailing it.")
        return redirect("marksheet_detail", pk=pk)
    to, cc = mailing.recipients(sheet)
    if not to and not cc:
        messages.error(request, "There is no email address to send it to. Add one on the profile page."
                       if is_owner else "This student has no email address.")
        return redirect("marksheet_detail", pk=pk)
    if is_owner and sheet.emailed_at and sheet.emailed_at > timezone.now() - EMAIL_AGAIN_AFTER:
        messages.info(request, "This marksheet was emailed a few minutes ago. Please check your inbox and spam "
                               "folder, or try again later.")
        return redirect("marksheet_detail", pk=pk)
    mailing.queue_send([sheet.pk], base_url=request.build_absolute_uri("/"))
    messages.success(request, f"Sending the marksheet to {', '.join(to + cc)}. It should arrive in a minute.")
    return redirect("marksheet_detail", pk=pk)


def marksheet_verify(request, code):
    """Public page to check that a printed marksheet is genuine."""
    sheet = Marksheet.objects.select_related("student").filter(verify_code=code.upper(), is_published=True).first()
    response = render(request, "results/marksheet_verify.html", {"sheet": sheet, "code": code}, status=200 if sheet else 404)
    response["X-Robots-Tag"] = "noindex"
    return response
