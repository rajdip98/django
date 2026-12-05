"""
Start-up step for live hosting (run by start.sh after migrate):

* creates the super admin from ADMIN_USERNAME / ADMIN_PASSWORD if it does not
  exist yet (an existing admin, and a password changed in the admin panel,
  are left alone);
* with SEED_DEMO=1, adds the sample exams when the site has no exams yet.

Settings may come from the host's environment variables or from the .env
file next to manage.py; both are read by the Django settings.
"""
import os

from django.core.management import call_command
from django.core.management.base import BaseCommand


class Command(BaseCommand):
    help = "Create the admin the first time and, with SEED_DEMO=1, add sample exams to an empty site."

    def handle(self, *args, **options):
        if os.environ.get("ADMIN_PASSWORD"):
            call_command("ensure_admin", create_only=True, stdout=self.stdout)
        else:
            self.stderr.write("ADMIN_PASSWORD is not set: no admin account was created. Set ADMIN_PASSWORD "
                              "(and ADMIN_USERNAME) and restart, or run: python manage.py createsuperuser")
        if os.environ.get("SEED_DEMO", "0").strip().lower() in ("1", "true", "yes", "on"):
            from exams.models import Exam

            if Exam.objects.exists():
                self.stdout.write("Sample exams skipped: the site already has exams.")
            else:
                call_command("seed_demo", stdout=self.stdout)
