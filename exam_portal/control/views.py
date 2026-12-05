"""The super admin's AI control centre. Every view is for active superusers only."""
from functools import wraps

from django.contrib import messages
from django.contrib.auth.decorators import login_required
from django.core.exceptions import PermissionDenied
from django.http import JsonResponse
from django.shortcuts import get_object_or_404, redirect, render
from django.template.loader import render_to_string
from django.utils.http import url_has_allowed_host_and_scheme
from django.views.decorators.http import require_GET, require_POST

from portal.models import SiteSettings

from . import actions, agent
from .models import AIAction, ControlEvent, ControlSettings, Conversation, ScheduledTask

MAX_MESSAGE = 4000


def superuser_required(view):
    @login_required
    @wraps(view)
    def wrapper(request, *args, **kwargs):
        if not (request.user.is_active and request.user.is_superuser):
            raise PermissionDenied("Only super admins can use the AI control centre.")
        return view(request, *args, **kwargs)
    return wrapper


def _back(request, default):
    target = request.POST.get("next") or request.GET.get("next")
    if target and url_has_allowed_host_and_scheme(target, {request.get_host()}, request.is_secure()):
        return redirect(target)
    return redirect(default)


@superuser_required
def index(request):
    return render(request, "control/index.html", {
        "control": ControlSettings.get(),
        "site": SiteSettings.get(request),
        "modes": ControlSettings.Mode.choices,
        "pending": AIAction.objects.filter(status=AIAction.Status.PENDING).select_related("conversation"),
        "conversations": Conversation.objects.select_related("user")[:15],
        "schedules": ScheduledTask.objects.all(),
        "recent_actions": AIAction.objects.exclude(status=AIAction.Status.PENDING)
                                          .select_related("decided_by")[:15],
        "events": ControlEvent.objects.select_related("user")[:10],
    })


SETTING_CHANGES = {
    # name: (description, function(control, site, request) -> None)
    "pause": "Paused the AI",
    "resume": "Resumed the AI",
    "revoke": "Revoked the AI's permission to change things",
    "restore": "Restored the AI's permission to change things",
    "maintenance_on": "Turned on emergency maintenance mode",
    "maintenance_off": "Turned off maintenance mode",
    "mode": "Changed the AI mode",
}


@superuser_required
@require_POST
def change_settings(request):
    change = request.POST.get("change")
    if change not in SETTING_CHANGES:
        messages.error(request, "Unknown setting.")
        return redirect("control:index")
    control, site = ControlSettings.get(), SiteSettings.get()
    description = SETTING_CHANGES[change]
    if change in ("pause", "resume"):
        control.ai_paused = change == "pause"
    elif change in ("revoke", "restore"):
        control.ai_access_revoked = change == "revoke"
        if control.ai_access_revoked:
            n = actions.cancel_pending(request.user, "Cancelled: the AI's permission to change things was revoked.")
            description += f" ({n} waiting change(s) cancelled)"
    elif change in ("maintenance_on", "maintenance_off"):
        site.maintenance_mode = change == "maintenance_on"
        site.save()
    elif change == "mode":
        mode = request.POST.get("mode")
        if mode not in ControlSettings.Mode.values:
            messages.error(request, "Unknown mode.")
            return redirect("control:index")
        control.mode = mode
        description = f"Set the AI mode to {control.get_mode_display().split(':')[0]}"
        if mode == ControlSettings.Mode.MANUAL:
            n = actions.cancel_pending(request.user, "Cancelled: the AI was switched to manual mode.")
            description += f" ({n} waiting change(s) cancelled)" if n else ""
    control.updated_by = request.user
    control.save()
    ControlEvent.objects.create(user=request.user, description=description[:300])
    messages.success(request, description + ".")
    return _back(request, "control:index")


def _clean_message(request):
    return (request.POST.get("message") or "").strip()[:MAX_MESSAGE]


@superuser_required
@require_POST
def new_conversation(request):
    text = _clean_message(request)
    if not text:
        messages.error(request, "Type or say what you want the assistant to do.")
        return redirect("control:index")
    if ControlSettings.get().ai_paused:
        messages.error(request, "The AI is paused. Resume it first.")
        return redirect("control:index")
    conv = Conversation.objects.create(user=request.user, title=text[:200])
    agent.start_turn(conv, text)
    return redirect("control:conversation", pk=conv.pk)


def _conversation(request, pk):
    return get_object_or_404(Conversation.objects.select_related("user", "scheduled_task"), pk=pk)


def _transcript_html(request, conv):
    return render_to_string("control/_transcript.html", {
        "conversation": conv, "items": agent.transcript(conv),
    }, request=request)


@superuser_required
@require_GET
def conversation(request, pk):
    conv = _conversation(request, pk)
    return render(request, "control/conversation.html", {
        "conversation": conv, "items": agent.transcript(conv), "control": ControlSettings.get(),
        "conversations": Conversation.objects.all()[:20],
    })


@superuser_required
@require_POST
def send(request, pk):
    conv = _conversation(request, pk)
    text = _clean_message(request)
    wants_json = request.headers.get("Accept", "").startswith("application/json")
    error = None
    if not text:
        error = "Type or say a message."
    elif ControlSettings.get().ai_paused:
        error = "The AI is paused. Resume it in the control centre."
    elif conv.user_id != request.user.pk:
        error = "This conversation belongs to another super admin. Start a new one."
    elif not agent.start_turn(conv, text):
        error = "The assistant is still working on the previous message."
    if wants_json:
        return JsonResponse({"ok": error is None, "error": error}, status=400 if error else 200)
    if error:
        messages.error(request, error)
    return redirect("control:conversation", pk=conv.pk)


@superuser_required
@require_GET
def status(request, pk):
    conv = _conversation(request, pk)
    return JsonResponse({"busy": conv.is_busy, "error": conv.error, "html": _transcript_html(request, conv)})


@superuser_required
@require_POST
def decide(request, pk, decision):
    action = get_object_or_404(AIAction, pk=pk)
    try:
        if decision == "approve":
            action = actions.approve(pk, request.user)
            if action.status == AIAction.Status.EXECUTED:
                messages.success(request, f"Done: {action.summary}.")
            else:
                messages.error(request, f"Could not do it: {action.result}")
        elif decision == "reject":
            actions.reject(pk, request.user, (request.POST.get("reason") or "").strip()[:200])
            messages.info(request, f"Rejected: {action.summary}.")
        elif decision == "undo":
            messages.success(request, f"Undone: {actions.undo(pk, request.user)}")
        else:
            raise PermissionDenied
    except actions.ActionError as exc:
        messages.error(request, str(exc))
    else:
        # Let the assistant hear what happened, so the chat stays accurate.
        conv = action.conversation
        if conv and conv.user_id == request.user.pk and not ControlSettings.get().ai_paused:
            agent.start_turn(conv)
    return _back(request, "control:index")


@superuser_required
@require_POST
def toggle_schedule(request, pk):
    task = get_object_or_404(ScheduledTask, pk=pk)
    task.enabled = not task.enabled
    task.save(update_fields=["enabled"])
    state = "Resumed" if task.enabled else "Stopped"
    ControlEvent.objects.create(user=request.user, description=f"{state} scheduled task #{task.pk}"[:300])
    messages.success(request, f"{state}: {task}.")
    return redirect("control:index")
