"""
The "Examiners" group: staff users who may create and manage exams in the
admin and view (but not edit) student attempts, without being superusers.
"""
from django.apps import apps as global_apps
from django.contrib.auth.management import create_permissions

EXAMINER_GROUP = "Examiners"
PAYMENTS_GROUP = "Payment checkers"

# Staff in this group check UPI payments and approve them (which adds money to wallets).
PAYMENTS_PERMISSIONS = {
    ("payments", "topuprequest"): ["change", "view"],
    ("payments", "upiaccount"): ["view"],
    ("payments", "wallet"): ["view"],
    ("payments", "wallettransaction"): ["view"],
}

# (app_label, model) -> actions
EXAMINER_PERMISSIONS = {
    ("exams", "examcategory"): ["view"],
    ("exams", "subject"): ["add", "change", "view"],
    ("exams", "chapter"): ["add", "change", "view"],
    ("exams", "exam"): ["add", "change", "delete", "view"],
    ("exams", "question"): ["add", "change", "delete", "view"],
    ("exams", "questiontranslation"): ["add", "change", "delete", "view"],
    ("exams", "board"): ["view"],
    ("exams", "choice"): ["add", "change", "delete", "view"],
    ("results", "attempt"): ["view"],
    ("results", "answer"): ["view"],
    ("results", "marksheet"): ["add", "change", "view"],
    ("questionbank", "generationjob"): ["add", "view"],
    ("questionbank", "translationjob"): ["add", "view"],
    ("portal", "notice"): ["add", "change", "delete", "view"],
}


def ensure_examiner_group(sender=None, apps=global_apps, using="default", **kwargs):
    """post_migrate handler; safe to run any number of times."""
    try:
        Group = apps.get_model("auth", "Group")
        Permission = apps.get_model("auth", "Permission")
    except LookupError:
        return
    # Permissions are normally created by a post_migrate handler of their own,
    # which may not have run yet for these apps.
    for label in ("exams", "results", "questionbank", "portal", "payments"):
        try:
            create_permissions(global_apps.get_app_config(label), verbosity=0, using=using)
        except LookupError:
            return

    for name, permissions in ((EXAMINER_GROUP, EXAMINER_PERMISSIONS), (PAYMENTS_GROUP, PAYMENTS_PERMISSIONS)):
        group, _ = Group.objects.using(using).get_or_create(name=name)
        wanted = []
        for (app_label, model), actions in permissions.items():
            codenames = [f"{action}_{model}" for action in actions]
            wanted += Permission.objects.using(using).filter(
                content_type__app_label=app_label, codename__in=codenames
            )
        group.permissions.add(*wanted)
