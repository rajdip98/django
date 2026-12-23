"""The JSON that other apps see, in API answers and webhook messages."""
from .models import Invoice, Payment, Product


def number(value):
    return f'{value.normalize():f}'


def customer_json(c):
    return {'id': c.pk, 'name': c.name, 'phone': c.phone, 'email': c.email, 'address': c.address,
            'state': c.state, 'gstin': c.gstin}


def item_json(p):
    return {'id': p.pk, 'name': p.name, 'code': p.code or '', 'kind': p.kind,
            'category': p.category.name if p.category else '', 'hsn': p.hsn, 'unit': p.unit,
            'price': str(p.price), 'price_includes_tax': p.price_includes_tax,
            'gst_rate': number(p.gst_rate), 'track_stock': p.track_stock,
            'stock': number(p.stock) if p.track_stock else None, 'active': p.active}


def payment_json(p):
    return {'id': p.pk, 'bill_id': p.invoice_id, 'bill_number': p.invoice.number,
            'date': p.date.isoformat(), 'amount': str(p.amount), 'method': p.method,
            'reference': p.reference, 'voided': p.voided}


def bill_json(b):
    return {
        'id': b.pk, 'number': b.number, 'external_id': b.external_id, 'source': b.source,
        'date': b.date.isoformat(), 'status': b.status.lower().replace(' ', '_'),
        'customer': {'id': b.customer_id, 'name': b.customer_name, 'phone': b.customer_phone,
                     'gstin': b.customer_gstin},
        'place_of_supply': b.place_of_supply, 'taxable': str(b.taxable), 'cgst': str(b.cgst),
        'sgst': str(b.sgst), 'igst': str(b.igst), 'round_off': str(b.round_off),
        'total': str(b.total), 'paid': str(b.amount_paid), 'balance': str(b.balance),
        'notes': b.notes,
        'items': [{'item_id': l.product_id, 'description': l.description, 'hsn': l.hsn,
                   'qty': number(l.qty), 'price': str(l.rate), 'price_includes_tax': l.includes_tax,
                   'discount_percent': number(l.discount_percent), 'gst_rate': number(l.gst_rate),
                   'total': str(l.total)} for l in b.lines.all()],
        'instalments': [{'due_date': r['due_date'].isoformat(), 'amount': str(r['amount']),
                         'balance': str(r['left'])} for r in b.schedule()],
    }


def as_json(record):
    # Read it again, so amounts look the same however the record was just made.
    record = type(record).objects.get(pk=record.pk)
    return {Invoice: bill_json, Payment: payment_json, Product: item_json}[type(record)](record)
