from datetime import datetime

from django.conf import settings
from django.db import models
from django.utils import timezone


class ControlSettings(models.Model):
    """How much the AI website manager may do on its own. One row (pk=1)."""

    class Mode(models.TextChoices):
        MANUAL = "manual", "Manual: the AI only answers questions; you make every change yourself"
        ASSISTED = "assisted", "AI assisted: the AI proposes changes and you approve each one"
        AUTONOMOUS = "autonomous", "Controlled autonomous: routine changes run at once, important ones wait for you"

    mode = models.CharField(max_length=20, choices=Mode.choices, default=Mode.AUTONOMOUS)
    ai_paused = models.BooleanField(
        "AI paused", default=False,
        help_text="The assistant does not answer and scheduled tasks do not run until you resume it.",
    )
    ai_access_revoked = models.BooleanField(
        "AI action permission revoked", default=False,
        help_text="The assistant can still look things up and answer, but cannot change anything, "
                  "not even through approval. Waiting actions are cancelled.",
    )
    updated_by = models.ForeignKey(
        settings.AUTH_USER_MODEL, on_delete=models.SET_NULL, null=True, blank=True, related_name="+",
    )
    updated_at = models.DateTimeField(auto_now=True)

    class Meta:
        verbose_name = verbose_name_plural = "AI control settings"

    def __str__(self):
        return "AI control settings"

    def save(self, *args, **kwargs):
        self.pk = 1
        super().save(*args, **kwargs)

    @classmethod
    def get(cls):
        obj, _ = cls.objects.get_or_create(pk=1)
        return obj

    @property
    def may_change_things(self):
        return not self.ai_access_revoked and self.mode != self.Mode.MANUAL


class ControlEvent(models.Model):
    """A change a person made in the control centre (mode, pause, maintenance, approvals...)."""

    user = models.ForeignKey(settings.AUTH_USER_MODEL, on_delete=models.SET_NULL, null=True, related_name="+")
    description = models.CharField(max_length=300)
    created_at = models.DateTimeField(auto_now_add=True, db_index=True)

    class Meta:
        ordering = ["-created_at"]

    def __str__(self):
        return self.description


class ScheduledTask(models.Model):
    """An instruction the AI carries out every day at a set time, e.g. a daily exam report."""

    instruction = models.TextField()
    run_at = models.TimeField(help_text="Every day at this time (Indian Standard Time).")
    enabled = models.BooleanField(default=True)
    created_by = models.ForeignKey(settings.AUTH_USER_MODEL, on_delete=models.SET_NULL, null=True, related_name="+")
    created_by_ai = models.BooleanField(default=False)
    last_run_at = models.DateTimeField(null=True, blank=True)
    created_at = models.DateTimeField(auto_now_add=True)

    class Meta:
        ordering = ["run_at", "id"]

    def __str__(self):
        return f"Daily at {self.run_at:%H:%M}: {self.instruction[:60]}"

    def due_time(self, now=None):
        """Today's run time (aware datetime)."""
        now = timezone.localtime(now or timezone.now())
        return timezone.make_aware(datetime.combine(now.date(), self.run_at), now.tzinfo)

    def is_due(self, now=None):
        now = now or timezone.now()
        due = self.due_time(now)
        return self.enabled and now >= due and (self.last_run_at is None or self.last_run_at < due)


class Conversation(models.Model):
    """A chat with the AI website manager. ``messages`` is the API conversation, exactly as sent."""

    class Source(models.TextChoices):
        CHAT = "chat", "Chat"
        SCHEDULED = "scheduled", "Scheduled task"

    user = models.ForeignKey(settings.AUTH_USER_MODEL, on_delete=models.SET_NULL, null=True, related_name="+")
    title = models.CharField(max_length=200, blank=True)
    source = models.CharField(max_length=20, choices=Source.choices, default=Source.CHAT)
    scheduled_task = models.ForeignKey(
        ScheduledTask, on_delete=models.SET_NULL, null=True, blank=True, related_name="runs",
    )
    messages = models.JSONField(default=list, blank=True)
    is_busy = models.BooleanField(default=False)
    error = models.TextField(blank=True)
    created_at = models.DateTimeField(auto_now_add=True)
    updated_at = models.DateTimeField(auto_now=True)

    class Meta:
        ordering = ["-updated_at"]

    def __str__(self):
        return self.title or f"Conversation {self.pk}"


class AIAction(models.Model):
    """
    A change the AI asked to make. This is the audit log: every change is
    recorded with what was asked, who approved it, what happened and how to
    undo it.
    """

    class Risk(models.TextChoices):
        LOW = "low", "Low"
        MEDIUM = "medium", "Medium"
        HIGH = "high", "High: needs approval"

    class Status(models.TextChoices):
        PENDING = "pending", "Waiting for approval"
        EXECUTED = "executed", "Done"
        REJECTED = "rejected", "Rejected"
        CANCELLED = "cancelled", "Cancelled"
        FAILED = "failed", "Failed"
        UNDONE = "undone", "Undone"

    conversation = models.ForeignKey(
        Conversation, on_delete=models.SET_NULL, null=True, blank=True, related_name="actions",
    )
    tool_use_id = models.CharField(max_length=100, blank=True, db_index=True)
    tool = models.CharField(max_length=60)
    params = models.JSONField(default=dict)
    summary = models.CharField(max_length=500)
    risk = models.CharField(max_length=10, choices=Risk.choices)
    status = models.CharField(max_length=20, choices=Status.choices, default=Status.PENDING)
    result = models.TextField(blank=True)
    undo_data = models.JSONField(null=True, blank=True)
    requested_by = models.ForeignKey(
        settings.AUTH_USER_MODEL, on_delete=models.SET_NULL, null=True, blank=True, related_name="+",
        help_text="The super admin whose chat (or scheduled task) asked for this.",
    )
    decided_by = models.ForeignKey(
        settings.AUTH_USER_MODEL, on_delete=models.SET_NULL, null=True, blank=True, related_name="+",
    )
    decided_at = models.DateTimeField(null=True, blank=True)
    executed_at = models.DateTimeField(null=True, blank=True)
    reported = models.BooleanField(
        default=True, help_text="False while the AI has not yet been told how a decision turned out.",
    )
    created_at = models.DateTimeField(auto_now_add=True)

    class Meta:
        ordering = ["-created_at"]
        verbose_name = "AI action (audit log)"
        verbose_name_plural = "AI actions (audit log)"

    def __str__(self):
        return f"#{self.pk} {self.summary}"

    @property
    def can_undo(self):
        return self.status == self.Status.EXECUTED and self.undo_data is not None
