/*
 * Members & Others > Imported Records (modules/coop/imported_records.php).
 *
 * Each record's buttons open one window: Edit (a savings balance, a time deposit, a water bill balance), Correct (a
 * loan: its amounts and terms, the loan as it will be shown as you type), Charges (past due interest and penalties
 * added to a loan, or taken off) and Delete. The window reads the record from the page, sends the correction with its
 * reason, and the page is shown again with what was done.
 * Version 69: View Amortization and View Ledger (a loan's row, and the footer of the window that corrects it) open the
 * loan's amortization schedule or loan ledger in a second window; opened from the correction, closing it goes back to
 * the correction as it was left.
 */
(function () {
  'use strict';
  const root = document.getElementById('imr');
  const modalEl = document.getElementById('imrModal');
  if (!root || !modalEl) return;
  const cfg = JSON.parse(root.getAttribute('data-cfg') || '{}');
  const body = modalEl.querySelector('[data-imr-body]');
  const titleEl = modalEl.querySelector('[data-imr-title]');
  const subEl = modalEl.querySelector('[data-imr-sub]');
  const icoEl = modalEl.querySelector('[data-imr-ico]');
  const noteEl = modalEl.querySelector('[data-imr-note]');
  const saveBtn = modalEl.querySelector('[data-imr-save]');
  const viewsEl = modalEl.querySelector('[data-imr-views]');
  const pickHome = document.getElementById('imrMemberPickHome');
  const modal = window.bootstrap ? window.bootstrap.Modal.getOrCreateInstance(modalEl) : null;
  const esc = (s) => String(s === null || s === undefined ? '' : s).replace(/[&<>"']/g, (c) => ({ '&': '&amp;', '<': '&lt;', '>': '&gt;', '"': '&quot;', "'": '&#39;' }[c]));
  const debounce = (fn, ms) => { let t = null; return (...a) => { clearTimeout(t); t = setTimeout(() => fn(...a), ms); }; };
  const money = (v) => {
    const n = Number(String(v === null || v === undefined ? '' : v).replace(/[^0-9.\-]/g, ''));
    return isFinite(n) ? n.toLocaleString('en-US', { minimumFractionDigits: 2, maximumFractionDigits: 2 }) : String(v);
  };
  let state = null;        // {action, kind, id, rec}
  let seq = 0;
  let aside = null;        // version 69: what to do once the correction window is put aside (open the loan's view)

  /** A request to the page: the answer as JSON, or an Error with the message of the server */
  function call(method, params) {
    let url = cfg.url;
    const opt = { method: method, credentials: 'same-origin', headers: { Accept: 'application/json' } };
    if (method === 'GET') {
      url += (url.indexOf('?') < 0 ? '?' : '&') + new URLSearchParams(params).toString();
    } else {
      const fd = new FormData();
      fd.append('_csrf', cfg.csrf);
      Object.keys(params).forEach((k) => {
        const v = params[k];
        if (v && typeof v === 'object') Object.keys(v).forEach((f) => fd.append(k + '[' + f + ']', v[f] === null || v[f] === undefined ? '' : v[f]));
        else fd.append(k, v === null || v === undefined ? '' : v);
      });
      opt.body = fd;
    }
    return fetch(url, opt).then((r) => r.text().then((t) => {
      let j = null;
      try { j = JSON.parse(t); } catch (e) { j = null; }
      if (!j) {
        throw new Error(r.status === 403 ? 'Your session expired: refresh the page and log in again.'
          : 'The server did not answer as expected (' + r.status + '). ' + t.replace(/<[^>]+>/g, ' ').replace(/\s+/g, ' ').trim().slice(0, 240));
      }
      if (!r.ok || j.error) throw new Error(j.error || 'The server refused the request (' + r.status + ').');
      return j;
    }));
  }

  // ------------------------------------------------------------------ pieces of the window
  const facts = (pairs) => '<dl class="imr-facts">' + pairs.filter((p) => p[1] !== '' && p[1] !== null && p[1] !== undefined)
    .map((p) => '<div><dt>' + esc(p[0]) + '</dt><dd>' + (p[2] ? p[1] : esc(p[1])) + '</dd></div>').join('') + '</dl>';
  const field = (name, label, value, o) => {
    o = o || {};
    const id = 'imrF_' + name;
    const attrs = (o.money ? ' inputmode="decimal" data-imr-money autocomplete="off"' : '') + (o.type === 'date' ? '' : '') + (o.placeholder ? ' placeholder="' + esc(o.placeholder) + '"' : '')
      + (o.min ? ' min="' + esc(o.min) + '"' : '') + (o.max ? ' max="' + esc(o.max) + '"' : '') + (o.required ? ' required' : '');
    const input = o.options
      ? '<select class="form-select form-select-sm" id="' + id + '" name="' + name + '" data-no-combo>' + Object.keys(o.options).map((k) => '<option value="' + esc(k) + '"' + (k === value ? ' selected' : '') + '>' + esc(o.options[k]) + '</option>').join('') + '</select>'
      : '<input class="form-control form-control-sm' + (o.money ? ' text-end' : '') + '" type="' + (o.type || 'text') + '" id="' + id + '" name="' + name + '" value="' + esc(o.money && value !== '' ? money(value) : value) + '"' + attrs + '>';
    return '<div class="' + (o.cls || 'col-sm-6') + '"><label class="form-label" for="' + id + '">' + esc(label) + '</label>' + input
      + (o.hint ? '<div class="form-text">' + esc(o.hint) + '</div>' : '') + '<div class="invalid-feedback" data-for="' + esc(name) + '"></div></div>';
  };
  const reasonBox = (label) => '<div class="imr-reason-box"><label class="form-label" for="imrReason">' + esc(label || 'Reason for the correction') + '</label>'
    + '<textarea class="form-control form-control-sm" id="imrReason" name="reason" rows="2" maxlength="255" required placeholder="Why it is corrected (kept with the correction and in the audit trail)"></textarea></div>';
  const problem = (msg) => '<div class="alert alert-danger small imr-problem" role="alert"><i class="bi bi-exclamation-triangle" aria-hidden="true"></i> ' + esc(msg) + '</div>';
  const imported = (r) => r.cut_off + ', ' + r.source + (r.batch ? ' ' + r.batch : '') + (r.file ? ' (' + r.file + ')' : '');

  function form() { return body.querySelector('form'); }
  function values() {
    const f = form();
    const out = {};
    if (!f) return out;
    f.querySelectorAll('input[name], select[name], textarea[name]').forEach((el) => {
      if (el.name === 'reason') return;
      const m = el.name.match(/^f\[(.+)\]$/);
      const key = m ? m[1] : el.name;
      out[key] = el.hasAttribute('data-imr-money') ? el.value.replace(/,/g, '').trim() : el.value.trim();
    });
    return out;
  }
  function reason() { const r = body.querySelector('#imrReason'); return r ? r.value.trim() : ''; }
  function showProblem(msg) {
    const box = body.querySelector('[data-imr-problem]');
    if (box) { box.innerHTML = msg ? problem(msg) : ''; if (msg) box.scrollIntoView({ block: 'nearest' }); }
  }
  function clearInvalid() { body.querySelectorAll('.is-invalid').forEach((el) => el.classList.remove('is-invalid')); }
  function markInvalid(fields, msg) {
    (fields || []).forEach((name) => {
      const el = body.querySelector('[name="' + name + '"]');
      if (el) { el.classList.add('is-invalid'); const fb = body.querySelector('.invalid-feedback[data-for="' + name + '"]'); if (fb) fb.textContent = msg; }
    });
  }
  function busy(on, label) {
    saveBtn.disabled = !!on;
    if (on) { saveBtn.dataset.label = saveBtn.dataset.label || saveBtn.innerHTML; saveBtn.innerHTML = '<span class="spinner-border spinner-border-sm me-1" aria-hidden="true"></span>' + esc(label || 'Saving'); }
    else if (saveBtn.dataset.label) { saveBtn.innerHTML = saveBtn.dataset.label; delete saveBtn.dataset.label; }
  }
  function head(title, sub, icon, tone) {
    titleEl.textContent = title;
    subEl.textContent = sub || '';
    icoEl.innerHTML = '<i class="bi bi-' + icon + '" aria-hidden="true"></i>';
    icoEl.className = 'imr-mico' + (tone ? ' is-' + tone : '');
  }
  function footer(label, tone, note) {
    if (viewsEl) viewsEl.hidden = true;
    modalEl.querySelector('.modal-footer').classList.remove('has-views');
    saveBtn.hidden = !label;
    saveBtn.className = 'btn ' + (tone === 'danger' ? 'btn-danger' : 'btn-primary');
    saveBtn.innerHTML = label || '';
    delete saveBtn.dataset.label;
    saveBtn.disabled = false;
    noteEl.textContent = note || '';
  }
  function bindMoney() {
    body.querySelectorAll('[data-imr-money]').forEach((el) => {
      el.addEventListener('blur', () => { const v = el.value.replace(/,/g, '').trim(); if (v !== '' && isFinite(Number(v))) el.value = money(v); });
    });
  }
  function done(res) {
    busy(false);
    if (modal) modal.hide();
    window.location.reload();
    return res;
  }

  // ------------------------------------------------------------------ opening the window
  root.addEventListener('click', (e) => {
    const b = e.target.closest('[data-imr]');
    if (!b || b.disabled) return;
    open(b.getAttribute('data-imr'), b.getAttribute('data-kind'), b.getAttribute('data-id'));
  });

  function open(action, kind, id) {
    state = { action: action, kind: kind, id: id, rec: null };
    head(action === 'delete' ? 'Delete' : (action === 'charges' ? 'Past due interest and penalties' : 'Correct'), '', action === 'delete' ? 'trash3' : (action === 'charges' ? 'plus-slash-minus' : 'pencil-square'), action === 'delete' ? 'danger' : '');
    footer('', '', '');
    body.innerHTML = '<div class="imr-loading"><span class="spinner-border spinner-border-sm" aria-hidden="true"></span> Loading the record</div>';
    if (modal) modal.show();
    const mine = ++seq;
    call('GET', { a: 'record', kind: kind, id: id }).then((j) => {
      if (mine !== seq) return;
      state.rec = j.record;
      render();
    }).catch((err) => { body.innerHTML = problem(err.message); });
  }

  modalEl.addEventListener('hidden.bs.modal', () => {
    // version 69: put aside to show the loan's schedule or ledger: kept as it is, shown again when that window closes
    if (aside) { const go = aside; aside = null; go(); return; }
    // the member picker goes home, ready for the next window
    const mp = body.querySelector('.imr-mp');
    if (mp && pickHome) pickHome.appendChild(mp);
    body.innerHTML = '';
    state = null;
  });

  function render() {
    const r = state.rec;
    if (state.action === 'delete') return renderDelete(r);
    if (state.action === 'charges') return renderCharges(r);
    if (r.kind === 'savings') return renderSavings(r);
    if (r.kind === 'td') return renderTd(r);
    if (r.kind === 'loans') return renderLoan(r);
    return renderWater(r);
  }

  // ------------------------------------------------------------------ savings
  function renderSavings(r) {
    head('Correct the savings balance', r.member + ', account ' + r.account_no, 'piggy-bank');
    body.innerHTML = '<div data-imr-problem></div>'
      + facts([['Member', r.member + ' (' + r.member_no + ')'], ['Account', r.account_no + ', ' + r.product], ['Imported', imported(r)], ['Imported balance', r.amount_text], ['Balance now', r.balance]])
      + '<form class="row g-3 imr-form" novalidate>' + field('f[amount]', 'Imported balance', r.amount, { money: true, cls: 'col-sm-6', hint: 'What the account had at the cut-off date. To take it away, use Delete.' })
      + '<div class="col-12">' + reasonBox() + '</div></form>';
    bindMoney();
    footer('<i class="bi bi-check2" aria-hidden="true"></i> Save the correction', '', 'The difference is posted on ' + r.cut_off + ' against the offset of the import.');
  }

  // ------------------------------------------------------------------ time deposits
  function renderTd(r) {
    head('Correct the time deposit', r.member + ', certificate ' + r.certificate, 'safe2');
    body.innerHTML = '<div data-imr-problem></div>'
      + facts([['Member', r.member + ' (' + r.member_no + ')'], ['Certificate', r.certificate + ', account ' + r.account_no], ['Product', r.product], ['Placed', r.placed], ['Imported', imported(r)],
        ['Matures', r.maturity + ', ' + r.maturity_value]])
      + '<form class="row g-3 imr-form" novalidate><div class="col-12 imr-mp-slot" data-mp-slot></div>'
      + field('f[principal]', 'Principal', r.principal, { money: true, cls: 'col-sm-6 col-lg-3' })
      + field('f[accrued_interest]', 'Accrued interest', r.accrued, { money: true, cls: 'col-sm-6 col-lg-3', hint: 'At the cut-off date.' })
      + field('f[term]', 'Term', r.term, { cls: 'col-sm-6 col-lg-3', placeholder: '180, 6 months, 1 year', hint: 'Days, months or years from the date placed.' })
      + field('f[rate]', 'Rate % a year', r.rate, { cls: 'col-sm-6 col-lg-3', hint: 'Blank: the product\'s rate.' })
      + '<div class="col-12"><div class="imr-preview" data-imr-preview aria-live="polite"></div></div>'
      + '<div class="col-12">' + reasonBox() + '</div></form>';
    // the member picker of the page, moved in and set to the member of the time deposit
    const mp = pickHome ? pickHome.querySelector('.imr-mp') : null;
    if (mp) {
      body.querySelector('[data-mp-slot]').appendChild(mp);
      mp.querySelector('input[type="hidden"]').value = r.member_id;
      mp.querySelector('input[type="search"]').value = r.member + ' (' + r.member_no + ')';
      const help = mp.querySelector('.form-text') || document.createElement('div');
      help.className = 'form-text';
      help.textContent = 'Choose another member to move the time deposit (its account) to that member.';
      mp.appendChild(help);
    }
    bindMoney();
    const preview = body.querySelector('[data-imr-preview]');
    const work = debounce(() => {
      const mine = ++seq;
      call('POST', { a: 'preview', kind: 'td', id: r.id, f: values() }).then((j) => {
        if (mine !== seq) return;
        preview.className = 'imr-preview';
        preview.innerHTML = '<i class="bi bi-calendar2-check" aria-hidden="true"></i><span>' + esc(j.days) + ' days at ' + esc(j.rate) + ' %' + (j.rate_note ? ' (' + esc(j.rate_note) + ')' : '')
          + ': matures <strong>' + esc(j.maturity) + '</strong>, maturity value <strong>' + esc(j.maturity_value) + '</strong> (interest ' + esc(j.interest) + ').</span>';
      }).catch((err) => { if (mine === seq) { preview.className = 'imr-preview is-bad'; preview.innerHTML = '<i class="bi bi-exclamation-circle" aria-hidden="true"></i><span>' + esc(err.message) + '</span>'; } });
    }, 350);
    form().addEventListener('input', (e) => { if (e.target.name !== 'reason') work(); });
    body.addEventListener('member:picked', work);
    work();
    footer('<i class="bi bi-check2" aria-hidden="true"></i> Save the correction', '', 'Amounts and the member are corrected by a voucher on ' + r.cut_off + '.');
  }

  // ------------------------------------------------------------------ loans
  function renderLoan(r) {
    const t = r.terms;
    head('Correct the loan', r.member + ', loan ' + r.loan_no, 'cash-coin');
    const modes = r.modes;
    const amorts = r.amorts;
    let fields = '';
    if (r.origin === 'former') {
      fields = '<div class="col-12 imr-group">The loan as it was released</div>'
        + field('f[principal]', 'Principal loan', t.principal, { money: true, cls: 'col-sm-6 col-lg-4' })
        + field('f[release_date]', 'Release date', t.release_date, { type: 'date', cls: 'col-sm-6 col-lg-4', max: r.cut_off_iso })
        + field('f[rate]', 'Interest rate % a year', t.rate, { cls: 'col-sm-6 col-lg-4', hint: '18, or 1.5% a month' })
        + field('f[term]', 'Term', t.term, { cls: 'col-sm-6 col-lg-4', placeholder: '12 months, 180 days' })
        + field('f[mode]', 'Mode of payment', t.mode, { options: modes, cls: 'col-sm-6 col-lg-4' })
        + field('f[amort_type]', 'Amortization type', t.amort_type, { options: amorts, cls: 'col-sm-6 col-lg-4' })
        + field('f[first_due]', 'First due date', t.first_due, { type: 'date', cls: 'col-sm-6 col-lg-4', hint: 'Blank: one period after the release date.' })
        + '<div class="col-12 imr-group">Paid up to the cut-off date, ' + esc(r.cut_off) + '</div>'
        + field('f[principal_paid]', 'Principal paid', t.principal_paid, { money: true, cls: 'col-sm-4' })
        + field('f[interest_paid]', 'Interest paid', t.interest_paid, { money: true, cls: 'col-sm-4' })
        + field('f[penalties_paid]', 'Penalties paid', t.penalties_paid, { money: true, cls: 'col-sm-4' })
        + '<div class="col-12 imr-group">Unpaid at the cut-off date</div>'
        + field('f[past_due_interest]', 'Past due interest', t.past_due_interest, { money: true, cls: 'col-sm-4', placeholder: 'Worked out', hint: 'Blank: worked out by the program.' })
        + field('f[overdue_penalties]', 'Overdue penalties', t.overdue_penalties, { money: true, cls: 'col-sm-4', placeholder: 'Worked out', hint: 'Blank: worked out by the program.' })
        + field('f[accrued_interest]', 'Accrued interest', t.accrued_interest, { money: true, cls: 'col-sm-4', hint: 'Already income in the former books.' });
    } else {
      fields = '<div class="col-12 imr-group">The balance at the cut-off date, ' + esc(r.cut_off) + '</div>'
        + field('f[principal_balance]', 'Principal balance', t.principal_balance, { money: true, cls: 'col-sm-6 col-lg-3' })
        + field('f[interest_balance]', 'Interest balance', t.interest_balance, { money: true, cls: 'col-sm-6 col-lg-3', placeholder: 'By the schedule', hint: 'Blank: the schedule\'s interest.' })
        + field('f[penalty_balance]', 'Penalty balance', t.penalty_balance, { money: true, cls: 'col-sm-6 col-lg-3' })
        + field('f[accrued_interest]', 'Accrued interest', t.accrued_interest, { money: true, cls: 'col-sm-6 col-lg-3' })
        + '<div class="col-12 imr-group">The remaining amortizations</div>'
        + field('f[first_due]', 'First due date', t.first_due, { type: 'date', cls: 'col-sm-6 col-lg-3' })
        + field('f[term]', 'Remaining term', t.term, { cls: 'col-sm-6 col-lg-3', placeholder: '10 months' })
        + field('f[mode]', 'Mode of payment', t.mode, { options: modes, cls: 'col-sm-6 col-lg-3' })
        + field('f[rate]', 'Interest rate % a year', t.rate, { cls: 'col-sm-6 col-lg-3' });
    }
    body.innerHTML = '<div data-imr-problem></div>'
      + facts([['Member', r.member + ' (' + r.member_no + ')'], ['Loan', r.loan_no + ', ' + r.product], ['Imported', imported(r)],
        ['Balances now', 'Principal ' + r.balances.principal + ', interest ' + r.balances.interest + ', penalties ' + r.balances.penalty], ['Maturity', r.maturity + ', ' + r.schedule.length + ' amortization(s)']])
      + '<form class="row g-3 imr-form" novalidate>' + fields
      + '<div class="col-12"><div class="imr-outcome" data-imr-outcome aria-live="polite"></div></div>'
      + '<div class="col-12">' + reasonBox() + '</div></form>';
    bindMoney();
    const out = body.querySelector('[data-imr-outcome]');
    const work = debounce(() => {
      const mine = ++seq;
      clearInvalid();
      call('POST', { a: 'preview', kind: 'loans', id: r.id, f: values() }).then((j) => {
        if (mine !== seq) return;
        if (j.errors && j.errors.length) {
          j.errors.forEach((e) => markInvalid((e.fields || []).map((f) => 'f[' + f + ']'), e.message));
          out.innerHTML = '<div class="imr-out-bad"><i class="bi bi-exclamation-circle" aria-hidden="true"></i><div>' + j.errors.map((e) => esc(e.message)).join('<br>') + '</div></div>';
          return;
        }
        const changed = (a, b) => a !== b ? ' class="is-changed"' : '';
        out.innerHTML = '<div class="imr-out-head"><strong>The loan as it will be</strong><span>' + esc(j.rows.length) + ' amortization(s) from ' + esc(j.start) + ' to ' + esc(j.maturity) + '</span></div>'
          + '<div class="imr-out-bal"><div' + changed(j.balances.principal, j.was.principal) + '><span>Principal</span><strong>' + esc(j.balances.principal) + '</strong><small>now ' + esc(j.was.principal) + '</small></div>'
          + '<div' + changed(j.balances.interest, j.was.interest) + '><span>Interest</span><strong>' + esc(j.balances.interest) + '</strong><small>now ' + esc(j.was.interest) + '</small></div>'
          + '<div' + changed(j.balances.penalty, j.was.penalty) + '><span>Penalties</span><strong>' + esc(j.balances.penalty) + '</strong><small>now ' + esc(j.was.penalty) + '</small></div></div>'
          + (j.notes && j.notes.length ? '<ul class="imr-out-notes">' + j.notes.map((n) => '<li>' + esc(n) + '</li>').join('') + '</ul>' : '')
          + '<details class="imr-sched"><summary>The amortization schedule</summary><div class="table-responsive"><table class="table table-sm mb-0"><thead><tr><th>No.</th><th>Due</th><th class="text-end">Principal</th><th class="text-end">Interest</th><th class="text-end">Paid</th></tr></thead><tbody>'
          + j.rows.map((x) => '<tr><td>' + esc(x.no) + '</td><td>' + esc(x.due) + '</td><td class="text-end">' + esc(x.principal) + '</td><td class="text-end">' + esc(x.interest) + '</td><td class="text-end">' + esc(x.paid) + '</td></tr>').join('')
          + '</tbody></table></div></details>';
      }).catch((err) => { if (mine === seq) out.innerHTML = '<div class="imr-out-bad"><i class="bi bi-exclamation-circle" aria-hidden="true"></i><div>' + esc(err.message) + '</div></div>'; });
    }, 400);
    form().addEventListener('input', (e) => { if (e.target.name !== 'reason') work(); });
    form().addEventListener('change', (e) => { if (e.target.tagName === 'SELECT') work(); });
    work();
    footer('<i class="bi bi-arrow-repeat" aria-hidden="true"></i> Make the loan again', '', 'A change of the principal balance or accrued interest is posted on ' + r.cut_off + '.');
    // version 69: the loan's schedule and ledger as they are now, from the footer of the window
    if (viewsEl) {
      viewsEl.hidden = false;
      modalEl.querySelector('.modal-footer').classList.add('has-views');
    }
  }

  function renderCharges(r) {
    head('Past due interest and penalties', r.member + ', loan ' + r.loan_no, 'plus-slash-minus');
    const list = r.charges.length
      ? '<div class="imr-charges"><div class="imr-group">Added on this page</div>' + r.charges.map((c) => '<div class="imr-charge" data-charge="' + c.id + '"><div><strong>' + esc(c.kind) + ' ' + esc(c.amount) + '</strong>'
          + '<span>As of ' + esc(c.date) + (c.reason ? ': ' + esc(c.reason) : '') + (c.by ? ', ' + esc(c.by) : '') + '</span></div>'
          + (cfg.canEdit ? '<button type="button" class="btn btn-sm btn-outline-danger" data-uncharge="' + c.id + '"><i class="bi bi-x-lg" aria-hidden="true"></i> Take off</button>' : '') + '</div>').join('') + '</div>'
      : '';
    body.innerHTML = '<div data-imr-problem></div>'
      + facts([['Member', r.member + ' (' + r.member_no + ')'], ['Loan', r.loan_no + ', ' + r.product], ['Imported', imported(r)],
        ['Balances now', 'Principal ' + r.balances.principal + ', interest ' + r.balances.interest + ', penalties ' + r.balances.penalty]])
      + '<form class="row g-3 imr-form" novalidate>'
      + field('date', 'As of', r.cut_off_iso, { type: 'date', cls: 'col-sm-4', min: r.cut_off_iso, max: r.today, hint: 'From the cut-off date to today.' })
      + field('pdi', 'Past due interest', '', { money: true, cls: 'col-sm-4', placeholder: '0.00', hint: 'An amortization due on that date.' })
      + field('pen', 'Penalties', '', { money: true, cls: 'col-sm-4', placeholder: '0.00', hint: 'Added to the penalty balance.' })
      + '<div class="col-12">' + reasonBox('Reason') + '</div></form>' + list;
    bindMoney();
    body.querySelectorAll('[data-uncharge]').forEach((b) => b.addEventListener('click', () => {
      const row = b.closest('.imr-charge');
      if (row.querySelector('.imr-uncharge')) return;
      const box = document.createElement('div');
      box.className = 'imr-uncharge';
      box.innerHTML = '<label class="form-label small" for="imrUn' + b.dataset.uncharge + '">Why it is taken off</label><div class="imr-uncharge-row"><input class="form-control form-control-sm" id="imrUn' + b.dataset.uncharge + '" maxlength="255">'
        + '<button type="button" class="btn btn-sm btn-danger">Take it off</button></div>';
      row.appendChild(box);
      const input = box.querySelector('input');
      input.focus();
      box.querySelector('button').addEventListener('click', () => {
        box.querySelector('button').disabled = true;
        call('POST', { a: 'uncharge', kind: 'loans', id: r.id, charge: b.dataset.uncharge, reason: input.value.trim() }).then(done)
          .catch((err) => { box.querySelector('button').disabled = false; showProblem(err.message); });
      });
    }));
    footer(r.charge_lock ? '' : '<i class="bi bi-plus-lg" aria-hidden="true"></i> Add to the loan', '', r.charge_lock || 'In the loan\'s ledger: income when collected, as the import and Post Loan Penalties put them.');
  }

  // ------------------------------------------------------------------ water bills
  function renderWater(r) {
    head('Correct the bill balance', r.member + ', account ' + r.account, 'droplet-half');
    const sched = r.schedule && r.schedule.length ? ['Installments', r.schedule.map((s) => s.due + ' ' + s.amount).join('; ')] : ['', ''];
    body.innerHTML = '<div data-imr-problem></div>'
      + facts([['Bill', r.type_label + (r.code ? ', ' + r.code + (r.code_name && r.code_name.toLowerCase() !== r.code.toLowerCase() ? ' (' + r.code_name + ')' : '') : '') + ', no. ' + r.bill_no], ['Member / customer', r.member + ', account ' + r.account], ['Bill date', r.bill_date],
        ['Uploaded', r.upload + ', ' + r.source + (r.file ? ' (' + r.file + ')' : '')], ['Amount', r.amount_text], sched, r.sc_account ? ['Share capital account', r.sc_account] : ['', '']])
      + '<form class="row g-3 imr-form" novalidate>'
      + field('f[amount]', 'Amount', r.amount, { money: true, cls: 'col-sm-5', hint: r.type === 'installment' ? 'Spread again over its ' + r.schedule.length + ' installment(s).' : '' })
      + '<div class="col-sm-7"><label class="form-label" for="imrAcct">Member / customer</label>'
      + '<div class="member-pick imr-wpick" data-imr-wpick><i class="bi bi-search" aria-hidden="true"></i><input type="search" class="form-control form-control-sm" id="imrAcct" value="' + esc(r.member + ' (' + r.account + ')') + '" autocomplete="off" placeholder="Name or water account no.">'
      + '<input type="hidden" name="f[account_no]" value="' + esc(r.account) + '"><div class="member-pick-list" hidden></div></div>'
      + '<div class="form-text">Choose another water-service account to move the bill to it.</div><div class="invalid-feedback" data-for="f[account_no]"></div></div>'
      + (r.type === 'share_capital' ? field('f[sc_account]', 'Share capital account', '', { cls: 'col-sm-6', placeholder: 'When the member has more than one', hint: 'The member\'s share capital account on fixed billing, when there are several.' }) : '')
      + '<div class="col-12">' + reasonBox() + '</div></form>';
    bindMoney();
    bindWaterPick(body.querySelector('[data-imr-wpick]'));
    footer('<i class="bi bi-check2" aria-hidden="true"></i> Save the correction', '', r.type === 'share_capital' ? 'A share capital bill has no journal entry.' : 'Its invoice is voided and the corrected one posted on ' + r.bill_date + '.');
  }

  function bindWaterPick(box) {
    const input = box.querySelector('input[type="search"]');
    const hidden = box.querySelector('input[type="hidden"]');
    const list = box.querySelector('.member-pick-list');
    let items = [];
    let hi = -1;
    const draw = () => {
      if (!items.length) { list.innerHTML = '<div class="mp-none">No water-service account matches "' + esc(input.value) + '"</div>'; list.hidden = false; return; }
      list.innerHTML = items.map((a, i) => '<div class="mp-opt' + (i === hi ? ' is-hi' : '') + '" data-i="' + i + '" role="option"><div><strong>' + esc(a.name) + '</strong><div class="small text-muted">Account ' + esc(a.no) + '</div></div>'
        + '<span class="small ' + (a.active ? 'text-success' : 'text-muted') + '">' + (a.active ? 'Active' : 'Inactive') + '</span></div>').join('');
      list.hidden = false;
    };
    const search = debounce(() => {
      const q = input.value.trim();
      if (q.length < 1) { list.hidden = true; return; }
      fetch(cfg.water + '&q=' + encodeURIComponent(q), { credentials: 'same-origin', headers: { Accept: 'application/json' } }).then((x) => x.json()).then((d) => { items = d.accounts || []; hi = items.length ? 0 : -1; draw(); }).catch(() => {});
    }, 200);
    const pick = (a) => { hidden.value = a.no; input.value = a.name + ' (' + a.no + ')'; list.hidden = true; };
    input.addEventListener('input', () => { hidden.value = ''; search(); });
    input.addEventListener('keydown', (e) => {
      if (list.hidden) return;
      if (e.key === 'ArrowDown') { e.preventDefault(); hi = Math.min(items.length - 1, hi + 1); draw(); }
      else if (e.key === 'ArrowUp') { e.preventDefault(); hi = Math.max(0, hi - 1); draw(); }
      else if (e.key === 'Enter') { if (items[hi]) { e.preventDefault(); pick(items[hi]); } }
      else if (e.key === 'Escape') { e.stopPropagation(); list.hidden = true; }
    });
    list.addEventListener('mousedown', (e) => { const o = e.target.closest('.mp-opt'); if (o) { e.preventDefault(); pick(items[+o.dataset.i]); } });
  }

  // ------------------------------------------------------------------ delete
  function renderDelete(r) {
    const what = {
      savings: ['Delete the imported savings balance', 'piggy-bank', 'The imported balance of ' + r.amount_text + ' is taken off account ' + r.account_no + ' (the account stays open) and taken back from the general ledger on ' + r.cut_off + '.'],
      td: ['Delete the imported time deposit', 'safe2', 'Time deposit ' + r.certificate + ' is cancelled and its account closed; its principal and accrued interest are taken back from the general ledger on ' + r.cut_off + '.'],
      loans: ['Delete the imported loan', 'cash-coin', 'Loan ' + r.loan_no + ' is cancelled, its ledger voided, and its principal balance (and accrued interest) taken back from the general ledger on ' + r.cut_off + '.'],
      water: ['Delete the uploaded bill balance', 'droplet-half', r.type === 'share_capital' ? 'The share capital bill of ' + r.amount_text + ' is cancelled.' : 'The bill of ' + r.amount_text + ' is marked deleted and its invoice voided.'],
    }[r.kind];
    head(what[0], r.title + ', ' + r.member, 'trash3', 'danger');
    const pairs = r.kind === 'loans'
      ? [['Member', r.member + ' (' + r.member_no + ')'], ['Loan', r.loan_no + ', ' + r.product], ['Imported', imported(r)], ['Balances', 'Principal ' + r.balances.principal + ', interest ' + r.balances.interest + ', penalties ' + r.balances.penalty]]
      : r.kind === 'water'
        ? [['Bill', r.type_label + (r.code ? ', ' + r.code + (r.code_name && r.code_name.toLowerCase() !== r.code.toLowerCase() ? ' (' + r.code_name + ')' : '') : '') + ', no. ' + r.bill_no], ['Member / customer', r.member + ', account ' + r.account], ['Uploaded', r.upload], ['Amount', r.amount_text]]
        : r.kind === 'td'
          ? [['Member', r.member + ' (' + r.member_no + ')'], ['Certificate', r.certificate + ', account ' + r.account_no], ['Imported', imported(r)], ['Principal', money(r.principal)], ['Accrued interest', money(r.accrued)]]
          : [['Member', r.member + ' (' + r.member_no + ')'], ['Account', r.account_no + ', ' + r.product], ['Imported', imported(r)], ['Imported balance', r.amount_text]];
    body.innerHTML = '<div data-imr-problem></div>' + facts(pairs)
      + '<div class="imr-warn"><i class="bi bi-exclamation-triangle" aria-hidden="true"></i><span>' + esc(what[2]) + ' The import itself is not changed; the deletion is kept with its reason.</span></div>'
      + '<form class="imr-form" novalidate>' + reasonBox('Reason for deleting') + '</form>';
    footer('<i class="bi bi-trash3" aria-hidden="true"></i> Delete', 'danger', '');
  }

  // ------------------------------------------------------------------ version 69: View Amortization, View Ledger
  const viewEl = document.getElementById('imrView');
  const viewModal = viewEl && window.bootstrap ? window.bootstrap.Modal.getOrCreateInstance(viewEl) : null;
  const vBody = viewEl ? viewEl.querySelector('[data-v-body]') : null;
  const vPrint = viewEl ? viewEl.querySelector('[data-v-print]') : null;
  const vClose = viewEl ? viewEl.querySelector('[data-v-close]') : null;
  const vViews = viewEl ? viewEl.querySelector('[data-v-views]') : null;
  const VIEWS = { amort: ['Amortization Schedule', 'calendar3'], ledger: ['Loan Ledger', 'journal-text'] };
  let view = null;         // {what, id, sub, back}
  let vseq = 0;

  function viewUrl() {
    const all = viewEl.querySelector('[data-v-param]:checked');
    return cfg.view + '&what=' + view.what + '&id=' + encodeURIComponent(view.id) + (view.what === 'ledger' && all && all.value === 'all' ? '&view=all' : '');
  }
  function loadView() {
    const t = VIEWS[view.what];
    viewEl.querySelector('[data-v-title]').textContent = t[0];
    viewEl.querySelector('[data-v-sub]').textContent = view.sub || '';
    viewEl.querySelector('[data-v-ico]').innerHTML = '<i class="bi bi-' + t[1] + '" aria-hidden="true"></i>';
    viewEl.querySelectorAll('[data-v-tab]').forEach((b) => {
      const on = b.getAttribute('data-v-tab') === view.what;
      b.classList.toggle('is-on', on);
      b.setAttribute('aria-selected', on ? 'true' : 'false');
    });
    if (vViews) vViews.hidden = view.what !== 'ledger';
    const url = viewUrl();
    if (vPrint) vPrint.href = url + '&print=1';
    vBody.setAttribute('aria-busy', 'true');
    if (!vBody.firstChild) vBody.innerHTML = '<div class="imr-loading"><span class="spinner-border spinner-border-sm" aria-hidden="true"></span> Loading the loan</div>';
    const mine = ++vseq;
    fetch(url, { credentials: 'same-origin', headers: { 'X-Requested-With': 'fetch' } })
      .then((r) => (r.ok ? r.text() : Promise.reject(new Error(String(r.status)))))
      .then((html) => { if (mine === vseq) vBody.innerHTML = html; })
      .catch(() => { if (mine === vseq) vBody.innerHTML = problem('The loan could not be loaded. Close the window and try again.'); })
      .finally(() => { if (mine === vseq) vBody.removeAttribute('aria-busy'); });
  }
  function openView(what, id, sub, back) {
    if (!viewEl || !viewModal) return;
    view = { what: what, id: id, sub: sub, back: !!back };
    const pb = viewEl.querySelector('#imrLvPb');
    if (pb) pb.checked = true;
    vBody.innerHTML = '';
    if (vClose) vClose.innerHTML = back ? '<i class="bi bi-arrow-left" aria-hidden="true"></i> Back to the correction' : 'Close';
    loadView();
    viewModal.show();
  }
  if (viewEl) {
    // a loan's row
    root.addEventListener('click', (e) => {
      const b = e.target.closest('[data-imr-view]');
      if (!b) return;
      openView(b.getAttribute('data-imr-view'), b.getAttribute('data-id'), b.getAttribute('data-sub'), false);
    });
    // the footer of the correction: the window is put aside (as it was left) and comes back when this one closes
    modalEl.addEventListener('click', (e) => {
      const b = e.target.closest('[data-imr-goview]');
      if (!b || !state || !state.rec) return;
      const r = state.rec;
      const what = b.getAttribute('data-imr-goview');
      aside = () => openView(what, r.id, r.member + ', loan ' + r.loan_no, true);
      if (modal) modal.hide(); else aside();
    });
    viewEl.addEventListener('click', (e) => {
      const t = e.target.closest('[data-v-tab]');
      if (!t || !view || t.getAttribute('data-v-tab') === view.what) return;
      view.what = t.getAttribute('data-v-tab');
      loadView();
    });
    viewEl.addEventListener('change', (e) => { if (e.target.matches('[data-v-param]') && view) loadView(); });
    viewEl.addEventListener('hidden.bs.modal', () => {
      const back = view && view.back;
      view = null;
      vBody.innerHTML = '';
      if (back && modal && state) modal.show();
    });
  }

  // ------------------------------------------------------------------ sending
  saveBtn.addEventListener('click', () => {
    if (!state || !state.rec) return;
    const r = state.rec;
    showProblem('');
    clearInvalid();
    if (reason().length < 5) {
      const box = body.querySelector('#imrReason');
      if (box) { box.classList.add('is-invalid'); box.focus(); }
      showProblem('Write the reason (it is kept with the correction).');
      return;
    }
    let params;
    if (state.action === 'delete') {
      params = { a: 'delete', kind: r.kind, id: r.id, reason: reason() };
      busy(true, 'Deleting');
    } else if (state.action === 'charges') {
      const v = values();
      params = { a: 'charge', kind: 'loans', id: r.id, date: v.date, pdi: v.pdi, pen: v.pen, reason: reason() };
      busy(true, 'Adding');
    } else {
      const v = values();
      if (r.kind === 'water' && !v.account_no) {
        markInvalid(['f[account_no]'], 'Choose the water-service account from the list.');
        return;
      }
      params = { a: 'save', kind: r.kind, id: r.id, f: v, reason: reason() };
      busy(true, 'Saving');
    }
    call('POST', params).then(done).catch((err) => { busy(false); showProblem(err.message); });
  });
})();

// Version 68: a product (or bill code) or the status chosen filters the list at once
(function () {
  'use strict';
  const form = document.querySelector('[data-imr-filters]');
  if (!form) return;
  form.querySelectorAll('select[data-imr-auto]').forEach((sel) => {
    sel.addEventListener('change', () => {
      if (typeof form.requestSubmit === 'function') form.requestSubmit(); else form.submit();
    });
  });
})();
