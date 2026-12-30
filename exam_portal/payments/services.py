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


# ---- UPI payment requests ------------------------------------------------------
MIN_TOPUP = Decimal("1")
MAX_TOPUP = Decimal("100000")
MAX_PENDING_REQUESTS = 5


def _payment_reviewers():
    from django.contrib.auth import get_user_model
    from django.db.models import Q

    User = get_user_model()
    return User.objects.filter(is_active=True).filter(
        Q(is_superuser=True)
        | Q(is_staff=True, user_permissions__codename="change_topuprequest")
        | Q(is_staff=True, groups__permissions__codename="change_topuprequest")
    ).distinct()


def submit_topup(user, amount, reference, upi_account=None, screenshot=None):
    """A student reports a UPI payment. Admins are notified to check it."""
    from django.urls import reverse

    from portal.models import notify

    from .models import TopUpRequest

    amount = Decimal(amount).quantize(Decimal("0.01"))
    if amount < MIN_TOPUP or amount > MAX_TOPUP:
        raise PaymentError(f"Enter an amount between ₹{MIN_TOPUP} and ₹{MAX_TOPUP}.")
    reference = "".join(str(reference).split()).upper()
    if not (6 <= len(reference) <= 40) or not reference.isalnum():
        raise PaymentError("Enter the UPI transaction ID (UTR) exactly as it is on your receipt.")
    if TopUpRequest.objects.filter(reference=reference).exclude(status=TopUpRequest.Status.REJECTED).exists():
        raise PaymentError("This UPI transaction ID has already been submitted.")
    if TopUpRequest.objects.filter(user=user, status=TopUpRequest.Status.PENDING).count() >= MAX_PENDING_REQUESTS:
        raise PaymentError("You already have several payments waiting to be checked. Please wait for them first.")
    req = TopUpRequest.objects.create(user=user, amount=amount, reference=reference, upi_account=upi_account,
                                      screenshot=screenshot or "")
    notify(_payment_reviewers(), f"UPI payment to check: ₹{amount} from {user.get_username()}",
           f"UTR {reference}", link=reverse("admin:payments_topuprequest_change", args=[req.pk]))
    return req


def approve_topup(request_id, by, amount=None, note=""):
    """Credit the wallet for a pending request. Safe against double clicks: it runs once."""
    from django.utils import timezone

    from portal.models import notify

    from .models import TopUpRequest

    with transaction.atomic():
        req = TopUpRequest.objects.select_for_update().select_related("user").get(pk=request_id)
        if req.status != TopUpRequest.Status.PENDING:
            raise PaymentError(f"This request is already {req.get_status_display().lower()}.")
        if amount is not None:
            amount = Decimal(amount).quantize(Decimal("0.01"))
            if amount <= 0:
                raise PaymentError("The amount must be more than zero.")
            req.amount = amount
        txn = add_money(req.user, req.amount, note=f"UPI payment, UTR {req.reference}", by=by)
        req.status, req.transaction = TopUpRequest.Status.APPROVED, txn
        req.reviewed_by, req.reviewed_at, req.admin_note = by, timezone.now(), note[:300]
        req.save()
    notify([req.user], f"₹{req.amount} added to your wallet",
           f"Your UPI payment (UTR {req.reference}) was received. New balance: ₹{txn.balance_after}.",
           link="/wallet/")
    return req


def reject_topup(request_id, by, note=""):
    from django.utils import timezone

    from portal.models import notify

    from .models import TopUpRequest

    with transaction.atomic():
        req = TopUpRequest.objects.select_for_update().select_related("user").get(pk=request_id)
        if req.status != TopUpRequest.Status.PENDING:
            raise PaymentError(f"This request is already {req.get_status_display().lower()}.")
        req.status = TopUpRequest.Status.REJECTED
        req.reviewed_by, req.reviewed_at, req.admin_note = by, timezone.now(), note[:300]
        req.save()
    notify([req.user], "UPI payment not confirmed",
           f"We could not confirm your payment of ₹{req.amount} (UTR {req.reference})."
           + (f" {req.admin_note}" if req.admin_note else " Please check the transaction ID or contact us."),
           link="/wallet/")
    return req
