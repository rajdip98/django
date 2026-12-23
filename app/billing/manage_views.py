"""Owner pages beyond billing itself, plus estimates and payments."""
import csv
import os
import secrets
import sqlite3
import tempfile
from contextlib import closing

from django.contrib import messages
from django.contrib.auth.decorators import login_required
from django.db import connection
from django.db.models import Count, Q
from django.http import HttpResponse, JsonResponse
from django.shortcuts import get_object_or_404, redirect, render
from django.urls import reverse
from django.utils import timezone
from django.utils.formats import date_format
from django.views.decorators.http import require_POST

from . import api, records, services, webhooks
from .forms import (
    ApiKeyForm, CategoryForm, ExpenseForm, ImportForm, PurchaseForm, PurchaseLines, SupplierForm,
    WebhookForm,
)
from .models import (
    Activity, ApiKey, Business, Category, Customer, Estimate, Expense, Payment, Product,
    Purchase, StockMovement, Supplier, Webhook, WebhookDelivery,
)
from .services import BillingError
from .templatetags.billing import inr
from .views import _json_api, _safe_cell, owner_required, page_of


def cell(text, url='', css=''):
    return {'text': text, 'url': url, 'css': css}


def rupees(amount):
    return cell(inr(amount), css='n')


def day(value):
    return cell(date_format(value, 'j M Y'))


def table(request, title, headers, rows, make_row, **extra):
    """One layout for every plain list. A header ending in ">" is right aligned."""
    page = page_of(request, rows)
    return render(request, 'billing/table.html', {
        'title': title, 'page': page, 'rows': [make_row(row) for row in page],
        'headers': [{'text': h.rstrip('>'), 'css': 'n' if h.endswith('>') else ''} for h in headers],
        'q': request.GET.get('q', '').strip(), 'show': '', **extra})


def edit(request, form, title, done, **extra):
    if form.is_valid():
        form.save()
        messages.success(request, 'Saved.')
        return redirect(done)
    return render(request, 'billing/form.html', {'form': form, 'title': title, **extra})


def attempt(request, action, success):
    try:
        action()
        messages.success(request, success)
    except BillingError as error:
        messages.error(request, str(error))


@owner_required
def manage(request):
    return render(request, 'billing/manage.html', {
        'failed': WebhookDelivery.objects.filter(delivered=False, next_try=None).count()})


# Estimates

@login_required
def estimate_list(request):
    rows, q = Estimate.objects.all(), request.GET.get('q', '').strip()
    if q:
        rows = rows.filter(customer_name__icontains=q)
    return table(
        request, 'Estimates', ['Number', 'Date', 'Customer', 'Valid until', 'Total>', 'Status'], rows,
        lambda e: [cell(e.number, reverse('billing:estimate_detail', args=[e.pk])), day(e.date),
                   cell(e.customer_name), day(e.valid_until), rupees(e.total), cell(e.status)],
        search='Customer name', empty='No estimates yet. Fill in a new bill, then save it as an estimate.')


@_json_api
def estimate_create(request, data):
    estimate = services.create_estimate(data, request.user)
    return {'url': reverse('billing:estimate_detail', args=[estimate.pk])}


@login_required
def estimate_detail(request, pk):
    estimate = get_object_or_404(Estimate, pk=pk)
    can_bill = (estimate.created_by == request.user
                or services.can_edit_prices(request.user, Business.load()))
    return render(request, 'billing/estimate_detail.html', {'estimate': estimate, 'can_bill': can_bill})


@login_required
def estimate_print(request, pk):
    return render(request, 'billing/print_estimate.html', {'estimate': get_object_or_404(Estimate, pk=pk)})


# Payments and statements

@login_required
def payment_list(request):
    rows, q = Payment.objects.select_related('invoice', 'received_by').order_by('-pk'), ''
    if not request.user.is_superuser:
        rows = rows.filter(received_by=request.user)
    q = request.GET.get('q', '').strip()
    if q:
        rows = rows.filter(Q(invoice__number__icontains=q) | Q(invoice__customer_name__icontains=q)
                           | Q(reference__icontains=q))
    return table(
        request, 'Payments', ['Receipt', 'Date', 'Bill', 'From', 'Paid by', 'Reference', 'Amount>', ''],
        rows, lambda p: [
            cell(f'R{p.pk}', reverse('billing:payment_receipt', args=[p.pk])), day(p.date),
            cell(p.invoice.number, reverse('billing:bill_detail', args=[p.invoice_id])),
            cell(p.invoice.customer_name), cell(p.get_method_display()), cell(p.reference),
            rupees(p.amount), cell('Void' if p.voided else '')],
        search='Bill, name or reference', empty='No payments yet.')


@login_required
def customer_statement(request, pk):
    customer = get_object_or_404(Customer, pk=pk)
    rows = [(b.date, 0, b.pk, b.number, b.total, 0) for b in customer.invoices.filter(cancelled=False)]
    rows += [(p.date, 1, p.pk, f'Payment R{p.pk}, {p.get_method_display()}', 0, p.amount)
             for p in Payment.objects.filter(invoice__customer=customer, voided=False)]
    balance, lines = 0, []
    for date, _, _, text, billed, paid in sorted(rows):
        balance += billed - paid
        lines.append({'date': date, 'text': text, 'billed': billed, 'paid': paid, 'balance': balance})
    return render(request, 'billing/print_statement.html',
                  {'customer': customer, 'lines': lines, 'balance': balance})


# Categories, stock, suppliers, purchases and expenses

@owner_required
def category_list(request):
    return table(
        request, 'Categories', ['Name', 'Items>'],
        Category.objects.annotate(count=Count('product')).order_by('name'),
        lambda c: [cell(c.name, reverse('billing:category_edit', args=[c.pk])), cell(c.count, css='n')],
        add=reverse('billing:category_new'), add_label='Add category',
        empty='No categories yet. Use them to group items on the billing screen.')


@owner_required
def category_edit(request, pk=None):
    category = get_object_or_404(Category, pk=pk) if pk else None
    return edit(request, CategoryForm(request.POST or None, instance=category),
                f'Edit {category}' if category else 'Add category', 'billing:category_list',
                delete=reverse('billing:category_delete', args=[pk]) if pk else '')


@owner_required
@require_POST
def category_delete(request, pk):
    get_object_or_404(Category, pk=pk).delete()
    messages.success(request, 'Category deleted. Its items are kept.')
    return redirect('billing:category_list')


@owner_required
def stock_history(request):
    rows, q = StockMovement.objects.select_related('product', 'created_by'), request.GET.get('q', '').strip()
    if q:
        rows = rows.filter(Q(product__name__icontains=q) | Q(note__icontains=q))
    return table(
        request, 'Stock history', ['When', 'Item', 'Why', 'By', 'Change>'], rows,
        lambda m: [cell(date_format(timezone.localtime(m.created_at), 'j M Y, H:i')),
                   cell(m.product.name, reverse('billing:product_edit', args=[m.product_id])),
                   cell(m.note), cell(m.created_by),
                   cell(f'{"+" if m.change > 0 else ""}{m.change.normalize():f}', css='n')],
        search='Item or reason', empty='No stock has moved yet.')


@owner_required
def supplier_list(request):
    rows, q = Supplier.objects.prefetch_related('purchases'), request.GET.get('q', '').strip()
    if q:
        rows = rows.filter(Q(name__icontains=q) | Q(phone__icontains=q) | Q(gstin__icontains=q))
    return table(
        request, 'Suppliers', ['Name', 'Phone', 'GSTIN', 'You owe>'], rows,
        lambda s: [cell(s.name, reverse('billing:supplier_edit', args=[s.pk])), cell(s.phone),
                   cell(s.gstin), rupees(sum(p.balance for p in s.purchases.all()))],
        search='Name, phone or GSTIN', add=reverse('billing:supplier_new'), add_label='Add supplier',
        empty='No suppliers yet.')


@owner_required
def supplier_edit(request, pk=None):
    supplier = get_object_or_404(Supplier, pk=pk) if pk else None
    return edit(request, SupplierForm(request.POST or None, instance=supplier),
                f'Edit {supplier}' if supplier else 'Add supplier', 'billing:supplier_list')


@owner_required
def purchase_list(request):
    rows, q = Purchase.objects.select_related('supplier'), request.GET.get('q', '').strip()
    if q:
        rows = rows.filter(Q(supplier__name__icontains=q) | Q(supplier_bill__icontains=q))
    return table(
        request, 'Purchases', ['Number', 'Date', 'Supplier', 'Their bill', 'Total>', 'You owe>', ''], rows,
        lambda p: [cell(p.pk, reverse('billing:purchase_detail', args=[p.pk])), day(p.date),
                   cell(p.supplier), cell(p.supplier_bill), rupees(p.total), rupees(p.balance),
                   cell('Cancelled' if p.cancelled else '')],
        search='Supplier or bill number', add=reverse('billing:purchase_new'),
        add_label='Add purchase', empty='No purchases yet. Adding one puts the goods into stock.')


@owner_required
def purchase_new(request):
    form = PurchaseForm(request.POST or None)
    lines = PurchaseLines(request.POST or None, prefix='lines')
    if request.method == 'POST' and form.is_valid() and lines.is_valid():
        try:
            purchase = services.create_purchase(
                form.save(commit=False), [row for row in lines.cleaned_data if row], request.user)
            messages.success(request, 'Purchase saved and stock updated.')
            return redirect('billing:purchase_detail', pk=purchase.pk)
        except BillingError as error:
            form.add_error(None, str(error))
    return render(request, 'billing/purchase_form.html', {'form': form, 'lines': lines})


@owner_required
def purchase_detail(request, pk):
    purchase = get_object_or_404(Purchase.objects.select_related('supplier'), pk=pk)
    return render(request, 'billing/purchase_detail.html',
                  {'purchase': purchase, 'lines': purchase.lines.select_related('product')})


@owner_required
@require_POST
def purchase_pay(request, pk):
    get_object_or_404(Purchase, pk=pk)
    attempt(request, lambda: services.pay_supplier(pk, request.POST.get('amount'), request.user),
            'Payment saved.')
    return redirect('billing:purchase_detail', pk=pk)


@owner_required
@require_POST
def purchase_cancel(request, pk):
    get_object_or_404(Purchase, pk=pk)
    attempt(request, lambda: services.cancel_purchase(pk, request.user),
            'Purchase cancelled and its stock taken back out.')
    return redirect('billing:purchase_detail', pk=pk)


@owner_required
def expense_list(request):
    rows, q = Expense.objects.all(), request.GET.get('q', '').strip()
    if q:
        rows = rows.filter(description__icontains=q)
    return table(
        request, 'Expenses', ['Description', 'Date', 'Type', 'Paid by', 'Amount>'], rows,
        lambda e: [cell(e.description, reverse('billing:expense_edit', args=[e.pk])), day(e.date),
                   cell(e.get_kind_display()), cell(e.get_method_display()), rupees(e.amount)],
        search='Description', add=reverse('billing:expense_new'), add_label='Add expense',
        empty='No expenses yet. Record rent, salaries and other costs to see your profit.')


@owner_required
def expense_edit(request, pk=None):
    expense = get_object_or_404(Expense, pk=pk) if pk else Expense(created_by=request.user)
    return edit(request, ExpenseForm(request.POST or None, instance=expense),
                'Edit expense' if pk else 'Add expense', 'billing:expense_list',
                delete=reverse('billing:expense_delete', args=[pk]) if pk else '')


@owner_required
@require_POST
def expense_delete(request, pk):
    expense = get_object_or_404(Expense, pk=pk)
    services.log(request.user, f'Deleted expense {expense} of ₹{expense.amount}')
    expense.delete()
    messages.success(request, 'Expense deleted.')
    return redirect('billing:expense_list')


# Activity and data

@owner_required
def activity(request):
    rows, q = Activity.objects.select_related('user'), request.GET.get('q', '').strip()
    if q:
        rows = rows.filter(Q(text__icontains=q) | Q(user__username__icontains=q))
    return table(
        request, 'Activity', ['When', 'Who', 'What'], rows,
        lambda a: [cell(date_format(timezone.localtime(a.at), 'j M Y, H:i')), cell(a.user or ''),
                   cell(a.text)],
        search='Person or action', empty='Nothing has happened yet.')


@owner_required
def data(request):
    form = ImportForm(request.POST or None, request.FILES or None)
    if form.is_valid():
        kind = form.cleaned_data['kind']
        try:
            added, changed = records.import_csv(kind, form.cleaned_data['file'], request.user)
            messages.success(request, f'Imported {kind}: {added} added, {changed} updated.')
            return redirect('billing:data')
        except (BillingError, csv.Error) as error:
            form.add_error(None, str(error))
    return render(request, 'billing/data.html', {
        'form': form, 'item_fields': records.ITEM_FIELDS, 'customer_fields': records.CUSTOMER_FIELDS})


@owner_required
def export(request, kind):
    fields = records.ITEM_FIELDS if kind == 'items' else records.CUSTOMER_FIELDS
    rows = (Product.objects.select_related('category') if kind == 'items' else Customer.objects.all())
    response = HttpResponse('\ufeff', content_type='text/csv; charset=utf-8')
    response['Content-Disposition'] = f'attachment; filename="{kind}.csv"'
    out = csv.writer(response)
    out.writerow(fields)
    for row in rows:
        values = [getattr(row, name) for name in fields]
        out.writerow([{True: 'yes', False: 'no', None: ''}.get(v) if v is None or isinstance(v, bool)
                      else _safe_cell(str(v)) for v in values])
    return response


@owner_required
@require_POST
def backup(request):
    if connection.vendor != 'sqlite':
        messages.error(request, 'Backups from here work only with the built-in database.')
        return redirect('billing:data')
    handle, path = tempfile.mkstemp(suffix='.sqlite3')
    os.close(handle)
    try:
        connection.ensure_connection()
        with closing(sqlite3.connect(path)) as copy:
            connection.connection.backup(copy)
        with open(path, 'rb') as file:
            content = file.read()
    finally:
        os.unlink(path)
    services.log(request.user, 'Downloaded a full backup')
    response = HttpResponse(content, content_type='application/octet-stream')
    name = f'billing-{timezone.localtime():%Y-%m-%d-%H%M}.sqlite3'
    response['Content-Disposition'] = f'attachment; filename="{name}"'
    return response


# Integrations

@owner_required
def integrations(request, new_key='', key_form=None, hook_form=None):
    return render(request, 'billing/integrations.html', {
        'new_key': new_key, 'key_form': key_form or ApiKeyForm(), 'hook_form': hook_form or WebhookForm(),
        'keys': ApiKey.objects.all(), 'hooks': Webhook.objects.all(),
        'deliveries': WebhookDelivery.objects.select_related('webhook')[:20],
        'api_url': request.build_absolute_uri('/api/v1/')})


@owner_required
@require_POST
def key_new(request):
    form = ApiKeyForm(request.POST)
    if not form.is_valid():
        return integrations(request, key_form=form)
    record = form.save(commit=False)
    record.owner = request.user
    key = api.make_key(record)
    services.log(request.user, f'Made an API key for {record.name}')
    return integrations(request, new_key=key)


@owner_required
@require_POST
def key_toggle(request, pk):
    key = get_object_or_404(ApiKey, pk=pk)
    key.active = not key.active
    key.save(update_fields=['active'])
    services.log(request.user, f'Turned {"on" if key.active else "off"} the API key for {key.name}')
    return redirect('billing:integrations')


@owner_required
@require_POST
def hook_new(request):
    form = WebhookForm(request.POST)
    if not form.is_valid():
        return integrations(request, hook_form=form)
    hook = form.save(commit=False)
    hook.secret = secrets.token_hex(32)
    hook.save()
    services.log(request.user, f'Added a webhook to {hook.url}')
    messages.success(request, 'Webhook added. Send a test to check it.')
    return redirect('billing:integrations')


@owner_required
@require_POST
def hook_action(request, pk, action):
    hook = get_object_or_404(Webhook, pk=pk)
    if action == 'test':
        webhooks.send_test(hook)
        messages.success(request, 'Test sent. Reload in a moment to see the answer.')
    elif action == 'delete':
        services.log(request.user, f'Deleted the webhook to {hook.url}')
        hook.delete()
        messages.success(request, 'Webhook deleted.')
    return redirect('billing:integrations')


@owner_required
@require_POST
def delivery_retry(request, pk):
    WebhookDelivery.objects.filter(pk=pk, delivered=False).update(attempts=0, next_try=timezone.now())
    webhooks.send_soon()
    messages.success(request, 'Sending again. Reload in a moment to see the answer.')
    return redirect('billing:integrations')


@owner_required
def guide(request):
    return render(request, 'billing/guide.html', {
        'api_url': request.build_absolute_uri('/api/v1/'), 'events': Webhook.EVENTS})


def api_not_found(request, rest):
    return JsonResponse({'error': 'There is nothing at this address.'}, status=404)
