from decimal import Decimal

from django.core.management.base import BaseCommand
from django.db import transaction

from exams.models import Chapter, Choice, Exam, ExamCategory, Question, Subject
from questionbank.importer import import_items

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


def _q(q_type, question, answer, options=(), explanation="", difficulty="medium", page=""):
    return {"type": q_type, "question": question, "answer": answer, "options": list(options),
            "explanation": explanation, "difficulty": difficulty, "page": page}


BANK_EXAM = {
    "subject": "Biology",
    "chapter": "Plant Kingdom",
    "title": "Class 11 Biology – Plant Kingdom (Chapter Test)",
    "questions": [
        _q("mcq", "Which plant group has vascular tissue but does not produce seeds?", "Pteridophytes",
           ["Algae", "Bryophytes", "Pteridophytes", "Gymnosperms"],
           "Ferns and other pteridophytes have xylem and phloem but reproduce by spores.", "medium", "Page 34"),
        _q("mcq", "Bryophytes are called the 'amphibians of the plant kingdom' because they:",
           "Need water for sexual reproduction", ["Live only in water", "Need water for sexual reproduction",
           "Have gills", "Grow only on rocks"],
           "They live on land but their sperm must swim to the egg through water.", "easy", "Page 32"),
        _q("mcq", "Which pigment gives red algae their colour?", "r-phycoerythrin",
           ["Chlorophyll b", "Fucoxanthin", "r-phycoerythrin", "Carotene"], "", "medium", "Page 31"),
        _q("mcq", "In which group are the seeds not enclosed in a fruit?", "Gymnosperms",
           ["Angiosperms", "Gymnosperms", "Bryophytes", "Algae"],
           "'Gymnosperm' means naked seed: the ovules are not covered by an ovary wall.", "easy", "Page 36"),
        _q("mcq", "The main plant body of a moss is a:", "Gametophyte",
           ["Sporophyte", "Gametophyte", "Prothallus", "Protonema only"], "", "hard", "Page 33"),
        _q("mcq", "Food is stored as floridean starch in:", "Red algae",
           ["Green algae", "Brown algae", "Red algae", "Mosses"], "", "hard", "Page 31"),
        _q("mcq", "Which of these is a brown alga?", "Laminaria",
           ["Spirogyra", "Laminaria", "Polysiphonia", "Chlamydomonas"], "", "medium", "Page 30"),
        _q("true_false", "All algae are multicellular.", "False",
           explanation="Chlamydomonas, for example, is a unicellular alga.", difficulty="easy", page="Page 29"),
        _q("true_false", "Angiosperms produce seeds enclosed inside fruits.", "True", difficulty="easy", page="Page 37"),
        _q("true_false", "Pteridophytes were the first land plants to have xylem and phloem.", "True",
           difficulty="medium", page="Page 34"),
        _q("true_false", "In gymnosperms, the male and female gametophytes live independently in the soil.",
           "False", explanation="They stay inside the sporangia on the sporophyte.", difficulty="hard",
           page="Page 36"),
        _q("fill_blank", "Plants that produce seeds but no fruits are called ____.", "gymnosperms | gymnosperm",
           difficulty="easy", page="Page 36"),
        _q("fill_blank", "The green pigment needed for photosynthesis is ____.", "chlorophyll",
           difficulty="easy", page="Page 29"),
        _q("fill_blank", "The heart-shaped gametophyte of a fern is called the ____.", "prothallus",
           difficulty="medium", page="Page 35"),
        _q("short", "What are bryophytes?", "Simple, non-vascular land plants such as mosses and liverworts. "
           "They need water for fertilisation and the gametophyte is the main plant body.", page="Page 32"),
        _q("short", "Name the three main classes of algae.", "Chlorophyceae (green algae), Phaeophyceae "
           "(brown algae) and Rhodophyceae (red algae).", page="Page 30"),
        _q("conceptual", "What is alternation of generations? Explain with an example.",
           "The life cycle alternates between a haploid, gamete-producing gametophyte and a diploid, "
           "spore-producing sporophyte. In a fern the large leafy plant is the sporophyte; its spores grow "
           "into a small prothallus (gametophyte) that makes gametes, and the fertilised egg grows into a new "
           "sporophyte.", difficulty="hard", page="Page 38"),
    ],
}


class Command(BaseCommand):
    help = "Create sample subjects, exams, questions and choices (skips exams that already exist)."

    @transaction.atomic
    def seed_chapter_bank(self):
        """A chapter exam whose attempts each draw 8 random questions from a bigger bank."""
        if Exam.objects.filter(title=BANK_EXAM["title"]).exists():
            self.stdout.write(f"Skipping existing exam: {BANK_EXAM['title']}")
            return 0
        subject, _ = Subject.objects.get_or_create(name=BANK_EXAM["subject"])
        chapter, _ = Chapter.objects.get_or_create(subject=subject, name=BANK_EXAM["chapter"])
        exam = Exam.objects.create(
            title=BANK_EXAM["title"], subject=subject, chapter=chapter,
            category=ExamCategory.objects.filter(slug="school").first(),
            description="Every attempt draws 8 questions at random from this chapter's question bank, "
                        "in a new order with shuffled options.",
            duration=10, negative_marks=Decimal("0.25"), allow_retake=True, questions_per_attempt=8,
        )
        result = import_items(exam, BANK_EXAM["questions"], origin=Question.Origin.MANUAL, approved=True)
        self.stdout.write(self.style.SUCCESS(f"Created exam: {exam.title} ({result.created} questions in the bank)"))
        return 1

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
        created += self.seed_chapter_bank()
        self.stdout.write(self.style.SUCCESS(f"Done. {created} exam(s) created."))
