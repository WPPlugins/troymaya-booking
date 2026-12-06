(() => {
  'use strict';
  for (const root of document.querySelectorAll('.troymaya-booking')) {
    const form = root.querySelector('.troymaya-booking-form');
    const message = root.querySelector('.troymaya-booking-message'), result = root.querySelector('.troymaya-booking-result');
    const slots = root.querySelector('.troymaya-booking-slots'), submit = form.querySelector('button[type=submit]');
    const service = form.elements.service, date = form.elements.date, zone = form.elements.customer_zone;
    let hostZone = 'UTC', notice = 0;
    let nonce = '', services = [], selected = '', sequence = 0, busy = false;
    function say(t) { message.textContent = t; }
    function buttonState() { submit.disabled = busy || !selected; }
    async function request(action, data = {}) {
      const body = new URLSearchParams({action: 'troymaya_booking_' + action, nonce, ...data});
      const response = await fetch(root.dataset.endpoint, {method:'POST', credentials:'same-origin', cache:'no-store', body});
      const json = await response.json();
      if (!json.success) throw new Error(json.data?.message || 'Unable to complete the request. Please try again.');
      return json.data;
    }
    function updateNote() {
      const s = services.find(s => s.id === service.value);
      root.querySelector('.troymaya-booking-payment-note').textContent = s && s.paid ? 'Paid appointments are held for up to 24 hours while payment is completed and verified. Payment is handled separately.' : 'You will receive the appointment details by email.';
    }
    async function loadSlots() {
      root.querySelector('.troymaya-booking-zone').textContent = 'Pick a date in ' + hostZone.replace(/_/g, ' ') + '. Times below use ' + zone.value.replace(/_/g, ' ') + ' and show the local date.';
      const serial = ++sequence; selected = ''; slots.replaceChildren(); buttonState(); updateNote();
      if (!date.value || !service.value) return;
      say('Checking available times…');
      try {
        const times = await request('get_slots', {service:service.value,date:date.value});
        if (serial !== sequence) return;
        const available = times.some(time => !time.disabled);
        say(available ? 'Select an available time.' : (times.length ? 'These times fall inside the minimum notice window. Choose a later date.' : 'No times available on this date. Please choose another date.'));
        for (const t of times) {
          const b = document.createElement('button'); b.type='button'; b.className='troymaya-booking-slot'; b.setAttribute('aria-pressed','false');
          try {
            b.textContent = new Intl.DateTimeFormat(undefined, {timeZone:zone.value, weekday:'short', month:'short', day:'numeric', hour:'numeric', minute:'2-digit', timeZoneName:'short'}).format(t.start * 1000);
          } catch (_) { b.textContent = t.label; }
          if (t.disabled) {
            b.disabled = true;
            b.setAttribute('aria-label', b.textContent + ' — minimum booking notice');
          }
          b.addEventListener('click', () => {
            selected = String(t.start); for (const el of slots.children) el.setAttribute('aria-pressed',String(el===b)); buttonState();
          });
          slots.append(b);
        }
      } catch(e) { if(serial===sequence) say(e.message); }
    }
    form.addEventListener('submit', async e => {
      e.preventDefault(); if (busy || !selected || !form.reportValidity()) return;
      const data = Object.fromEntries(new FormData(form)); data.start = selected;
      busy = true; buttonState(); form.querySelector('fieldset').disabled=true; service.disabled=true; date.disabled=true; say('Saving your appointment…');
      try {
        const r = await request('book', data);
        form.hidden=true; message.textContent=''; result.hidden=false; result.replaceChildren();
        const heading=document.createElement('h3'); heading.textContent=r.payment?'Appointment reserved • payment pending':'Appointment booked'; result.append(heading);
        for (const line of [r.when, 'Booking reference #'+r.reference, r.message, r.instructions, !r.email_sent?'The confirmation email could not be sent. Save this reference and contact the business if needed.':'']) {
          if (!line) continue; const p=document.createElement('p'); p.textContent=line; result.append(p);
        }
        if (r.payment) { const a=document.createElement('a'); a.href=r.payment; a.className='troymaya-booking-pay'; a.textContent='Open payment page';
          a.target='_blank';
          a.rel='noopener noreferrer';
          result.append(a); }
        if (r.manage) {
          const link = document.createElement('a');
          link.href = r.manage;
          link.textContent = r.payment ? 'Submit receipt or manage appointment' : 'Manage appointment';
          const paragraph = document.createElement('p');
          paragraph.append(link);
          result.append(paragraph);
        }
        result.setAttribute('tabindex','-1'); result.focus();
      } catch(e) { say(e.message); selected=''; for (const b of slots.children) b.setAttribute('aria-pressed','false'); }
      finally {busy=false; form.querySelector('fieldset').disabled=false; service.disabled=false; date.disabled=false; buttonState();}
    });
    service.addEventListener('change',loadSlots); date.addEventListener('change',loadSlots); zone.addEventListener('change',loadSlots);
    request('bootstrap').then(r => {
      nonce=r.nonce;
      services=r.services.filter(item => !root.dataset.service || item.slug === root.dataset.service);
      notice = Number(r.notice);
      const parts = [];
      if (notice >= 60) parts.push(Math.floor(notice / 60) + (notice < 120 ? ' hour' : ' hours'));
      if (notice % 60) parts.push((notice % 60) + (notice % 60 === 1 ? ' minute' : ' minutes'));
      root.querySelector('.troymaya-booking-notice').textContent = parts.length ? 'Minimum booking notice: ' + parts.join(' ') + '.' : '';
       if (!services.length) {say('Online booking is not available yet. Please contact the business directly.');return;}
      for (const s of services) {const opt=document.createElement('option');opt.value=s.id;opt.textContent=`${s.name} · ${s.duration} min · ${s.price}`;service.append(opt);}
      hostZone = r.zone;
      const detected = Intl.DateTimeFormat().resolvedOptions().timeZone;
      const zones = Intl.supportedValuesOf ? Intl.supportedValuesOf('timeZone') : [];
      for (const value of new Set([hostZone, detected, ...zones].filter(Boolean))) {
        zone.add(new Option(value.replace(/_/g, ' '), value));
      }
      zone.value = detected || hostZone;
      date.min=r.min; date.max=r.max; date.value=r.first_date >= r.min && r.first_date <= r.max ? r.first_date : r.min; form.hidden=false; loadSlots();
    }).catch(e=>say('Booking calendar unavailable. Please contact the business directly.'));
  }
})();
