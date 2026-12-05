import json
import shutil
import tempfile
from types import SimpleNamespace
from unittest import mock

from django.contrib.auth.models import User
from django.core.files.uploadedfile import SimpleUploadedFile
from django.core.management import call_command
from django.test import TestCase, override_settings
from django.urls import reverse

from exams.models import Chapter, Exam, ExamCategory, Question, Subject

from . import ai
from .importer import import_items, read_csv, sample_csv
from .models import GenerationJob

PDF = b"%PDF-1.4\n% fake chapter for tests\n"


def text_pdf(*pages):
    """A real PDF whose pages hold the given lines of text (for the reader that works without AI)."""
    objects = ["<< /Type /Catalog /Pages 2 0 R >>", None,
               "<< /Type /Font /Subtype /Type1 /BaseFont /Helvetica >>"]
    kids = []
    for lines in pages:
        ops = ["BT", "/F1 11 Tf", "14 TL", "50 780 Td"]
        for line in lines:
            ops.append("(" + line.replace("\\", "\\\\").replace("(", "\\(").replace(")", "\\)") + ") Tj T*")
        ops.append("ET")
        stream = "\n".join(ops)
        objects.append(f"<< /Length {len(stream.encode('latin-1'))} >>\nstream\n{stream}\nendstream")
        objects.append(f"<< /Type /Page /Parent 2 0 R /MediaBox [0 0 595 842] "
                       f"/Resources << /Font << /F1 3 0 R >> >> /Contents {len(objects)} 0 R >>")
        kids.append(f"{len(objects)} 0 R")
    objects[1] = f"<< /Type /Pages /Kids [{' '.join(kids)}] /Count {len(kids)} >>"
    out, offsets = b"%PDF-1.4\n", []
    for number, body in enumerate(objects, start=1):
        offsets.append(len(out))
        out += f"{number} 0 obj\n{body}\nendobj\n".encode("latin-1")
    xref = len(out)
    out += f"xref\n0 {len(objects) + 1}\n0000000000 65535 f \n".encode()
    out += "".join(f"{o:010d} 00000 n \n" for o in offsets).encode()
    out += f"trailer\n<< /Size {len(objects) + 1} /Root 1 0 R >>\nstartxref\n{xref}\n%%EOF\n".encode()
    return out


PAPER_PAGE_1 = [
    "Class 9 Biology - Unit test",
    "1. Which plant group has vascular tissue?",
    "(a) Algae (b) Bryophytes (c) Pteridophytes (d) Fungi",
    "Answer: (c)",
    "Explanation: Pteridophytes have xylem and phloem.",
    "Q2. The cell is the basic unit of life. (True/False)",
    "Ans: True",
]
PAPER_PAGE_2 = [
    "3. Plants make food by ________.",
    "Answer: photosynthesis",
    "4) Which of these is a fungus?",
    "a) Mushroom",
    "b) Moss",
    "c) Fern",
    "5. Name the green pigment of leaves.",
    "6. What is the powerhouse of the cell?",
    "A. Nucleus B. Mitochondria C. Ribosome D. Wall",
    "Answer key",
    "4. a  6 - B",
]


def make_bank_exam(**extra):
    subject = Subject.objects.create(name=f"Biology {Subject.objects.count()}")
    return Exam.objects.create(
        title=extra.pop("title", "Plant Kingdom test"), subject=subject, duration=10,
        category=ExamCategory.objects.get(slug="school"), **extra,
    )


class ImporterTests(TestCase):
    def setUp(self):
        self.exam = make_bank_exam()

    def test_every_type_and_answer_style(self):
        result = import_items(self.exam, [
            {"type": "mcq", "question": "Q1", "options": ["a", "b", "c", "d"], "answer": "C"},
            {"type": "Multiple choice", "question": "Q2", "options": ["Algae", "Fungi"], "answer": "fungi"},
            {"type": "true/false", "question": "Q3", "answer": "মিথ্যা"},
            {"type": "fill_blank", "question": "Q4 ____", "answer": "xylem | Xylem tissue", "page": "Page 4"},
            {"type": "short", "question": "Q5", "answer": "Model answer", "difficulty": "hard", "marks": "2"},
            {"type": "conceptual", "question": "Q6", "answer": "Because…", "explanation": "Why"},
        ])
        self.assertEqual((result.created, result.skipped), (6, []))
        q1, q2, q3, q4, q5, q6 = self.exam.questions.all()
        self.assertEqual(q1.correct_choice.choice_text, "c")
        self.assertEqual(q2.correct_choice.choice_text, "Fungi")
        self.assertEqual([(c.choice_text, c.is_correct) for c in q3.choices.all()], [("True", False), ("False", True)])
        self.assertEqual(q4.accepted_answers, ["xylem", "Xylem tissue"])
        self.assertTrue(q4.is_text_answer_correct("XYLEM tissue"))
        self.assertEqual(q4.source_reference, "Page 4")
        self.assertEqual((q5.difficulty, q5.marks), ("hard", 2))
        self.assertEqual(q6.question_type, Question.Type.CONCEPTUAL)
        self.assertFalse(q1.is_approved)
        self.assertEqual(q1.origin, Question.Origin.IMPORT)
        self.assertEqual([q.order for q in (q1, q6)], [1, 6])

    def test_bad_rows_are_skipped_with_a_reason(self):
        result = import_items(self.exam, [
            {"type": "mcq", "question": "no match", "options": ["a", "b"], "answer": "z"},
            {"type": "mcq", "question": "one option", "options": ["a"], "answer": "a"},
            {"type": "mcq", "question": "dupes", "options": ["a", "A"], "answer": "a"},
            {"type": "true_false", "question": "tf", "answer": "maybe"},
            {"type": "fill_blank", "question": "blank", "answer": ""},
            {"type": "essay", "question": "?", "answer": "x"},
            {"type": "short", "question": "", "answer": "x"},
            {"type": "short", "question": "hard?", "answer": "x", "difficulty": "extreme"},
            "not a dict",
            {"type": "short", "question": "fine", "answer": "x"},
        ])
        self.assertEqual(result.created, 1)
        self.assertEqual([row for row, _ in result.skipped], list(range(1, 10)))
        self.assertIn("one of the options", result.skipped[0][1])

    def test_sample_csv_imports_cleanly(self):
        result = import_items(self.exam, read_csv(sample_csv().encode("utf-8")), approved=True)
        self.assertEqual((result.created, result.skipped), (4, []))
        self.assertEqual(self.exam.pool_size, 3)            # mcq, true/false, fill in the blank
        self.assertEqual(self.exam.revision_questions.count(), 1)  # the short answer

    def test_import_command(self):
        with tempfile.NamedTemporaryFile("w", suffix=".json", delete=False, encoding="utf-8") as f:
            json.dump({"questions": [{"type": "true_false", "question": "Sky is blue", "answer": "true"}]}, f)
        call_command("import_questions", self.exam.pk, f.name, "--approve", stdout=open("/dev/null", "w"))
        self.assertTrue(self.exam.questions.get().is_approved)


class AdminImportAndReviewTests(TestCase):
    def setUp(self):
        self.admin = User.objects.create_superuser("admin", "a@example.com", "pw")
        self.client.force_login(self.admin)
        self.exam = make_bank_exam()

    def test_import_page(self):
        url = reverse("admin:exams_exam_import_questions", args=[self.exam.pk])
        self.assertContains(self.client.get(url), "Download a sample CSV")
        upload = SimpleUploadedFile("q.csv", sample_csv().encode("utf-8") + b"mcq,Broken,a,b,,,z,,,,\n")
        response = self.client.post(url, {"file": upload})
        self.assertContains(response, "4 question(s) added, 1 skipped")
        self.assertContains(response, "the answer must be one of the options")
        self.assertEqual(self.exam.questions.filter(is_approved=False).count(), 4)

        upload = SimpleUploadedFile("q.csv", sample_csv().encode("utf-8"))
        response = self.client.post(url, {"file": upload, "approve": "on"})
        self.assertRedirects(response, reverse("admin:exams_exam_change", args=[self.exam.pk]))
        self.assertEqual(self.exam.questions.filter(is_approved=True).count(), 4)

    def test_import_rejects_other_files(self):
        url = reverse("admin:exams_exam_import_questions", args=[self.exam.pk])
        response = self.client.post(url, {"file": SimpleUploadedFile("q.txt", b"hello")})
        self.assertContains(response, "Upload a .csv or .json file.")

    def test_sample_csv_download(self):
        response = self.client.get(reverse("admin:exams_exam_import_sample"))
        self.assertEqual(response["Content-Type"], "text/csv; charset=utf-8")

    def test_exam_page_shows_bank_links_and_approve_action(self):
        import_items(self.exam, read_csv(sample_csv().encode("utf-8")))
        page = self.client.get(reverse("admin:exams_exam_change", args=[self.exam.pk]))
        self.assertContains(page, "<strong>4</strong> waiting for review", html=False)
        self.assertContains(page, "Generate with AI from a PDF")
        self.client.post(reverse("admin:exams_question_changelist"), {
            "action": "approve",
            "_selected_action": list(self.exam.questions.values_list("pk", flat=True)),
        })
        self.assertEqual(self.exam.pool_size, 3)

    def test_question_form_rules_per_type(self):
        url = reverse("admin:exams_question_add")
        base = {
            "exam": self.exam.pk, "question_text": "Q", "difficulty": "medium", "marks": 1, "order": 0,
            "is_approved": "on", "choices-TOTAL_FORMS": 2, "choices-INITIAL_FORMS": 0,
            "translations-TOTAL_FORMS": 0, "translations-INITIAL_FORMS": 0,
        }
        # A fill-in-the-blank question needs an answer and takes no choices.
        response = self.client.post(url, {**base, "question_type": "fill_blank", "choices-0-choice_text": "x"})
        self.assertContains(response, "Enter the answer for this type of question.")
        self.assertContains(response, "remove the choices")
        response = self.client.post(url, {**base, "question_type": "fill_blank", "answer_text": "xylem"})
        self.assertEqual(response.status_code, 302)
        # Multiple choice still needs exactly one correct choice.
        response = self.client.post(url, {**base, "question_type": "mcq", "choices-0-choice_text": "a",
                                          "choices-1-choice_text": "b"})
        self.assertContains(response, "Mark exactly one choice as correct.")


class FakeStream:
    def __init__(self, message):
        self.message = message

    def __enter__(self):
        return self

    def __exit__(self, *exc):
        return False

    def get_final_message(self):
        return self.message


class FakeClient:
    """Stands in for anthropic.Anthropic(); returns queued responses and records requests."""

    def __init__(self, *responses):
        self.responses = list(responses)
        self.requests = []
        self.beta = SimpleNamespace(messages=SimpleNamespace(stream=self.stream))

    def stream(self, **kwargs):
        self.requests.append(kwargs)
        return FakeStream(self.responses.pop(0))


def reply(questions, stop_reason="end_turn"):
    return SimpleNamespace(
        stop_reason=stop_reason, stop_details=None,
        content=[SimpleNamespace(type="thinking", thinking=""),
                 SimpleNamespace(type="text", text=json.dumps({"questions": questions}))],
    )


def mcqs(n, start=0):
    return [{"question": f"AI question {i}", "options": ["w", "x", "y", "z"], "answer": "y",
             "explanation": "Because.", "difficulty": "medium", "page": f"Page {i}"} for i in range(start, start + n)]


class QuestionPaperReaderTests(TestCase):
    def test_reads_questions_options_answers_and_key(self):
        from .pdftext import parse_question_paper, pdf_pages

        items, problems = parse_question_paper(pdf_pages(text_pdf(PAPER_PAGE_1, PAPER_PAGE_2)))
        self.assertEqual(problems, [(5, "no answer found (add “Answer: …” or an answer key, or use the AI)")])
        by_text = {item["question"]: item for item in items}
        q1 = by_text["Which plant group has vascular tissue?"]
        self.assertEqual((q1["type"], q1["options"], q1["answer"], q1["page"]),
                         ("mcq", ["Algae", "Bryophytes", "Pteridophytes", "Fungi"], "C", "Page 1"))
        self.assertEqual(q1["explanation"], "Pteridophytes have xylem and phloem.")
        q2 = by_text["The cell is the basic unit of life."]
        self.assertEqual((q2["type"], q2["answer"]), ("true_false", "True"))
        q3 = by_text["Plants make food by ________."]
        self.assertEqual((q3["type"], q3["answer"], q3["page"]), ("fill_blank", "photosynthesis", "Page 2"))
        q4 = by_text["Which of these is a fungus?"]
        self.assertEqual((q4["options"], q4["answer"]), (["Mushroom", "Moss", "Fern"], "A"))
        q6 = by_text["What is the powerhouse of the cell?"]
        self.assertEqual((q6["options"][1], q6["answer"]), ("Mitochondria", "B"))
        self.assertEqual(len(items), 5)

    def test_pdf_without_text_is_explained(self):
        from .pdftext import PdfTextError, pdf_pages

        with self.assertRaisesMessage(PdfTextError, "no text to read"):
            pdf_pages(text_pdf([]))
        with self.assertRaisesMessage(PdfTextError, "could not be read"):
            pdf_pages(b"%PDF-1.4 broken")


class AIGenerationTests(TestCase):
    def setUp(self):
        self.media = tempfile.mkdtemp()
        self.addCleanup(shutil.rmtree, self.media)
        self.settings_override = override_settings(MEDIA_ROOT=self.media)
        self.settings_override.enable()
        self.addCleanup(self.settings_override.disable)
        self.exam = make_bank_exam()

    def make_job(self, **counts):
        fields = {"mcq_count": 0, "true_false_count": 0, "fill_blank_count": 0, "short_count": 0,
                  "conceptual_count": 0, **counts}
        return GenerationJob.objects.create(
            exam=self.exam, pdf=SimpleUploadedFile("chapter.pdf", PDF), language="Bengali", **fields,
        )

    def test_batches_are_written_reviewed_and_not_repeated(self):
        job = self.make_job(mcq_count=60, true_false_count=1)
        tf = [{"question": "Algae are plants.", "options": [], "answer": "True", "explanation": "",
               "difficulty": "easy", "page": "Page 2"}]
        bad = {"question": "broken", "options": ["a", "b"], "answer": "nope", "explanation": "",
               "difficulty": "easy", "page": ""}
        client = FakeClient(reply(mcqs(50)), reply(mcqs(9, start=50) + [bad]), reply(tf))

        job = ai.run_job(job.pk, client=client)

        self.assertEqual(job.status, GenerationJob.Status.DONE, job.error)
        self.assertEqual((job.questions_created, job.questions_skipped), (60, 1))
        self.assertEqual(len(client.requests), 3)
        questions = self.exam.questions.all()
        self.assertEqual(questions.count(), 60)
        self.assertFalse(questions.filter(is_approved=True).exists())
        self.assertEqual(set(questions.values_list("origin", flat=True)), {"ai"})
        self.assertEqual(questions.filter(question_type="true_false").count(), 1)
        self.assertEqual(questions.get(question_text="AI question 3").source_reference, "Page 3")

        first, second, third = client.requests
        self.assertEqual(first["model"], "claude-opus-5-5")
        self.assertEqual(first["fallbacks"], "default")
        self.assertEqual(first["output_config"]["format"]["schema"], ai.QUESTIONS_SCHEMA)
        document, prompt = first["messages"][0]["content"]
        self.assertEqual(document["source"]["media_type"], "application/pdf")
        self.assertEqual(document["cache_control"], {"type": "ephemeral"})
        self.assertIn("Write 50 multiple-choice", prompt["text"])
        self.assertIn("in Bengali", prompt["text"])
        self.assertIn("Write 10 multiple-choice", second["messages"][0]["content"][1]["text"])
        self.assertIn("- AI question 49", second["messages"][0]["content"][1]["text"])
        self.assertIn("Write 1 true/false", third["messages"][0]["content"][1]["text"])
        self.assertNotIn("AI question", third["messages"][0]["content"][1]["text"])

    def test_refusal_fails_the_job_but_keeps_earlier_batches(self):
        job = self.make_job(mcq_count=10, short_count=5)
        refused = SimpleNamespace(stop_reason="refusal", content=[],
                                  stop_details=SimpleNamespace(category="cyber"))
        job = ai.run_job(job.pk, client=FakeClient(reply(mcqs(10)), refused))
        self.assertEqual(job.status, GenerationJob.Status.FAILED)
        self.assertIn("declined", job.error)
        self.assertEqual(self.exam.questions.count(), 10)

    def test_text_before_a_fallback_is_ignored(self):
        message = reply(mcqs(1))
        message.content = [SimpleNamespace(type="text", text='{"questi'),
                           SimpleNamespace(type="fallback")] + message.content
        self.assertEqual(json.loads(ai._final_text(message))["questions"][0]["question"], "AI question 0")

    def test_api_errors_are_explained(self):
        import anthropic
        import httpx2 as httpx

        job = self.make_job(mcq_count=5)
        request = httpx.Request("POST", "https://api.anthropic.com/v1/messages")
        error = anthropic.AuthenticationError("bad key", response=httpx.Response(401, request=request), body=None)
        client = FakeClient()
        client.beta.messages.stream = mock.Mock(side_effect=error)
        job = ai.run_job(job.pk, client=client)
        self.assertEqual(job.status, GenerationJob.Status.FAILED)
        self.assertIn("ANTHROPIC_API_KEY", job.error)

    def test_a_job_runs_only_once(self):
        job = self.make_job(mcq_count=5)
        GenerationJob.objects.filter(pk=job.pk).update(status=GenerationJob.Status.RUNNING)
        client = FakeClient()
        ai.run_job(job.pk, client=client)
        self.assertEqual(client.requests, [])

    def test_management_command(self):
        job = self.make_job(mcq_count=2)
        with mock.patch.object(ai, "make_client", return_value=FakeClient(reply(mcqs(2)))):
            call_command("generate_questions", stdout=open("/dev/null", "w"))
        job.refresh_from_db()
        self.assertEqual((job.status, job.questions_created), (GenerationJob.Status.DONE, 2))

    def make_paper_job(self, pdf=None, **extra):
        return GenerationJob.objects.create(
            exam=self.exam, mode=GenerationJob.Mode.EXTRACT, mcq_count=0, true_false_count=0,
            fill_blank_count=0, short_count=0, conceptual_count=0,
            pdf=SimpleUploadedFile("paper.pdf", pdf or text_pdf(PAPER_PAGE_1, PAPER_PAGE_2)), **extra,
        )

    def test_question_paper_is_copied_by_the_ai_in_rounds(self):
        job = self.make_paper_job(approve=True)
        first = [{"type": "mcq", **q} for q in mcqs(100)]
        second = [{"type": "true_false", "question": "Algae are plants.", "options": [], "answer": "False",
                   "explanation": "", "difficulty": "easy", "page": "Page 9"},
                  {"type": "short", "question": "Define a cell.", "options": [], "answer": "The unit of life.",
                   "explanation": "", "difficulty": "easy", "page": "Page 9"}]
        page_one = reply(first)
        page_one.content[-1].text = json.dumps({"questions": first, "finished": False})
        page_two = reply(second)
        page_two.content[-1].text = json.dumps({"questions": second, "finished": True})
        client = FakeClient(page_one, page_two)

        job = ai.run_job(job.pk, client=client)

        self.assertEqual(job.status, GenerationJob.Status.DONE, job.error)
        self.assertEqual((job.questions_created, job.questions_skipped), (102, 0))
        self.assertEqual(len(client.requests), 2)
        self.assertEqual(client.requests[0]["system"], ai.EXTRACT_SYSTEM_PROMPT)
        self.assertEqual(client.requests[0]["output_config"]["format"]["schema"], ai.EXTRACT_SCHEMA)
        self.assertIn("continue with the question after it:\nAI question 99",
                      client.requests[1]["messages"][0]["content"][1]["text"])
        questions = self.exam.questions.all()
        self.assertEqual(questions.filter(is_approved=True).count(), 102)  # "show straight away" was ticked
        self.assertEqual(questions.get(question_text="Algae are plants.").correct_choice.choice_text, "False")
        self.assertEqual(self.exam.pool_size, 101)  # 100 mcq + 1 true/false can go into timed exams

    def test_question_paper_without_ai_key_is_read_from_the_text(self):
        job = self.make_paper_job()
        with mock.patch.dict("os.environ", {}, clear=False) as env:
            env.pop("ANTHROPIC_API_KEY", None)
            env.pop("ANTHROPIC_AUTH_TOKEN", None)
            with mock.patch.object(ai, "make_client", side_effect=ai.GenerationError(ai.NO_KEY_MESSAGE)):
                job = ai.run_job(job.pk)
        self.assertEqual(job.status, GenerationJob.Status.DONE, job.error)
        self.assertEqual((job.questions_created, job.questions_skipped), (5, 1))
        self.assertIn("Read without AI", job.progress)
        self.assertIn("question 5: no answer found", job.progress)
        questions = self.exam.questions.all()
        self.assertFalse(questions.filter(is_approved=True).exists())
        self.assertEqual(set(questions.values_list("origin", flat=True)), {"import"})
        q1 = questions.get(question_text="Which plant group has vascular tissue?")
        self.assertEqual((q1.correct_choice.choice_text, q1.source_reference), ("Pteridophytes", "Page 1"))

    def test_scanned_paper_without_ai_key_fails_with_advice(self):
        job = self.make_paper_job(pdf=text_pdf([]))
        with mock.patch.object(ai, "make_client", side_effect=ai.GenerationError(ai.NO_KEY_MESSAGE)):
            job = ai.run_job(job.pk)
        self.assertEqual(job.status, GenerationJob.Status.FAILED)
        self.assertIn("scanned", job.error)

    def test_admin_upload_of_a_question_paper(self):
        admin_user = User.objects.create_superuser("admin", "a@example.com", "pw")
        self.client.force_login(admin_user)
        url = reverse("admin:questionbank_generationjob_add")
        page = self.client.get(url)
        self.assertContains(page, "Copy the questions of a question paper")
        self.assertContains(page, "Show the questions to students straight away")
        data = {"exam": self.exam.pk, "mode": "extract", "mcq_count": 0, "true_false_count": 0,
                "fill_blank_count": 0, "short_count": 0, "conceptual_count": 0, "language": "Same as the PDF",
                "instructions": "", "approve": "on"}
        with mock.patch.object(ai.threading, "Thread"), self.captureOnCommitCallbacks(execute=True):
            response = self.client.post(url, {**data, "pdf": SimpleUploadedFile("paper.pdf", PDF)}, follow=True)
        self.assertContains(response, "Copying the questions of the paper")
        job = GenerationJob.objects.get()
        self.assertTrue(job.is_extract and job.approve)
        dashboard = self.client.get(reverse("admin:index"))
        self.assertContains(dashboard, "AI: upload a PDF of questions")

    def test_admin_upload_starts_the_job(self):
        admin_user = User.objects.create_superuser("admin", "a@example.com", "pw")
        self.client.force_login(admin_user)
        url = reverse("admin:questionbank_generationjob_add")
        self.assertContains(self.client.get(url, {"exam": self.exam.pk}), f'value="{self.exam.pk}" selected')
        data = {"exam": self.exam.pk, "mode": "write", "mcq_count": 100, "true_false_count": 50, "fill_blank_count": 50,
                "short_count": 50, "conceptual_count": 50, "language": "Same as the PDF", "instructions": ""}

        response = self.client.post(url, {**data, "pdf": SimpleUploadedFile("notes.pdf", b"not a pdf")})
        self.assertContains(response, "This file is not a PDF.")

        with mock.patch.object(ai.threading, "Thread") as thread, \
                self.captureOnCommitCallbacks(execute=True):
            response = self.client.post(url, {**data, "pdf": SimpleUploadedFile("ch1.pdf", PDF)}, follow=True)
        job = GenerationJob.objects.get()
        self.assertEqual(job.created_by, admin_user)
        self.assertEqual(job.total_requested, 300)
        thread.assert_called_once()
        thread.return_value.start.assert_called_once()
        self.assertContains(response, "Generating 300 questions")
        self.assertContains(response, 'http-equiv="refresh"')

        with override_settings(QUESTION_AI_RUN_IN_BACKGROUND=False):
            response = self.client.post(url, {**data, "pdf": SimpleUploadedFile("ch2.pdf", PDF)}, follow=True)
        self.assertContains(response, "manage.py generate_questions")

    def test_job_needs_at_least_one_question(self):
        admin_user = User.objects.create_superuser("admin", "a@example.com", "pw")
        self.client.force_login(admin_user)
        response = self.client.post(reverse("admin:questionbank_generationjob_add"), {
            "exam": self.exam.pk, "mode": "write", "pdf": SimpleUploadedFile("ch.pdf", PDF), "mcq_count": 0,
            "true_false_count": 0, "fill_blank_count": 0, "short_count": 0, "conceptual_count": 0,
            "language": "English",
        })
        self.assertContains(response, "Ask for at least one question.")


class StudentPagesTests(TestCase):
    def setUp(self):
        self.user = User.objects.create_user("stu", "s@example.com", "pw")
        self.client.force_login(self.user)
        self.exam = make_bank_exam()
        self.exam.chapter = Chapter.objects.create(subject=self.exam.subject, name="Plant Kingdom")
        self.exam.save()
        import_items(self.exam, read_csv(sample_csv().encode("utf-8")), approved=True)

    def test_revision_page(self):
        detail = self.client.get(reverse("exam_detail", args=[self.exam.pk]))
        self.assertContains(detail, "1 short and conceptual question with answers")
        page = self.client.get(reverse("revision", args=[self.exam.pk]))
        self.assertContains(page, "What are bryophytes?")
        self.assertContains(page, "Non-vascular land plants")
        self.assertNotContains(page, "Algae are always multicellular.")  # exam questions stay secret

    def test_no_revision_page_without_written_questions(self):
        self.exam.revision_questions.update(is_approved=False)
        self.assertEqual(self.client.get(reverse("revision", args=[self.exam.pk])).status_code, 404)

    def test_exam_without_ready_questions_is_hidden(self):
        self.exam.questions.update(is_approved=False)
        self.assertNotContains(self.client.get(reverse("dashboard")), "Plant Kingdom test")
        self.assertEqual(self.client.get(reverse("exam_detail", args=[self.exam.pk])).status_code, 404)

    def test_dashboard_chapter_filter(self):
        other = make_bank_exam(title="Other chapter test")
        import_items(other, read_csv(sample_csv().encode("utf-8")), approved=True)
        response = self.client.get(reverse("dashboard"), {"chapter": self.exam.chapter_id})
        self.assertContains(response, "Plant Kingdom test")
        self.assertNotContains(response, "Other chapter test")
        self.assertContains(response, 'id="chapter-filter"')

    def test_chapter_must_match_subject(self):
        from django.core.exceptions import ValidationError

        self.exam.chapter = Chapter.objects.create(subject=Subject.objects.create(name="Physics"), name="Motion")
        with self.assertRaises(ValidationError):
            self.exam.full_clean()


class TranslationJobTests(TestCase):
    """The AI translation job, with a fake client (no network)."""

    def setUp(self):
        from exams.tests import make_exam

        self.exam, self.qs = make_exam(title="Translate me")
        self.blank = Question.objects.create(exam=self.exam, question_type="fill_blank", question_text="H2__",
                                             answer_text="O", is_approved=True)

    def _client(self, payload):
        requests = []

        def stream(**kwargs):
            requests.append(kwargs)
            message = SimpleNamespace(stop_reason="end_turn", stop_details=None,
                                      content=[SimpleNamespace(type="text", text=json.dumps(payload))])
            return FakeStream(message)

        client = SimpleNamespace(messages=SimpleNamespace(stream=stream))
        return client, requests

    def _payload(self, skip_choice=False):
        items = []
        for i, (q, right, wrong) in enumerate(self.qs):
            options = [{"id": right.id, "text": "ঠিক"}] + ([] if skip_choice and i == 0 else [{"id": wrong.id, "text": "ভুল"}])
            items.append({"id": q.id, "question": f"প্রশ্ন {i}", "options": options, "answer": "", "explanation": ""})
        items.append({"id": self.blank.id, "question": "H2__ (বাংলা)", "options": [], "answer": "ও", "explanation": ""})
        return {"translations": items}

    def test_translates_and_keeps_choice_ids(self):
        from exams.models import QuestionTranslation
        from questionbank.models import TranslationJob
        from questionbank.translate import run_translation_job

        job = TranslationJob.objects.create(exam=self.exam, language="bn", approve=True)
        client, requests = self._client(self._payload())
        job = run_translation_job(job.pk, client=client)
        self.assertEqual(job.status, TranslationJob.Status.DONE, job.error)
        self.assertEqual(job.translated, 4)
        self.assertIn("output_config", requests[0])
        q, right, _ = self.qs[0]
        t = QuestionTranslation.objects.get(question=q, language="bn")
        self.assertEqual(t.choice_texts[str(right.id)], "ঠিক")
        self.assertTrue(t.created_by_ai)
        self.assertEqual(self.exam.available_languages(), ["en", "bn"])
        self.blank.refresh_from_db()
        self.assertTrue(self.blank.is_text_answer_correct("ও"))

    def test_incomplete_translation_is_skipped_and_unapproved_by_default(self):
        from exams.models import QuestionTranslation
        from questionbank.models import TranslationJob
        from questionbank.translate import run_translation_job

        job = TranslationJob.objects.create(exam=self.exam, language="bn")
        client, _ = self._client(self._payload(skip_choice=True))
        job = run_translation_job(job.pk, client=client)
        self.assertEqual(job.translated, 3)  # the question missing a choice was not saved
        self.assertFalse(QuestionTranslation.objects.filter(question=self.qs[0][0]).exists())
        self.assertFalse(QuestionTranslation.objects.filter(is_approved=True).exists())
        self.assertEqual(self.exam.available_languages(), ["en"])
