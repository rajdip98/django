import json
import uuid
from datetime import date, timedelta
from decimal import Decimal as D

from django.contrib.auth import get_user_model
from django.test import SimpleTestCase, TestCase, override_settings
from django.urls import reverse
from django.utils import timezone

from . import gst, services
from .models import Business, Customer, Invoice, Payment, Product
from .services import BillingError

GSTIN = '27AAPFU0939F1ZV'
plain_static = override_settings(
    STATICFILES_STORAGE='django.contrib.staticfiles.storage.StaticFilesStorage')


class GstTests(SimpleTestCase):
    def test_gstin(self):
        self.assertTrue(gst.gstin_is_valid(GSTIN))
        for bad in ('27AAPFU0939F1ZW', '99AAPFU0939F1ZV', '27AAPFU0939F1Z', ''):
            self.assertFalse(gst.gstin_is_valid(bad), bad)

    def test_tax_added_and_included(self):
        added = gst.line_tax(D(2), D('100'), D(10), D(18), False, False)
        self.assertEqual((added.taxable, added.cgst, added.sgst, added.igst, added.total),
                         (D('180.00'), D('16.20'), D('16.20'), 0, D('212.40')))
        inside = gst.line_tax(D(1), D('118'), D(0), D(18), True, True)
        self.assertEqual((inside.taxable, inside.igst, inside.total), (D(100), D(18), D(118)))

    def test_included_price_never_changes(self):
        for paise in range(1, 3000, 7):
            price = D(paise) / 100
            for rate in gst.GST_RATES:
                for interstate in (True, False):
                    line = gst.line_tax(D(1), price, D(0), rate, True, interstate)
                    self.assertEqual(line.total, price)
                    self.assertEqual(line.cgst, line.sgst)

    def test_financial_year(self):
        self.assertEqual(gst.financial_year(date(2027, 3, 31)), '26-27')
        self.assertEqual(gst.financial_year(date(2027, 4, 1)), '27-28')
        self.assertEqual(gst.financial_year(date(2099, 4, 1)), '99-00')

    def test_indian_formats(self):
        self.assertEqual(gst.indian_number(D('1234567.5')), '12,34,567.50')
        self.assertEqual(gst.indian_number(D('-999')), '-999.00')
        self.assertEqual(gst.rupees_in_words(D('150021.05')),
                         'One lakh fifty thousand twenty one rupees and five paise only')

    def test_split_and_months(self):
        self.assertEqual(services.split_amount(D('100.50'), 3), [D(33), D(33), D('34.50')])
        self.assertEqual(services.add_months(date(2026, 12, 31), 2), date(2027, 2, 28))


@plain_static
class BillingTestCase(TestCase):
    def setUp(self):
        User = get_user_model()
        self.owner = User.objects.create_superuser('owner', password='pw')
        self.cashier = User.objects.create_user('cashier', password='pw')
        self.business = Business.load()
        self.business.gstin = GSTIN
        self.business.save()
        self.soap = Product.objects.create(
            name='Soap', price=D('118'), gst_rate=D(18), track_stock=True, stock=D(5), code='890')
        self.asha = Customer.objects.create(name='Asha', phone='98765 43210', state='29')

    def data(self, **extra):
        return {'token': str(uuid.uuid4()), 'pay': 'full', 'method': 'cash',
                'lines': [{'product': self.soap.pk, 'qty': '2'}], **extra}

    def bill(self, user=None, **extra):
        return services.create_bill(self.data(**extra), user or self.owner)

    def stock(self):
        self.soap.refresh_from_db()
        return self.soap.stock


class BillTests(BillingTestCase):
    def test_paid_bill(self):
        bill = self.bill()
        self.assertEqual((bill.total, bill.taxable, bill.cgst, bill.sgst, bill.igst),
                         (D(236), D(200), D(18), D(18), 0))
        self.assertEqual((bill.status, bill.title, self.stock()), ('Paid', 'Tax Invoice', D(3)))
        self.assertRegex(bill.number, r'^INV/\d\d-\d\d/0001$')
        self.assertLessEqual(len(bill.number), 16)
        self.assertTrue(self.bill().number.endswith('/0002'))

    def test_other_state_gets_igst(self):
        bill = self.bill(place_of_supply='29')
        self.assertEqual((bill.igst, bill.cgst, bill.total), (D(36), 0, D(236)))

    def test_no_gst_without_gstin(self):
        self.business.gstin = ''
        self.business.save()
        bill = self.bill()
        self.assertEqual((bill.tax, bill.total, bill.title), (0, D(236), 'Invoice'))

    def test_same_token_makes_one_bill(self):
        data = self.data()
        first = services.create_bill(data, self.owner)
        self.assertEqual(first, services.create_bill(data, self.owner))
        self.assertEqual((Invoice.objects.count(), self.stock()), (1, D(3)))

    def test_overselling_leaves_nothing_behind(self):
        # Two lines of the same item are counted together.
        lines = [{'product': self.soap.pk, 'qty': '3'}] * 2
        with self.assertRaisesMessage(BillingError, 'Only 2 pcs of Soap in stock'):
            self.bill(lines=lines)
        self.assertEqual((Invoice.objects.count(), self.stock()), (0, D(5)))
        self.assertTrue(self.bill().number.endswith('/0001'))

    def test_bad_input(self):
        line = {'product': self.soap.pk}
        for extra in ({'lines': []}, {'lines': 'x'}, {'lines': [{**line, 'qty': 'NaN'}]},
                      {'lines': [{**line, 'qty': '-1'}]}, {'lines': [{**line, 'qty': '1.0001'}]},
                      {'lines': [{**line, 'qty': 1, 'discount': 101}]},
                      {'lines': [{'product': 999, 'qty': 1}]}, {'lines': [{'product': 'x', 'qty': 1}]},
                      {'pay': ''}, {'pay': 'part', 'amount': '500'}, {'method': 'gold'},
                      {'customer': 999}, {'place_of_supply': '00'}, {'token': 'x'},
                      {'pay': 'none', 'customer': self.asha.pk, 'due_date': '2001-01-01'}):
            with self.subTest(extra), self.assertRaises(BillingError):
                self.bill(**extra)
        self.assertEqual((Invoice.objects.count(), self.stock()), (0, D(5)))

    def test_cashier_cannot_change_prices(self):
        lines = [{'product': self.soap.pk, 'qty': 1, 'rate': '1', 'discount': '50'}]
        self.assertEqual(self.bill(self.cashier, lines=lines).total, D(118))
        with self.assertRaises(BillingError):
            self.bill(self.cashier, lines=[{'description': 'Extra', 'qty': 1, 'rate': 1}])
        self.business.staff_can_edit_prices = True
        self.business.save()
        self.assertEqual(self.bill(self.cashier, lines=lines).total, D(1))

    def test_credit_needs_customer_and_respects_limit(self):
        with self.assertRaisesMessage(BillingError, 'Choose a customer'):
            self.bill(pay='none')
        self.asha.credit_limit = D(300)
        self.asha.save()
        self.bill(pay='none', customer=self.asha.pk)
        with self.assertRaisesMessage(BillingError, 'credit limit'):
            self.bill(pay='none', customer=self.asha.pk)
        self.bill(customer=self.asha.pk)

    def test_instalments_and_payments(self):
        today = timezone.localdate()
        bill = self.bill(pay='part', amount='100', customer=self.asha.pk, instalments=2,
                         due_date=str(today))
        self.assertEqual([(r['amount'], r['left']) for r in bill.schedule()],
                         [(D(100), 0), (D(68), D(68)), (D(68), D(68))])
        self.assertEqual((bill.status, bill.next_due['left']), ('Part paid', D(68)))
        bill.instalments.filter(due_date=today).update(due_date=today - timedelta(days=1))
        self.assertEqual((bill.status, bill.overdue_amount), ('Overdue', D(68)))
        with self.assertRaises(BillingError):
            services.take_payment(bill.pk, '137', 'upi', '', self.cashier)
        payment = services.take_payment(bill.pk, '136', 'upi', 'x', self.cashier)
        bill.refresh_from_db()
        self.assertEqual(bill.status, 'Paid')
        services.void_payment(payment.pk, self.owner)
        bill.refresh_from_db()
        self.assertEqual(bill.balance, D(136))

    def test_cancel(self):
        bill = self.bill()
        services.cancel_bill(bill.pk, 'Returned', self.owner)
        bill.refresh_from_db()
        self.assertEqual((bill.status, bill.balance, self.stock()), ('Cancelled', 0, D(5)))
        self.assertFalse(Payment.objects.filter(voided=False).exists())
        with self.assertRaises(BillingError):
            services.cancel_bill(bill.pk, 'Again', self.owner)
        self.assertEqual(self.stock(), D(5))

    def test_old_bill_keeps_its_details(self):
        bill = self.bill(customer=self.asha.pk)
        self.business.name, self.asha.name, self.soap.name = 'New', 'New', 'New'
        for row in (self.business, self.asha, self.soap):
            row.save()
        bill.refresh_from_db()
        self.assertEqual((bill.seller['name'], bill.customer_name, bill.lines.get().description),
                         ('My Business', 'Asha', 'Soap'))


class PageTests(BillingTestCase):
    owner_pages = ['home', 'product_list', 'product_new', 'reports', 'reports_export', 'settings', 'staff', 'manage',
                   'category_list', 'category_new', 'stock_history', 'supplier_list', 'supplier_new',
                   'purchase_list', 'purchase_new', 'expense_list', 'expense_new', 'activity', 'data',
                   'export_items', 'export_customers', 'integrations', 'guide']
    staff_pages = ['bill_new', 'bill_list', 'dues', 'customer_list', 'customer_new', 'estimate_list', 'payment_list']

    def test_pages_and_permissions(self):
        paid = self.bill()
        owed = self.bill(pay='part', amount='10', customer=self.asha.pk, instalments=2)
        payment = paid.payments.get()
        shared = [reverse(f'billing:{n}') for n in self.staff_pages] + [
            f'/bills/{owed.pk}/', f'/bills/{paid.pk}/print/a4/', f'/bills/{owed.pk}/print/a4/',
            f'/bills/{owed.pk}/print/thermal/', f'/payments/{payment.pk}/receipt/',
            f'/customers/{self.asha.pk}/', f'/customers/{self.asha.pk}/edit/', f'/customers/{self.asha.pk}/statement/']
        private = [reverse(f'billing:{n}') for n in self.owner_pages] + [
            f'/items/{self.soap.pk}/', f'/staff/{self.owner.pk}/password/']
        for url in shared + private:
            self.assertRedirects(self.client.get(url), f'/login/?next={url}')
        for kind in Business.Type.values:
            Business.objects.update(type=kind)
            self.client.force_login(self.owner)
            for url in shared + private:
                self.assertEqual(self.client.get(url).status_code, 200, (kind, url))
            self.client.force_login(self.cashier)
            for url in shared:
                self.assertEqual(self.client.get(url).status_code, 200, (kind, url))
            for url in private[1:]:
                self.assertEqual(self.client.get(url).status_code, 403, url)
        self.assertRedirects(self.client.get('/'), '/bills/new/')
        for url in (f'/bills/{paid.pk}/cancel/', f'/payments/{payment.pk}/void/',
                    f'/items/{self.soap.pk}/stock/', f'/staff/{self.owner.pk}/toggle/'):
            self.assertEqual(self.client.post(url).status_code, 403, url)

    def test_quote_matches_bill(self):
        self.client.force_login(self.cashier)
        data = self.data()
        quote = self.client.post('/bills/quote/', data, content_type='application/json').json()
        made = self.client.post('/bills/create/', data, content_type='application/json').json()
        self.assertEqual(quote['total'], '236.00')
        self.assertEqual(self.client.get(made['url']).context['bill'].total, D(236))
        bad = self.client.post('/bills/create/', '[]', content_type='application/json')
        self.assertEqual(bad.status_code, 400)

    def test_first_run_setup_works_once(self):
        get_user_model().objects.all().delete()
        self.assertRedirects(self.client.get('/login/'), '/setup/')
        form = {'business_name': 'Asha Stores', 'business_type': 'wholesale', 'username': 'asha',
                'password1': 'long-pass-9182', 'password2': 'long-pass-9182'}
        self.assertRedirects(self.client.post('/setup/', form), '/settings/')
        self.assertEqual(Business.load().name, 'Asha Stores')
        self.client.logout()
        self.client.post('/setup/', {**form, 'username': 'intruder'})
        self.assertFalse(get_user_model().objects.filter(username='intruder').exists())

    def test_settings_take_state_from_gstin(self):
        self.client.force_login(self.owner)
        form = {'type': 'retail', 'name': 'A', 'state': '29', 'prefix': 'AB', 'estimate_days': 15, 'gstin': GSTIN.lower()}
        self.assertRedirects(self.client.post('/settings/', form), '/settings/')
        self.assertEqual((Business.load().state, Business.load().gstin), ('27', GSTIN))
        response = self.client.post('/settings/', {**form, 'gstin': '27AAPFU0939F1ZW'})
        self.assertContains(response, 'This GSTIN is not valid')

    def test_product_and_stock(self):
        self.client.force_login(self.owner)
        form = {'name': 'Rice', 'kind': 'goods', 'unit': 'kg', 'price': '60', 'gst_rate': '5', 'cost': '0',
                'track_stock': 'on', 'opening_stock': '12.5', 'low_stock': '5', 'active': 'on'}
        for _ in range(2):  # an empty code must not count as a duplicate
            self.assertRedirects(self.client.post('/items/new/', form), '/items/')
        rice = Product.objects.filter(name='Rice').first()
        self.client.post(f'/items/{rice.pk}/stock/', {'change': '-2.5', 'note': 'Damaged'})
        rice.refresh_from_db()
        self.assertEqual(rice.stock, D(10))

    def test_reports_skip_cancelled_bills(self):
        self.bill()
        services.cancel_bill(self.bill().pk, 'Wrong', self.owner)
        self.client.force_login(self.owner)
        context = self.client.get('/reports/').context
        self.assertEqual((context['sum']['total'], context['tax'], context['received_total']),
                         (D(236), D(36), D(236)))
        self.assertEqual(self.client.get('/reports/?start=x&end=').status_code, 200)

    def test_export_neutralises_formulas(self):
        self.asha.name = '=HYPERLINK("x")'
        self.asha.save()
        self.bill(customer=self.asha.pk)
        self.client.force_login(self.owner)
        self.assertIn("'=HYPERLINK", self.client.get('/reports/export/').content.decode())

    def test_whatsapp_reminder(self):
        self.bill(pay='none', customer=self.asha.pk)
        self.client.force_login(self.cashier)
        self.assertContains(self.client.get('/dues/'), 'https://wa.me/919876543210?text=Dear%20Asha')

    def test_manifest(self):
        data = json.loads(self.client.get('/manifest.webmanifest').content)
        self.assertEqual((data['display'], data['start_url']), ('standalone', '/'))
