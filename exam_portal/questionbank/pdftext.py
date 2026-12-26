"""
Read the questions of a question paper from the text of a PDF, without AI.

Used when the server has no AI key. It understands the usual layout of a
printed paper:

    1. Which plant group has vascular tissue?
       (a) Algae   (b) Bryophytes   (c) Pteridophytes   (d) Fungi
       Answer: (c)
       Explanation: ...                                     (optional)

    Q2. The cell is the unit of life. (True/False)  Ans: True
    3. Plants make food by ________.  Answer: photosynthesis

An answer may also come from an answer key after the questions
("Answer key" / "Answers", then "1. c  2. True  3-b" …). Questions whose answer
cannot be found are reported, not guessed: the AI does that when a key is set.
Scanned papers (pictures of pages) have no text to read; they need the AI.
"""
import io
import re

MAX_QUESTIONS = 500

QUESTION_START = re.compile(r"^\s*(?:Q(?:uestion)?\s*\.?\s*(?:No\.?\s*)?)?(\d{1,3})\s*[.):]\s*(\S.*)$", re.I)
ANSWER_LINE = re.compile(r"^\s*(?:Ans(?:wer)?s?|Correct\s+answer|Correct\s+option|উত্তর)\s*[:.\-–=]+\s*(.+)$", re.I)
INLINE_ANSWER = re.compile(r"\s(?:Ans(?:wer)?|উত্তর)\s*[:.\-–=]+\s*(\S.*)$", re.I)
EXPLANATION_LINE = re.compile(r"^\s*(?:Explanation|Solution|Reason|ব্যাখ্যা)\s*[:.\-–]+\s*(.+)$", re.I)
KEY_HEADING = re.compile(r"^\s*(?:answer\s*key|answers?|key|solutions?|উত্তরমালা|উত্তর)\s*[:.\-–]?\s*$", re.I)
KEY_PAIR = re.compile(r"(\d{1,3})\s*[.):\-–=]?\s*\(?\s*([A-Fa-f]|True|False|T|F)\s*\)?(?=[\s,;|]|$)", re.I)
OPTION_MARK = re.compile(r"(?:(?<=\s)|^)(?:\(([A-Fa-f])\)|([A-Fa-f])[.)])\s*")
LETTER_ANSWER = re.compile(r"^\(?\s*([A-Fa-f])\s*\)?(?:[\s.):,-]|$)")
TRUE_FALSE_HINT = re.compile(r"\(?\s*(?:True\s*(?:/|or)\s*False|T\s*/\s*F|সত্য\s*/\s*মিথ্যা)\s*\)?\s*\.?\s*$", re.I)
BLANK = re.compile(r"_{3,}|\.{5,}|…{2,}")
TRUE_WORDS = {"true", "t", "সত্য", "ঠিক"}
FALSE_WORDS = {"false", "f", "মিথ্যা", "ভুল"}


class PdfTextError(ValueError):
    """The PDF has no text that can be read."""


def pdf_pages(raw_bytes):
    """The text of each page of the PDF."""
    try:
        from pypdf import PdfReader
    except ImportError:
        raise PdfTextError("Reading PDFs without AI needs the 'pypdf' package: run pip install -r requirements.txt")
    try:
        reader = PdfReader(io.BytesIO(raw_bytes))
        if reader.is_encrypted:
            reader.decrypt("")
        pages = [page.extract_text() or "" for page in reader.pages]
    except Exception as exc:  # noqa: BLE001 - pypdf raises many kinds of errors for broken files
        raise PdfTextError(f"The PDF could not be read ({exc}).")
    if not any(text.strip() for text in pages):
        raise PdfTextError("This PDF has no text to read (it is probably scanned pages). "
                           "Set up the AI (ANTHROPIC_API_KEY) to read scanned papers.")
    return pages


def _clean(text):
    return " ".join(text.split())


def _split_options(text):
    """(question text, [options]) when the text has options a), b), … in order; else (text, [])."""
    marks = list(OPTION_MARK.finditer(text))
    for start, first in enumerate(marks):
        letter = (first.group(1) or first.group(2))
        if letter not in "aA":
            continue
        run = [first]
        for mark in marks[start + 1:]:
            want = chr(ord(letter) + len(run))
            if (mark.group(1) or mark.group(2)) == want:
                run.append(mark)
        if len(run) < 2:
            continue
        question = text[:first.start()].strip()
        options = []
        for i, mark in enumerate(run):
            end = run[i + 1].start() if i + 1 < len(run) else len(text)
            options.append(_clean(text[mark.end():end]))
        if question and all(options):
            return question, options
    return text, []


def _key_answers(lines):
    """Answers from an answer key at the end: {question number: answer}."""
    key = {}
    for line in lines:
        for number, answer in KEY_PAIR.findall(line):
            key.setdefault(int(number), answer)
    return key


def parse_question_paper(pages):
    """
    Return (items, problems): question dicts for questionbank.importer, and
    (question number, reason) for questions that could not be used.
    """
    lines = [(page_no, line) for page_no, text in enumerate(pages, start=1) for line in text.splitlines()]
    # An answer key after the questions.
    key_lines = []
    for i, (_, line) in enumerate(lines):
        if KEY_HEADING.match(line) and i > 0:
            key_lines = [text for _, text in lines[i + 1:]]
            lines = lines[:i]
            break
    key = _key_answers(key_lines)

    blocks = []
    for page_no, line in lines:
        start = QUESTION_START.match(line)
        if start and not ANSWER_LINE.match(line):
            blocks.append({"number": int(start.group(1)), "page": page_no, "lines": [start.group(2)]})
        elif blocks and line.strip():
            blocks[-1]["lines"].append(line)

    items, problems = [], []
    for block in blocks[:MAX_QUESTIONS]:
        answer, explanation, body = "", "", []
        for line in block["lines"]:
            found = ANSWER_LINE.match(line)
            if found:
                answer = found.group(1).strip()
                continue
            found = EXPLANATION_LINE.match(line)
            if found:
                explanation = found.group(1).strip()
                continue
            inline = INLINE_ANSWER.search(line)
            if inline and not answer:
                answer = inline.group(1).strip()
                line = line[:inline.start()]
            body.append(line)
        text = "\n".join(body).strip()
        if not answer and block["number"] in key:
            answer = key[block["number"]]

        question, options = _split_options(text)
        question = _clean(question)
        item = {"question": question, "options": options, "answer": "", "explanation": _clean(explanation),
                "page": f"Page {block['page']}", "difficulty": "medium"}
        word = _clean(answer).lower().strip(".()")
        if options:
            item["type"] = "mcq"
            letter = LETTER_ANSWER.match(_clean(answer))
            if letter and letter.group(1).upper() in "ABCDEF"[:len(options)]:
                item["answer"] = letter.group(1).upper()
            else:
                item["answer"] = _clean(answer)
        elif TRUE_FALSE_HINT.search(question) or word in TRUE_WORDS | FALSE_WORDS:
            item["type"] = "true_false"
            item["question"] = TRUE_FALSE_HINT.sub("", question).strip() or question
            item["answer"] = "True" if word in TRUE_WORDS else "False" if word in FALSE_WORDS else ""
        else:
            item["type"] = "fill_blank" if BLANK.search(question) else "short"
            item["answer"] = _clean(answer)
        if not item["answer"]:
            problems.append((block["number"], "no answer found (add “Answer: …” or an answer key, or use the AI)"))
            continue
        items.append(item)
    return items, problems
