from django.core.management.base import BaseCommand

from billing import webhooks


class Command(BaseCommand):
    help = 'Send waiting messages to connected apps. Use --loop to keep running.'

    def add_arguments(self, parser):
        parser.add_argument('--loop', action='store_true')

    def handle(self, *args, loop, **options):
        webhooks.send_forever() if loop else webhooks.send_due()
