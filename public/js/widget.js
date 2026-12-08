// One widget in its own window on the desktop (GET /w/{id}): phpxe-desktop opens it frameless, transparent, under other
// windows, on every workspace and out of the taskbar (Desk::Sync). Pointing at it shows a handle: drag the grip to move
// the window (phpxe.window.drag; where it ends up is saved from the window.moved event), ⋯ for its size, the slides'
// speed, opening xe-widget, or taking it off the desktop. The drawing itself is tile.js's, same rules as the board.

import { el, get, post, drawHtml, drawSlides, waitingNote } from './tile.js';

const qs = (sel) => document.querySelector(sel);
const id = Number(location.pathname.split('/').pop());
const desk = qs('[data-desk]');
const body = qs('[data-body]');
const menu = qs('[data-menu]');
const more = qs('[data-more]');
const phpxe = window.phpxe;

let data = null;       // the last /api/placements/{id} answer
let drawn = null;      // {key, frame?, stop?}

const sizeLabel = (s) => s.replace('x', ' × ');
const keyOf = (p) => [p.size, p.widget.rev, p.interval, p.paused, matchMedia('(prefers-color-scheme: dark)').matches].join('|');

function note(text, bad = false) {
  body.replaceChildren(el('div', { class: bad ? 'stopped' : 'waiting', text }));
}

let lastOpen = 0;
async function openApp(page) {
  if (Date.now() - lastOpen < 2500) return;
  lastOpen = Date.now();
  try { await post(`/api/placements/${id}/open`, { page: typeof page === 'string' ? page : '' }); } catch (e) { flash(e.message); }
}

function flash(text) {
  const t = el('div', { class: 'flash', text });
  desk.append(t);
  setTimeout(() => t.remove(), 4000);
}

function draw() {
  const p = data.placement;
  qs('[data-name]').textContent = p.widget.label;
  document.title = `${p.widget.label} · xe-widget`;
  desk.title = '';
  if (drawn && drawn.key === keyOf(p)) return;
  drawn?.stop?.();
  body.replaceChildren();
  drawn = { key: keyOf(p) };
  desk.classList.remove('paused');
  if (!p.content) body.replaceChildren(waitingNote(p, openApp));
  else if (p.widget.kind === 'slides') Object.assign(drawn, drawSlides(desk, p, { open: (_, page) => openApp(page), held: () => !menu.hidden }));
  else Object.assign(drawn, drawHtml(body, p, data.frame_policy));
  // drawSlides puts its slides on the card itself: keep the handle and the menu above them.
  const slides = desk.querySelector(':scope > .slides');
  if (slides) body.append(slides);
}

async function load() {
  try {
    data = await get(`/api/placements/${id}`);
  } catch (e) {
    // Off the desktop, or its app isn't allowed any more: xe-widget closes this window; close it here too.
    if (/isn't on the desktop/.test(e.message) && phpxe) phpxe.window.close().catch(() => {});
    else note(e.message, true);
    return;
  }
  draw();
}

// region the ⋯ menu

function closeMenu() {
  menu.hidden = true;
  more.setAttribute('aria-expanded', 'false');
}

function openMenu() {
  if (!data) return;
  const p = data.placement;
  const w = p.widget;
  const items = [];
  if (w.sizes.length > 1) {
    items.push(el('div', { class: 'menu-row' }, el('span', { text: 'Size' }), ...w.sizes.map((s) => el('button', { type: 'button', 'aria-pressed': String(s === p.size), text: sizeLabel(s), onclick: async () => {
      closeMenu();
      try { await post(`/api/placements/${id}/size`, { size: s }); await load(); } catch (e) { flash(e.message); }
    } }))));
  }
  if (w.kind === 'slides') {
    const now = p.paused ? 'pause' : (p.interval === null ? '' : String(p.interval));
    const choices = [['', 'App\'s speed'], ...[5, 8, 12, 20, 30, 60].map((s) => [String(s), `Every ${s} s`]), ['pause', 'Paused']];
    if (!choices.some(([v]) => v === now)) choices.splice(1, 0, [now, `Every ${now} s`]);
    const sel = el('select', { 'aria-label': `How fast ${w.label} turns`, onchange: async () => {
      const v = sel.value;
      closeMenu();
      try {
        await post(`/api/placements/${id}/slides`, v === 'pause' ? { paused: true, interval: p.interval } : { paused: false, interval: v === '' ? null : Number(v) });
        await load();
      } catch (e) { flash(e.message); }
    } }, choices.map(([v, t]) => el('option', { value: v, text: t, selected: v === now })));
    items.push(el('div', { class: 'menu-row' }, el('span', { text: 'Slides' }), sel));
  }
  items.push(
    el('button', { type: 'button', class: 'menu-item', text: `Open ${w.app_name}`, onclick: () => { closeMenu(); openApp(); } }),
    el('button', { type: 'button', class: 'menu-item', text: 'Open xe-widget', onclick: () => { closeMenu(); phpxe?.call('app.activate').catch(() => {}); } }),
    el('button', { type: 'button', class: 'menu-item danger', text: 'Take it off the desktop', onclick: async () => {
      closeMenu();
      try { await post(`/api/placements/${id}/remove`); } catch (e) { flash(e.message); }
    } }));
  menu.replaceChildren(...items);
  menu.hidden = false;
  more.setAttribute('aria-expanded', 'true');
}

more.addEventListener('click', (e) => { e.stopPropagation(); menu.hidden ? openMenu() : closeMenu(); });
document.addEventListener('click', (e) => { if (!menu.hidden && !menu.contains(e.target)) closeMenu(); });
document.addEventListener('keydown', (e) => { if (e.key === 'Escape') closeMenu(); });

// endregion

// region moving

qs('[data-grip]').addEventListener('mousedown', (e) => {
  if (e.button !== 0 || !phpxe) return;
  e.preventDefault();
  phpxe.window.drag().catch(() => {});
});
qs('[data-name]').addEventListener('mousedown', (e) => {
  if (e.button !== 0 || !phpxe) return;
  e.preventDefault();
  phpxe.window.drag().catch(() => {});
});

let moveTimer = 0;
phpxe?.on('window.moved', (at) => {
  clearTimeout(moveTimer);
  moveTimer = setTimeout(() => { post(`/api/placements/${id}/move`, { x: at.x, y: at.y }).catch(() => {}); }, 700);
});

// endregion

// Only this widget's own frame may ask, and only to open its own app.
window.addEventListener('message', (e) => {
  if (e.data && e.data.xeWidget === 'open' && drawn?.frame && e.source === drawn.frame.contentWindow) openApp(e.data.page);
});

matchMedia('(prefers-color-scheme: dark)').addEventListener('change', () => { if (data) draw(); });
// New content arrives as apps send it: look every 15 seconds.
setInterval(() => { if (menu.hidden) load(); }, 15000);
load();
