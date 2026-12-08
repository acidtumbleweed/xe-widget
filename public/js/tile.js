// Drawing a widget, shared by the manager (js/board.js: previews) and each widget's own window on the desktop
// (js/widget.js).
//
// An html widget is the app's own drawing, shown in a frame with sandbox="allow-scripts" (no same-origin: it can't
// reach this page, its storage or /api) under FRAME_POLICY (nothing from the network). The one thing it may ask is to
// open its app, optionally at one of its pages: window.parent.postMessage({xeWidget: 'open', page: '/…'}, '*'), honoured
// only from that widget's own frame and only for its own app (the page is checked by the server). A frame that tries to load another page is put back, and stopped after a few tries. Slides are
// drawn here with textContent; every app string goes through el().

export async function post(url, body) {
  return answer(await fetch(url, { method: 'POST', headers: { 'Content-Type': 'application/json', 'X-Xe-Widget': '1' }, body: JSON.stringify(body ?? {}) }));
}
export async function get(url) {
  return answer(await fetch(url, { headers: { Accept: 'application/json' } }));
}
export async function answer(res) {
  let data = null;
  try { data = await res.json(); } catch { /* not JSON */ }
  if (!res.ok || data?.error) throw new Error((typeof data?.error === 'string' ? data.error : data?.error?.message) || `${res.status} ${res.statusText}`);
  return data;
}

/** An element with text (never markup from an app). */
export function el(tag, attrs = {}, ...kids) {
  const e = document.createElement(tag);
  for (const [k, v] of Object.entries(attrs)) {
    if (v === null || v === undefined || v === false) continue;
    if (k === 'class') e.className = v;
    else if (k === 'text') e.textContent = v;
    else if (k.startsWith('on')) e.addEventListener(k.slice(2), v);
    else e.setAttribute(k, v === true ? '' : v);
  }
  for (const kid of kids.flat()) if (kid !== null && kid !== undefined && kid !== false) e.append(kid);
  return e;
}

/** A widget with nothing yet: its app sends it when it runs, and a click starts the app. */
export function waitingNote(p, open) {
  return el('div', { class: 'waiting' },
    el('span', { text: `${p.widget.label}: ${p.widget.app_name} fills this in when it runs.` }),
    el('button', { type: 'button', class: 'small', text: `Start ${p.widget.app_name}`, onclick: (e) => { e.stopPropagation(); open(); } }));
}

/** The document an html widget's frame shows: the policy first (it can only be tightened after), the app's drawing after. */
export function frameDoc(content, policy) {
  const css = getComputedStyle(document.documentElement);
  const v = (n) => css.getPropertyValue(n).trim();
  const base = `:root{color-scheme:light dark;--xw-text:${v('--text')};--xw-muted:${v('--muted')};--xw-accent:${v('--accent')};--xw-bg:${v('--tile')};--xw-line:${v('--line')}}
html,body{margin:0;height:100%;background:transparent;color:var(--xw-text);font:14px/1.4 system-ui,-apple-system,"Segoe UI",Ubuntu,Cantarell,sans-serif;overflow:hidden}
[data-open]{cursor:pointer}`;
  const helper = `window.xeWidget={open:function(page){parent.postMessage({xeWidget:'open',page:typeof page==='string'?page:''},'*')}};
document.addEventListener('click',function(e){var t=e.target.closest&&e.target.closest('[data-open]');if(t)window.xeWidget.open(t.getAttribute('data-open'))});`;
  const esc = (s) => s.replace(/<\/(style)/gi, '<\\/$1');
  return `<!doctype html><html><head><meta charset="utf-8"><meta http-equiv="Content-Security-Policy" content="${policy.replace(/"/g, '&quot;')}">`
    + `<style>${base}</style><style>${esc(content.css || '')}</style><script>${helper}</script></head><body>${content.html}</body></html>`;
}

export function drawHtml(tile, p, policy) {
  const frame = el('iframe', { sandbox: 'allow-scripts', title: p.widget.label, referrerpolicy: 'no-referrer', loading: 'eager' });
  let loads = 0;
  let resets = 0;
  const doc = frameDoc(p.content, policy);
  frame.addEventListener('load', () => {
    loads++;
    if (loads === 1) return;
    // It went somewhere else (a link, location = …): put the drawing back; stop it after three tries.
    resets++;
    if (resets >= 3) {
      frame.remove();
      tile.append(el('div', { class: 'stopped', text: `${p.widget.label} kept trying to open a web page, so it was stopped. It shows again when ${p.widget.app_name} sends something new.` }));
      return;
    }
    loads = 0;
    frame.srcdoc = doc;
  });
  frame.srcdoc = doc;
  tile.append(frame);
  return { frame };
}

export function drawSlides(tile, p, { open, held = () => false }) {
  const box = el('div', { class: 'slides' });
  const slides = p.content.slides.map((s, i) => {
    const parts = [];
    if (s.image) parts.push(el('img', { src: s.image, alt: '' }));
    if (s.title) parts.push(el('p', { class: 't', text: s.title }));
    if (s.text) parts.push(el('p', { class: 'x', text: s.text }));
    const b = el('div', { class: 'slide' + (i === 0 ? ' on' : '') + (s.image ? ' has-image' : '') + (s.open ? ' can-open' : ''), role: s.open ? 'button' : null, tabindex: s.open ? '0' : null,
      title: s.open ? `Open ${p.widget.app_name}` : null, 'aria-hidden': i === 0 ? null : 'true' }, parts);
    if (s.open) {
      b.addEventListener('click', () => open(p, s.page));
      b.addEventListener('keydown', (e) => { if (e.key === 'Enter' || e.key === ' ') { e.preventDefault(); open(p, s.page); } });
    }
    return b;
  });
  box.append(...slides);
  let at = 0;
  const dots = slides.length > 1 ? el('div', { class: 'dots' }, slides.map((_, i) => el('button', { type: 'button', class: i === 0 ? 'on' : '', 'aria-label': `Slide ${i + 1}`, onclick: (e) => { e.stopPropagation(); go(i); restart(); } }))) : null;
  if (dots) box.append(dots);
  function go(i) {
    slides[at].classList.remove('on');
    slides[at].setAttribute('aria-hidden', 'true');
    dots?.children[at].classList.remove('on');
    at = (i + slides.length) % slides.length;
    slides[at].classList.add('on');
    slides[at].removeAttribute('aria-hidden');
    dots?.children[at].classList.add('on');
  }
  const seconds = p.interval ?? p.content.interval ?? 8;
  let timer = 0;
  let hover = false;
  function restart() {
    clearInterval(timer);
    if (slides.length > 1 && !p.paused) timer = setInterval(() => { if (!hover && !held() && !document.hidden) go(at + 1); }, seconds * 1000);
  }
  tile.addEventListener('mouseenter', () => { hover = true; });
  tile.addEventListener('mouseleave', () => { hover = false; });
  tile.classList.toggle('paused', p.paused && slides.length > 1);
  restart();
  tile.append(box);
  return { stop: () => clearInterval(timer) };
}

