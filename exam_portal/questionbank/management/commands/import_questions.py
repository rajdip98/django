from pathlib import Path

from django.core.management.base import BaseCommand, CommandError

from exams.models import Exam
from questionbank.importer import ImportFileError, import_items, read_file


class Command(BaseCommand):
    help = "Import questions from a .csv or .json file into an exam's question bank."

    def add_arguments(self, parser):
        parser.add_argument("exam_id", type=int)
        parser.add_argument("file")
        parser.add_argument("--approve", action="store_true", help="Approve the questions straight away.")

    def handle(self, *args, **options):
        exam = Exam.objects.filter(pk=options["exam_id"]).first()
        if exam is None:
            raise CommandError(f"No exam with id {options['exam_id']}.")
        path = Path(options["file"])
        if not path.is_file():
            raise CommandError(f"File not found: {path}")
        try:
            items = read_file(path.name, path.read_bytes())
        except ImportFileError as exc:
            raise CommandError(str(exc))
        result = import_items(exam, items, approved=options["approve"])
        for row, reason in result.skipped:
            self.stdout.write(self.style.WARNING(f"Row {row} skipped: {reason}"))
        self.stdout.write(self.style.SUCCESS(f"{exam}: {result.summary}."))
