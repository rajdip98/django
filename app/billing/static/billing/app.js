document.addEventListener('submit', event => {
  const question = event.target.dataset.confirm;
  if (question && !confirm(question)) event.preventDefault();
});
document.addEventListener('click', event => {
  if (event.target.matches('[data-print]')) window.print();
  if (event.target.matches('[data-copy]')) {
    const text = document.getElementById(event.target.dataset.copy).textContent;
    navigator.clipboard?.writeText(text).then(() => { event.target.textContent = 'Copied'; });
  }
  if (event.target.matches('[data-add]')) {
    const rows = event.target.closest('[data-rows]');
    const total = rows.querySelector('[name$=TOTAL_FORMS]');
    const html = rows.querySelector('template').innerHTML.replaceAll('__prefix__', total.value);
    rows.querySelector('[data-list]').insertAdjacentHTML('beforeend', html);
    total.value = Number(total.value) + 1;
  }
});
if ('serviceWorker' in navigator) navigator.serviceWorker.register('/sw.js').catch(() => {});
