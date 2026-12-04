from django.conf import settings
from django.contrib import messages
from django.contrib.auth.decorators import login_required
from django.db import IntegrityError
from django.db.models import Count, Max, Q
from django.shortcuts import get_object_or_404, redirect, render
from django.views.decorators.http import require_POST

from results.models import Attempt

from .models import Exam, Subject


def home(request):
    if request.user.is_authenticated:
        return redirect("dashboard")
    stats = {
        "exams": Exam.objects.filter(is_active=True).count(),
        "subjects": Subject.objects.count(),
    }
    return render(request, "home.html", {"stats": stats})


def _available_exams():
    return (
        Exam.objects.filter(is_active=True)
        .select_related("subject")
        .annotate(num_questions=Count("questions"))
        .filter(num_questions__gt=0)
    )


@login_required
def dashboard(request):
    exams = _available_exams()
    subject_id = request.GET.get("subject")
    if subject_id and subject_id.isdigit():
        exams = exams.filter(subject_id=subject_id)

    attempts = Attempt.objects.filter(student=request.user)
    summary = attempts.values("exam_id").annotate(
        best=Max("score", filter=~Q(status=Attempt.Status.IN_PROGRESS)),
        submitted=Count("id", filter=~Q(status=Attempt.Status.IN_PROGRESS)),
        open=Count("id", filter=Q(status=Attempt.Status.IN_PROGRESS)),
    )
    by_exam = {row["exam_id"]: row for row in summary}

    exam_rows = []
    for exam in exams:
        row = by_exam.get(exam.id, {})
        exam_rows.append({
            "exam": exam,
            "best": row.get("best"),
            "submitted": row.get("submitted", 0),
            "in_progress": row.get("open", 0) > 0,
            "can_start": exam.allow_retake or not row.get("submitted"),
        })

    finished = attempts.exclude(status=Attempt.Status.IN_PROGRESS).select_related("exam")
    recent = list(finished[:5])
    context = {
        "exam_rows": exam_rows,
        "subjects": Subject.objects.filter(exams__is_active=True).distinct(),
        "selected_subject": subject_id,
        "recent_attempts": recent,
        "stats": {
            "taken": finished.count(),
            "passed": sum(1 for a in finished if a.passed),
            "available": len(exam_rows),
        },
    }
    return render(request, "dashboard.html", context)


@login_required
def exam_detail(request, pk):
    exam = get_object_or_404(_available_exams(), pk=pk)
    attempts = Attempt.objects.filter(student=request.user, exam=exam)
    open_attempt = attempts.filter(status=Attempt.Status.IN_PROGRESS).first()
    already_submitted = attempts.exclude(status=Attempt.Status.IN_PROGRESS).exists()
    return render(request, "exams/exam_detail.html", {
        "exam": exam,
        "open_attempt": open_attempt,
        "can_start": open_attempt is not None or exam.allow_retake or not already_submitted,
        "last_attempt": attempts.exclude(status=Attempt.Status.IN_PROGRESS).first(),
    })


@login_required
@require_POST
def start_exam(request, pk):
    exam = get_object_or_404(_available_exams(), pk=pk)
    attempts = Attempt.objects.filter(student=request.user, exam=exam)

    open_attempt = attempts.filter(status=Attempt.Status.IN_PROGRESS).first()
    if open_attempt:
        return redirect("take_exam", attempt_id=open_attempt.pk)

    if not exam.allow_retake and attempts.exists():
        messages.info(request, "You have already taken this exam.")
        return redirect("result_detail", attempt_id=attempts.first().pk)

    try:
        attempt = Attempt.objects.create(student=request.user, exam=exam)
    except IntegrityError:
        # A double click started an attempt in parallel; resume that one.
        attempt = attempts.get(status=Attempt.Status.IN_PROGRESS)
    return redirect("take_exam", attempt_id=attempt.pk)


def _get_open_attempt(request, attempt_id):
    """Return (attempt, redirect_response). Only one of them is set."""
    attempt = get_object_or_404(
        Attempt.objects.select_related("exam"), pk=attempt_id, student=request.user
    )
    if attempt.is_finished:
        return None, redirect("result_detail", attempt_id=attempt.pk)
    if attempt.is_past_deadline(settings.EXAM_SUBMIT_GRACE_SECONDS):
        attempt.finalize(expired=True)
        messages.warning(request, "Time ran out before your answers were submitted.")
        return None, redirect("result_detail", attempt_id=attempt.pk)
    return attempt, None


@login_required
def take_exam(request, attempt_id):
    attempt, response = _get_open_attempt(request, attempt_id)
    if response:
        return response
    questions = attempt.exam.questions.prefetch_related("choices")
    return render(request, "exams/exam.html", {
        "attempt": attempt,
        "exam": attempt.exam,
        "questions": questions,
        "seconds_left": attempt.seconds_left,
    })


@login_required
@require_POST
def submit_exam(request, attempt_id):
    attempt, response = _get_open_attempt(request, attempt_id)
    if response:
        return response

    selected = {}
    for key, value in request.POST.items():
        if key.startswith("question_"):
            q_id, c_id = key.removeprefix("question_"), value
            if q_id.isdigit() and c_id.isdigit():
                selected[int(q_id)] = int(c_id)

    attempt.finalize(selected)
    messages.success(request, "Your answers have been submitted.")
    return redirect("result_detail", attempt_id=attempt.pk)
