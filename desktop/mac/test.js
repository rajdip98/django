// Run by the app on every page during test.sh: set up, make a bill and print it.
(() => {
  const path = location.pathname;
  const wait = (test, then) => { const t = setInterval(() => { if (test()) { clearInterval(t); then(); } }, 200); };
  const get = selector => document.querySelector(selector);
  const once = name => !sessionStorage[name] && (sessionStorage[name] = 1);
  if (path === '/setup/' && once('setup')) {
    const values = {business_name: 'Test Shop', username: 'owner', password1: 'mac-Test-4821', password2: 'mac-Test-4821'};
    for (const [name, value] of Object.entries(values)) get(`[name=${name}]`).value = value;
    get('[name=password1]').form.requestSubmit();
  } else if (path === '/settings/') {
    location.href = '/bills/new/';
  } else if (path === '/bills/new/' && once('bill')) {
    get('#custom').click();
    const [name, quantity, rate] = document.querySelectorAll('#lines tbody input');
    for (const [input, value] of [[name, 'Rice'], [quantity, '2'], [rate, '50']]) {
      input.value = value;
      input.dispatchEvent(new Event('input'));
    }
    wait(() => !get('#save').disabled, () => get('#save').click());
  } else if (/^\/bills\/\d+\/$/.test(path) && once('print')) {
    confirm(`bill saved, copy button works: ${!!navigator.clipboard}`);
    document.querySelectorAll('a[target=_blank][href*="/print/"]').forEach(link => link.click());
    setTimeout(() => { location.href = '/data/items.csv'; }, 3000);
  } else if (path.includes('/print/')) {
    get('[data-print]').click();
  }
})();
