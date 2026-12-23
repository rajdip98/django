import csv
import json
import uuid
from datetime import timedelta
from functools import wraps
from urllib.parse import quote, urlencode

import segno
from django.contrib import messages
from django.contrib.auth import get_user_model, login, update_session_auth_hash
from django.contrib.auth.decorators import login_required
from django.contrib.auth.forms import SetPasswordForm
from django.contrib.auth.views import LoginView
from django.core.exceptions import PermissionDenied
from django.core.paginator import Paginator
from django.db import transaction
from django.db.models import Count, DecimalField, ExpressionWrapper, F, Q, Sum
from django.http import Http404, HttpResponse, JsonResponse
from django.shortcuts import get_object_or_404, redirect, render
from django.templatetags.static import static
from django.utils import timezone
from django.utils.formats import date_format
from django.views.decorators.http import require_POST

from . import services
from .forms import (
    BusinessForm, CustomerForm, PeriodForm, ProductForm, SetupForm, StaffForm,
)
from .gst import GST_RATES, STATES, indian_number
from .models import (
    Business, Category, Customer, Estimate, Expense, Invoice, InvoiceLine, Payment, Product, Purchase,
)
from .services import BillingError

User = get_user_model()
TOTALS = {name: Sum(name) for name in ('taxable', 'cgst', 'sgst', 'igst', 'total')}


def owner_required(view):
    @wraps(view)
    @login_required
    def wrapped(request, *args, **kwargs):
        if not request.user.is_superuser:
            raise PermissionDenied
        return view(request, *args, **kwargs)
    return wrapped


def page_of(request, rows, size=50):
    return Paginator(rows, size).get_page(request.GET.get('page'))


# Signing in and first run

def setup(request):
    """Create the owner's account. Only works while there are no accounts."""
    if User.objects.exists():
        return redirect('billing:home')
    form = SetupForm(request.POST or None)
    if form.is_valid():
        with transaction.atomic():
            user = form.save(commit=False)
            user.is_superuser = user.is_staff = True
            user.save()
            business = Business.load()
            business.name = form.cleaned_data['business_name']
            business.type = form.cleaned_data['business_type']
            business.save()
        login(request, user)
        messages.success(request, 'Your account is ready. Now add your address, state and GSTIN.')
        return redirect('billing:settings')
    return render(request, 'billing/setup.html', {'form': form})


class Login(LoginView):
    template_name = 'billing/login.html'
    redirect_authenticated_user = True

    def dispatch(self, request, *args, **kwargs):
        if not User.objects.exists():
            return redirect('billing:setup')
        return super().dispatch(request, *args, **kwargs)


def manifest(request):
    """Lets Chromium offer "Install app"."""
    return JsonResponse({
        'name': f'{Business.load().name} Billing', 'short_name': 'Billing',
        'start_url': '/', 'scope': '/', 'display': 'standalone',
        'background_color': '#f4f6f5', 'theme_color': '#12372f',
        'icons': [{'src': static(f'billing/icon-{size}.png'), 'type': 'image/png',
                   'sizes': f'{size}x{size}', 'purpose': 'any'} for size in (192, 512)],
    }, content_type='application/manifest+json')


def service_worker(request):
    return render(request, 'billing/sw.js', content_type='text/javascript')


# Home

@login_required
def home(request):
    if not request.user.is_superuser:
        return redirect('billing:bill_new')
    today = timezone.localdate()
    live = Invoice.objects.filter(cancelled=False)
    owing = _owing()
    return render(request, 'billing/home.html', {
        'sales': live.filter(date=today).aggregate(total=Sum('total'), count=Count('pk')),
        'month': live.filter(date__gte=today.replace(day=1)).aggregate(total=Sum('total')),
        'received': Payment.objects.filter(voided=False, date=today).aggregate(total=Sum('amount')),
        'owed': sum(i.balance for i in owing),
        'overdue': sum(i.overdue_amount for i in owing),
        'low': Product.objects.filter(active=True, track_stock=True, stock__lte=F('low_stock')),
        'recent': Invoice.objects.prefetch_related('instalments')[:8],
        'has_items': Product.objects.exists(),
    })


# Bills

@login_required
def bill_list(request):
    bills = Invoice.objects.prefetch_related('instalments')
    q, show = request.GET.get('q', '').strip(), request.GET.get('show', '')
    if q:
        bills = bills.filter(Q(number__icontains=q) | Q(customer_name__icontains=q)
                             | Q(customer_phone__icontains=q))
    if show == 'open':
        bills = bills.filter(cancelled=False, amount_paid__lt=F('total'))
    elif show == 'paid':
        bills = bills.filter(cancelled=False, amount_paid__gte=F('total'))
    elif show == 'cancelled':
        bills = bills.filter(cancelled=True)
    return render(request, 'billing/bill_list.html',
                  {'page': page_of(request, bills), 'q': q, 'show': show})


@login_required
def bill_new(request):
    business = Business.load()
    profile = business.labels
    estimate = None
    if request.GET.get('estimate', '').isdigit():
        estimate = Estimate.objects.filter(pk=request.GET['estimate'], invoice=None).first()
    customers = [
        {'id': c.pk, 'name': c.name, 'phone': c.phone, 'group': c.group, 'state': c.state,
         'gstin': c.gstin} for c in Customer.objects.all()]
    items = [
        {'id': p.pk, 'name': p.name, 'code': p.code or '', 'price': str(p.price), 'unit': p.unit,
         'category': p.category_id, 'stock': f'{p.stock.normalize():f}' if p.track_stock else None}
        for p in Product.objects.filter(active=True)]
    return render(request, 'billing/bill_new.html', {
        'states': STATES,
        'estimate': estimate,
        'categories': Category.objects.filter(product__active=True).distinct(),
        'methods': Payment.Method.choices,
        'setup': {
            'token': str(uuid.uuid4()), 'items': items, 'customers': customers,
            'customer': str(estimate.customer_id or '') if estimate else request.GET.get('customer', ''),
            'estimate': estimate and {'id': estimate.pk, 'lines': estimate.lines,
                                      'place': estimate.place_of_supply, 'notes': estimate.notes},
            'canEdit': services.can_edit_prices(request.user, business),
            'gst': bool(business.gstin), 'rates': [str(r) for r in GST_RATES],
            'state': business.state, 'pay': profile['pay'],
            # A counter sale is supplied at the shop, wherever the buyer lives.
            'useCustomerState': business.type != Business.Type.RETAIL,
        },
        'due': timezone.localdate() + timedelta(days=profile['due_days']),
        'today': timezone.localdate(),
    })


def _json_api(view):
    """POST JSON in, JSON out; a BillingError becomes a message for the user."""
    @wraps(view)
    @login_required
    @require_POST
    def wrapped(request):
        try:
            data = json.loads(request.body)
            if not isinstance(data, dict):
                raise ValueError
        except ValueError:
            return JsonResponse({'error': 'The request could not be read.'}, status=400)
        try:
            return JsonResponse(view(request, data))
        except BillingError as error:
            return JsonResponse({'error': str(error)}, status=400)
    return wrapped


@_json_api
def bill_quote(request, data):
    invoice, lines = services.price_bill(data, request.user)
    result = {name: indian_number(getattr(invoice, name))
              for name in ('taxable', 'cgst', 'sgst', 'igst', 'round_off', 'total')}
    return {**result, 'lines': [indian_number(line.total) for line in lines]}


@_json_api
def bill_create(request, data):
    invoice = services.create_bill(data, request.user)
    return {'url': f'/bills/{invoice.pk}/?new=1'}


@login_required
def bill_detail(request, pk):
    bill = get_object_or_404(Invoice, pk=pk)
    return render(request, 'billing/bill_detail.html', {
        'bill': bill, 'lines': bill.lines.all(), 'schedule': bill.schedule(),
        'payments': bill.payments.select_related('received_by'),
        'methods': Payment.Method.choices, 'is_new': 'new' in request.GET,
    })


def _upi_qr(bill, business):
    if not business.upi_id or bill.balance <= 0:
        return ''
    link = 'upi://pay?' + urlencode({
        'pa': business.upi_id, 'pn': business.name, 'am': f'{bill.balance:.2f}', 'cu': 'INR',
        'tn': bill.number}, quote_via=quote)
    return segno.make(link, error='m').svg_data_uri(scale=3)


@login_required
def bill_print(request, pk, paper):
    if paper not in ('a4', 'thermal'):
        raise Http404
    bill = get_object_or_404(Invoice, pk=pk)
    lines = list(bill.lines.all())
    by_rate = {}
    for line in lines:
        row = by_rate.setdefault((line.hsn, line.gst_rate), {
            'hsn': line.hsn, 'rate': line.gst_rate, 'half': line.gst_rate / 2,
            'taxable': 0, 'cgst': 0, 'sgst': 0, 'igst': 0})
        for name in ('taxable', 'cgst', 'sgst', 'igst'):
            row[name] += getattr(line, name)
    return render(request, f'billing/print_{paper}.html', {
        'bill': bill, 'lines': lines, 'upi_qr': _upi_qr(bill, Business.load()), 'tax_rows': by_rate.values(),
        'schedule': bill.schedule(), 'has_discount': any(l.discount_percent for l in lines),
        'payments': bill.payments.filter(voided=False)})


@login_required
@require_POST
def bill_pay(request, pk):
    get_object_or_404(Invoice, pk=pk)
    try:
        services.take_payment(pk, request.POST.get('amount'), request.POST.get('method'),
                              request.POST.get('reference'), request.user)
        messages.success(request, 'Payment saved.')
    except BillingError as error:
        messages.error(request, str(error))
    return redirect('billing:bill_detail', pk=pk)


@owner_required
@require_POST
def bill_cancel(request, pk):
    get_object_or_404(Invoice, pk=pk)
    try:
        services.cancel_bill(pk, request.POST.get('reason'), request.user)
        messages.success(request, 'Bill cancelled. Its stock is back and its payments are void.')
    except BillingError as error:
        messages.error(request, str(error))
    return redirect('billing:bill_detail', pk=pk)


@login_required
def payment_receipt(request, pk):
    payment = get_object_or_404(Payment.objects.select_related('invoice'), pk=pk)
    return render(request, 'billing/print_receipt.html',
                  {'payment': payment, 'bill': payment.invoice})


@owner_required
@require_POST
def payment_void(request, pk):
    get_object_or_404(Payment, pk=pk)
    payment = services.void_payment(pk, request.user)
    messages.success(request, 'Payment voided. The amount is owed again.')
    return redirect('billing:bill_detail', pk=payment.invoice_id)


def _owing():
    return list(Invoice.objects.filter(cancelled=False, amount_paid__lt=F('total'))
                .prefetch_related('instalments').order_by('pk'))


def _whatsapp_link(bill, due, business):
    digits = ''.join(ch for ch in bill.customer_phone if ch.isdigit()).lstrip('0')
    if len(digits) == 10:
        digits = '91' + digits
    if len(digits) < 11:
        return ''
    text = (f'Dear {bill.customer_name}, ₹{indian_number(due["left"])} is due on '
            f'{date_format(due["due_date"], "j M Y")} for {bill.number}. '
            f'Please ignore this if already paid. {business.name}')
    return f'https://wa.me/{digits}?text={quote(text)}'


@login_required
def dues(request):
    business, rows = Business.load(), []
    for bill in _owing():
        due = bill.next_due
        rows.append({'bill': bill, 'due': due, 'overdue': bill.overdue_amount,
                     'whatsapp': _whatsapp_link(bill, due, business)})
    rows.sort(key=lambda row: row['due']['due_date'])
    return render(request, 'billing/dues.html', {
        'rows': rows, 'owed': sum(r['bill'].balance for r in rows),
        'overdue': sum(r['overdue'] for r in rows)})


# Customers

@login_required
def customer_list(request):
    customers, q = Customer.objects.all(), request.GET.get('q', '').strip()
    if q:
        customers = customers.filter(Q(name__icontains=q) | Q(phone__icontains=q)
                                     | Q(group__icontains=q) | Q(gstin__icontains=q))
    return render(request, 'billing/customer_list.html', {'page': page_of(request, customers), 'q': q})


@login_required
def customer_detail(request, pk):
    customer = get_object_or_404(Customer, pk=pk)
    bills = customer.invoices.prefetch_related('instalments')
    return render(request, 'billing/customer_detail.html', {
        'customer': customer, 'page': page_of(request, bills),
        'billed': bills.filter(cancelled=False).aggregate(s=Sum('total'))['s']})


@login_required
def customer_edit(request, pk=None):
    customer = get_object_or_404(Customer, pk=pk) if pk else None
    form = CustomerForm(request.POST or None, instance=customer, user=request.user,
                        business=Business.load())
    if form.is_valid():
        return redirect('billing:customer_detail', pk=form.save().pk)
    label = Business.load().labels['customer'].lower()
    return render(request, 'billing/form.html', {
        'form': form, 'title': f'Edit {customer}' if customer else f'Add {label}'})


@_json_api
def customer_quick(request, data):
    name = str(data.get('name') or '').strip()[:120]
    if not name:
        raise BillingError('Enter a name.')
    c = Customer.objects.create(name=name, phone=str(data.get('phone') or '').strip()[:20])
    return {'id': c.pk, 'name': c.name, 'phone': c.phone, 'group': '', 'state': '', 'gstin': ''}


# Items and stock

@owner_required
def product_list(request):
    products, q = Product.objects.all(), request.GET.get('q', '').strip()
    if q:
        products = products.filter(Q(name__icontains=q) | Q(code__icontains=q) | Q(hsn__startswith=q))
    if request.GET.get('show') == 'low':
        products = products.filter(active=True, track_stock=True, stock__lte=F('low_stock'))
    return render(request, 'billing/product_list.html',
                  {'page': page_of(request, products), 'q': q, 'show': request.GET.get('show', '')})


@owner_required
def product_edit(request, pk=None):
    product = get_object_or_404(Product, pk=pk) if pk else None
    kind = Business.load().labels['kind']
    initial = {} if product else {
        'kind': kind, 'track_stock': kind == 'goods', 'unit': 'pcs' if kind == 'goods' else 'nos'}
    form = ProductForm(request.POST or None, instance=product, initial=initial)
    if form.is_valid():
        with transaction.atomic():
            saved = form.save()
            if form.changed_data:
                services.log(request.user, f'{"Changed" if product else "Added"} item {saved}: '
                             f'₹{saved.price}, GST {saved.gst_rate.normalize():f}%')
            opening = form.cleaned_data.get('opening_stock')
            if opening and saved.track_stock:
                services.adjust_stock(saved, opening, 'Opening stock', request.user)
        messages.success(request, f'{saved} saved.')
        return redirect('billing:product_list')
    return render(request, 'billing/product_form.html', {
        'form': form, 'product': product,
        'movements': product.movements.select_related('created_by')[:20] if product else []})


@owner_required
@require_POST
def product_stock(request, pk):
    product = get_object_or_404(Product, pk=pk, track_stock=True)
    try:
        services.adjust_stock(product, request.POST.get('change'), request.POST.get('note'),
                              request.user)
        messages.success(request, 'Stock updated.')
    except BillingError as error:
        messages.error(request, str(error))
    return redirect('billing:product_edit', pk=pk)


# Reports

def _period(request):
    today = timezone.localdate()
    form = PeriodForm(request.GET if 'start' in request.GET else
                      {'start': today.replace(day=1), 'end': today})
    if form.is_valid():
        return form, form.cleaned_data['start'], form.cleaned_data['end']
    return form, today.replace(day=1), today


@owner_required
def reports(request):
    form, start, end = _period(request)
    bills = Invoice.objects.filter(cancelled=False, date__range=(start, end))
    lines = InvoiceLine.objects.filter(invoice__in=bills)
    methods = dict(Payment.Method.choices)
    received = (Payment.objects.filter(voided=False, date__range=(start, end))
                .values('method').annotate(total=Sum('amount')).order_by('-total'))
    sold_cost = lines.aggregate(s=Sum(ExpressionWrapper(
        F('qty') * F('cost'), DecimalField(max_digits=20, decimal_places=2))))['s'] or 0
    spent = Expense.objects.filter(date__range=(start, end)).aggregate(s=Sum('amount'))['s'] or 0
    bought = Purchase.objects.filter(cancelled=False, date__range=(start, end)).aggregate(
        total=Sum('total'), tax=Sum('tax'))
    total = bills.aggregate(**TOTALS, count=Count('pk'), paid=Sum('amount_paid'))
    return render(request, 'billing/reports.html', {
        'form': form, 'start': start, 'end': end, 'sum': total,
        'unpaid': (total['total'] or 0) - (total['paid'] or 0),
        'sold_cost': sold_cost, 'spent': spent, 'bought': bought,
        'profit': (total['taxable'] or 0) - sold_cost - spent,
        'no_cost': lines.filter(cost=0).values('description').distinct().count(),
        'stock_value': sum((p.stock * p.cost for p in Product.objects.filter(
            track_stock=True, stock__gt=0)), 0),
        'tax': sum(total[name] or 0 for name in ('cgst', 'sgst', 'igst')),
        'days': bills.order_by().values('date').annotate(count=Count('pk'), **TOTALS).order_by('-date'),
        'months': bills.order_by().values('date__year', 'date__month')
                       .annotate(count=Count('pk'), **TOTALS).order_by('-date__year', '-date__month'),
        'rates': lines.order_by().values('gst_rate').annotate(**TOTALS).order_by('gst_rate'),
        'items': lines.order_by().values('description')
                      .annotate(qty=Sum('qty'), total=Sum('total')).order_by('-total')[:10],
        'received': [{'method': methods[r['method']], 'total': r['total']} for r in received],
        'received_total': sum(r['total'] for r in received),
    })


def _safe_cell(value):
    """Stop spreadsheets running text such as =CMD() as a formula."""
    return f"'{value}" if value and value[0] in '=+-@\t\r' else value


@owner_required
def reports_export(request):
    _, start, end = _period(request)
    response = HttpResponse(content_type='text/csv; charset=utf-8')
    response['Content-Disposition'] = f'attachment; filename="bills-{start}-to-{end}.csv"'
    response.write('\ufeff')  # Excel needs this to read names in Indian scripts
    out = csv.writer(response)
    out.writerow(['Bill number', 'Date', 'Status', 'Customer', 'GSTIN', 'Place of supply',
                  'HSN/SAC', 'Description', 'Quantity', 'GST %', 'Taxable value', 'CGST',
                  'SGST/UTGST', 'IGST', 'Line total', 'Bill total'])
    lines = (InvoiceLine.objects.filter(invoice__date__range=(start, end))
             .select_related('invoice').order_by('invoice_id', 'pk'))
    for line in lines:
        bill = line.invoice
        out.writerow([
            bill.number, bill.date, 'Cancelled' if bill.cancelled else 'Issued',
            _safe_cell(bill.customer_name), bill.customer_gstin,
            f'{bill.place_of_supply}-{bill.get_place_of_supply_display()}', line.hsn,
            _safe_cell(line.description), line.qty, line.gst_rate, line.taxable, line.cgst,
            line.sgst, line.igst, line.total, bill.total])
    return response


# Settings and staff

@owner_required
def business_settings(request):
    form = BusinessForm(request.POST or None, request.FILES or None, instance=Business.load())
    if form.is_valid():
        form.save()
        services.log(request.user, 'Changed the settings')
        messages.success(request, 'Settings saved. They apply to new bills.')
        return redirect('billing:settings')
    return render(request, 'billing/settings.html', {'form': form})


@owner_required
def staff(request):
    form = StaffForm(request.POST or None)
    if form.is_valid():
        user = form.save()
        services.log(request.user, f'Added {user.username} to staff')
        messages.success(request, f'{user.username} can now sign in.')
        return redirect('billing:staff')
    return render(request, 'billing/staff.html',
                  {'form': form, 'people': User.objects.order_by('-is_superuser', 'username')})


@owner_required
@require_POST
def staff_toggle(request, pk):
    person = get_object_or_404(User, pk=pk)
    if person == request.user:
        messages.error(request, 'You cannot turn off your own account.')
    else:
        person.is_active = not person.is_active
        person.save(update_fields=['is_active'])
        services.log(request.user, f'Turned {"on" if person.is_active else "off"} the account {person}')
        messages.success(request, f'{person} can {"now" if person.is_active else "no longer"} sign in.')
    return redirect('billing:staff')


@owner_required
def staff_password(request, pk):
    person = get_object_or_404(User, pk=pk)
    form = SetPasswordForm(person, request.POST or None)
    if form.is_valid():
        form.save()
        services.log(request.user, f'Changed the password of {person}')
        if person == request.user:
            update_session_auth_hash(request, person)
        messages.success(request, f'New password saved for {person}.')
        return redirect('billing:staff')
    return render(request, 'billing/form.html', {'form': form, 'title': f'New password for {person}'})
