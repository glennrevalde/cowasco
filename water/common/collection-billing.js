/*
 * Collections (Cashier), version 66 (workbook v28): billing the member under collection.
 *
 * Installment Billing, One-Time Billing and Fixed Share Capital Billing open over the collection form with the member
 * under collection filled in (and fixed), the date of the transaction and the class of the receipt. The window saves
 * through the billing page's own endpoint (addInstallmentBill.php, addOneTimeBill.php, saveShareCapitalBilling.php):
 * the same checks, journal entries and rights as the billing pages. The collection form then lists the new bill,
 * ticked (window.CollectionBilling.open(kind, {member, date, classId, opener, onSaved})).
 *
 * Version 78 (workbook v35): Reading Entry, the member's reading not recorded yet for an open billing period that has
 * ended, typed here and posted at once as the member's water bill (process/collectionReadingBill.php: the reading is
 * saved as Reading Entry saves it, the previous reading typed at most twice an account, and posted as Generate SOA /
 * Post Billing posts it, in one transaction).
 */
(function () {
    'use strict';

    const modal = document.getElementById('qbModal');
    if (!modal) return;
    const CFG = window.QB_CONFIG || {};
    const byId = id => document.getElementById(id);
    const form = byId('qbForm');
    const dialog = modal.querySelector('.qb-dialog');
    const titleEl = byId('qbTitle');
    const subEl = byId('qbSub');
    const iconEl = byId('qbIcon');
    const errorEl = byId('qbError');
    const loadingEl = byId('qbLoading');
    const saveBtn = byId('qbSave');
    const saveText = byId('qbSaveText');
    const footNote = byId('qbFootNote');
    const classWrap = byId('qbClassWrap');
    const classSel = byId('qbClass');
    const panes = {};
    modal.querySelectorAll('[data-qb-pane]').forEach(p => { panes[p.dataset.qbPane] = p; });

    const KINDS = {
        reading: {title: 'Reading Entry', icon: 'bi-speedometer2', endpoint: '../process/collectionReadingBill.php', options: '../process/collectionReadingBill.php?action=form'},
        installment: {title: 'Installment Billing', icon: 'bi-calendar2-range', endpoint: '../process/addInstallmentBill.php'},
        onetime: {title: 'One-Time Billing', icon: 'bi-receipt', endpoint: '../process/addOneTimeBill.php'},
        sharecap: {title: 'Fixed Share Capital Billing', icon: 'bi-piggy-bank', endpoint: '../process/saveShareCapitalBilling.php'},
    };

    // ------------------------------------------------------------------ small helpers
    const esc = v => String(v ?? '').replace(/[&<>'"]/g, c => ({'&': '&amp;', '<': '&lt;', '>': '&gt;', "'": '&#39;', '"': '&quot;'}[c]));
    const num = v => { const n = Number(String(v ?? '').replace(/,/g, '')); return Number.isFinite(n) ? n : 0; };
    const cents = v => Math.round(num(v) * 100);
    const money = n => (Math.round(num(n) * 100) / 100).toFixed(2);
    const peso = n => '₱' + (Math.round(num(n) * 100) / 100).toLocaleString('en-US', {minimumFractionDigits: 2, maximumFractionDigits: 2});
    const qty = n => (Math.round(num(n) * 100) / 100).toLocaleString('en-US', {maximumFractionDigits: 2});
    const pad = n => String(n).padStart(2, '0');
    const iso = d => `${d.getFullYear()}-${pad(d.getMonth() + 1)}-${pad(d.getDate())}`;
    const parseIso = s => {
        const m = /^(\d{4})-(\d{2})-(\d{2})$/.exec(String(s || ''));
        if (!m) return null;
        const d = new Date(Number(m[1]), Number(m[2]) - 1, Number(m[3]));
        return d.getMonth() === Number(m[2]) - 1 ? d : null;
    };
    const mdy = s => { const d = parseIso(s); return d ? `${pad(d.getMonth() + 1)}/${pad(d.getDate())}/${d.getFullYear()}` : String(s || ''); };
    const addDays = (d, n) => { const x = new Date(d.getFullYear(), d.getMonth(), d.getDate()); x.setDate(x.getDate() + n); return x; };
    const initials = name => {
        const parts = String(name || '').split(/[\s,]+/).filter(Boolean);
        return ((parts[0] || '?')[0] + (parts.length > 1 ? parts[1][0] : '')).toUpperCase();
    };
    // the account under collection: its Water Account No. first (version 75, workbook v34), then its ID
    const acctLine = m => (m && m.account_number ? 'Water Account No. ' + m.account_number + ', ' : '') + 'Account ID ' + (m ? m.pkey : '');
    const acctShort = m => (m && m.account_number ? 'Water Account No. ' + m.account_number : 'Account ID ' + (m ? m.pkey : ''));

    let st = {kind: null, member: null, data: null, busy: false, seq: 0, opener: null, onSaved: null, date: ''};

    function setError(msg, field, check = false) {
        st.checkError = !!(msg && check);
        errorEl.textContent = msg || '';
        errorEl.hidden = !msg;
        modal.querySelectorAll('.is-bad').forEach(el => el.classList.remove('is-bad'));
        if (field) {
            // the box that is seen: the typed date box, or the searchable box of a select
            const seen = field.closest('.datefield')?.querySelector('.datefield-text')
                || field.closest('.ds-select-enhanced')?.querySelector('.ds-select-control') || field;
            seen.classList.add('is-bad');
            try { seen.focus({preventScroll: true}); } catch (e) { /* not focusable */ }
            seen.scrollIntoView({block: 'nearest'});
        }
        if (msg && !field) errorEl.scrollIntoView({block: 'nearest'});
        return false;
    }
    const bad = (field, msg) => ({field, msg});

    function setBusy(on) {
        st.busy = on;
        saveBtn.classList.toggle('is-busy', on);
        saveBtn.disabled = on || !st.data;
        if (on) saveText.dataset.was = saveText.textContent;
        saveText.textContent = on ? 'Saving…' : (saveText.dataset.was || saveText.textContent);
    }
    function setSave(label, enabled = true) {
        saveText.textContent = label;
        saveText.dataset.was = label;
        saveBtn.disabled = !enabled || st.busy;
    }
    function setDateValue(input, value) {
        input.value = value || '';
        input.dispatchEvent(new Event('input', {bubbles: true}));
    }

    // ------------------------------------------------------------------ opening and closing
    async function open(kind, opts = {}) {
        if (!KINDS[kind] || !panes[kind]) return;
        const k = KINDS[kind];
        const seq = ++st.seq;
        st = {kind, member: opts.member || {}, data: null, busy: false, seq, opener: opts.opener || null, onSaved: opts.onSaved || null,
            date: parseIso(opts.date) ? opts.date : (CFG.today || iso(new Date())), classId: String(opts.classId || '')};
        dialog.dataset.kind = kind;
        titleEl.textContent = k.title;
        iconEl.className = 'bi ' + k.icon;
        subEl.textContent = 'for ' + (st.member.full_name || 'the member') + ' (' + acctShort(st.member) + ')';
        byId('qbAvatar').textContent = initials(st.member.full_name);
        byId('qbMemberName').textContent = st.member.full_name || '';
        byId('qbMemberAcct').textContent = acctLine(st.member);
        Object.values(panes).forEach(p => { p.hidden = true; });
        if (classWrap) classWrap.hidden = true;
        loadingEl.hidden = false;
        setError('');
        footNote.innerHTML = '';
        setSave(kind === 'sharecap' ? 'Save fixed billing' : (kind === 'installment' ? 'Save installment contract' : (kind === 'reading' ? 'Save reading and post the bill' : 'Post charge')), false);

        modal.hidden = false;
        document.documentElement.classList.add('qb-open');
        requestAnimationFrame(() => modal.classList.add('is-open'));
        dialog.querySelector('.qb-x').focus();

        try {
            const optionsUrl = k.options
                ? `${k.options}&member_id=${encodeURIComponent(st.member.pkey)}`
                : `../process/getCollectionBillingOptions.php?type=${encodeURIComponent(kind)}&member_id=${encodeURIComponent(st.member.pkey)}`;
            const r = await fetch(optionsUrl,
                {headers: {'Accept': 'application/json', 'X-Requested-With': 'XMLHttpRequest'}, credentials: 'same-origin'});
            let data = null;
            try { data = await r.json(); } catch (e) { data = null; }
            if (seq !== st.seq) return;
            if (!data || !data.success) throw new Error((data && data.error) || 'The billing form could not be opened. Try again.');
            st.data = data;
            if (data.member) {
                st.member = Object.assign({}, st.member, data.member);
                byId('qbMemberName').textContent = data.member.full_name;
                byId('qbMemberAcct').textContent = acctLine(data.member);
                byId('qbAvatar').textContent = initials(data.member.full_name);
                subEl.textContent = 'for ' + data.member.full_name + ' (' + acctShort(data.member) + ')';
            }
            loadingEl.hidden = true;
            panes[kind].hidden = false;
            if (classWrap) {
                classWrap.hidden = kind === 'sharecap';
                if (classSel && st.classId && classSel.querySelector(`option[value="${CSS.escape(st.classId)}"]`)) {
                    classSel.value = st.classId;
                    classSel.dispatchEvent(new Event('change', {bubbles: true}));
                }
            }
            FILL[kind](data);
            const first = panes[kind].querySelector('.ds-select-control, input:not([type="hidden"]):not(:disabled), select:not(.ds-native-select-hidden):not(:disabled)');
            if (first && first.offsetParent !== null) { try { first.focus({preventScroll: true}); } catch (e) { /* not focusable */ } }
        } catch (err) {
            if (seq !== st.seq) return;
            loadingEl.hidden = true;
            setError(err.message || 'The billing form could not be opened.');
        }
    }

    function close() {
        if (st.busy) return;
        st.seq++;
        modal.classList.remove('is-open');
        document.documentElement.classList.remove('qb-open');
        modal.querySelectorAll('.ds-select-enhanced.open').forEach(el => el.classList.remove('open'));
        setTimeout(() => { if (!modal.classList.contains('is-open')) modal.hidden = true; }, 180);
        const back = st.opener;
        st.data = null;
        if (back && document.contains(back)) { try { back.focus({preventScroll: true}); } catch (e) { back.focus(); } }
    }

    modal.querySelectorAll('[data-qb-close]').forEach(b => b.addEventListener('click', close));
    // a check that refused the save is cleared as soon as the form is changed (a refusal of the server stays)
    const clearCheck = () => { if (st.checkError) setError(''); };
    form.addEventListener('input', clearCheck);
    form.addEventListener('change', clearCheck);
    document.addEventListener('keydown', ev => {
        if (modal.hidden) return;
        if (ev.key === 'Escape') {
            // Escape first closes an open list of a searchable box
            if (ev.target.closest && ev.target.closest('.ds-select-enhanced.open')) return;
            ev.preventDefault();
            close();
            return;
        }
        if (ev.key === 'Tab') {
            // the keyboard stays in the window
            const items = Array.from(dialog.querySelectorAll('button, [href], input, select, textarea, [tabindex]:not([tabindex="-1"])'))
                .filter(el => !el.disabled && el.offsetParent !== null && !el.classList.contains('ds-native-select-hidden') && el.type !== 'hidden');
            if (!items.length) return;
            const first = items[0];
            const last = items[items.length - 1];
            if (ev.shiftKey && document.activeElement === first) { ev.preventDefault(); last.focus(); }
            else if (!ev.shiftKey && document.activeElement === last) { ev.preventDefault(); first.focus(); }
        }
    });

    // ------------------------------------------------------------------ Installment Billing
    const I = {
        code: byId('qbiCode'), qtyWrap: byId('qbiQtyWrap'), qty: byId('qbiQty'), stock: byId('qbiStock'), amount: byId('qbiAmount'),
        term: byId('qbiTerm'), mode: byId('qbiMode'), amort: byId('qbiAmort'), start: byId('qbiStart'),
        body: byId('qbiSchedule'), foot: byId('qbiSchedFoot'), info: byId('qbiSchedInfo'), disc: byId('qbiDiscount'),
    };
    const MODES = [['monthly', 'Monthly', 1], ['quarterly', 'Quarterly', 3], ['semi_annually', 'Semi-annually', 6], ['annually', 'Annually', 12]];
    let iCodes = new Map();
    let iFlex = null;   // the amounts typed on a flexible schedule, kept while its payments and total stay the same

    // a material: its sales price times the quantity, rounded as the server rounds it (bc_authoritative_gross)
    const materialAmount = (price, q) => Math.floor((cents(price) * Math.round(num(q) * 100) + 50) / 100) / 100;

    function iModes() {
        const term = parseInt(I.term.value, 10) || 0;
        const cur = I.mode.value;
        const ok = MODES.filter(m => (term > 0 ? term % m[2] === 0 : m[2] === 1));
        I.mode.innerHTML = ok.map(m => `<option value="${m[0]}">${m[1]}</option>`).join('');
        if (ok.some(m => m[0] === cur)) I.mode.value = cur;
    }
    function iCode() {
        const c = iCodes.get(I.code.value);
        const inv = !!(c && c.inventory);
        I.qtyWrap.hidden = !inv;
        I.amount.readOnly = inv;
        I.amount.title = inv ? 'A material is billed at its sales price times the quantity.' : '';
        if (inv) {
            if (!(num(I.qty.value) > 0)) I.qty.value = '1';
            I.stock.textContent = `In stock: ${qty(c.stock)}, at ${peso(c.price)} each.`;
            I.amount.value = money(materialAmount(c.price, I.qty.value));
        } else if (c && num(c.price) > 0) {
            I.amount.value = money(c.price);
        }
        iSchedule();
    }
    // the payments: the term divided by the payment mode, from the start date, as the server makes them
    function iPlan() {
        const total = num(I.amount.value);
        const term = parseInt(I.term.value, 10);
        const mode = MODES.find(m => m[0] === I.mode.value);
        const start = parseIso(I.start.value);
        if (!iCodes.get(I.code.value)) return {wait: 'Choose the bill code, then the payments are shown here.', field: I.code, error: 'Choose the bill code.'};
        if (!(total > 0)) return {wait: 'Type the total amount.', field: I.amount, error: 'Type the total amount, more than zero.'};
        if (!Number.isInteger(term) || term < 1 || term > 120) return {wait: 'The term is 1 to 120 months.', field: I.term, error: 'The term must be 1 to 120 months.'};
        if (!mode || term % mode[2] !== 0) return {wait: 'Choose the payment mode.', field: I.mode, error: 'The term must be divisible by the payment mode.'};
        if (!start) return {wait: 'Choose the start date.', field: I.start, error: 'Choose the start date.'};
        const count = term / mode[2];
        const dates = [];
        for (let i = 0; i < count; i++) {
            const first = new Date(start.getFullYear(), start.getMonth() + i * mode[2], 1);
            const last = new Date(first.getFullYear(), first.getMonth() + 1, 0).getDate();
            dates.push(new Date(first.getFullYear(), first.getMonth(), Math.min(start.getDate(), last)));
        }
        const totalCents = cents(total);
        const base = Math.floor(totalCents / count);
        const rest = totalCents % count;
        const amounts = dates.map((d, i) => (base + (i < rest ? 1 : 0)) / 100);
        return {total, count, dates, amounts, mode};
    }
    function iSchedule() {
        const p = iPlan();
        if (p.wait) {
            I.body.innerHTML = `<tr><td colspan="3" class="qb-sched-empty">${esc(p.wait)}</td></tr>`;
            I.foot.innerHTML = '';
            I.info.textContent = '';
            footNote.innerHTML = '';
            return;
        }
        const flexible = I.amort.value === 'flexible';
        const sig = `${p.count}|${money(p.total)}`;
        if (!iFlex || iFlex.sig !== sig) iFlex = {sig, values: p.amounts.map(money)};
        I.info.textContent = `${p.count} ${p.count === 1 ? 'payment' : 'payments'}, ${p.mode[1].toLowerCase()}, ${flexible ? 'flexible' : 'fixed'}`;
        I.body.innerHTML = p.dates.map((d, i) => `<tr${i === 0 ? ' class="qb-first"' : ''}>
                <td>${i + 1}</td><td class="mono">${mdy(iso(d))}</td>
                <td${flexible ? '' : ' class="mono"'}>${flexible
                    ? `<input class="qb-flex" type="number" step="0.01" min="0.01" data-i="${i}" value="${esc(iFlex.values[i])}" aria-label="Payment ${i + 1}">`
                    : peso(p.amounts[i])}</td></tr>`).join('');
        iSum();
    }
    function iSum() {
        const p = iPlan();
        if (p.wait) return;
        const flexible = I.amort.value === 'flexible';
        let sum = p.total;
        if (flexible) sum = Array.from(I.body.querySelectorAll('.qb-flex')).reduce((t, el) => t + cents(el.value), 0) / 100;
        const off = Math.round((p.total - sum) * 100) / 100;
        I.foot.innerHTML = flexible
            ? `<span>The payments add up to <strong>${peso(sum)}</strong></span>${Math.abs(off) < 0.005 ? '<span class="is-ok">Equal to the total</span>' : `<span class="qb-off">${off > 0 ? peso(off) + ' short' : peso(-off) + ' over'}</span>`}`
            : `<span>${p.count} ${p.count === 1 ? 'payment' : 'payments'}</span><strong>${peso(p.total)}</strong>`;
        footNote.innerHTML = `Contract <strong>${peso(p.total)}</strong>, first payment ${mdy(iso(p.dates[0]))}`;
    }
    // a flexible payment typed: the payments after it share what is left (the page's rule)
    I.body && I.body.addEventListener('input', ev => {
        const el = ev.target.closest('.qb-flex');
        if (!el) return;
        const inputs = Array.from(I.body.querySelectorAll('.qb-flex'));
        const at = Number(el.dataset.i);
        const total = cents(I.amount.value);
        const upTo = inputs.slice(0, at + 1).reduce((t, x) => t + cents(x.value), 0);
        const rest = inputs.length - 1 - at;
        if (rest > 0) {
            const left = total - upTo;
            const base = Math.floor(left / rest);
            inputs.slice(at + 1).forEach((x, k) => { x.value = ((k === rest - 1 ? left - base * (rest - 1) : base) / 100).toFixed(2); });
        }
        iFlex.values = inputs.map(x => x.value);
        iSum();
    });
    if (I.code) {
        I.code.addEventListener('change', iCode);
        I.qty.addEventListener('input', () => {
            const c = iCodes.get(I.code.value);
            if (c && c.inventory) I.amount.value = money(materialAmount(c.price, I.qty.value));
            iSchedule();
        });
        I.amount.addEventListener('input', iSchedule);
        I.term.addEventListener('input', () => { iModes(); iSchedule(); });
        I.mode.addEventListener('change', iSchedule);
        I.amort.addEventListener('change', iSchedule);
        I.start.addEventListener('change', iSchedule);
        I.start.addEventListener('input', iSchedule);
    }
    function discountNote(el, data) {
        const list = Array.isArray(data.discounts) ? data.discounts : [];
        el.hidden = !list.length;
        el.innerHTML = list.length
            ? `<strong>${list.map(esc).join(', ')}</strong> of this account applies to each charge whose bill code allows member discounts, by the Discount Privilege Rules. The bill saved shows the amount after the discount.`
            : '';
    }
    function fillInstallment(data) {
        const list = Array.isArray(data.bill_codes) ? data.bill_codes : [];
        iCodes = new Map(list.map(c => [String(c.id), c]));
        I.code.innerHTML = '<option value="">Choose the bill code</option>' + list.map(c => `<option value="${c.id}"${c.linked ? '' : ' disabled'}>${esc(c.code)}${c.description ? ' — ' + esc(c.description) : ''}${c.inventory ? (c.linked ? ' (material)' : ' (not linked to an item)') : ''}</option>`).join('');
        I.code.value = '';
        I.code.dispatchEvent(new Event('change'));
        I.qty.value = '1';
        I.amount.value = '';
        I.term.value = '6';
        iModes();
        I.mode.value = 'monthly';
        I.amort.value = 'fixed';
        iFlex = null;
        setDateValue(I.start, st.date);
        discountNote(I.disc, data);
        iCode();
        setSave('Save installment contract', !!list.length);
        if (!list.length) setError('No bill code is set up yet (Billing > Bill Codes).');
    }
    function checkInstallment() {
        const c = iCodes.get(I.code.value);
        if (!c) return bad(I.code, 'Choose the bill code.');
        if (c.inventory) {
            const q = num(I.qty.value);
            if (!(q > 0)) return bad(I.qty, 'The quantity must be more than zero.');
            if (q > num(c.stock)) return bad(I.qty, `Not enough ${c.code} in stock: ${qty(c.stock)} available.`);
        }
        const p = iPlan();
        if (p.error) return bad(p.field, p.error);
        if (I.amort.value === 'flexible') {
            const inputs = Array.from(I.body.querySelectorAll('.qb-flex'));
            const badOne = inputs.find(x => !(num(x.value) > 0));
            if (badOne) return bad(badOne, 'Each payment must be more than zero.');
            const sum = inputs.reduce((t, x) => t + cents(x.value), 0);
            if (sum !== cents(p.total)) return bad(inputs[inputs.length - 1], `The payments add up to ${peso(sum / 100)}, not ${peso(p.total)}. Adjust them.`);
        }
        return null;
    }
    function bodyInstallment(fd) {
        fd.append('bill_code_id', I.code.value);
        fd.append('quantity', iCodes.get(I.code.value)?.inventory ? I.qty.value : '1');
        fd.append('total_amount', money(I.amount.value));
        fd.append('term', I.term.value);
        fd.append('payment_mode', I.mode.value);
        fd.append('amortization_type', I.amort.value);
        fd.append('start_date', I.start.value);
        if (I.amort.value === 'flexible') I.body.querySelectorAll('.qb-flex').forEach(x => fd.append('schedule_amounts[]', money(x.value)));
    }

    // ------------------------------------------------------------------ One-Time Billing
    const O = {
        find: byId('qboFind'), list: byId('qboList'), sum: byId('qboSum'), date: byId('qboDate'), term: byId('qboTerm'),
        due: byId('qboDue'), noDue: byId('qboNoDue'), disc: byId('qboDiscount'),
    };
    let oCodes = new Map();
    const oRows = () => Array.from(O.list.querySelectorAll('.qb-charge'));
    function oAmount(row) {
        const c = oCodes.get(row.dataset.id);
        const amt = row.querySelector('.qb-o-amt');
        if (c && c.inventory) amt.value = money(materialAmount(c.price, row.querySelector('.qb-o-qty').value));
        return num(amt.value);
    }
    function oSummary() {
        const on = oRows().filter(r => r.querySelector('.qb-o-on').checked);
        const total = on.reduce((t, r) => t + oAmount(r), 0);
        if (!on.length) {
            O.sum.innerHTML = 'No charge ticked yet.';
            footNote.innerHTML = '';
        } else {
            const names = on.map(r => esc(oCodes.get(r.dataset.id)?.code || '')).join(', ');
            O.sum.innerHTML = `<span>${on.length} ${on.length === 1 ? 'charge' : 'charges'}: ${names}</span><strong>${peso(total)}</strong>`;
            footNote.innerHTML = `${on.length === 1 ? 'One charge' : on.length + ' charges'}, <strong>${peso(total)}</strong>`;
        }
        setSave(on.length > 1 ? `Post ${on.length} charges` : 'Post charge', !!st.data);
    }
    function oSetOn(row, on, focus) {
        row.classList.toggle('is-on', on);
        row.querySelectorAll('.qb-charge-fields input').forEach(i => { i.disabled = !on; });
        if (on && focus) {
            const first = row.querySelector(oCodes.get(row.dataset.id)?.inventory ? '.qb-o-qty' : '.qb-o-amt');
            if (first) { first.focus(); first.select(); }
        }
        oSummary();
    }
    function oFilter() {
        const q = (O.find.value || '').trim().toLowerCase();
        let shown = 0;
        oRows().forEach(r => {
            // a ticked charge stays in view
            const show = !q || r.dataset.search.includes(q) || r.querySelector('.qb-o-on').checked;
            r.hidden = !show;
            if (show) shown++;
        });
        let empty = O.list.querySelector('.qb-charges-empty');
        if (!shown && !empty) {
            O.list.insertAdjacentHTML('beforeend', '<div class="qb-charges-empty">No charge matches.</div>');
        } else if (shown && empty) {
            empty.remove();
        }
    }
    // the date issued, the term and the due date follow each other (the page's rule); no due date leaves them blank
    function oPushDue() {
        if (O.noDue.checked) return;
        const d = parseIso(O.date.value);
        const days = parseInt(O.term.value, 10);
        if (!d || !Number.isInteger(days) || days < 0) return;
        setDateValue(O.due, iso(addDays(d, days)));
    }
    function oPullTerm() {
        if (O.noDue.checked) return;
        const d = parseIso(O.date.value);
        const due = parseIso(O.due.value);
        if (!d || !due) return;
        const days = Math.round((due - d) / 86400000);
        O.term.value = days >= 0 ? String(days) : '';
    }
    function oNoDue() {
        const off = O.noDue.checked;
        O.term.disabled = off;
        O.due.disabled = off;
        if (off) { O.term.value = ''; setDateValue(O.due, ''); }
        else { if (O.term.value === '') O.term.value = '7'; oPushDue(); }
    }
    if (O.list) {
        O.list.addEventListener('change', ev => {
            const box = ev.target.closest('.qb-o-on');
            if (box) oSetOn(box.closest('.qb-charge'), box.checked, true);
        });
        O.list.addEventListener('input', ev => { if (ev.target.closest('.qb-charge-fields')) oSummary(); });
        O.find.addEventListener('input', oFilter);
        O.find.addEventListener('keydown', ev => { if (ev.key === 'Enter') ev.preventDefault(); });
        O.date.addEventListener('change', oPushDue);
        O.date.addEventListener('input', oPushDue);
        O.term.addEventListener('input', oPushDue);
        O.due.addEventListener('change', oPullTerm);
        O.noDue.addEventListener('change', oNoDue);
    }
    function fillOnetime(data) {
        const list = Array.isArray(data.bill_codes) ? data.bill_codes : [];
        oCodes = new Map(list.map(c => [String(c.id), c]));
        O.list.innerHTML = list.length ? list.map(c => `<div class="qb-charge${c.linked ? '' : ' is-off'}" data-id="${c.id}" data-search="${esc((c.code + ' ' + c.description).toLowerCase())}">
                <label class="qb-charge-check">
                    <input type="checkbox" class="qb-o-on"${c.linked ? '' : ' disabled'} aria-label="Bill ${esc(c.code)}">
                    <span class="qb-charge-name"><strong>${esc(c.code)}</strong>${c.description ? `<small>${esc(c.description)}</small>` : ''}${c.inventory
                        ? `<small>${c.linked ? `In stock: ${qty(c.stock)} at ${peso(c.price)} each` : 'Not linked to an item of the Item List (Bill Codes): it cannot be billed until it is.'}</small>` : ''}</span>
                </label>
                <div class="qb-charge-fields">
                    ${c.inventory ? `<label class="qb-charge-qty">Qty <input type="number" class="qb-o-qty" step="0.01" min="0.01" value="1" disabled aria-label="Quantity of ${esc(c.code)}"></label>` : ''}
                    <label class="qb-charge-amt">₱ <input type="number" class="qb-o-amt" step="0.01" min="0.01" value="${esc(c.price)}" disabled${c.inventory ? ' readonly title="A material is billed at its sales price times the quantity."' : ''} aria-label="Amount of ${esc(c.code)}"></label>
                </div>
            </div>`).join('') : '<div class="qb-charges-empty">No bill code is set up yet (Billing &gt; Bill Codes).</div>';
        O.find.value = '';
        setDateValue(O.date, st.date);
        O.noDue.checked = false;
        O.term.value = '7';
        oNoDue();
        discountNote(O.disc, data);
        oSummary();
    }
    function checkOnetime() {
        const on = oRows().filter(r => r.querySelector('.qb-o-on').checked);
        if (!on.length) return bad(O.find, 'Tick at least one charge and type its amount.');
        if (on.length > 30) return bad(O.find, 'Issue at most 30 charges at a time.');
        for (const r of on) {
            const c = oCodes.get(r.dataset.id);
            if (c.inventory) {
                const q = r.querySelector('.qb-o-qty');
                if (!(num(q.value) > 0)) return bad(q, `${c.code}: the quantity must be more than zero.`);
                if (num(q.value) > num(c.stock)) return bad(q, `${c.code}: not enough in stock. Available: ${qty(c.stock)}.`);
            }
            if (!(oAmount(r) > 0)) return bad(r.querySelector('.qb-o-amt'), `${c.code}: type an amount more than zero.`);
        }
        if (!parseIso(O.date.value)) return bad(O.date, 'Choose the date issued.');
        if (!O.noDue.checked) {
            const due = parseIso(O.due.value);
            if (!due) return bad(O.due, 'Choose the due date, or tick No due date.');
            if (due < parseIso(O.date.value)) return bad(O.due, 'The due date cannot be before the date issued.');
        }
        return null;
    }
    function bodyOnetime(fd) {
        oRows().filter(r => r.querySelector('.qb-o-on').checked).forEach(r => {
            const id = r.dataset.id;
            fd.append(`charges[${id}][on]`, '1');
            fd.append(`charges[${id}][amount]`, money(oAmount(r)));
            if (oCodes.get(id)?.inventory) fd.append(`charges[${id}][quantity]`, r.querySelector('.qb-o-qty').value);
        });
        fd.append('bill_date', O.date.value);
        if (O.noDue.checked) {
            fd.append('no_due_date', '1');
        } else {
            fd.append('term_days', O.term.value);
            fd.append('due_date', O.due.value);
        }
    }

    // ------------------------------------------------------------------ Fixed Share Capital Billing
    const S = {
        empty: byId('qbsEmpty'), form: byId('qbsForm'), memberWrap: byId('qbsMemberWrap'), member: byId('qbsMember'), account: byId('qbsAccount'),
        freq: byId('qbsFreq'), amount: byId('qbsAmount'), start: byId('qbsStart'), day: byId('qbsDay'), term: byId('qbsTerm'),
        preview: byId('qbsPreview'), plans: byId('qbsPlans'),
    };
    let sDayTouched = false;
    const sMembers = () => (st.data && Array.isArray(st.data.members) ? st.data.members : []);
    const sMember = () => sMembers().find(m => String(m.id) === S.member.value) || null;
    const dayIn = (y, m, day) => new Date(y, m, Math.min(day, new Date(y, m + 1, 0).getDate()));
    function sPlans(accounts) {
        const on = accounts.filter(a => a.plan);
        S.plans.hidden = !on.length;
        S.plans.innerHTML = on.length ? '<div class="qb-section-title"><span>Already on fixed billing</span></div>' + on.map(a => `<div class="qb-plan"><div><strong>${esc(a.no)} ${esc(a.product)}</strong>
                <span>${peso(a.plan.amount)} ${esc(String(a.plan.frequency).toLowerCase())}, ${esc(String(a.plan.status).toLowerCase())}${a.plan.next ? ', next posting ' + mdy(a.plan.next) : ''}. Its bills are listed on this collection on their posting days.</span></div>
                ${CFG.sharecapPage ? `<a href="${esc(CFG.sharecapPage)}" target="_blank" rel="noopener">Open the billing</a>` : ''}</div>`).join('') : '';
    }
    function sAccounts() {
        const m = sMember();
        const accounts = m ? m.accounts : [];
        const free = accounts.filter(a => !a.plan);
        S.account.innerHTML = accounts.map(a => `<option value="${a.id}"${a.plan ? ' disabled' : ''}>${esc(a.no)} ${esc(a.product)} (balance ${esc(a.balance)})${a.plan ? ': already on fixed billing' : ''}</option>`).join('');
        if (free.length) S.account.value = String(free[0].id);
        sPlans(accounts);
        let msg = '';
        if (!m) {
            msg = '';
        } else if (!accounts.length) {
            msg = `<strong>${esc(m.name)}</strong> has no open share capital account. Open one on Savings &amp; Deposits, then put the member on fixed billing.`;
        } else if (!free.length) {
            msg = `Every share capital account of <strong>${esc(m.name)}</strong> is already on fixed billing. To change a billing, open Fixed Share Capital Billing.`;
        }
        S.empty.hidden = !msg;
        S.empty.innerHTML = msg;
        S.form.hidden = !!msg;
        setSave('Save fixed billing', !msg && !!free.length);
        sPreview();
    }
    function sPreview() {
        const start = S.start.value;
        const day = Number(S.day.value || 0);
        const f = (st.data && st.data.frequencies) ? st.data.frequencies[S.freq.value] : null;
        const amt = num(S.amount.value);
        if (!parseIso(start) || !day || !f) { S.preview.textContent = 'Choose the frequency, the start date and the posting day.'; footNote.innerHTML = ''; return; }
        const [y, m] = start.split('-').map(Number);
        let first = dayIn(y, m - 1, day);
        if (iso(first) < start) first = dayIn(y, m, day);
        const step = d => dayIn(d.getFullYear(), d.getMonth() + f.months, day);
        const dates = [first];
        for (let k = 1; k < 3; k++) dates.push(step(dates[k - 1]));
        const every = {Monthly: 'month', Quarterly: 'three months', 'Semi-annually': 'six months', Annually: 'year'}[f.label] || f.label.toLowerCase();
        const termRaw = S.term.value.trim();
        const today = CFG.today || iso(new Date());
        let due = 0;
        for (let d = first, g = 0; iso(d) <= today && g < 600; d = step(d), g++) due++;
        S.preview.innerHTML = `Bills of <strong>${peso(amt)}</strong> posted on <strong>${dates.map(d => mdy(iso(d))).join(', ')}</strong> and every ${esc(every)} afterwards.`
            + (termRaw === '' ? ' No due date: the bills are open.' : ` Each due ${Number(termRaw)} day${Number(termRaw) === 1 ? '' : 's'} after its posting date.`)
            + (due > 0
                ? `<br>${due === 1 ? 'The bill of ' + mdy(iso(first)) + ' is posted' : 'The ' + due + ' bills of the posting days up to today are posted'} when you save, and listed on this collection ready to be paid.`
                : `<br>Nothing is due today: the first bill is listed on this collection on ${mdy(iso(first))}.`);
        footNote.innerHTML = amt > 0 ? `<strong>${peso(amt)}</strong> ${esc(f.label.toLowerCase())}` : '';
    }
    if (S.member) {
        S.member.addEventListener('change', sAccounts);
        S.account.addEventListener('change', sPreview);
        S.freq.addEventListener('change', sPreview);
        S.amount.addEventListener('input', sPreview);
        S.term.addEventListener('input', sPreview);
        S.day.addEventListener('change', () => { sDayTouched = true; sPreview(); });
        const startChanged = () => {
            const d = parseIso(S.start.value);
            if (d && !sDayTouched) S.day.value = String(d.getDate());
            sPreview();
        };
        S.start.addEventListener('change', startChanged);
        S.start.addEventListener('input', startChanged);
    }
    function fillSharecap(data) {
        const members = Array.isArray(data.members) ? data.members : [];
        const active = members.filter(m => m.status === 'active');
        S.freq.innerHTML = Object.entries(data.frequencies || {}).map(([k, f]) => `<option value="${esc(k)}">${esc(f.label)}</option>`).join('');
        S.freq.value = 'monthly';
        S.amount.value = '';
        S.term.value = '';
        sDayTouched = false;
        setDateValue(S.start, st.date);
        const d = parseIso(st.date);
        S.day.value = String(d ? d.getDate() : 1);
        const name = esc(st.member.full_name || 'This account');
        if (!active.length) {
            S.form.hidden = true;
            S.plans.hidden = true;
            S.empty.hidden = false;
            S.empty.innerHTML = members.length
                ? `<strong>${esc(members[0].name)}</strong> (member no. ${esc(members[0].no)}) is ${esc(members[0].status)} on the Members list: only active members are put on fixed billing.`
                : `<strong>${name}</strong> is not a member of the cooperative: no member on the Members list is the same person as this water-service account. Fixed Share Capital Billing is for members with share capital.`;
            setSave('Save fixed billing', false);
            footNote.innerHTML = '';
            return;
        }
        S.member.innerHTML = active.map(m => `<option value="${m.id}">${esc(m.name)} (member no. ${esc(m.no)})</option>`).join('');
        // the member with an account not yet on fixed billing first
        const pick = active.find(m => m.accounts.some(a => !a.plan)) || active[0];
        S.member.value = String(pick.id);
        // one member (the usual case): the account under collection is that member, no box to choose
        S.memberWrap.hidden = active.length === 1;
        sAccounts();
    }
    function checkSharecap() {
        if (!sMember()) return bad(S.member, 'Choose the cooperative member.');
        if (!S.account.value) return bad(S.account, 'Choose the share capital account.');
        if (!(num(S.amount.value) > 0)) return bad(S.amount, 'Type the fixed amount to be collected, more than zero.');
        if (cents(S.amount.value) > cents((st.data && st.data.max_amount) || '999999999.99')) return bad(S.amount, 'The amount is too large.');
        if (!parseIso(S.start.value)) return bad(S.start, 'Choose the start date of the billing.');
        const t = S.term.value.trim();
        if (t !== '' && (!/^\d+$/.test(t) || Number(t) > 3650)) return bad(S.term, 'Term (days) is a whole number of days from 0 to 3650, or blank for no due date.');
        return null;
    }
    function bodySharecap(fd) {
        fd.append('operation_token', (st.data && st.data.operation_token) || '');
        fd.append('action', 'save');
        fd.append('plan_id', '');
        fd.set('member_id', S.member.value);
        fd.append('sav_account_id', S.account.value);
        fd.append('frequency', S.freq.value);
        fd.append('amount', money(S.amount.value));
        fd.append('start_date', S.start.value);
        fd.append('posting_day', S.day.value);
        fd.append('term_days', S.term.value.trim());
    }

    // ------------------------------------------------------------------ Reading Entry (version 78, workbook v35)
    const R = {
        empty: byId('qbrEmpty'), form: byId('qbrForm'), period: byId('qbrPeriod'), periodNote: byId('qbrPeriodNote'),
        prev: byId('qbrPrev'), pres: byId('qbrPres'), cons: byId('qbrCons'), prevNote: byId('qbrPrevNote'), prevReset: byId('qbrPrevReset'),
        bill: byId('qbrBill'), date: byId('qbrDate'), term: byId('qbrTerm'), due: byId('qbrDue'), dateNote: byId('qbrDateNote'),
    };
    const R_STATE = {posted: 'already billed', later: 'a later period is read', not_ended: 'not ended yet'};
    let rSeq = 0;
    let rTimer = null;
    let rBill = null;   // the bill the reading makes: {key, amount_due, ...}
    const rPeriod = () => ((st.data && st.data.periods) || []).find(p => String(p.period_id) === String(R.period.value)) || null;
    const wholeOk = v => /^\d+$/.test(String(v ?? '').trim());
    function rTyped(p) {
        return !R.prev.readOnly && wholeOk(R.prev.value) && Number(R.prev.value) !== Number(p.prev_derived);
    }
    function rPrevNote() {
        const p = rPeriod();
        if (!p) return;
        const typed = rTyped(p);
        R.prev.classList.toggle('is-typed', typed || !!p.prev_typed);
        let note = p.prev_note || '';
        if (typed && !p.prev_typed) {
            note = Number(p.prev_left) <= 1
                ? 'Typed: this is the last time the previous reading can be typed for this account.'
                : `Typed: this uses one of the ${Number(p.prev_left)} times left for this account.`;
        }
        R.prevNote.textContent = note;
        R.prevReset.textContent = `Use the last reading (${Number(p.prev_derived)})`;
        R.prevReset.hidden = R.prev.readOnly || !(wholeOk(R.prev.value) && Number(R.prev.value) !== Number(p.prev_derived));
    }
    function rDue() {
        const p = rPeriod();
        const t = parseInt(R.term.value, 10);
        const end = p ? parseIso(p.end_date) : null;
        R.due.textContent = end && Number.isInteger(t) && t >= 1 && t <= 3650 ? mdy(iso(addDays(end, t))) : '—';
        rFoot();
    }
    function rFoot() {
        footNote.innerHTML = rBill && rBill.amount_due !== undefined
            ? `<strong>${peso(rBill.amount_due)}</strong> due ${esc(R.due.textContent)}`
            : '';
    }
    function rUpdate() {
        const p = rPeriod();
        clearTimeout(rTimer);
        rBill = null;
        rPrevNote();
        if (!p) return;
        const prevOk = wholeOk(R.prev.value);
        const presRaw = R.pres.value.trim();
        if (!prevOk) { R.cons.textContent = '—'; R.bill.innerHTML = '<div class="qb-rb-wait">Type the previous reading as a whole number.</div>'; rFoot(); return; }
        if (presRaw === '') { R.cons.textContent = '—'; R.bill.innerHTML = '<div class="qb-rb-wait">Type the present reading on the meter: the bill is worked out here.</div>'; rFoot(); return; }
        if (!wholeOk(presRaw)) { R.cons.textContent = '—'; R.bill.innerHTML = '<div class="qb-rb-wait is-bad">The present reading is a whole number.</div>'; rFoot(); return; }
        const prev = Number(R.prev.value), pres = Number(presRaw);
        if (pres < prev) { R.cons.textContent = '—'; R.bill.innerHTML = `<div class="qb-rb-wait is-bad">The present reading (${pres}) cannot be lower than the previous reading (${prev}).</div>`; rFoot(); return; }
        R.cons.textContent = `${(pres - prev).toLocaleString('en-US')} m³`;
        R.bill.innerHTML = '<div class="qb-rb-wait">Working out the bill…</div>';
        const seq = ++rSeq;
        rTimer = setTimeout(async () => {
            try {
                const r = await fetch(`${KINDS.reading.endpoint}?action=preview&member_id=${encodeURIComponent(st.member.pkey)}&prev=${prev}&pres=${pres}`,
                    {headers: {'Accept': 'application/json', 'X-Requested-With': 'XMLHttpRequest'}, credentials: 'same-origin'});
                let d = null;
                try { d = await r.json(); } catch (e) { d = null; }
                if (seq !== rSeq) return;
                if (!d || !d.success) throw new Error((d && d.error) || 'The bill could not be worked out.');
                rBill = d;
                const rows = [
                    ['Water charge', peso(d.base_charge)],
                    num(d.discount_amount) > 0 ? ['Discount', '- ' + peso(d.discount_amount)] : null,
                ].filter(Boolean);
                R.bill.innerHTML = `<div class="qb-rb">${rows.map(([k, v]) => `<div class="qb-rb-row"><span>${esc(k)}</span><strong>${esc(v)}</strong></div>`).join('')}`
                    + `<div class="qb-rb-row is-total"><span>Water bill</span><strong>${esc(peso(d.amount_due))}</strong></div>`
                    + `<div class="qb-rb-meta">${esc(Number(d.consumption).toLocaleString('en-US'))} m³ consumed${Number(d.free_m3) > 0 ? ', ' + esc(d.free_m3) + ' m³ free' : ''}${d.method ? ', ' + esc(d.method) : ''}</div></div>`;
                rFoot();
            } catch (err) {
                if (seq !== rSeq) return;
                R.bill.innerHTML = `<div class="qb-rb-wait is-bad">${esc(err.message || 'The bill could not be worked out.')}</div>`;
                rFoot();
            }
        }, 220);
    }
    function rSetPeriod() {
        const p = rPeriod();
        if (!p) return;
        R.periodNote.textContent = p.why || '';
        R.prev.value = String(p.prev ?? 0);
        R.prev.readOnly = !p.prev_editable;
        R.prev.tabIndex = p.prev_editable ? 0 : -1;
        R.pres.value = p.present !== null && p.present !== undefined ? String(p.present) : '';
        R.term.value = String(p.term_days || 15);
        // the bill date: the date of this collection when it is on or after the period end (and not ahead of today)
        const today = (st.data && st.data.today) || CFG.today || iso(new Date());
        setDateValue(R.date, st.date >= p.end_date && st.date <= today ? st.date : today);
        R.dateNote.textContent = `The bill date is on or after the end of the period (${p.end_text}), not later than today. The due date is the end of the period plus the term. ${p.term_note || ''}`;
        rDue();
        rUpdate();
    }
    if (R.period) {
        R.period.addEventListener('change', rSetPeriod);
        R.prev.addEventListener('input', rUpdate);
        R.pres.addEventListener('input', rUpdate);
        R.term.addEventListener('input', rDue);
        R.prevReset.addEventListener('click', () => {
            const p = rPeriod();
            if (!p) return;
            R.prev.value = String(p.prev_derived);
            rUpdate();
            R.prev.focus();
        });
    }
    function fillReading(data) {
        const periods = Array.isArray(data.periods) ? data.periods : [];
        const open = periods.filter(p => p.can_bill);
        rBill = null;
        if (data.setup_error || !open.length) {
            R.form.hidden = true;
            R.empty.hidden = false;
            R.empty.innerHTML = data.setup_error
                ? `<strong>${esc(data.setup_error)}</strong>`
                : (periods.length
                    ? '<strong>No open billing period can be billed for this account now.</strong><ul class="qb-rlist">'
                        + periods.map(p => `<li><span>${esc(p.label)}</span> ${esc(p.why)}</li>`).join('') + '</ul>'
                    : '<strong>No billing period is open.</strong> A reading is billed in an open period that has ended (Bill Period Management).');
            setSave('Save reading and post the bill', false);
            footNote.innerHTML = '';
            return;
        }
        R.form.hidden = false;
        R.empty.hidden = true;
        R.period.innerHTML = periods.map(p => `<option value="${esc(p.period_id)}"${p.can_bill ? '' : ' disabled'}>${esc(p.label)}${p.can_bill ? '' : ' (' + esc(R_STATE[p.state] || p.state) + ')'}</option>`).join('');
        R.period.value = String(data.first);
        setSave('Save reading and post the bill', true);
        rSetPeriod();
    }
    function checkReading() {
        const p = rPeriod();
        const today = (st.data && st.data.today) || CFG.today || iso(new Date());
        if (!p || !p.can_bill) return bad(R.period, 'Choose an open billing period that has ended.');
        if (!R.prev.readOnly && !wholeOk(R.prev.value)) return bad(R.prev, 'Type the previous reading as a whole number, 0 or more.');
        if (!wholeOk(R.pres.value)) return bad(R.pres, 'Type the present reading on the meter, a whole number.');
        if (Number(R.pres.value) < Number(R.prev.value)) return bad(R.pres, 'The present reading cannot be lower than the previous reading.');
        if (!parseIso(R.date.value)) return bad(R.date, 'Choose the bill date.');
        if (R.date.value < p.end_date) return bad(R.date, `The bill date cannot be before the end of the period (${p.end_text}).`);
        if (R.date.value > today) return bad(R.date, 'The bill date cannot be in the future.');
        const t = R.term.value.trim();
        if (!/^\d+$/.test(t) || Number(t) < 1 || Number(t) > 3650) return bad(R.term, 'The term is 1 to 3650 days.');
        return null;
    }
    function bodyReading(fd) {
        const p = rPeriod();
        fd.append('action', 'save');
        fd.append('period_id', String(p.period_id));
        fd.append('reading_id', p.reading_id ? String(p.reading_id) : '');
        if (!R.prev.readOnly) fd.append('prev_reading', R.prev.value.trim());
        fd.append('pres_reading', R.pres.value.trim());
        fd.append('billing_date', R.date.value);
        fd.append('term_days', R.term.value.trim());
    }

    const FILL = {installment: fillInstallment, onetime: fillOnetime, sharecap: fillSharecap, reading: fillReading};
    const CHECK = {installment: checkInstallment, onetime: checkOnetime, sharecap: checkSharecap, reading: checkReading};
    const BODY = {installment: bodyInstallment, onetime: bodyOnetime, sharecap: bodySharecap, reading: bodyReading};

    // ------------------------------------------------------------------ saving
    form.addEventListener('submit', async ev => {
        ev.preventDefault();
        if (st.busy || !st.data) return;
        const kind = st.kind;
        const problem = CHECK[kind]();
        if (problem) return setError(problem.msg, problem.field, true);
        if (kind !== 'sharecap' && classSel && !classSel.disabled && !classSel.value) return setError('Choose the class of the bill: it is required, and its journal entry carries it.', classSel, true);
        if (kind !== 'sharecap' && classSel && classSel.disabled) return setError('Set up the classes first (Financial > Class List): the bill is not saved without a class.');
        setError('');
        const fd = new FormData();
        fd.append('csrf_token', CFG.csrf || '');
        fd.append('member_id', String(st.member.pkey));
        if (kind !== 'sharecap' && classSel) fd.append('class_id', classSel.value);
        BODY[kind](fd);
        setBusy(true);
        let res = null;
        try {
            const r = await fetch(KINDS[kind].endpoint, {method: 'POST', body: fd, credentials: 'same-origin',
                headers: {'X-Requested-With': 'XMLHttpRequest', 'Accept': 'application/json'}});
            try { res = await r.json(); } catch (e) { res = null; }
            if (res && res.operation_token && st.data) st.data.operation_token = res.operation_token;
            if (!res) throw new Error(`The server did not answer as expected (HTTP ${r.status}). Check the billing page before trying again: the bill may have been saved.`);
            if (!res.success) throw new Error(res.error || res.message || 'The bill was not saved.');
        } catch (err) {
            setBusy(false);
            setError(err.message || 'The bill was not saved.');
            return;
        }
        setBusy(false);
        const done = st.onSaved;
        close();
        if (typeof done === 'function') done(res);
    });

    window.CollectionBilling = {open, close};
})();
