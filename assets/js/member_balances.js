/* =====================================================================
   The member's balances by product and by transaction (version 64).

   The amounts of the member panel are buttons: <button data-bal-open="index.php?p=coop.member&id=..&drill=share">.
   A click opens a window over the page with the balance by product, account or bill code (level 1); a line of it
   opens its transactions (level 2); Back returns to the list. The views are the page's own (the same URL asked with
   X-Requested-With: fetch); Print opens the view on a page of its own (print=1).

   A panel marked data-bal-auto="url" (data-bal-auto-key="p3") opens its window when the page loads: the link of a
   report to a member's balance. No framework; Bootstrap's modal.
   ===================================================================== */
(function () {
  'use strict';
  if (window.MemberBalances) return;

  let modal = null;
  let stack = [];      // [{url, html, title, sub, scroll}]
  let base = '';
  let canPrint = false;
  let seq = 0;

  const esc = (s) => String(s == null ? '' : s).replace(/[&<>"']/g, (c) => ({ '&': '&amp;', '<': '&lt;', '>': '&gt;', '"': '&quot;', "'": '&#39;' }[c]));

  function build() {
    if (modal) return modal;
    const el = document.createElement('div');
    el.className = 'modal fade bal-modal';
    el.id = 'balModal';
    el.tabIndex = -1;
    el.setAttribute('aria-labelledby', 'balModalTitle');
    el.setAttribute('aria-hidden', 'true');
    el.innerHTML = ''
      + '<div class="modal-dialog modal-xl modal-dialog-scrollable modal-fullscreen-md-down"><div class="modal-content">'
      + '<div class="modal-header bal-modal-head">'
      + '<button type="button" class="btn bal-back" data-bal-back hidden aria-label="Back to the list"><i class="bi bi-arrow-left" aria-hidden="true"></i><span>Back</span></button>'
      + '<div class="bal-modal-titles"><h2 class="modal-title" id="balModalTitle">Balance</h2><div class="bal-modal-sub" data-bal-subline></div></div>'
      + '<button type="button" class="btn-close" data-bs-dismiss="modal" aria-label="Close"></button></div>'
      + '<div class="modal-body bal-modal-body" data-bal-body aria-live="polite"></div>'
      + '<div class="modal-footer bal-modal-foot">'
      + '<a class="btn btn-outline-primary btn-sm" data-bal-printlink target="_blank" rel="noopener" href="#" hidden><i class="bi bi-printer" aria-hidden="true"></i> Print</a>'
      + '<button type="button" class="btn btn-secondary btn-sm" data-bs-dismiss="modal">Close</button></div>'
      + '</div></div>';
    document.body.appendChild(el);
    el.addEventListener('hidden.bs.modal', () => { stack = []; seq++; });
    modal = el;
    return el;
  }

  function loading() {
    return '<div class="bal-loading" role="status"><span class="bal-sk w-40"></span><span class="bal-sk w-100"></span><span class="bal-sk w-100"></span><span class="bal-sk w-70"></span>'
      + '<span class="visually-hidden">Loading...</span></div>';
  }

  function show(entry) {
    const m = build();
    const body = m.querySelector('[data-bal-body]');
    body.innerHTML = entry.html;
    m.querySelector('#balModalTitle').textContent = entry.title;
    m.querySelector("[data-bal-subline]").textContent = entry.sub;
    m.querySelector('[data-bal-back]').hidden = stack.length < 2;
    const pl = m.querySelector('[data-bal-printlink]');
    pl.hidden = !canPrint || !entry.url;
    if (entry.url) pl.href = entry.url + '&print=1';
    body.scrollTop = entry.scroll || 0;
    // the focus stays in the window (Esc closes it, Tab moves through it): on Back in a list, else on the window
    if (!m.contains(document.activeElement) || document.activeElement === document.body) {
      const back = m.querySelector('[data-bal-back]');
      (stack.length > 1 && !back.hidden ? back : m).focus({ preventScroll: true });
    }
  }

  function load(url, push) {
    const m = build();
    const body = m.querySelector('[data-bal-body]');
    const mine = ++seq;
    if (push && stack.length) stack[stack.length - 1].scroll = body.scrollTop;
    body.setAttribute('aria-busy', 'true');
    body.innerHTML = loading();
    m.querySelector('[data-bal-back]').hidden = !push || stack.length < 1;
    return fetch(url, { credentials: 'same-origin', headers: { 'X-Requested-With': 'fetch' } })
      .then((r) => (r.ok ? r.text() : Promise.reject(r.status)))
      .then((html) => {
        if (mine !== seq) return;
        const box = document.createElement('div');
        box.innerHTML = html;
        const v = box.querySelector('.bal-view');
        const entry = { url, html, title: v ? v.dataset.balTitle : 'Balance', sub: v ? v.dataset.balSub : '', scroll: 0 };
        if (push) stack.push(entry); else stack = [entry];
        show(entry);
      })
      .catch(() => {
        if (mine !== seq) return;
        body.innerHTML = '<div class="bal-empty">The balance could not be loaded. Close the window and try again.</div>';
      })
      .finally(() => { if (mine === seq) body.removeAttribute('aria-busy'); });
  }

  function open(url, print, key) {
    base = url;
    canPrint = !!print;
    stack = [];
    const m = build();
    window.bootstrap.Modal.getOrCreateInstance(m).show();
    load(url, false).then(() => { if (key) load(base + '&key=' + encodeURIComponent(key), true); });
  }

  function back() {
    if (stack.length < 2) return;
    seq++;
    stack.pop();
    show(stack[stack.length - 1]);
    const m = build();
    const body = m.querySelector('[data-bal-body]');
    const again = body.querySelector('[data-bal-drill]');
    if (again) again.focus({ preventScroll: true });
  }

  function drill(row) {
    if (!base || !row.dataset.balDrill) return;
    load(base + '&key=' + encodeURIComponent(row.dataset.balDrill), true);
  }

  document.addEventListener('click', (e) => {
    const opener = e.target.closest('[data-bal-open]');
    if (opener) {
      e.preventDefault();
      open(opener.dataset.balOpen, opener.hasAttribute('data-bal-print'));
      return;
    }
    if (!modal || !modal.contains(e.target)) return;
    if (e.target.closest('[data-bal-back]')) { back(); return; }
    const row = e.target.closest('tr[data-bal-drill]');
    if (row && !e.target.closest('a')) drill(row);
  });

  document.addEventListener('keydown', (e) => {
    if (!modal || !modal.contains(e.target)) return;
    const row = e.target.closest('tr[data-bal-drill]');
    if (row && (e.key === 'Enter' || e.key === ' ')) { e.preventDefault(); drill(row); return; }
    if (e.key === 'Backspace' && stack.length > 1 && !e.target.closest('input, textarea, select')) { e.preventDefault(); back(); }
  });

  // a report's link to a balance: the page opens with its window
  function auto() {
    const panel = document.querySelector('[data-bal-auto]');
    if (!panel || !window.bootstrap) return;
    const btn = panel.querySelector('[data-bal-open]');
    open(panel.dataset.balAuto, btn ? btn.hasAttribute('data-bal-print') : false, panel.dataset.balAutoKey || '');
  }
  if (document.readyState === 'loading') document.addEventListener('DOMContentLoaded', auto); else auto();

  window.MemberBalances = { open, back, esc };
})();
