from decimal import Decimal

from django import forms

from . import services
from .models import IMAGE_EXTENSIONS, TopUpRequest, UPIAccount, validate_image_size


class TopUpForm(forms.Form):
    upi_account = forms.ModelChoiceField(queryset=UPIAccount.objects.none(), required=False,
                                         label="Paid to", empty_label=None)
    amount = forms.DecimalField(label="Amount paid (₹)", min_value=services.MIN_TOPUP,
                                max_value=services.MAX_TOPUP, decimal_places=2, max_digits=10)
    reference = forms.CharField(label="UPI transaction ID (UTR)", max_length=40,
                                help_text="The 12-digit reference number on your payment receipt.")
    screenshot = forms.ImageField(label="Payment screenshot (optional)", required=False,
                                  help_text="PNG, JPG or WebP, up to 5 MB.")

    def __init__(self, *args, accounts=None, **kwargs):
        super().__init__(*args, **kwargs)
        self.fields["upi_account"].queryset = accounts if accounts is not None else UPIAccount.objects.filter(is_active=True)
        if self.fields["upi_account"].queryset.count() <= 1:
            self.fields["upi_account"].widget = forms.HiddenInput()

    def clean_reference(self):
        value = "".join(self.cleaned_data["reference"].split()).upper()
        if not (6 <= len(value) <= 40) or not value.isalnum():
            raise forms.ValidationError("Enter the transaction ID exactly as on your receipt (letters and digits).")
        if TopUpRequest.objects.filter(reference=value).exclude(status=TopUpRequest.Status.REJECTED).exists():
            raise forms.ValidationError("This UPI transaction ID has already been submitted.")
        return value

    def clean_screenshot(self):
        image = self.cleaned_data.get("screenshot")
        if image:
            ext = image.name.rsplit(".", 1)[-1].lower() if "." in image.name else ""
            if ext not in IMAGE_EXTENSIONS:
                raise forms.ValidationError("Upload a PNG, JPG or WebP image.")
            validate_image_size(image)
        return image

    def clean_amount(self):
        return Decimal(self.cleaned_data["amount"]).quantize(Decimal("0.01"))
