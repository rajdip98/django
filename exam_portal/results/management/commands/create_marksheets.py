from django.core.management.base import BaseCommand, CommandError
from django.utils.dateparse import parse_date

from exams.models import Board
from results import marksheet as ms


class Command(BaseCommand):
    help = ("Create marksheets from exam results for every student of a board/class who has finished an exam, "
            "e.g. from cron at the end of a term. The AI writes each teacher's remark.")

    def add_arguments(self, parser):
        parser.add_argument("--board", help="Board code or name, e.g. cbse")
        parser.add_argument("--class", dest="class_level", type=int, help="Class 1 to 12")
        parser.add_argument("--title", default="")
        parser.add_argument("--from", dest="date_from", help="Only exams taken from this date (YYYY-MM-DD)")
        parser.add_argument("--to", dest="date_to", help="Only exams taken until this date (YYYY-MM-DD)")
        parser.add_argument("--hidden", action="store_true", help="Do not show them to students yet")
        parser.add_argument("--no-ai", action="store_true", help="Use the automatic remark only")

    def handle(self, *args, **opts):
        board = None
        if opts["board"]:
            board = (Board.objects.filter(code__iexact=opts["board"]).first()
                     or Board.objects.filter(name__iexact=opts["board"]).first())
            if board is None:
                raise CommandError(f"No board '{opts['board']}'.")
        dates = {}
        for key in ("date_from", "date_to"):
            if opts[key]:
                dates[key] = parse_date(opts[key])
                if dates[key] is None:
                    raise CommandError(f"--{key[5:]} must be a date like 2026-12-05.")
        # Run the AI in this process, one marksheet after another, instead of background threads.
        from django.test.utils import override_settings

        with override_settings(MARKSHEET_AI_RUN_IN_BACKGROUND=False):
            created, skipped = ms.create_for_students(
                ms.students_for(board, opts["class_level"]), title=opts["title"], board=board,
                class_level=opts["class_level"], published=not opts["hidden"], ai=not opts["no_ai"], **dates,
            )
        self.stdout.write(self.style.SUCCESS(f"Created {len(created)} marksheet(s)."))
        if skipped:
            self.stdout.write(f"Skipped (no matching finished exam): {', '.join(skipped)}")
