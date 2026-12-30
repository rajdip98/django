import io
import shutil
import tempfile
from decimal import Decimal

from django.contrib.auth.models import Group, User
from django.core.files.uploadedfile import SimpleUploadedFile
from django.test import TestCase, override_settings
from django.urls import reverse
from PIL import Image

from accounts.tests import set_auth_records
from portal.models import Notification

from . import services
from .models import TopUpRequest, UPIAccount


def png(name="qr.png", size=(60, 60)):
    buf = io.BytesIO()
    Image.new("RGB", size, "white").save(buf, "PNG")
    return SimpleUploadedFile(name, buf.getvalue(), content_type="image/png")


class MediaTestCase(TestCase):
    def setUp(self):
        self.media = tempfile.mkdtemp()
        self.override = override_settings(MEDIA_ROOT=self.media)
        self.override.enable()

    def tearDown(self):
        self.override.disable()
        shutil.rmtree(self.media, ignore_errors=True)


class UPIAdminTests(MediaTestCase):
    def setUp(self):
        super().setUp()
        self.boss = User.objects.create_superuser("boss", "boss@example.com", "pw")
        self.client.force_login(self.boss)
        set_auth_records(self.client, self.boss, "password")

    def test_admin_uploads_qr_code(self):
        response = self.client.post(reverse("admin:payments_upiaccount_add"), {
            "label": "Main", "payee_name": "Rajdip Exams", "upi_id": "rajdipexams@okaxis", "is_active": "on",
            "order": 0, "qr_code": png(), "instructions": "Write your username in the note.",
        })
        self.assertEqual(response.status_code, 302, getattr(response, "context", None) and response.context["adminform"].errors)
        account = UPIAccount.objects.get()
        self.assertTrue(account.qr_code.name.startswith("upi/qr/"))
        self.assertEqual(self.client.get(reverse("upi_qr", args=[account.pk]))["Content-Type"], "image/png")
        page = self.client.get(reverse("admin:payments_upiaccount_change", args=[account.pk]))
        self.assertContains(page, reverse("upi_qr", args=[account.pk]))
        self.assertContains(page, "upi://pay?pa=rajdipexams%40okaxis")

    def test_bad_upi_id_and_non_images_are_refused(self):
        response = self.client.post(reverse("admin:payments_upiaccount_add"), {
            "label": "Main", "payee_name": "X", "upi_id": "not a upi id", "order": 0,
            "qr_code": SimpleUploadedFile("qr.png", b"not an image", content_type="image/png"),
        })
        self.assertEqual(response.status_code, 200)
        self.assertContains(response, "Enter a UPI ID like")
        self.assertFalse(UPIAccount.objects.exists())

    def test_dashboard_and_review_flow(self):
        student = User.objects.create_user("stu", "s@example.com", "pw")
        account = UPIAccount.objects.create(label="Main", payee_name="X", upi_id="x@ybl")
        req = services.submit_topup(student, "100", "412345678901", upi_account=account)
        self.assertTrue(Notification.objects.filter(user=self.boss, title__contains="UPI payment").exists())
        home = self.client.get(reverse("admin:index"))
        self.assertContains(home, "1 UPI payment(s) to check")
        self.assertContains(home, "Fee income, 30 days")
        page = self.client.get(reverse("admin:payments_topuprequest_change", args=[req.pk]))
        self.assertContains(page, "Approve and add money")
        # Approve with the amount actually received.
        self.client.post(reverse("admin:payments_topuprequest_review", args=[req.pk, "approve"]),
                         {"amount": "90", "note": "Received ₹90"})
        req.refresh_from_db()
        self.assertEqual((req.status, req.amount, req.reviewed_by), ("approved", Decimal("90.00"), self.boss))
        self.assertEqual(services.balance_of(student), Decimal("90.00"))
        self.assertEqual(req.transaction.amount, Decimal("90.00"))
        self.assertTrue(Notification.objects.filter(user=student, title__contains="added to your wallet").exists())
        # A second approval (double click) does nothing.
        self.client.post(reverse("admin:payments_topuprequest_review", args=[req.pk, "approve"]), {"amount": "90"})
        self.assertEqual(services.balance_of(student), Decimal("90.00"))

    def test_bulk_reject_and_csv(self):
        student = User.objects.create_user("stu", "s@example.com", "pw")
        req = services.submit_topup(student, "50", "AB12CD34EF")
        self.client.post(reverse("admin:payments_topuprequest_changelist"),
                         {"action": "reject_selected", "_selected_action": [req.pk]})
        req.refresh_from_db()
        self.assertEqual(req.status, "rejected")
        self.assertEqual(services.balance_of(student), Decimal("0"))
        csv = self.client.post(reverse("admin:payments_topuprequest_changelist"),
                               {"action": "export_upi_payments", "_selected_action": [req.pk]})
        self.assertEqual(csv["Content-Type"], "text/csv; charset=utf-8")
        self.assertIn("AB12CD34EF", csv.content.decode("utf-8-sig"))

    def test_payment_checker_group_can_review_but_examiner_cannot(self):
        student = User.objects.create_user("stu", "s@example.com", "pw")
        req = services.submit_topup(student, "50", "AB12CD34EF")
        checker = User.objects.create_user("cashier", "c@example.com", "pw", is_staff=True)
        checker.groups.add(Group.objects.get(name="Payment checkers"))
        examiner = User.objects.create_user("teacher", "t@example.com", "pw", is_staff=True)
        examiner.groups.add(Group.objects.get(name="Examiners"))
        self.client.force_login(examiner)
        set_auth_records(self.client, examiner, "password")
        self.assertEqual(self.client.get(reverse("admin:payments_topuprequest_changelist")).status_code, 403)
        self.client.post(reverse("admin:payments_topuprequest_review", args=[req.pk, "approve"]), {"amount": "50"})
        self.assertEqual(services.balance_of(student), Decimal("0"))
        self.client.force_login(checker)
        set_auth_records(self.client, checker, "password")
        self.client.post(reverse("admin:payments_topuprequest_review", args=[req.pk, "approve"]), {"amount": "50"})
        self.assertEqual(services.balance_of(student), Decimal("50.00"))


class StudentUPITests(MediaTestCase):
    def setUp(self):
        super().setUp()
        self.student = User.objects.create_user("stu", "s@example.com", "pw")
        self.client.force_login(self.student)
        self.account = UPIAccount.objects.create(label="Main", payee_name="Rajdip Exams", upi_id="rajdip@okaxis",
                                                 qr_code=png())

    def test_wallet_shows_qr_and_accepts_a_payment(self):
        page = self.client.get(reverse("wallet"))
        self.assertContains(page, reverse("upi_qr", args=[self.account.pk]))
        self.assertContains(page, "rajdip@okaxis")
        self.assertContains(page, "upi://pay?pa=rajdip%40okaxis")
        response = self.client.post(reverse("wallet"), {
            "amount": "150", "reference": " 4123 4567 8901 ", "screenshot": png("proof.png"),
        })
        self.assertRedirects(response, reverse("wallet"))
        req = TopUpRequest.objects.get()
        self.assertEqual((req.amount, req.reference, req.upi_account, req.status),
                         (Decimal("150.00"), "412345678901", self.account, "pending"))
        self.assertEqual(services.balance_of(self.student), Decimal("0"))  # not until an admin checks it
        self.assertContains(self.client.get(reverse("wallet")), "Waiting for check")

    def test_same_utr_cannot_be_used_twice(self):
        self.client.post(reverse("wallet"), {"amount": "10", "reference": "412345678901"})
        other = User.objects.create_user("other", "o@example.com", "pw")
        self.client.force_login(other)
        response = self.client.post(reverse("wallet"), {"amount": "10", "reference": "412345678901"})
        self.assertContains(response, "already been submitted")
        self.assertEqual(TopUpRequest.objects.count(), 1)

    def test_validation(self):
        for data in ({"amount": "0", "reference": "412345678901"}, {"amount": "10", "reference": "12"},
                     {"amount": "10", "reference": "<script>"}):
            self.client.post(reverse("wallet"), data)
        self.assertFalse(TopUpRequest.objects.exists())
        with self.assertRaises(services.PaymentError):
            for i in range(services.MAX_PENDING_REQUESTS + 1):
                services.submit_topup(self.student, "10", f"REF{i:09d}")

    def test_screenshots_are_private(self):
        req = services.submit_topup(self.student, "10", "412345678901", screenshot=png("proof.png"))
        self.assertEqual(self.client.get(reverse("topup_screenshot", args=[req.pk])).status_code, 200)
        other = User.objects.create_user("other", "o@example.com", "pw")
        self.client.force_login(other)
        self.assertEqual(self.client.get(reverse("topup_screenshot", args=[req.pk])).status_code, 404)
        self.client.logout()
        self.assertEqual(self.client.get(reverse("upi_qr", args=[self.account.pk])).status_code, 302)

    def test_hidden_account_is_not_shown(self):
        self.account.is_active = False
        self.account.save()
        self.assertNotContains(self.client.get(reverse("wallet")), "rajdip@okaxis")
        self.assertEqual(self.client.get(reverse("upi_qr", args=[self.account.pk])).status_code, 404)
