// xe-widget's manager window: what's on the desktop (previews, sizes, taking widgets off), the apps that offer widgets,
// and the settings. Everything comes from /api (see public/index.php). Inside phpxe-desktop each placed widget is also
// a window of its own on the desktop (js/widget.js); outside it (php -S) this board is the only place they show.

import { el, get, post, drawHtml, drawSlides, waitingNote } from './tile.js';

const qs = (sel, root = document) => root.querySelector(sel);
const qsa = (sel, root = document) => [...root.querySelectorAll(sel)];

let toastTimer = 0;
function toast(text, bad = false) {
  const el = qs('[data-toast]');
  el.textContent = text;
  el.className = 'toast' + (bad ? ' bad' : '');
  el.hidden = false;
  clearTimeout(toastTimer);
  toastTimer = setTimeout(() => { el.hidden = true; }, bad ? 7000 : 3000);
}

function when(utc) {
  if (!utc) return 'nothing yet';
  const d = new Date(utc.replace(' ', 'T') + 'Z');
  const mins = Math.round((Date.now() - d) / 60000);
  if (mins < 1) return 'just now';
  if (mins < 60) return `${mins} min ago`;
  if (mins < 60 * 24) return `${Math.round(mins / 60)} h ago`;
  return d.toLocaleDateString([], { month: 'short', day: 'numeric' });
}
const sizeLabel = (s) => s.replace('x', ' × ');

// region views

const VIEWS = ['board', 'apps', 'settings'];
let view = 'board';

function show(name) {
  view = VIEWS.includes(name) ? name : 'board';
  try { localStorage.setItem('xw-view', view); } catch { /* private window */ }
  qsa('[data-view]').forEach((b) => { b.classList.toggle('active', b.dataset.view === view); b.setAttribute('aria-selected', String(b.dataset.view === view)); });
  qsa('[data-pane]').forEach((p) => { p.hidden = p.dataset.pane !== view; });
  qs('[data-board-tools]').hidden = view !== 'board';
  if (view === 'board') loadBoard();
  if (view === 'apps') loadApps();
  if (view === 'settings') loadSettings();
}

// endregion

// region the board

let state = null;           // the last /api/board answer
let arranging = false;
const tiles = new Map();    // placement id → {el, key, timer, …}

/** The bar a tile shows while arranging: the grip, its name, its size, slides' speed, take it off. */
function arrangeBar(p) {
  const w = p.widget;
  const bar = el('div', { class: 'bar' },
    el('span', { class: 'grip', title: 'Drag to move', 'aria-hidden': 'true', text: '⠿' }),
    el('span', { class: 'name', title: `${w.label} · ${w.app_name}`, text: w.label }));
  if (w.sizes.length > 1) {
    const sel = el('select', { 'aria-label': `Size of ${w.label}`, onchange: async () => {
      try { await post(`/api/placements/${p.id}/size`, { size: sel.value }); loadBoard(); } catch (e) { toast(e.message, true); }
    } }, w.sizes.map((s) => el('option', { value: s, text: sizeLabel(s), selected: s === p.size })));
    bar.append(sel);
  }
  if (w.kind === 'slides') {
    const choices = [['', 'App\'s speed'], ...[5, 8, 12, 20, 30, 60].map((s) => [String(s), `Every ${s} s`]), ['pause', 'Paused']];
    const now = p.paused ? 'pause' : (p.interval === null ? '' : String(p.interval));
    const sel = el('select', { 'aria-label': `How fast ${w.label} turns`, onchange: async () => {
      const v = sel.value;
      try {
        await post(`/api/placements/${p.id}/slides`, v === 'pause' ? { paused: true, interval: p.interval } : { paused: false, interval: v === '' ? null : Number(v) });
        loadBoard();
      } catch (e) { toast(e.message, true); }
    } }, choices.map(([v, t]) => el('option', { value: v, text: t, selected: v === now })));
    if (!choices.some(([v]) => v === now)) sel.prepend(el('option', { value: now, text: `Every ${now} s`, selected: true }));
    bar.append(sel);
  }
  if (state.desktop) bar.append(el('button', { type: 'button', title: 'Put its window back at a free spot on the screen', 'aria-label': `Find ${w.label} on the desktop`, text: '⌖', onclick: async () => {
    try { await post(`/api/placements/${p.id}/place`); toast(`${w.label} is back on the screen.`); } catch (e) { toast(e.message, true); }
  } }));
  bar.append(el('button', { type: 'button', class: 'danger', title: 'Take it off the board', 'aria-label': `Take ${w.label} off the board`, text: '✕', onclick: async () => {
    try { await post(`/api/placements/${p.id}/remove`); toast(`${w.label} is off ${state.desktop ? 'the desktop' : 'the board'}. Add it again any time.`); loadBoard(); } catch (e) { toast(e.message, true); }
  } }));
  return bar;
}

function tileKey(p) {
  return [p.size, p.widget.rev, p.interval, p.paused, state.settings.columns].join('|');
}

function makeTile(p) {
  const [w, h] = p.size.split('x').map(Number);
  const tile = el('div', { class: 'tile', 'data-id': String(p.id), style: `--w:${Math.min(w, state.settings.columns)};--h:${h}` });
  const t = { el: tile, key: tileKey(p) };
  tile.append(arrangeBar(p));
  if (!p.content) tile.append(waitingNote(p, () => openApp(p)));
  else if (p.widget.kind === 'slides') Object.assign(t, drawSlides(tile, p, { open: openApp, held: () => arranging }));
  else Object.assign(t, drawHtml(tile, p, state.frame_policy));
  tile.append(el('span', { class: 'who', text: `${p.widget.app_name} · ${when(p.widget.updated)}` }));
  // Arranging: drag a tile onto another to put it before that one.
  tile.addEventListener('dragstart', (e) => { tile.classList.add('dragging'); e.dataTransfer.setData('text/plain', String(p.id)); e.dataTransfer.effectAllowed = 'move'; });
  tile.addEventListener('dragend', () => { tile.classList.remove('dragging'); qsa('.drop-before').forEach((x) => x.classList.remove('drop-before')); });
  tile.addEventListener('dragover', (e) => { if (!arranging) return; e.preventDefault(); tile.classList.add('drop-before'); });
  tile.addEventListener('dragleave', () => tile.classList.remove('drop-before'));
  tile.addEventListener('drop', async (e) => {
    e.preventDefault();
    tile.classList.remove('drop-before');
    const moved = qs(`.tile[data-id="${CSS.escape(e.dataTransfer.getData('text/plain'))}"]`);
    if (!moved || moved === tile) return;
    tile.before(moved);
    try { await post('/api/board/order', { ids: qsa('.board .tile').map((x) => Number(x.dataset.id)) }); } catch (err) { toast(err.message, true); loadBoard(); }
  });
  return t;
}

async function loadBoard() {
  try {
    state = await get('/api/board');
  } catch (e) {
    toast(e.message, true);
    return;
  }
  const board = qs('[data-board]');
  board.style.setProperty('--cols', state.settings.columns);
  board.style.setProperty('--cell', state.settings.cell + 'px');
  board.classList.toggle('arranging', arranging);
  qs('[data-empty]').hidden = state.board.length > 0;
  qs('[data-on-desktop]').hidden = !state.desktop || state.board.length === 0;
  qs('[data-edit]').hidden = state.board.length === 0;
  setWaiting(state.waiting);

  const seen = new Set();
  const order = [];
  for (const p of state.board) {
    seen.add(p.id);
    let t = tiles.get(p.id);
    if (!t || t.key !== tileKey(p)) {
      t?.stop?.();
      const fresh = makeTile(p);
      if (t) t.el.replaceWith(fresh.el);
      t = fresh;
      tiles.set(p.id, t);
    } else {
      const who = qs('.who', t.el);
      if (who) who.textContent = `${p.widget.app_name} · ${when(p.widget.updated)}`;
    }
    order.push(t.el);
  }
  for (const [id, t] of tiles) if (!seen.has(id)) { t.stop?.(); t.el.remove(); tiles.delete(id); }
  // On the desktop each widget sits where the person drags its window; the order only matters for this board.
  tiles.forEach((t) => { t.el.draggable = arranging && !state.desktop; });
  if (state.desktop) reportScreen();
  // Put them in order without reloading frames that didn't move.
  order.forEach((e, i) => { if (board.children[i] !== e) board.insertBefore(e, board.children[i] ?? null); });
}

/** Tells xe-widget the free part of the screen, so new widgets land on it (they go down its right-hand side). */
let screenSent = '';
async function reportScreen() {
  const s = { x: screen.availLeft ?? 0, y: screen.availTop ?? 0, width: screen.availWidth, height: screen.availHeight };
  const key = JSON.stringify(s);
  if (key === screenSent || !s.width || !s.height) return;
  screenSent = key;
  try { await post('/api/screen', s); } catch { screenSent = ''; }
}

function setWaiting(n) {
  const b = qs('[data-waiting]');
  b.hidden = !n;
  b.textContent = String(n);
}

const lastOpen = new Map();
async function openApp(p, page) {
  const now = Date.now();
  if (now - (lastOpen.get(p.id) ?? 0) < 2500) return;
  lastOpen.set(p.id, now);
  try { await post(`/api/placements/${p.id}/open`, { page: typeof page === 'string' ? page : '' }); toast(`Opening ${p.widget.app_name}…`); } catch (e) { toast(e.message, true); }
}

// Only a widget's own frame may ask, and only to open its own app.
window.addEventListener('message', (e) => {
  if (!e.data || e.data.xeWidget !== 'open' || arranging) return;
  for (const [id, t] of tiles) {
    if (t.frame && t.frame.contentWindow === e.source) {
      const p = state?.board.find((x) => x.id === id);
      if (p) openApp(p, e.data.page);
      return;
    }
  }
});

function setArranging(on) {
  arranging = on;
  const b = qs('[data-edit]');
  b.textContent = on ? 'Done' : 'Arrange';
  b.setAttribute('aria-pressed', String(on));
  qs('[data-arrange-note]').hidden = !on;
  qs('[data-arrange-note]').textContent = state?.desktop
    ? 'Pick a size or take widgets off here. To move one, drag its window on the desktop by the handle at its top. ⌖ puts a lost one back on the screen.'
    : 'Drag widgets by their handle to move them, pick a size, or take them off. Click Done when it looks right.';
  loadBoard();
}

async function openAdd() {
  const box = qs('[data-available]');
  box.replaceChildren(el('p', { class: 'muted', text: 'Reading…' }));
  qs('[data-add-dialog]').hidden = false;
  let data;
  try { data = await get('/api/board'); } catch (e) { box.replaceChildren(el('p', { class: 'bad-text', text: e.message })); return; }
  const list = data.available;
  if (!list.length) {
    box.replaceChildren(el('p', { class: 'muted', text: data.waiting
      ? `${data.waiting === 1 ? 'An app is' : `${data.waiting} apps are`} waiting for you under Apps: allow one to add its widgets.`
      : 'Every widget your apps offer is on the board already. Apps that work with xe-widget offer theirs when they run.' }));
    if (data.waiting) box.append(el('div', {}, el('button', { type: 'button', class: 'primary', text: 'Go to Apps', onclick: () => { qs('[data-add-dialog]').hidden = true; show('apps'); } })));
    return;
  }
  box.replaceChildren(...list.map((w) => {
    const sel = w.sizes.length > 1 ? el('select', { 'aria-label': `Size of ${w.label}` }, w.sizes.map((s) => el('option', { value: s, text: sizeLabel(s) }))) : null;
    return el('div', { class: 'choice' },
      el('div', { class: 'what' }, el('b', { text: w.label }), el('span', { class: 'small muted', text: [w.app_name, w.kind === 'slides' ? 'slideshow' : '', w.description].filter(Boolean).join(' · ') })),
      sel ?? el('span', { class: 'small muted', text: sizeLabel(w.sizes[0]) }),
      el('button', { type: 'button', class: 'primary small', text: 'Add', onclick: async (e) => {
        e.target.disabled = true;
        try { await post('/api/board/add', { widget: w.id, size: sel?.value ?? w.sizes[0] }); toast(`${w.label} is on ${data.desktop ? 'your desktop' : 'the board'}.`); e.target.closest('.choice').remove(); loadBoard(); }
        catch (err) { e.target.disabled = false; toast(err.message, true); }
      } }));
  }));
}

// endregion

// region apps

async function loadApps() {
  const box = qs('[data-apps]');
  let data;
  try { data = await get('/api/apps'); } catch (e) { box.replaceChildren(el('p', { class: 'bad-text', text: e.message })); return; }
  setWaiting(data.apps.filter((a) => a.status === 'pending').length);
  const problems = (data.problems || []).map((t) => el('p', { class: 'small muted', text: `Couldn't read what ${t}` }));
  if (!data.apps.length) {
    box.replaceChildren(el('p', { class: 'muted', text: 'No app on this computer offers widgets yet. Install one that does (xe-deploy, xe-tube…) and it shows up here.' }), ...problems);
    return;
  }
  const label = { pending: 'Waiting for you', allowed: 'Allowed', blocked: 'Blocked' };
  box.replaceChildren(...data.apps.map((a) => {
    const act = (status) => async () => {
      try { await post(`/api/apps/${a.id}/status`, { status }); toast(status === 'allowed' ? `${a.name} is allowed: add its widgets from the board.` : `${a.name} is ${status}.`); loadApps(); }
      catch (e) { toast(e.message, true); }
    };
    const actions = el('div', { class: 'actions' },
      a.status !== 'allowed' ? el('button', { type: 'button', class: 'primary small', text: 'Allow', onclick: act('allowed') }) : null,
      a.status !== 'blocked' ? el('button', { type: 'button', class: 'small', text: 'Block', onclick: act('blocked') }) : null,
      el('button', { type: 'button', class: 'small danger', text: 'Forget', title: 'Forget it and its widgets: it waits for you again the next time it says hello', onclick: async () => {
        if (!confirm(`Forget ${a.name} and take its widgets off the board?`)) return;
        try { await post(`/api/apps/${a.id}/delete`); loadApps(); } catch (e) { toast(e.message, true); }
      } }));
    return el('div', { class: 'app-card' },
      el('div', { class: 'head' }, el('h3', { text: a.name }), el('span', { class: 'state ' + a.status, text: label[a.status] }), actions),
      el('div', { class: 'small muted', text: [a.slug, a.description, a.installed ? '' : 'not installed here (its widgets can\'t open it)', a.ran ? '' : 'found on this computer: its widgets fill in once it runs'].filter(Boolean).join(' · ') }),
      a.widgets.length
        ? el('ul', { class: 'widget-list' }, a.widgets.map((w) => el('li', {},
            el('b', { text: w.label }),
            el('span', { class: 'small muted', text: [w.kind === 'slides' ? 'slideshow' : 'drawing', w.sizes.map(sizeLabel).join(', '), w.placed ? 'on the board' : '', a.ran ? `updated ${when(w.updated)}` : '', w.pull_error ? `couldn't read it: ${w.pull_error}` : ''].filter(Boolean).join(' · ') }))))
        : el('p', { class: 'small muted', text: 'It offers no widgets right now.' }));
  }), ...problems);
}

// endregion

// region settings

async function loadSettings() {
  const form = qs('[data-settings]');
  try {
    const s = await get('/api/settings');
    form.columns.value = s.columns;
    form.cell.value = s.cell;
    qs('[data-autostart-row]').hidden = s.autostart === null;
    qs('[data-not-desktop]').hidden = s.desktop;
    if (s.autostart !== null) form.autostart.checked = s.autostart;
    qs('[data-data-dir]').textContent = s.data;
  } catch (e) { toast(e.message, true); }
}

qs('[data-settings]').addEventListener('submit', async (e) => {
  e.preventDefault();
  const f = e.target;
  const body = { columns: Number(f.columns.value), cell: Number(f.cell.value) };
  if (!qs('[data-autostart-row]').hidden) body.autostart = f.autostart.checked;
  try { await post('/api/settings', body); toast('Saved.'); } catch (err) { toast(err.message, true); }
});

// endregion

qsa('[data-view]').forEach((b) => b.addEventListener('click', () => show(b.dataset.view)));
qsa('[data-add]').forEach((b) => b.addEventListener('click', openAdd));
qs('[data-edit]').addEventListener('click', () => setArranging(!arranging));
qsa('[data-close]').forEach((b) => b.addEventListener('click', () => { b.closest('.modal').hidden = true; }));
document.addEventListener('keydown', (e) => { if (e.key === 'Escape') qsa('.modal').forEach((m) => { m.hidden = true; }); });
// The colours widgets get follow the computer's light/dark: draw them again when it changes.
matchMedia('(prefers-color-scheme: dark)').addEventListener('change', () => { tiles.forEach((t) => { t.stop?.(); t.el.remove(); }); tiles.clear(); if (view === 'board') loadBoard(); });
// New content arrives as apps send it: look every 15 seconds while the board is in view.
setInterval(() => { if (view === 'board' && !arranging && !document.hidden && qs('[data-add-dialog]').hidden) loadBoard(); }, 15000);
document.addEventListener('visibilitychange', () => { if (!document.hidden && view === 'board') loadBoard(); });

let first = 'board';
try { first = localStorage.getItem('xw-view') || 'board'; } catch { /* private window */ }
show(first);
