"""GST rules: states, GSTIN checks and per-line tax. No database access here."""
import re
from dataclasses import dataclass
from decimal import ROUND_HALF_UP, Decimal

STATES = [
    ('01', 'Jammu and Kashmir'), ('02', 'Himachal Pradesh'), ('03', 'Punjab'),
    ('04', 'Chandigarh'), ('05', 'Uttarakhand'), ('06', 'Haryana'), ('07', 'Delhi'),
    ('08', 'Rajasthan'), ('09', 'Uttar Pradesh'), ('10', 'Bihar'), ('11', 'Sikkim'),
    ('12', 'Arunachal Pradesh'), ('13', 'Nagaland'), ('14', 'Manipur'), ('15', 'Mizoram'),
    ('16', 'Tripura'), ('17', 'Meghalaya'), ('18', 'Assam'), ('19', 'West Bengal'),
    ('20', 'Jharkhand'), ('21', 'Odisha'), ('22', 'Chhattisgarh'), ('23', 'Madhya Pradesh'),
    ('24', 'Gujarat'), ('26', 'Dadra and Nagar Haveli and Daman and Diu'),
    ('27', 'Maharashtra'), ('29', 'Karnataka'), ('30', 'Goa'), ('31', 'Lakshadweep'),
    ('32', 'Kerala'), ('33', 'Tamil Nadu'), ('34', 'Puducherry'),
    ('35', 'Andaman and Nicobar Islands'), ('36', 'Telangana'), ('37', 'Andhra Pradesh'),
    ('38', 'Ladakh'), ('97', 'Other Territory'),
]
STATE_NAMES = dict(STATES)

# Current slabs plus the older 12% and 28%, which some goods may still need.
GST_RATES = [Decimal(r) for r in ('0', '0.25', '1.5', '3', '5', '12', '18', '28', '40')]
RATE_CHOICES = [(r, f'{r}%') for r in GST_RATES]

PAISA = Decimal('0.01')
GSTIN_CHARS = '0123456789ABCDEFGHIJKLMNOPQRSTUVWXYZ'
GSTIN_RE = re.compile(r'[0-9]{2}[0-9A-Z]{10}[0-9A-Z]{3}')


def money(value):
    return Decimal(value).quantize(PAISA, rounding=ROUND_HALF_UP)


def gstin_is_valid(gstin):
    """Check the format, state code and check digit (the 15th character)."""
    if not GSTIN_RE.fullmatch(gstin) or gstin[:2] not in STATE_NAMES:
        return False
    total = 0
    for i, char in enumerate(gstin[:14]):
        product = GSTIN_CHARS.index(char) * (2 if i % 2 else 1)
        total += product // 36 + product % 36
    return GSTIN_CHARS[(36 - total % 36) % 36] == gstin[14]


@dataclass
class LineTax:
    taxable: Decimal
    cgst: Decimal
    sgst: Decimal
    igst: Decimal

    @property
    def total(self):
        return self.taxable + self.cgst + self.sgst + self.igst


def line_tax(qty, rate, discount_percent, gst_rate, includes_tax, interstate):
    """
    Split one bill line into taxable value and tax. When the price already
    includes tax, the line total always equals the price the customer was shown.
    """
    zero = Decimal('0.00')
    net = money(qty * rate * (100 - discount_percent) / 100)
    if not gst_rate:
        return LineTax(net, zero, zero, zero)
    tax = net * gst_rate / (100 + gst_rate if includes_tax else 100)
    if interstate:
        igst = money(tax)
        return LineTax(net - igst if includes_tax else net, zero, zero, igst)
    half = money(tax / 2)
    return LineTax(net - 2 * half if includes_tax else net, half, half, zero)


def financial_year(day):
    """Indian financial year, April to March: 2026-12-23 -> '26-27'."""
    start = day.year if day.month >= 4 else day.year - 1
    return f'{start % 100:02d}-{(start + 1) % 100:02d}'


ONES = ('zero one two three four five six seven eight nine ten eleven twelve thirteen '
        'fourteen fifteen sixteen seventeen eighteen nineteen').split()
TENS = '- - twenty thirty forty fifty sixty seventy eighty ninety'.split()


def _words(n):
    if n < 20:
        return ONES[n]
    if n < 100:
        return TENS[n // 10] + (f' {ONES[n % 10]}' if n % 10 else '')
    for size, name in ((10**7, 'crore'), (10**5, 'lakh'), (1000, 'thousand'), (100, 'hundred')):
        if n >= size:
            rest = n % size
            return f'{_words(n // size)} {name}' + (f' {_words(rest)}' if rest else '')


def rupees_in_words(amount):
    paise = int(money(amount) * 100)
    text = f'{_words(paise // 100)} rupees'
    if paise % 100:
        text += f' and {_words(paise % 100)} paise'
    return text.capitalize() + ' only'


def indian_number(amount):
    """Group digits the Indian way: 1234567.5 -> '12,34,567.50'."""
    amount = money(amount)
    whole, paise = f'{abs(amount):.2f}'.split('.')
    head, tail = whole[:-3], whole[-3:]
    groups = []
    while head:
        groups.insert(0, head[-2:])
        head = head[:-2]
    return ('-' if amount < 0 else '') + ','.join(groups + [tail]) + '.' + paise
