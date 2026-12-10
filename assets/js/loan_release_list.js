/* =====================================================================
   Loans > Loan Release, the list of releases (version 79, workbook v36).
   - Member name: the rows on the page narrow with every letter typed (each word on its own: "barrera del" finds
     "Barrera, Delia C."); Show (or Enter) looks in the whole period on the server. Choosing a loan product shows it.
   - Delete: the window of a release made in error. It says why when the release cannot be deleted (a payment after
     the release ...); otherwise it asks for the reason and a tick before Delete the release is enabled.
   No framework.
   ===================================================================== */
(function () {
  'use strict';
  const form = document.getElementById('lrlFilters');
  const table = document.getElementById('lrlTable');
  if (!form || !table) return;
  const $ = (s, r) => (r || document).querySelector(s);
  const $$ = (s, r) => Array.from((r || document).querySelectorAll(s));

  // ------------------------------------------------------------------ the member name narrows the rows as it is typed
  const q = $('[data-lrl-q]', form);
  const none = $('.lrl-none', table);
  function narrow() {
    const words = q.value.toLowerCase().split(/[\s,]+/).filter(Boolean);
    let shown = 0;
    $$('tr[data-lrl-row]', table).forEach((tr) => {
      const ok = words.every((w) => tr.dataset.search.indexOf(w) >= 0);
      tr.hidden = !ok;
      if (ok) shown++;
    });
    if (none) {
      none.hidden = shown > 0 || !words.length || !$$('tr[data-lrl-row]', table).length;
      const t = $('[data-lrl-typed]', none);
      if (t) t.textContent = q.value.trim();
    }
  }
  if (q) q.addEventListener('input', narrow);
  const product = $('#lrlProduct', form);
  if (product) product.addEventListener('change', () => form.requestSubmit ? form.requestSubmit() : form.submit());

  // ------------------------------------------------------------------ Delete
  const modal = document.getElementById('lrlDelete');
  if (!modal || !window.bootstrap) return;
  const bsModal = window.bootstrap.Modal.getOrCreateInstance(modal);
  const reason = $('[data-reason]', modal);
  const sure = $('[data-sure]', modal);
  const go = $('[data-go]', modal);
  let blocked = false;
  function ready() { go.disabled = blocked || !sure.checked || reason.value.trim().length < 5; }
  reason.addEventListener('input', ready);
  sure.addEventListener('change', ready);
  function open(btn, keepReason) {
    const d = btn.dataset;
    $('[data-f="loan"]', modal).value = d.loan;
    ['no', 'member', 'principal', 'date', 'voucher'].forEach((k) => { const el = $('dd[data-f="' + k + '"]', modal); if (el) el.textContent = d[k] || ''; });
    const why = (d.why || '').split('\n').filter(Boolean);
    blocked = why.length > 0;
    $('[data-blocked]', modal).hidden = !blocked;
    $('[data-can]', modal).hidden = blocked;
    $('[data-why]', modal).innerHTML = '';
    why.forEach((w) => { const li = document.createElement('li'); li.textContent = w; $('[data-why]', modal).appendChild(li); });
    go.hidden = blocked;
    if (!keepReason) { reason.value = ''; sure.checked = false; }
    ready();
    bsModal.show();
  }
  table.addEventListener('click', (e) => {
    const btn = e.target.closest('[data-lrl-del]');
    if (btn) open(btn, false);
  });
  modal.addEventListener('shown.bs.modal', () => { if (!blocked) reason.focus(); });
  // the deletion was refused (a supervisor's approval needed, a voucher that cannot be voided ...): the window opens
  // again on the same release, with the reason typed
  const again = modal.dataset.reopen;
  if (again) {
    const btn = $('[data-lrl-del][data-loan="' + again + '"]', table);
    if (btn) { sure.checked = true; open(btn, true); }
  }
})();
