"""Everything that creates or changes bills, payments and stock."""
import calendar
import uuid
from datetime import date, timedelta
from decimal import ROUND_HALF_UP, Decimal, InvalidOperation

from django.db import transaction
from django.db.models import F, Sum
from django.utils import timezone

from . import webhooks
from .gst import GST_RATES, STATE_NAMES, financial_year, line_tax, money
from .models import (
    ZERO, Activity, BillCounter, Business, Customer, Estimate, Instalment, Invoice, InvoiceLine,
    Payment, Product, Purchase, PurchaseLine, StockMovement,
)

MAX_AMOUNT = Decimal('99999999')


class BillingError(Exception):
    """A problem to show to the person using the app."""


def _number(value, label, places, minimum=ZERO, maximum=MAX_AMOUNT):
    try:
        number = Decimal(str(value).strip())
    except InvalidOperation:
        raise BillingError(f'{label} must be a number.')
    if not number.is_finite() or not minimum <= number <= maximum:
        raise BillingError(f'{label} must be between {minimum} and {maximum}.')
    if number != round(number, places):
        raise BillingError(f'{label} can have at most {places} decimal places.')
    return number


def log(user, text):
    Activity.objects.create(user=user, text=text[:250])


def lock():
    """Start a transaction with a write, so SQLite makes other writers wait their turn."""
    return _lock(financial_year(timezone.localdate()))


def _pk(value, label):
    try:
        number = int(value)
    except (TypeError, ValueError, OverflowError):
        number = 0
    if not 0 < number < 2 ** 63:
        raise BillingError(f'{label} was not found.')
    return number


def _lock(year):
    """
    Write to the counter first in every transaction. This makes SQLite take its
    write lock before we read stock or balances, so two tills cannot interleave.
    """
    if not BillCounter.objects.filter(year=year).update(last=F('last')):
        BillCounter.objects.get_or_create(year=year)
    return BillCounter.objects.select_for_update().get(year=year)


def can_edit_prices(user, business):
    return user.is_superuser or business.staff_can_edit_prices


def price_bill(data, user):
    """
    Work out a bill from the billing screen's data without saving it. Used for
    both the live total and the final bill, so the two always agree.
    """
    business = Business.load()
    may_edit = can_edit_prices(user, business)

    customer = None
    if data.get('customer'):
        customer = Customer.objects.filter(pk=_pk(data['customer'], 'Customer')).first()
        if customer is None:
            raise BillingError('That customer was not found.')

    place = str(data.get('place_of_supply') or business.state)
    if place not in STATE_NAMES:
        raise BillingError('Choose a valid place of supply.')
    interstate = place != business.state

    raw_lines = data.get('lines')
    if not isinstance(raw_lines, list) or not raw_lines:
        raise BillingError('Add at least one item.')
    if len(raw_lines) > 200 or not all(isinstance(raw, dict) for raw in raw_lines):
        raise BillingError('This bill has too many or unreadable items.')

    wanted = [_pk(raw['product'], 'Item') for raw in raw_lines if raw.get('product')]
    products = Product.objects.filter(active=True).in_bulk(wanted)

    lines = []
    for raw in raw_lines:
        if raw.get('product'):
            product = products.get(int(raw['product']))
            if product is None:
                raise BillingError('One of the items is no longer available.')
            line = InvoiceLine(
                product=product, description=product.name, hsn=product.hsn, unit=product.unit,
                rate=product.price, gst_rate=product.gst_rate,
                includes_tax=product.price_includes_tax, cost=product.cost)
        else:
            if not may_edit:
                raise BillingError('Only the owner can add custom items.')
            description = str(raw.get('description') or '').strip()[:200]
            if not description:
                raise BillingError('Give each custom item a description.')
            line = InvoiceLine(
                description=description, rate=ZERO, hsn=str(raw.get('hsn') or ''),
                unit=str(raw.get('unit') or '')[:10],
                includes_tax=raw.get('price_includes_tax') is True,
                gst_rate=_number(raw.get('gst_rate') or 0, 'GST rate', 2))
            if line.gst_rate not in GST_RATES:
                raise BillingError('Choose a GST rate from the list.')
            if line.hsn and not (line.hsn.isascii() and line.hsn.isdigit() and 4 <= len(line.hsn) <= 8):
                raise BillingError('An HSN or SAC code has 4 to 8 digits.')
        line.qty = _number(raw.get('qty'), f'Quantity of {line.description}', 3,
                           Decimal('0.001'), Decimal('999999'))
        if may_edit:
            if raw.get('rate') not in (None, ''):
                line.rate = _number(raw['rate'], f'Price of {line.description}', 2)
            line.discount_percent = _number(
                raw.get('discount') or 0, 'Discount', 2, maximum=Decimal(100))
        if not business.gstin:
            line.gst_rate = ZERO
        tax = line_tax(line.qty, line.rate, line.discount_percent, line.gst_rate,
                       line.includes_tax, interstate)
        line.taxable, line.cgst, line.sgst, line.igst = tax.taxable, tax.cgst, tax.sgst, tax.igst
        line.total = tax.total
        lines.append(line)

    exact = sum(line.total for line in lines)
    total = exact.quantize(Decimal(1), rounding=ROUND_HALF_UP) if business.round_off else exact
    if total > MAX_AMOUNT * 100:
        raise BillingError('This bill is too large.')
    invoice = Invoice(
        customer=customer,
        customer_name=customer.name if customer else 'Walk-in customer',
        customer_phone=customer.phone if customer else '',
        customer_address=customer.address if customer else '',
        customer_gstin=customer.gstin if customer else '',
        customer_group=customer.group if customer else '',
        place_of_supply=place,
        seller={'name': business.name, 'address': business.address, 'phone': business.phone,
                'email': business.email, 'gstin': business.gstin, 'state': business.state,
                'payment_details': business.payment_details, 'terms': business.terms},
        taxable=sum(line.taxable for line in lines),
        cgst=sum(line.cgst for line in lines),
        sgst=sum(line.sgst for line in lines),
        igst=sum(line.igst for line in lines),
        round_off=total - exact,
        total=total,
        notes=str(data.get('notes') or '').strip()[:1000],
        created_by=user,
    )
    return invoice, lines


def add_months(day, months):
    index = day.year * 12 + day.month - 1 + months
    year, month = index // 12, index % 12 + 1
    return date(year, month, min(day.day, calendar.monthrange(year, month)[1]))


def split_amount(total, parts):
    """Equal whole-rupee parts; the last one takes the remainder."""
    each = Decimal(int(total / parts)).quantize(Decimal('0.01'))
    return [each] * (parts - 1) + [total - each * (parts - 1)]


def _schedule(data, total, paid, today):
    """Money paid now is one part, due today; the rest is split into instalments."""
    owed = total - paid
    if not owed:
        return [Instalment(due_date=today, amount=total)]
    first = today
    if data.get('due_date'):
        try:
            first = date.fromisoformat(str(data['due_date']))
        except ValueError:
            raise BillingError('Enter a valid due date.')
        if not today <= first <= today + timedelta(days=3660):
            raise BillingError('The due date cannot be in the past.')
    parts = int(_number(data.get('instalments') or 1, 'Instalments', 0, Decimal(1), Decimal(36)))
    if parts > 1 and owed < parts:
        raise BillingError('The amount left is too small to split into that many instalments.')
    rows = [Instalment(due_date=today, amount=paid)] if paid else []
    return rows + [Instalment(due_date=add_months(first, i), amount=amount)
                   for i, amount in enumerate(split_amount(owed, parts))]


@transaction.atomic
def create_bill(data, user, source='', external_id=''):
    try:
        token = uuid.UUID(str(data.get('token')))
    except ValueError:
        raise BillingError('Reload the page and try again.')
    today = timezone.localdate()
    year = financial_year(today)
    counter = _lock(year)

    existing = Invoice.objects.filter(token=token, created_by=user).first()
    if existing:
        return existing

    estimate = None
    if data.get('estimate'):
        estimate = Estimate.objects.filter(pk=_pk(data['estimate'], 'Estimate')).first()
        if estimate is None or estimate.invoice_id:
            raise BillingError('That estimate was not found or is already billed.')

    invoice, lines = price_bill(data, user)

    pay = data.get('pay')
    if pay == 'full':
        paid = invoice.total
    elif pay == 'part':
        paid = money(_number(data.get('amount'), 'Amount received', 2, Decimal('0.01')))
        if paid > invoice.total:
            raise BillingError('The amount received is more than the bill total.')
    elif pay == 'none':
        paid = ZERO
    else:
        raise BillingError('Choose how the bill is paid.')

    schedule = _schedule(data, invoice.total, paid, today)

    customer, owed = invoice.customer, invoice.total - paid
    if owed and customer is None:
        raise BillingError('Choose a customer before giving credit.')
    if owed and customer.credit_limit is not None:
        already = customer.outstanding
        if already + owed > customer.credit_limit:
            raise BillingError(
                f'{customer.name} already owes ₹{already} and has a credit limit of '
                f'₹{customer.credit_limit}. Take more payment or raise the limit.')

    counter.last += 1
    counter.save()
    invoice.number = f'{Business.load().prefix}/{year}/{counter.last:04d}'
    invoice.token = token
    invoice.source, invoice.external_id = source, external_id
    invoice.date = today
    invoice.save()
    for row in [*lines, *schedule]:
        row.invoice = invoice
        row.save()
    for line in lines:
        if line.product and line.product.track_stock:
            _move_stock(line.product, -line.qty, f'Sold on {invoice.number}', user, invoice)
    if paid:
        _add_payment(invoice, paid, data.get('method'), data.get('reference'), user)
    if estimate:
        estimate.invoice = invoice
        estimate.save(update_fields=['invoice'])
    log(user, f'Made {invoice.number} for ₹{invoice.total}' + (f' from {source}' if source else ''))
    webhooks.emit('bill.created', invoice)
    return invoice


def _move_stock(product, change, note, user, invoice=None, purchase=None):
    Product.objects.filter(pk=product.pk).update(stock=F('stock') + change)
    left = Product.objects.values_list('stock', flat=True).get(pk=product.pk)
    if change < 0 and left < 0 and not Business.load().allow_oversell:
        if left == change:
            raise BillingError(f'{product.name} is out of stock.')
        raise BillingError(f'Only {(left - change).normalize():f} {product.unit} of '
                           f'{product.name} in stock.')
    StockMovement.objects.create(
        product=product, change=change, note=note, created_by=user, invoice=invoice,
        purchase=purchase)
    product.stock = left
    webhooks.emit('stock.changed', product)


@transaction.atomic
def adjust_stock(product, change, note, user):
    lock()
    change = _number(change, 'Quantity', 3, minimum=-MAX_AMOUNT)
    if not change:
        raise BillingError('Enter a quantity other than zero.')
    note = (note or '').strip()[:120] or 'Stock updated'
    _move_stock(product, change, note, user)
    log(user, f'Stock of {product} changed by {change.normalize():f}: {note}')


def _refresh_paid(invoice):
    paid = invoice.payments.filter(voided=False).aggregate(s=Sum('amount'))['s'] or ZERO
    invoice.amount_paid = paid
    invoice.save(update_fields=['amount_paid'])


def _add_payment(invoice, amount, method, reference, user):
    if method not in Payment.Method.values:
        raise BillingError('Choose a payment method.')
    payment = Payment.objects.create(
        invoice=invoice, amount=amount, method=method, received_by=user,
        reference=str(reference or '').strip()[:60])
    _refresh_paid(invoice)
    webhooks.emit('payment.received', payment)
    return payment


@transaction.atomic
def take_payment(invoice_pk, amount, method, reference, user):
    lock()
    invoice = Invoice.objects.get(pk=invoice_pk)
    if invoice.cancelled:
        raise BillingError('This bill is cancelled.')
    amount = money(_number(amount, 'Amount', 2, Decimal('0.01')))
    if amount > invoice.balance:
        raise BillingError(f'Only ₹{invoice.balance} is left to pay on this bill.')
    payment = _add_payment(invoice, amount, method, reference, user)
    log(user, f'Received ₹{amount} on {invoice.number}')
    return payment


@transaction.atomic
def void_payment(payment_pk, user):
    lock()
    payment = Payment.objects.select_related('invoice').get(pk=payment_pk)
    if payment.voided:
        return payment
    payment.voided = True
    payment.save(update_fields=['voided'])
    _refresh_paid(payment.invoice)
    log(user, f'Voided a payment of ₹{payment.amount} on {payment.invoice.number}')
    webhooks.emit('payment.voided', payment)
    return payment


@transaction.atomic
def cancel_bill(invoice_pk, reason, user):
    """Keep the bill and its number, return its stock and void its payments."""
    lock()
    invoice = Invoice.objects.get(pk=invoice_pk)
    if invoice.cancelled:
        raise BillingError('This bill is already cancelled.')
    reason = (reason or '').strip()[:200]
    if not reason:
        raise BillingError('Give a reason for cancelling.')
    invoice.cancelled, invoice.cancel_reason = True, reason
    invoice.save(update_fields=['cancelled', 'cancel_reason'])
    invoice.payments.update(voided=True)
    _refresh_paid(invoice)
    # Return only what this bill took, even if stock tracking was changed since.
    for move in list(invoice.stock_moves.select_related('product')):
        _move_stock(move.product, -move.change, f'Cancelled {invoice.number}', user, invoice)
    log(user, f'Cancelled {invoice.number}: {reason}')
    webhooks.emit('bill.cancelled', invoice)
    return invoice


@transaction.atomic
def create_estimate(data, user):
    invoice, lines = price_bill(data, user)
    today = timezone.localdate()
    estimate = Estimate.objects.create(
        date=today, valid_until=today + timedelta(days=Business.load().estimate_days),
        customer=invoice.customer, customer_name=invoice.customer_name,
        place_of_supply=invoice.place_of_supply, taxable=invoice.taxable, tax=invoice.tax,
        round_off=invoice.round_off, total=invoice.total, notes=invoice.notes, created_by=user,
        lines=[{
            'product': line.product_id, 'description': line.description, 'hsn': line.hsn,
            'unit': line.unit, 'qty': f'{line.qty.normalize():f}', 'rate': str(line.rate),
            'discount': f'{line.discount_percent.normalize():f}',
            'gst_rate': f'{line.gst_rate.normalize():f}', 'price_includes_tax': line.includes_tax,
            'taxable': str(line.taxable), 'total': str(line.total)} for line in lines])
    log(user, f'Made {estimate.number} for ₹{estimate.total}')
    return estimate


@transaction.atomic
def create_purchase(purchase, rows, user):
    """Save goods bought from a supplier: adds stock and updates cost prices."""
    lock()
    if not rows:
        raise BillingError('Add at least one item.')
    lines = []
    for row in rows:
        net = money(row['qty'] * row['cost'])
        lines.append((net, money(net * row['gst_rate'] / 100), row))
    purchase.taxable = sum(net for net, _, _ in lines)
    purchase.tax = sum(tax for _, tax, _ in lines)
    purchase.total = purchase.taxable + purchase.tax
    if purchase.amount_paid > purchase.total:
        raise BillingError(f'The purchase total is only ₹{purchase.total}.')
    purchase.created_by = user
    purchase.save()
    for net, tax, row in lines:
        product = row['product']
        PurchaseLine.objects.create(
            purchase=purchase, product=product, qty=row['qty'], cost=row['cost'],
            gst_rate=row['gst_rate'], total=net + tax)
        Product.objects.filter(pk=product.pk).update(cost=row['cost'])
        if product.track_stock:
            _move_stock(product, row['qty'], f'Bought, {purchase}', user, purchase=purchase)
    log(user, f'Added {purchase} from {purchase.supplier} for ₹{purchase.total}')
    return purchase


@transaction.atomic
def pay_supplier(purchase_pk, amount, user):
    lock()
    purchase = Purchase.objects.get(pk=purchase_pk)
    amount = money(_number(amount, 'Amount', 2, Decimal('0.01')))
    if amount > purchase.balance:
        raise BillingError(f'Only ₹{purchase.balance} is left to pay.')
    purchase.amount_paid += amount
    purchase.save(update_fields=['amount_paid'])
    log(user, f'Paid ₹{amount} to {purchase.supplier} on {purchase}')


@transaction.atomic
def cancel_purchase(purchase_pk, user):
    lock()
    purchase = Purchase.objects.get(pk=purchase_pk)
    if purchase.cancelled:
        raise BillingError('This purchase is already cancelled.')
    purchase.cancelled = True
    purchase.save(update_fields=['cancelled'])
    for move in list(purchase.stock_moves.select_related('product')):
        _move_stock(move.product, -move.change, f'Cancelled {purchase}', user, purchase=purchase)
    log(user, f'Cancelled {purchase} from {purchase.supplier}')
