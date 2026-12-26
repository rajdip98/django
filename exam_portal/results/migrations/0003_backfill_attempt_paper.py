"""Give attempts made before question papers existed a paper: every question of the exam, in order."""
from django.db import migrations


def backfill(apps, schema_editor):
    Attempt = apps.get_model("results", "Attempt")
    AttemptQuestion = apps.get_model("results", "AttemptQuestion")
    Answer = apps.get_model("results", "Answer")
    Question = apps.get_model("exams", "Question")

    for attempt in Attempt.objects.filter(slots__isnull=True).iterator():
        if attempt.status == "in_progress":
            questions = Question.objects.filter(exam_id=attempt.exam_id)
        else:
            # A finished attempt keeps exactly the questions it was graded on.
            answered = Answer.objects.filter(attempt=attempt).values("question_id")
            questions = Question.objects.filter(id__in=answered)
        rows = [
            AttemptQuestion(
                attempt=attempt, question=q, position=position,
                choice_order=list(q.choices.order_by("id").values_list("id", flat=True)),
            )
            for position, q in enumerate(questions.order_by("order", "id"), start=1)
        ]
        AttemptQuestion.objects.bulk_create(rows)


class Migration(migrations.Migration):
    dependencies = [
        ("results", "0002_attempt_paper"),
        ("exams", "0004_question_bank"),
    ]

    operations = [migrations.RunPython(backfill, migrations.RunPython.noop)]
