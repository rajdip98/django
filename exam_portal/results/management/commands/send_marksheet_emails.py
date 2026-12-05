from django.core.management.base import BaseCommand, CommandError

from results import mailing
from results.models import Marksheet

Status = Marksheet.EmailStatus


class Command(BaseCommand):
    help = ("Email marksheets that have not been emailed yet (for example after email was set up), "
            "or that failed. Only marksheets students can see are sent.")

    def add_arguments(self, parser):
        parser.add_argument("--failed", action="store_true", help="Also send marksheets whose email failed.")
        parser.add_argument("--all-unsent", action="store_true",
                            help="Also send marksheets marked 'not sent automatically' (e.g. made before "
                                 "emailing was added).")
        parser.add_argument("--ids", nargs="+", type=int, metavar="ID", help="Send only these marksheets (again).")
        parser.add_argument("--dry-run", action="store_true", help="Only list what would be sent.")

    def handle(self, *args, **options):
        qs = Marksheet.objects.filter(is_published=True).exclude(remark_status=Marksheet.RemarkStatus.PENDING)
        if options["ids"]:
            qs = qs.filter(pk__in=options["ids"])
            if not qs.exists():
                raise CommandError("No published marksheet has those ids.")
        else:
            statuses = [Status.WAITING]
            if options["failed"]:
                statuses += [Status.FAILED, Status.NO_ADDRESS]
            if options["all_unsent"]:
                statuses.append(Status.MANUAL)
            qs = qs.filter(email_status__in=statuses)
        sheets = list(qs.select_related("student").order_by("pk"))
        if not mailing.email_configured():
            self.stderr.write("Email is not set up (EMAIL_HOST): emails are only written to this log.")
        if options["dry_run"]:
            for sheet in sheets:
                self.stdout.write(f"{sheet.serial}  {sheet.student.username}  {sheet.student.email or '(no email)'}")
            self.stdout.write(f"{len(sheets)} marksheet(s) would be sent.")
            return
        counts = {}
        for sheet in sheets:
            result = mailing.send_marksheet(sheet.pk)
            counts[result.email_status] = counts.get(result.email_status, 0) + 1
            if result.email_status != Status.SENT:
                self.stderr.write(f"{sheet.serial} ({sheet.student.username}): {result.get_email_status_display()}"
                                  f"{': ' + result.email_error if result.email_error else ''}")
        self.stdout.write(self.style.SUCCESS(
            f"Emailed {counts.get(Status.SENT, 0)} of {len(sheets)} marksheet(s)."))
