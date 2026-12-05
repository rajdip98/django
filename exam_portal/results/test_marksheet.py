import json
from datetime import timedelta
from decimal import Decimal
from io import StringIO
from types import SimpleNamespace

from django.contrib.auth.models import Group, User
from django.core.management import call_command
from django.test import TestCase, override_settings
from django.urls import reverse
from django.utils import timezone

from accounts.tests import set_auth_records
from control import tools
from exams.models import Board
from exams.tests import make_exam
from portal.models import Notification

from . import marksheet as ms
from .models import Attempt, Marksheet


def finished(student, exam, score, total, days_ago=0):
    """A finished attempt with this score, without going through the exam pages."""
    when = timezone.now() - timedelta(days=days_ago)
    return Attempt.objects.create(student=student, exam=exam, status=Attempt.Status.SUBMITTED, started_at=when,
                                  submitted_at=when, score=Decimal(score), total_marks=total)


class FakeAI:
    def __init__(self, reply=None, error=None):
        self.reply, self.error, self.requests = reply, error, []
        self.messages = SimpleNamespace(create=self.create)

    def create(self, **kwargs):
        self.requests.append(kwargs)
        if self.error:
            raise self.error
        text = SimpleNamespace(type="text", text=json.dumps(self.reply))
        return SimpleNamespace(stop_reason="end_turn", content=[text])


class GradingTests(TestCase):
    def test_cbse_scale(self):
        for pct, grade in [(100, "A1"), (91, "A1"), (90.99, "A2"), (75, "B1"), (61, "B2"), (55, "C1"),
                           (41, "C2"), (33, "D"), (32.99, "E"), (0, "E")]:
            self.assertEqual(ms.grade_for(Decimal(str(pct)))[0], grade, pct)

    def test_best_attempt_per_exam_grouped_by_subject(self):
        stu = User.objects.create_user("stu", "s@example.com", "pw", first_name="Rina")
        physics, _ = make_exam(title="Motion")
        physics2, _ = make_exam(title="Force")
        physics2.subject = physics.subject
        physics2.save()
        chem, _ = make_exam(title="Atoms")
        finished(stu, physics, "2", 4, days_ago=3)
        finished(stu, physics, "4", 4)  # best of the two
        finished(stu, physics2, "3", 4)
        finished(stu, chem, "-1", 4)  # negative marks count as zero
        sheet = ms.create_marksheet(stu, ai=False)
        rows = {r["subject"]: r for r in sheet.rows}
        self.assertEqual(rows[physics.subject.name]["score"], "7.00")
        self.assertEqual(rows[physics.subject.name]["out_of"], 8)
        self.assertEqual(rows[physics.subject.name]["grade"], "A2")  # 87.5%
        self.assertEqual(rows[chem.subject.name]["percent"], "0.00")
        self.assertEqual(sheet.exams_counted, 3)
        self.assertEqual((sheet.total_score, sheet.total_out_of), (Decimal("7.00"), 12))
        self.assertEqual(sheet.percentage, Decimal("58.33"))
        self.assertEqual(sheet.grade, "C1")
        self.assertEqual(sheet.cgpa, Decimal("4.5"))  # (9 + 0) / 2
        self.assertEqual(sheet.result, Marksheet.Result.IMPROVE)  # one subject below 33%
        self.assertIn("Rina scored 58.33%", sheet.remark)
        self.assertIn(chem.subject.name, sheet.remark)
        self.assertEqual(sheet.remark_status, Marksheet.RemarkStatus.AUTO)
        self.assertTrue(sheet.serial.startswith("MS-"))

    def test_filters_and_no_results(self):
        stu = User.objects.create_user("stu", "s@example.com", "pw")
        cbse = Board.objects.get(code="cbse")
        cbse_exam, _ = make_exam(board=cbse, class_level=10)
        other, _ = make_exam()
        finished(stu, cbse_exam, "4", 4)
        finished(stu, other, "1", 4, days_ago=40)
        self.assertEqual(ms.create_marksheet(stu, board=cbse, class_level=10, ai=False).exams_counted, 1)
        self.assertEqual(ms.create_marksheet(stu, date_from=timezone.localdate() - timedelta(days=5),
                                             ai=False).exams_counted, 1)
        nobody = User.objects.create_user("new", "n@example.com", "pw")
        with self.assertRaises(ms.MarksheetError):
            ms.create_marksheet(nobody, ai=False)


class AIRemarkTests(TestCase):
    def setUp(self):
        self.stu = User.objects.create_user("stu", "s@example.com", "pw", first_name="Rina")
        exam, _ = make_exam(title="Motion")
        finished(self.stu, exam, "3", 4)
        self.subject = exam.subject.name
        self.sheet = ms.create_marksheet(self.stu, ai=False, language="bn")

    def test_ai_writes_the_remark(self):
        ai = FakeAI({"remark": "Rina did well.", "subjects": [{"subject": self.subject, "comment": "Good work"},
                                                               {"subject": "Invented", "comment": "x"}]})
        sheet = ms.write_remark(self.sheet.pk, client=ai)
        self.assertEqual(sheet.remark, "Rina did well.")
        self.assertEqual(sheet.subject_comments, {self.subject: "Good work"})
        self.assertEqual(sheet.remark_status, Marksheet.RemarkStatus.AI)
        request = ai.requests[0]
        self.assertIn("Bengali", request["messages"][0]["content"])
        self.assertIn('"percent": "75.00"', request["messages"][0]["content"])
        self.assertNotIn("s@example.com", request["messages"][0]["content"])  # no email sent to the AI
        self.assertEqual(request["output_config"]["format"]["type"], "json_schema")

    def test_failure_keeps_the_automatic_remark(self):
        before = self.sheet.remark
        with self.assertLogs("results.marksheet", "ERROR"):
            sheet = ms.write_remark(self.sheet.pk, client=FakeAI(error=RuntimeError("boom")))
        self.assertEqual(sheet.remark, before)
        self.assertEqual(sheet.remark_status, Marksheet.RemarkStatus.AUTO)
        self.assertIn("boom", sheet.remark_error)

    def test_missing_api_key_is_explained(self):
        from unittest import mock

        empty = SimpleNamespace(api_key=None, auth_token=None, credentials=None)
        with mock.patch("anthropic.Anthropic", return_value=empty):
            sheet = ms.write_remark(self.sheet.pk)
        self.assertEqual(sheet.remark_status, Marksheet.RemarkStatus.AUTO)
        self.assertIn("ANTHROPIC_API_KEY", sheet.remark_error)

    @override_settings(MARKSHEET_AI_ENABLED=False)
    def test_ai_switched_off(self):
        sheet = ms.create_marksheet(self.stu)
        self.assertEqual(sheet.remark_status, Marksheet.RemarkStatus.AUTO)

    @override_settings(MARKSHEET_AI_RUN_IN_BACKGROUND=False)
    def test_runs_after_commit(self):
        from unittest import mock

        with mock.patch.object(ms, "write_remark") as write, self.captureOnCommitCallbacks(execute=True):
            sheet = ms.create_marksheet(self.stu)
        write.assert_called_once_with(sheet.pk)


@override_settings(MARKSHEET_AI_ENABLED=False)
class StudentMarksheetTests(TestCase):
    def setUp(self):
        self.stu = User.objects.create_user("stu", "s@example.com", "pw", first_name="Rina")
        self.client.force_login(self.stu)
        self.exam, _ = make_exam(title="Motion")

    def test_create_view_print_and_verify(self):
        page = self.client.get(reverse("my_marksheets"))
        self.assertContains(page, "Finish at least one exam")
        self.assertRedirects(self.client.post(reverse("my_marksheets")), reverse("my_marksheets"))
        self.assertFalse(Marksheet.objects.exists())

        finished(self.stu, self.exam, "3", 4)
        response = self.client.post(reverse("my_marksheets"))
        sheet = Marksheet.objects.get()
        self.assertRedirects(response, reverse("marksheet_detail", args=[sheet.pk]))
        page = self.client.get(reverse("marksheet_detail", args=[sheet.pk]))
        for text in ("Rina", sheet.serial, "B1", "75.00", "Print / Save as PDF", sheet.verify_code):
            self.assertContains(page, text)

        self.client.logout()
        verify = self.client.get(reverse("marksheet_verify", args=[sheet.verify_code.lower()]))
        self.assertContains(verify, "genuine")
        self.assertContains(verify, sheet.serial)
        self.assertEqual(self.client.get(reverse("marksheet_verify", args=["NOPE"])).status_code, 404)

    def test_privacy(self):
        finished(self.stu, self.exam, "3", 4)
        sheet = ms.create_marksheet(self.stu)
        other = User.objects.create_user("other", "o@example.com", "pw")
        self.client.force_login(other)
        self.assertEqual(self.client.get(reverse("marksheet_detail", args=[sheet.pk])).status_code, 404)
        self.assertEqual(self.client.post(reverse("marksheet_refresh", args=[sheet.pk])).status_code, 404)
        # Hidden marksheets are not shown to their student, nor verifiable.
        sheet.is_published = False
        sheet.save()
        self.client.force_login(self.stu)
        self.assertEqual(self.client.get(reverse("marksheet_detail", args=[sheet.pk])).status_code, 404)
        self.assertNotContains(self.client.get(reverse("my_marksheets")), sheet.title)
        self.assertEqual(self.client.get(reverse("marksheet_verify", args=[sheet.verify_code])).status_code, 404)

    def test_refresh_adds_new_results_and_is_limited(self):
        finished(self.stu, self.exam, "1", 4)
        sheet = ms.create_marksheet(self.stu)
        Marksheet.objects.filter(pk=sheet.pk).update(updated_at=timezone.now() - timedelta(hours=1))
        exam2, _ = make_exam(title="Cells")
        finished(self.stu, exam2, "4", 4)
        page = self.client.get(reverse("marksheet_detail", args=[sheet.pk]))
        self.assertContains(page, "newer than this marksheet")
        self.client.post(reverse("marksheet_refresh", args=[sheet.pk]))
        sheet.refresh_from_db()
        self.assertEqual(sheet.exams_counted, 2)
        # Straight away again: refused.
        self.client.post(reverse("marksheet_refresh", args=[sheet.pk]))
        self.assertContains(self.client.get(reverse("marksheet_detail", args=[sheet.pk])), "updated a short while ago")

    def test_daily_limit(self):
        from . import views

        finished(self.stu, self.exam, "3", 4)
        for _ in range(views.MARKSHEETS_PER_DAY):
            self.client.post(reverse("my_marksheets"))
        response = self.client.post(reverse("my_marksheets"), follow=True)
        self.assertContains(response, "enough marksheets for today")
        self.assertEqual(Marksheet.objects.count(), views.MARKSHEETS_PER_DAY)

    def test_class_scope(self):
        cbse = Board.objects.get(code="cbse")
        self.stu.profile.board, self.stu.profile.class_level = cbse, 10
        self.stu.profile.save()
        mine, _ = make_exam(board=cbse, class_level=10)
        finished(self.stu, mine, "4", 4)
        finished(self.stu, self.exam, "0", 4)
        self.assertContains(self.client.get(reverse("my_marksheets")), "Only CBSE Class 10 exams")
        self.client.post(reverse("my_marksheets"), {"scope": "class"})
        self.assertEqual(Marksheet.objects.get().exams_counted, 1)


@override_settings(MARKSHEET_AI_ENABLED=False)
class AdminMarksheetTests(TestCase):
    def setUp(self):
        self.boss = User.objects.create_superuser("boss", "boss@example.com", "pw")
        self.client.force_login(self.boss)
        set_auth_records(self.client, self.boss, "password")
        self.cbse = Board.objects.get(code="cbse")
        self.exam, _ = make_exam(board=self.cbse, class_level=10)
        self.students = []
        for i, score in enumerate(["4", "2"]):
            stu = User.objects.create_user(f"s{i}", f"s{i}@example.com", "pw")
            stu.profile.board, stu.profile.class_level = self.cbse, 10
            stu.profile.save()
            finished(stu, self.exam, score, 4)
            self.students.append(stu)
        User.objects.create_user("idle", "i@example.com", "pw")  # no exams: skipped

    def test_create_for_a_class_and_actions(self):
        url = reverse("admin:results_marksheet_create")
        self.assertContains(self.client.get(url), "Create marksheets automatically")
        response = self.client.post(url, {"board": self.cbse.pk, "class_level": 10, "title": "Term 1",
                                          "publish": "on"})
        self.assertRedirects(response, reverse("admin:results_marksheet_changelist"))
        self.assertEqual(list(Marksheet.objects.order_by("student__username").values_list("student__username",
                                                                                          "grade")),
                         [("s0", "A1"), ("s1", "C2")])
        self.assertTrue(all(m.title == "Term 1" and m.created_by == self.boss for m in Marksheet.objects.all()))

        changelist = self.client.get(reverse("admin:results_marksheet_changelist"))
        self.assertContains(changelist, "Create marksheets")
        sheet = Marksheet.objects.first()
        self.assertContains(self.client.get(reverse("admin:results_marksheet_change", args=[sheet.pk])),
                            "Open / print")
        # Staff can open any marksheet.
        self.assertEqual(self.client.get(reverse("marksheet_detail", args=[sheet.pk])).status_code, 200)

        ids = list(Marksheet.objects.values_list("pk", flat=True))
        self.client.post(reverse("admin:results_marksheet_changelist"),
                         {"action": "unpublish", "_selected_action": ids})
        self.assertFalse(Marksheet.objects.filter(is_published=True).exists())
        export = self.client.post(reverse("admin:results_marksheet_changelist"),
                                  {"action": "export_marksheets", "_selected_action": ids})
        self.assertIn("A1", export.content.decode("utf-8-sig"))

    def test_create_errors(self):
        url = reverse("admin:results_marksheet_create")
        self.assertContains(self.client.post(url, {"usernames": "idle, s0"}), "idle")
        self.assertContains(self.client.post(url, {"class_level": 3}), "No students match")
        self.client.post(url, {"usernames": "s1", "publish": "on"})
        self.assertEqual(list(Marksheet.objects.values_list("student__username", flat=True)), ["s1"])

    def test_examiners_can_create_marksheets(self):
        teacher = User.objects.create_user("teacher", "t@example.com", "pw", is_staff=True)
        teacher.groups.add(Group.objects.get(name="Examiners"))
        self.client.force_login(teacher)
        set_auth_records(self.client, teacher, "password")
        self.assertEqual(self.client.get(reverse("admin:results_marksheet_create")).status_code, 200)
        self.assertContains(self.client.get(reverse("admin:index")), "Create marksheets (AI)")

    def test_ai_control_tool(self):
        plan = tools.create_marksheets_prepare({"board": "CBSE", "class_level": 10, "title": "Term 1"})
        self.assertIn("2 student(s)", plan.summary)
        self.assertEqual(plan.risk, "medium")
        with self.assertRaises(tools.ToolError):
            tools.create_marksheets_prepare({})
        result, undo = tools.create_marksheets_execute({"board": "CBSE", "class_level": 10},
                                                       tools.Context(user=self.boss))
        self.assertEqual(result["created"], 2)
        tools.create_marksheets_undo(undo, tools.Context(user=self.boss))
        self.assertFalse(Marksheet.objects.filter(is_published=True).exists())

    def test_management_command(self):
        out = StringIO()
        call_command("create_marksheets", "--board", "cbse", "--class", "10", "--no-ai", stdout=out)
        self.assertIn("Created 2 marksheet(s)", out.getvalue())


class AdminPasswordTests(TestCase):
    def setUp(self):
        self.boss = User.objects.create_superuser("boss", "boss@example.com", "old-pass-123")
        self.client.force_login(self.boss)
        set_auth_records(self.client, self.boss, "password")

    def test_change_my_password_in_the_admin(self):
        index = self.client.get(reverse("admin:index"))
        self.assertContains(index, reverse("admin:password_change"))
        self.assertContains(index, "Change my password")
        response = self.client.post(reverse("admin:password_change"), {
            "old_password": "old-pass-123", "new_password1": "A-much-better-pass-42",
            "new_password2": "A-much-better-pass-42"})
        self.assertRedirects(response, reverse("admin:password_change_done"))
        self.boss.refresh_from_db()
        self.assertTrue(self.boss.check_password("A-much-better-pass-42"))
        # Still signed in after the change.
        self.assertEqual(self.client.get(reverse("admin:index")).status_code, 200)

    def test_set_a_students_password(self):
        stu = User.objects.create_user("stu", "s@example.com", "pw")
        self.assertContains(self.client.get(reverse("admin:auth_user_changelist")), "Set new password")
        response = self.client.post(reverse("admin:auth_user_password_change", args=[stu.pk]), {
            "password1": "Student-new-pass-9", "password2": "Student-new-pass-9", "usable_password": "true"})
        self.assertEqual(response.status_code, 302)
        stu.refresh_from_db()
        self.assertTrue(stu.check_password("Student-new-pass-9"))
        self.assertTrue(Notification.objects.filter(user=stu, title="Your password was changed").exists())

    def test_staff_cannot_change_a_super_admins_password(self):
        helper = User.objects.create_user("helper", "h@example.com", "pw", is_staff=True)
        from django.contrib.auth.models import Permission

        helper.user_permissions.add(*Permission.objects.filter(codename__in=["change_user", "view_user"]))
        self.client.force_login(helper)
        set_auth_records(self.client, helper, "password")
        response = self.client.post(reverse("admin:auth_user_password_change", args=[self.boss.pk]), {
            "password1": "Hacked-pass-123", "password2": "Hacked-pass-123", "usable_password": "true"})
        self.assertEqual(response.status_code, 403)
        self.boss.refresh_from_db()
        self.assertTrue(self.boss.check_password("old-pass-123"))
        # A student's password they may set.
        stu = User.objects.create_user("stu", "s@example.com", "pw")
        self.client.post(reverse("admin:auth_user_password_change", args=[stu.pk]), {
            "password1": "Student-new-pass-9", "password2": "Student-new-pass-9", "usable_password": "true"})
        stu.refresh_from_db()
        self.assertTrue(stu.check_password("Student-new-pass-9"))
