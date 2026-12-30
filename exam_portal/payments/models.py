import uuid
from decimal import Decimal
from urllib.parse import quote, urlencode

from django.conf import settings
from django.core.exceptions import ValidationError
from django.core.validators import FileExtensionValidator, RegexValidator
from django.db import models


class Wallet(models.Model):
    """A student's prepaid balance, used to pay exam fees."""

    user = models.OneToOneField(settings.AUTH_USER_MODEL, on_delete=models.CASCADE, related_name="wallet")
    balance = models.DecimalField(max_digits=10, decimal_places=2, default=Decimal("0"))
    updated_at = models.DateTimeField(auto_now=True)

    def __str__(self):
        return f"{self.user} – ₹{self.balance}"


class WalletTransaction(models.Model):
    """
    One change to a wallet. The ledger is never edited: a mistake is put right
    with a new transaction (a refund or an adjustment).
    """

    class Kind(models.TextChoices):
        CREDIT = "credit", "Money added"
        FEE = "fee", "Exam fee"
        REFUND = "refund", "Refund"
        ADJUSTMENT = "adjustment", "Correction"

    wallet = models.ForeignKey(Wallet, on_delete=models.CASCADE, related_name="transactions")
    kind = models.CharField(max_length=20, choices=Kind.choices)
    amount = models.DecimalField(
        max_digits=10, decimal_places=2, help_text="Positive adds to the balance, negative takes away.",
    )
    balance_after = models.DecimalField(max_digits=10, decimal_places=2)
    exam = models.ForeignKey("exams.Exam", on_delete=models.SET_NULL, null=True, blank=True, related_name="+")
    attempt = models.ForeignKey(
        "results.Attempt", on_delete=models.SET_NULL, null=True, blank=True, related_name="fee_payments",
    )
    note = models.CharField(max_length=300, blank=True)
    created_by = models.ForeignKey(
        settings.AUTH_USER_MODEL, on_delete=models.SET_NULL, null=True, blank=True, related_name="+",
    )
    created_by_ai = models.BooleanField(default=False)
    created_at = models.DateTimeField(auto_now_add=True, db_index=True)

    class Meta:
        ordering = ["-created_at", "-id"]

    def __str__(self):
        return f"{self.get_kind_display()} ₹{self.amount} ({self.wallet.user})"


def _qr_path(instance, filename):
    ext = filename.rsplit(".", 1)[-1].lower() if "." in filename else "png"
    return f"upi/qr/{uuid.uuid4().hex}.{ext}"


def _proof_path(instance, filename):
    ext = filename.rsplit(".", 1)[-1].lower() if "." in filename else "jpg"
    return f"upi/proofs/{uuid.uuid4().hex}.{ext}"


IMAGE_EXTENSIONS = ["png", "jpg", "jpeg", "webp"]
MAX_IMAGE_BYTES = 5 * 1024 * 1024


def validate_image_size(file):
    if file and file.size > MAX_IMAGE_BYTES:
        raise ValidationError("The image must be 5 MB or smaller.")


upi_id_validator = RegexValidator(
    r"^[A-Za-z0-9.\-_]{2,256}@[A-Za-z][A-Za-z0-9.\-]{1,63}$",
    "Enter a UPI ID like yourname@okaxis or 9876543210@ybl.",
)


class UPIAccount(models.Model):
    """A UPI ID and its QR code, shown to students on the wallet page so they can pay in money."""

    label = models.CharField(max_length=100, help_text="For you, e.g. 'Main account (SBI)'. Not shown to students.")
    payee_name = models.CharField(max_length=100, help_text="The name students see, as the UPI app shows it.")
    upi_id = models.CharField("UPI ID", max_length=320, validators=[upi_id_validator])
    qr_code = models.ImageField(
        "QR code image", upload_to=_qr_path, blank=True,
        validators=[FileExtensionValidator(IMAGE_EXTENSIONS), validate_image_size],
        help_text="PNG, JPG or WebP, up to 5 MB. Download it from your UPI or bank app.",
    )
    instructions = models.TextField(
        blank=True, help_text="Optional text under the QR code, e.g. 'Write your username in the payment note.'",
    )
    is_active = models.BooleanField("Show to students", default=True)
    order = models.PositiveIntegerField(default=0)
    created_at = models.DateTimeField(auto_now_add=True)
    updated_at = models.DateTimeField(auto_now=True)

    class Meta:
        ordering = ["order", "id"]
        verbose_name = "UPI payment account"

    def __str__(self):
        return f"{self.label} ({self.upi_id})"

    def pay_link(self, amount=None):
        """A upi://pay link: on a phone it opens the student's UPI app with the details filled in."""
        params = {"pa": self.upi_id, "pn": self.payee_name, "cu": "INR"}
        if amount:
            params["am"] = f"{Decimal(amount):.2f}"
        return "upi://pay?" + urlencode(params, quote_via=quote)


class TopUpRequest(models.Model):
    """A student says they paid by UPI; an admin checks the payment and approves it, which credits the wallet."""

    class Status(models.TextChoices):
        PENDING = "pending", "Waiting for check"
        APPROVED = "approved", "Approved"
        REJECTED = "rejected", "Rejected"

    user = models.ForeignKey(settings.AUTH_USER_MODEL, on_delete=models.CASCADE, related_name="topup_requests")
    upi_account = models.ForeignKey(UPIAccount, on_delete=models.SET_NULL, null=True, blank=True,
                                    related_name="requests", verbose_name="paid to")
    amount = models.DecimalField(max_digits=10, decimal_places=2)
    reference = models.CharField(
        "UPI transaction ID (UTR)", max_length=40,
        help_text="The 12-digit UPI reference number from the payment receipt.",
    )
    screenshot = models.ImageField(
        "payment screenshot", upload_to=_proof_path, blank=True,
        validators=[FileExtensionValidator(IMAGE_EXTENSIONS), validate_image_size],
    )
    status = models.CharField(max_length=20, choices=Status.choices, default=Status.PENDING, db_index=True)
    admin_note = models.CharField("note to the student", max_length=300, blank=True)
    reviewed_by = models.ForeignKey(settings.AUTH_USER_MODEL, on_delete=models.SET_NULL, null=True, blank=True,
                                    related_name="+")
    reviewed_at = models.DateTimeField(null=True, blank=True)
    transaction = models.OneToOneField(WalletTransaction, on_delete=models.SET_NULL, null=True, blank=True,
                                       related_name="topup_request")
    created_at = models.DateTimeField(auto_now_add=True, db_index=True)

    class Meta:
        ordering = ["-created_at", "-id"]
        verbose_name = "UPI payment request"
        constraints = [
            models.UniqueConstraint(
                fields=["reference"], condition=~models.Q(status="rejected"), name="one_live_request_per_utr",
                violation_error_message="This UPI transaction ID has already been submitted.",
            ),
        ]

    def __str__(self):
        return f"₹{self.amount} from {self.user} ({self.get_status_display()})"
