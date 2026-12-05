/*
 * Loan Products (version 65): choosing the products to delete and the window that deletes them.
 * The Delete button of a row fills the window with that product; "Delete the selected" with the products ticked in
 * the list (only a product with no loan released and no loan application has a box). The product's own page has
 * the window filled already.
 */
(function () {
  'use strict';

  const modal = document.getElementById('lpDelete');
  if (!modal) return;
  const form = modal.querySelector('form');
  const ids = form.querySelector('[data-lp-ids]');
  const names = form.querySelector('[data-lp-names]');
  const title = modal.querySelector('[data-lp-title]');
  const keep = form.querySelector('.modal-footer [data-bs-dismiss]');
  const list = document.querySelector('[data-lp-list]');

  function fill(items) {
    ids.textContent = '';
    names.textContent = '';
    items.forEach((it) => {
      const input = document.createElement('input');
      input.type = 'hidden';
      input.name = 'ids[]';
      input.value = it.id;
      ids.appendChild(input);
      const li = document.createElement('li');
      const code = document.createElement('strong');
      code.textContent = it.code;
      li.appendChild(code);
      li.appendChild(document.createTextNode(' ' + it.name));
      names.appendChild(li);
    });
    title.textContent = items.length === 1 ? 'Delete the loan product' : 'Delete ' + items.length + ' loan products';
    if (keep) keep.textContent = items.length === 1 ? 'Keep it' : 'Keep them';
  }

  const item = (el) => ({ id: el.getAttribute('data-lp-id'), code: el.getAttribute('data-lp-code') || '', name: el.getAttribute('data-lp-name') || '' });
  const boxes = () => (list ? Array.from(list.querySelectorAll('[data-lp-pick]')) : []);

  modal.addEventListener('show.bs.modal', (e) => {
    const b = e.relatedTarget;
    if (b && b.hasAttribute('data-lp-del')) {
      fill([item(b)]);
    } else if (b && b.hasAttribute('data-lp-bulk')) {
      fill(boxes().filter((x) => x.checked).map(item));
    }
    const reason = form.querySelector('textarea');
    if (reason) reason.value = '';
  });
  modal.addEventListener('shown.bs.modal', () => {
    const reason = form.querySelector('textarea');
    if (reason) reason.focus();
  });

  // the boxes of the list and the bar that deletes the products ticked
  const bar = document.querySelector('[data-lp-bar]');
  if (!list || !bar) return;
  const all = list.querySelector('[data-lp-all]');
  const count = bar.querySelector('[data-lp-count]');

  function sync() {
    const picked = boxes().filter((x) => x.checked);
    const n = picked.length;
    bar.hidden = n === 0;
    count.textContent = n === 1 ? '1 product selected' : n + ' products selected';
    if (all) {
      all.checked = n > 0 && n === boxes().length;
      all.indeterminate = n > 0 && n < boxes().length;
    }
    boxes().forEach((x) => x.closest('tr').classList.toggle('is-picked', x.checked));
  }

  list.addEventListener('change', (e) => {
    if (e.target === all) boxes().forEach((x) => { x.checked = all.checked; });
    if (e.target === all || e.target.hasAttribute('data-lp-pick')) sync();
  });
  bar.querySelector('[data-lp-clear]').addEventListener('click', () => {
    boxes().forEach((x) => { x.checked = false; });
    sync();
  });
  sync();
})();
