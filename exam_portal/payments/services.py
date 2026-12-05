"""Every change to a wallet goes through these functions (row lock + ledger entry)."""
from decimal import Decimal

from django.db import transaction
from django.db.models import Sum

from .models import Wallet, WalletTransaction


class PaymentError(Exception):
    pass


class InsufficientBalance(PaymentError):
    def __init__(self, needed, balance):
        self.needed, self.balance = needed, balance
        super().__init__(f"Needs ₹{needed}, the wallet has ₹{balance}.")


def balance_of(user):
    wallet = Wallet.objects.filter(user=user).first()
    return wallet.balance if wallet else Decimal("0")


def _locked_wallet(user):
    Wallet.objects.get_or_create(user=user)
    return Wallet.objects.select_for_update().get(user=user)


def _apply(user, kind, amount, *, exam=None, attempt=None, note="", by=None, ai=False, allow_negative=False):
    amount = Decimal(amount).quantize(Decimal("0.01"))
    if amount == 0:
        raise PaymentError("The amount cannot be zero.")
    with transaction.atomic():
        wallet = _locked_wallet(user)
        new_balance = wallet.balance + amount
        if new_balance < 0 and not allow_negative:
            raise InsufficientBalance(-amount, wallet.balance)
        wallet.balance = new_balance
        wallet.save(update_fields=["balance", "updated_at"])
        return WalletTransaction.objects.create(
            wallet=wallet, kind=kind, amount=amount, balance_after=new_balance, exam=exam, attempt=attempt,
            note=note[:300], created_by=by, created_by_ai=ai,
        )


def add_money(user, amount, note="", by=None, ai=False):
    if Decimal(amount) <= 0:
        raise PaymentError("Enter an amount greater than zero.")
    return _apply(user, WalletTransaction.Kind.CREDIT, amount, note=note, by=by, ai=ai)


def refund(user, amount, note="", exam=None, by=None, ai=False):
    if Decimal(amount) <= 0:
        raise PaymentError("Enter an amount greater than zero.")
    return _apply(user, WalletTransaction.Kind.REFUND, amount, exam=exam, note=note, by=by, ai=ai)


def adjust(user, amount, note="", by=None, ai=False):
    """A correction: positive or negative. The balance may not go below zero."""
    return _apply(user, WalletTransaction.Kind.ADJUSTMENT, amount, note=note, by=by, ai=ai)


def pay_exam_fee(user, exam, attempt=None):
    """Take the exam's fee from the wallet. Call inside the transaction that creates the attempt."""
    return _apply(user, WalletTransaction.Kind.FEE, -exam.fee, exam=exam, attempt=attempt,
                  note=f"Fee for {exam.title}"[:300])


def fee_income(since=None, until=None):
    """Fees taken minus refunds given, for the revenue report."""
    qs = WalletTransaction.objects.filter(kind__in=[WalletTransaction.Kind.FEE, WalletTransaction.Kind.REFUND])
    if since:
        qs = qs.filter(created_at__gte=since)
    if until:
        qs = qs.filter(created_at__lt=until)
    fees = -(qs.filter(kind=WalletTransaction.Kind.FEE).aggregate(s=Sum("amount"))["s"] or Decimal("0"))
    refunds = qs.filter(kind=WalletTransaction.Kind.REFUND).aggregate(s=Sum("amount"))["s"] or Decimal("0")
    cents = Decimal("0.01")
    fees, refunds = Decimal(fees).quantize(cents), Decimal(refunds).quantize(cents)
    return {"fees": fees, "refunds": refunds, "net": fees - refunds}
