from decimal import Decimal

from django.core.management.base import BaseCommand
from django.db import transaction

from exams.models import Choice, Exam, ExamCategory, Question, Subject

# (category slug, subject, title, duration, negative marks,
#  [(question, marks, [choices], correct index)])
DEMO_EXAMS = [
    ("general-knowledge", "General Knowledge", "India GK – Practice Test", 10, Decimal("0"), [
        ("What is the capital of India?", 1, ["Mumbai", "New Delhi", "Kolkata", "Chennai"], 1),
        ("Which river is the longest in India?", 1, ["Yamuna", "Godavari", "Ganga", "Brahmaputra"], 2),
        ("Who wrote the national anthem 'Jana Gana Mana'?", 1,
         ["Bankim Chandra Chattopadhyay", "Rabindranath Tagore", "Sarojini Naidu", "Subramania Bharati"], 1),
        ("How many states does India have (2024)?", 1, ["26", "28", "29", "30"], 1),
        ("Which is the national animal of India?", 1, ["Lion", "Elephant", "Bengal Tiger", "Peacock"], 2),
    ]),
    ("school", "Mathematics", "Basic Mathematics", 15, Decimal("0.25"), [
        ("What is 15 × 12?", 1, ["170", "180", "190", "160"], 1),
        ("What is the square root of 144?", 1, ["11", "12", "13", "14"], 1),
        ("If x + 7 = 15, what is x?", 1, ["7", "8", "9", "22"], 1),
        ("What is 25% of 240?", 2, ["50", "60", "65", "75"], 1),
        ("The sum of the angles of a triangle is:", 1, ["90°", "180°", "270°", "360°"], 1),
        ("What is the next prime number after 13?", 2, ["15", "16", "17", "19"], 2),
    ]),
    ("skill-assessment", "Computer Science", "Python Fundamentals", 10, Decimal("0.5"), [
        ("Which keyword defines a function in Python?", 1, ["func", "def", "function", "lambda"], 1),
        ("What does len([1, 2, 3]) return?", 1, ["2", "3", "4", "Error"], 1),
        ("Which of these is an immutable type?", 1, ["list", "dict", "set", "tuple"], 3),
        ("What is the output of print(2 ** 3)?", 1, ["6", "8", "9", "5"], 1),
        ("Which web framework is this portal built with?", 1, ["Flask", "Express", "Django", "Rails"], 2),
    ]),
    ("competitive", "Reasoning & Aptitude", "Reasoning & Aptitude – Mock Test", 10, Decimal("0.25"), [
        ("Find the next number: 2, 6, 12, 20, 30, ?", 1, ["40", "42", "44", "36"], 1),
        ("If CAT is coded as DBU, how is DOG coded?", 1, ["EPH", "EPG", "DPH", "FQI"], 0),
        ("A train travels 150 km at 60 km/h. How long does the journey take?", 1,
         ["2 hours", "2.5 hours", "3 hours", "1.5 hours"], 1),
        ("Which is the odd one out?", 1, ["Apple", "Mango", "Carrot", "Banana"], 2),
        ("20% of a number is 50. What is the number?", 1, ["100", "200", "250", "500"], 2),
    ]),
    ("college", "Economics", "Introduction to Economics", 10, Decimal("0"), [
        ("According to the law of demand, when price rises, quantity demanded usually…", 1,
         ["rises", "falls", "stays the same", "doubles"], 1),
        ("What does GDP stand for?", 1,
         ["Gross Domestic Product", "General Development Plan", "Gross Demand Price", "Government Debt Payment"], 0),
        ("Which is India's central bank?", 1,
         ["State Bank of India", "Reserve Bank of India", "NABARD", "SEBI"], 1),
        ("Inflation means…", 1,
         ["a general rise in prices", "a fall in unemployment", "a rise in exports", "a fall in taxes"], 0),
        ("Opportunity cost is…", 1,
         ["the price paid in cash", "the value of the next best alternative given up",
          "the total cost of production", "the cost of borrowing money"], 1),
    ]),
]


class Command(BaseCommand):
    help = "Create sample subjects, exams, questions and choices (skips exams that already exist)."

    @transaction.atomic
    def handle(self, *args, **options):
        created = 0
        for category_slug, subject_name, title, duration, negative, questions in DEMO_EXAMS:
            category = ExamCategory.objects.filter(slug=category_slug).first()
            subject, _ = Subject.objects.get_or_create(name=subject_name)
            existing = Exam.objects.filter(title=title).first()
            if existing:
                if existing.category_id is None and category:
                    existing.category = category
                    existing.save(update_fields=["category"])
                self.stdout.write(f"Skipping existing exam: {title}")
                continue
            exam = Exam.objects.create(
                title=title,
                category=category,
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
