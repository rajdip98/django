from decimal import Decimal

from django.core.management.base import BaseCommand
from django.db import transaction

from exams.models import Choice, Exam, Question, Subject

# (subject, title, duration, negative marks, [(question, marks, [choices], correct index)])
DEMO_EXAMS = [
    ("General Knowledge", "India GK – Practice Test", 10, Decimal("0"), [
        ("What is the capital of India?", 1, ["Mumbai", "New Delhi", "Kolkata", "Chennai"], 1),
        ("Which river is the longest in India?", 1, ["Yamuna", "Godavari", "Ganga", "Brahmaputra"], 2),
        ("Who wrote the national anthem 'Jana Gana Mana'?", 1,
         ["Bankim Chandra Chattopadhyay", "Rabindranath Tagore", "Sarojini Naidu", "Subramania Bharati"], 1),
        ("How many states does India have (2024)?", 1, ["26", "28", "29", "30"], 1),
        ("Which is the national animal of India?", 1, ["Lion", "Elephant", "Bengal Tiger", "Peacock"], 2),
    ]),
    ("Mathematics", "Basic Mathematics", 15, Decimal("0.25"), [
        ("What is 15 × 12?", 1, ["170", "180", "190", "160"], 1),
        ("What is the square root of 144?", 1, ["11", "12", "13", "14"], 1),
        ("If x + 7 = 15, what is x?", 1, ["7", "8", "9", "22"], 1),
        ("What is 25% of 240?", 2, ["50", "60", "65", "75"], 1),
        ("The sum of the angles of a triangle is:", 1, ["90°", "180°", "270°", "360°"], 1),
        ("What is the next prime number after 13?", 2, ["15", "16", "17", "19"], 2),
    ]),
    ("Computer Science", "Python Fundamentals", 10, Decimal("0.5"), [
        ("Which keyword defines a function in Python?", 1, ["func", "def", "function", "lambda"], 1),
        ("What does len([1, 2, 3]) return?", 1, ["2", "3", "4", "Error"], 1),
        ("Which of these is an immutable type?", 1, ["list", "dict", "set", "tuple"], 3),
        ("What is the output of print(2 ** 3)?", 1, ["6", "8", "9", "5"], 1),
        ("Which web framework is this portal built with?", 1, ["Flask", "Express", "Django", "Rails"], 2),
    ]),
]


class Command(BaseCommand):
    help = "Create sample subjects, exams, questions and choices (skips exams that already exist)."

    @transaction.atomic
    def handle(self, *args, **options):
        created = 0
        for subject_name, title, duration, negative, questions in DEMO_EXAMS:
            subject, _ = Subject.objects.get_or_create(name=subject_name)
            if Exam.objects.filter(title=title).exists():
                self.stdout.write(f"Skipping existing exam: {title}")
                continue
            exam = Exam.objects.create(
                title=title,
                subject=subject,
                duration=duration,
                negative_marks=negative,
                description=f"A short practice test on {subject_name.lower()}.",
                allow_retake=True,
            )
            for order, (text, marks, choices, correct) in enumerate(questions, start=1):
                q = Question.objects.create(exam=exam, question_text=text, marks=marks, order=order)
                Choice.objects.bulk_create(
                    Choice(question=q, choice_text=c, is_correct=(i == correct))
                    for i, c in enumerate(choices)
                )
            created += 1
            self.stdout.write(self.style.SUCCESS(f"Created exam: {title}"))
        self.stdout.write(self.style.SUCCESS(f"Done. {created} exam(s) created."))
