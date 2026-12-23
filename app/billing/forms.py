from django import forms
from django.contrib.auth import get_user_model
from django.contrib.auth.forms import UserCreationForm

from .gst import gstin_is_valid
from .models import Business, Customer, Product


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


class BusinessForm(GstinMixin, forms.ModelForm):
    gstin = UpperCharField(label='GSTIN', max_length=15, required=False,
                           help_text=Business._meta.get_field('gstin').help_text)

    class Meta:
        model = Business
        fields = ['type', 'name', 'address', 'phone', 'email', 'state', 'gstin', 'prefix',
                  'payment_details', 'terms', 'round_off', 'staff_can_edit_prices']
        widgets = {name: forms.Textarea(attrs={'rows': 3})
                   for name in ('address', 'payment_details', 'terms')}


class CustomerForm(GstinMixin, forms.ModelForm):
    gstin = UpperCharField(label='GSTIN', max_length=15, required=False)

    class Meta:
        model = Customer
        fields = ['name', 'phone', 'group', 'email', 'address', 'state', 'gstin', 'credit_limit']
        widgets = {'address': forms.Textarea(attrs={'rows': 3})}

    def __init__(self, *args, user, business, **kwargs):
        super().__init__(*args, **kwargs)
        if not user.is_superuser:
            del self.fields['credit_limit']
        if business.type != Business.Type.SCHOOL:
            del self.fields['group']


class ProductForm(forms.ModelForm):
    opening_stock = forms.DecimalField(
        min_value=0, max_digits=12, decimal_places=3, required=False,
        help_text='How many you have now.')

    class Meta:
        model = Product
        fields = ['name', 'kind', 'code', 'hsn', 'unit', 'price', 'price_includes_tax',
                  'gst_rate', 'track_stock', 'opening_stock', 'low_stock', 'active']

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
    start = forms.DateField(label='From', widget=forms.DateInput(attrs={'type': 'date'}))
    end = forms.DateField(label='To', widget=forms.DateInput(attrs={'type': 'date'}))
