"""Create accounts for students who registered on the HTML website, and email them a set-password link."""
from django.core.management.base import BaseCommand

from portal import registrations


class Command(BaseCommand):
    help = __doc__

    def add_arguments(self, parser):
        parser.add_argument("file", nargs="?", help="registrations.csv (default: WEBSITE_REGISTRATIONS_FILE)")
        parser.add_argument("--no-email", action="store_true", help="create the accounts without emailing")

    def handle(self, *args, **options):
        path = options["file"] or registrations.registrations_file()
        result = registrations.import_file(path, send_email=not options["no_email"])
        if result is None:
            self.stdout.write(f"No registrations file at {path}.")
        else:
            self.stdout.write(f"Website registrations: {result.summary()}")
