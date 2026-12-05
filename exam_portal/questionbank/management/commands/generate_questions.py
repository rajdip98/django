from django.core.management.base import BaseCommand, CommandError

from questionbank.ai import run_job
from questionbank.models import GenerationJob, TranslationJob
from questionbank.translate import run_translation_job


class Command(BaseCommand):
    help = ("Run AI question generation and translation jobs that are waiting (use this when "
            "QUESTION_AI_RUN_IN_BACKGROUND is off, e.g. from cron).")

    def add_arguments(self, parser):
        parser.add_argument("--job", type=int, help="Run only this job id.")

    def handle(self, *args, **options):
        jobs = GenerationJob.objects.filter(status=GenerationJob.Status.PENDING)
        if options["job"]:
            jobs = jobs.filter(pk=options["job"])
            if not jobs.exists():
                raise CommandError(f"No waiting job with id {options['job']}.")
        ran = 0
        for job_id in jobs.values_list("pk", flat=True):
            job = run_job(job_id)
            ran += 1
            if job.status == GenerationJob.Status.DONE:
                self.stdout.write(self.style.SUCCESS(f"Job {job.pk}: {job.questions_created} question(s) written."))
            else:
                self.stdout.write(self.style.ERROR(f"Job {job.pk}: {job.get_status_display()}. {job.error}"))
        if not options["job"]:
            for job_id in TranslationJob.objects.filter(status=TranslationJob.Status.PENDING).values_list("pk", flat=True):
                job = run_translation_job(job_id)
                ran += 1
                if job.status == TranslationJob.Status.DONE:
                    self.stdout.write(self.style.SUCCESS(f"Translation {job.pk}: {job.translated} question(s) translated."))
                else:
                    self.stdout.write(self.style.ERROR(f"Translation {job.pk}: {job.get_status_display()}. {job.error}"))
        if not ran:
            self.stdout.write("No waiting jobs.")
