"""
Turn question rows (from a CSV/JSON file or from the AI generator) into
Question and Choice rows of an exam.

Every source produces the same plain dict per question:

    {
        "type": "mcq" | "true_false" | "fill_blank" | "short" | "conceptual",
        "question": "Which plant group has vascular tissue?",
        "options": ["Algae", "Bryophytes", "Pteridophytes", "Fungi"],   # mcq only
        "answer": "Pteridophytes",       # option text or letter (mcq), True/False,
                                         # accepted text (fill_blank), model answer
        "explanation": "...", "difficulty": "easy" | "medium" | "hard",
        "page": "Page 34", "marks": 1,
    }

Rows that are not usable are skipped with a reason instead of stopping the
whole import.
"""
import csv
import io
import json
from dataclasses import dataclass, field

from django.db import transaction
from django.db.models import Max

from exams.models import Choice, Question

MAX_OPTIONS = 6
LETTERS = "ABCDEF"

TYPE_ALIASES = {
    "mcq": Question.Type.MCQ, "multiple choice": Question.Type.MCQ, "multiple_choice": Question.Type.MCQ,
    "true_false": Question.Type.TRUE_FALSE, "true/false": Question.Type.TRUE_FALSE,
    "true false": Question.Type.TRUE_FALSE, "tf": Question.Type.TRUE_FALSE,
    "fill_blank": Question.Type.FILL_BLANK, "fill in the blank": Question.Type.FILL_BLANK,
    "fill in the blanks": Question.Type.FILL_BLANK, "fill_in_the_blank": Question.Type.FILL_BLANK,
    "fib": Question.Type.FILL_BLANK, "blank": Question.Type.FILL_BLANK,
    "short": Question.Type.SHORT, "short answer": Question.Type.SHORT, "short question": Question.Type.SHORT,
    "conceptual": Question.Type.CONCEPTUAL, "concept": Question.Type.CONCEPTUAL,
    "conceptual question": Question.Type.CONCEPTUAL,
}
TRUE_WORDS = {"true", "t", "yes", "y", "সত্য", "ঠিক"}
FALSE_WORDS = {"false", "f", "no", "n", "মিথ্যা", "ভুল"}
DIFFICULTIES = {d.value for d in Question.Difficulty}

CSV_COLUMNS = ["type", "question", "option_a", "option_b", "option_c", "option_d",
               "answer", "explanation", "difficulty", "page", "marks"]


class ImportFileError(ValueError):
    """The file as a whole could not be read."""


@dataclass
class ImportResult:
    created: int = 0
    skipped: list = field(default_factory=list)  # (row number, reason)

    @property
    def summary(self):
        text = f"{self.created} question(s) added"
        if self.skipped:
            text += f", {len(self.skipped)} skipped"
        return text


def _clean(value):
    return " ".join(str(value).split()) if value is not None else ""


def _build(item, default_type=None):
    """Validate one row. Return (question kwargs, [(choice text, is_correct)]) or raise ValueError."""
    if not isinstance(item, dict):
        raise ValueError("not an object")
    raw_type = _clean(item.get("type") or default_type or "mcq").lower()
    q_type = TYPE_ALIASES.get(raw_type)
    if q_type is None:
        raise ValueError(f"unknown question type '{raw_type}'")

    text = str(item.get("question") or "").strip()
    if not text:
        raise ValueError("question text is empty")
    answer = str(item.get("answer") or "").strip()

    difficulty = _clean(item.get("difficulty")).lower() or Question.Difficulty.MEDIUM
    if difficulty not in DIFFICULTIES:
        raise ValueError(f"difficulty must be easy, medium or hard, not '{difficulty}'")
    try:
        marks = int(item.get("marks") or 1)
    except (TypeError, ValueError):
        raise ValueError("marks must be a whole number")
    if marks < 1:
        raise ValueError("marks must be at least 1")

    fields = {
        "question_type": q_type,
        "question_text": text,
        "explanation": str(item.get("explanation") or "").strip(),
        "difficulty": difficulty,
        "source_reference": _clean(item.get("page"))[:200],
        "marks": marks,
        "answer_text": "",
    }

    choices = []
    if q_type == Question.Type.MCQ:
        options = [_clean(o) for o in (item.get("options") or []) if _clean(o)]
        if not 2 <= len(options) <= MAX_OPTIONS:
            raise ValueError(f"multiple choice needs 2 to {MAX_OPTIONS} options")
        if len({o.casefold() for o in options}) != len(options):
            raise ValueError("two options are the same")
        if any(len(o) > 300 for o in options):
            raise ValueError("an option is longer than 300 characters")
        wanted = _clean(answer)
        if len(wanted) == 1 and wanted.upper() in LETTERS[:len(options)]:
            correct = LETTERS.index(wanted.upper())
        else:
            matches = [i for i, o in enumerate(options) if o.casefold() == wanted.casefold()]
            if len(matches) != 1:
                raise ValueError("the answer must be one of the options (or its letter A, B, C …)")
            correct = matches[0]
        choices = [(o, i == correct) for i, o in enumerate(options)]
    elif q_type == Question.Type.TRUE_FALSE:
        word = _clean(answer).lower()
        if word in TRUE_WORDS:
            is_true = True
        elif word in FALSE_WORDS:
            is_true = False
        else:
            raise ValueError("a True / False answer must be True or False")
        choices = [("True", is_true), ("False", not is_true)]
    else:
        if not answer:
            raise ValueError("the answer is empty")
        if q_type == Question.Type.FILL_BLANK and len(answer) > 300:
            raise ValueError("a fill-in-the-blank answer must be at most 300 characters")
        fields["answer_text"] = answer
    return fields, choices


def import_items(exam, items, origin=Question.Origin.IMPORT, approved=False, default_type=None):
    """Add the usable rows of ``items`` to ``exam``'s question bank."""
    result = ImportResult()
    built = []
    for number, item in enumerate(items, start=1):
        try:
            built.append(_build(item, default_type))
        except ValueError as exc:
            result.skipped.append((number, str(exc)))

    with transaction.atomic():
        order = (exam.questions.aggregate(m=Max("order"))["m"] or 0)
        for fields, choices in built:
            order += 1
            q = Question.objects.create(exam=exam, order=order, is_approved=approved, origin=origin, **fields)
            Choice.objects.bulk_create(
                Choice(question=q, choice_text=text, is_correct=ok) for text, ok in choices
            )
            result.created += 1
    return result


# ---- reading files ---------------------------------------------------------------

def read_csv(raw_bytes):
    try:
        text = raw_bytes.decode("utf-8-sig")
    except UnicodeDecodeError:
        raise ImportFileError("The CSV file must be saved as UTF-8.")
    reader = csv.DictReader(io.StringIO(text))
    if not reader.fieldnames or "question" not in [h.strip().lower() for h in reader.fieldnames]:
        raise ImportFileError("The CSV file needs a header row with at least a 'question' column.")
    items = []
    for row in reader:
        row = {(k or "").strip().lower(): (v or "").strip() for k, v in row.items() if k}
        if not any(row.values()):
            continue  # blank line
        row["options"] = [row.get(f"option_{letter.lower()}", "") for letter in LETTERS]
        items.append(row)
    return items


def read_json(raw_bytes):
    try:
        data = json.loads(raw_bytes.decode("utf-8-sig"))
    except (UnicodeDecodeError, json.JSONDecodeError) as exc:
        raise ImportFileError(f"This is not a valid JSON file ({exc}).")
    if isinstance(data, dict):
        data = data.get("questions")
    if not isinstance(data, list):
        raise ImportFileError('The JSON file must be a list of questions, or {"questions": [...]}.')
    return data


def read_file(name, raw_bytes):
    name = name.lower()
    if name.endswith(".csv"):
        return read_csv(raw_bytes)
    if name.endswith(".json"):
        return read_json(raw_bytes)
    raise ImportFileError("Upload a .csv or .json file.")


def sample_csv():
    rows = [
        ["mcq", "Which plant group has vascular tissue but no seeds?", "Algae", "Bryophytes",
         "Pteridophytes", "Gymnosperms", "C", "Pteridophytes such as ferns have xylem and phloem.",
         "medium", "Page 34", "1"],
        ["true_false", "Algae are always multicellular.", "", "", "", "", "False",
         "Many algae, like Chlamydomonas, are unicellular.", "easy", "Page 30", "1"],
        ["fill_blank", "The dominant phase in the life cycle of a moss is the ____.", "", "", "", "",
         "gametophyte", "", "medium", "Page 33", "1"],
        ["short", "What are bryophytes?", "", "", "", "",
         "Non-vascular land plants such as mosses and liverworts.", "", "easy", "Page 32", "2"],
    ]
    out = io.StringIO()
    writer = csv.writer(out)
    writer.writerow(CSV_COLUMNS)
    writer.writerows(rows)
    return out.getvalue()
