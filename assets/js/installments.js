/* =====================================================================
   The installment part of the invoice form (version 80, workbook v37): as the items, the downpayment, the terms or the
   mode of payment change, the figures follow:
     Amount / Less: Downpayment / Net Amount for Installment / Terms / Monthly (or Semi-Monthly) Payment Due
   The schedule is worked out by the server (a=preview), the same way it is saved, and shown by View Amortization.
   The first due date follows the invoice date and the mode until it is typed. No framework.
   ===================================================================== */
(function () {
  'use strict';
  const card = document.getElementById('insForm');
  if (!card) return;
  const { num, r2, fmt } = window.AppFmt || {
    num: (v) => { const n = parseFloat(String(v ?? '').replace(/,/g, '')); return Number.isFinite(n) ? n : 0; },
    r2: (v) => Math.round((v + Number.EPSILON) * 100) / 100,
    fmt: (v) => Number(v).toLocaleString('en-US', { minimumFractionDigits: 2, maximumFractionDigits: 2 }),
  };
  const $ = (id) => document.getElementById(id);
  const fig = (k) => card.querySelector('[data-ins="' + k + '"]');
  const totalEl = document.querySelector('[data-total="main-total"]');
  const terms = $('insTerms');
  const mode = $('insMode');
  const first = $('insFirst');
  const how = $('insDownHow');
  const down = $('insDown');
  const pay = $('insDownPay');
  const fixed = $('insDownFixed');
  const dateIn = document.querySelector('#txnForm input[name="txn_date"]');
  let firstTyped = first.value !== '' && card.dataset.edit === '1';
  let last = null;
  let timer = null;
  let seq = 0;

  const total = () => (totalEl ? num(totalEl.textContent) : 0);
  const downAmt = () => {
    if (fixed) return num(fixed.value);
    return how && how.value !== 'none' ? num(down.value) : 0;
  };

  // what the downpayment asks for, by how it was received
  function showHow() {
    if (!how) return;
    card.querySelectorAll('[data-ins-show]').forEach((el) => { el.hidden = el.dataset.insShow !== how.value; });
    down.disabled = how.value === 'none';
    if (how.value === 'none') down.value = '';
    if (how.value === 'apply' && pay && pay.value && down.value.trim() === '') fillFromPayment();
  }
  function fillFromPayment() {
    let left = {};
    try { left = JSON.parse(pay.dataset.left || '{}'); } catch (e) { left = {}; }
    const avail = num(left[pay.value]);
    // a payment bigger than the invoice: the downpayment takes what leaves at least one centavo per amortization
    if (avail > 0) down.value = Math.min(avail, Math.max(0, r2(total() - 0.01))).toFixed(2);
  }

  function paint(d) {
    const t = total();
    const dp = downAmt();
    fig('total').textContent = fmt(t);
    fig('down').textContent = fmt(dp);
    fig('net').textContent = fmt(Math.max(0, r2(t - dp)));
    const label = (mode.value === 'semi_monthly' ? 'Semi-Monthly' : 'Monthly') + ' Payment Due';
    fig('due-label').textContent = label;
    const termText = terms.value ? terms.options[terms.selectedIndex].textContent.trim() : '';
    fig('terms').textContent = termText ? termText + ', ' + (mode.value === 'semi_monthly' ? 'Semi-Monthly' : 'Monthly') + (d && d.ok ? ' (' + d.count + ')' : '') : '';
    fig('each').textContent = d && d.ok ? fmt(num(d.each)) : '';
    const note = fig('note');
    note.classList.toggle('text-danger', !!(d && !d.ok && t > 0));
    note.textContent = !d ? '' : d.ok
      ? d.count + ' amortizations of ' + fmt(num(d.each)) + ' from ' + (d.first_due || '') + ' to ' + d.last_due + '. No interest.'
      : (t > 0 ? d.error : 'Add the items: their total is the amount of the installment.');
    $('insView').disabled = !(d && d.ok);
  }

  // the schedule as the server works it out
  function ask() {
    clearTimeout(timer);
    timer = setTimeout(() => {
      const my = ++seq;
      const q = new URLSearchParams({ total: total().toFixed(2), down: downAmt().toFixed(2), terms_id: terms.value, pay_mode: mode.value,
        first_due: first.value, txn_date: dateIn ? dateIn.value : '' });
      fetch(card.dataset.preview + '&' + q.toString(), { credentials: 'same-origin', headers: { Accept: 'application/json', 'X-Requested-With': 'fetch' } })
        .then((r) => r.json())
        .then((d) => {
          if (my !== seq) return;            // an older answer: a newer one is on its way
          if (!firstTyped && d.proposed && first.value !== d.proposed) { first.value = d.proposed; ask(); return; }
          last = d;
          paint(d);
        })
        .catch(() => { if (my === seq) paint({ ok: false, error: 'The schedule could not be worked out: no connection to the server.' }); });
    }, 220);
  }

  first.addEventListener('input', () => { firstTyped = first.value !== ''; });
  [terms, mode, first, how, down, pay, dateIn].forEach((el) => el && el.addEventListener('change', () => {
    if (el === how) showHow();
    if (el === pay && pay.value) fillFromPayment();
    if ((el === mode || el === dateIn) && !firstTyped) first.value = '';
    paint(last); ask();
  }));
  if (down) down.addEventListener('input', () => { paint(last); ask(); });
  // the items change the total
  if (totalEl && window.MutationObserver) new MutationObserver(() => { paint(last); ask(); }).observe(totalEl, { childList: true, characterData: true, subtree: true });

  // View Amortization: the schedule in a window
  $('insView').addEventListener('click', () => {
    if (!last || !last.ok) return;
    const esc = (v) => String(v ?? '').replace(/[&<>'"]/g, (c) => ({ '&': '&amp;', '<': '&lt;', '>': '&gt;', "'": '&#39;', '"': '&quot;' }[c]));
    const rows = last.rows.map((r) => '<tr><td>' + esc(r.no) + '</td><td>' + esc(r.due) + '</td><td class="num">' + esc(r.amount) + '</td></tr>').join('');
    $('insModalBody').innerHTML = '<table class="table table-sm ins-figures mb-3">'
      + '<tr><td>Amount</td><td class="num">' + fmt(total()) + '</td></tr>'
      + '<tr><td>Less: Downpayment</td><td class="num">' + fmt(downAmt()) + '</td></tr>'
      + '<tr class="ins-net"><td>Net Amount for Installment</td><td class="num">' + fmt(num(last.net)) + '</td></tr>'
      + '<tr><td>Terms</td><td class="num">' + esc(fig('terms').textContent) + '</td></tr>'
      + '<tr class="ins-pay"><td>' + esc(fig('due-label').textContent) + '</td><td class="num">' + fmt(num(last.each)) + '</td></tr></table>'
      + '<div class="table-responsive"><table class="table table-sm table-striped mb-0 ins-sched"><thead><tr><th>No.</th><th>Due date</th><th class="num">Amount due</th></tr></thead><tbody>'
      + rows + '</tbody><tfoot><tr class="fw-semibold"><td colspan="2">Total</td><td class="num">' + esc(last.total) + '</td></tr></tfoot></table></div>';
    window.bootstrap.Modal.getOrCreateInstance($('insModal')).show();
  });

  showHow();
  paint(null);
  ask();
})();
