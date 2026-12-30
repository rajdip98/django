from django import forms
from django.contrib import admin, messages
from django.contrib.auth import get_user_model
from django.shortcuts import get_object_or_404, redirect
from django.template.response import TemplateResponse
from django.urls import path, reverse
from django.utils.html import format_html

from portal.admin_tools import csv_export_action

from . import services
from .models import TopUpRequest, UPIAccount, Wallet, WalletTransaction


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
    actions = [csv_export_action("wallet-transactions", [
        ("Date", lambda t: t.created_at), ("Student", lambda t: t.wallet.user.username),
        ("Type", lambda t: t.get_kind_display()), ("Amount ₹", lambda t: t.amount),
        ("Balance after ₹", lambda t: t.balance_after), ("Exam", lambda t: t.exam), ("Note", lambda t: t.note),
        ("By", lambda t: t.created_by), ("By AI", lambda t: "yes" if t.created_by_ai else "no"),
    ])]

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


@admin.register(UPIAccount)
class UPIAccountAdmin(admin.ModelAdmin):
    list_display = ("label", "payee_name", "upi_id", "qr_thumbnail", "is_active", "order", "updated_at")
    list_editable = ("is_active", "order")
    search_fields = ("label", "payee_name", "upi_id")
    readonly_fields = ("qr_preview", "pay_link_example", "created_at", "updated_at")
    fieldsets = [
        (None, {"fields": ["label", "payee_name", "upi_id", "is_active", "order"]}),
        ("QR code", {"fields": ["qr_code", "qr_preview"],
                     "description": "Upload the QR code from your UPI or bank app. Students see it on their "
                                    "wallet page and scan it to pay."}),
        ("For students", {"fields": ["instructions", "pay_link_example"]}),
        ("Record", {"fields": ["created_at", "updated_at"], "classes": ["collapse"]}),
    ]

    @admin.display(description="QR")
    def qr_thumbnail(self, obj):
        if not obj.qr_code:
            return "—"
        return format_html('<img src="{}" alt="QR" style="height:48px;width:48px;object-fit:contain">',
                           reverse("upi_qr", args=[obj.pk]))

    @admin.display(description="Preview")
    def qr_preview(self, obj):
        if not obj or not obj.pk or not obj.qr_code:
            return "No QR code uploaded yet."
        return format_html('<img src="{}" alt="QR code" style="max-width:260px;border:1px solid #ddd;padding:6px;'
                           'background:#fff">', reverse("upi_qr", args=[obj.pk]))

    @admin.display(description="'Pay with UPI app' link")
    def pay_link_example(self, obj):
        if not obj or not obj.pk:
            return "Shown after saving."
        return format_html("<code>{}</code><br><small>On a phone this opens the student's UPI app with your "
                           "details filled in.</small>", obj.pay_link())

    def save_model(self, request, obj, form, change):
        if change and "qr_code" in form.changed_data:
            old = UPIAccount.objects.get(pk=obj.pk).qr_code
            super().save_model(request, obj, form, change)
            if old and old.name != obj.qr_code.name:
                old.storage.delete(old.name)
            return
        super().save_model(request, obj, form, change)


class ReviewForm(forms.Form):
    amount = forms.DecimalField(max_digits=10, decimal_places=2, min_value=0.01,
                                help_text="Change it if the amount received differs from what the student entered.")
    note = forms.CharField(required=False, max_length=300, label="Note to the student",
                           widget=forms.TextInput(attrs={"size": 60}))


@admin.register(TopUpRequest)
class TopUpRequestAdmin(admin.ModelAdmin):
    list_display = ("created_at", "user", "amount", "reference", "upi_account", "status_badge", "has_screenshot",
                    "reviewed_by", "reviewed_at")
    list_filter = ("status", "upi_account", "created_at")
    search_fields = ("reference", "user__username", "user__email", "user__first_name", "user__last_name")
    date_hierarchy = "created_at"
    list_select_related = ("user", "upi_account", "reviewed_by")
    actions = ["approve_selected", "reject_selected", csv_export_action("upi-payments", [
        ("Date", lambda r: r.created_at), ("Student", lambda r: r.user.username), ("Email", lambda r: r.user.email),
        ("Amount ₹", lambda r: r.amount), ("UTR", lambda r: r.reference), ("Paid to", lambda r: r.upi_account),
        ("Status", lambda r: r.get_status_display()), ("Checked by", lambda r: r.reviewed_by),
        ("Checked at", lambda r: r.reviewed_at), ("Note", lambda r: r.admin_note),
    ])]
    readonly_fields = ("user", "upi_account", "amount", "reference", "screenshot_preview", "status", "admin_note",
                       "reviewed_by", "reviewed_at", "transaction", "created_at")
    fields = readonly_fields
    change_form_template = "admin/payments/topuprequest/change_form.html"

    def has_add_permission(self, request):
        return False

    def has_delete_permission(self, request, obj=None):
        return False

    @admin.display(description="Status", ordering="status")
    def status_badge(self, obj):
        colour = {"pending": "#b45309", "approved": "#15803d", "rejected": "#b91c1c"}[obj.status]
        return format_html('<strong style="color:{}">{}</strong>', colour, obj.get_status_display())

    @admin.display(description="Screenshot", boolean=True)
    def has_screenshot(self, obj):
        return bool(obj.screenshot)

    @admin.display(description="Payment screenshot")
    def screenshot_preview(self, obj):
        if not obj.screenshot:
            return "No screenshot. Check the UTR in your bank or UPI app."
        url = reverse("topup_screenshot", args=[obj.pk])
        return format_html('<a href="{}" target="_blank" rel="noopener"><img src="{}" alt="screenshot" '
                           'style="max-width:320px;max-height:480px;border:1px solid #ddd"></a>', url, url)

    def get_urls(self):
        return [
            path("<int:pk>/review/<str:decision>/", self.admin_site.admin_view(self.review_view),
                 name="payments_topuprequest_review"),
        ] + super().get_urls()

    def _can_review(self, request):
        return request.user.has_perm("payments.change_topuprequest")

    def review_view(self, request, pk, decision):
        req = get_object_or_404(TopUpRequest, pk=pk)
        if not self._can_review(request) or decision not in ("approve", "reject") or request.method != "POST":
            messages.error(request, "You cannot review payments.")
            return redirect("admin:payments_topuprequest_change", pk)
        form = ReviewForm(request.POST)
        if not form.is_valid():
            messages.error(request, "Check the amount: " + "; ".join(e for errs in form.errors.values() for e in errs))
            return redirect("admin:payments_topuprequest_change", pk)
        try:
            if decision == "approve":
                services.approve_topup(pk, request.user, amount=form.cleaned_data["amount"],
                                       note=form.cleaned_data["note"])
                messages.success(request, f"Approved: ₹{form.cleaned_data['amount']} added to {req.user}'s wallet.")
            else:
                services.reject_topup(pk, request.user, note=form.cleaned_data["note"])
                messages.warning(request, f"Rejected the payment from {req.user}.")
        except services.PaymentError as exc:
            messages.error(request, str(exc))
        return redirect("admin:payments_topuprequest_changelist")

    def change_view(self, request, object_id, form_url="", extra_context=None):
        req = self.get_object(request, object_id)
        extra_context = {
            **(extra_context or {}),
            "can_review": req is not None and req.status == TopUpRequest.Status.PENDING and self._can_review(request),
            "review_form": ReviewForm(initial={"amount": req.amount if req else None}),
        }
        return super().change_view(request, object_id, form_url, extra_context)

    def _bulk(self, request, queryset, fn, verb):
        done, failed = 0, []
        for req in queryset.filter(status=TopUpRequest.Status.PENDING):
            try:
                fn(req.pk, request.user)
                done += 1
            except services.PaymentError as exc:
                failed.append(f"{req}: {exc}")
        self.message_user(request, f"{verb} {done} payment(s).", messages.SUCCESS if done else messages.WARNING)
        for line in failed:
            self.message_user(request, line, messages.ERROR)

    @admin.action(description="Approve selected payments (adds the money to the wallets)",
                  permissions=["change"])
    def approve_selected(self, request, queryset):
        self._bulk(request, queryset, services.approve_topup, "Approved")

    @admin.action(description="Reject selected payments", permissions=["change"])
    def reject_selected(self, request, queryset):
        self._bulk(request, queryset, services.reject_topup, "Rejected")

    def has_change_permission(self, request, obj=None):
        # The record itself is read-only; "change" permission means "may approve or reject".
        return super().has_change_permission(request, obj) if obj is None else False

    def has_view_permission(self, request, obj=None):
        return super().has_view_permission(request, obj) or request.user.has_perm("payments.change_topuprequest")
