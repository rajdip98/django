from django.db import migrations
from django.db.models.functions import Lower


def lowercase(apps, schema_editor):
    """Lowercase stored emails, except where that would make two accounts share one address."""
    User = apps.get_model("auth", "User")
    for user in User.objects.exclude(email="").exclude(email=Lower("email")):
        lower = user.email.strip().lower()
        if not User.objects.filter(email__iexact=lower).exclude(pk=user.pk).exists():
            User.objects.filter(pk=user.pk).update(email=lower)


class Migration(migrations.Migration):
    dependencies = [("accounts", "0003_profile_board_profile_class_level_and_more")]
    operations = [migrations.RunPython(lowercase, migrations.RunPython.noop)]
