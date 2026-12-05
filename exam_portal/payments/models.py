from decimal import Decimal

from django.conf import settings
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
