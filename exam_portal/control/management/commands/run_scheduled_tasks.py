"""
Run the AI's daily tasks that are due. Call it every few minutes from cron, e.g.

    */5 * * * * cd /path/to/exam_portal && python manage.py run_scheduled_tasks
"""
from django.contrib.auth import get_user_model
from django.core.management.base import BaseCommand
from django.db import transaction
from django.urls import reverse
from django.utils import timezone

from control import agent
from control.models import ControlSettings, Conversation, ScheduledTask
from portal.models import notify


class Command(BaseCommand):
    help = "Run the AI website manager's scheduled daily tasks that are due."

    def handle(self, *args, **options):
        if ControlSettings.get().ai_paused:
            self.stdout.write("The AI is paused; nothing run.")
            return
        now = timezone.now()
        ran = 0
        for task in ScheduledTask.objects.filter(enabled=True).select_related("created_by"):
            if not task.is_due(now):
                continue
            owner = task.created_by
            with transaction.atomic():
                # Claim the run first so two cron jobs never run it twice.
                claimed = ScheduledTask.objects.filter(pk=task.pk, last_run_at=task.last_run_at).update(last_run_at=now)
            if not claimed:
                continue
            if owner is None or not (owner.is_active and owner.is_superuser):
                task.enabled = False
                task.save(update_fields=["enabled"])
                self.stderr.write(f"Task #{task.pk} stopped: the super admin who created it no longer has access.")
                continue
            conv = Conversation.objects.create(
                user=owner, title=f"{timezone.localdate(now):%d %b}: {task.instruction}"[:200],
                source=Conversation.Source.SCHEDULED, scheduled_task=task, is_busy=True,
            )
            agent.run_turn(conv.pk, f"Scheduled task (every day at {task.run_at:%H:%M}): {task.instruction}")
            conv.refresh_from_db()
            body = "Finished." if not conv.error else f"Problem: {conv.error}"
            pending = conv.actions.filter(status="pending").count()
            if pending:
                body += f" {pending} change(s) wait for your approval."
            notify(get_user_model().objects.filter(is_superuser=True, is_active=True),
                   f"AI task done: {task.instruction[:80]}", body,
                   link=reverse("control:conversation", args=[conv.pk]), batch=f"scheduled-{task.pk}")
            ran += 1
            self.stdout.write(f"Ran task #{task.pk}.")
        self.stdout.write(self.style.SUCCESS(f"{ran} task(s) run."))
