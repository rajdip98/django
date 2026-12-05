"""Carrying out, approving, rejecting and undoing the AI's changes. Every path writes the audit log."""
import json
import logging

from django.db import transaction
from django.utils import timezone

from .models import AIAction, ControlEvent, ControlSettings
from .tools import TOOLS_BY_NAME, Context, ToolError

log = logging.getLogger(__name__)


class ActionError(Exception):
    pass


def needs_approval(risk, settings_obj):
    """Whether a change of this risk waits for a super admin in the current mode."""
    if settings_obj.mode == ControlSettings.Mode.ASSISTED:
        return True
    return risk == AIAction.Risk.HIGH


def _dump(result):
    return result if isinstance(result, str) else json.dumps(result, ensure_ascii=False, default=str)


def execute(action, user):
    """Run an action now. Returns the result text; marks the action executed or failed."""
    tool = TOOLS_BY_NAME[action.tool]
    try:
        with transaction.atomic():
            result, undo_data = tool.execute(action.params, Context(user=user, action=action))
    except ToolError as exc:
        action.status, action.result = AIAction.Status.FAILED, str(exc)
    except Exception:  # noqa: BLE001 - recorded, never shown raw
        log.exception("AI action %s failed", action.pk)
        action.status, action.result = AIAction.Status.FAILED, "An internal error stopped this change. Nothing was changed."
    else:
        action.status, action.result, action.undo_data = AIAction.Status.EXECUTED, _dump(result), undo_data
        action.executed_at = timezone.now()
    action.save()
    return action.result


def _lock_pending(action_id):
    action = AIAction.objects.select_for_update().filter(pk=action_id).first()
    if action is None:
        raise ActionError("No such action.")
    if action.status != AIAction.Status.PENDING:
        raise ActionError(f"This action is already {action.get_status_display().lower()}.")
    return action


def approve(action_id, user):
    """A super admin approves a waiting change: it runs now."""
    control = ControlSettings.get()
    if control.ai_access_revoked or control.mode == ControlSettings.Mode.MANUAL:
        raise ActionError("AI changes are switched off (manual mode or permission revoked).")
    with transaction.atomic():
        action = _lock_pending(action_id)
        # Re-check: things may have changed since the AI asked.
        try:
            TOOLS_BY_NAME[action.tool].prepare(action.params)
        except ToolError as exc:
            action.status, action.result = AIAction.Status.FAILED, f"No longer possible: {exc}"
        action.decided_by, action.decided_at, action.reported = user, timezone.now(), False
        action.save()
    if action.status == AIAction.Status.PENDING:
        execute(action, user)
    ControlEvent.objects.create(user=user, description=f"Approved AI action #{action.pk}: {action.summary}"[:300])
    return action


def reject(action_id, user, reason=""):
    with transaction.atomic():
        action = _lock_pending(action_id)
        action.status = AIAction.Status.REJECTED
        action.result = f"Rejected by {user.get_username()}" + (f": {reason}" if reason else ".")
        action.decided_by, action.decided_at, action.reported = user, timezone.now(), False
        action.save()
    ControlEvent.objects.create(user=user, description=f"Rejected AI action #{action.pk}: {action.summary}"[:300])
    return action


def undo(action_id, user):
    with transaction.atomic():
        action = AIAction.objects.select_for_update().filter(pk=action_id).first()
        if action is None or not action.can_undo:
            raise ActionError("This action cannot be undone.")
        tool = TOOLS_BY_NAME[action.tool]
        try:
            message = tool.undo(action.undo_data, Context(user=user, action=action))
        except ToolError as exc:
            raise ActionError(str(exc))
        action.status = AIAction.Status.UNDONE
        action.result = f"{action.result}\nUndone by {user.get_username()}: {message}"
        action.reported = False
        action.save()
    ControlEvent.objects.create(user=user, description=f"Undid AI action #{action.pk}: {action.summary}"[:300])
    return message


def cancel_pending(user, reason):
    """Cancel every change still waiting (used when AI permission is revoked or AI changes are switched off)."""
    n = AIAction.objects.filter(status=AIAction.Status.PENDING).update(
        status=AIAction.Status.CANCELLED, result=reason, decided_by=user, decided_at=timezone.now(), reported=False,
    )
    return n
