/*
 * Members & Others > Batch Member Edit (modules/coop/member_batch.php).
 *
 * The filter form: "More filters" and "Details to edit" open and close; the details are ticked one by one, by group,
 * found by typing, or all / none / the first choice at once. The grid: a changed cell is marked and counted, Undo puts
 * every cell back, Save sends the changes (all or none: a wrong value is shown on its cell). Enter moves to the cell
 * below. "Set for all" fills a column on the page, or gives the value to every member found in short steps with a
 * progress bar, then reloads the page.
 */
(function () {
  'use strict';
  const esc = (s) => String(s === null || s === undefined ? '' : s).replace(/[&<>"']/g, (c) => ({ '&': '&amp;', '<': '&lt;', '>': '&gt;', '"': '&quot;', "'": '&#39;' }[c]));
  const num = (n) => Number(n || 0).toLocaleString('en-US');
  const say = (msg) => (window.AppDialog ? window.AppDialog.alert(msg, { title: 'Batch Member Edit', tone: 'warning' }) : Promise.resolve(window.alert(msg)));
  const ask = (msg, ok) => (window.AppDialog ? window.AppDialog.confirm(msg, { title: 'Batch Member Edit', ok: ok, tone: 'primary' }) : Promise.resolve(window.confirm(msg)));

  // ================================================================== the filter form and the chooser of details
  const find = document.querySelector('[data-mbe-find]');
  if (find) {
    find.querySelectorAll('[data-mbe-toggle]').forEach((btn) => {
      btn.addEventListener('click', () => {
        const box = document.getElementById(btn.getAttribute('data-mbe-toggle'));
        if (!box) return;
        box.hidden = !box.hidden;
        btn.setAttribute('aria-expanded', box.hidden ? 'false' : 'true');
        btn.classList.toggle('is-open', !box.hidden);
        if (!box.hidden) {
          const first = box.querySelector('input[type=search], input, select');
          if (first && box.id === 'mbeFields') first.focus();
        }
      });
    });

    const picks = Array.prototype.slice.call(find.querySelectorAll('input[name="f[]"]'));
    const groups = Array.prototype.slice.call(find.querySelectorAll('[data-mbe-group]'));
    const live = find.querySelector('[data-mbe-nchosen-live]');
    const count = () => {
      const n = picks.filter((c) => c.checked).length;
      if (live) live.textContent = String(n);
      groups.forEach((g) => {
        const own = Array.prototype.slice.call(g.querySelectorAll('input[name="f[]"]'));
        const on = own.filter((c) => c.checked).length;
        const all = g.querySelector('[data-mbe-gall]');
        all.checked = on === own.length;
        all.indeterminate = on > 0 && on < own.length;
        g.querySelector('[data-mbe-gn]').textContent = on + ' of ' + own.length;
        g.classList.toggle('has-on', on > 0);
      });
    };
    picks.forEach((c) => c.addEventListener('change', count));
    groups.forEach((g) => {
      g.querySelector('[data-mbe-gall]').addEventListener('change', (e) => {
        g.querySelectorAll('input[name="f[]"]').forEach((c) => {
          if (!c.closest('.mbe-pick').hidden) c.checked = e.target.checked;
        });
        count();
      });
    });
    find.querySelectorAll('[data-mbe-pick]').forEach((btn) => {
      btn.addEventListener('click', () => {
        const how = btn.getAttribute('data-mbe-pick');
        const def = (btn.getAttribute('data-default') || '').split(',');
        picks.forEach((c) => { c.checked = how === 'all' ? true : how === 'none' ? false : def.indexOf(c.value) >= 0; });
        count();
      });
    });
    const search = find.querySelector('[data-mbe-fsearch]');
    if (search) {
      search.addEventListener('input', () => {
        const q = search.value.trim().toLowerCase();
        groups.forEach((g) => {
          let shown = 0;
          g.querySelectorAll('.mbe-pick').forEach((l) => {
            const hit = !q || (l.getAttribute('data-mbe-text') || '').indexOf(q) >= 0;
            l.hidden = !hit;
            if (hit) shown++;
          });
          g.hidden = shown === 0;
        });
      });
      // Enter in the search box does not send the form
      search.addEventListener('keydown', (e) => { if (e.key === 'Enter') e.preventDefault(); });
    }
    count();
  }

  // ================================================================== the grid
  const root = document.getElementById('mbe');
  if (!root) return;
  const base = root.getAttribute('data-url');
  const csrf = root.getAttribute('data-csrf');
  let cfg = {};
  try { cfg = JSON.parse(root.getAttribute('data-cfg') || '{}'); } catch (e) { cfg = {}; }
  const fields = {};
  (cfg.fields || []).forEach((f) => { fields[f.k] = f; });

  const per = root.querySelector('[data-mbe-per]');
  if (per) {
    per.addEventListener('change', () => {
      window.location.href = String(cfg.perUrl || '').replace('__PER__', encodeURIComponent(per.value));
    });
  }

  /** A request to the page: the answer as JSON, or an Error with the message of the server */
  function call(params) {
    const fd = new FormData();
    fd.append('_csrf', csrf);
    Object.keys(params).forEach((k) => fd.append(k, params[k]));
    return fetch(base, { method: 'POST', credentials: 'same-origin', headers: { Accept: 'application/json' }, body: fd }).then((r) => r.text().then((t) => {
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

  const boxes = () => Array.prototype.slice.call(root.querySelectorAll('[data-k]:not([disabled])'));
  const bar = document.querySelector('[data-mbe-actions]');
  const msg = bar ? bar.querySelector('[data-mbe-msg]') : null;
  const saveBtn = bar ? bar.querySelector('[data-mbe-save]') : null;
  const undoBtn = bar ? bar.querySelector('[data-mbe-undo]') : null;
  const idle = msg ? msg.innerHTML : '';
  let busy = false;
  let note = '';   // what the last save said, until the next change

  const changed = () => boxes().filter((b) => b.value !== b.getAttribute('data-orig'));
  function mark(b) {
    const on = b.value !== b.getAttribute('data-orig');
    const td = b.closest('td');
    td.classList.toggle('is-changed', on);
    b.closest('tr').classList.toggle('is-changed', !!b.closest('tr').querySelector('td.is-changed'));
  }
  function clearError(b) {
    b.classList.remove('is-invalid');
    const td = b.closest('td');
    const e = td.querySelector('.mbe-err');
    if (e) e.remove();
    td.classList.remove('is-bad');
  }
  function refresh() {
    if (!bar) return;
    const list = changed();
    const members = new Set(list.map((b) => b.closest('tr').getAttribute('data-id'))).size;
    const bad = root.querySelectorAll('.is-invalid, .mbe-who .mbe-err').length;
    saveBtn.disabled = busy || list.length === 0;
    undoBtn.disabled = busy || list.length === 0;
    bar.classList.toggle('is-dirty', list.length > 0);
    bar.classList.toggle('is-bad', bad > 0);
    if (busy) return;
    if (list.length) {
      msg.innerHTML = '<strong>' + num(list.length) + '</strong> ' + (list.length === 1 ? 'change' : 'changes') + ' on <strong>' + num(members) + '</strong> '
        + (members === 1 ? 'member' : 'members') + ', not saved yet.' + (bad ? ' <span class="mbe-msg-bad">' + num(bad) + ' ' + (bad === 1 ? 'cell needs' : 'cells need') + ' correcting (in red); nothing was saved.</span>' : '');
    } else {
      msg.innerHTML = note || idle;
    }
  }
  root.addEventListener('input', (e) => {
    const b = e.target.closest('[data-k]');
    if (!b) return;
    note = '';
    clearError(b);
    mark(b);
    refresh();
  });
  root.addEventListener('change', (e) => {
    const b = e.target.closest('[data-k]');
    if (!b) return;
    note = '';
    mark(b);
    refresh();
  });
  // Enter: the same detail of the next member (Shift+Enter: the one above); a note box keeps Enter for its lines
  root.addEventListener('keydown', (e) => {
    const b = e.target.closest('[data-k]');
    if (!b || e.key !== 'Enter' || b.tagName === 'TEXTAREA' || e.altKey || e.ctrlKey || e.metaKey) return;
    e.preventDefault();
    const k = b.getAttribute('data-k');
    let tr = b.closest('tr');
    for (;;) {
      tr = e.shiftKey ? tr.previousElementSibling : tr.nextElementSibling;
      if (!tr) return;
      const next = tr.querySelector('[data-k="' + k + '"]:not([disabled])');
      if (next) { next.focus(); if (next.select) next.select(); return; }
    }
  });

  if (undoBtn) {
    undoBtn.addEventListener('click', () => {
      const list = changed();
      if (!list.length) return;
      ask('Put back the ' + num(list.length) + ' ' + (list.length === 1 ? 'cell' : 'cells') + ' you changed? Nothing has been saved.', 'Undo changes').then((ok) => {
        if (!ok) return;
        list.forEach((b) => { b.value = b.getAttribute('data-orig'); clearError(b); mark(b); });
        root.querySelectorAll('.mbe-who .mbe-err').forEach((x) => x.remove());
        note = '';
        refresh();
      });
    });
  }

  /** Shows the messages of a refused save on their cells */
  function showErrors(errors) {
    let first = null;
    Object.keys(errors).forEach((id) => {
      const tr = root.querySelector('tr[data-id="' + id + '"]');
      if (!tr) return;
      Object.keys(errors[id]).forEach((k) => {
        const text = errors[id][k];
        if (k === '_') {
          const who = tr.querySelector('.mbe-who');
          if (!who.querySelector('.mbe-err')) who.insertAdjacentHTML('beforeend', '<div class="mbe-err">' + esc(text) + '</div>');
          first = first || who;
          return;
        }
        const b = tr.querySelector('[data-k="' + k + '"]');
        if (!b) return;
        b.classList.add('is-invalid');
        const td = b.closest('td');
        td.classList.add('is-bad');
        const old = td.querySelector('.mbe-err');
        if (old) old.remove();
        td.insertAdjacentHTML('beforeend', '<div class="mbe-err">' + esc(text) + '</div>');
        first = first || b;
      });
    });
    if (first) {
      first.scrollIntoView({ block: 'center', inline: 'center', behavior: 'smooth' });
      if (first.focus) first.focus({ preventScroll: true });
    }
  }

  if (saveBtn) {
    saveBtn.addEventListener('click', () => {
      const list = changed();
      if (!list.length || busy) return;
      const changes = {};
      list.forEach((b) => {
        const id = b.closest('tr').getAttribute('data-id');
        (changes[id] = changes[id] || {})[b.getAttribute('data-k')] = b.value;
      });
      root.querySelectorAll('.mbe-err').forEach((x) => x.remove());
      root.querySelectorAll('.is-invalid').forEach((x) => x.classList.remove('is-invalid'));
      root.querySelectorAll('td.is-bad').forEach((x) => x.classList.remove('is-bad'));
      busy = true;
      saveBtn.innerHTML = '<span class="spinner-border spinner-border-sm" aria-hidden="true"></span> Saving';
      msg.textContent = 'Saving ' + num(Object.keys(changes).length) + ' member(s) ...';
      refresh();
      call({ a: 'save', changes: JSON.stringify(changes) }).then((r) => {
        busy = false;
        if (r.errors) {
          note = '';
          showErrors(r.errors);
          refresh();
          return;
        }
        // the cells take the values as now kept (a value the same as before is simply put back)
        list.forEach((b) => {
          const tr = b.closest('tr');
          const row = (r.rows || {})[tr.getAttribute('data-id')] || null;
          const k = b.getAttribute('data-k');
          const v = row && Object.prototype.hasOwnProperty.call(row, k) ? String(row[k]) : b.getAttribute('data-orig');
          b.value = v;
          b.setAttribute('data-orig', v);
          mark(b);
          if (row && row.full_name) {
            const a = tr.querySelector('[data-mbe-name]');
            if (a) a.textContent = row.full_name;
          }
          const td = b.closest('td');
          td.classList.add('is-saved');
          window.setTimeout(() => td.classList.remove('is-saved'), 2400);
        });
        note = '<i class="bi bi-check2-circle text-success"></i> ' + (r.saved ? 'Saved: <strong>' + num(r.saved) + '</strong> ' + (r.saved === 1 ? 'member' : 'members') + '.' : 'Nothing to save: the values were already so.');
        refresh();
      }).catch((err) => {
        busy = false;
        refresh();
        say(err.message);
      }).then(() => {
        saveBtn.innerHTML = '<i class="bi bi-check2-circle"></i> Save changes';
        refresh();
      });
    });
  }

  window.addEventListener('beforeunload', (e) => {
    if (changed().length) {
      e.preventDefault();
      e.returnValue = '';
    }
  });

  // ================================================================== Set for all
  const modalEl = document.getElementById('mbeSet');
  if (!modalEl || !window.bootstrap) { refresh(); return; }
  const modal = window.bootstrap.Modal.getOrCreateInstance(modalEl);
  const title = modalEl.querySelector('#mbeSetTitle');
  const holder = modalEl.querySelector('[data-mbe-set-box]');
  const go = modalEl.querySelector('[data-mbe-set-go]');
  const cancel = modalEl.querySelector('[data-mbe-set-cancel]');
  const allOpt = modalEl.querySelector('[data-mbe-scope-all]');
  const run = modalEl.querySelector('[data-mbe-run]');
  const runBar = run.querySelector('.progress-bar');
  const runText = run.querySelector('[data-mbe-run-text]');
  const runSkipped = run.querySelector('[data-mbe-run-skipped]');
  let current = null;
  let running = false;
  let finished = false;

  /** The box of the value: as the column's cells have it */
  function valueBox(f) {
    let html;
    if (f.type === 'select') {
      html = '<select class="form-select" id="mbeSetValue" data-no-combo>' + (f.blank ? '<option value="">(blank)</option>' : '')
        + (f.options || []).map((o) => '<option value="' + esc(o[0]) + '">' + esc(o[1]) + '</option>').join('') + '</select>';
    } else if (f.type === 'textarea') {
      html = '<textarea class="form-control" id="mbeSetValue" rows="3" maxlength="' + (f.len || 2000) + '"></textarea>';
    } else if (f.type === 'date') {
      html = '<input class="form-control" id="mbeSetValue" type="date">';
    } else if (f.type === 'int' || f.type === 'money') {
      html = '<input class="form-control text-end" id="mbeSetValue" type="text" inputmode="' + (f.type === 'int' ? 'numeric' : 'decimal') + '">';
    } else {
      html = '<input class="form-control" id="mbeSetValue" type="' + (f.type === 'email' ? 'email' : 'text') + '" maxlength="' + (f.len || 255) + '">';
    }
    holder.innerHTML = html;
    return holder.querySelector('#mbeSetValue');
  }
  const shownOf = (box) => (box.tagName === 'SELECT' ? (box.options[box.selectedIndex] ? box.options[box.selectedIndex].text : '') : box.value) || '(blank)';

  root.addEventListener('click', (e) => {
    const btn = e.target.closest('[data-mbe-set]');
    if (!btn) return;
    const f = fields[btn.getAttribute('data-mbe-set')];
    if (!f || f.own) return;
    current = f;
    finished = false;
    title.textContent = 'Set ' + f.label.charAt(0).toLowerCase() + f.label.slice(1) + ' for all';
    modalEl.querySelector('[data-mbe-set-label]').textContent = f.label;
    const box = valueBox(f);
    const pending = changed().length;
    const radioAll = allOpt.querySelector('input');
    radioAll.disabled = pending > 0;
    allOpt.classList.toggle('is-off', pending > 0);
    const why = allOpt.querySelector('.mbe-scope-why');
    if (why) why.remove();
    if (pending) {
      allOpt.querySelector('span').insertAdjacentHTML('beforeend', '<small class="mbe-scope-why">Save or undo the changes on this page first.</small>');
    }
    modalEl.querySelector('input[name=mbe_scope][value=page]').checked = true;
    run.hidden = true;
    runSkipped.hidden = true;
    go.hidden = false;
    go.disabled = false;
    go.innerHTML = '<i class="bi bi-check2"></i> Set';
    cancel.textContent = 'Cancel';
    modal.show();
    modalEl.addEventListener('shown.bs.modal', () => box.focus(), { once: true });
  });

  modalEl.addEventListener('hide.bs.modal', (e) => {
    if (running) e.preventDefault();
  });
  modalEl.addEventListener('hidden.bs.modal', () => {
    if (finished) window.location.reload();
  });

  go.addEventListener('click', () => {
    if (!current || running) return;
    const box = holder.querySelector('#mbeSetValue');
    const value = box.value;
    const scope = (modalEl.querySelector('input[name=mbe_scope]:checked') || {}).value || 'page';
    if (scope === 'page') {
      let n = 0;
      boxes().filter((b) => b.getAttribute('data-k') === current.k).forEach((b) => {
        if (b.tagName === 'SELECT' && !Array.prototype.some.call(b.options, (o) => o.value === value)) return;
        b.value = value;
        clearError(b);
        mark(b);
        n++;
      });
      note = '';
      refresh();
      modal.hide();
      if (n && msg) msg.insertAdjacentHTML('beforeend', ' <span class="text-muted">(' + esc(current.label) + ' filled on ' + num(n) + ' row(s).)</span>');
      return;
    }
    ask('Set ' + current.label.toLowerCase() + ' to "' + shownOf(box) + '" for every one of the ' + num(cfg.total) + ' member(s) found, on every page? Each member is saved at once, with the audit trail.', 'Set for every member').then((ok) => {
      if (!ok) return;
      running = true;
      finished = false;
      box.disabled = true;
      modalEl.querySelectorAll('input[name=mbe_scope]').forEach((r) => { r.disabled = true; });
      go.disabled = true;
      go.innerHTML = '<span class="spinner-border spinner-border-sm" aria-hidden="true"></span> Setting';
      cancel.disabled = true;
      run.hidden = false;
      runBar.classList.remove('bg-success');
      runBar.style.width = '0%';
      runText.textContent = 'Starting ...';
      let after = 0;
      const total = Math.max(1, cfg.total || 1);
      const sum = { saved: 0, same: 0, skipped: [] };
      const step = () => call({ a: 'apply_all', filters: JSON.stringify(cfg.filters || {}), field: current.k, value: value, after: after }).then((r) => {
        after = r.after;
        sum.saved += r.saved;
        sum.same += r.same;
        sum.skipped = sum.skipped.concat(r.skipped || []);
        const done = sum.saved + sum.same + sum.skipped.length;
        runBar.style.width = Math.min(100, Math.round(done * 100 / total)) + '%';
        runText.innerHTML = '<strong>' + num(done) + '</strong> of ' + num(total) + ' member(s): ' + num(sum.saved) + ' changed, ' + num(sum.same) + ' already so'
          + (sum.skipped.length ? ', <span class="text-danger">' + num(sum.skipped.length) + ' left as they are</span>' : '') + '.';
        if (!r.done) return step();
        return null;
      });
      step().then(() => {
        runBar.style.width = '100%';
        runBar.classList.add('bg-success');
        runText.innerHTML = '<i class="bi bi-check2-circle text-success"></i> Done: ' + runText.innerHTML;
      }).catch((err) => {
        runText.innerHTML = '<span class="text-danger">' + esc(err.message) + '</span>' + (sum.saved ? ' The ' + num(sum.saved) + ' member(s) changed before it stopped are saved.' : '');
      }).then(() => {
        running = false;
        finished = sum.saved > 0;
        if (sum.skipped.length) {
          runSkipped.hidden = false;
          runSkipped.innerHTML = '<div class="mbe-run-skip-head">Left as they are</div><ul>' + sum.skipped.slice(0, 100).map((s) => '<li><strong>' + esc(s[0]) + '</strong>: ' + esc(s[1]) + '</li>').join('')
            + (sum.skipped.length > 100 ? '<li>... and ' + num(sum.skipped.length - 100) + ' more</li>' : '') + '</ul>';
        }
        go.hidden = true;
        cancel.disabled = false;
        cancel.textContent = finished ? 'Close and show the members' : 'Close';
      });
    });
  });

  refresh();
})();
