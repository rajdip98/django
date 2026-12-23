from decimal import Decimal

from django.conf import settings
from django.core.exceptions import ValidationError
from django.core.validators import MaxValueValidator, MinValueValidator, RegexValidator
from django.db import models
from django.utils import timezone

from .gst import RATE_CHOICES, STATES, gstin_is_valid

ZERO = Decimal('0')
not_negative = MinValueValidator(ZERO)


def validate_gstin(value):
    if not gstin_is_valid(value):
        raise ValidationError('This GSTIN is not valid. Check all 15 characters.')


class Business(models.Model):
    """The one business this installation bills for (always pk=1)."""

    class Type(models.TextChoices):
        RETAIL = 'retail', 'Retail shop / POS'
        SERVICES = 'services', 'Services / freelance'
        WHOLESALE = 'wholesale', 'Wholesale / distributor'
        SCHOOL = 'school', 'School / coaching'

    # Wording and defaults per business type. Every feature works in every type.
    PROFILES = {
        'retail': {'customer': 'Customer', 'item': 'Product', 'bill': 'Bill',
                   'kind': 'goods', 'paper': 'thermal', 'pay': 'full', 'due_days': 0},
        'services': {'customer': 'Client', 'item': 'Service', 'bill': 'Invoice',
                     'kind': 'service', 'paper': 'a4', 'pay': 'none', 'due_days': 15},
        'wholesale': {'customer': 'Customer', 'item': 'Product', 'bill': 'Invoice',
                      'kind': 'goods', 'paper': 'a4', 'pay': 'none', 'due_days': 30},
        'school': {'customer': 'Student', 'item': 'Fee', 'bill': 'Fee bill',
                   'kind': 'service', 'paper': 'a4', 'pay': 'none', 'due_days': 7},
    }

    type = models.CharField('business type', max_length=10, choices=Type, default=Type.RETAIL)
    name = models.CharField('business name', max_length=120, default='My Business')
    address = models.TextField(blank=True)
    phone = models.CharField(max_length=20, blank=True)
    email = models.EmailField(blank=True)
    state = models.CharField(max_length=2, choices=STATES, default='27')
    gstin = models.CharField(
        'GSTIN', max_length=15, blank=True, validators=[validate_gstin],
        help_text='Leave empty if you are not registered. Bills then carry no GST.')
    prefix = models.CharField(
        'bill number prefix', max_length=4, default='INV',
        validators=[RegexValidator(r'^[A-Za-z0-9-]+$', 'Use letters, digits or hyphens only.')],
        help_text='Bills are numbered like INV/26-27/0001, restarting each April.')
    round_off = models.BooleanField('round totals to the nearest rupee', default=True)
    staff_can_edit_prices = models.BooleanField(
        'cashiers can change prices, give discounts and add custom items', default=False)
    payment_details = models.TextField(
        blank=True, help_text='UPI ID or bank account, printed on A4 bills.')
    upi_id = models.CharField(
        'UPI ID', max_length=80, blank=True,
        validators=[RegexValidator(r'^[\w.-]+@[\w.-]+$', 'Enter a UPI ID such as shop@bank.')],
        help_text='Unpaid A4 bills then show a QR code for the amount left to pay.')
    logo = models.TextField(blank=True, editable=False)
    paper = models.CharField('main print button', max_length=7, blank=True, choices=[
        ('', 'Usual for my business type'), ('a4', 'A4'), ('thermal', '80 mm receipt')])
    due_days = models.PositiveSmallIntegerField(
        'days to pay', null=True, blank=True, validators=[MaxValueValidator(365)],
        help_text='Leave empty for the usual time for your business type.')
    estimate_days = models.PositiveSmallIntegerField(
        'days an estimate stays valid', default=15, validators=[MaxValueValidator(365)])
    allow_oversell = models.BooleanField(
        'allow billing more than the stock on record', default=False)
    terms = models.TextField('terms and notes', blank=True, help_text='Printed at the foot of bills.')

    @classmethod
    def load(cls):
        return cls.objects.get_or_create(pk=1)[0]

    @property
    def labels(self):
        profile = dict(self.PROFILES[self.type])
        if self.paper:
            profile['paper'] = self.paper
        if self.due_days is not None:
            profile['due_days'] = self.due_days
        return profile

    def __str__(self):
        return self.name


class Customer(models.Model):
    name = models.CharField(max_length=120)
    phone = models.CharField(max_length=20, blank=True)
    email = models.EmailField(blank=True)
    address = models.TextField(blank=True)
    state = models.CharField(max_length=2, choices=STATES, blank=True)
    gstin = models.CharField('GSTIN', max_length=15, blank=True, validators=[validate_gstin])
    group = models.CharField('class or batch', max_length=60, blank=True)
    credit_limit = models.DecimalField(
        max_digits=12, decimal_places=2, null=True, blank=True, validators=[not_negative],
        help_text='Most this customer may owe in total. Leave empty for no limit.')
    created_at = models.DateTimeField(auto_now_add=True)

    class Meta:
        ordering = ['name', 'pk']

    def __str__(self):
        return self.name

    @property
    def outstanding(self):
        return sum((i.balance for i in self.invoices.filter(cancelled=False)), ZERO)


class Category(models.Model):
    name = models.CharField(max_length=60, unique=True)

    class Meta:
        ordering = ['name']
        verbose_name_plural = 'categories'

    def __str__(self):
        return self.name


class Product(models.Model):
    class Kind(models.TextChoices):
        GOODS = 'goods', 'Goods'
        SERVICE = 'service', 'Service or fee'

    name = models.CharField(max_length=120)
    kind = models.CharField(max_length=7, choices=Kind, default=Kind.GOODS)
    category = models.ForeignKey(Category, null=True, blank=True, on_delete=models.SET_NULL)
    code = models.CharField('barcode or item code', max_length=40, null=True, blank=True, unique=True)
    hsn = models.CharField(
        'HSN / SAC code', max_length=8, blank=True,
        validators=[RegexValidator(r'^\d{4,8}$', 'Enter 4 to 8 digits.')])
    unit = models.CharField(max_length=10, default='pcs')
    price = models.DecimalField(max_digits=11, decimal_places=2, validators=[not_negative])
    cost = models.DecimalField(
        'cost price before GST', max_digits=11, decimal_places=2, default=ZERO,
        validators=[not_negative],
        help_text='Used for profit. Purchases update it. Cashiers cannot see it.')
    price_includes_tax = models.BooleanField('price already includes GST', default=True)
    gst_rate = models.DecimalField(
        'GST rate', max_digits=5, decimal_places=2, choices=RATE_CHOICES, default=Decimal('18'))
    track_stock = models.BooleanField('track stock', default=False)
    stock = models.DecimalField(max_digits=12, decimal_places=3, default=ZERO, editable=False)
    low_stock = models.DecimalField(
        'warn when stock falls to', max_digits=12, decimal_places=3, default=Decimal('5'),
        validators=[not_negative])
    active = models.BooleanField('available for billing', default=True)

    class Meta:
        ordering = ['name', 'pk']

    def __str__(self):
        return self.name

    @property
    def is_low(self):
        return self.track_stock and self.stock <= self.low_stock


class BillCounter(models.Model):
    """Last bill number used in a financial year."""
    year = models.CharField(max_length=5, unique=True)
    last = models.PositiveIntegerField(default=0)


class Invoice(models.Model):
    """
    An issued bill. Seller, customer and tax figures are copied in, so later
    edits to settings, customers or products never change an old bill.
    """
    number = models.CharField(max_length=20, unique=True)
    token = models.UUIDField(unique=True, help_text='Stops a double click making two bills.')
    date = models.DateField(default=timezone.localdate, db_index=True)
    seller = models.JSONField()
    customer = models.ForeignKey(
        Customer, null=True, blank=True, on_delete=models.PROTECT, related_name='invoices')
    customer_name = models.CharField(max_length=120)
    customer_phone = models.CharField(max_length=20, blank=True)
    customer_address = models.TextField(blank=True)
    customer_gstin = models.CharField(max_length=15, blank=True)
    customer_group = models.CharField(max_length=60, blank=True)
    place_of_supply = models.CharField(max_length=2, choices=STATES)
    taxable = models.DecimalField(max_digits=14, decimal_places=2)
    cgst = models.DecimalField(max_digits=14, decimal_places=2)
    sgst = models.DecimalField(max_digits=14, decimal_places=2)
    igst = models.DecimalField(max_digits=14, decimal_places=2)
    round_off = models.DecimalField(max_digits=4, decimal_places=2)
    total = models.DecimalField(max_digits=14, decimal_places=2)
    amount_paid = models.DecimalField(max_digits=14, decimal_places=2, default=ZERO)
    notes = models.TextField(blank=True)
    cancelled = models.BooleanField(default=False)
    cancel_reason = models.CharField(max_length=200, blank=True)
    source = models.CharField(max_length=60, blank=True, help_text='Connected app that made it.')
    external_id = models.CharField(max_length=100, blank=True, db_index=True)
    created_by = models.ForeignKey(settings.AUTH_USER_MODEL, on_delete=models.PROTECT)
    created_at = models.DateTimeField(auto_now_add=True)

    class Meta:
        ordering = ['-pk']

    def __str__(self):
        return self.number

    @property
    def balance(self):
        return ZERO if self.cancelled else self.total - self.amount_paid

    @property
    def tax(self):
        return self.cgst + self.sgst + self.igst

    @property
    def title(self):
        if not self.seller.get('gstin'):
            return 'Invoice'
        return 'Tax Invoice' if self.tax else 'Bill of Supply'

    def schedule(self):
        """Instalments with what is left on each; payments clear the oldest first."""
        paid, today, rows = self.amount_paid, timezone.localdate(), []
        for part in self.instalments.all():
            covered = min(paid, part.amount)
            paid -= covered
            left = part.amount - covered
            rows.append({'due_date': part.due_date, 'amount': part.amount, 'left': left,
                         'overdue': left > 0 and part.due_date < today})
        return rows

    @property
    def next_due(self):
        return next((r for r in self.schedule() if r['left'] > 0), None)

    @property
    def overdue_amount(self):
        return sum((r['left'] for r in self.schedule() if r['overdue']), ZERO)

    @property
    def status(self):
        if self.cancelled:
            return 'Cancelled'
        if self.balance <= 0:
            return 'Paid'
        if self.overdue_amount:
            return 'Overdue'
        return 'Part paid' if self.amount_paid else 'Unpaid'


class InvoiceLine(models.Model):
    invoice = models.ForeignKey(Invoice, on_delete=models.CASCADE, related_name='lines')
    product = models.ForeignKey(Product, null=True, on_delete=models.PROTECT)
    description = models.CharField(max_length=200)
    hsn = models.CharField(max_length=8, blank=True)
    unit = models.CharField(max_length=10, blank=True)
    qty = models.DecimalField(max_digits=12, decimal_places=3)
    rate = models.DecimalField(max_digits=11, decimal_places=2)
    includes_tax = models.BooleanField(default=False)
    cost = models.DecimalField(max_digits=11, decimal_places=2, default=ZERO)
    discount_percent = models.DecimalField(
        max_digits=5, decimal_places=2, default=ZERO,
        validators=[not_negative, MaxValueValidator(100)])
    gst_rate = models.DecimalField(max_digits=5, decimal_places=2)
    taxable = models.DecimalField(max_digits=14, decimal_places=2)
    cgst = models.DecimalField(max_digits=14, decimal_places=2)
    sgst = models.DecimalField(max_digits=14, decimal_places=2)
    igst = models.DecimalField(max_digits=14, decimal_places=2)
    total = models.DecimalField(max_digits=14, decimal_places=2)

    class Meta:
        ordering = ['pk']


class Instalment(models.Model):
    invoice = models.ForeignKey(Invoice, on_delete=models.CASCADE, related_name='instalments')
    due_date = models.DateField()
    amount = models.DecimalField(max_digits=14, decimal_places=2)

    class Meta:
        ordering = ['due_date', 'pk']


class Payment(models.Model):
    class Method(models.TextChoices):
        CASH = 'cash', 'Cash'
        UPI = 'upi', 'UPI'
        CARD = 'card', 'Card'
        BANK = 'bank', 'Bank transfer'
        CHEQUE = 'cheque', 'Cheque'

    invoice = models.ForeignKey(Invoice, on_delete=models.PROTECT, related_name='payments')
    date = models.DateField(default=timezone.localdate, db_index=True)
    amount = models.DecimalField(max_digits=14, decimal_places=2)
    method = models.CharField(max_length=6, choices=Method, default=Method.CASH)
    reference = models.CharField(max_length=60, blank=True)
    voided = models.BooleanField(default=False)
    received_by = models.ForeignKey(settings.AUTH_USER_MODEL, on_delete=models.PROTECT)

    class Meta:
        ordering = ['pk']


class StockMovement(models.Model):
    product = models.ForeignKey(Product, on_delete=models.CASCADE, related_name='movements')
    change = models.DecimalField(max_digits=12, decimal_places=3)
    note = models.CharField(max_length=120)
    invoice = models.ForeignKey(
        Invoice, null=True, on_delete=models.PROTECT, related_name='stock_moves')
    purchase = models.ForeignKey(
        'Purchase', null=True, on_delete=models.PROTECT, related_name='stock_moves')
    created_by = models.ForeignKey(settings.AUTH_USER_MODEL, on_delete=models.PROTECT)
    created_at = models.DateTimeField(auto_now_add=True)

    class Meta:
        ordering = ['-pk']


class Estimate(models.Model):
    """A price quoted to a customer. It takes no bill number and moves no stock."""
    date = models.DateField(default=timezone.localdate)
    valid_until = models.DateField()
    customer = models.ForeignKey(Customer, null=True, on_delete=models.PROTECT, related_name='estimates')
    customer_name = models.CharField(max_length=120)
    place_of_supply = models.CharField(max_length=2, choices=STATES)
    lines = models.JSONField()
    taxable = models.DecimalField(max_digits=14, decimal_places=2)
    tax = models.DecimalField(max_digits=14, decimal_places=2)
    round_off = models.DecimalField(max_digits=4, decimal_places=2)
    total = models.DecimalField(max_digits=14, decimal_places=2)
    notes = models.TextField(blank=True)
    invoice = models.OneToOneField(
        Invoice, null=True, on_delete=models.PROTECT, related_name='estimate')
    created_by = models.ForeignKey(settings.AUTH_USER_MODEL, on_delete=models.PROTECT)

    class Meta:
        ordering = ['-pk']

    def __str__(self):
        return self.number

    @property
    def number(self):
        return f'EST-{self.pk:04d}'

    @property
    def status(self):
        if self.invoice_id:
            return 'Billed'
        return 'Expired' if self.valid_until < timezone.localdate() else 'Open'


class Supplier(models.Model):
    name = models.CharField(max_length=120)
    phone = models.CharField(max_length=20, blank=True)
    email = models.EmailField(blank=True)
    address = models.TextField(blank=True)
    state = models.CharField(max_length=2, choices=STATES, blank=True)
    gstin = models.CharField('GSTIN', max_length=15, blank=True, validators=[validate_gstin])

    class Meta:
        ordering = ['name', 'pk']

    def __str__(self):
        return self.name


class Purchase(models.Model):
    supplier = models.ForeignKey(Supplier, on_delete=models.PROTECT, related_name='purchases')
    supplier_bill = models.CharField("supplier's bill number", max_length=40, blank=True)
    date = models.DateField(default=timezone.localdate, db_index=True)
    taxable = models.DecimalField(max_digits=14, decimal_places=2)
    tax = models.DecimalField(max_digits=14, decimal_places=2)
    total = models.DecimalField(max_digits=14, decimal_places=2)
    amount_paid = models.DecimalField(
        'paid now', max_digits=14, decimal_places=2, default=ZERO, validators=[not_negative])
    notes = models.TextField(blank=True)
    cancelled = models.BooleanField(default=False)
    created_by = models.ForeignKey(settings.AUTH_USER_MODEL, on_delete=models.PROTECT)

    class Meta:
        ordering = ['-date', '-pk']

    def __str__(self):
        return f'Purchase {self.pk}'

    @property
    def balance(self):
        return ZERO if self.cancelled else self.total - self.amount_paid


class PurchaseLine(models.Model):
    purchase = models.ForeignKey(Purchase, on_delete=models.CASCADE, related_name='lines')
    product = models.ForeignKey(Product, on_delete=models.PROTECT)
    qty = models.DecimalField(max_digits=12, decimal_places=3)
    cost = models.DecimalField(max_digits=11, decimal_places=2)
    gst_rate = models.DecimalField(max_digits=5, decimal_places=2)
    total = models.DecimalField(max_digits=14, decimal_places=2)

    class Meta:
        ordering = ['pk']


class Expense(models.Model):
    class Kind(models.TextChoices):
        RENT = 'rent', 'Rent'
        SALARY = 'salary', 'Salaries'
        POWER = 'power', 'Electricity and water'
        TRAVEL = 'travel', 'Travel and transport'
        REPAIR = 'repair', 'Repairs'
        MARKETING = 'marketing', 'Marketing'
        OTHER = 'other', 'Other'

    date = models.DateField(default=timezone.localdate, db_index=True)
    kind = models.CharField(max_length=10, choices=Kind, default=Kind.OTHER)
    description = models.CharField(max_length=200)
    amount = models.DecimalField(
        max_digits=12, decimal_places=2, validators=[MinValueValidator(Decimal('0.01'))])
    method = models.CharField('paid by', max_length=6, choices=Payment.Method, default='cash')
    created_by = models.ForeignKey(settings.AUTH_USER_MODEL, on_delete=models.PROTECT)

    class Meta:
        ordering = ['-date', '-pk']

    def __str__(self):
        return self.description


class Activity(models.Model):
    """Who did what. Rows are only ever added."""
    at = models.DateTimeField(auto_now_add=True)
    user = models.ForeignKey(settings.AUTH_USER_MODEL, null=True, on_delete=models.PROTECT)
    text = models.CharField(max_length=250)

    class Meta:
        ordering = ['-pk']
        verbose_name_plural = 'activity'

    def __str__(self):
        return self.text


class ApiKey(models.Model):
    """Lets another app use the API. Only a hash is kept, so a key is shown once."""
    name = models.CharField('app name', max_length=60)
    prefix = models.CharField(max_length=12)
    digest = models.CharField(max_length=64, unique=True)
    can_write = models.BooleanField('can make bills and changes', default=False)
    active = models.BooleanField(default=True)
    owner = models.ForeignKey(settings.AUTH_USER_MODEL, on_delete=models.PROTECT)
    created_at = models.DateTimeField(auto_now_add=True)
    last_used = models.DateTimeField(null=True)

    class Meta:
        ordering = ['-pk']


class Webhook(models.Model):
    """An address in another app that is told when something happens here."""
    EVENTS = [
        ('bill.created', 'Bill made'), ('bill.cancelled', 'Bill cancelled'),
        ('payment.received', 'Payment received'), ('payment.voided', 'Payment voided'),
        ('stock.changed', 'Stock changed')]

    url = models.URLField('address (URL)', max_length=300)
    events = models.JSONField(default=list)
    secret = models.CharField(max_length=64)
    active = models.BooleanField(default=True)
    created_at = models.DateTimeField(auto_now_add=True)

    class Meta:
        ordering = ['pk']

    def __str__(self):
        return self.url


class WebhookDelivery(models.Model):
    webhook = models.ForeignKey(Webhook, on_delete=models.CASCADE, related_name='deliveries')
    event = models.CharField(max_length=30)
    body = models.TextField()
    attempts = models.PositiveSmallIntegerField(default=0)
    next_try = models.DateTimeField(null=True, default=timezone.now, db_index=True)
    delivered = models.BooleanField(default=False)
    result = models.CharField(max_length=200, blank=True)
    created_at = models.DateTimeField(auto_now_add=True)

    class Meta:
        ordering = ['-pk']
