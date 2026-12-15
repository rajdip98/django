from django.apps import AppConfig


class AccountsConfig(AppConfig):
    default_auto_field = "django.db.models.BigAutoField"
    name = "accounts"
    verbose_name = "Sign-in history"  # allauth's own app is already called "Accounts" in the admin

    def ready(self):
        from . import signals  # noqa: F401
