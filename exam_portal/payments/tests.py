from decimal import Decimal

from django.contrib.auth.models import User
from django.test import TestCase
from django.urls import reverse

from exams.tests import make_exam
from results.models import Attempt

from . import services
from .models import WalletTransaction


class WalletServiceTests(TestCase):
    def setUp(self):
        self.user = User.objects.create_user("stu", "s@example.com", "pw")

    def test_ledger_and_balance_stay_in_step(self):
        services.add_money(self.user, "50", note="Cash")
        services.adjust(self.user, "-5.50", note="Correction")
        services.refund(self.user, "10")
        self.assertEqual(services.balance_of(self.user), Decimal("54.50"))
        self.assertEqual([t.balance_after for t in WalletTransaction.objects.order_by("id")],
                         [Decimal("50.00"), Decimal("44.50"), Decimal("54.50")])

    def test_balance_cannot_go_negative(self):
        services.add_money(self.user, "5")
        with self.assertRaises(services.InsufficientBalance):
            services.adjust(self.user, "-6")
        self.assertEqual(services.balance_of(self.user), Decimal("5.00"))

    def test_zero_or_negative_top_up_refused(self):
        for amount in ("0", "-1"):
            with self.assertRaises(services.PaymentError):
                services.add_money(self.user, amount)


class ExamFeeTests(TestCase):
    def setUp(self):
        self.user = User.objects.create_user("stu", "s@example.com", "pw")
        self.client.force_login(self.user)
        self.exam, _ = make_exam(fee=Decimal("10"), allow_retake=True)

    def test_not_enough_money_sends_student_to_wallet(self):
        services.add_money(self.user, "4")
        page = self.client.get(reverse("exam_detail", args=[self.exam.pk]))
        self.assertContains(page, "Pay ₹10 and start")
        self.assertContains(page, "Add money")
        response = self.client.post(reverse("start_exam", args=[self.exam.pk]))
        self.assertRedirects(response, reverse("wallet"))
        self.assertFalse(Attempt.objects.exists())
        self.assertEqual(services.balance_of(self.user), Decimal("4.00"))

    def test_fee_is_taken_once_per_attempt(self):
        services.add_money(self.user, "25")
        self.client.post(reverse("start_exam", args=[self.exam.pk]))
        self.client.post(reverse("start_exam", args=[self.exam.pk]))  # resumes, no second charge
        attempt = Attempt.objects.get()
        self.assertEqual(services.balance_of(self.user), Decimal("15.00"))
        fee = WalletTransaction.objects.get(kind=WalletTransaction.Kind.FEE)
        self.assertEqual((fee.amount, fee.attempt, fee.exam), (Decimal("-10.00"), attempt, self.exam))
        self.assertEqual(services.fee_income()["net"], Decimal("10.00"))

    def test_wallet_page(self):
        services.add_money(self.user, "25", note="Cash at office")
        page = self.client.get(reverse("wallet"))
        self.assertContains(page, "25.00")
        self.assertContains(page, "Cash at office")


class WalletAdminTests(TestCase):
    def setUp(self):
        self.admin = User.objects.create_superuser("boss", "b@example.com", "pw")
        self.client.force_login(self.admin)
        self.student = User.objects.create_user("stu", "s@example.com", "pw")
        from accounts.tests import set_auth_records
        set_auth_records(self.client, self.admin, "password")

    def _add(self, **data):
        return self.client.post(reverse("admin:payments_wallettransaction_add"),
                                {"user": self.student.pk, "note": "x", **data})

    def test_admin_adds_money(self):
        response = self._add(kind="credit", amount="30")
        self.assertEqual(response.status_code, 302)
        self.assertEqual(services.balance_of(self.student), Decimal("30.00"))
        self.assertEqual(WalletTransaction.objects.get().created_by, self.admin)

    def test_admin_cannot_take_more_than_the_balance(self):
        response = self._add(kind="adjustment", amount="-5")
        self.assertEqual(response.status_code, 200)
        self.assertEqual(services.balance_of(self.student), Decimal("0"))
        self.assertFalse(WalletTransaction.objects.exists())

    def test_ledger_entries_cannot_be_changed(self):
        txn = services.add_money(self.student, "5")
        page = self.client.post(reverse("admin:payments_wallettransaction_change", args=[txn.pk]),
                                {"amount": "500"})
        self.assertIn(page.status_code, (200, 302, 403))
        txn.refresh_from_db()
        self.assertEqual(txn.amount, Decimal("5.00"))
        self.assertEqual(self.client.post(reverse("admin:payments_wallettransaction_delete", args=[txn.pk]),
                                          {"post": "yes"}).status_code, 403)
