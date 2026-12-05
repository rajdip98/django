from django.conf import settings
from django.contrib import messages
from django.contrib.auth.decorators import login_required
from django.http import FileResponse, Http404
from django.shortcuts import get_object_or_404, redirect, render
from django.views.decorators.cache import cache_control
from django.views.decorators.http import require_GET

from portal.models import SiteSettings

from . import services
from .forms import TopUpForm
from .models import TopUpRequest, UPIAccount, Wallet


@login_required
def wallet(request):
    wallet_obj, _ = Wallet.objects.get_or_create(user=request.user)
    accounts = UPIAccount.objects.filter(is_active=True)
    form = TopUpForm(request.POST or None, request.FILES or None, accounts=accounts)
    if request.method == "POST":
        if not accounts.exists():
            messages.error(request, "UPI payments are not set up yet. Please contact us.")
            return redirect("wallet")
        if form.is_valid():
            account = form.cleaned_data.get("upi_account") or accounts.first()
            try:
                services.submit_topup(request.user, form.cleaned_data["amount"], form.cleaned_data["reference"],
                                      upi_account=account, screenshot=form.cleaned_data.get("screenshot"))
            except services.PaymentError as exc:
                form.add_error(None, str(exc))
            else:
                messages.success(request, "Thank you! We will check your payment and add the money to your "
                                          "wallet, usually within a few hours. You will get a notification.")
                return redirect("wallet")
    return render(request, "payments/wallet.html", {
        "wallet": wallet_obj,
        "transactions": wallet_obj.transactions.select_related("exam")[:50],
        "requests": request.user.topup_requests.select_related("upi_account")[:20],
        "accounts": accounts,
        "form": form,
        "topup_instructions": settings.WALLET_TOPUP_INSTRUCTIONS,
        "site": SiteSettings.get(request),
    })


def _image_response(field):
    if not field:
        raise Http404
    try:
        return FileResponse(field.open("rb"))
    except FileNotFoundError:
        raise Http404


@login_required
@require_GET
@cache_control(private=True, max_age=3600)
def upi_qr(request, pk):
    account = get_object_or_404(UPIAccount, pk=pk)
    if not account.is_active and not request.user.is_staff:
        raise Http404
    return _image_response(account.qr_code)


@login_required
@require_GET
@cache_control(private=True, no_store=True)
def topup_screenshot(request, pk):
    req = get_object_or_404(TopUpRequest, pk=pk)
    if req.user_id != request.user.pk and not request.user.has_perm("payments.view_topuprequest"):
        raise Http404
    return _image_response(req.screenshot)
