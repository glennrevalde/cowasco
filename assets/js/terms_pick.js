/* =====================================================================
   The Terms box of the invoices and bills (version 80, workbook v37): New adds a term and Edit changes the term
   chosen, in a small window, without leaving the form. Two kinds (data-kind): terms in days (Net 30, with an early-
   payment discount) and installment terms in months (12 Months, on the installment invoices). The window talks to the
   page itself (data-api: a=terms, format JSON) with the session's token; the box takes the new list and the term saved.
   No framework.
   ===================================================================== */
(function () {
  'use strict';
  const host = document.querySelector('[data-terms-pick]');
  if (!host || !window.bootstrap) return;
  const sel = host.querySelector('select');
  const api = host.dataset.api;
  const months = host.dataset.kind === 'months';
  const what = months ? 'installment term' : 'term';
  let rows = [];

  function token() {
    const f = document.querySelector('input[name="_csrf"]');
    return f ? f.value : '';
  }
  function rowOf(id) { return rows.find((r) => String(r.id) === String(id)) || null; }
  function sync() {
    const edit = host.querySelector('[data-tp-edit]');
    if (edit) edit.disabled = !sel.value || (rows.length > 0 && !rowOf(sel.value));
  }
  // the box takes the active terms of its kind; a term the document has that is switched off stays shown
  function refill(keep) {
    const current = keep !== undefined ? String(keep) : sel.value;
    const had = Array.from(sel.options).find((o) => o.value === current);
    sel.innerHTML = '<option value=""></option>';
    rows.filter((r) => r.is_active || String(r.id) === current).forEach((r) => {
      const o = document.createElement('option'); o.value = String(r.id); o.textContent = r.name; sel.appendChild(o);
    });
    if (current && !rowOf(current) && had) sel.appendChild(had);
    sel.value = current;
    sync();
  }
  sel.addEventListener('change', sync);

  // ------------------------------------------------------------------ the window
  const fields = months
    ? '<div class="col-5"><label class="form-label" for="tpMonths">Number of months</label><input class="form-control" id="tpMonths" type="number" min="1" max="360" step="1" inputmode="numeric" required></div>'
      + '<div class="col-7"><label class="form-label" for="tpName">Name</label><input class="form-control" id="tpName" maxlength="40" autocomplete="off" placeholder="12 Months"></div>'
    : '<div class="col-12"><label class="form-label" for="tpName">Name</label><input class="form-control" id="tpName" maxlength="40" autocomplete="off" placeholder="Net 45"></div>'
      + '<div class="col-4"><label class="form-label" for="tpNet">Net days</label><input class="form-control" id="tpNet" type="number" min="0" max="3650" step="1" inputmode="numeric" required></div>'
      + '<div class="col-4"><label class="form-label" for="tpPct">Discount %</label><input class="form-control" id="tpPct" type="number" min="0" max="99.99" step="0.01" inputmode="decimal" placeholder="0"></div>'
      + '<div class="col-4"><label class="form-label" for="tpDd">If paid within</label><div class="input-group"><input class="form-control" id="tpDd" type="number" min="0" max="3650" step="1" inputmode="numeric" placeholder="0"><span class="input-group-text">days</span></div></div>';
  const wrap = document.createElement('div');
  wrap.innerHTML = '<div class="modal fade tp-modal" tabindex="-1" aria-labelledby="tpModalT"><div class="modal-dialog modal-dialog-centered modal-fullscreen-sm-down"><form class="modal-content" novalidate>'
    + '<div class="modal-header"><h5 class="modal-title" id="tpModalT">New ' + what + '</h5><button type="button" class="btn-close" data-bs-dismiss="modal" aria-label="Close"></button></div>'
    + '<div class="modal-body"><div class="row g-2">' + fields + '</div>'
    + '<div class="tp-modal-note" data-tp-note></div><div class="alert alert-danger py-2 small mt-2 mb-0" data-tp-err hidden></div></div>'
    + '<div class="modal-footer"><button type="button" class="btn btn-sm btn-outline-secondary" data-bs-dismiss="modal">Cancel</button>'
    + '<button class="btn btn-sm btn-primary" data-tp-save><i class="bi bi-check-lg"></i> Save</button></div></form></div></div>';
  const modalEl = wrap.firstElementChild;
  document.body.appendChild(modalEl);
  const modal = window.bootstrap.Modal.getOrCreateInstance(modalEl);
  const form = modalEl.querySelector('form');
  const $ = (id) => modalEl.querySelector('#' + id);
  const err = modalEl.querySelector('[data-tp-err]');
  const note = modalEl.querySelector('[data-tp-note]');
  const save = modalEl.querySelector('[data-tp-save]');
  let editing = null;

  // the name follows the months typed while it was not typed itself
  let nameTyped = false;
  if (months) {
    $('tpName').addEventListener('input', () => { nameTyped = $('tpName').value.trim() !== ''; });
    $('tpMonths').addEventListener('input', () => {
      const m = parseInt($('tpMonths').value, 10);
      if (!nameTyped) $('tpName').value = m > 0 ? m + (m === 1 ? ' Month' : ' Months') : '';
    });
  }

  function open(row) {
    editing = row;
    $('tpModalT').textContent = row ? 'Change the ' + what + ' "' + row.name + '"' : 'New ' + what;
    $('tpName').value = row ? row.name : '';
    nameTyped = !!row;
    if (months) {
      $('tpMonths').value = row ? row.installment_months : '';
    } else {
      $('tpNet').value = row ? row.net_days : '';
      $('tpPct').value = row && row.discount_pct ? row.discount_pct : '';
      $('tpDd').value = row && row.discount_days ? row.discount_days : '';
    }
    note.textContent = row
      ? (row.used ? row.used + ' customer(s), supplier(s) or document(s) have it; ' : '') + (months ? 'the installment invoices already saved keep their own schedule.' : 'the documents already saved keep their due dates.')
      : (months ? 'It is offered at once in the Terms box of the installment invoices, and chosen for this one.' : 'It is offered at once in the Terms box, and chosen for this document.');
    err.hidden = true;
    save.disabled = false;
    modal.show();
  }
  modalEl.addEventListener('shown.bs.modal', () => { const f = months ? $('tpMonths') : $('tpName'); f.focus(); f.select(); });
  host.addEventListener('click', (e) => {
    if (e.target.closest('[data-tp-new]')) { open(null); return; }
    if (e.target.closest('[data-tp-edit]')) { const r = rowOf(sel.value); if (r) open(r); }
  });
  form.addEventListener('submit', (e) => {
    e.preventDefault();
    const body = new URLSearchParams();
    body.set('_csrf', token());
    body.set('kind', months ? 'months' : 'days');
    body.set('name', $('tpName').value.trim().replace(/\s+/g, ' '));
    if (months) {
      if (!(parseInt($('tpMonths').value, 10) > 0)) { err.textContent = 'Enter the number of months.'; err.hidden = false; $('tpMonths').focus(); return; }
      body.set('months', $('tpMonths').value);
    } else {
      if ($('tpNet').value.trim() === '') { err.textContent = 'Enter the net days (0 = due on receipt).'; err.hidden = false; $('tpNet').focus(); return; }
      body.set('net_days', $('tpNet').value);
      body.set('discount_pct', $('tpPct').value || '0');
      body.set('discount_days', $('tpDd').value || '0');
    }
    if (editing) body.set('id', String(editing.id));
    save.disabled = true;
    fetch(api, { method: 'POST', credentials: 'same-origin', headers: { Accept: 'application/json', 'X-Requested-With': 'fetch' }, body })
      .then((r) => r.json().catch(() => ({ ok: false, error: 'The server did not answer as expected (' + r.status + ').' })))
      .then((d) => {
        if (!d.ok) { err.textContent = d.error || 'The ' + what + ' was not saved.'; err.hidden = false; save.disabled = false; return; }
        rows = d.rows || rows;
        // a new term is chosen for this document; a term changed stays chosen
        refill(editing ? sel.value : d.saved.id);
        sel.dispatchEvent(new Event('change', { bubbles: true }));
        modal.hide();
        const msg = host.querySelector('[data-tp-msg]');
        if (msg) { msg.textContent = d.message || ''; msg.hidden = !d.message; setTimeout(() => { msg.hidden = true; }, 6000); }
      })
      .catch(() => { err.textContent = 'The ' + what + ' was not saved: no connection to the server.'; err.hidden = false; save.disabled = false; });
  });

  // the list as it is now (with what the Edit button needs)
  fetch(api, { credentials: 'same-origin', headers: { Accept: 'application/json', 'X-Requested-With': 'fetch' } })
    .then((r) => r.json()).then((d) => { if (d && d.ok) { rows = d.rows || []; sync(); } }).catch(() => {});
  sync();
})();
