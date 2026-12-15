from django.apps import AppConfig
from django.db.models.signals import post_migrate


class ExamsConfig(AppConfig):
    default_auto_field = "django.db.models.BigAutoField"
    name = "exams"

    def ready(self):
        from .roles import ensure_examiner_group

        post_migrate.connect(ensure_examiner_group, sender=self)
