/* =====================================================================
   The Purpose box of the loan application (version 79, workbook v36): New adds a loan purpose and Edit renames the
   purpose chosen, in a small window, without leaving the application. Both talk to Loans > Loan Purposes
   (data-api, format=json) with the session's token; the box then takes the new list and shows the purpose saved.
   A purpose renamed is renamed on the applications that have it. No framework.
   ===================================================================== */
(function () {
  'use strict';
  const host = document.querySelector('[data-lp-pick]');
  if (!host || !window.bootstrap) return;
  const sel = host.querySelector('select');
  const api = host.dataset.api;
  const esc = (v) => String(v ?? '').replace(/[&<>'"]/g, (c) => ({ '&': '&amp;', '<': '&lt;', '>': '&gt;', "'": '&#39;', '"': '&quot;' }[c]));
  let rows = [];

  function token() {
    const f = document.querySelector('input[name="_csrf"]');
    return f ? f.value : '';
  }
  // the box takes the purposes offered; a purpose the application has that is no longer offered stays shown
  function refill(keep) {
    const current = keep !== undefined ? keep : sel.value;
    const names = rows.filter((r) => r.is_active).map((r) => r.name);
    sel.innerHTML = '<option value=""></option>';
    names.forEach((n) => { const o = document.createElement('option'); o.value = n; o.textContent = n; sel.appendChild(o); });
    if (current && !names.includes(current)) { const o = document.createElement('option'); o.value = current; o.textContent = current + ' (no longer offered)'; sel.appendChild(o); }
    sel.value = current;
    sync();
  }
  function rowOf(name) { return rows.find((r) => r.name === name) || null; }
  function sync() {
    const edit = host.querySelector('[data-lp-edit]');
    if (edit) edit.disabled = !sel.value || (rows.length > 0 && !rowOf(sel.value));
  }
  sel.addEventListener('change', sync);

  // ------------------------------------------------------------------ the window
  const wrap = document.createElement('div');
  wrap.innerHTML = '<div class="modal fade lp-modal" tabindex="-1" aria-labelledby="lpModalT"><div class="modal-dialog modal-dialog-centered modal-fullscreen-sm-down"><form class="modal-content" novalidate>'
    + '<div class="modal-header"><h5 class="modal-title" id="lpModalT">New loan purpose</h5><button type="button" class="btn-close" data-bs-dismiss="modal" aria-label="Close"></button></div>'
    + '<div class="modal-body"><label class="form-label" for="lpModalName" data-lp-label>Name of the purpose</label>'
    + '<input class="form-control" id="lpModalName" maxlength="80" autocomplete="off" required>'
    + '<div class="lp-modal-note" data-lp-note></div><div class="alert alert-danger py-2 small mt-2 mb-0" data-lp-err hidden></div></div>'
    + '<div class="modal-footer"><a class="me-auto small" target="_blank" rel="noopener" data-lp-manage>Put in order or switch off on Loan Purposes</a>'
    + '<button type="button" class="btn btn-sm btn-outline-secondary" data-bs-dismiss="modal">Cancel</button>'
    + '<button class="btn btn-sm btn-primary" data-lp-save><i class="bi bi-check-lg"></i> Save</button></div></form></div></div>';
  const modalEl = wrap.firstElementChild;
  document.body.appendChild(modalEl);
  const modal = window.bootstrap.Modal.getOrCreateInstance(modalEl);
  const form = modalEl.querySelector('form');
  const input = modalEl.querySelector('#lpModalName');
  const err = modalEl.querySelector('[data-lp-err]');
  const note = modalEl.querySelector('[data-lp-note]');
  const save = modalEl.querySelector('[data-lp-save]');
  const manage = modalEl.querySelector('[data-lp-manage]');
  if (host.dataset.manage) manage.href = host.dataset.manage; else manage.remove();
  let editing = null;

  function open(row) {
    editing = row;
    modalEl.querySelector('#lpModalT').textContent = row ? 'Rename the loan purpose' : 'New loan purpose';
    modalEl.querySelector('[data-lp-label]').textContent = row ? 'New name of "' + row.name + '"' : 'Name of the purpose';
    input.value = row ? row.name : '';
    note.textContent = row ? (row.used ? 'The ' + row.used + ' loan application(s) that have it take the new name.' : 'No loan application has it yet.')
      : 'It is offered at once in the Purpose box, and chosen for this application.';
    err.hidden = true;
    save.disabled = false;
    modal.show();
  }
  modalEl.addEventListener('shown.bs.modal', () => { input.focus(); input.select(); });
  host.addEventListener('click', (e) => {
    if (e.target.closest('[data-lp-new]')) { open(null); return; }
    if (e.target.closest('[data-lp-edit]')) { const r = rowOf(sel.value); if (r) open(r); }
  });
  form.addEventListener('submit', (e) => {
    e.preventDefault();
    const name = input.value.trim().replace(/\s+/g, ' ');
    if (!name) { err.textContent = 'Enter the name of the loan purpose.'; err.hidden = false; input.focus(); return; }
    const body = new URLSearchParams();
    body.set('_csrf', token());
    body.set('format', 'json');
    body.set('name', name);
    if (editing) body.set('id', String(editing.id));
    save.disabled = true;
    fetch(api, { method: 'POST', credentials: 'same-origin', headers: { Accept: 'application/json', 'X-Requested-With': 'fetch' }, body })
      .then((r) => r.json().catch(() => ({ ok: false, error: 'The server did not answer as expected (' + r.status + ').' })))
      .then((d) => {
        if (!d.ok) { err.textContent = d.error || 'The loan purpose was not saved.'; err.hidden = false; save.disabled = false; input.focus(); return; }
        rows = d.rows || rows;
        // a renamed purpose stays chosen under its new name; a new one is chosen for this application
        const chosen = editing ? (sel.value === editing.name ? d.saved.name : sel.value) : d.saved.name;
        refill(chosen);
        sel.dispatchEvent(new Event('change', { bubbles: true }));
        modal.hide();
        const msg = host.querySelector('[data-lp-msg]');
        if (msg) { msg.textContent = d.message || ''; msg.hidden = !d.message; setTimeout(() => { msg.hidden = true; }, 6000); }
      })
      .catch(() => { err.textContent = 'The loan purpose was not saved: no connection to the server.'; err.hidden = false; save.disabled = false; });
  });

  // the list as it is now (with the ids the Edit button needs)
  fetch(api, { credentials: 'same-origin', headers: { Accept: 'application/json', 'X-Requested-With': 'fetch' } })
    .then((r) => r.json()).then((d) => { if (d && d.ok) { rows = d.rows || []; sync(); } }).catch(() => {});
  sync();
})();
