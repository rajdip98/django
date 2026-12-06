from datetime import time as dtime
from datetime import timedelta
from decimal import Decimal
from types import SimpleNamespace
from unittest import mock

from django.contrib.auth.models import User
from django.core.management import call_command
from django.test import TestCase, override_settings
from django.urls import reverse
from django.utils import timezone

from accounts.tests import set_auth_records
from exams.models import Exam, Question
from exams.tests import make_exam
from payments import services as payments
from portal.models import Notification, SiteSettings

from . import actions, agent, tools
from .models import AIAction, ControlEvent, ControlSettings, Conversation, ScheduledTask
from .templatetags.control_tags import markdown_lite


# ---- a stand-in for anthropic.Anthropic() ------------------------------------------
def text(t):
    return SimpleNamespace(type="text", text=t)


def thinking(t="Let me check."):
    return SimpleNamespace(type="thinking", thinking=t, signature="sig-123")


def tool_use(name, params, id_="tu_1"):
    return SimpleNamespace(type="tool_use", id=id_, name=name, input=params)


def response(*blocks, stop=None):
    if stop is None:
        stop = "tool_use" if any(b.type == "tool_use" for b in blocks) else "end_turn"
    return SimpleNamespace(stop_reason=stop, content=list(blocks))


class FakeClient:
    def __init__(self, *responses):
        self.responses = list(responses)
        self.requests = []
        self.messages = SimpleNamespace(create=self.create)

    def create(self, **kwargs):
        # Copy the messages: the agent keeps appending to the same list.
        self.requests.append({**kwargs, "messages": [dict(m) for m in kwargs["messages"]]})
        return self.responses.pop(0)


@override_settings(CONTROL_AI_RUN_IN_BACKGROUND=False)
class ControlTestCase(TestCase):
    def setUp(self):
        self.boss = User.objects.create_superuser("boss", "boss@example.com", "pw", first_name="Rajdip")
        self.client.force_login(self.boss)
        set_auth_records(self.client, self.boss, "password")
        self.student = User.objects.create_user("stu", "s@example.com", "pw")

    def chat(self, message, *responses):
        """Send a new instruction through the page, with Claude's replies queued."""
        fake = FakeClient(*responses)
        with mock.patch("control.agent.make_client", return_value=fake):
            self.client.post(reverse("control:new_conversation"), {"message": message})
        conv = Conversation.objects.latest("id")
        return conv, fake

    def set_mode(self, mode):
        control = ControlSettings.get()
        control.mode = mode
        control.save()


class AccessTests(ControlTestCase):
    def test_only_superusers(self):
        self.assertEqual(self.client.get(reverse("control:index")).status_code, 200)
        teacher = User.objects.create_user("teacher", "t@example.com", "pw", is_staff=True)
        self.client.force_login(teacher)
        set_auth_records(self.client, teacher, "password")
        self.assertEqual(self.client.get(reverse("control:index")).status_code, 403)
        self.client.force_login(self.student)
        self.assertEqual(self.client.get(reverse("control:index")).status_code, 403)
        self.client.logout()
        self.assertEqual(self.client.get(reverse("control:index")).status_code, 302)

    def test_staff_2fa_rule_also_guards_the_control_centre(self):
        site = SiteSettings.get()
        site.require_staff_2fa = True
        site.save()
        response = self.client.get(reverse("control:index"))
        self.assertTrue(response["Location"].startswith(reverse("mfa_activate_totp")))

    def test_ai_never_gets_tools_for_forbidden_things(self):
        names = set(tools.TOOLS_BY_NAME)
        for forbidden in ("delete", "password", "admin", "staff", "sql", "shell"):
            self.assertFalse(any(forbidden in n for n in names), forbidden)


class ToolTests(ControlTestCase):
    def test_overview_and_reports(self):
        payments.add_money(self.student, "30")
        exam, _ = make_exam(fee=Decimal("10"))
        self.client.force_login(self.student)
        self.client.post(reverse("start_exam", args=[exam.pk]))
        overview = tools.site_overview({"days": 1})
        self.assertEqual(overview["students_total"], 1)  # the super admin is not a student
        self.assertEqual(overview["students_registered_in_period"], 1)
        self.assertEqual(overview["fee_income_in_period"], "10.00")
        self.assertEqual(tools.revenue_report({"days": 30})["net"], "10.00")
        poor = tools.students_without_enough_balance({"below": 25})
        self.assertEqual([s["username"] for s in poor["students"]], ["stu"])
        self.assertEqual(tools.list_students({})["total_matching"], 1)

    def test_risk_is_decided_in_code(self):
        exam, _ = make_exam()
        self.assertEqual(tools.create_exam_prepare({"title": "X", "subject": "Physics",
                                                    "duration_minutes": 30}).risk, "low")
        self.assertEqual(tools.update_exam_prepare({"exam_id": exam.pk, "changes": {"duration_minutes": 20}}).risk,
                         "medium")
        self.assertEqual(tools.update_exam_prepare({"exam_id": exam.pk, "changes": {"fee": 5}}).risk, "high")
        self.assertEqual(tools.wallet_transaction_prepare(
            {"username": "stu", "kind": "add_money", "amount": 10, "note": "cash"}).risk, "high")
        self.assertEqual(tools.set_maintenance_mode_prepare({"on": True}).risk, "high")
        self.assertEqual(tools.set_exam_active_prepare({"exam_id": exam.pk, "active": True}).risk, "medium")
        Question.objects.filter(exam=exam).update(origin=Question.Origin.AI)
        self.assertEqual(tools.set_exam_active_prepare({"exam_id": exam.pk, "active": True}).risk, "high")

    def test_validation(self):
        empty = Exam.objects.create(title="Empty", subject=make_exam()[0].subject, duration=10)
        with self.assertRaisesMessage(tools.ToolError, "no approved questions"):
            tools.set_exam_active_prepare({"exam_id": empty.pk, "active": True})
        with self.assertRaisesMessage(tools.ToolError, "staff account"):
            tools.set_students_active_prepare({"usernames": ["boss"], "active": False, "reason": "x"})
        with self.assertRaisesMessage(tools.ToolError, "no board"):
            tools.create_exam_prepare({"title": "X", "subject": "P", "duration_minutes": 5, "board": "ICSE"})
        with self.assertRaisesMessage(tools.ToolError, "later than"):
            tools.create_exam_prepare({"title": "X", "subject": "P", "duration_minutes": 5,
                                       "available_from": "2026-12-06T10:00", "available_until": "2026-12-06T09:00"})


class AgentLoopTests(ControlTestCase):
    def test_question_answered_with_a_read_tool(self):
        conv, fake = self.chat(
            "How many students registered today?",
            response(thinking(), text("Checking."), tool_use("site_overview", {"days": 1})),
            response(text("**1** student registered today.")),
        )
        conv.refresh_from_db()
        self.assertFalse(conv.is_busy)
        self.assertEqual(conv.error, "")
        # The tool result went back to Claude, and the thinking block was kept unchanged.
        tool_result = fake.requests[1]["messages"][2]["content"][0]
        self.assertEqual(tool_result["type"], "tool_result")
        self.assertIn('"students_registered_in_period": 1', tool_result["content"])
        self.assertEqual(conv.messages[1]["content"][0],
                         {"type": "thinking", "thinking": "Let me check.", "signature": "sig-123"})
        self.assertNotIn("thinking", fake.requests[0])  # not sent: the model decides
        self.assertEqual(fake.requests[0]["model"], "claude-opus-5-5")
        page = self.client.get(reverse("control:conversation", args=[conv.pk]))
        self.assertContains(page, "<strong>1</strong> student registered today.", html=False)
        self.assertNotContains(page, "Let me check.")

    def test_launch_exam_in_autonomous_mode(self):
        params = {"title": "Class 11 Physics – Motion", "subject": "Physics", "board": "CBSE", "class_level": 11,
                  "duration_minutes": 30, "fee": 10, "available_from": "2026-12-06T09:00"}
        conv, _ = self.chat(
            "Launch Class 11 Physics exam from tomorrow, fee ₹10, 30 min",
            response(tool_use("create_exam", params)),
            response(text("Created; it is hidden until it has questions.")),
        )
        exam = Exam.objects.get(title="Class 11 Physics – Motion")
        self.assertFalse(exam.is_active)
        self.assertEqual((exam.board.name, exam.class_level, exam.fee, exam.duration), ("CBSE", 11, Decimal("10"), 30))
        action = AIAction.objects.get()
        self.assertEqual((action.status, action.risk, action.requested_by), ("executed", "low", self.boss))
        # Undo removes it again.
        self.client.post(reverse("control:decide", args=[action.pk, "undo"]))
        self.assertFalse(Exam.objects.filter(pk=exam.pk).exists())
        action.refresh_from_db()
        self.assertEqual(action.status, "undone")

    def test_money_waits_for_approval_then_runs(self):
        conv, _ = self.chat(
            "Add ₹50 to stu's wallet, he paid cash",
            response(tool_use("wallet_transaction", {"username": "stu", "kind": "add_money", "amount": 50,
                                                     "note": "Cash at office"})),
            response(text("This is waiting for your approval.")),
        )
        action = AIAction.objects.get()
        self.assertEqual(action.status, "pending")
        self.assertEqual(payments.balance_of(self.student), Decimal("0"))
        self.assertContains(self.client.get(reverse("control:index")), "Waiting for your approval")
        fake = FakeClient(response(text("Done: ₹50 added.")))
        with mock.patch("control.agent.make_client", return_value=fake):
            self.client.post(reverse("control:decide", args=[action.pk, "approve"]))
        action.refresh_from_db()
        self.assertEqual((action.status, action.decided_by), ("executed", self.boss))
        self.assertEqual(payments.balance_of(self.student), Decimal("50.00"))
        # The assistant was told how it turned out.
        update = fake.requests[0]["messages"][-1]["content"][0]["text"]
        self.assertTrue(update.startswith("[Portal update]"))
        self.assertIn(f"#{action.pk}", update)
        # Undo takes the money back out.
        self.client.post(reverse("control:decide", args=[action.pk, "undo"]))
        self.assertEqual(payments.balance_of(self.student), Decimal("0.00"))

    def test_reject(self):
        self.chat("Maintenance now", response(tool_use("set_maintenance_mode", {"on": True})), response(text("Waiting.")))
        action = AIAction.objects.get()
        with mock.patch("control.agent.make_client", return_value=FakeClient(response(text("OK, rejected.")))):
            self.client.post(reverse("control:decide", args=[action.pk, "reject"]))
        action.refresh_from_db()
        self.assertEqual(action.status, "rejected")
        self.assertFalse(SiteSettings.get().maintenance_mode)

    def test_assisted_mode_waits_for_everything(self):
        self.set_mode(ControlSettings.Mode.ASSISTED)
        self.chat("Publish a notice", response(tool_use("publish_notice", {"title": "Holiday", "body": "Closed"})),
                  response(text("Waiting.")))
        self.assertEqual(AIAction.objects.get().status, "pending")

    def test_manual_mode_and_revoked_access_change_nothing(self):
        for setup in ("manual", "revoked"):
            AIAction.objects.all().delete()
            control = ControlSettings.get()
            control.mode = "manual" if setup == "manual" else "autonomous"
            control.ai_access_revoked = setup == "revoked"
            control.save()
            conv, fake = self.chat("Publish a notice",
                                   response(tool_use("publish_notice", {"title": "Holiday", "body": "Closed"})),
                                   response(text("I can't; here is how.")))
            self.assertFalse(AIAction.objects.exists())
            self.assertTrue(fake.requests[1]["messages"][-1]["content"][0]["is_error"])

    def test_revoking_cancels_waiting_changes(self):
        self.chat("Maintenance now", response(tool_use("set_maintenance_mode", {"on": True})), response(text("Waiting.")))
        action = AIAction.objects.get()
        self.client.post(reverse("control:settings"), {"change": "revoke"})
        action.refresh_from_db()
        self.assertEqual(action.status, "cancelled")
        with self.assertRaises(actions.ActionError):
            actions.approve(action.pk, self.boss)
        self.assertTrue(ControlEvent.objects.filter(description__startswith="Revoked").exists())

    def test_pause_stops_the_assistant(self):
        self.client.post(reverse("control:settings"), {"change": "pause"})
        self.client.post(reverse("control:new_conversation"), {"message": "hello"})
        self.assertFalse(Conversation.objects.exists())

    def test_api_errors_are_shown_plainly(self):
        class Broken:
            messages = SimpleNamespace(create=mock.Mock(side_effect=RuntimeError("boom")))
        with mock.patch("control.agent.make_client", return_value=Broken()):
            self.client.post(reverse("control:new_conversation"), {"message": "hello"})
        conv = Conversation.objects.get()
        self.assertFalse(conv.is_busy)
        self.assertIn("Something went wrong", conv.error)

    def test_interrupted_turn_is_repaired(self):
        conv = Conversation.objects.create(user=self.boss, messages=[
            {"role": "user", "content": [{"type": "text", "text": "hi"}]},
            {"role": "assistant", "content": [{"type": "tool_use", "id": "tu_9", "name": "site_overview", "input": {}}]},
        ])
        fake = FakeClient(response(text("Hello again.")))
        agent.run_turn(conv.pk, "Are you there?", client=fake)
        sent = fake.requests[0]["messages"]
        self.assertEqual(sent[2]["content"][0]["tool_use_id"], "tu_9")
        self.assertEqual(sent[2]["content"][-1], {"type": "text", "text": "Are you there?"})


class EmergencyControlTests(ControlTestCase):
    def test_buttons(self):
        self.client.post(reverse("control:settings"), {"change": "maintenance_on"})
        self.assertTrue(SiteSettings.get().maintenance_mode)
        self.client.post(reverse("control:settings"), {"change": "mode", "mode": "assisted"})
        self.assertEqual(ControlSettings.get().mode, "assisted")
        self.client.post(reverse("control:settings"), {"change": "mode", "mode": "nonsense"})
        self.assertEqual(ControlSettings.get().mode, "assisted")
        self.assertEqual(ControlEvent.objects.count(), 2)
        self.assertEqual(self.client.get(reverse("control:settings")).status_code, 405)


class ScheduledTaskTests(ControlTestCase):
    def test_daily_report_is_scheduled_and_run_once(self):
        self.chat("Every day at 10 pm make today's exam report",
                  response(tool_use("schedule_task", {"instruction": "Write today's exam report", "time": "22:00"})),
                  response(text("Scheduled.")))
        task = ScheduledTask.objects.get()
        self.assertEqual(task.run_at, dtime(22, 0))
        self.assertTrue(task.created_by_ai)
        # Pretend it is past 22:00 today and the task last ran yesterday.
        now = timezone.localtime().replace(hour=22, minute=5)
        task.last_run_at = now - timedelta(days=1)
        task.save()
        fake = FakeClient(response(tool_use("exam_results_report", {"days": 1})),
                          response(text("No exams were finished today.")))
        with mock.patch("control.agent.make_client", return_value=fake), \
                mock.patch("django.utils.timezone.now", return_value=now):
            call_command("run_scheduled_tasks", stdout=open("/dev/null", "w"))
            call_command("run_scheduled_tasks", stdout=open("/dev/null", "w"))
        run = Conversation.objects.get(source="scheduled")
        self.assertEqual(run.scheduled_task, task)
        self.assertIn("Write today's exam report", fake.requests[0]["messages"][0]["content"][0]["text"])
        self.assertEqual(len(fake.requests), 2)  # ran once, not twice
        note = Notification.objects.get(user=self.boss)
        self.assertEqual(note.link, reverse("control:conversation", args=[run.pk]))
        self.assertFalse(Notification.objects.filter(user=self.student).exists())


class MarkdownTests(TestCase):
    def test_escapes_html_and_formats(self):
        html = markdown_lite("**Bold** <script>x</script>\n\n- one\n- two\n\n| a | b |\n|---|---|\n| 1 | 2 |")
        self.assertIn("<strong>Bold</strong>", html)
        self.assertIn("&lt;script&gt;", html)
        self.assertIn("<ul class='mb-2'><li>one</li><li>two</li></ul>", html)
        self.assertIn("<td>1</td>", html)
