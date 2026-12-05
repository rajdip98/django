from django.conf import settings
from django.contrib.auth.decorators import login_required
from django.shortcuts import render

from .models import Wallet


@login_required
def wallet(request):
    wallet_obj, _ = Wallet.objects.get_or_create(user=request.user)
    return render(request, "payments/wallet.html", {
        "wallet": wallet_obj,
        "transactions": wallet_obj.transactions.select_related("exam")[:50],
        "topup_instructions": settings.WALLET_TOPUP_INSTRUCTIONS,
    })
