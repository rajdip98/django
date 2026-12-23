import base64
from decimal import Decimal, InvalidOperation

from django import forms
from django.contrib.auth import get_user_model
from django.contrib.auth.forms import UserCreationForm

from .gst import GST_RATES, gstin_is_valid
from .models import (
    ApiKey, Business, Category, Customer, Expense, Product, Purchase, Supplier, Webhook,
)


class GstinMixin:
    """Tidy the GSTIN and take the state from it."""

    def clean(self):
        data = super().clean()
        if gstin_is_valid(data.get('gstin') or ''):
            data['state'] = data['gstin'][:2]
            self._errors.pop('state', None)
        return data


class UpperCharField(forms.CharField):
    def to_python(self, value):
        return super().to_python(value).upper()


class RateField(forms.TypedChoiceField):
    """A GST rate. 18, "18" and the stored 18.00 all mean the same choice."""

    def __init__(self, **kwargs):
        choices = [(self.plain(rate), f'{rate}%') for rate in GST_RATES]
        super().__init__(choices=choices, coerce=Decimal, **{'label': 'GST rate', **kwargs})

    @staticmethod
    def plain(value):
        try:
            return f'{Decimal(str(value)).normalize():f}'
        except InvalidOperation:
            return value

    def prepare_value(self, value):
        return self.plain(value)

    def to_python(self, value):
        return self.plain(super().to_python(value))


class DateInput(forms.DateInput):
    input_type = 'date'

    def __init__(self):
        super().__init__(format='%Y-%m-%d')


LOGO_TYPES = {b'\x89PNG\r\n\x1a\n': 'image/png', b'\xff\xd8\xff': 'image/jpeg'}


class BusinessForm(GstinMixin, forms.ModelForm):
    logo_file = forms.FileField(label='Logo', required=False, help_text='PNG or JPEG, up to 300 KB.')
    remove_logo = forms.BooleanField(label='Remove the current logo', required=False)
    gstin = UpperCharField(label='GSTIN', max_length=15, required=False,
                           help_text=Business._meta.get_field('gstin').help_text)

    class Meta:
        model = Business
        fields = ['type', 'name', 'address', 'phone', 'email', 'state', 'gstin', 'prefix',
                  'paper', 'due_days', 'estimate_days', 'upi_id', 'payment_details', 'terms',
                  'round_off', 'allow_oversell', 'staff_can_edit_prices']
        widgets = {name: forms.Textarea(attrs={'rows': 3})
                   for name in ('address', 'payment_details', 'terms')}

    SECTIONS = [
        ('Business', ['type', 'name', 'address', 'phone', 'email', 'logo_file', 'remove_logo']),
        ('GST', ['state', 'gstin']),
        ('Bills and estimates', ['prefix', 'paper', 'due_days', 'estimate_days', 'round_off', 'terms']),
        ('Getting paid', ['upi_id', 'payment_details']),
        ('Rules', ['allow_oversell', 'staff_can_edit_prices']),
    ]

    def sections(self):
        return [(title, [self[name] for name in names]) for title, names in self.SECTIONS]

    def clean_logo_file(self):
        upload = self.cleaned_data['logo_file']
        if not upload:
            return ''
        if upload.size > 300 * 1024:
            raise forms.ValidationError('Choose a file of 300 KB or less.')
        content = upload.read()
        for start, kind in LOGO_TYPES.items():
            if content.startswith(start):
                return f'data:{kind};base64,{base64.b64encode(content).decode()}'
        raise forms.ValidationError('Choose a PNG or JPEG picture.')

    def save(self, commit=True):
        if self.cleaned_data['remove_logo']:
            self.instance.logo = ''
        if self.cleaned_data['logo_file']:
            self.instance.logo = self.cleaned_data['logo_file']
        return super().save(commit)


class CustomerForm(GstinMixin, forms.ModelForm):
    gstin = UpperCharField(label='GSTIN', max_length=15, required=False)

    class Meta:
        model = Customer
        fields = ['name', 'phone', 'group', 'email', 'address', 'state', 'gstin', 'credit_limit']
        widgets = {'address': forms.Textarea(attrs={'rows': 3})}

    def __init__(self, *args, user, business, all_fields=False, **kwargs):
        super().__init__(*args, **kwargs)
        if all_fields:
            return
        if not user.is_superuser:
            del self.fields['credit_limit']
        if business.type != Business.Type.SCHOOL:
            del self.fields['group']


class ProductForm(forms.ModelForm):
    gst_rate = RateField(initial='18')
    opening_stock = forms.DecimalField(
        min_value=0, max_digits=12, decimal_places=3, required=False,
        help_text='How many you have now.')

    class Meta:
        model = Product
        fields = ['name', 'kind', 'category', 'code', 'hsn', 'unit', 'price', 'price_includes_tax',
                  'gst_rate', 'cost', 'track_stock', 'opening_stock', 'low_stock', 'active']

    def __init__(self, *args, **kwargs):
        super().__init__(*args, **kwargs)
        if self.instance.pk:
            del self.fields['opening_stock']


class StaffForm(UserCreationForm):
    role = forms.ChoiceField(choices=[
        ('cashier', 'Cashier: bills, payments and customers'),
        ('owner', 'Owner: everything, including reports and settings')])

    class Meta:
        model = get_user_model()
        fields = ['username', 'first_name']
        labels = {'first_name': 'Name'}

    def save(self, commit=True):
        user = super().save(commit=False)
        user.is_superuser = user.is_staff = self.cleaned_data['role'] == 'owner'
        if commit:
            user.save()
        return user


class SetupForm(UserCreationForm):
    business_name = forms.CharField(max_length=120)
    business_type = forms.ChoiceField(choices=Business.Type.choices)

    field_order = ['business_name', 'business_type', 'username', 'password1', 'password2']

    class Meta:
        model = get_user_model()
        fields = ['username']


class PeriodForm(forms.Form):
    start = forms.DateField(label='From', widget=DateInput())
    end = forms.DateField(label='To', widget=DateInput())


class CategoryForm(forms.ModelForm):
    class Meta:
        model = Category
        fields = ['name']


class SupplierForm(GstinMixin, forms.ModelForm):
    gstin = UpperCharField(label='GSTIN', max_length=15, required=False)

    class Meta:
        model = Supplier
        fields = ['name', 'phone', 'email', 'address', 'state', 'gstin']
        widgets = {'address': forms.Textarea(attrs={'rows': 3})}


class PurchaseForm(forms.ModelForm):
    class Meta:
        model = Purchase
        fields = ['supplier', 'supplier_bill', 'date', 'amount_paid', 'notes']
        widgets = {'date': DateInput(), 'notes': forms.Textarea(attrs={'rows': 2})}


class PurchaseLineForm(forms.Form):
    product = forms.ModelChoiceField(Product.objects.filter(active=True), label='Item')
    qty = forms.DecimalField(label='Quantity', min_value=Decimal('0.001'), max_value=999999,
                             decimal_places=3)
    cost = forms.DecimalField(label='Cost each, before GST', min_value=0, max_value=99999999,
                              decimal_places=2)
    gst_rate = RateField(initial='18')


PurchaseLines = forms.formset_factory(PurchaseLineForm, extra=1, max_num=200, validate_max=True)


class ExpenseForm(forms.ModelForm):
    class Meta:
        model = Expense
        fields = ['date', 'kind', 'description', 'amount', 'method']
        widgets = {'date': DateInput()}


class ApiKeyForm(forms.ModelForm):
    class Meta:
        model = ApiKey
        fields = ['name', 'can_write']


class WebhookForm(forms.ModelForm):
    events = forms.MultipleChoiceField(
        label='Send when', choices=Webhook.EVENTS, widget=forms.CheckboxSelectMultiple)

    class Meta:
        model = Webhook
        fields = ['url', 'events']


class ImportForm(forms.Form):
    kind = forms.ChoiceField(label='What is in the file', choices=[
        ('items', 'Items'), ('customers', 'Customers')])
    file = forms.FileField(label='CSV file')

    def clean_file(self):
        upload = self.cleaned_data['file']
        if upload.size > 2 * 1024 * 1024:
            raise forms.ValidationError('Choose a file of 2 MB or less.')
        try:
            return upload.read().decode('utf-8-sig')
        except UnicodeDecodeError:
            raise forms.ValidationError('Save the file as "CSV UTF-8" and try again.')
