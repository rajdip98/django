"""
Prepare the database when the site starts on a host without a shell (Vercel).

In demo mode (Vercel without a database) every new server instance starts
with an empty SQLite file in /tmp: create the tables and the demo exams. With
a real database, migrations still run at start-up so that a deploy brings the
tables up to date (RUN_MIGRATIONS_ON_START=0 turns this off). If
ADMIN_PASSWORD is set and the admin account does not exist yet, it is created;
an existing admin's password is left alone.
"""
import logging
import os

from django.conf import settings
from django.core.management import call_command

log = logging.getLogger(__name__)
_done = False


def prepare():
    global _done
    if _done:
        return
    _done = True
    run = os.environ.get("RUN_MIGRATIONS_ON_START", "1" if settings.ON_VERCEL else "0") == "1"
    if not (run or settings.DEMO_MODE):
        return
    call_command("migrate", interactive=False, verbosity=0)
    if settings.DEMO_MODE:
        from exams.models import Exam

        if not Exam.objects.exists():
            call_command("seed_demo", verbosity=0)
    if os.environ.get("ADMIN_PASSWORD"):
        try:
            call_command("ensure_admin", create_only=True, verbosity=0)
        except Exception:  # noqa: BLE001 - a bad admin setting must not take the site down
            log.exception("ensure_admin failed at start-up")
