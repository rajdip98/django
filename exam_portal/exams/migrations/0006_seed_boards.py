from django.db import migrations

BOARDS = [
    ("cbse", "CBSE", "Central Board of Secondary Education", 1),
    ("tbse", "TBSE", "Tripura Board of Secondary Education", 2),
]


def seed(apps, schema_editor):
    Board = apps.get_model("exams", "Board")
    for code, name, full_name, order in BOARDS:
        Board.objects.get_or_create(code=code, defaults={"name": name, "full_name": full_name, "order": order})


class Migration(migrations.Migration):
    dependencies = [("exams", "0005_board_exam_class_level_exam_fee_exam_language_and_more")]
    operations = [migrations.RunPython(seed, migrations.RunPython.noop)]
