import csv
import hashlib
import hmac
import io
import json
import re
import threading
from decimal import Decimal as D
from http.server import BaseHTTPRequestHandler, HTTPServer

from django.contrib.auth import get_user_model
from django.core.files.uploadedfile import SimpleUploadedFile
from django.test import TransactionTestCase
from django.utils import timezone

from . import api, records, services, webhooks
from .models import (
    ApiKey, Business, Category, Customer, Expense, Invoice, Product, Purchase,
    Supplier, Webhook, WebhookDelivery,
)
from .services import BillingError
from .test_core import BillingTestCase, plain_static


class ItemEditTests(BillingTestCase):
    def test_editing_an_item_keeps_its_gst_rate(self):
        self.client.force_login(self.owner)
        html = self.client.get(f'/items/{self.soap.pk}/').content.decode()
        self.assertRegex(html, r'<option value="18" selected>')
        for rate in ('0.25', '1.5', '40'):
            self.soap.gst_rate = D(rate)
            self.soap.save()
            html = self.client.get(f'/items/{self.soap.pk}/').content.decode()
            self.assertIn(f'<option value="{rate}" selected>', html)


class EstimateTests(BillingTestCase):
    def test_estimate_becomes_one_bill(self):
        lines = [{'product': self.soap.pk, 'qty': 2, 'rate': '100'},
                 {'description': 'Fitting', 'qty': 1, 'rate': '50', 'gst_rate': '18', 'hsn': '9987'}]
        estimate = services.create_estimate(self.data(lines=lines, customer=self.asha.pk), self.owner)
        estimate.refresh_from_db()
        self.assertEqual((estimate.total, self.stock(), Invoice.objects.count()), (D(259), D(5), 0))
        self.client.force_login(self.owner)
        page = self.client.get(f'/bills/new/?estimate={estimate.pk}')
        self.assertEqual(page.context['setup']['estimate']['id'], estimate.pk)
        for url in (f'/estimates/{estimate.pk}/', f'/estimates/{estimate.pk}/print/', '/estimates/'):
            self.assertContains(self.client.get(url), estimate.number)
        bill = self.bill(estimate=estimate.pk, lines=estimate.lines)
        self.assertEqual((bill.total, bill.lines.last().hsn), (D(259), '9987'))
        estimate.refresh_from_db()
        self.assertEqual((estimate.invoice, estimate.status), (bill, 'Billed'))
        with self.assertRaisesMessage(BillingError, 'already billed'):
            self.bill(estimate=estimate.pk)


class BuyingTests(BillingTestCase):
    def setUp(self):
        super().setUp()
        self.supplier = Supplier.objects.create(name='Mehta Traders')
        self.client.force_login(self.owner)

    def buy(self, **extra):
        form = {'supplier': self.supplier.pk, 'date': timezone.localdate(), 'amount_paid': '100',
                'lines-TOTAL_FORMS': 2, 'lines-INITIAL_FORMS': 0, 'lines-0-product': self.soap.pk,
                'lines-0-qty': '10', 'lines-0-cost': '60', 'lines-0-gst_rate': '18',
                'lines-1-gst_rate': '18', **extra}
        return self.client.post('/purchases/new/', form)

    def test_purchase_pay_and_cancel(self):
        purchase_url = self.buy().url
        purchase = Purchase.objects.get()
        self.soap.refresh_from_db()
        self.assertEqual((purchase.total, purchase.balance), (D(708), D(608)))
        self.assertEqual((self.soap.stock, self.soap.cost), (D(15), D(60)))
        self.client.post(purchase_url + 'pay/', {'amount': '609'})
        self.client.post(purchase_url + 'pay/', {'amount': '608'})
        purchase.refresh_from_db()
        self.assertEqual(purchase.balance, 0)
        self.assertEqual(self.client.get(purchase_url).status_code, 200)
        for _ in range(2):
            self.client.post(purchase_url + 'cancel/')
        self.assertEqual(self.stock(), D(5))

    def test_bad_purchase_changes_nothing(self):
        for extra in ({'amount_paid': '709'}, {'lines-0-qty': '-1'}, {'lines-0-product': ''}):
            self.assertEqual(self.buy(**extra).status_code, 200, extra)
        self.assertEqual((Purchase.objects.count(), self.stock()), (0, D(5)))

    def test_profit(self):
        self.buy()
        self.client.post('/expenses/new/', {'date': timezone.localdate(), 'kind': 'rent',
                                            'description': 'Rent', 'amount': '30', 'method': 'cash'})
        self.bill()
        context = self.client.get('/reports/').context
        self.assertEqual((context['sold_cost'], context['spent'], context['profit']),
                         (D(120), D(30), D(50)))
        self.assertEqual(context['bought']['tax'], D(108))
        self.client.post(f'/expenses/{Expense.objects.get().pk}/delete/')
        self.assertFalse(Expense.objects.exists())

    def test_overselling_can_be_allowed(self):
        Business.objects.update(allow_oversell=True)
        self.bill(lines=[{'product': self.soap.pk, 'qty': 7}])
        self.assertEqual(self.stock(), D(-2))


class SettingsAndDataTests(BillingTestCase):
    def setUp(self):
        super().setUp()
        self.client.force_login(self.owner)

    def test_logo_and_upi(self):
        form = {'type': 'retail', 'name': 'A', 'state': '27', 'prefix': 'INV', 'estimate_days': 10,
                'upi_id': 'shop@bank', 'due_days': 3, 'paper': 'a4'}
        bad = SimpleUploadedFile('x.png', b'<svg onload=alert(1)>')
        self.assertContains(self.client.post('/settings/', {**form, 'logo_file': bad}), 'PNG or JPEG')
        good = SimpleUploadedFile('x.png', b'\x89PNG\r\n\x1a\nrest')
        self.client.post('/settings/', {**form, 'logo_file': good})
        business = Business.load()
        self.assertTrue(business.logo.startswith('data:image/png;base64,'))
        self.assertEqual((business.labels['paper'], business.labels['due_days']), ('a4', 3))
        self.client.post('/settings/', form)
        self.assertTrue(Business.load().logo)
        owed = self.bill(pay='none', customer=self.asha.pk)
        self.assertContains(self.client.get(f'/bills/{owed.pk}/print/a4/'), 'UPI QR code')
        self.assertNotContains(self.client.get(f'/bills/{self.bill().pk}/print/a4/'), 'UPI QR code')
        self.client.post('/settings/', {**form, 'remove_logo': 'on'})
        self.assertFalse(Business.load().logo)

    def test_import_adds_updates_and_round_trips(self):
        text = ('Name,Code,Category,Price,GST rate,Track stock,Stock\n'
                'Soap,890,Bath,99,5,yes,50\nTea,T1,Food,200,5,yes,8\n')
        self.assertEqual(records.import_csv('items', text, self.owner), (1, 1))
        self.soap.refresh_from_db()
        self.assertEqual((self.soap.price, self.soap.gst_rate, self.soap.stock), (D(99), D(5), D(5)))
        self.assertEqual(Product.objects.get(code='T1').stock, D(8))
        Customer.objects.create(name='Ravi', phone='+91 99999 00000')
        for kind, count in (('items', 2), ('customers', 2)):
            exported = self.client.get(f'/data/{kind}.csv').content.decode('utf-8-sig')
            self.assertEqual(len(list(csv.reader(io.StringIO(exported)))), count + 1)
            self.assertEqual(records.import_csv(kind, exported, self.owner), (0, count))

    def test_bad_import_saves_nothing(self):
        for text in ('Name,Price\nA,10\nB,cheap\n', 'Name,Colour\nA,red\n', 'A,B\n', '',
                     'Name,Price\nA,10,extra\nB,1\n', 'Name,Price,Active\nA,1,maybe\n'):
            with self.subTest(text), self.assertRaises(BillingError):
                records.import_csv('items', text, self.owner)
        self.assertEqual(Product.objects.count(), 1)

    def test_records_admin_cannot_change_bills(self):
        bill = self.bill()
        for name in ('invoice', 'payment', 'purchase', 'product', 'customer', 'activity', 'estimate',
                     'stockmovement', 'expense', 'category', 'supplier'):
            self.assertEqual(self.client.get(f'/admin/billing/{name}/').status_code, 200, name)
        self.assertEqual(self.client.get(f'/admin/billing/invoice/{bill.pk}/change/').status_code, 200)
        self.assertEqual(self.client.post(f'/admin/billing/invoice/{bill.pk}/change/', {}).status_code, 403)
        self.assertEqual(self.client.get('/admin/billing/invoice/add/').status_code, 403)

    def test_statement_and_activity(self):
        self.bill(pay='part', amount='36', customer=self.asha.pk)
        response = self.client.get(f'/customers/{self.asha.pk}/statement/')
        self.assertEqual(response.context['balance'], D(200))
        self.assertContains(self.client.get('/activity/'), 'Made INV')

    def test_category_delete_keeps_items(self):
        self.soap.category = Category.objects.create(name='Bath')
        self.soap.save()
        self.client.post(f'/categories/{self.soap.category_id}/delete/')
        self.soap.refresh_from_db()
        self.assertIsNone(self.soap.category)


@plain_static
class BackupTests(TransactionTestCase):  # SQLite cannot copy a database inside a transaction
    def test_backup(self):
        users = get_user_model().objects
        self.client.force_login(users.create_superuser('owner', password='pw'))
        response = self.client.post('/data/backup/')
        self.assertTrue(response.content.startswith(b'SQLite format 3'))
        self.client.force_login(users.create_user('cashier', password='pw'))
        self.assertEqual(self.client.post('/data/backup/').status_code, 403)


class ApiTests(BillingTestCase):
    def setUp(self):
        super().setUp()
        self.key = api.make_key(ApiKey(name='Web shop', can_write=True, owner=self.owner))
        self.reader = api.make_key(ApiKey(name='Reader', owner=self.owner))

    def call(self, method, path, data=None, key=None):
        response = self.client.generic(
            method, f'/api/v1/{path}', json.dumps(data) if data is not None else '',
            content_type='application/json', headers={'Authorization': f'Bearer {key or self.key}'})
        return response.status_code, response.json()

    order = {'external_id': 'A-1', 'customer': {'name': 'Meera', 'phone': '9000000001'},
             'items': [{'code': '890', 'qty': 2}, {'description': 'Delivery', 'price': 50, 'gst_rate': 18}],
             'payment': {'status': 'part', 'amount': 100, 'method': 'upi'}}

    def test_keys(self):
        self.assertFalse(ApiKey.objects.filter(digest=self.key).exists())
        self.assertEqual(self.call('GET', '', key='wrong')[0], 401)
        self.assertEqual(self.client.get('/api/v1/').status_code, 401)
        self.client.force_login(self.owner)
        self.assertEqual(self.client.get('/api/v1/bills/').status_code, 401)  # no cookies
        self.assertEqual(self.call('GET', '', key=self.reader)[1]['can_write'], False)
        self.assertEqual(self.call('POST', 'bills/', self.order, self.reader)[0], 403)
        self.client.post(f'/integrations/keys/{ApiKey.objects.get(name="Web shop").pk}/toggle/')
        self.assertEqual(self.call('GET', '')[0], 401)
        self.owner.is_active = False
        self.owner.save()
        self.assertEqual(self.call('GET', '', key=self.reader)[0], 401)

    def test_bill_is_made_once(self):
        status, bill = self.call('POST', 'bills/', self.order)
        self.assertEqual((status, bill['total'], bill['balance'], bill['status']),
                         (201, '295.00', '195.00', 'part_paid'))
        again = self.call('POST', 'bills/', self.order)
        self.assertEqual((again[0], again[1]['id']), (200, bill['id']))
        self.assertEqual((Invoice.objects.count(), self.stock(), bill['source']), (1, D(3), 'Web shop'))
        self.call('POST', 'bills/', {**self.order, 'external_id': 'A-2'})
        self.assertEqual(Customer.objects.filter(phone='9000000001').count(), 1)
        found = self.call('GET', 'bills/?external_id=A-1&since=2020-01-01')[1]
        self.assertEqual((found['count'], found['results'][0]['number']), (1, bill['number']))
        path = f'bills/{bill["id"]}/'
        self.assertEqual(self.call('POST', path + 'payments/', {'amount': 195, 'method': 'cash'})[0], 201)
        self.assertEqual(self.call('GET', path)[1]['status'], 'paid')
        self.assertEqual(self.call('GET', 'payments/')[1]['count'], 3)
        self.assertEqual(self.call('POST', path + 'cancel/', {'reason': 'Returned'})[1]['status'], 'cancelled')

    def test_bad_requests_change_nothing(self):
        cases = [{}, {'external_id': ''}, {'items': []}, {'items': 'x'}, {'items': [1]},
                 {'items': [{'code': 'none'}]}, {'items': [{'item_id': 'x'}]}, {'items': [{'item_id': [1]}]},
                 {'items': [{'code': '890', 'qty': 99}]}, {'items': [{'description': 'A'}]},
                 {'items': [{'code': '890', 'qty': True}]}, {'payment': 'full'}, {'customer': [1]},
                 {'customer': {'phone': '1'}}, {'customer': {'name': 'B', 'gstin': 'bad'}},
                 {'customer': {'name': 'B', 'nick': 'x'}}, {'place_of_supply': 5}, {'place_of_supply': [5]}, {'items': [{'item_id': 10 ** 30}]}, {'customer': 10 ** 30},
                 {'due_date': 'soon'}, {'payment': {'status': []}}, {'instalments': 'x'}]
        customers = Customer.objects.count()
        for case in cases:
            with self.subTest(case):
                status, body = self.call('POST', 'bills/', {**self.order, **case} if case else {})
                self.assertEqual(status, 400, body)
                self.assertIn('error', body)
        self.assertEqual((Invoice.objects.count(), Customer.objects.count(), self.stock()), (0, customers, D(5)))
        self.assertEqual(self.call('GET', 'nowhere/')[0], 404)
        self.assertEqual(self.call('GET', 'bills/99/')[0], 404)
        self.assertEqual(self.call('DELETE', 'bills/', {})[0], 405)
        self.assertEqual(self.call('GET', 'bills/?since=x')[0], 400)

    def test_items_and_customers(self):
        status, item = self.call('POST', 'items/', {
            'name': 'Tea', 'code': 'T1', 'price': 200, 'gst_rate': 5, 'stock': 4, 'category': 'Food'})
        self.assertEqual((status, item['stock'], item['gst_rate'], item['category']), (201, '4', '5', 'Food'))
        path = f'items/{item["id"]}/'
        changed = self.call('PATCH', path, {'price': '210.50'})[1]
        self.assertEqual((changed['price'], changed['gst_rate'], changed['category']), ('210.50', '5', 'Food'))
        self.assertEqual(self.call('POST', path + 'stock/', {'change': -1})[1]['stock'], '3')
        self.assertEqual(self.call('PATCH', path, {'stock': 9})[0], 400)
        self.assertEqual(self.call('POST', 'items/', {'name': 'Tea', 'code': 'T1', 'price': 1})[0], 400)
        self.assertNotIn('cost', item)
        person = self.call('PATCH', f'customers/{self.asha.pk}/', {'email': 'a@example.com'})[1]
        self.assertEqual((person['name'], person['email']), ('Asha', 'a@example.com'))


class WebhookTests(BillingTestCase):
    def setUp(self):
        super().setUp()
        self.seen, test = [], self
        self.answer = 200

        class Receiver(BaseHTTPRequestHandler):
            def do_POST(self):
                body = self.rfile.read(int(self.headers['Content-Length'])).decode()
                test.seen.append((dict(self.headers), body))
                self.send_response(test.answer)
                self.send_header('Location', '/elsewhere')
                self.end_headers()

            def log_message(self, *args):
                pass

        self.server = HTTPServer(('127.0.0.1', 0), Receiver)
        threading.Thread(target=self.server.serve_forever, daemon=True).start()
        self.addCleanup(self.server.server_close)
        self.addCleanup(self.server.shutdown)
        self.hook = Webhook.objects.create(
            url=f'http://127.0.0.1:{self.server.server_port}/in', secret='s3cret',
            events=['bill.created', 'stock.changed'])

    def test_signed_message(self):
        bill = self.bill()
        webhooks.send_due()
        self.assertEqual([json.loads(body)['event'] for _, body in self.seen],
                         ['stock.changed', 'bill.created'])
        headers, body = self.seen[1]
        data = json.loads(body)['data']
        self.assertEqual((data['number'], data['total'], len(data['items'])), (bill.number, '236.00', 1))
        self.assertEqual(json.loads(self.seen[0][1])['data']['stock'], '3')
        expected = hmac.new(b's3cret', f'{headers["X-Billing-Timestamp"]}.{body}'.encode(), hashlib.sha256)
        self.assertEqual(headers['X-Billing-Signature'], expected.hexdigest())
        webhooks.send_due()
        self.assertEqual(len(self.seen), 2)

    def test_failures_are_tried_again_then_stop(self):
        self.answer = 302  # redirects are not followed
        self.hook.events = ['bill.created']
        self.hook.save()
        self.bill()
        for tries in range(1, 9):
            webhooks.send_due()
            WebhookDelivery.objects.filter(next_try__isnull=False).update(next_try=timezone.now())
        delivery = WebhookDelivery.objects.get()
        self.assertEqual((len(self.seen), delivery.next_try, delivery.result), (6, None, 'Answered 302'))

    def test_nothing_is_sent_for_a_failed_bill(self):
        with self.assertRaises(BillingError):
            self.bill(lines=[{'product': self.soap.pk, 'qty': 99}])
        self.assertFalse(WebhookDelivery.objects.exists())

    def test_pages(self):
        self.client.force_login(self.owner)
        response = self.client.post('/integrations/keys/', {'name': 'App', 'can_write': 'on'})
        key = re.search(r'id="new-key">([^<]+)<', response.content.decode())[1]
        self.assertEqual(ApiKey.objects.get().digest, api.digest(key))
        self.assertNotContains(self.client.get('/integrations/'), key)
        self.client.post('/integrations/webhooks/', {'url': 'https://example.com/x', 'events': ['bill.created']})
        self.assertEqual(Webhook.objects.count(), 2)
        self.assertContains(self.client.post('/integrations/webhooks/', {'url': 'file:///etc/passwd'}), 'valid URL')
        self.client.post(f'/integrations/webhooks/{self.hook.pk}/delete/')
        self.assertEqual(Webhook.objects.count(), 1)
