from django.db import migrations

CATEGORIES = [
    ("School Exams", "school", "Class tests and board exam practice", "bi-backpack", 1),
    ("College Exams", "college", "University and college subject tests", "bi-mortarboard", 2),
    ("Competitive Exams", "competitive", "Practice for entrance and government job exams", "bi-trophy", 3),
    ("General Knowledge", "general-knowledge", "Quizzes on current affairs and GK", "bi-globe2", 4),
    ("Skill Assessment", "skill-assessment", "Check your skills in computers, languages and more", "bi-lightning-charge", 5),
]


def seed(apps, schema_editor):
    ExamCategory = apps.get_model("exams", "ExamCategory")
    for name, slug, description, icon, order in CATEGORIES:
        ExamCategory.objects.get_or_create(
            slug=slug,
            defaults={"name": name, "description": description, "icon": icon, "order": order},
        )


class Migration(migrations.Migration):
    dependencies = [("exams", "0002_categories_and_schedule")]
    operations = [migrations.RunPython(seed, migrations.RunPython.noop)]
