from django.conf import settings
from django.db import migrations


def backfill(apps, schema_editor):
    User = apps.get_model(*settings.AUTH_USER_MODEL.split("."))
    Profile = apps.get_model("accounts", "Profile")
    missing = User.objects.filter(profile__isnull=True)
    Profile.objects.bulk_create(Profile(user=u) for u in missing)


class Migration(migrations.Migration):
    dependencies = [
        ("accounts", "0001_profile"),
        migrations.swappable_dependency(settings.AUTH_USER_MODEL),
    ]
    operations = [migrations.RunPython(backfill, migrations.RunPython.noop)]
