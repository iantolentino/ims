const $ = (selector, root = document) => root.querySelector(selector);
const $$ = (selector, root = document) => [...root.querySelectorAll(selector)];
const params = new URLSearchParams(location.search);

// ---- Lists: search, filters, sorting and pages ----
const grid = $('.listgrid');
const rows = $$('tr[data-search]');
const pager = $('#pagination');
const search = $('#search');
const CHOICES = ['q', 'status', 'location', 'category'];
const NARROW = 900; // at this width and below, rows are cards
const blank = { q: '', status: '', location: '', category: '', sort: '', down: false, page: 1 };
const memory = `ims-list-${grid?.dataset.kind}`;
let list = { ...blank };
let pageSize = 10;
if (grid) {
  const asked = CHOICES.filter(key => params.get(key));
  const from = document.referrer && new URL(document.referrer);
  // Filters stay while you open, change and close records in one list. A link with its own filters wins.
  if (asked.length) asked.forEach(key => { list[key] = params.get(key); });
  else if (from && from.pathname === location.pathname && new URLSearchParams(from.search).get('page') === grid.dataset.kind) try { list = { ...blank, ...JSON.parse(sessionStorage.getItem(memory)) }; } catch { /* start with a clean list */ }
  $$('.side a').forEach(link => link.addEventListener('click', () => sessionStorage.removeItem(memory)));
}
if (search) search.value = list.q;

// On phones each row becomes a card, and every value shows its column name.
const table = $('table.records');
const headings = $$('thead th', table ?? document.body).map(th => th.textContent.trim());
rows.forEach(row => [...row.cells].forEach((cell, i) => { cell.dataset.label ??= headings[i]; }));

const FILTERS = { status: 'status', location: 'location', category: 'group' }; // filter name, and where a row keeps it
function matching() {
  const text = list.q.trim().toLowerCase();
  const fits = (row, key) => !list[key] || (row.dataset[FILTERS[key]] || '__unassigned__') === list[key];
  return rows.filter(row => row.dataset.search.includes(text) && Object.keys(FILTERS).every(key => fits(row, key)));
}
function sorted(found) {
  const newest = (a, b) => (b.dataset.created || '').localeCompare(a.dataset.created || '') || b.dataset.id - a.dataset.id;
  const button = list.sort && $(`.col-${CSS.escape(list.sort)} [data-sort]`, table);
  if (!button) return found.sort(newest);
  const value = row => $(`.col-${CSS.escape(list.sort)}`, row).dataset.value;
  const compare = button.dataset.sort === 'number' ? (a, b) => a - b : (a, b) => a.localeCompare(b, undefined, { numeric: true, sensitivity: 'base' });
  return found.sort((a, b) => compare(value(a), value(b)) * (list.down ? -1 : 1) || newest(a, b));
}
function render() {
  if (!table) return;
  const found = sorted(matching());
  const size = pager ? pageSize : Infinity;
  const pages = Math.max(1, Math.ceil(found.length / size));
  list.page = Math.min(Math.max(1, list.page), pages);
  const first = pager ? (list.page - 1) * size : 0;
  rows.forEach(row => { row.hidden = true; });
  found.forEach((row, i) => { row.hidden = i < first || i >= first + size; row.parentElement.append(row); });
  if (pager) {
    pager.hidden = !found.length;
    $('#no-results').hidden = found.length > 0 || !rows.length;
    $('#page-summary').textContent = `${first + 1}–${Math.min(first + size, found.length)} of ${found.length}`;
    $('#prev-page').disabled = list.page === 1;
    $('#next-page').disabled = list.page === pages;
  }
  $$('[data-filter]').forEach(button => button.setAttribute('aria-pressed', String(list[button.dataset.filter] === button.dataset.value)));
  $$('th [data-sort]', table).forEach(button => {
    const th = button.parentElement;
    if (list.sort && th.classList.contains(`col-${list.sort}`)) th.setAttribute('aria-sort', list.down ? 'descending' : 'ascending');
    else th.removeAttribute('aria-sort');
  });
  const clear = $('#clear-filters');
  if (clear) clear.hidden = !CHOICES.some(key => list[key]);
  if (grid) sessionStorage.setItem(memory, JSON.stringify(list));
  showChips();
  showPicked();
}
// The filters in use, above the list, so they can be seen and removed when the filter panel is closed.
function showChips() {
  const chips = $('#chips');
  if (!chips) return;
  const used = Object.keys(FILTERS).filter(key => list[key]);
  chips.replaceChildren(...used.map(key => {
    const button = $$('[data-filter]').find(b => b.dataset.filter === key && b.dataset.value === list[key]);
    const title = $('legend', button?.parentElement ?? document.createElement('i'))?.textContent ?? key;
    const text = `${title}: ${button ? $('span', button).textContent : list[key]}`;
    const chip = Object.assign(document.createElement('button'), { type: 'button', className: 'chip', textContent: text });
    chip.setAttribute('aria-label', `Remove filter ${text}`);
    chip.addEventListener('click', () => { change({ [key]: '' }); ($('.chip', chips) ?? search).focus(); });
    return chip;
  }));
  const was = chips.hidden;
  chips.hidden = !used.length;
  if (was !== chips.hidden) fitRows(); // the line of filters takes the space of a row
}
function change(values) { Object.assign(list, { page: 1 }, values); render(); }
// Shows as many rows as fit the window, so a list is paged instead of scrolled.
function fitRows() {
  const shown = rows.filter(row => !row.hidden);
  if (!pager || !shown.length) return;
  const first = (list.page - 1) * pageSize;
  let size = 10;
  if (window.innerWidth > NARROW) {
    const top = shown[0].parentElement.getBoundingClientRect().top + window.scrollY;
    const height = Math.max(...shown.map(row => row.getBoundingClientRect().height));
    size = Math.max(5, Math.floor((window.innerHeight - top - pager.offsetHeight - 24) / height));
  }
  if (size === pageSize) return;
  pageSize = size;
  list.page = Math.floor(first / size) + 1;
  render();
}
search?.addEventListener('input', () => change({ q: search.value }));
$$('[data-filter]').forEach(button => button.addEventListener('click', () => { const { filter, value } = button.dataset; change({ [filter]: list[filter] === value ? '' : value }); }));
$('#clear-filters')?.addEventListener('click', () => { search.value = ''; change({ q: '', status: '', location: '', category: '' }); search.focus(); });
$$('[data-sort]').forEach(button => button.addEventListener('click', () => {
  const key = button.parentElement.className.match(/col-(\w+)/)[1];
  change({ sort: key, down: list.sort === key && !list.down });
}));
$('#prev-page')?.addEventListener('click', () => { list.page--; render(); });
$('#next-page')?.addEventListener('click', () => { list.page++; render(); });
rows.forEach(row => row.addEventListener('click', event => { if (!event.target.closest('a,button,input,label')) $('.itemname', row)?.click(); }));
if (window.innerWidth <= NARROW) $('.filters')?.removeAttribute('open');

// ---- Selecting records ----
const boxOf = row => $('.pick input', row);
const picked = () => rows.filter(row => boxOf(row)?.checked);
function showPicked() {
  const bar = $('#bulk');
  if (!bar) return;
  const chosen = picked();
  const wasHidden = bar.hidden;
  bar.hidden = !chosen.length;
  const found = matching();
  const unseen = chosen.filter(row => !found.includes(row)).length; // ticked before the search or filters changed
  $('strong', bar).textContent = `${chosen.length} selected${unseen ? `, ${unseen} hidden by filters` : ''}`;
  const all = $('#pick-all');
  all.textContent = `Select all ${found.length}`;
  all.hidden = found.every(row => boxOf(row).checked);
  rows.forEach(row => row.classList.toggle('picked', boxOf(row).checked));
  const shown = rows.filter(row => !row.hidden);
  const box = $('#pick-page');
  box.checked = shown.length > 0 && shown.every(row => boxOf(row).checked);
  box.indeterminate = !box.checked && shown.some(row => boxOf(row).checked);
  if (bar.hidden !== wasHidden) fitRows(); // the bar takes the space of a row
}
const pick = (some, on) => { some.forEach(row => { boxOf(row).checked = on; }); showPicked(); };
$$('.pick input', table ?? document.body).forEach(box => box.addEventListener('change', () => { if (box.id === 'pick-page') pick(rows.filter(row => !row.hidden), box.checked); else showPicked(); }));
$('#pick-all')?.addEventListener('click', () => pick(matching(), true));
$('#pick-none')?.addEventListener('click', () => pick(rows, false));

// ---- Recording an activity on one record or on several ----
const actionDialog = $('#action-dialog');
const labelOf = type => $(`#menu [data-do="${type}"]`).textContent.trim();
const AMOUNTS = { Receive: ['Quantity received', 1], Issue: ['Quantity issued', 1], Adjustment: ['Quantity counted', 0] };
const things = n => `${n} ${n === 1 ? actionDialog.dataset.one : actionDialog.dataset.many}`;
function openAction(type, records, { keep = false, amounts = {}, bulk = false } = {}) {
  const form = $('form', actionDialog);
  if (!keep) { $$('input:not([type=hidden]),textarea', form).forEach(input => { input.value = ''; }); $('.notice', form)?.remove(); }
  const fitting = records.filter(record => record.dataset.fits.split(' ').includes(type));
  const skipped = records.length - fitting.length;
  if (bulk && !fitting.length) return toast(`${labelOf(type)} does not fit any of the selected ${actionDialog.dataset.many}.`);
  const [first] = records;
  form.elements.action.value = bulk ? 'bulk' : 'event';
  form.elements.event_type.value = type;
  form.elements.id.value = bulk ? '' : first.dataset.id;
  form.elements.stamp.value = bulk ? '' : first.dataset.stamp;
  form.elements.seen.value = records.map(record => record.dataset.quantity).join(',');
  form.elements.ids.value = bulk ? records.map(record => record.dataset.id).join(',') : '';
  form.elements.stamps.value = bulk ? records.map(record => record.dataset.stamp).join(',') : '';
  $('h2', form).textContent = bulk ? `${labelOf(type)}: ${things(fitting.length)}` : labelOf(type);
  $('[data-who]', form).textContent = bulk ? (skipped ? `${things(skipped)} will be skipped because of the current status.` : 'Applies to everything you selected.') : `${first.dataset.name}, ${first.dataset.about}`;
  $('.button.primary', form).textContent = labelOf(type);
  $$('[data-for]', form).forEach(label => { const on = label.dataset.for === type; label.hidden = !on; $('input,textarea,select', label).disabled = !on; });
  const note = form.elements.detail;
  note.required = type === 'Note';
  $('em', note.parentElement).hidden = note.required;
  const amount = $('#amount');
  if (amount) {
    const [label, min] = AMOUNTS[type];
    const input = $('input', amount);
    amount.hidden = input.disabled = bulk;
    $('span', amount).textContent = label;
    input.min = min;
    $('#amounts').replaceChildren(...(bulk ? fitting : []).map(record => {
      const field = Object.assign(document.createElement('label'), { className: 'field row' });
      field.append(Object.assign(document.createElement('span'), { textContent: `${record.dataset.name}, ${record.dataset.about}` }), Object.assign(document.createElement('input'), { name: `amounts[${record.dataset.id}]`, type: 'number', min, step: 1, required: true, value: amounts[record.dataset.id] ?? '' }));
      return field;
    }));
  }
  actionDialog.showModal();
  $$('input:not([type=hidden]),textarea', form).find(input => !input.disabled && input.offsetParent)?.focus();
}
function askDelete(records) {
  const form = $('#delete-form');
  const several = records.length > 1;
  form.elements.action.value = several ? 'bulk' : 'delete';
  form.elements.id.value = several ? '' : records[0].dataset.id;
  form.elements.ids.value = several ? records.map(record => record.dataset.id).join(',') : '';
  const found = matching();
  const unseen = several ? records.filter(row => !found.includes(row)).length : 0;
  form.dataset.confirm = `Delete ${several ? things(records.length) : records[0].dataset.name}? ${several ? 'They move' : 'It moves'} to deleted records and can be restored from there.${unseen ? ` ${unseen} of them ${unseen === 1 ? 'is' : 'are'} hidden by your search or filters.` : ''}`;
  form.requestSubmit();
}
const act = (type, records, bulk = false) => (type === 'Delete' ? askDelete(records) : openAction(type, records, { bulk }));
$$('.drawer [data-do]').forEach(button => button.addEventListener('click', () => act(button.dataset.do, [button.closest('[data-id]')])));
$$('[data-bulk]').forEach(button => button.addEventListener('click', () => {
  const chosen = picked();
  if (button.dataset.bulk === 'Export') location.href = `backend/export.php?kind=${grid.dataset.kind}&ids=${chosen.map(row => row.dataset.id).join(',')}`;
  else act(button.dataset.bulk, chosen, true);
}));

// ---- The pencil menu ----
const menu = $('#menu');
let menuFor = null;
$$('[data-menu]').forEach(button => button.addEventListener('click', () => {
  menuFor = button.closest('[data-id]');
  const { id, name, fits } = menuFor.dataset;
  menu.setAttribute('aria-label', `Actions for ${name}`);
  $$('[data-do]', menu).forEach(item => { item.hidden = item.dataset.do !== 'Delete' && !fits.split(' ').includes(item.dataset.do); });
  $$('[data-link]', menu).forEach(item => { item.href = item.dataset.link + id; });
  const row = rows.find(r => r.dataset.id === id);
  $('[data-select] span', menu).textContent = boxOf(row).checked ? 'Remove from selection' : `Select this ${actionDialog.dataset.one}`;
  menu.showPopover();
  const at = button.getBoundingClientRect();
  const below = at.bottom + 4;
  menu.style.left = `${Math.max(8, at.right - menu.offsetWidth)}px`;
  menu.style.top = `${Math.max(8, below + menu.offsetHeight > window.innerHeight ? Math.min(at.top - 4, window.innerHeight - 8) - menu.offsetHeight : below)}px`;
  $('a,button', menu).focus({ preventScroll: true });
}));
menu?.addEventListener('click', event => {
  const item = event.target.closest('button');
  menu.hidePopover();
  if (!item) return;
  if (item.dataset.do) act(item.dataset.do, [menuFor]);
  else { const row = rows.find(r => r.dataset.id === menuFor.dataset.id); pick([row], !boxOf(row).checked); }
});
menu?.addEventListener('keydown', event => {
  const step = { ArrowDown: 1, ArrowUp: -1 }[event.key];
  if (!step) return;
  event.preventDefault();
  const items = $$('a,button', menu).filter(item => !item.hidden);
  items[(items.indexOf(document.activeElement) + step + items.length) % items.length].focus();
});
if (menu) window.addEventListener('scroll', () => menu.hidePopover(), true);
document.addEventListener('keydown', event => { if (event.key === 'Escape' && !$('dialog[open]') && !menu?.matches(':popover-open')) $('#close-record')?.click(); });

// ---- Dialogs ----
$$('[data-dialog]').forEach(button => button.addEventListener('click', () => {
  const dialog = document.getElementById(button.dataset.dialog);
  $('.notice', dialog)?.remove(); // the reason an earlier form was refused
  $('form', dialog).reset(); // never carry a password over to another account
  if (button.dataset.id) { // account and name dialogs in Settings: the button says which one it is for
    $('[name=id]', dialog).value = button.dataset.id;
    const { name, role, roleName } = button.dataset;
    for (const [field, value] of Object.entries(JSON.parse(button.dataset.values || '{}'))) $(`[name=${field}]`, dialog).value = value;
    $('[data-who]', dialog).textContent = roleName ? `${name} is now: ${roleName}` : `For ${name}`;
    const demote = $('[data-demote]', dialog);
    if (demote) {
      demote.hidden = role !== 'superadmin';
      $('input', demote).required = !demote.hidden;
      const choice = $('[name=role]', dialog);
      if (demote.hidden) choice.value = role;
      const top = $('[value=superadmin]', choice);
      top.hidden = top.disabled = role !== 'admin'; // only an admin can go one step up
      choice.dispatchEvent(new Event('change'));
    }
  }
  dialog.showModal();
}));
$('#role-dialog [name=role]')?.addEventListener('change', event => { // full access needs your own password
  const promote = $('[data-promote]');
  promote.hidden = event.target.value !== 'superadmin';
  $('input', promote).required = !promote.hidden;
});
$$('[data-close]').forEach(button => button.addEventListener('click', () => button.closest('dialog').close()));
$$('form[data-range]').forEach(form => {
  const { start, end } = form.elements;
  const check = () => end.setCustomValidity(start.value && end.value && start.value > end.value ? 'The end date must be on or after the start date.' : '');
  form.addEventListener('input', check);
  form.addEventListener('submit', () => form.closest('dialog').close());
});
// Forms with a question are only sent after it is answered.
$$('form[data-confirm],#delete-form').forEach(form => form.addEventListener('submit', event => {
  if (form.dataset.answered) return;
  event.preventDefault();
  const dialog = document.createElement('dialog');
  const box = Object.assign(document.createElement('div'), { className: 'dialog-form' });
  const buttons = Object.assign(document.createElement('div'), { className: 'dialog-actions' });
  const cancel = Object.assign(document.createElement('button'), { type: 'button', className: 'button secondary', textContent: 'Cancel', onclick: () => dialog.close() });
  const go = Object.assign(document.createElement('button'), { type: 'button', className: `button ${form.dataset.confirmButton === 'Record audit' ? 'primary' : 'danger'}`, textContent: form.dataset.confirmButton || 'Continue', onclick: () => { dialog.close(); form.dataset.answered = '1'; form.requestSubmit(); } });
  buttons.append(cancel, go);
  box.append(Object.assign(document.createElement('p'), { id: 'question', textContent: form.dataset.confirm }), buttons);
  dialog.setAttribute('aria-labelledby', 'question');
  dialog.append(box);
  dialog.addEventListener('close', () => dialog.remove());
  document.body.append(dialog);
  dialog.showModal();
}));
// Stop double clicks while a form is being saved. Runs after the question above.
document.addEventListener('submit', event => {
  if (event.defaultPrevented || event.target.method !== 'post') return;
  $$('button:not([type=button])', event.target).forEach(button => { button.disabled = true; });
});
window.addEventListener('pageshow', event => { if (event.persisted) location.reload(); }); // a page from the Back button may be out of date

// ---- Before people are signed out for being idle ----
// Typed work is not lost: they can stay signed in, or sign in again in a new tab and go on here.
const idleDialog = $('#idle-dialog');
const idleLimit = $('.side').dataset.idle * 1000;
const WARN_BEFORE = 120000;
let signIn = $('.side').dataset.session; // changes with every sign-in
let lastSeen; // when the server last heard from this sign-in, in any tab
function seenNow() { lastSeen = Date.now(); localStorage.setItem('ims-seen', `${lastSeen} ${signIn}`); }
seenNow();
let idleShown = '';
function showIdle(state, note = '') {
  const out = state === 'out';
  idleShown = state;
  $('h2', idleDialog).textContent = out ? 'You were signed out' : 'Still working?';
  $('p', idleDialog).textContent = note || (out ? 'What you typed is still on this page. Sign in again in a new tab, then come back and continue.' : 'You will be signed out in less than 2 minutes, because this page has not been used for a while.');
  $('a', idleDialog).hidden = !out;
  $('button', idleDialog).textContent = out ? 'Continue here' : 'Stay signed in';
  if (!idleDialog.open) idleDialog.showModal();
}
function checkIdle() {
  const [time, latest] = (localStorage.getItem('ims-seen') ?? '').split(' ');
  if (latest === signIn) lastSeen = Math.max(lastSeen, Number(time));
  // Someone signed in again in another tab, so the forms on this page need the new form code first.
  const left = latest && latest !== signIn ? 0 : idleLimit - (Date.now() - lastSeen);
  const state = left <= 0 ? 'out' : left <= WARN_BEFORE ? 'soon' : '';
  if (state && state !== idleShown) showIdle(state);
  if (!state && idleShown === 'soon') { idleShown = ''; idleDialog.close(); } // another tab is in use
}
setInterval(checkIdle, 10000);
window.addEventListener('storage', event => { if (event.key === 'ims-seen') checkIdle(); }); // another tab was used
document.addEventListener('visibilitychange', checkIdle); // the computer may have been asleep
$('button', idleDialog).addEventListener('click', async () => {
  try {
    const reply = await fetch('settings.php');
    if (reply.url.includes('login.php')) return showIdle('out', idleShown === 'out' ? 'You are not signed in yet. Use Sign in, then come back and continue.' : '');
    if (!reply.ok) throw new Error(reply.status);
    // A new sign-in has a new form code, so the forms on this page need it too.
    const page = new DOMParser().parseFromString(await reply.text(), 'text/html');
    const code = $('[name=csrf]', page).value;
    $$('[name=csrf]').forEach(input => { input.value = code; });
    signIn = $('.side', page).dataset.session;
    seenNow();
    idleShown = '';
    idleDialog.close();
  } catch { showIdle(idleShown, 'The server could not be reached. Check your connection and try again.'); }
});

function toast(message) {
  $('.toast')?.remove();
  const box = Object.assign(document.createElement('div'), { className: 'toast', textContent: message });
  box.setAttribute('role', 'status');
  document.body.append(box);
  fadeToast();
}
function fadeToast() { const box = $('.toast'); setTimeout(() => box?.remove(), 6000); }

// ---- Settings ----
$('#list-choice')?.addEventListener('change', event => event.target.form.submit());
const themes = $$('input[name=theme]');
themes.forEach(choice => {
  choice.checked = choice.value === document.documentElement.dataset.theme;
  choice.addEventListener('change', () => { document.documentElement.dataset.theme = choice.value; localStorage.setItem('ims-theme', choice.value); });
});

// ---- Save a record's details as a picture ----
$('#save-image')?.addEventListener('click', () => {
  const title = $('.drawer h2').textContent.trim();
  const items = [...$$('.drawer [data-fact]').map(el => [el.dataset.fact, el.textContent]), ...$$('.drawer .fields > div').map(el => [$('dt', el).textContent, $('dd', el).textContent])];
  const canvas = document.createElement('canvas');
  const ctx = canvas.getContext('2d');
  const [width, margin, gap] = [1400, 76, 36];
  const column = (width - 2 * margin - gap) / 2;
  const font = (size, bold = '') => { ctx.font = `${bold} ${size}px Segoe UI, sans-serif`; };
  const write = (text, x, y, color, max) => { ctx.fillStyle = color; ctx.fillText(text, x, y, max); };
  font(22);
  function wrap(value) {
    const lines = [];
    let line = '';
    for (const word of value.replace(/\s+/g, ' ').trim().split(' ')) {
      for (const part of word.match(/.{1,32}/gu) || ['']) {
        const longer = line ? `${line} ${part}` : part;
        if (line && ctx.measureText(longer).width > column - 42) { lines.push(line); line = part; } else line = longer;
      }
    }
    return [...lines, line || '—'];
  }
  const pairs = [];
  for (let i = 0; i < items.length; i += 2) {
    const cells = items.slice(i, i + 2).map(([label, value]) => ({ label, lines: wrap(value) }));
    pairs.push({ cells, height: 82 + Math.max(...cells.map(cell => cell.lines.length)) * 30 });
  }
  canvas.width = width;
  canvas.height = 300 + pairs.reduce((sum, pair) => sum + pair.height, 0) + 20;
  ctx.fillStyle = '#f4f6f8'; ctx.fillRect(0, 0, width, canvas.height);
  ctx.fillStyle = '#00544e'; ctx.fillRect(0, 0, width, 180);
  font(18); write('Inventory Management System', margin, 72, '#ffffff');
  font(34, 'bold'); write('Record details', margin, 120, '#ffffff');
  font(29, 'bold'); write(title, margin, 246, '#1b2430', width - 2 * margin);
  let y = 280;
  for (const pair of pairs) {
    pair.cells.forEach((cell, i) => {
      const x = margin + i * (column + gap);
      ctx.fillStyle = '#fff'; ctx.fillRect(x, y, column, pair.height - 18);
      ctx.strokeStyle = '#dde2e8'; ctx.strokeRect(x + .5, y + .5, column - 1, pair.height - 19);
      font(16); write(cell.label, x + 20, y + 30, '#56616e');
      font(22); cell.lines.forEach((line, j) => write(line, x + 20, y + 62 + j * 30, '#1b2430'));
    });
    y += pair.height;
  }
  const link = document.createElement('a');
  link.download = `${title.replace(/[^a-z0-9]+/gi, '-').replace(/^-|-$/g, '').slice(0, 50) || 'inventory-record'}.png`;
  link.href = canvas.toDataURL('image/png');
  link.click();
});

// ---- Start ----
render();
fitRows();
window.addEventListener('resize', fitRows);
if ($('.toast')) fadeToast();
$$('.side,.tabs,.lines,.groups').forEach(box => $('[aria-current]', box)?.scrollIntoView({ block: 'nearest', inline: 'nearest' }));
$$('dialog[data-open]').forEach(dialog => {
  if (dialog !== actionDialog) return dialog.showModal();
  const { open, ids, amounts } = dialog.dataset;
  const wanted = ids ? ids.split(',') : [$('[name=id]', dialog).value];
  const records = rows.filter(row => wanted.includes(row.dataset.id));
  // The record was changed or deleted by someone else, so the form no longer applies. Still say why nothing was saved.
  if (!records.length || !records.some(row => row.dataset.fits.split(' ').includes(open))) { const why = $('.notice', dialog); if (why) toast(why.textContent); return; }
  if (ids) pick(records, true);
  openAction(open, records, { keep: true, bulk: Boolean(ids), amounts: JSON.parse(amounts || '{}') });
});
