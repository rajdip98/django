"""
Start-up step for live hosting (run by start.sh after migrate):

* creates the super admin from ADMIN_USERNAME / ADMIN_PASSWORD if it does not
  exist yet (an existing admin, and a password changed in the admin panel,
  are left alone);
* with SEED_DEMO=1, adds the sample exams when the site has no exams yet;
* creates accounts for students who registered on the HTML website
  (import_website_registrations), when its registrations file exists;
* with SITE_NAME set, names the site (Admin → Site settings) while it still has
  the default name.

Settings may come from the host's environment variables or from the .env
file next to manage.py; both are read by the Django settings.
"""
import os

from django.core.management import call_command
from django.core.management.base import BaseCommand


class Command(BaseCommand):
    help = "Create the admin the first time and, with SEED_DEMO=1, add sample exams to an empty site."

    def handle(self, *args, **options):
        site_name = os.environ.get("SITE_NAME", "").strip()
        if site_name:
            from portal.models import SiteSettings

            site = SiteSettings.get()
            if site.site_name == SiteSettings._meta.get_field("site_name").default:
                site.site_name = site_name[:80]
                site.save(update_fields=["site_name", "updated_at"])
                self.stdout.write(f"Site name set to {site.site_name!r}.")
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
        if os.environ.get("IMPORT_WEBSITE_REGISTRATIONS", "1").strip().lower() not in ("0", "false", "no", "off"):
            from portal import registrations

            try:
                result = registrations.import_file()
            except Exception as exc:  # noqa: BLE001 - the site must still start
                self.stderr.write(f"Website registrations could not be imported: {exc}")
            else:
                if result is not None and (result.created or result.invalid):
                    self.stdout.write(f"Website registrations: {result.summary()}")
