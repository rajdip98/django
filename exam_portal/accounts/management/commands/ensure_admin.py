"""
Create the super admin account, or reset its password, from environment variables:

    ADMIN_USERNAME   (default: admin)
    ADMIN_EMAIL      (optional)
    ADMIN_PASSWORD   (required; never put it in the code or in git)

Run it once after deploying, or on every start (it is safe to repeat):

    python manage.py ensure_admin

It sets the password to ADMIN_PASSWORD each time, which is how to get back in
after forgetting the password. Hosting start-up scripts run it with
--create-only instead: that creates the admin if it is missing and otherwise
leaves the account alone, so a password changed in the admin panel is kept
when the server restarts.
"""
import os

from django.contrib.auth import get_user_model
from django.core.management.base import BaseCommand, CommandError


class Command(BaseCommand):
    help = "Create or update the super admin from ADMIN_USERNAME / ADMIN_EMAIL / ADMIN_PASSWORD."

    def add_arguments(self, parser):
        parser.add_argument("--create-only", action="store_true",
                            help="Only create the admin if it does not exist; never change an existing account.")

    def handle(self, *args, **options):
        password = os.environ.get("ADMIN_PASSWORD", "")
        if not password:
            raise CommandError("Set the ADMIN_PASSWORD environment variable first.")
        username = os.environ.get("ADMIN_USERNAME", "admin").strip() or "admin"
        email = os.environ.get("ADMIN_EMAIL", "").strip().lower()
        User = get_user_model()
        user = User.objects.filter(username=username).first()
        created = user is None
        if not created and options["create_only"]:
            self.stdout.write(f"Super admin '{username}' already exists; left unchanged.")
            return
        if created:
            user = User(username=username)
        user.is_staff = user.is_superuser = user.is_active = True
        if email:
            user.email = email
        user.set_password(password)
        user.save()
        self.stdout.write(self.style.SUCCESS(
            f"{'Created' if created else 'Updated'} super admin '{username}'. Log in at /admin/."))
