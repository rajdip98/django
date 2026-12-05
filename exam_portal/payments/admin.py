from django import forms
from django.contrib import admin
from django.contrib.auth import get_user_model

from . import services
from .models import Wallet, WalletTransaction


@admin.register(Wallet)
class WalletAdmin(admin.ModelAdmin):
    list_display = ("user", "balance", "updated_at")
    search_fields = ("user__username", "user__email", "user__first_name", "user__last_name")
    readonly_fields = ("user", "balance", "updated_at")

    def has_add_permission(self, request):
        return False

    def has_delete_permission(self, request, obj=None):
        return False


class WalletTransactionForm(forms.ModelForm):
    user = forms.ModelChoiceField(queryset=get_user_model().objects.order_by("username"),
                                  help_text="The student whose wallet changes.")
    kind = forms.ChoiceField(choices=[
        (WalletTransaction.Kind.CREDIT, "Money added (cash or bank payment received)"),
        (WalletTransaction.Kind.REFUND, "Refund"),
        (WalletTransaction.Kind.ADJUSTMENT, "Correction (may be negative)"),
    ])

    class Meta:
        model = WalletTransaction
        fields = ("amount", "note", "exam")

    def clean(self):
        data = super().clean()
        amount = data.get("amount")
        if amount is not None and amount == 0:
            self.add_error("amount", "The amount cannot be zero.")
        if amount is not None and amount < 0:
            if data.get("kind") != WalletTransaction.Kind.ADJUSTMENT:
                self.add_error("amount", "Only a correction can be negative.")
            elif data.get("user") and services.balance_of(data["user"]) + amount < 0:
                self.add_error("amount", f"The wallet has only ₹{services.balance_of(data['user'])}.")
        return data


@admin.register(WalletTransaction)
class WalletTransactionAdmin(admin.ModelAdmin):
    list_display = ("created_at", "user", "kind", "amount", "balance_after", "exam", "created_by", "created_by_ai")
    list_filter = ("kind", "created_by_ai", "created_at")
    search_fields = ("wallet__user__username", "wallet__user__email", "note", "exam__title")
    date_hierarchy = "created_at"
    list_select_related = ("wallet__user", "exam", "created_by")
    form = WalletTransactionForm

    @admin.display(description="Student", ordering="wallet__user__username")
    def user(self, obj):
        return obj.wallet.user

    def get_fields(self, request, obj=None):
        if obj is None:
            return ("user", "kind", "amount", "exam", "note")
        return ("wallet", "kind", "amount", "balance_after", "exam", "attempt", "note", "created_by",
                "created_by_ai", "created_at")

    def get_readonly_fields(self, request, obj=None):
        return self.get_fields(request, obj) if obj else ()

    def get_form(self, request, obj=None, **kwargs):
        if obj is not None:
            kwargs["form"] = forms.ModelForm
        return super().get_form(request, obj, **kwargs)

    def has_change_permission(self, request, obj=None):
        return obj is None and super().has_change_permission(request, obj)

    def has_delete_permission(self, request, obj=None):
        return False

    def save_model(self, request, obj, form, change):
        data = form.cleaned_data
        action = {
            WalletTransaction.Kind.CREDIT: services.add_money,
            WalletTransaction.Kind.REFUND: services.refund,
            WalletTransaction.Kind.ADJUSTMENT: services.adjust,
        }[data["kind"]]
        kwargs = {"note": data.get("note", ""), "by": request.user}
        if data["kind"] == WalletTransaction.Kind.REFUND:
            kwargs["exam"] = data.get("exam")
        created = action(data["user"], data["amount"], **kwargs)
        obj.pk = created.pk  # so the admin links to the real entry
        obj.wallet, obj.balance_after, obj.kind = created.wallet, created.balance_after, created.kind
