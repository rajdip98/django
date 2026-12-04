from django.conf import settings
from django.contrib import messages
from django.contrib.auth.decorators import login_required
from django.http import Http404
from django.db import IntegrityError, transaction
from django.db.models import Count, Max, Q
from django.shortcuts import get_object_or_404, redirect, render
from django.utils import timezone
from django.views.decorators.http import require_POST

from results.models import Attempt

from .models import Chapter, Exam, ExamCategory, Question, Subject


def _published_exams():
    """Active exams with at least one approved, auto-graded question (open yet or not)."""
    return (
        Exam.objects.filter(is_active=True)
        .select_related("subject", "category", "chapter")
        .annotate(num_questions=Count("questions", filter=Question.exam_ready_q("questions__")))
        .filter(num_questions__gt=0)
    )


def _available_exams():
    """Exams a student can start right now."""
    return _published_exams().filter(Exam.open_filter())


def _categories_with_counts():
    open_ids = _available_exams().values("id")
    return ExamCategory.objects.annotate(
        open_exams=Count("exams", filter=Q(exams__id__in=open_ids), distinct=True)
    ).order_by("order", "name")  # Meta.ordering is not applied to GROUP BY queries


def home(request):
    if request.user.is_authenticated:
        return redirect("dashboard")
    stats = {
        "exams": _available_exams().count(),
        "subjects": Subject.objects.count(),
    }
    return render(request, "home.html", {"stats": stats, "categories": _categories_with_counts()})


@login_required
def dashboard(request):
    exams = _available_exams()
    upcoming = _published_exams().filter(available_from__gt=timezone.now()).order_by("available_from")

    category_slug = request.GET.get("category", "")
    selected_category = ExamCategory.objects.filter(slug=category_slug).first() if category_slug else None
    if selected_category:
        exams = exams.filter(category=selected_category)
        upcoming = upcoming.filter(category=selected_category)

    subject_id = request.GET.get("subject", "")
    if subject_id.isdigit():
        exams = exams.filter(subject_id=subject_id)
        upcoming = upcoming.filter(subject_id=subject_id)

    chapter_id = request.GET.get("chapter", "")
    if chapter_id.isdigit():
        exams = exams.filter(chapter_id=chapter_id)
        upcoming = upcoming.filter(chapter_id=chapter_id)

    chapters = Chapter.objects.filter(exams__in=_available_exams().values("id")).select_related("subject")
    if subject_id.isdigit():
        chapters = chapters.filter(subject_id=subject_id)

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
        "upcoming_exams": upcoming[:5],
        "categories": _categories_with_counts(),
        "selected_category": selected_category,
        "subjects": Subject.objects.filter(exams__in=_available_exams().values("id")).distinct(),
        "selected_subject": subject_id,
        "chapters": chapters.distinct(),
        "selected_chapter": chapter_id,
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
    exam = get_object_or_404(_published_exams(), pk=pk)
    is_open = _available_exams().filter(pk=pk).exists()
    attempts = Attempt.objects.filter(student=request.user, exam=exam)
    open_attempt = attempts.filter(status=Attempt.Status.IN_PROGRESS).first()
    already_submitted = attempts.exclude(status=Attempt.Status.IN_PROGRESS).exists()
    return render(request, "exams/exam_detail.html", {
        "exam": exam,
        "is_open": is_open,
        "open_attempt": open_attempt,
        "can_start": open_attempt is not None or (
            is_open and (exam.allow_retake or not already_submitted)
        ),
        "last_attempt": attempts.exclude(status=Attempt.Status.IN_PROGRESS).first(),
        "revision_count": exam.revision_questions.count(),
    })


@login_required
def revision(request, pk):
    """Short and conceptual questions with model answers, for study rather than grading."""
    exam = get_object_or_404(_published_exams(), pk=pk)
    questions = exam.revision_questions
    if not questions.exists():
        raise Http404("This exam has no revision questions.")
    return render(request, "exams/revision.html", {"exam": exam, "questions": questions})


@login_required
@require_POST
def start_exam(request, pk):
    exam = get_object_or_404(_published_exams(), pk=pk)
    attempts = Attempt.objects.filter(student=request.user, exam=exam)

    open_attempt = attempts.filter(status=Attempt.Status.IN_PROGRESS).first()
    if open_attempt:
        return redirect("take_exam", attempt_id=open_attempt.pk)

    if not _available_exams().filter(pk=exam.pk).exists():
        messages.error(request, "This exam is not open right now.")
        return redirect("exam_detail", pk=exam.pk)

    if not exam.allow_retake and attempts.exists():
        messages.info(request, "You have already taken this exam.")
        return redirect("result_detail", attempt_id=attempts.first().pk)

    try:
        with transaction.atomic():
            attempt = Attempt.objects.create(student=request.user, exam=exam)
            attempt.assign_questions()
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
    attempt.ensure_paper()
    return render(request, "exams/exam.html", {
        "attempt": attempt,
        "exam": attempt.exam,
        "slots": attempt.paper(),
        "seconds_left": attempt.seconds_left,
    })


@login_required
@require_POST
def submit_exam(request, attempt_id):
    attempt, response = _get_open_attempt(request, attempt_id)
    if response:
        return response

    # Read answers only for questions on this attempt's paper. Choice questions
    # post a choice id; fill-in-the-blank questions post the typed text.
    types = dict(attempt.slots.values_list("question_id", "question__question_type"))
    selected = {}
    for q_id, q_type in types.items():
        value = request.POST.get(f"question_{q_id}", "")
        if q_type in Question.CHOICE_TYPES:
            if value.isdigit():
                selected[q_id] = int(value)
        elif value.strip():
            selected[q_id] = value

    attempt.finalize(selected)
    messages.success(request, "Your answers have been submitted.")
    return redirect("result_detail", attempt_id=attempt.pk)
