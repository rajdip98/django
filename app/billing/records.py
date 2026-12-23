"""Save items and customers sent by other apps or CSV files, using the same checks as the forms."""
import csv
import io

from django.db import transaction
from django.forms.models import model_to_dict

from . import services
from .forms import CustomerForm, ProductForm
from .models import Business, Category, Customer, Product
from .services import BillingError

ITEM_FIELDS = ['name', 'code', 'category', 'kind', 'hsn', 'unit', 'price', 'price_includes_tax',
               'gst_rate', 'cost', 'track_stock', 'stock', 'low_stock', 'active']
CUSTOMER_FIELDS = ['name', 'phone', 'email', 'address', 'state', 'gstin', 'group', 'credit_limit']
YES_NO = {'price_includes_tax', 'track_stock', 'active'}


def _check(data, allowed):
    unknown = set(data) - set(allowed)
    if unknown:
        raise BillingError(f'Unknown field: {", ".join(sorted(map(str, unknown)))}.')


def _saved(form):
    if form.is_valid():
        return form.save()
    name, errors = next(iter(form.errors.items()))
    raise BillingError(f'{name}: {errors[0]}' if name != '__all__' else errors[0])


@transaction.atomic
def save_item(data, user, item=None):
    """Create or change an item. `stock` counts only for new items; later changes are movements."""
    _check(data, ITEM_FIELDS)
    services.lock()
    data = dict(data)
    kind = Business.load().labels['kind']
    defaults = model_to_dict(item or Product(
        kind=kind, track_stock=kind == 'goods', unit='pcs' if kind == 'goods' else 'nos'))
    stock = data.pop('stock', None)
    if 'category' in data:
        name = str(data['category'] or '').strip()
        data['category'] = Category.objects.get_or_create(name=name[:60])[0].pk if name else None
    if item is None:
        data['opening_stock'] = stock
    elif stock not in (None, ''):
        raise BillingError('stock: Use a stock movement to change the stock of an existing item.')
    saved = _saved(ProductForm({**defaults, **data}, instance=item))
    if item is None and stock not in (None, '') and saved.track_stock and float(stock):
        services.adjust_stock(saved, stock, 'Opening stock', user)
        saved.refresh_from_db()
    return saved


def save_customer(data, user, customer=None):
    _check(data, CUSTOMER_FIELDS)
    defaults = model_to_dict(customer or Customer())
    saved = _saved(CustomerForm({**defaults, **data}, instance=customer, user=user,
                                business=Business.load(), all_fields=True))
    return saved


def _yes(value, name):
    word = value.strip().lower()
    if word in ('yes', 'y', 'true', '1'):
        return True
    if word in ('no', 'n', 'false', '0'):
        return False
    raise BillingError(f'{name}: Write yes or no.')


def _find(kind, data):
    if kind == 'items':
        if data.get('code'):
            return Product.objects.filter(code=data['code']).first()
        same = Product.objects.filter(name__iexact=data.get('name', ''))
    elif data.get('phone'):
        same = Customer.objects.filter(phone=data['phone'], name__iexact=data.get('name', ''))
    else:
        same = Customer.objects.filter(name__iexact=data.get('name', ''), phone='')
    return same.first() if len(same) == 1 else None


@transaction.atomic
def import_csv(kind, text, user):
    """All rows are saved, or none. Rows that match an existing record update it."""
    fields = ITEM_FIELDS if kind == 'items' else CUSTOMER_FIELDS
    services.lock()
    reader = csv.DictReader(io.StringIO(text, newline=''))
    reader.fieldnames = [(h or '').strip().lower().replace(' ', '_') for h in reader.fieldnames or []]
    if 'name' not in reader.fieldnames:
        raise BillingError('The first row must be headings, including "name".')
    _check(dict.fromkeys(reader.fieldnames), fields)
    added = changed = 0
    for row in reader:
        try:
            if None in row:
                raise BillingError('This row has more columns than the headings.')
            data = {}
            for name, value in row.items():
                value = (value or '').strip()
                if value[:1] == "'" and value[1:2] in ('=', '+', '-', '@'):
                    value = value[1:]  # added by our own export to keep spreadsheets safe
                if value:
                    data[name] = _yes(value, name) if name in YES_NO else value
            if not data:
                continue
            existing = _find(kind, data)
            if existing:
                data.pop('stock', None)
            if kind == 'items':
                save_item(data, user, existing)
            else:
                save_customer(data, user, existing)
        except BillingError as error:
            raise BillingError(f'Row {reader.line_num}: {error} Nothing was imported.')
        added, changed = added + (not existing), changed + bool(existing)
        if added + changed > 5000:
            raise BillingError('Import at most 5,000 rows at a time. Nothing was imported.')
    services.log(user, f'Imported {kind}: {added} added, {changed} updated')
    return added, changed
