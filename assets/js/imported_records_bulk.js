/*
 * Members & Others > Imported Records, version 78 (workbook v35): Delete selected.
 *
 * The records of the kind shown are ticked one by one (or every one on the page that can still be deleted), or every
 * record the filters find is chosen at once ("Choose all N found"). Delete selected opens a window: what deleting does,
 * how many records and their amount, one reason for all, and a check that they were looked at. The records are then
 * deleted a few at a time (the page's action bulk_delete; each record as its own Delete deletes it), with the progress
 * shown and a Stop. At the end the window says how many were deleted and lists the ones that could not be, with why.
 */
(function () {
  'use strict';
  const root = document.getElementById('imr');
  const bar = document.querySelector('[data-imr-bulk]');
  const modalEl = document.getElementById('imrBulk');
  if (!root || !bar || !modalEl) return;
  const cfg = JSON.parse(root.getAttribute('data-cfg') || '{}');
  const B = cfg.bulk;
  if (!B) return;
  const $ = (sel, el) => (el || modalEl).querySelector(sel);
  const esc = (s) => String(s === null || s === undefined ? '' : s).replace(/[&<>"']/g, (c) => ({ '&': '&amp;', '<': '&lt;', '>': '&gt;', '"': '&quot;', "'": '&#39;' }[c]));
  const money = (n) => Number(n || 0).toLocaleString('en-US', { minimumFractionDigits: 2, maximumFractionDigits: 2 });
  const count = (n) => Number(n).toLocaleString('en-US');
  const plural = (n, one) => count(n) + ' ' + one + (Number(n) === 1 ? '' : 's');
  const modal = window.bootstrap ? window.bootstrap.Modal.getOrCreateInstance(modalEl) : null;

  const boxes = () => Array.from(root.querySelectorAll('input.imr-sel'));
  const pageAll = root.querySelector('[data-imr-selpage]');
  const allBtn = bar.querySelector('[data-bulk-all]');
  let all = null;          // every record found: {ids, total}, when chosen
  let busy = false;
  let stop = false;

  // what deleting a record of the kind does (as its own Delete does it)
  const WHAT = {
    savings: 'Each imported balance is taken off its account with an adjusting voucher on the date of the import; the account stays open.',
    loans: 'Each imported loan is cancelled: its ledger is voided and its balances are taken back from the general ledger.',
    td: 'Each imported time deposit is cancelled and its account closed; the entries of the import are taken back.',
    water: 'Each uploaded bill balance is marked deleted and its invoice voided (a fixed share capital bill is cancelled).',
  };

  function chosen() {
    if (all) return { n: all.ids.length, ids: all.ids, amount: null };
    const on = boxes().filter((b) => b.checked && !b.disabled);
    return { n: on.length, ids: on.map((b) => Number(b.value)), amount: on.reduce((t, b) => t + Number(b.dataset.amount || 0), 0) };
  }

  function sync() {
    const live = boxes().filter((b) => !b.disabled);
    const on = live.filter((b) => b.checked);
    if (pageAll) {
      pageAll.checked = !!all || (live.length > 0 && on.length === live.length);
      pageAll.indeterminate = !all && on.length > 0 && on.length < live.length;
      pageAll.disabled = live.length === 0 || busy;
    }
    root.querySelectorAll('tr').forEach((tr) => {
      const b = tr.querySelector('input.imr-sel');
      if (b) tr.classList.toggle('is-picked', b.checked);
    });
    const c = chosen();
    bar.hidden = c.n === 0;
    bar.querySelector('[data-bulk-count]').textContent = all
      ? 'All ' + count(all.total) + ' found are chosen'
      : count(c.n) + ' chosen';
    bar.querySelector('[data-bulk-sum]').textContent = all
      ? (all.total > all.ids.length ? 'the first ' + count(all.ids.length) + ' are deleted in one go' : B.showing)
      : (c.amount !== null ? 'Amount ' + money(c.amount) : '');
    if (allBtn) {
      allBtn.hidden = !!all || on.length < live.length || live.length === 0;
    }
  }

  root.addEventListener('change', (e) => {
    if (busy) return;
    if (e.target.matches('input.imr-sel')) {
      all = null;
      sync();
    } else if (e.target.matches('[data-imr-selpage]')) {
      all = null;
      boxes().forEach((b) => { if (!b.disabled) b.checked = e.target.checked; });
      sync();
    }
  });
  bar.querySelector('[data-bulk-clear]').addEventListener('click', () => {
    all = null;
    boxes().forEach((b) => { b.checked = false; });
    sync();
  });

  /** A request to the page, as imported_records.js makes them */
  function call(method, params) {
    let url = cfg.url;
    const opt = { method, credentials: 'same-origin', headers: { Accept: 'application/json' } };
    if (method === 'GET') {
      url += (url.indexOf('?') < 0 ? '?' : '&') + new URLSearchParams(params).toString();
    } else {
      const fd = new FormData();
      fd.append('_csrf', cfg.csrf);
      Object.keys(params).forEach((k) => fd.append(k, params[k] === null || params[k] === undefined ? '' : params[k]));
      opt.body = fd;
    }
    return fetch(url, opt).then((r) => r.text().then((t) => {
      let j = null;
      try { j = JSON.parse(t); } catch (err) { j = null; }
      if (!j) {
        throw new Error(r.status === 403 ? 'Your session expired: refresh the page and log in again.'
          : 'The server did not answer as expected (' + r.status + '). ' + t.replace(/<[^>]+>/g, ' ').replace(/\s+/g, ' ').trim().slice(0, 240));
      }
      if (!r.ok || j.error) throw new Error(j.error || 'The server refused the request (' + r.status + ').');
      return j;
    }));
  }

  if (allBtn) {
    allBtn.addEventListener('click', () => {
      allBtn.disabled = true;
      const label = allBtn.innerHTML;
      allBtn.innerHTML = '<span class="spinner-border spinner-border-sm" aria-hidden="true"></span> Finding them';
      call('GET', Object.assign({ a: 'bulk_ids', kind: B.kind }, B.filters))
        .then((j) => {
          all = { ids: (j.ids || []).map(Number), total: Number(j.total || 0), chunk: Number(j.chunk || 50) };
          boxes().forEach((b) => { if (!b.disabled) b.checked = true; });
          sync();
        })
        .catch((err) => window.alert(err.message))
        .finally(() => { allBtn.disabled = false; allBtn.innerHTML = label; });
    });
  }

  // ------------------------------------------------------------------ the window
  const reasonEl = $('#imrBulkReason');
  const sureEl = $('#imrBulkSure');
  const goBtn = $('[data-b-go]');
  const step = (name) => modalEl.querySelectorAll('[data-b-step]').forEach((el) => { el.hidden = el.getAttribute('data-b-step') !== name; });
  let job = null;  // {ids, n, done, failed, deleted}

  function ready() {
    goBtn.disabled = busy || reasonEl.value.trim().length < 5 || !sureEl.checked;
  }
  reasonEl.addEventListener('input', () => { reasonEl.classList.remove('is-invalid'); ready(); });
  sureEl.addEventListener('change', ready);

  bar.querySelector('[data-bulk-delete]').addEventListener('click', () => {
    const c = chosen();
    if (!c.n) return;
    job = { ids: c.ids.slice(), n: c.n, done: 0, deleted: 0, failed: [] };
    $('[data-b-title]').textContent = 'Delete ' + plural(c.n, 'imported ' + B.one);
    $('[data-b-sub]').textContent = B.title + (all ? ', every record the filters find' : ', the records ticked');
    $('[data-b-what]').innerHTML = esc(WHAT[B.kind] || '') + ' Each one is kept in the corrections of this page with the reason. A record that can no longer be deleted is left as it is and listed at the end.';
    const facts = [['Records', count(c.n)]];
    if (c.amount !== null) facts.push(['Amount', money(c.amount)]);
    if (all) facts.push(['Chosen', B.showing]);
    if (all && all.total > all.ids.length) facts.push(['Not in this run', count(all.total - all.ids.length) + ' more found; delete them in a second run']);
    $('[data-b-facts]').innerHTML = facts.map((f) => '<div><dt>' + esc(f[0]) + '</dt><dd>' + esc(f[1]) + '</dd></div>').join('');
    $('[data-b-sure]').textContent = 'I have checked the ' + plural(c.n, 'record') + ': delete ' + (c.n === 1 ? 'it' : 'them') + '.';
    $('[data-b-go-text]').textContent = 'Delete ' + plural(c.n, 'record');
    $('[data-b-note]').textContent = '';
    reasonEl.value = '';
    reasonEl.classList.remove('is-invalid');
    sureEl.checked = false;
    step('confirm');
    $('[data-b-cancel]').hidden = false;
    goBtn.hidden = false;
    $('[data-b-stop]').hidden = true;
    $('[data-b-done-btn]').hidden = true;
    ready();
    if (modal) modal.show();
    setTimeout(() => reasonEl.focus(), 250);
  });

  function closeWindow() {
    if (busy) return;
    if (modal) modal.hide();
  }
  $('[data-b-x]').addEventListener('click', () => { if (job && job.done > 0) location.reload(); else closeWindow(); });
  $('[data-b-cancel]').addEventListener('click', closeWindow);
  $('[data-b-done-btn]').addEventListener('click', () => { location.reload(); });
  $('[data-b-stop]').addEventListener('click', () => {
    stop = true;
    $('[data-b-stop]').disabled = true;
    $('[data-b-progress]').textContent = 'Stopping after the records being deleted';
  });
  modalEl.addEventListener('hide.bs.modal', (e) => { if (busy) e.preventDefault(); });
  // closed after records were deleted (Escape, the cross): the list is shown again without them
  modalEl.addEventListener('hidden.bs.modal', () => { if (job && job.deleted > 0) location.reload(); });

  function progress() {
    const pct = job.n ? Math.round(job.done * 100 / job.n) : 100;
    $('[data-b-bar]').style.width = pct + '%';
    $('.imr-bprog').setAttribute('aria-valuenow', String(pct));
    if (!stop) $('[data-b-progress]').textContent = 'Deleting ' + count(job.done) + ' of ' + count(job.n);
    $('[data-b-left]').textContent = count(job.deleted) + ' deleted' + (job.failed.length ? ', ' + count(job.failed.length) + ' not' : '');
  }

  function finish(error) {
    busy = false;
    const left = job.n - job.done;
    $('[data-b-done]').innerHTML = '<i class="bi ' + (job.deleted ? 'bi-check-circle' : 'bi-info-circle') + '" aria-hidden="true"></i><div><strong>'
      + esc(job.deleted ? plural(job.deleted, 'record') + ' deleted.' : 'Nothing was deleted.') + '</strong><span>'
      + esc((job.failed.length ? plural(job.failed.length, 'record') + ' could not be deleted: ' + (job.failed.length === 1 ? 'it is' : 'they are') + ' listed below with why. ' : '')
        + (left > 0 ? plural(left, 'record') + ' were not tried (' + (error ? 'the run stopped on an error' : 'stopped') + '). ' : '')
        + 'Each deletion is listed in the corrections of this page with its reason.') + '</span>'
      + (error ? '<span class="text-danger">' + esc(error) + '</span>' : '') + '</div>';
    const fail = $('[data-b-fail]');
    fail.hidden = !job.failed.length;
    if (job.failed.length) {
      $('[data-b-fail-head]').textContent = 'Not deleted';
      $('[data-b-fail-list]').innerHTML = job.failed.map((f) => '<li><strong>' + esc(f.ref || ('#' + f.id)) + '</strong><span>' + esc(f.error) + '</span></li>').join('');
    }
    step('done');
    $('[data-b-stop]').hidden = true;
    $('[data-b-cancel]').hidden = true;
    goBtn.hidden = true;
    $('[data-b-done-btn]').hidden = false;
    $('[data-b-note]').textContent = 'Done reloads the list.';
    $('[data-b-done-btn]').focus();
  }

  goBtn.addEventListener('click', async () => {
    if (reasonEl.value.trim().length < 5) { reasonEl.classList.add('is-invalid'); reasonEl.focus(); return; }
    if (!sureEl.checked || busy || !job) return;
    busy = true;
    stop = false;
    step('run');
    goBtn.hidden = true;
    $('[data-b-cancel]').hidden = true;
    $('[data-b-stop]').hidden = false;
    $('[data-b-stop]').disabled = false;
    $('[data-b-note]').textContent = '';
    progress();
    const size = (all && all.chunk) || 25;
    const reason = reasonEl.value.trim();
    let error = null;
    while (job.done < job.n && !stop) {
      const part = job.ids.slice(job.done, job.done + Math.min(size, 50));
      const last = job.done + part.length >= job.n;
      try {
        const r = await call('POST', { a: 'bulk_delete', kind: B.kind, ids: part.join(','), reason: reason, last: last ? '1' : '0',
          total_deleted: String(job.deleted), total_failed: String(job.failed.length) });
        job.deleted += (r.deleted || []).length;
        job.failed = job.failed.concat(r.failed || []);
      } catch (err) {
        error = err.message || 'The records could not be deleted.';
        break;
      }
      job.done += part.length;
      progress();
    }
    finish(error);
  });

  sync();
})();
