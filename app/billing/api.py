"""
JSON API for other software, at /api/v1/. Each request carries a key made on the
Integrations page: "Authorization: Bearer <key>". See /integrations/guide/.
"""
import hashlib
import json
import logging
import secrets
import uuid
from datetime import date, timedelta

from django.core.paginator import Paginator
from django.db import transaction
from django.http import JsonResponse
from django.urls import path
from django.utils import timezone
from django.views.decorators.csrf import csrf_exempt

from . import records, services
from .models import ApiKey, Business, Customer, Invoice, Payment, Product
from .serializers import as_json, customer_json, item_json, payment_json
from .services import BillingError

logger = logging.getLogger(__name__)


class ApiError(Exception):
    def __init__(self, status, message):
        super().__init__(message)
        self.status = status


def digest(key):
    # A plain hash is enough: keys are 256 random bits, not guessable passwords.
    return hashlib.sha256(key.encode()).hexdigest()


def make_key(record):
    """Fill in a new ApiKey and return the full key, which is never stored."""
    key = f'bill_{secrets.token_urlsafe(32)}'
    record.prefix, record.digest = key[:10], digest(key)
    record.save()
    return key


def _authenticate(request):
    scheme, _, key = request.headers.get('Authorization', '').partition(' ')
    record = None
    if scheme.lower() == 'bearer' and key:
        record = ApiKey.objects.select_related('owner').filter(
            digest=digest(key.strip()), active=True, owner__is_active=True,
            owner__is_superuser=True).first()
    if record is None:
        raise ApiError(401, 'Send a valid key as "Authorization: Bearer <key>".')
    now = timezone.now()
    if not record.last_used or now - record.last_used > timedelta(minutes=5):
        ApiKey.objects.filter(pk=record.pk).update(last_used=now)
    return record


def endpoint(**handlers):
    """Choose a handler by method; turn its answer, or any problem, into JSON."""
    @csrf_exempt  # safe: keys are sent on purpose and browser cookies are ignored
    def view(request, **kwargs):
        try:
            key = _authenticate(request)
            handler = handlers.get(request.method.lower())
            if handler is None:
                raise ApiError(405, f'Use {" or ".join(handlers).upper()} here.')
            if request.method != 'GET':
                if not key.can_write:
                    raise ApiError(403, 'This key can only read.')
                try:
                    kwargs['data'] = json.loads(request.body or '{}')
                except ValueError:
                    raise ApiError(400, 'The body is not valid JSON.')
                if not isinstance(kwargs['data'], dict):
                    raise ApiError(400, 'Send a JSON object.')
            answer = handler(request, key, **kwargs)
            status, body = answer if isinstance(answer, tuple) else (200, answer)
        except ApiError as error:
            status, body = error.status, {'error': str(error)}
        except BillingError as error:
            status, body = 400, {'error': str(error)}
        except Exception:
            logger.exception('API request failed')
            status, body = 500, {'error': 'Something went wrong on the billing server.'}
        return JsonResponse(body, status=status)
    return view


def _get(model, pk):
    record = model.objects.filter(pk=pk).first()
    if record is None:
        raise ApiError(404, 'Not found.')
    return record


def _page(request, rows, serialize):
    page = Paginator(rows, 100).get_page(request.GET.get('page'))
    return {'results': [serialize(row) for row in page], 'count': page.paginator.count,
            'page': page.number, 'pages': page.paginator.num_pages}


def _since(request, rows):
    if not request.GET.get('since'):
        return rows
    try:
        return rows.filter(date__gte=date.fromisoformat(request.GET['since']))
    except ValueError:
        raise ApiError(400, 'Write since as YYYY-MM-DD.')


def about(request, key):
    business = Business.load()
    return {'business': business.name, 'gstin': business.gstin, 'state': business.state,
            'app': key.name, 'can_write': key.can_write}


def list_items(request, key):
    items = Product.objects.select_related('category')
    if request.GET.get('code'):
        items = items.filter(code=request.GET['code'])
    return _page(request, items, item_json)


def add_item(request, key, data):
    item = records.save_item(data, key.owner)
    services.log(key.owner, f'Added item {item} from {key.name}')
    return 201, item_json(item)


def change_item(request, key, pk, data):
    item = records.save_item(data, key.owner, _get(Product, pk))
    services.log(key.owner, f'Changed item {item} from {key.name}')
    return item_json(item)


def move_stock(request, key, pk, data):
    item = _get(Product, pk)
    if not item.track_stock:
        raise ApiError(400, 'Stock is not tracked for this item.')
    services.adjust_stock(item, data.get('change'), str(data.get('note') or key.name), key.owner)
    return as_json(item)


def list_customers(request, key):
    customers = Customer.objects.all()
    if request.GET.get('phone'):
        customers = customers.filter(phone=request.GET['phone'])
    return _page(request, customers, customer_json)


def add_customer(request, key, data):
    return 201, customer_json(records.save_customer(data, key.owner))


def change_customer(request, key, pk, data):
    return customer_json(records.save_customer(data, key.owner, _get(Customer, pk)))


def list_bills(request, key):
    bills = Invoice.objects.prefetch_related('lines', 'instalments')
    if request.GET.get('external_id'):
        bills = bills.filter(external_id=request.GET['external_id'])
    return _page(request, _since(request, bills), as_json)


def _customer_id(value, user):
    """An id, or details: a customer with the same phone is reused, else added."""
    if not isinstance(value, dict):
        return value
    phone = str(value.get('phone') or '').strip()
    existing = Customer.objects.filter(phone=phone).first() if phone else None
    return (existing or records.save_customer(value, user)).pk


def _bill_line(raw):
    if not isinstance(raw, dict):
        raise BillingError('Each item must be a JSON object.')
    line = {'qty': raw.get('qty', 1), 'rate': raw.get('price'), 'discount': raw.get('discount_percent')}
    if raw.get('item_id') or raw.get('code'):
        if raw.get('item_id'):
            return {**line, 'product': raw['item_id']}
        product = Product.objects.filter(code=str(raw['code'])).first()
        if product is None:
            raise BillingError(f'No item has code {raw["code"]}.')
        return {**line, 'product': product.pk}
    if raw.get('price') in (None, ''):
        raise BillingError('Give a price for each item sent by description.')
    return {**line, **{name: raw.get(name) for name in (
        'description', 'hsn', 'unit', 'gst_rate', 'price_includes_tax')}}


@transaction.atomic
def add_bill(request, key, data):
    external_id = str(data.get('external_id') or '').strip()
    if not 1 <= len(external_id) <= 100:
        raise BillingError('Send external_id, your own number for this sale, up to 100 characters.')
    services.lock()
    token = uuid.uuid5(uuid.NAMESPACE_URL, f'billing-api:{key.pk}:{external_id}')
    existing = Invoice.objects.filter(token=token).first()
    if existing:
        return as_json(existing)
    items = data.get('items')
    if not isinstance(items, list):
        raise BillingError('Send items as a list.')
    payment = data.get('payment') or {'status': 'none'}
    if not isinstance(payment, dict):
        raise BillingError('Send payment as a JSON object.')
    bill = services.create_bill({
        'token': str(token), 'lines': [_bill_line(raw) for raw in items],
        'customer': _customer_id(data.get('customer'), key.owner),
        'place_of_supply': data.get('place_of_supply'), 'notes': data.get('notes'),
        'pay': payment.get('status'), 'amount': payment.get('amount'),
        'method': payment.get('method'), 'reference': payment.get('reference'),
        'due_date': data.get('due_date') or str(
            timezone.localdate() + timedelta(days=Business.load().labels['due_days'])),
        'instalments': data.get('instalments'),
    }, key.owner, source=key.name, external_id=external_id)
    return 201, as_json(bill)


def pay_bill(request, key, pk, data):
    _get(Invoice, pk)
    payment = services.take_payment(
        pk, data.get('amount'), data.get('method'), data.get('reference'), key.owner)
    return 201, as_json(payment)


def cancel_bill(request, key, pk, data):
    _get(Invoice, pk)
    return as_json(services.cancel_bill(pk, str(data.get('reason') or ''), key.owner))


def list_payments(request, key):
    payments = Payment.objects.select_related('invoice').order_by('-pk')
    return _page(request, _since(request, payments), payment_json)


def show(model, serialize):
    return lambda request, key, pk: serialize(_get(model, pk))


urlpatterns = [
    path('', endpoint(get=about)),
    path('items/', endpoint(get=list_items, post=add_item)),
    path('items/<int:pk>/', endpoint(get=show(Product, item_json), patch=change_item)),
    path('items/<int:pk>/stock/', endpoint(post=move_stock)),
    path('customers/', endpoint(get=list_customers, post=add_customer)),
    path('customers/<int:pk>/', endpoint(get=show(Customer, customer_json), patch=change_customer)),
    path('bills/', endpoint(get=list_bills, post=add_bill)),
    path('bills/<int:pk>/', endpoint(get=show(Invoice, as_json))),
    path('bills/<int:pk>/payments/', endpoint(post=pay_bill)),
    path('bills/<int:pk>/cancel/', endpoint(post=cancel_bill)),
    path('payments/', endpoint(get=list_payments)),
]
