from django.conf import settings
from django.contrib.auth.decorators import login_required
from django.http import Http404
from django.shortcuts import get_object_or_404, redirect, render

from exams.models import Exam

from .models import Attempt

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
