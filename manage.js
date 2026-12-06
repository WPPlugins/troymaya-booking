(() => {
  'use strict';
  const root = document.querySelector('main.troymaya-booking');
  const status = root.querySelector('.troymaya-booking-message');
  const when = root.querySelector('.troymaya-booking-when');
  const form = root.querySelector('.troymaya-booking-reschedule');
  const receipt = root.querySelector('.troymaya-booking-receipt');
  const receiptForm = receipt.querySelector('form');
  const receiptButton = receiptForm.querySelector('button');
  const paymentLink = receipt.querySelector('a');
  const cancel = root.querySelector('.troymaya-booking-cancel');
  const submit = form.querySelector('button');
  const {date, start} = form.elements;
  const match = location.hash.match(/^#(\d+)\.([a-f0-9]{64})$/);
  if (!match) { status.textContent = 'Open the manage link from your booking confirmation.'; return; }
  let nonce = '', serial = 0, busy = false;
  async function request(action, data = {}) {
    const body = new URLSearchParams({action, nonce, id:match[1], token:match[2], ...data});
    const response = await fetch(root.dataset.endpoint, {method:'POST', credentials:'same-origin', cache:'no-store', body});
    const json = await response.json();
    if (!json.success) throw new Error(json.data?.message || 'Please try again.');
    return json.data;
  }
  function render(result) {
    when.textContent = result.service + ' · ' + result.when;
    status.textContent = result.status === 'cancelled' ? 'Appointment cancelled.' : 'Appointment status: ' + result.status;
    if (result.expired) status.textContent = 'This payment hold expired. Contact the business if you already paid.';
    if (result.receipt_received && result.receipt_open) status.textContent = 'Receipt received. The business still needs to verify payment.';
    receipt.hidden = !result.receipt_open;
    paymentLink.hidden = !result.payment || result.receipt_received;
    if (!paymentLink.hidden) paymentLink.href = result.payment;
    else paymentLink.removeAttribute('href');
    receiptButton.textContent = result.receipt_received ? 'Update receipt' : 'Submit receipt';
    if (result.email_sent === false) status.textContent += ' The update was saved, but email could not be sent.';
    form.hidden = !result.move;
    cancel.hidden = !result.cancel;
    date.min = result.min;
    date.max = result.max;
    start.replaceChildren();
    submit.disabled = true;
    ++serial;
  }
  async function moveOrCancel(operation) {
    if (busy) return;
    busy = true;
    cancel.disabled = submit.disabled = receiptButton.disabled = true;
    try {
      const updated = await request('troymaya_booking_customer', {operation,date:date.value,start:start.value,receipt:operation === 'receipt' ? receiptForm.elements.receipt.value : ''});
      if (updated.receipt_saved) receiptForm.reset();
      render(updated);
    } catch (error) {
      status.textContent = error.message;
      submit.disabled = !start.value;
    } finally { busy = cancel.disabled = receiptButton.disabled = false; }
  }
  date.addEventListener('change', async () => {
    const current = ++serial;
    start.replaceChildren();
    submit.disabled = true;
    if (!date.value) return;
    try {
      const result = await request('troymaya_booking_customer', {operation:'slots',date:date.value});
      if (current !== serial) return;
      const formatter = new Intl.DateTimeFormat(undefined, {timeZone:result.zone,weekday:'short',month:'short',day:'numeric',hour:'numeric',minute:'2-digit',timeZoneName:'short'});
      const times = result.slots || [];
      for (const item of times) {
        const option = new Option(formatter.format(item.start * 1000) + (item.disabled ? ' · minimum notice' : ''), item.start);
        option.disabled = Boolean(item.disabled);
        start.add(option);
      }
      const available = times.some(time => !time.disabled);
      submit.disabled = !available;
      status.textContent = available ? 'Choose a new time.' : 'No times available on this date.';
    } catch (error) { if (current === serial) status.textContent = error.message; }
  });
  receiptForm.addEventListener('submit', event => { event.preventDefault(); moveOrCancel('receipt'); });
  form.addEventListener('submit', event => { event.preventDefault(); moveOrCancel('move'); });
  cancel.addEventListener('click', () => {
    if (window.confirm('Cancel this appointment? Contact the business about any refund.')) moveOrCancel('cancel');
  });
  request('troymaya_booking_bootstrap').then(result => {
    nonce = result.nonce;
    return request('troymaya_booking_customer', {operation:'view'});
  }).then(render).catch(error => { status.textContent = error.message; });
})();
