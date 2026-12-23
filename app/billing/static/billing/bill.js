// Billing screen. The server does all the maths (/bills/quote/), so the total
// shown here is always the total that is saved.
const setup = JSON.parse(document.getElementById('setup').textContent);
const $ = id => document.getElementById(id);
const csrf = document.querySelector('[name=csrfmiddlewaretoken]').value;
const rowsBody = document.querySelector('#lines tbody');
const items = new Map(setup.items.map(item => [item.id, item]));
const customers = new Map();
let lines = [];
let customer = null;
let latestQuote = 0;
let timer;

function el(tag, props = {}, ...children) {
  const node = Object.assign(document.createElement(tag), props);
  node.append(...children);
  return node;
}

async function post(url, data) {
  let response;
  try {
    response = await fetch(url, {
      method: 'POST', body: JSON.stringify(data),
      headers: {'Content-Type': 'application/json', 'X-CSRFToken': csrf},
    });
  } catch {
    throw new Error('Cannot reach the billing server. Check your connection and try again.');
  }
  const body = await response.json().catch(() => null);
  if (!response.ok || !body) {
    throw new Error(body?.error || 'Something went wrong. Reload the page and sign in again if asked.');
  }
  return body;
}

function showProblem(text) {
  $('problem').textContent = text;
  $('problem').hidden = !text;
}

// Items

function showItems() {
  const words = $('find').value.trim().toLowerCase();
  const category = $('category')?.value;
  const found = setup.items.filter(item => (!category || String(item.category) === category) && (
    item.name.toLowerCase().includes(words) || item.code.toLowerCase().includes(words)));
  $('items').replaceChildren(...found.slice(0, 60).map(item => {
    const button = el('button', {type: 'button'},
      el('b', {textContent: item.name}), el('span', {textContent: '₹' + item.price}));
    if (item.stock !== null) {
      button.append(el('small', {textContent: `${item.stock} ${item.unit} left`}));
      button.classList.toggle('out', Number(item.stock) <= 0);
    }
    button.onclick = () => addItem(item);
    return button;
  }));
  $('no-items').hidden = found.length > 0;
  $('no-items').textContent = setup.items.length ? 'Nothing matches.' : 'No items have been added yet.';
  return found;
}

function addItem(item) {
  const existing = lines.find(line => line.product === item.id);
  if (existing) existing.qty = String(Number(existing.qty) + 1);
  else lines.push({product: item.id, name: item.name, qty: '1', rate: item.price, discount: ''});
  showLines();
}

$('find').addEventListener('input', showItems);
$('category')?.addEventListener('change', showItems);
$('find').addEventListener('keydown', event => {
  if (event.key !== 'Enter') return;
  event.preventDefault();
  const typed = $('find').value.trim().toLowerCase();
  if (!typed) return;
  const found = showItems();
  const item = setup.items.find(i => i.code.toLowerCase() === typed) || (found.length === 1 && found[0]);
  if (!item) return;
  addItem(item);
  $('find').value = '';
  showItems();
});

$('custom').hidden = !setup.canEdit;
$('custom').onclick = () => {
  lines.push({product: null, description: '', qty: '1', rate: '', discount: '', gst_rate: '0'});
  showLines();
  rowsBody.lastElementChild.querySelector('input').focus();
};

// Lines

function field(line, key, props) {
  const input = el('input', {value: line[key], ...props});
  input.oninput = () => { line[key] = input.value; requestQuote(); };
  return input;
}

function showLines() {
  rowsBody.replaceChildren(...lines.map((line, index) => {
    const name = el('td');
    if (line.product) name.append(line.name);
    else {
      name.append(field(line, 'description', {placeholder: 'Description', maxLength: 200, ariaLabel: 'Description'}));
      if (setup.gst) {
        const rate = el('select', {ariaLabel: 'GST rate'}, ...setup.rates.map(r => el('option', {value: r, textContent: `GST ${r}%`})));
        rate.value = line.gst_rate;
        rate.onchange = () => { line.gst_rate = rate.value; requestQuote(); };
        name.append(rate);
      }
    }
    const number = {type: 'number', min: 0, step: '0.01'};
    const remove = el('button', {type: 'button', className: 'link', textContent: '✕', ariaLabel: 'Remove item'});
    remove.onclick = () => { lines.splice(index, 1); showLines(); };
    const discount = el('td', {className: 'edit-only'}, field(line, 'discount', {...number, max: 100, placeholder: '0', ariaLabel: 'Discount percent'}));
    return el('tr', {}, name,
      el('td', {}, field(line, 'qty', {type: 'number', min: 0, step: '0.001', ariaLabel: 'Quantity'})),
      el('td', {}, setup.canEdit ? field(line, 'rate', {...number, ariaLabel: 'Price'}) : '₹' + line.rate),
      discount, el('td', {className: 'n amount'}), el('td', {}, remove));
  }));
  $('no-lines').hidden = lines.length > 0;
  document.querySelector('#lines thead').hidden = !lines.length;
  requestQuote();
}

function payload() {
  return {
    token: setup.token, estimate: setup.estimate?.id, customer: customer?.id, place_of_supply: $('place').value,
    lines: lines.map(({name, ...line}) => line), notes: $('notes').value,
    pay: document.querySelector('[name=pay]:checked').value,
    amount: $('amount').value, method: $('method').value, reference: $('reference').value,
    due_date: $('due').value, instalments: $('instalments').value,
  };
}

function requestQuote() {
  clearTimeout(timer);
  latestQuote += 1;  // anything still on its way is now out of date
  allowSaving(false);
  showProblem('');
  if (!lines.length) {
    $('sums').replaceChildren();
    $('total').textContent = '₹0.00';
    return;
  }
  timer = setTimeout(quote, 150);
}

async function quote() {
  const mine = latestQuote;
  try {
    const result = await post('/bills/quote/', payload());
    if (mine !== latestQuote) return;
    rowsBody.querySelectorAll('.amount').forEach((cell, i) => { cell.textContent = '₹' + result.lines[i]; });
    const sums = [['Taxable value', 'taxable'], ['CGST', 'cgst'], ['SGST/UTGST', 'sgst'], ['IGST', 'igst'], ['Round off', 'round_off']];
    $('sums').replaceChildren(...sums.filter(([, key]) => key === 'taxable' || result[key] !== '0.00')
      .map(([label, key]) => el('div', {}, el('dt', {textContent: label}), el('dd', {textContent: '₹' + result[key]}))));
    $('total').textContent = '₹' + result.total;
    allowSaving(true);
  } catch (error) {
    if (mine !== latestQuote) return;
    $('total').textContent = '–';
    showProblem(error.message);
  }
}

// Customer

function customerLabel(c) {
  const base = [c.name, c.group, c.phone].filter(Boolean).join(', ');
  return customers.has(base) && customers.get(base) !== c ? `${base} (#${c.id})` : base;
}

function addCustomer(c) {
  const label = customerLabel(c);
  customers.set(label, c);
  $('customer-list').append(el('option', {value: label}));
  return label;
}

function chooseCustomer() {
  const typed = $('customer').value.trim();
  customer = customers.get(typed) || null;
  $('customer-info').textContent = customer ? (customer.gstin ? `GSTIN ${customer.gstin}` : '')
    : typed ? 'Not found. Pick from the list or add them as new.' : '';
  $('place').value = (setup.useCustomerState && customer?.state) || setup.state;
  requestQuote();
}

$('customer').addEventListener('input', chooseCustomer);
$('add-customer').onclick = () => {
  $('new-name').value = customer ? '' : $('customer').value;
  $('new-phone').value = $('new-problem').textContent = '';
  $('customer-dialog').showModal();
};
$('new-close').onclick = () => $('customer-dialog').close();
$('customer-dialog').querySelector('form').addEventListener('submit', async event => {
  event.preventDefault();
  try {
    const added = await post('/customers/quick/', {name: $('new-name').value, phone: $('new-phone').value});
    $('customer').value = addCustomer(added);
    chooseCustomer();
    $('customer-dialog').close();
  } catch (error) {
    $('new-problem').textContent = error.message;
  }
});

// Payment and saving

function showPayment() {
  document.querySelector('.slip').dataset.pay = document.querySelector('[name=pay]:checked').value;
}
document.querySelectorAll('[name=pay]').forEach(radio => radio.addEventListener('change', showPayment));
$('place').addEventListener('change', requestQuote);

function allowSaving(yes) {
  $('save').disabled = !yes;
  if ($('save-estimate')) $('save-estimate').disabled = !yes;
}

async function save(url) {
  if ($('customer').value.trim() && !customer) {
    showProblem('Pick the customer from the list, add them as new, or clear the box.');
    return;
  }
  allowSaving(false);
  showProblem('');
  try {
    location.assign((await post(url, payload())).url);
  } catch (error) {
    showProblem(error.message);
    allowSaving(true);
  }
}

$('save').onclick = () => save('/bills/create/');
if ($('save-estimate')) $('save-estimate').onclick = () => save('/estimates/create/');

// Coming back with the browser's Back button must not reuse the old bill's token.
window.addEventListener('pageshow', event => { if (event.persisted) location.reload(); });

document.body.classList.toggle('no-edit', !setup.canEdit);
document.querySelector(`[name=pay][value=${setup.pay}]`).checked = true;
$('place').value = setup.state;
setup.customers.forEach(addCustomer);
const preset = [...customers].find(([, c]) => String(c.id) === setup.customer);
if (preset) $('customer').value = preset[0];
if (setup.estimate) {
  lines = setup.estimate.lines.map(line => ({
    ...line, name: line.description, discount: line.discount === '0' ? '' : line.discount}));
  $('notes').value = setup.estimate.notes;
}
showPayment();
showItems();
showLines();
chooseCustomer();
if (setup.estimate) $('place').value = setup.estimate.place;
