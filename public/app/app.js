/* Webio Outreach – interface.
   Data lives on the server (api/db). Every change is sent as an operation to api/ops;
   every 10 s the app checks whether a teammate, an API client or the mail sync changed anything.
   Each member has their own login and mailbox; companies and campaigns have an owner. */
(() => {
'use strict';

const RAW = window.WM_DB || { meta: {}, niches: [], campaigns: [], companies: [], events: [], blocklist: [] };
let DB = JSON.parse(JSON.stringify(RAW));
const $ = (s, r = document) => r.querySelector(s);
const $$ = (s, r = document) => [...r.querySelectorAll(s)];
const esc = (v) => String(v ?? '').replace(/[&<>"']/g, (ch) => ({ '&': '&amp;', '<': '&lt;', '>': '&gt;', '"': '&quot;', "'": '&#39;' }[ch]));
const NB = ' ';
let ME = null, USERS = {};
const LS = { get: (k) => { try { return localStorage.getItem(k); } catch { return null; } }, set: (k, v) => { try { localStorage.setItem(k, v); } catch {} } };
const uName = (id) => USERS[id]?.name || '';
const uColor = (id) => USERS[id]?.color || 'var(--ink-3)';
const team = () => Object.values(USERS).filter((u) => u.active);
const multi = () => team().length > 1;
function byLabel(by) {
  if (!by) return '';
  const m = /^u(\d+)$/.exec(by);
  if (m) return Number(m[1]) === ME?.id ? 'you' : (uName(Number(m[1])) || '');
  return { pastas: 'from mail', claude: 'API', sistema: 'system', vartotoja: '' }[by] ?? by;
}
const who = (id) => id && USERS[id] ? `<span class="who" style="--uc:${esc(uColor(id))}" title="${esc(uName(id))}"><i aria-hidden="true"></i>${esc(uName(id))}</span>` : '';
/* whose work to show: "visi" (everyone) or a member id, remembered in this browser */
let OWN = LS.get('wm-own') || 'visi';
const mine = (x) => OWN === 'visi' || String(x.owner || '') === String(OWN);
function ownSwitch() {
  if (!multi()) return '';
  const opts = [['visi', 'Everyone'], ...team().map((u) => [String(u.id), u.id === ME?.id ? 'Mine' : u.name])];
  return `<div class="seg seg--own" role="group" aria-label="Whose work">${opts.map(([v, l]) => `<button type="button" data-own="${esc(v)}" aria-pressed="${OWN === v}">${v !== 'visi' ? `<i class="who__d" style="--uc:${esc(uColor(Number(v)))}" aria-hidden="true"></i>` : ''}${esc(l)}</button>`).join('')}</div>`;
}

/* ---------- datos ---------- */
const MONTHS = ['Jan', 'Feb', 'Mar', 'Apr', 'May', 'Jun', 'Jul', 'Aug', 'Sep', 'Oct', 'Nov', 'Dec'];
const WD = ['Sunday', 'Monday', 'Tuesday', 'Wednesday', 'Thursday', 'Friday', 'Saturday'];
const toDate = (s) => { if (!s) return null; const [y, m, d] = String(s).slice(0, 10).split('-').map(Number); return (y && m && d) ? new Date(y, m - 1, d) : null; };
const isoOf = (dt) => `${dt.getFullYear()}-${String(dt.getMonth() + 1).padStart(2, '0')}-${String(dt.getDate()).padStart(2, '0')}`;
const qp = new URLSearchParams(location.search);
const TODAY = toDate(qp.get('today')) || (() => { const n = new Date(); return new Date(n.getFullYear(), n.getMonth(), n.getDate()); })();
const TODAY_ISO = isoOf(TODAY);
const daysFrom = (s) => { const d = toDate(s); return d ? Math.round((TODAY - d) / 864e5) : null; }; // + past, − future
const fmtDay = (s) => { const d = toDate(s); return d ? `${MONTHS[d.getMonth()]}${NB}${d.getDate()}` : ''; };
const fmtNum = (s) => s ? String(s).slice(5, 10) : '';
const isoWeek = (d) => { const t = new Date(Date.UTC(d.getFullYear(), d.getMonth(), d.getDate())); const day = t.getUTCDay() || 7; t.setUTCDate(t.getUTCDate() + 4 - day); const y0 = new Date(Date.UTC(t.getUTCFullYear(), 0, 1)); return Math.ceil(((t - y0) / 864e5 + 1) / 7); };
function rel(s) {
  const n = daysFrom(s); if (n === null) return '';
  if (n === 0) return 'today'; if (n === 1) return 'yesterday'; if (n === -1) return 'tomorrow';
  return n > 0 ? `${n}${NB}days ago` : `in ${-n}${NB}days`;
}
function due(s) {
  const n = daysFrom(s); if (n === null) return null;
  if (n > 0) return { cls: 'chip--late', label: `${n}${NB}${n === 1 ? 'day' : 'days'} late`, late: true };
  if (n === 0) return { cls: 'chip--today', label: 'Today' };
  if (n === -1) return { cls: 'chip--soon', label: 'Tomorrow' };
  if (n >= -6) return { cls: '', label: `In ${-n}${NB}days` };
  return { cls: '', label: fmtDay(s) };
}
function agendaLabel(s) {
  const n = daysFrom(s);
  if (n === 0) return 'Today';
  if (n === -1) return 'Tomorrow';
  const d = toDate(s);
  if (n >= -6) return `${WD[d.getDay()]}, ${fmtDay(s)}`;
  return fmtDay(s);
}

/* ---------- language ---------- */
function pl(n, one, many) { return n === 1 ? one : many; }
const W = {
  darbas: (n) => pl(n, 'task', 'tasks'),
  imone: (n) => pl(n, 'company', 'companies'),
  imoniu: (n) => pl(n, 'company', 'companies'),
  laiskas: (n) => pl(n, 'email', 'emails'),
  gavejas: (n) => pl(n, 'recipient', 'recipients'),
  kampanija: (n) => pl(n, 'campaign', 'campaigns'),
};
const pct = (x) => `${Math.round(x * 1000) / 10}%`;
const eur = (n) => `€${String(n).replace(/\B(?=(\d{3})+(?!\d))/g, ',')}`;
const fold = (s) => String(s || '').toLowerCase().normalize('NFD').replace(/[̀-ͯ]/g, '');

/* ---------- statuses and events ---------- */
const ST = {
  klientas:     { l: 'Client',          c: '--s-win' },
  konsultacija: { l: 'In talks',        c: '--s-talk' },
  atsake:       { l: 'Replied',         c: '--signal' },
  issiusta:     { l: 'Waiting',         c: '--s-sent' },
  neatsake:     { l: 'No reply',        c: '--s-quiet' },
  nesidomi:     { l: 'Not interested',  c: '--s-no' },
  nesiusti:     { l: 'Do not contact',  c: '--s-stop' },
  nepristatyta: { l: 'Bounced',         c: '--s-bounce' },
  juodrastis:   { l: 'Draft',           c: '--s-draft', ring: true },
  rezervas:     { l: 'Reserve',         c: '--s-res', ring: true },
};
const ST_ORDER = Object.keys(ST);
const TABS = [
  ['visos', 'All'], ['issiusta', 'Waiting'], ['atsake', 'Replied'], ['konsultacija', 'In talks'], ['klientas', 'Clients'],
  ['neatsake', 'No reply'], ['nesidomi', 'Not interested'], ['nepristatyta', 'Bounced'], ['nesiusti', 'Do not contact'],
  ['juodrastis', 'Drafts'], ['rezervas', 'Reserve'],
];
const EV = {
  rastas:       { l: 'Added to list',         c: '--s-res', ring: true },
  issiusta:     { l: 'Email sent',            c: '--s-sent' },
  priminimas:   { l: 'Follow-up sent',        c: '--s-sent' },
  velavimas:    { l: 'Delivery delayed',      c: '--s-bounce', ring: true },
  nepristatyta: { l: 'Email bounced',         c: '--s-bounce' },
  atsake:       { l: 'Replied',               c: '--signal' },
  atsisake:     { l: 'Said no',               c: '--s-stop' },
  skambutis:    { l: 'Phone call',            c: '--s-talk' },
  demo:         { l: 'Demo ready',            c: '--s-talk' },
  klientas:     { l: 'Became a client',       c: '--s-win' },
  nesiusti:     { l: 'Added to do-not-contact', c: '--s-stop', ring: true },
  busena:       { l: 'Status changed',        c: '--ink-2', ring: true },
  pastaba:      { l: 'Note',                  c: '--ink-2', ring: true },
  atsakyta:     { l: 'We replied',            c: '--s-talk', ring: true },
  gauta:        { l: 'Email received',        c: '--signal' },
};
const EV_FORM = [['atsake', 'Replied / interested'], ['atsisake', 'Said no'], ['skambutis', 'Phone call'], ['demo', 'Demo ready'], ['klientas', 'Became a client'], ['nepristatyta', 'Email bounced'], ['pastaba', 'Note']];
const EV_TO_STATUS = { atsake: 'atsake', atsisake: 'nesiusti', skambutis: 'konsultacija', klientas: 'klientas', nepristatyta: 'nepristatyta' };
/* an event also sets the next step: a reply means "answer today" */
const NEXT_ON_EVENT = { atsake: 'Reply and offer a demo with their name on it', skambutis: null, klientas: null, atsisake: null, nepristatyta: 'Find another public email (their website) or call' };
const STAGES = [['ideja', 'Idea'], ['analize', 'Research'], ['sablonas', 'Template'], ['kampanija', 'Campaigns'], ['parduota', 'Sold']];

const dot = (c, ring) => `<span class="dot${ring ? ' dot--ring' : ''}" style="--c:var(${c})" aria-hidden="true"></span>`;
const stBadge = (s) => { const x = ST[s] || { l: s, c: '--ink-2' }; return `<span class="st">${dot(x.c, x.ring)}${esc(x.l)}</span>`; };

/* ---------- indexes ---------- */
const byId = (arr) => Object.fromEntries(arr.map((x) => [x.id, x]));
let CO = byId(DB.companies), CA = byId(DB.campaigns), NI = byId(DB.niches);
function reindex() { CO = byId(DB.companies); CA = byId(DB.campaigns); NI = byId(DB.niches); }
const COLL_KEY = { companies: 'id', campaigns: 'id', niches: 'id', events: 'id', blocklist: 'domain' };
/* same operation logic as Store::apply on the server */
function applyLocal(ops) {
  for (const o of ops) {
    if (o.op === 'meta') { DB.meta = { ...DB.meta, ...JSON.parse(JSON.stringify(o.set)) }; continue; }
    const key = COLL_KEY[o.coll]; const arr = DB[o.coll] || (DB[o.coll] = []);
    if (o.op === 'add') { arr.push({ ...o.value }); continue; }
    if (o.op === 'upsert') { const i = arr.findIndex((x) => x[key] === o.value[key]); if (i >= 0) arr[i] = { ...arr[i], ...o.value }; else arr.push({ ...o.value }); continue; }
    const i = arr.findIndex((x) => x[key] === o.id);
    if (o.op === 'patch' && i >= 0) arr[i] = { ...arr[i], ...o.set };
    if (o.op === 'remove' && i >= 0) arr.splice(i, 1);
  }
  reindex();
}
function newEvent(cid, type, text, date, extra = {}) {
  return { id: 'u' + Date.now().toString(36) + Math.random().toString(36).slice(2, 6), company: cid, campaign: null, date: date || TODAY_ISO, time: new Date().toTimeString().slice(0, 5), type, text, by: ME ? 'u' + ME.id : 'vartotoja', ...extra };
}
function evOf(cid) { return DB.events.filter((e) => e.company === cid); }
function lastEv(c) {
  let best = null;
  for (const e of DB.events) if (e.company === c.id && (!best || (e.date + (e.time || '')) >= (best.date + (best.time || '')))) best = e;
  return best;
}
const contacted = (c) => DB.events.some((e) => e.company === c.id && e.type === 'issiusta');
const nicheName = (id) => NI[id]?.name || id || '—';
const nicheShort = (id) => NI[id]?.short || NI[id]?.name || id || '—';
const campName = (id) => CA[id]?.name || id || '—';
const recipients = (cid) => DB.companies.filter((c) => c.campaigns.includes(cid));
function countBy(arr, f) { const o = {}; for (const x of arr) { const k = f(x); o[k] = (o[k] || 0) + 1; } return o; }
function replied(c, cid) { return DB.events.some((e) => e.company === c.id && (e.type === 'atsake' || e.type === 'atsisake') && (!cid || !e.campaign || e.campaign === cid)); }
function stats(list, cid) {
  const by = countBy(list, (c) => c.status);
  const n = list.length, bounced = by.nepristatyta || 0, delivered = n - bounced;
  const rep = list.filter((c) => replied(c, cid)).length;
  const interested = (by.atsake || 0) + (by.konsultacija || 0) + (by.klientas || 0);
  return { n, by, bounced, delivered, replied: rep, interested, clients: by.klientas || 0, waiting: by.issiusta || 0, rate: delivered ? rep / delivered : 0, deals: list.reduce((s, c) => s + (c.deal || 0), 0) };
}

/* ---------- ribbon ---------- */
function ribbon(list, { sm = false, intro = false, label = '' } = {}) {
  const by = countBy(list, (c) => c.status);
  const segs = ST_ORDER.filter((s) => by[s]);
  if (!segs.length) return `<div class="ribbon${sm ? ' ribbon--sm' : ''}" aria-hidden="true"><span class="ribbon__seg ribbon__seg--ring" style="--w:1;--c:var(--line-2)"></span></div>`;
  const aria = segs.map((s) => `${ST[s].l}: ${by[s]}`).join(', ');
  return `<div class="ribbon${sm ? ' ribbon--sm' : ''}${intro ? ' is-intro' : ''}" role="img" aria-label="${esc(label ? label + ': ' : '')}${esc(aria)}">${segs.map((s, i) => `<span class="ribbon__seg${ST[s].ring ? ' ribbon__seg--ring' : ''}" style="--w:${by[s]};--c:var(${ST[s].c});--i:${i}" title="${esc(ST[s].l)}: ${by[s]}"></span>`).join('')}</div>`;
}
function legend(list, linkBase) {
  const by = countBy(list, (c) => c.status);
  return `<div class="legend">${ST_ORDER.filter((s) => by[s]).map((s) => `<a class="legend__i" href="${linkBase}${s}" style="text-decoration:none">${dot(ST[s].c, ST[s].ring)}${esc(ST[s].l)} <b>${by[s]}</b></a>`).join('')}</div>`;
}

/* ---------- today's tasks ---------- */
const doneMap = () => DB.meta.done || {};
const isDone = (t) => doneMap()[t.id]?.ver === t.ver;
const prune = (m) => Object.fromEntries(Object.entries(m).filter(([, v]) => { const n = daysFrom(v.date); return n !== null && n <= 30; }));
const cver = (c) => `${c.status}|${c.next || ''}|${c.next_date || ''}|${lastEv(c)?.id || ''}`;
const GROUPS = [['reply', 'Reply'], ['followup', 'Follow-ups'], ['check', 'Check'], ['bounce', 'Bounced emails'], ['ready', 'Ready to send']];
function nicheWarn(nid) {
  const n = NI[nid];
  if (n && n.exclusive && n.stage === 'parduota') {
    const alt = DB.niches.find((x) => x.id !== n.id && x.id.startsWith(n.id) && x.demo);
    return `Template "${esc(n.template)}" was sold to one client with exclusive rights${alt ? `, so show <strong>${esc(alt.template)}</strong> in the follow-up: ${esc(alt.demo.replace('https://', ''))}` : ''}.`;
  }
  return '';
}
function buildTasks(all) {
  const t = [];
  const COS = all ? DB.companies : DB.companies.filter(mine), KS = all ? DB.campaigns : DB.campaigns.filter(mine);
  for (const c of COS) {
    if ((c.status === 'atsake' || c.status === 'konsultacija') && (!c.next_date || daysFrom(c.next_date) >= 0)) {
      const le = lastEv(c);
      t.push({ id: 'co:' + c.id, ver: cver(c), group: 'reply', title: c.name, open: { co: c.id },
        meta: `${nicheName(c.niche)} · ${ST[c.status].l.toLowerCase()} · ${le ? rel(le.date) : ''}`,
        detail: c.next ? esc(c.next) : (c.status === 'atsake' ? 'Reply and offer a demo with their name on it.' : 'Add a next step with a date on the card.'), due: c.next_date || TODAY_ISO });
    }
  }
  for (const k of KS) {
    if (k.status === 'issiusta' && k.followup && !k.followup_sent && daysFrom(k.followup) >= 0) {
      const s = stats(recipients(k.id), k.id);
      t.push({ id: 'fu:' + k.id, ver: String(k.followup), group: 'followup', title: `${k.name}: follow-up`, open: { camp: k.id },
        meta: `sent ${fmtDay(k.date)} · ${s.n} ${W.gavejas(s.n)}`,
        detail: `Follow up only with those who haven't answered: <strong>${s.waiting}</strong> of ${s.n}${s.n - s.waiting ? ` (the rest replied, said no or bounced)` : ''}.`,
        note: nicheWarn(k.niche), due: k.followup });
    }
  }
  for (const mb of MAILBOXES) {
    if (mb.last_error && (all || OWN === 'visi' || String(mb.user_id) === String(OWN))) {
      t.push({ id: 'mb:' + mb.id, ver: String(mb.last_error), group: 'check', title: `Mailbox ${mb.address} can't connect`, open: { set: 1 },
        meta: `${uName(mb.user_id)} · checked ${esc(String(mb.last_sync || '').slice(0, 16))}`, detail: esc(mb.last_error) + '. Update the password in Settings.', due: TODAY_ISO });
    }
  }
  if (ME && MB_LOADED && !MAILBOXES.some((m) => m.user_id === ME.id) && (all || OWN === 'visi' || String(ME.id) === String(OWN))) {
    t.push({ id: 'mbnew:' + ME.id, ver: '1', group: 'check', title: 'Connect your mailbox', open: { set: 1 },
      meta: 'one time', detail: 'Then sent emails, replies and "no" answers show up here on their own.', due: null });
  }
  for (const c of COS) {
    if (!['atsake', 'konsultacija', 'nepristatyta'].includes(c.status) && c.next && c.next_date && daysFrom(c.next_date) >= 0) {
      t.push({ id: 'ck:' + c.id, ver: cver(c), group: 'check', title: c.name, open: { co: c.id }, meta: `${nicheName(c.niche)} · ${campName(c.campaigns.at(-1))}`, detail: esc(c.next), due: c.next_date });
    }
    if (c.status === 'nepristatyta') {
      const b = evOf(c.id).filter((e) => e.type === 'nepristatyta').at(-1);
      t.push({ id: 'bo:' + c.id, ver: cver(c), group: 'bounce', title: c.name, open: { co: c.id },
        meta: `${c.email} · ${campName(c.campaigns.at(-1))}`, detail: `${b ? esc(b.text) + '. ' : ''}Find another public email or call them.`, due: null });
    }
  }
  for (const k of KS) {
    if ((k.status === 'juodrastis' && NI[k.niche]?.demo) || (k.status === 'planuojama' && k.send_on && daysFrom(k.send_on) >= 0)) {
      const n = recipients(k.id).length;
      t.push({ id: 'rd:' + k.id, ver: `${k.status}|${k.send_on || ''}`, group: 'ready', title: k.name, open: { camp: k.id }, meta: `${n} ${W.imone(n)} · prepared ${fmtDay(k.date)}`, detail: esc(k.note || ''), due: k.send_on || null });
    }
  }
  return t;
}
function agenda() {
  const items = [];
  for (const k of DB.campaigns.filter(mine)) {
    if (k.status === 'issiusta' && k.followup && !k.followup_sent && daysFrom(k.followup) < 0) {
      const s = stats(recipients(k.id), k.id);
      items.push({ date: k.followup, html: `<a href="#/kampanijos/${esc(k.id)}">${esc(k.name)}</a>: follow-up<span class="tag">${s.waiting} waiting</span>` });
    }
    if (k.status === 'planuojama' && k.send_on && daysFrom(k.send_on) < 0) {
      const n = recipients(k.id).length;
      items.push({ date: k.send_on, html: `<a href="#/kampanijos/${esc(k.id)}">${esc(k.name)}</a>: send<span class="tag">${n} ${W.imoniu(n)}</span>` });
    }
  }
  for (const c of DB.companies.filter(mine)) if (c.next_date && daysFrom(c.next_date) < 0) items.push({ date: c.next_date, html: `<a href="#" data-co="${esc(c.id)}">${esc(c.name)}</a>: ${esc(c.next)}` });
  items.sort((a, b) => a.date.localeCompare(b.date));
  const g = [];
  for (const it of items) { const last = g.at(-1); if (last && last.date === it.date) last.items.push(it.html); else g.push({ date: it.date, items: [it.html] }); }
  return g.slice(0, 7);
}
function feed() {
  const groups = new Map();
  const out = [];
  for (const e of DB.events) {
    if (e.type === 'rastas' || (e.type === 'busena' && e.by === 'pastas')) continue;
    if (e.type === 'issiusta' || e.type === 'priminimas') {
      const k = `${e.type}|${e.campaign}|${e.date}`;
      if (!groups.has(k)) { const g = { kind: 'bulk', type: e.type, campaign: e.campaign, date: e.date, time: '', n: 0 }; groups.set(k, g); out.push(g); }
      groups.get(k).n++;
    } else out.push({ kind: 'one', ...e });
  }
  out.sort((a, b) => (b.date + (b.time || '')).localeCompare(a.date + (a.time || '')));
  return out.slice(0, 9);
}

/* ---------- routes ---------- */
const view = $('#view');
let introDone = false;
const NAV = [
  ['siandien', 'Today', '<rect x="3.5" y="4.5" width="13" height="12" rx="2.5"/><path d="M3.5 8.5h13M7 2.5v3M13 2.5v3"/><circle cx="10" cy="12.5" r="1.3" fill="currentColor" stroke="none"/>'],
  ['imones', 'Companies', '<path d="M4 17V4.5A1.5 1.5 0 0 1 5.5 3h6A1.5 1.5 0 0 1 13 4.5V17M13 8h2.5A1.5 1.5 0 0 1 17 9.5V17M2.5 17h15M7 6.5h3M7 9.5h3M7 12.5h3"/>'],
  ['kampanijos', 'Campaigns', '<rect x="2.5" y="4.5" width="15" height="11" rx="2"/><path d="m3 5.5 7 5.5 7-5.5"/>'],
  ['nisos', 'Niches', '<circle cx="10" cy="10" r="7"/><circle cx="10" cy="10" r="3.5"/><circle cx="10" cy="10" r=".9" fill="currentColor" stroke="none"/>'],
  ['laiskai', 'Mail', '<path d="M2.5 11.5h4l1.5 2h4l1.5-2h4"/><path d="M4.5 4.5h11l2 7v4a1 1 0 0 1-1 1h-13a1 1 0 0 1-1-1v-4z"/>'],
  ['nesiusti', 'Do not contact', '<circle cx="10" cy="10" r="7"/><path d="m5.2 14.8 9.6-9.6"/>'],
  ['nustatymai', 'Settings', '<circle cx="10" cy="10" r="2.6"/><path d="M10 2.5v2M10 15.5v2M2.5 10h2M15.5 10h2M4.7 4.7l1.4 1.4M13.9 13.9l1.4 1.4M4.7 15.3l1.4-1.4M13.9 6.1l1.4-1.4"/>'],
];
const TAB_HIDE = new Set(['nisos', 'nustatymai']);
function navCounts() {
  const open = buildTasks().filter((t) => !isDone(t)).length;
  const myN = ME ? DB.companies.filter((c) => String(c.owner || '') === String(ME.id)).length : 0;
  return { siandien: open, laiskai: MSG_NEW || '', imones: OWN === 'visi' ? DB.companies.length : DB.companies.filter(mine).length, nustatymai: '', kampanijos: DB.campaigns.filter((k) => k.status !== 'baigta').length, nisos: DB.niches.length, nesiusti: DB.blocklist.length };
}
function renderNav(route) {
  const n = navCounts();
  const html = (sm) => NAV.filter(([id]) => !sm || !TAB_HIDE.has(id)).map(([id, label, ic]) => `<a href="#/${id}"${route === id ? ' aria-current="page"' : ''}><svg viewBox="0 0 20 20" aria-hidden="true">${ic}</svg><span class="nav__label">${label}</span>${id === 'siandien' || id === 'laiskai' ? (n[id] ? `<span class="nav__n nav__n--hot" aria-label="${n[id]} ${id === 'laiskai' ? 'new' : W.darbas(n[id])}">${n[id]}</span>` : '') : (sm || n[id] === '' ? '' : `<span class="nav__n">${n[id]}</span>`)}</a>`).join('');
  $('#nav').innerHTML = html(false);
  $('#tabbar').innerHTML = html(true);
  const sd = daysFrom(DB.meta.gmail_synced);
  const synced = DB.meta.gmail_synced, sTime = String(synced || '').slice(11, 16);
  const sLabel = SYNCING ? 'Checking mail…' : (synced ? (daysFrom(synced) === 0 ? `Mail checked at ${sTime}` : `Mail checked ${rel(synced)}`) : 'Mail not checked yet');
  $('#sync').innerHTML = `<span class="sync__dot${SYNCING ? ' sync__dot--run' : sd >= 1 || sd === null ? ' sync__dot--old' : ''}" aria-hidden="true"></span><span class="sync__t">${sLabel}</span><span class="sync__m">${SYNCING ? 'new emails will appear on their own' : 'every 5 min · check now'}</span>`;
  $('.proto').innerHTML = !LIVE ? '<span class="proto__dot" aria-hidden="true"></span>Connecting…'
    : OFFLINE ? '<span class="proto__dot proto__dot--bad" aria-hidden="true"></span>Offline, changes are not saved'
    : '<span class="proto__dot proto__dot--ok" aria-hidden="true"></span>Saved automatically';
  $('#sync').setAttribute('aria-label', `${sLabel}. Check mail now`);
  $('#me').innerHTML = ME ? `<a class="me__a" href="#/nustatymai" title="Settings"><i class="who__d" style="--uc:${esc(ME.color)}" aria-hidden="true"></i><span class="me__n">${esc(ME.name)}</span><span class="me__r">${ME.role === 'admin' ? 'admin' : 'member'}</span></a>` : '';
  $('#me-m').innerHTML = ME ? `<span style="--uc:${esc(ME.color)}">${esc((ME.name || '?').slice(0, 1))}</span>` : '';
}
function parseHash() {
  const h = location.hash.replace(/^#\/?/, '');
  const [path, query] = h.split('?');
  const parts = path.split('/').filter(Boolean);
  return { route: parts[0] || 'siandien', arg: parts[1] ? decodeURIComponent(parts[1]) : null, q: new URLSearchParams(query || '') };
}
function render() {
  const { route, arg, q } = parseHash();
  const r = NAV.some((n) => n[0] === route) ? route : 'siandien';
  curRoute = r + (arg || '');
  renderNav(r);
  if (r === 'siandien') renderToday();
  else if (r === 'imones') renderCompanies(q);
  else if (r === 'kampanijos') arg ? renderCampaign(arg) : renderCampaigns();
  else if (r === 'nisos') renderNiches();
  else if (r === 'nesiusti') renderBlock(q);
  else if (r === 'laiskai') renderMail(q);
  else if (r === 'nustatymai') renderSettings();
  document.title = `${NAV.find((n) => n[0] === r)[1]} · Webio Outreach`;
}
let lastRoute = null, curRoute = null;
function go(html) {
  const enter = curRoute !== lastRoute; lastRoute = curRoute;
  view.innerHTML = `<div class="view__in${enter ? ' is-enter' : ''}">${html}</div>`;
}
window.addEventListener('hashchange', () => {
  const prev = lastRoute; render();
  if (prev !== lastRoute) { view.focus({ preventScroll: true }); window.scrollTo(0, 0); }
  if (drawer.open) closeLayer(drawer);
});

/* ---------- TODAY ---------- */
function renderToday() {
  const tasks = buildTasks();
  const open = tasks.filter((t) => !isDone(t));
  const openIds = new Set(open.map((t) => t.id));
  const doneToday = Object.entries(doneMap()).filter(([id, d]) => d.date === TODAY_ISO && !openIds.has(id));
  const late = open.filter((t) => t.due && daysFrom(t.due) > 0).length;
  const sent = DB.companies.filter((c) => mine(c) && contacted(c));
  const S = stats(sent);
  const sd = daysFrom(DB.meta.gmail_synced);
  const lede = [];
  if (open.length) lede.push(late ? `<strong>${late}</strong> ${late === 1 ? 'is' : 'are'} late.` : 'Nothing is late.');
  if (sd >= 1) lede.push(`Mail was last checked on ${fmtDay(DB.meta.gmail_synced)}, so new replies may be missing.`);
  const camps = DB.campaigns.filter(mine).filter((k) => k.status !== 'juodrastis' && k.status !== 'planuojama').length;
  const ag = agenda();
  const fd = feed();
  go(`
  <header class="page-head"><div class="page-head__txt">
    <p class="eyebrow">${WD[TODAY.getDay()]} · ${fmtDay(TODAY_ISO)} · week${NB}${isoWeek(TODAY)}</p>
    <h1 class="display">${open.length ? `Today: <em>${open.length}${NB}${W.darbas(open.length)}</em>` : 'Today is <em>quiet</em>'}</h1>
    <p class="lede">${open.length ? lede.join(' ') : 'All done. ' + lede.join(' ')}</p>
  </div>${ownSwitch()}</header>
  ${teamSection()}
  <section class="stats" aria-label="Numbers">
    <div class="stat"><div class="stat__n">${S.n}</div><div class="stat__l">${S.n === 1 ? 'company got an email' : 'companies got an email'}</div></div>
    <div class="stat"><div class="stat__n">${S.waiting}</div><div class="stat__l">waiting for a reply</div></div>
    <div class="stat"><div class="stat__n">${S.replied}<small>${pct(S.rate)}</small></div><div class="stat__l">replied</div></div>
    <div class="stat"><div class="stat__n">${S.interested}</div><div class="stat__l">interested</div></div>
    <div class="stat"><div class="stat__n">${S.deals ? eur(S.deals) : '0'}</div><div class="stat__l">${S.clients ? `agreed · ${S.clients} ${pl(S.clients, 'client', 'clients')}` : 'agreed, not paid yet'}</div></div>
  </section>

  <section class="overview" aria-labelledby="ov-h">
    <div class="sec-h"><h2 id="ov-h">Where every contact stands</h2><span class="sec-h__aside">${S.n} ${W.imone(S.n)} · ${camps} ${W.kampanija(camps)}</span></div>
    ${ribbon(sent, { intro: !introDone, label: 'Contact statuses' })}
    ${legend(sent, '#/imones?b=')}
  </section>

  <div class="today">
    <section aria-labelledby="q-h">
      <div class="sec-h"><h2 id="q-h">${OWN === 'visi' || String(OWN) === String(ME?.id) ? 'Needs you' : `Tasks for ${esc(uName(Number(OWN)))}`}</h2><span class="n">${open.length}</span></div>
      ${GROUPS.map(([g, label]) => {
        const items = open.filter((t) => t.group === g).sort((a, b) => (a.due || '9').localeCompare(b.due || '9'));
        if (!items.length && g !== 'reply') return '';
        return `<div class="group"><div class="group__h"><h3>${label}</h3><span class="n">${items.length}</span></div>
          ${items.length ? items.map(taskRow).join('') : `<p class="empty">No new replies. When someone answers, they'll show up here.</p>`}</div>`;
      }).join('')}
      ${doneToday.length ? `<div class="group"><div class="group__h"><h3>Done today</h3><span class="n">${doneToday.length}</span></div>${doneToday.map(([id, d]) => doneRow(id, d)).join('')}</div>` : ''}
    </section>

    <div class="side">
      <section aria-labelledby="ag-h">
        <div class="sec-h"><h2 id="ag-h">Coming up</h2></div>
        ${ag.length ? `<div class="agenda">${ag.map((g) => `<div class="ag${daysFrom(g.date) === 0 ? ' ag--today' : ''}"><div class="ag__d">${esc(agendaLabel(g.date))}</div>${g.items.map((h) => `<div class="ag__i">${h}</div>`).join('')}</div>`).join('')}</div>` : '<p class="empty">Nothing scheduled.</p>'}
      </section>
      <section aria-labelledby="fd-h">
        <div class="sec-h"><h2 id="fd-h">Latest activity</h2></div>
        <ul class="feed">${fd.map(feedRow).join('')}</ul>
      </section>
    </div>
  </div>`);
  introDone = true;
}
function taskRow(t) {
  const d = t.due ? due(t.due) : null;
  const titleBtn = t.open ? `<button type="button" data-open='${esc(JSON.stringify(t.open))}'>${esc(t.title)}</button>` : esc(t.title);
  const act = t.help ? `<button class="btn btn--sm" type="button" data-help>How?</button>`
    : t.open?.camp ? `<a class="btn btn--sm" href="#/kampanijos/${esc(t.open.camp)}">${t.group === 'followup' ? 'Recipients' : 'View'}</a>`
    : `<button class="btn btn--sm" type="button" data-open='${esc(JSON.stringify(t.open))}'>Open</button>`;
  return `<article class="task">
    <button class="check" type="button" aria-pressed="false" data-done="${esc(t.id)}" aria-label="Mark as done: ${esc(t.title)}"><svg viewBox="0 0 12 12"><path d="m2.5 6.2 2.3 2.3 4.7-5"/></svg></button>
    <div><h4 class="task__t">${titleBtn}</h4><p class="task__m">${esc(t.meta)}</p>${t.detail ? `<p class="task__d">${t.detail}</p>` : ''}${t.note ? `<p class="task__note">${t.note}</p>` : ''}</div>
    <div class="task__side">${d ? `<span class="chip ${d.cls}">${d.label}</span>` : ''}<div class="task__acts">${act}</div></div>
  </article>`;
}
function doneRow(id, d) {
  return `<article class="task is-done">
    <button class="check" type="button" aria-pressed="true" data-undone="${esc(id)}" aria-label="Back to tasks: ${esc(d.title)}"><svg viewBox="0 0 12 12"><path d="m2.5 6.2 2.3 2.3 4.7-5"/></svg></button>
    <div><h4 class="task__t">${esc(d.title)}</h4><p class="task__m">done${d.time ? ' ' + esc(d.time) : ''}</p></div><div class="task__side"></div>
  </article>`;
}
function feedRow(f) {
  if (f.kind === 'bulk') {
    return `<li>${dot(EV[f.type].c)}<div><p class="feed__t"><a class="link" href="#/kampanijos/${esc(f.campaign)}">${esc(campName(f.campaign))}</a>: ${f.type === 'priminimas' ? 'follow-up sent to' : 'sent to'} ${f.n} ${W.imoniu(f.n)}</p><p class="feed__m">${fmtDay(f.date)} · ${rel(f.date)}</p></div></li>`;
  }
  const c = CO[f.company]; const e = EV[f.type] || { l: f.type, c: '--ink-2' };
  return `<li>${dot(e.c, e.ring)}<div><p class="feed__t"><button type="button" data-co="${esc(f.company)}">${esc(c?.name || f.company)}</button>: ${esc(e.l.toLowerCase())}</p><p class="feed__m">${fmtDay(f.date)}${f.time ? ' ' + esc(f.time) : ''} · ${rel(f.date)}</p>${f.text ? `<p class="feed__q">${esc(f.text)}</p>` : ''}</div></li>`;
}

/* ---------- COMPANIES ---------- */
const CS = { q: '', b: 'visos', n: '', k: '', sort: 'veikla', limit: 60 };
function renderCompanies(q) {
  CS.b = q.get('b') || 'visos'; CS.n = q.get('n') || ''; CS.k = q.get('k') || ''; CS.q = q.get('q') || '';
  const nOpts = DB.niches.map((n) => `<option value="${esc(n.id)}">${esc(n.name)}</option>`).join('');
  const kOpts = DB.campaigns.map((k) => `<option value="${esc(k.id)}">${esc(k.name)}</option>`).join('');
  go(`
  <header class="page-head"><div class="page-head__txt">
    <p class="eyebrow">All contacts in one place</p>
    <h1 class="h1">Companies</h1>
    <p class="lede">Each company with its status, campaigns and full history. Click a row to open its card.</p>
  </div>${ownSwitch()}<button class="btn" type="button" data-csv title="Download the companies shown, for Excel"><svg viewBox="0 0 16 16" aria-hidden="true"><path d="M8 2.5v8M4.5 7 8 10.5 11.5 7M3 13.5h10"/></svg>Export CSV</button></header>
  <div class="toolbar">
    <input class="field field--grow" id="co-q" type="search" placeholder="Filter by name, domain or city" value="${esc(CS.q)}" aria-label="Filter companies">
    <select class="field" id="co-n" aria-label="Niche"><option value="">All niches</option>${nOpts}</select>
    <select class="field" id="co-k" aria-label="Campaign"><option value="">All campaigns</option>${kOpts}</select>
    <select class="field" id="co-s" aria-label="Sort"><option value="veikla">Latest activity</option><option value="pav">By name</option><option value="balas">By score</option></select>
  </div>
  <div class="tabs" id="co-tabs" role="group" aria-label="Status"></div>
  <div id="co-table"></div>`);
  $('#co-n').value = CS.n; $('#co-k').value = CS.k; $('#co-s').value = CS.sort;
  $('#co-q').addEventListener('input', (e) => { CS.q = e.target.value; CS.limit = 60; drawCompanies(); });
  $('#co-n').addEventListener('change', (e) => { CS.n = e.target.value; CS.limit = 60; drawCompanies(); });
  $('#co-k').addEventListener('change', (e) => { CS.k = e.target.value; CS.limit = 60; drawCompanies(); });
  $('#co-s').addEventListener('change', (e) => { CS.sort = e.target.value; drawCompanies(); });
  drawCompanies();
}
function filterCompanies(skipStatus) {
  const q = fold(CS.q).trim();
  return DB.companies.filter((c) => mine(c) &&
    (!CS.n || c.niche === CS.n) && (!CS.k || c.campaigns.includes(CS.k)) &&
    (skipStatus || CS.b === 'visos' || c.status === CS.b) &&
    (!q || fold([c.name, c.domain, c.email, c.city, c.contact].join(' ')).includes(q)));
}
function drawCompanies() {
  const base = filterCompanies(true);
  const by = countBy(base, (c) => c.status);
  $('#co-tabs').innerHTML = TABS.filter(([id]) => id === 'visos' || by[id] || id === 'atsake' || id === 'klientas' || id === CS.b).map(([id, l]) => { const n = id === 'visos' ? base.length : (by[id] || 0); return `<button class="tab" type="button" data-b="${id}" aria-pressed="${CS.b === id}"${n ? '' : ' data-zero'}>${id !== 'visos' ? dot(ST[id].c, ST[id].ring) : ''}${l}<span class="tab__n">${n}</span></button>`; }).join('');
  const tb = $('#co-tabs'); const ovf = () => tb.classList.toggle('is-overflow', tb.scrollWidth - tb.scrollLeft - tb.clientWidth > 4); ovf(); tb.onscroll = ovf;
  const list = filterCompanies(false);
  sortCompanies(list);
  $('#co-table').innerHTML = companyTable(list.slice(0, CS.limit), `Showing ${Math.min(list.length, CS.limit)} of ${list.length}`)
    + (list.length > CS.limit ? `<p style="text-align:center;margin-top:4px"><button class="btn" type="button" data-more>Show ${Math.min(60, list.length - CS.limit)} more</button></p>` : '');
  const h = `#/imones${CS.b !== 'visos' || CS.n || CS.k || CS.q ? '?' + new URLSearchParams(Object.entries({ b: CS.b !== 'visos' ? CS.b : '', n: CS.n, k: CS.k, q: CS.q }).filter(([, v]) => v)).toString() : ''}`;
  if (location.hash !== h) history.replaceState(null, '', h);
}
function sortCompanies(list) {
  const key = new Map(list.map((c) => { const e = lastEv(c); return [c.id, e ? e.date + (e.time || '') : '']; }));
  if (CS.sort === 'pav') list.sort((a, b) => a.name.localeCompare(b.name));
  else if (CS.sort === 'balas') list.sort((a, b) => (b.score || 0) - (a.score || 0) || key.get(b.id).localeCompare(key.get(a.id)));
  else list.sort((a, b) => key.get(b.id).localeCompare(key.get(a.id)) || a.name.localeCompare(b.name));
}
function companyTable(list, foot, ctx) {
  if (!list.length) return `<div class="table-wrap"><div class="noresults"><strong>Nothing found</strong>Try another filter or clear the search.</div></div>`;
  return `<div class="table-wrap"><table class="t">
    <thead><tr><th scope="col">Company</th>${ctx ? '<th scope="col" class="hide-sm">Email</th>' : '<th scope="col" class="hide-sm">Niche</th>'}<th scope="col" class="hide-md hide-sm">City</th>${ctx ? '' : '<th scope="col" class="hide-sm">Campaign</th>'}<th scope="col" class="hide-sm">Last activity</th><th scope="col">Status</th></tr></thead>
    <tbody>${list.map((c) => {
      const e = lastEv(c); const k = c.campaigns.filter(Boolean);
      const kTxt = k.length ? esc(campName(k.at(-1))) + (k.length > 1 ? ` <span class="tag">+${k.length - 1}</span>` : '') : '<span class="muted">—</span>';
      return `<tr data-co="${esc(c.id)}">
        <td class="co"><button class="co__n" type="button" data-co="${esc(c.id)}">${multi() && OWN === 'visi' && c.owner ? `<i class="who__d" style="--uc:${esc(uColor(c.owner))}" title="${esc(uName(c.owner))}"></i>` : ''}${esc(c.name)}</button><span class="co__d">${esc(c.domain || c.email || c.contact || '—')}</span></td>
        ${ctx ? `<td class="hide-sm num">${esc(c.email || '—')}</td>` : `<td class="hide-sm nw">${esc(nicheShort(c.niche))}</td>`}
        <td class="hide-md hide-sm ell" title="${esc(c.city)}">${esc(c.city || '—')}</td>
        ${ctx ? '' : `<td class="hide-sm nw">${kTxt}</td>`}
        <td class="hide-sm last">${e ? `${esc(EV[e.type]?.l || e.type)}<span class="rel">${fmtNum(e.date)} · ${rel(e.date)}</span>` : '—'}</td>
        <td class="c-st">${stBadge(c.status)}</td>
        <td class="c-meta only-sm">${esc(nicheShort(c.niche))}${k.length ? ' · ' + esc(campName(k.at(-1))) : ''}${e ? ' · ' + rel(e.date) : ''}</td>
      </tr>`;
    }).join('')}</tbody></table></div><p class="table-foot"><span>${esc(foot)}</span><span>Click a row to open the card</span></p>`;
}

/* ---------- CAMPAIGNS ---------- */
function campNext(k) {
  if (k.status === 'baigta') return { chip: '', label: 'Finished' };
  if (k.status === 'juodrastis') return { chip: '<span class="chip">Draft</span>', label: 'needs review' };
  if (k.status === 'planuojama') { const d = due(k.send_on); return { chip: d ? `<span class="chip ${d.cls}">${d.label}</span>` : '', label: 'send' }; }
  if (k.followup && !k.followup_sent) { const d = due(k.followup); return { chip: `<span class="chip ${d.cls}">${d.label}</span>`, label: 'follow-up' }; }
  if (k.followup_sent) return { chip: '<span class="chip">Followed up</span>', label: fmtDay(k.followup_sent) };
  return { chip: '', label: '' };
}
function campRow(k) {
  const rec = recipients(k.id); const s = stats(rec, k.id); const nx = campNext(k);
  const nums = k.status === 'issiusta' || k.status === 'baigta'
    ? `<b>${s.n}</b> ${W.gavejas(s.n)} · <b>${s.replied}</b> replied · <b>${s.interested}</b> interested${s.bounced ? ` · <b>${s.bounced}</b> bounced` : ''}`
    : `<b>${s.n}</b> ${W.imone(s.n)} prepared`;
  return `<a class="crow" href="#/kampanijos/${esc(k.id)}">
    <div class="crow__date">${fmtDay(k.date)}</div>
    <div><div class="crow__name">${esc(k.name)}</div><div class="crow__sub">${k.subject ? esc(k.subject) : esc(nicheName(k.niche))}</div><div class="crow__nums">${nums}</div></div>
    <div class="crow__rib">${ribbon(rec, { sm: true, label: k.name })}</div>
    <div class="crow__next">${multi() ? who(k.owner) : ''}${nx.chip}<span class="tag">${esc(nx.label)}</span></div>
  </a>`;
}
function renderCampaigns() {
  const CAMPS = DB.campaigns.filter(mine);
  const act = CAMPS.filter((k) => k.status === 'issiusta').sort((a, b) => (a.followup || '9').localeCompare(b.followup || '9'));
  const prep = CAMPS.filter((k) => k.status === 'juodrastis' || k.status === 'planuojama');
  const fin = CAMPS.filter((k) => k.status === 'baigta');
  const sentAll = CAMPS.filter((k) => k.status === 'issiusta' || k.status === 'baigta').reduce((s, k) => s + recipients(k.id).length, 0);
  go(`
  <header class="page-head"><div class="page-head__txt">
    <p class="eyebrow">Emails and follow-ups</p>
    <h1 class="h1">Campaigns</h1>
    <p class="lede">Sent: ${act.length + fin.length} ${W.kampanija(act.length + fin.length)}, ${sentAll} ${W.laiskas(sentAll)}. Follow-up after 7 days, only to those who haven't answered.</p>
  </div>${ownSwitch()}</header>
  ${[['Running', act], ['Prepared and planned', prep], ['Finished', fin]].filter(([, l]) => l.length).map(([h, l]) => `
  <section class="cgroup"><div class="sec-h"><h2>${h}</h2><span class="n">${l.length}</span></div><div class="clist">${l.map(campRow).join('')}</div></section>`).join('')}`);
}
function renderCampaign(id) {
  const k = CA[id];
  if (!k) { go(`<a class="back" href="#/kampanijos">← Campaigns</a><div class="noresults"><strong>Campaign not found</strong></div>`); return; }
  const rec = recipients(k.id); const s = stats(rec, k.id);
  const warn = k.status === 'issiusta' && !k.followup_sent ? nicheWarn(k.niche) : '';
  const stp = (l, d, st) => `<div class="step ${st}"><div class="step__l">${l}</div><div class="step__d">${d ? fmtDay(d) : '—'}</div></div>`;
  const state = (d, isDone) => isDone ? 'is-done' : (d && daysFrom(d) > 0 ? 'is-late' : (d && daysFrom(d) === 0 ? 'is-now' : ''));
  let steps = '';
  if (k.status === 'issiusta') {
    const checked = k.check && String(DB.meta.gmail_synced || '').slice(0, 10) >= k.check;
    const end = k.followup ? isoOf(new Date(toDate(k.followup).getTime() + 7 * 864e5)) : null;
    steps = `<div class="steps">${stp('Sent', k.date, 'is-done')}${stp('Reply check', k.check, state(k.check, checked))}${stp('Follow-up', k.followup_sent || k.followup, state(k.followup, !!k.followup_sent))}${stp('End', end, '')}</div>`;
  }
  const action = k.status === 'issiusta' && k.followup && !k.followup_sent ? `<button class="btn btn--primary" type="button" data-fu="${esc(k.id)}">Mark follow-up as sent</button>` : '';
  go(`
  <a class="back" href="#/kampanijos">← Campaigns</a>
  <header class="page-head" style="margin-top:18px"><div class="page-head__txt">
    <p class="eyebrow">${esc(nicheName(k.niche))} · ${fmtDay(k.date)}</p>
    <h1 class="h1">${esc(k.name)}</h1>
    ${k.subject ? `<p class="lede">Subject: ${esc(k.subject)}</p>` : ''}
  </div>${action}</header>
  ${warn ? `<p class="notice"><span>${warn}</span></p>` : ''}
  <dl class="meta-grid">
    <div><dt>Sender</dt><dd>${esc(k.sender || '—')}${multi() && k.owner ? `<br>${who(k.owner)}` : ''}</dd></div>
    <div><dt>Demo</dt><dd>${k.demo ? `<a class="link ext" href="${esc(k.demo)}" target="_blank" rel="noopener">${esc(k.demo.replace('https://', ''))}</a>` : '—'}</dd></div>
    <div><dt>Price in email</dt><dd>${k.price ? eur(k.price) : '<span class="muted">not set</span>'}</dd></div>
    <div><dt>${k.status === 'planuojama' ? 'Send on' : 'Status'}</dt><dd>${k.status === 'planuojama' ? fmtDay(k.send_on) : esc({ issiusta: 'Sent', baigta: 'Finished', juodrastis: 'Draft' }[k.status] || k.status)}</dd></div>
  </dl>
  ${k.note ? `<p class="lede" style="margin:-8px 0 28px">${esc(k.note)}</p>` : ''}
  ${steps}
  ${k.status === 'issiusta' || k.status === 'baigta' ? `
  <section class="stats" aria-label="Campaign numbers">
    <div class="stat"><div class="stat__n">${s.n}</div><div class="stat__l">${W.gavejas(s.n)}</div></div>
    <div class="stat"><div class="stat__n">${s.delivered}</div><div class="stat__l">delivered</div></div>
    <div class="stat"><div class="stat__n">${s.replied}<small>${pct(s.rate)}</small></div><div class="stat__l">replied</div></div>
    <div class="stat"><div class="stat__n">${s.interested}</div><div class="stat__l">interested</div></div>
    <div class="stat"><div class="stat__n">${s.waiting}</div><div class="stat__l">waiting for a reply</div></div>
  </section>` : ''}
  <section class="overview">${ribbon(rec, { label: k.name })}${legend(rec, `#/imones?k=${encodeURIComponent(k.id)}&b=`)}</section>
  <div class="sec-h"><h2>${k.status === 'issiusta' || k.status === 'baigta' ? 'Recipients' : 'Companies'}</h2><span class="n">${rec.length}</span></div>
  ${companyTable(rec.sort((a, b) => ST_ORDER.indexOf(a.status) - ST_ORDER.indexOf(b.status) || a.name.localeCompare(b.name)), `${rec.length} ${W.imone(rec.length)}`, k.id)}`);
}

/* ---------- NICHES ---------- */
function renderNiches() {
  const rows = DB.niches.map((n) => { const list = DB.companies.filter((c) => c.niche === n.id && contacted(c)); return { n, list, s: stats(list) }; });
  const best = rows.filter((r) => r.s.interested).sort((a, b) => b.s.interested - a.s.interested || b.s.rate - a.s.rate)[0];
  const waiting = rows.filter((r) => r.s.n && !r.s.interested).sort((a, b) => b.s.n - a.s.n)[0];
  const lede = [];
  if (best) lede.push(`Most interest so far: <strong>${esc(best.n.name.toLowerCase())}</strong>, ${best.s.interested} interested out of ${best.s.n} emailed.`);
  if (waiting) lede.push(`Most emails without a reply: <strong>${esc(waiting.n.name.toLowerCase())}</strong> (${waiting.s.n}).`);
  const order = (r) => STAGES.findIndex(([s]) => s === r.n.stage);
  rows.sort((a, b) => order(b) - order(a) || b.s.n - a.s.n);
  go(`
  <header class="page-head"><div class="page-head__txt">
    <p class="eyebrow">Which niche sells most easily</p>
    <h1 class="h1">Niches</h1>
    <p class="lede">${lede.join(' ')}</p>
  </div><button class="btn" type="button" data-new-niche><svg viewBox="0 0 16 16" aria-hidden="true"><path d="M8 3v10M3 8h10"/></svg>New niche</button></header>
  <div class="niches">${rows.map(({ n, list, s }) => {
    const si = STAGES.findIndex(([st]) => st === n.stage);
    return `<article class="niche">
      <div>
        <h2 class="niche__name">${esc(n.name)}</h2>
        <p class="niche__tpl">${n.template ? `<span>Template "${esc(n.template)}"</span>` : '<span>No template yet</span>'}${n.demo ? `<a class="link ext" href="${esc(n.demo)}" target="_blank" rel="noopener">${esc(n.demo.replace('https://', ''))}</a>` : ''}${n.price ? `<span class="tag">${eur(n.price)}</span>` : ''}</p>
        ${n.note ? `<p class="niche__note">${esc(n.note)}</p>` : ''}
        ${n.season ? `<p class="niche__season"><span class="chip">${esc(n.season)}</span></p>` : ''}
      </div>
      <div>
        <ol class="stage" aria-label="Stage: ${esc(STAGES[si]?.[1] || '')}">${STAGES.map(([st, l], i) => `<li class="stage__s${i < si ? ' is-done' : ''}${i === si ? ' is-now' : ''}">${l}</li>`).join('')}</ol>
        ${s.n ? `<div class="kpis">
          <div><div class="kpi__n">${s.n}</div><div class="kpi__l">emailed</div></div>
          <div><div class="kpi__n">${s.waiting}</div><div class="kpi__l">waiting</div></div>
          <div><div class="kpi__n">${s.replied}<small>${pct(s.rate)}</small></div><div class="kpi__l">replied</div></div>
          <div><div class="kpi__n">${s.interested}</div><div class="kpi__l">interested</div></div>
          <div><div class="kpi__n">${s.deals ? eur(s.deals) : s.clients}</div><div class="kpi__l">${s.deals ? 'agreed' : 'clients'}</div></div>
        </div>${ribbon(list, { sm: true, label: n.name })}` : `<p class="muted" style="font-size:14px">${DB.companies.some((c) => c.niche === n.id) ? `${DB.companies.filter((c) => c.niche === n.id).length} ${W.imone(DB.companies.filter((c) => c.niche === n.id).length)} collected, no emails sent yet.` : 'No campaigns yet.'}</p>`}
      </div>
    </article>`;
  }).join('')}</div>`);
}

/* ---------- DO NOT CONTACT ---------- */
function normTarget(v) {
  const s = String(v || '').trim().toLowerCase();
  const email = s.includes('@') ? s.replace(/^mailto:/, '') : '';
  const dom = (email ? email.split('@')[1] : s.replace(/^https?:\/\//, '').split('/')[0]).replace(/^www\./, '');
  return { s, email, dom };
}
function check(v) {
  const { s, email, dom } = normTarget(v);
  if (s.length < 3) return null;
  const bl = DB.blocklist.filter((b) => b.domain === dom || (dom && dom.endsWith('.' + b.domain)));
  const free = /^(gmail|yahoo|hotmail|outlook|live|icloud|inbox|one|takas|splius)\.(com|lt)$/.test(dom);
  const seen = DB.companies.filter((c) => (email && (c.email || '').toLowerCase() === email) || (!free && dom && dom.includes('.') && c.domain === dom));
  const byName = !seen.length && !dom.includes('.') ? DB.companies.filter((c) => fold(c.name).includes(fold(s))).slice(0, 5) : [];
  if (bl.length || seen.some((c) => c.status === 'nesiusti')) {
    const why = bl[0] ? `${esc(bl[0].name)} – ${esc(bl[0].reason)}` : esc(seen.find((c) => c.status === 'nesiusti').name);
    return { cls: 'stop', ic: '×', html: `<strong>Do not contact.</strong> ${why}` };
  }
  if (seen.length || byName.length) {
    const list = seen.length ? seen : byName;
    return { cls: 'seen', ic: '!', html: `<strong>${seen.length ? 'Already on the list' : 'Similar names'}.</strong> Check it isn't the same company.<ul>${list.map((c) => `<li><button class="link" style="all:unset;cursor:pointer;text-decoration:underline;text-underline-offset:3px" data-co="${esc(c.id)}">${esc(c.name)}</button> – ${esc(ST[c.status]?.l || c.status)}${multi() && c.owner ? ' · ' + esc(uName(c.owner)) : ''}${c.campaigns.length ? ' · ' + c.campaigns.map((k) => esc(campName(k))).join(', ') : ''}</li>`).join('')}</ul>` };
  }
  return { cls: 'ok', ic: '✓', html: `<strong>OK to contact.</strong> ${esc(dom || s)} is not on the do-not-contact list or among your ${DB.companies.length} companies.` };
}
let chkVal = '';
function renderBlock(q) {
  go(`
  <header class="page-head"><div class="page-head__txt">
    <p class="eyebrow">Never contact again</p>
    <h1 class="h1">Do not contact</h1>
    <p class="lede">Companies that said no, and ones you ruled out yourself. Check here before adding a new company.</p>
  </div></header>
  <section class="checker">
    <label for="chk">Check before sending</label>
    <p class="muted">Enter an email, domain or name to see whether you've already written to them or they said no.</p>
    <input class="field" id="chk" type="search" autocomplete="off" placeholder="e.g. info@company.com or company.com" value="${esc(q.get('q') || chkVal)}">
    <div id="verdict" aria-live="polite"></div>
  </section>
  <div class="sec-h"><h2>List</h2><span class="n">${DB.blocklist.length}</span><button class="btn btn--sm" style="margin-left:auto" type="button" data-add-block>Add</button></div>
  <form class="addrow" id="addblock" hidden>
    <input class="field" name="domain" required placeholder="domain.com" aria-label="Domain">
    <input class="field" name="name" placeholder="Company" aria-label="Company">
    <input class="field" name="reason" placeholder="Reason, e.g. said no" aria-label="Reason">
    <button class="btn btn--primary" type="submit">Add</button>
  </form>
  <div class="table-wrap" style="margin-top:14px"><table class="t"><thead><tr><th scope="col">Domain</th><th scope="col">Company</th><th scope="col" class="hide-sm">Reason</th><th scope="col" class="hide-sm">Date</th></tr></thead>
  <tbody>${DB.blocklist.slice().reverse().map((b) => `<tr style="cursor:default"><td class="num">${esc(b.domain)}</td><td>${esc(b.name)}</td><td class="hide-sm wrap">${esc(b.reason)}</td><td class="hide-sm num">${fmtNum(b.date)}</td></tr>`).join('')}</tbody></table></div>`);
  const upd = () => { const r = check($('#chk').value); $('#verdict').innerHTML = r ? `<div class="verdict verdict--${r.cls}"><span class="verdict__ic" aria-hidden="true">${r.ic}</span><div>${r.html}</div></div>` : ''; };
  $('#chk').addEventListener('input', (e) => { chkVal = e.target.value; upd(); }); upd();
  $('#addblock').addEventListener('submit', (e) => {
    e.preventDefault(); const f = new FormData(e.target);
    const { dom } = normTarget(f.get('domain'));
    if (!dom) return;
    commit([{ op: 'upsert', coll: 'blocklist', value: { domain: dom, name: String(f.get('name') || ''), reason: String(f.get('reason') || 'manual'), date: TODAY_ISO } }],
      `${dom} added to do-not-contact`, [{ op: 'remove', coll: 'blocklist', id: dom }]);
  });
}

/* ---------- COMPANY CARD ---------- */
const drawer = $('#drawer'), modal = $('#modal');
let drawerCo = null;
function openCompany(id) {
  const c = CO[id]; if (!c) return;
  drawerCo = id; drawCompany(c);
  if (!drawer.open) drawer.showModal();
  $('.dw__body', drawer).scrollTop = 0;
}
function drawCompany(c, keep) {
  const sc = keep ? ($('.dw__body', drawer)?.scrollTop || 0) : 0;
  const evs = evOf(c.id).slice().sort((a, b) => (b.date + (b.time || '') + b.id).localeCompare(a.date + (a.time || '') + a.id));
  const opts = ['issiusta', 'atsake', 'konsultacija', 'klientas', 'nesidomi', 'nesiusti'];
  if (!opts.includes(c.status)) opts.unshift(c.status);
  const d = c.next_date ? due(c.next_date) : null;
  drawer.innerHTML = `<div class="dw">
    <header class="dw__head">
      <p class="eyebrow">${esc(nicheName(c.niche))}${c.city ? ' · ' + esc(c.city) : ''}</p>
      <h2 class="dw__title" id="drawer-title" tabindex="-1" autofocus>${esc(c.name)}</h2>
      <p class="dw__links">${c.website ? `<a class="link ext" href="${esc(c.website)}" target="_blank" rel="noopener">${esc(c.domain || c.website)}</a>` : ''}${stBadge(c.status)}</p>
      <button class="dw__close" type="button" data-close aria-label="Close"><svg viewBox="0 0 20 20"><path d="m5 5 10 10M15 5 5 15"/></svg></button>
    </header>
    <div class="dw__body">
      <section class="dw__sec"><h3 class="dw__lbl">Status</h3>
        <div class="seg" role="group" aria-label="Change status">${opts.map((s) => `<button type="button" data-status="${s}" aria-pressed="${c.status === s}">${dot(ST[s].c, ST[s].ring)}${esc(ST[s].l)}</button>`).join('')}</div>
      </section>
      <section class="dw__sec"><h3 class="dw__lbl">Next step${d ? ` <span class="chip ${d.cls}">${d.label}</span>` : ''}</h3>
        <form class="nextform" id="nextform">
          <input class="field nextform__t" name="next" value="${esc(c.next || '')}" placeholder="e.g. Call about the demo" aria-label="Next step">
          <input class="field" name="date" type="date" value="${esc(c.next_date || '')}" aria-label="Next step date">
          <button class="btn btn--sm" type="submit">Save</button>
          ${c.next ? '<button class="btn btn--sm btn--ghost" type="button" data-next-done>Done</button>' : ''}
        </form>
      </section>
      <section class="dw__sec"><h3 class="dw__lbl">Contact</h3>
        <dl class="facts">
          <dt>Email</dt><dd>${c.email ? `<span class="copy"><span class="mono">${esc(c.email)}</span><button type="button" data-copy="${esc(c.email)}">Copy</button></span>` : '<span class="muted">no public email</span>'}</dd>
          ${c.contact ? `<dt>Other contact</dt><dd>${esc(c.contact)}</dd>` : ''}
          <dt>Source</dt><dd>${esc(c.source || '—')}</dd>
          <dt>Campaigns</dt><dd>${c.campaigns.filter(Boolean).length ? c.campaigns.filter(Boolean).map((k) => `<a class="link" href="#/kampanijos/${esc(k)}">${esc(campName(k))}</a>`).join(', ') : '—'}</dd>
          ${c.score ? `<dt>Score</dt><dd><span class="pips" aria-label="Score ${Number(c.score) || 0} of 5">${[1, 2, 3, 4, 5].map((i) => `<i class="${i <= c.score ? 'on' : ''}"></i>`).join('')}</span> <span class="tag">${c.score}/5</span></dd>` : ''}
          ${c.deal ? `<dt>Agreed</dt><dd><strong>${eur(c.deal)}</strong></dd>` : ''}
          ${multi() ? `<dt>Owner</dt><dd><select class="field field--sm" data-owner aria-label="Owner">${team().map((u) => `<option value="${u.id}"${Number(c.owner) === u.id ? ' selected' : ''}>${esc(u.name)}</option>`).join('')}</select></dd>` : ''}
        </dl>
      </section>
      <section class="dw__sec" id="dw-mail" data-for="${esc(c.id)}"><h3 class="dw__lbl">Emails</h3><p class="muted" style="font-size:13.5px">Loading…</p></section>
      ${c.issue ? `<section class="dw__sec"><h3 class="dw__lbl">What we noticed on their website</h3><p class="quote">${esc(c.issue)}</p></section>` : ''}
      <section class="dw__sec"><h3 class="dw__lbl">History</h3>
        <ol class="tl">${evs.map((e) => { const x = EV[e.type] || { l: e.type, c: '--ink-2' }; return `<li>${dot(x.c, x.ring)}<p class="tl__t">${esc(x.l)}</p><p class="tl__m">${fmtDay(e.date)}${e.time ? ' ' + esc(e.time) : ''} · ${rel(e.date)}${e.campaign ? ' · ' + esc(campName(e.campaign)) : ''}${byLabel(e.by) ? ' · ' + esc(byLabel(e.by)) : ''}</p>${e.text ? `<p class="tl__x">${esc(e.text)}</p>` : ''}</li>`; }).join('')}</ol>
      </section>
      ${c.notes ? `<section class="dw__sec"><h3 class="dw__lbl">Notes</h3><p style="font-size:14px">${esc(c.notes)}</p></section>` : ''}
    </div>
    <footer class="dw__foot">
      <form class="evform" id="evform" hidden>
        <div class="evform__row">
          <select class="field" name="type" aria-label="Event type">${EV_FORM.map(([v, l]) => `<option value="${v}">${l}</option>`).join('')}</select>
          <input class="field" name="date" type="date" value="${TODAY_ISO}" aria-label="Date">
        </div>
        <textarea class="field" name="text" rows="2" placeholder="What they wrote or what you agreed (optional)" aria-label="Text"></textarea>
        <div class="evform__acts"><button class="btn btn--ghost" type="button" data-ev-cancel>Cancel</button><button class="btn btn--primary" type="submit">Save event</button></div>
      </form>
      <div id="evbar" style="display:flex;gap:8px;justify-content:space-between">
        <button class="btn btn--primary" type="button" data-ev-open><svg viewBox="0 0 16 16" aria-hidden="true"><path d="M8 3v10M3 8h10"/></svg>Add event</button>
        ${c.email ? `<a class="btn btn--ghost" href="https://mail.google.com/mail/#search/${encodeURIComponent(c.email)}" target="_blank" rel="noopener">Search in Gmail</a>` : ''}
      </div>
    </footer>
  </div>`;
  if (sc) $('.dw__body', drawer).scrollTop = sc;
  loadCompanyMail(c.id);
}
function statusOps(c, s, why, blockReason) {
  const ev = newEvent(c.id, 'busena', `${ST[c.status]?.l || c.status} → ${ST[s].l}${why ? ' · ' + why : ''}`);
  const closed = ['nesidomi', 'nesiusti', 'neatsake'].includes(s);
  const ops = [{ op: 'patch', coll: 'companies', id: c.id, set: closed ? { status: s, next: null, next_date: null } : { status: s } }, { op: 'add', coll: 'events', value: ev }];
  const undo = [{ op: 'patch', coll: 'companies', id: c.id, set: { status: c.status, next: c.next ?? null, next_date: c.next_date ?? null } }, { op: 'remove', coll: 'events', id: ev.id }];
  if (s === 'nesiusti' && c.domain && !DB.blocklist.some((b) => b.domain === c.domain)) {
    ops.push({ op: 'upsert', coll: 'blocklist', value: { domain: c.domain, name: c.name, reason: blockReason || 'marked on the card', date: TODAY_ISO } });
    undo.push({ op: 'remove', coll: 'blocklist', id: c.domain });
  }
  return { ops, undo };
}
function markFollowup(k) {
  const rec = recipients(k.id).filter((c) => c.status === 'issiusta');
  const ops = [{ op: 'patch', coll: 'campaigns', id: k.id, set: { followup_sent: TODAY_ISO } }];
  const undo = [{ op: 'patch', coll: 'campaigns', id: k.id, set: { followup_sent: k.followup_sent || null } }];
  for (const c of rec) {
    const ev = newEvent(c.id, 'priminimas', '2nd email (follow-up)', TODAY_ISO, { campaign: k.id });
    ops.push({ op: 'patch', coll: 'companies', id: c.id, set: { step: Math.max(c.step || 1, 2) } }, { op: 'add', coll: 'events', value: ev });
    undo.push({ op: 'patch', coll: 'companies', id: c.id, set: { step: c.step || 1 } }, { op: 'remove', coll: 'events', id: ev.id });
  }
  const map = { ...doneMap() };
  ops.push({ op: 'meta', set: { done: { ...prune(map), ['fu:' + k.id]: { ver: String(k.followup), date: TODAY_ISO, time: new Date().toTimeString().slice(0, 5), title: `${k.name}: follow-up`, undo } } } });
  commit(ops, `${k.name}: follow-up marked (${rec.length} ${W.imoniu(rec.length)})`, [...undo, { op: 'meta', set: { done: map } }]);
}
function markDone(t) {
  const map = { ...doneMap() };
  commit([{ op: 'meta', set: { done: { ...prune(map), [t.id]: { ver: t.ver, date: TODAY_ISO, time: new Date().toTimeString().slice(0, 5), title: t.title } } } }],
    'Marked as done', [{ op: 'meta', set: { done: map } }]);
}
function undoDone(id) {
  const map = { ...doneMap() }; const e = map[id]; if (!e) return;
  delete map[id];
  commit([...(e.undo || []), { op: 'meta', set: { done: map } }], 'Back in tasks');
}
function exportCsv(list) {
  const cols = [['Company', 'name'], ['Domain', 'domain'], ['Email', 'email'], ['Other contact', 'contact'], ['Niche', (c) => nicheName(c.niche)], ['City', 'city'],
    ['Status', (c) => ST[c.status]?.l || c.status], ['Campaigns', (c) => c.campaigns.filter(Boolean).map(campName).join(', ')],
    ['Last activity', (c) => { const e = lastEv(c); return e ? `${e.date} ${EV[e.type]?.l || e.type}` : ''; }],
    ['Next step', 'next'], ['Next step date', 'next_date'], ['Score', 'score'], ['Agreed €', 'deal'], ['What we noticed', 'issue'], ['Notes', 'notes'], ['Website', 'website']];
  const q = (v) => { const x = String(v ?? ''); return /[;"\n\r]/.test(x) ? '"' + x.replace(/"/g, '""') + '"' : x; };
  const rows = [cols.map((c) => c[0]).join(';'), ...list.map((c) => cols.map(([, f]) => q(typeof f === 'function' ? f(c) : c[f])).join(';'))];
  const a = document.createElement('a');
  a.href = URL.createObjectURL(new Blob(['\ufeff' + rows.join('\r\n')], { type: 'text/csv;charset=utf-8' }));
  a.download = `companies-${TODAY_ISO}.csv`; document.body.appendChild(a); a.click(); a.remove();
  setTimeout(() => URL.revokeObjectURL(a.href), 2000);
  toast(`Exported ${list.length} ${W.imone(list.length)}`);
}

/* ---------- saving and sync ---------- */
const CAN_LIVE = /^https?:$/.test(location.protocol);
let LIVE = false, OFFLINE = false, REV = Number(DB.meta.rev) || 0, saving = Promise.resolve(), pendingReload = false;
function refresh() {
  if (drawer.open && drawerCo && CO[drawerCo]) drawCompany(CO[drawerCo], true);
  render();
}
function commit(ops, msg, undoOps) {
  applyLocal(ops); persist(ops); refresh();
  if (msg) toast(msg, undoOps ? () => { applyLocal(undoOps); persist(undoOps); refresh(); } : null);
}
function persist(ops) {
  if (!LIVE) return;
  saving = saving.then(async () => {
    try {
      const r = await fetch('api/ops', { method: 'POST', headers: { 'Content-Type': 'application/json' }, body: JSON.stringify({ ops }) });
      const j = await r.json().catch(() => ({}));
      if (r.status === 401) { showGate(); return; }
      if (r.status >= 400 && r.status < 500) {
        // the server refused (e.g. the company belongs to a teammate): reload the real state
        await reload(false); toast(j.error || 'Change not saved'); return;
      }
      if (!r.ok) throw new Error(j.error || `error ${r.status}`);
      const external = j.rev !== REV + 1;
      REV = j.rev; DB.meta.rev = j.rev;
      if (OFFLINE) { OFFLINE = false; renderNav(parseHash().route); }
      if (external) await reload(false);
    } catch (e) {
      OFFLINE = true; renderNav(parseHash().route);
      toast(`Not saved (${e.message}). Check your connection and try again.`);
    }
  });
}
async function reload(announce) {
  const r = await fetch('api/db', { cache: 'no-store' });
  if (r.status === 401) { showGate(); throw new Error('auth'); }
  if (!r.ok) throw new Error('db');
  DB = await r.json(); reindex(); REV = Number(DB.meta.rev) || 0;
  refresh();
  if (DB.users) { USERS = Object.fromEntries(DB.users.map((u) => [u.id, u])); delete DB.users; }
  if (announce) { const b = DB.meta.updated_by; toast(b === 'claude' ? 'Updated through the API' : b === 'pastas' ? 'New updates from mail' : /^u\d+$/.test(b || '') && Number(b.slice(1)) !== ME?.id ? `${uName(Number(b.slice(1)))} updated the data` : 'Data updated'); }
}
const isEditing = () => { const a = document.activeElement; return !!a && a.matches('input, textarea, select') && a.id !== 'q'; };
async function checkRev() {
  if (!LIVE || document.hidden) return;
  try {
    const rr = await fetch('api/rev', { cache: 'no-store' });
    if (rr.status === 401) { showGate(); return; }
    const j = await rr.json();
    if (OFFLINE) { OFFLINE = false; renderNav(parseHash().route); }
    if (j.synced && j.synced !== DB.meta.gmail_synced && j.rev === REV) { DB.meta.gmail_synced = j.synced; renderNav(parseHash().route); }
    if (j.rev > REV) { if (isEditing()) { pendingReload = true; return; } await saving; await reload(true); }
  } catch { if (!OFFLINE) { OFFLINE = true; renderNav(parseHash().route); } }
}
let booted = false;
async function boot() {
  const inv = /^#\/kvietimas\/([a-f0-9]{20,})/.exec(location.hash);
  if (inv) { showInvite(inv[1]); return; }
  let me;
  try {
    const r = await fetch('api/me', { cache: 'no-store' });
    if (r.status === 401) { showGate(); return; }
    me = await r.json();
    if (!r.ok) throw new Error(me.error || 'error');
  } catch (e) { $('#view').innerHTML = `<div class="noresults"><strong>Couldn't reach the server</strong>${esc(e.message)}</div>`; return; }
  ME = me.user; USERS = Object.fromEntries(me.users.map((u) => [u.id, u]));
  if (!LS.get('wm-own') && multi()) OWN = String(ME.id);
  $('#gate').hidden = true; $('#shell').hidden = false;
  try { await reload(false); LIVE = true; } catch { return; }
  render(); renderNav(parseHash().route);
  loadMailboxes(); loadStats();
  if (booted) return;
  booted = true;
  setInterval(checkRev, 10000);
  setInterval(() => { if (!document.hidden) { loadStats(); loadMailboxes(); } }, 120000);
  document.addEventListener('visibilitychange', checkRev);
  document.addEventListener('focusout', () => setTimeout(() => { if (pendingReload && !isEditing()) { pendingReload = false; checkRev(); } }, 300));
}

/* ---------- animated close for top-layer elements (Safari/Firefox fallback) ---------- */
let canDisp;
function canTransitionDisplay() {
  if (canDisp !== undefined) return canDisp;
  if (!window.CSS?.supports?.('transition-behavior', 'allow-discrete')) return (canDisp = false);
  const p = document.createElement('div'); p.style.cssText = 'transition: display 1s allow-discrete !important; display: block;';
  document.body.appendChild(p); getComputedStyle(p).display; p.style.display = 'none';
  canDisp = getComputedStyle(p).display === 'block'; p.remove(); return canDisp;
}
async function closeLayer(el) {
  if (!el.open) return;
  if (!(window.CSS?.supports?.('overlay', 'auto') && canTransitionDisplay())) {
    el.setAttribute('data-closing', '');
    const an = el.getAnimations({ subtree: true });
    if (an.length) await Promise.race([Promise.allSettled(an.map((a) => a.finished)), new Promise((r) => setTimeout(r, 400))]);
    else await new Promise((r) => setTimeout(r, 190));
    el.removeAttribute('data-closing');
  }
  el.close();
}
for (const el of [drawer, modal]) {
  el.addEventListener('cancel', (e) => { e.preventDefault(); closeLayer(el); });
  el.addEventListener('click', (e) => { if (e.target === el) closeLayer(el); });
}
drawer.addEventListener('close', () => { drawerCo = null; render(); });

/* ---------- modals ---------- */
function openHelp() {
  modal.innerHTML = `<div class="md"><p class="eyebrow">How it works</p><h2 id="modal-title">Emails show up on their own</h2>
    <p>You send email as usual, from your own mailbox. Every 5 minutes the app reads the connected mailboxes and records:</p>
    <ol><li>who you emailed (To and BCC): the company becomes "Waiting" and the campaign gets a follow-up date 7 days later;</li><li>who replied: they appear under "Needs you";</li><li>who said "no": the company and its domain go to do-not-contact;</li><li>which emails bounced.</li></ol>
    <p style="margin-top:14px">Only emails with companies on your list are stored. Personal mail is ignored. Each member connects their own mailbox in <a class="link" href="#/nustatymai">Settings</a>.</p>
    <div class="acts"><button class="btn btn--primary" type="button" data-mclose>Got it</button></div></div>`;
  modal.showModal();
}
function openNicheForm() {
  modal.innerHTML = `<form class="md" id="nform"><p class="eyebrow">New niche</p><h2 id="modal-title">Which niche are you trying?</h2>
    <div class="form">
      <label>Name<input class="field" name="name" required placeholder="e.g. Barbershops"></label>
      <label>Why this niche<textarea class="field" name="note" rows="2" placeholder="e.g. many weak websites, online booking makes them money"></textarea></label>
      <label>Season<input class="field" name="season" placeholder="e.g. not in December"></label>
    </div>
    <div class="acts"><button class="btn btn--ghost" type="button" data-mclose>Cancel</button><button class="btn btn--primary" type="submit">Add</button></div></form>`;
  modal.showModal();
  $('#nform').addEventListener('submit', (e) => {
    e.preventDefault(); const f = new FormData(e.target); const name = String(f.get('name')).trim(); if (!name) return;
    const id = fold(name).replace(/[^a-z0-9]+/g, '-');
    closeLayer(modal);
    commit([{ op: 'upsert', coll: 'niches', value: { id, name, short: name, template: '', demo: '', price: null, stage: 'ideja', exclusive: false, season: String(f.get('season') || ''), note: String(f.get('note') || '') } }],
      `Niche "${name}" added`, [{ op: 'remove', coll: 'niches', id }]);
  });
}

/* ---------- toast ---------- */
let toastT;
function toast(msg, undo) {
  const t = $('#toast');
  t.innerHTML = `<span>${esc(msg)}</span>${undo ? '<button type="button" data-undo>Undo</button>' : ''}`;
  t.classList.add('is-on');
  clearTimeout(toastT); toastT = setTimeout(() => t.classList.remove('is-on'), undo ? 6000 : 3200);
  if (undo) $('[data-undo]', t).onclick = () => { undo(); t.classList.remove('is-on'); };
}

/* ---------- search ---------- */
const qIn = $('#q'), qRes = $('#q-results');
let qSel = -1, qItems = [];
function runSearch() {
  const raw = qIn.value; const q = fold(raw).trim();
  if (q.length < 2) { qRes.hidden = true; qIn.setAttribute('aria-expanded', 'false'); return; }
  const cos = DB.companies.filter((c) => fold([c.name, c.domain, c.email].join(' ')).includes(q)).slice(0, 7);
  const { dom } = normTarget(raw);
  const bl = DB.blocklist.filter((b) => fold(b.domain + ' ' + b.name).includes(q) || (dom && b.domain === dom)).filter((b) => !cos.some((c) => c.domain === b.domain)).slice(0, 3);
  qItems = [...cos.map((c) => ({ co: c.id })), ...bl.map((b) => ({ bl: b.domain }))];
  qSel = qItems.length ? 0 : -1;
  qRes.innerHTML = (cos.length ? `<p class="sr-head">Companies</p>` + cos.map((c, i) => `<button class="sr-item" role="option" id="sr-${i}" type="button" data-i="${i}" aria-selected="${i === qSel}">${dot(ST[c.status].c, ST[c.status].ring)}<span><span class="sr-item__name">${esc(c.name)}</span><span class="sr-item__meta">${esc(c.domain || c.email || '—')}</span></span><span class="sr-item__st">${esc(ST[c.status].l)}</span></button>`).join('') : '')
    + (bl.length ? `<p class="sr-head">Do not contact</p>` + bl.map((b, j) => { const i = cos.length + j; return `<button class="sr-item" role="option" id="sr-${i}" type="button" data-i="${i}" aria-selected="${i === qSel}">${dot('--s-stop')}<span><span class="sr-item__name">${esc(b.name)}</span><span class="sr-item__meta">${esc(b.domain)}</span></span><span class="sr-item__st">Do not contact</span></button>`; }).join('') : '')
    + (!qItems.length ? `<p class="sr-empty">Not found. <strong>${esc(raw)}</strong> isn't on the list yet, so it's OK to add.</p>` : '');
  qRes.hidden = false; qIn.setAttribute('aria-expanded', 'true');
  qIn.setAttribute('aria-activedescendant', qSel >= 0 ? 'sr-' + qSel : '');
}
function pickSearch(i) {
  const it = qItems[i]; if (!it) return;
  qRes.hidden = true; qIn.setAttribute('aria-expanded', 'false');
  if (it.co) { openCompany(it.co); } else { location.hash = `#/nesiusti?q=${encodeURIComponent(it.bl)}`; }
  qIn.value = '';
}
qIn.addEventListener('input', runSearch);
qIn.addEventListener('keydown', (e) => {
  if (qRes.hidden) return;
  if (e.key === 'ArrowDown' || e.key === 'ArrowUp') {
    e.preventDefault(); if (!qItems.length) return;
    qSel = (qSel + (e.key === 'ArrowDown' ? 1 : -1) + qItems.length) % qItems.length;
    $$('.sr-item', qRes).forEach((b) => b.setAttribute('aria-selected', String(+b.dataset.i === qSel)));
    qIn.setAttribute('aria-activedescendant', 'sr-' + qSel);
  } else if (e.key === 'Enter') { e.preventDefault(); pickSearch(qSel); }
  else if (e.key === 'Escape') { qRes.hidden = true; qIn.value = ''; qIn.blur(); }
});
qRes.addEventListener('click', (e) => { const b = e.target.closest('[data-i]'); if (b) pickSearch(+b.dataset.i); });
document.addEventListener('click', (e) => { if (!e.target.closest('.search')) { qRes.hidden = true; qIn.setAttribute('aria-expanded', 'false'); } });
document.addEventListener('keydown', (e) => {
  if (e.key === '/' && !e.target.closest('input, textarea, select') && !drawer.open && !modal.open) {
    e.preventDefault(); if (getComputedStyle(qIn).display !== 'none') qIn.focus();
  }
});

/* ---------- actions (delegated) ---------- */
document.addEventListener('click', async (e) => {
  const t = e.target;
  const coEl = t.closest('[data-co]');
  if (coEl && !t.closest('a[href^="#/"]:not([data-co])')) { e.preventDefault(); openCompany(coEl.dataset.co); return; }
  const op = t.closest('[data-open]');
  if (op) { const o = JSON.parse(op.dataset.open); if (o.co) openCompany(o.co); else if (o.camp) location.hash = '#/kampanijos/' + o.camp; else if (o.set) location.hash = '#/nustatymai'; return; }
  const dn = t.closest('[data-done]');
  if (dn) {
    const id = dn.dataset.done; const task = buildTasks(true).find((x) => x.id === id); if (!task) return;
    dn.setAttribute('aria-pressed', 'true'); dn.closest('.task').classList.add('is-done');
    setTimeout(() => (id.startsWith('fu:') && CA[id.slice(3)] ? markFollowup(CA[id.slice(3)]) : markDone(task)), 320);
    return;
  }
  const ud = t.closest('[data-undone]');
  if (ud) { undoDone(ud.dataset.undone); return; }
  if (t.closest('[data-csv]')) { const l = filterCompanies(false); sortCompanies(l); exportCsv(l); return; }
  if (t.closest('[data-next-done]') && drawerCo) {
    const c = CO[drawerCo]; const ev = newEvent(c.id, 'pastaba', `Done: ${c.next}`);
    commit([{ op: 'patch', coll: 'companies', id: c.id, set: { next: null, next_date: null } }, { op: 'add', coll: 'events', value: ev }], 'Next step done',
      [{ op: 'patch', coll: 'companies', id: c.id, set: { next: c.next, next_date: c.next_date } }, { op: 'remove', coll: 'events', id: ev.id }]);
    return;
  }
  if (t.closest('#sync')) { syncNow(); return; }
  if (t.closest('[data-help]')) { openHelp(); return; }
  const ow = t.closest('[data-own]');
  if (ow) { OWN = ow.dataset.own; LS.set('wm-own', OWN); CS.limit = 60; render(); return; }
  if (await teamClick(e, t)) return;
  if (t.closest('[data-mclose]')) { closeLayer(modal); return; }
  if (t.closest('[data-close]')) { closeLayer(drawer); return; }
  if (t.closest('[data-new-niche]')) { openNicheForm(); return; }
  if (t.closest('[data-add-block]')) { const f = $('#addblock'); f.hidden = !f.hidden; if (!f.hidden) $('input', f).focus(); return; }
  const cp = t.closest('[data-copy]');
  if (cp) { try { await navigator.clipboard.writeText(cp.dataset.copy); toast('Copied'); } catch { toast("Couldn't copy"); } return; }
  const st = t.closest('[data-status]');
  if (st && drawerCo) {
    const c = CO[drawerCo]; const s = st.dataset.status; if (c.status === s) return;
    const r = statusOps(c, s); commit(r.ops, `${c.name}: ${ST[s].l}`, r.undo);
    return;
  }
  if (t.closest('[data-ev-open]')) { $('#evform').hidden = false; $('#evbar').hidden = true; $('#evform select').focus(); return; }
  if (t.closest('[data-ev-cancel]')) { $('#evform').hidden = true; $('#evbar').hidden = false; return; }
  const fu = t.closest('[data-fu]');
  if (fu) markFollowup(CA[fu.dataset.fu]);
});
document.addEventListener('submit', (e) => {
  if (!drawerCo || !['evform', 'nextform'].includes(e.target.id)) return;
  e.preventDefault();
  const c = CO[drawerCo]; const f = new FormData(e.target);
  if (e.target.id === 'nextform') {
    const next = String(f.get('next') || '').trim() || null; const date = String(f.get('date') || '') || null;
    commit([{ op: 'patch', coll: 'companies', id: c.id, set: { next, next_date: next ? date : null } }], next ? 'Next step saved' : 'Next step cleared',
      [{ op: 'patch', coll: 'companies', id: c.id, set: { next: c.next, next_date: c.next_date } }]);
    return;
  }
  const type = String(f.get('type')); const text = String(f.get('text') || '').trim();
  const ev = newEvent(c.id, type, text, String(f.get('date') || TODAY_ISO));
  const ops = [{ op: 'add', coll: 'events', value: ev }], undo = [{ op: 'remove', coll: 'events', id: ev.id }];
  const ns = EV_TO_STATUS[type];
  if (ns && ns !== c.status) { const r = statusOps(c, ns, '', type === 'atsisake' ? `said no ${TODAY_ISO}` : ''); ops.push(...r.ops); undo.push(...r.undo); }
  if (type in NEXT_ON_EVENT) {
    const nx = NEXT_ON_EVENT[type];
    ops.push({ op: 'patch', coll: 'companies', id: c.id, set: { next: nx, next_date: nx && type === 'atsake' ? ev.date : null } });
    undo.push({ op: 'patch', coll: 'companies', id: c.id, set: { next: c.next ?? null, next_date: c.next_date ?? null } });
  }
  commit(ops, ns ? `Event saved · status: ${ST[ns].l}` : 'Event saved', undo);
});
document.addEventListener('keydown', (e) => {
  if (e.key === 'Enter' && e.target.matches('tr[data-co]')) openCompany(e.target.dataset.co);
});
view.addEventListener('click', (e) => {
  const tab = e.target.closest('[data-b]');
  if (tab) { CS.b = tab.dataset.b; CS.limit = 60; drawCompanies(); }
  if (e.target.closest('[data-more]')) { CS.limit += 60; drawCompanies(); }
});


/* ---------- TEAM: login, mail, settings ---------- */
let MAILBOXES = [], MB_LOADED = false, STATS = null, SYNCING = false, MSG_NEW = 0;
async function api(path, opt = {}) {
  const init = { cache: 'no-store', ...opt, headers: { ...(opt.body ? { 'Content-Type': 'application/json' } : {}), ...(opt.headers || {}) } };
  if (opt.body && typeof opt.body !== 'string') init.body = JSON.stringify(opt.body);
  const r = await fetch('api/' + path, init);
  const j = await r.json().catch(() => ({}));
  if (r.status === 401 && !path.startsWith('login') && !path.startsWith('invite') && !path.startsWith('password')) { showGate(); throw new Error(j.error || 'Please log in'); }
  if (!r.ok) { const e = new Error(j.error || `Error ${r.status}`); e.status = r.status; throw e; }
  return j;
}
const BRAND = `<p class="gate__brand"><span class="brand__word">Webio</span><span class="brand__sub">Outreach</span></p>`;
function showGate(msg) {
  ME = null; LIVE = false;
  $('#shell').hidden = true; $('.tabbar').hidden = true;
  const g = $('#gate'); g.hidden = false;
  g.innerHTML = `<form class="gate__card" id="loginform" novalidate>${BRAND}
    <h1 class="gate__h">Log in</h1>
    ${msg ? `<p class="gate__ok">${esc(msg)}</p>` : ''}
    <label>Email<input class="field" name="email" type="email" autocomplete="username" required autofocus></label>
    <label>Password<input class="field" name="password" type="password" autocomplete="current-password" required></label>
    <p class="gate__err" role="alert" hidden></p>
    <button class="btn btn--primary" type="submit">Log in</button>
    <p class="gate__note">Accounts are created by an admin. You'll get an invite link.</p></form>`;
  $('#loginform').addEventListener('submit', async (e) => {
    e.preventDefault(); const f = new FormData(e.target); const err = $('.gate__err', g); const b = $('button', e.target);
    b.disabled = true; err.hidden = true;
    try { await api('login', { method: 'POST', body: { email: f.get('email'), password: f.get('password') } }); $('.tabbar').hidden = false; await boot(); }
    catch (x) { err.textContent = x.message; err.hidden = false; b.disabled = false; }
  });
}
async function showInvite(token) {
  $('#shell').hidden = true; $('.tabbar').hidden = true;
  const g = $('#gate'); g.hidden = false;
  let info;
  try { info = await api('invite?token=' + encodeURIComponent(token)); }
  catch (x) { g.innerHTML = `<div class="gate__card">${BRAND}<h1 class="gate__h">Invite is not valid</h1><p class="gate__note">${esc(x.message)}. Ask an admin for a new link.</p><a class="btn" href="./">Go to login</a></div>`; return; }
  g.innerHTML = `<form class="gate__card" id="invform">${BRAND}
    <h1 class="gate__h">Welcome, ${esc(info.name)}</h1>
    <p class="gate__note">Create a password for <strong>${esc(info.email)}</strong>.</p>
    <input type="email" name="username" value="${esc(info.email)}" autocomplete="username" hidden>
    <label>Password (at least 10 characters)<input class="field" name="p1" type="password" minlength="10" autocomplete="new-password" required autofocus></label>
    <label>Repeat it<input class="field" name="p2" type="password" minlength="10" autocomplete="new-password" required></label>
    <p class="gate__err" role="alert" hidden></p>
    <button class="btn btn--primary" type="submit">Create account</button></form>`;
  $('#invform').addEventListener('submit', async (e) => {
    e.preventDefault(); const f = new FormData(e.target); const err = $('.gate__err', g);
    if (f.get('p1') !== f.get('p2')) { err.textContent = "Passwords don't match"; err.hidden = false; return; }
    try { await api('invite', { method: 'POST', body: { token, password: f.get('p1') } }); history.replaceState(null, '', '#/nustatymai'); $('.tabbar').hidden = false; await boot(); }
    catch (x) { err.textContent = x.message; err.hidden = false; }
  });
}
async function loadMailboxes() {
  try {
    MAILBOXES = (await api('mailboxes')).items.map((m) => ({ ...m, id: Number(m.id), user_id: Number(m.user_id) })); MB_LOADED = true;
    const seen = LS.get('wm-mail-seen') || '';
    const rep = (await api('messages?kind=reply&limit=60')).items;
    MSG_NEW = parseHash().route === 'laiskai' ? 0 : rep.filter((m) => m.sent_at > seen).length;
    renderNav(parseHash().route);
  } catch {}
}
async function loadStats() {
  try {
    STATS = await api('stats');
    const r = parseHash().route;
    // don't redraw while a form is being filled in (input would be lost)
    if (r === 'siandien' && !isEditing() && !(drawer.open || modal.open)) { const y = window.scrollY; render(); window.scrollTo(0, y); }
  } catch {}
}
async function syncNow() {
  if (SYNCING) return;
  if (MB_LOADED && !MAILBOXES.length) { location.hash = '#/nustatymai'; toast('Connect a mailbox first'); return; }
  SYNCING = true; renderNav(parseHash().route);
  try {
    const r = await api('sync', { method: 'POST', body: {} });
    if (r.busy) toast('Mail is already being checked. Give it a minute.');
    else {
      const n = (r.mailboxes || []).reduce((s, m) => s + m.events, 0); const errs = (r.mailboxes || []).filter((m) => m.error);
      toast(errs.length ? `Failed: ${errs.map((m) => m.label).join(', ')}: ${errs[0].error}` : n ? `${n} ${pl(n, 'update', 'updates')} from mail` : 'Mail checked, nothing new');
    }
    await reload(false); loadMailboxes(); loadStats();
  } catch (x) { toast(x.message); }
  SYNCING = false; renderNav(parseHash().route);
}

/* Today: team cards */
function weekOf(uid) {
  const since = isoOf(new Date(TODAY.getTime() - 6 * 864e5));
  const own = new Set(DB.companies.filter((c) => Number(c.owner) === uid).map((c) => c.id));
  let sent = 0, rep = 0;
  for (const e of DB.events) {
    if (!own.has(e.company) || e.date < since) continue;
    if (e.type === 'issiusta' || e.type === 'priminimas') sent++;
    if (e.type === 'atsake') rep++;
  }
  const cos = DB.companies.filter((c) => own.has(c.id));
  return { sent, rep, waiting: cos.filter((c) => c.status === 'issiusta').length, hot: cos.filter((c) => ['atsake', 'konsultacija'].includes(c.status)).length, deals: cos.reduce((s, c) => s + (c.deal || 0), 0), n: cos.length };
}
function boxLine(mb) {
  const st = STATS?.mailboxes?.find((x) => x.id === mb.id);
  const today = st ? st.today : null, lim = mb.daily_limit;
  const pctUsed = today === null ? 0 : Math.min(1, today / lim);
  const cls = today !== null && today >= lim ? ' is-over' : pctUsed >= .8 ? ' is-warn' : '';
  return `<div class="box${cls}" title="${esc(mb.address)}"><span class="box__a">${esc(mb.address)}</span><span class="box__bar" aria-hidden="true"><i style="--p:${pctUsed}"></i></span><span class="box__n">${today === null ? '–' : today}/${lim} today</span>${mb.last_error ? '<span class="chip chip--late">not connecting</span>' : ''}</div>`;
}
function teamSection() {
  if (!multi()) {
    const mbs = MAILBOXES.filter((m) => m.user_id === ME?.id);
    return mbs.length ? `<section class="boxes" aria-label="Sending limit">${mbs.map(boxLine).join('')}</section>` : '';
  }
  return `<section class="team" aria-label="Team, last 7 days">${team().map((u) => {
    const w = weekOf(u.id); const mbs = MAILBOXES.filter((m) => m.user_id === u.id);
    return `<button type="button" class="member${String(OWN) === String(u.id) ? ' is-on' : ''}" data-own="${OWN === String(u.id) ? 'visi' : u.id}" aria-pressed="${String(OWN) === String(u.id)}">
      <span class="member__h"><i class="who__d" style="--uc:${esc(u.color)}" aria-hidden="true"></i>${esc(u.name)}${u.id === ME?.id ? ' <span class="tag">you</span>' : ''}</span>
      <span class="member__k"><span><b>${w.sent}</b> sent</span><span><b>${w.rep}</b> replied</span><span><b>${w.hot}</b> in talks</span><span><b>${w.deals ? eur(w.deals) : w.waiting}</b> ${w.deals ? 'agreed' : 'waiting'}</span></span>
      ${mbs.map(boxLine).join('') || '<span class="member__no">No mailbox connected</span>'}
    </button>`;
  }).join('')}</section>`;
}

/* Card: emails with this company */
async function loadCompanyMail(cid) {
  const sec = $('#dw-mail'); if (!sec || sec.dataset.for !== cid) return;
  try {
    const items = (await api('messages?company=' + encodeURIComponent(cid) + '&limit=30')).items;
    if ($('#dw-mail')?.dataset.for !== cid) return;
    $('#dw-mail').innerHTML = `<h3 class="dw__lbl">Emails</h3>` + (items.length ? `<ul class="mlist mlist--sm">${items.map(msgRow).join('')}</ul>` : `<p class="muted" style="font-size:13.5px">No emails yet. They'll show up here once you write or they reply.</p>`);
  } catch { if ($('#dw-mail')) $('#dw-mail').hidden = true; }
}
const KIND = { sent: ['Sent', '--s-sent'], reply: ['Reply', '--signal'], bounce: ['Bounced', '--s-bounce'], auto: ['Auto-reply', '--ink-3'], other: ['Email', '--ink-3'] };
function msgTime(m) { const d = new Date(m.sent_at.replace(' ', 'T') + 'Z'); return { iso: isoOf(d), hm: d.toTimeString().slice(0, 5) }; }
function msgRow(m) {
  const k = KIND[m.kind] || KIND.other; const t = msgTime(m);
  const mb = MAILBOXES.find((x) => x.id === Number(m.mailbox_id));
  const cos = String(m.companies || '').split(',').filter(Boolean);
  const peer = m.kind === 'sent' ? (m.bcc_count > 1 ? `${m.bcc_count} ${W.gavejas(m.bcc_count)} (BCC)` : (m.to_addrs || m.bcc_addrs || '')) : (m.from_name || m.from_addr || '');
  return `<li class="mrow" data-msg="${esc(m.id)}" tabindex="0">
    <span class="mrow__k">${dot(k[1])}<span>${k[0]}</span></span>
    <span class="mrow__b"><span class="mrow__s">${esc(m.subject || '(no subject)')}</span><span class="mrow__p">${m.kind === 'sent' ? '→ ' : ''}${esc(peer)}${multi() && mb ? ' · ' + esc(uName(mb.user_id)) : ''}</span>${m.snippet && m.kind !== 'sent' ? `<span class="mrow__x">${esc(m.snippet)}</span>` : ''}
    ${cos.length ? `<span class="mrow__c">${cos.slice(0, 4).map((id) => `<button type="button" class="tagbtn" data-co="${esc(id)}">${esc(CO[id]?.name || id)}</button>`).join('')}${cos.length > 4 ? `<span class="tag">+${cos.length - 4}</span>` : ''}</span>` : ''}</span>
    <span class="mrow__d">${fmtDay(t.iso)}<br>${t.hm}</span></li>`;
}
async function openMessage(id) {
  modal.innerHTML = `<div class="md"><p class="muted">Loading…</p></div>`; if (!modal.open) modal.showModal();
  try {
    const m = await api('messages/' + id); const k = KIND[m.kind] || KIND.other; const t = msgTime(m);
    modal.innerHTML = `<div class="md md--wide"><p class="eyebrow">${k[0]} · ${fmtDay(t.iso)} ${t.hm}</p><h2 id="modal-title">${esc(m.subject || '(no subject)')}</h2>
      <dl class="facts facts--msg"><dt>From</dt><dd>${esc(m.from_name ? `${m.from_name} <${m.from_addr}>` : m.from_addr || '')}</dd>
      ${m.to_addrs ? `<dt>To</dt><dd>${esc(m.to_addrs)}</dd>` : ''}${m.bcc_addrs ? `<dt>BCC</dt><dd class="wrap">${esc(m.bcc_addrs)}</dd>` : ''}</dl>
      <pre class="mbody">${esc(m.body || m.snippet || '')}</pre>
      <div class="acts"><button class="btn btn--primary" type="button" data-mclose>Close</button></div></div>`;
  } catch (x) { modal.innerHTML = `<div class="md"><p>${esc(x.message)}</p><div class="acts"><button class="btn" type="button" data-mclose>Close</button></div></div>`; }
}

/* MAIL */
const MS = { k: '', items: [], loaded: false };
async function renderMail(q) {
  MS.k = q.get('k') || '';
  LS.set('wm-mail-seen', new Date().toISOString().replace('T', ' ').slice(0, 19)); MSG_NEW = 0; renderNav('laiskai');
  go(`<header class="page-head"><div class="page-head__txt">
    <p class="eyebrow">From connected mailboxes, every 5 min</p>
    <h1 class="h1">Mail</h1>
    <p class="lede">Only emails with companies on your list: what you sent, who replied, what bounced.</p>
  </div>${ownSwitch()}<button class="btn" type="button" id="mail-sync"><svg viewBox="0 0 16 16" aria-hidden="true"><path d="M13 8a5 5 0 1 1-1.5-3.6M13 2.5V5h-2.5"/></svg>Check now</button></header>
  <div class="tabs" id="m-tabs" role="group" aria-label="Email type"></div><div id="m-list"><p class="muted">Loading…</p></div>`);
  $('#mail-sync').onclick = syncNow;
  try { MS.items = (await api('messages?limit=300')).items; MS.loaded = true; } catch (x) { $('#m-list').innerHTML = `<p class="muted">${esc(x.message)}</p>`; return; }
  drawMail();
}
function drawMail() {
  if (!$('#m-list')) return;
  const own = (m) => { if (OWN === 'visi') return true; const mb = MAILBOXES.find((x) => x.id === Number(m.mailbox_id)); return mb && String(mb.user_id) === String(OWN); };
  const base = MS.items.filter(own);
  const by = countBy(base, (m) => m.kind);
  $('#m-tabs').innerHTML = [['', 'All', base.length], ['reply', 'Replies', by.reply || 0], ['sent', 'Sent', by.sent || 0], ['bounce', 'Bounced', by.bounce || 0], ['auto', 'Auto-replies', by.auto || 0]]
    .map(([id, l, n]) => `<button class="tab" type="button" data-mk="${id}" aria-pressed="${MS.k === id}"${n ? '' : ' data-zero'}>${id ? dot(KIND[id][1]) : ''}${l}<span class="tab__n">${n}</span></button>`).join('');
  const list = base.filter((m) => !MS.k || m.kind === MS.k);
  $('#m-list').innerHTML = list.length ? `<ul class="mlist">${list.map(msgRow).join('')}</ul>`
    : `<div class="noresults"><strong>${MAILBOXES.length ? 'No emails yet' : 'No mailbox connected yet'}</strong>${MAILBOXES.length ? "Once you email a company on your list or they reply, it'll show up here." : '<a class="link" href="#/nustatymai">Connect one in Settings</a>. It takes a minute.'}</div>`;
}

/* SETTINGS */
const PRESETS = { hostinger: { host: 'imap.hostinger.com', port: 993, l: 'Hostinger' }, gmail: { host: 'imap.gmail.com', port: 993, l: 'Gmail' }, kita: { host: '', port: 993, l: 'Other' } };
let SET = { users: [], tokens: [], newToken: null, invite: null, mbForm: null };
async function renderSettings() {
  const isAdmin = ME?.role === 'admin';
  try {
    const [u, t] = await Promise.all([isAdmin ? api('users') : Promise.resolve({ items: team() }), api('tokens')]);
    SET.users = u.items; SET.tokens = t.items;
  } catch {}
  if (parseHash().route !== 'nustatymai') return;
  const myBoxes = MAILBOXES.filter((m) => m.user_id === ME.id), otherBoxes = MAILBOXES.filter((m) => m.user_id !== ME.id);
  const mbRow = (m) => { const st = STATS?.mailboxes?.find((x) => x.id === m.id); return `<tr style="cursor:default">
      <td><strong>${esc(m.label)}</strong><span class="co__d">${esc(m.address)} · ${esc(m.imap_host)}</span>${m.last_error ? `<span class="co__d only-sm" style="color:var(--late)">${esc(m.last_error)}</span>` : ''}</td>
      <td class="hide-sm">${m.last_error ? `<span class="chip chip--late" title="${esc(m.last_error)}">Error</span> <span class="muted wrap" style="font-size:12.5px">${esc(m.last_error)}</span>` : m.last_sync ? `<span class="chip">Working</span> <span class="tag">${esc(String(m.last_sync).slice(5, 16))} UTC</span>` : '<span class="chip">Pending</span>'}</td>
      <td class="num hide-sm">${st ? st.today : '–'}/${m.daily_limit}</td>
      <td class="acts-cell">${m.user_id === ME.id || isAdmin ? `<button class="btn btn--sm" type="button" data-mb-sync="${m.id}">Check</button><button class="btn btn--sm btn--ghost" type="button" data-mb-edit="${m.id}">Edit</button><button class="btn btn--sm btn--ghost" type="button" data-mb-del="${m.id}">Disconnect</button>` : `<span class="tag">${esc(uName(m.user_id))}</span>`}</td></tr>`; };
  const f = SET.mbForm;
  go(`<header class="page-head"><div class="page-head__txt"><p class="eyebrow">${esc(ME.email)}</p><h1 class="h1">Settings</h1></div><button class="btn" type="button" data-logout>Log out</button></header>

  <section class="setsec" aria-labelledby="s-mb"><div class="sec-h"><h2 id="s-mb">Mailboxes</h2><span class="n">${MAILBOXES.length}</span>${f ? '' : '<button class="btn btn--sm btn--primary" style="margin-left:auto" type="button" data-mb-new>Connect a mailbox</button>'}</div>
    <p class="setsec__p">Every 5 minutes the app reads <strong>Sent</strong> and <strong>Inbox</strong> (read-only: it never sends or deletes anything) and records emails with companies on your list. The password is stored encrypted.</p>
    ${f ? mbForm(f) : ''}
    ${MAILBOXES.length ? `<div class="table-wrap"><table class="t"><thead><tr><th scope="col">Mailbox</th><th scope="col" class="hide-sm">Status</th><th scope="col" class="hide-sm">Today</th><th scope="col"></th></tr></thead><tbody>${[...myBoxes, ...otherBoxes].map(mbRow).join('')}</tbody></table></div>` : (f ? '' : '<p class="empty">No mailboxes connected yet.</p>')}
  </section>

  <section class="setsec" aria-labelledby="s-del"><div class="sec-h"><h2 id="s-del">Staying out of spam</h2></div>
    <ul class="checks">
      <li><b>SPF and DKIM</b>: set them up for your domain (at your mail provider) so your emails are signed.</li>
      <li><b>DMARC</b>: start with p=none, and after a month without errors move to quarantine.</li>
      <li><b>Up to ${myBoxes[0]?.daily_limit || 20} emails a day per mailbox</b>, and 10–15 for a new mailbox in its first 2 weeks. Split bigger lists over several days; the limit is shown on Today.</li>
      <li><b>One company, one member.</b> The app won't let you add a company a teammate is working on, and never one from do-not-contact.</li>
      <li><b>Plain text</b>, one link, no attachments or images. Always include an opt-out line like "reply NO".</li>
      <li><b>Reply quickly.</b> Real conversations help mailbox reputation more than anything else.</li>
    </ul>
  </section>

  <section class="setsec" aria-labelledby="s-me"><div class="sec-h"><h2 id="s-me">My account</h2></div>
    <div class="setgrid">
      <form class="form" id="profform"><label>Name<input class="field" name="name" value="${esc(ME.name)}" required></label>
        <label>Color<input class="field field--color" name="color" type="color" value="${esc(ME.color)}"></label>
        <div><button class="btn" type="submit">Save</button></div></form>
      <form class="form" id="pwform"><input type="email" name="username" value="${esc(ME.email)}" autocomplete="username" hidden>
        <label>Current password<input class="field" name="old" type="password" autocomplete="current-password" required></label>
        <label>New password (at least 10 characters)<input class="field" name="new" type="password" minlength="10" autocomplete="new-password" required></label>
        <div><button class="btn" type="submit">Change password</button></div></form>
    </div>
  </section>

  <section class="setsec" aria-labelledby="s-team"><div class="sec-h"><h2 id="s-team">Members</h2><span class="n">${SET.users.length}</span></div>
    <div class="table-wrap"><table class="t"><tbody>${SET.users.map((u) => `<tr style="cursor:default"><td>${who(u.id) || esc(u.name)}<span class="co__d">${esc(u.email)}</span></td><td class="hide-sm">${u.role === 'admin' ? 'admin' : 'member'}${u.invited ? ' · <span class="chip chip--soon">invite pending</span>' : ''}${u.active ? '' : ' · <span class="chip">disabled</span>'}</td>
      <td class="acts-cell">${isAdmin && u.id !== ME.id ? `${u.invited ? `<button class="btn btn--sm btn--ghost" type="button" data-reinvite="${u.id}">New link</button>` : ''}<button class="btn btn--sm btn--ghost" type="button" data-user-active="${u.id}" data-v="${u.active ? 0 : 1}">${u.active ? 'Disable' : 'Enable'}</button>` : ''}</td></tr>`).join('')}</tbody></table></div>
    ${SET.invite ? `<div class="notice notice--ok"><span>Invite link (valid for 7 days). Send it yourself:<br><code class="mono wrap">${esc(SET.invite)}</code></span><button class="btn btn--sm" type="button" data-copy="${esc(SET.invite)}">Copy</button></div>` : ''}
    ${isAdmin ? `<form class="addrow" id="invform2"><input class="field" name="name" required placeholder="Name" aria-label="Name"><input class="field" name="email" type="email" required placeholder="Login email" aria-label="Email"><button class="btn btn--primary" type="submit">Invite</button></form>` : ''}
  </section>

  <section class="setsec" aria-labelledby="s-tok"><div class="sec-h"><h2 id="s-tok">API tokens</h2><span class="n">${SET.tokens.length}</span><button class="btn btn--sm" style="margin-left:auto" type="button" data-tok-new>New token</button></div>
    <p class="setsec__p">A token lets a script or an AI assistant add prospects, campaigns and events on your behalf. It can't send email; you still send it yourself. Use it with the header <code class="mono">Authorization: Bearer …</code>.</p>
    ${SET.newToken ? `<div class="notice notice--ok"><span>New token, shown only once:<br><code class="mono wrap">${esc(SET.newToken)}</code></span><button class="btn btn--sm" type="button" data-copy="${esc(SET.newToken)}">Copy</button></div>` : ''}
    ${SET.tokens.length ? `<div class="table-wrap"><table class="t"><tbody>${SET.tokens.map((t) => `<tr style="cursor:default"><td>${esc(t.name)}<span class="co__d">created ${esc(String(t.created_at).slice(0, 10))}${t.last_used ? ' · last used ' + esc(String(t.last_used).slice(0, 16)) : ''}</span></td><td class="acts-cell"><button class="btn btn--sm btn--ghost" type="button" data-tok-del="${t.id}">Revoke</button></td></tr>`).join('')}</tbody></table></div>` : ''}
  </section>

  ${isAdmin ? `<section class="setsec" aria-labelledby="s-data"><div class="sec-h"><h2 id="s-data">Data</h2></div>
    <p class="setsec__p">A backup is made automatically every day and kept for 30 days. You can download all data at any time.</p>
    <a class="btn" href="api/export" download>Download all data (JSON)</a></section>` : ''}`);
  SET.newToken = null;
  bindSettings();
}
function mbForm(f) {
  const p = PRESETS[f.preset] || PRESETS.kita;
  return `<form class="mbform" id="mbform" autocomplete="off">
    <div class="seg" role="group" aria-label="Mail provider">${Object.entries(PRESETS).map(([k, v]) => `<button type="button" data-preset="${k}" aria-pressed="${f.preset === k}">${v.l}</button>`).join('')}</div>
    ${f.preset === 'gmail' ? `<p class="notice notice--info"><span>Gmail needs an <strong>app password</strong>, not your normal one: Google Account → Security → 2-Step Verification → App passwords. If you send from another address through Gmail ("Send mail as"), connect the Gmail mailbox where those emails appear in Sent.</span></p>` : ''}
    <div class="mbform__g">
      <label>Label<input class="field" name="label" value="${esc(f.label || '')}" placeholder="e.g. Anna (Gmail)"></label>
      <label>Address you send from<input class="field" name="address" type="email" required value="${esc(f.address || '')}" placeholder="name@company.com"></label>
      <label>IMAP server<input class="field" name="imap_host" required value="${esc(f.imap_host ?? p.host)}"></label>
      <label>Username<input class="field" name="imap_user" value="${esc(f.imap_user || '')}" placeholder="usually the same address"></label>
      <label>${f.id ? 'New password (if changing)' : 'Password'}<input class="field" name="imap_pass" type="password" ${f.id ? '' : 'required'} autocomplete="new-password"></label>
      <label>Daily limit<input class="field" name="daily_limit" type="number" min="1" max="200" value="${esc(f.daily_limit || 20)}"></label>
    </div>
    <p class="gate__err" role="alert" hidden></p>
    <div class="acts"><button class="btn btn--ghost" type="button" data-mb-cancel>Cancel</button><button class="btn btn--primary" type="submit">${f.id ? 'Save and test' : 'Connect and test'}</button></div>
  </form>`;
}
function bindSettings() {
  const on = (id, fn) => { const el = $('#' + id); if (el) el.addEventListener('submit', async (e) => { e.preventDefault(); const b = $('button[type=submit]', el); b.disabled = true; try { await fn(new FormData(el), el); } catch (x) { const er = $('.gate__err', el); if (er) { er.textContent = x.message; er.hidden = false; } else toast(x.message); } b.disabled = false; }); };
  on('profform', async (f) => { const r = await api('users/' + ME.id, { method: 'PATCH', body: { name: f.get('name'), color: f.get('color') } }); ME = { ...ME, name: String(f.get('name')), color: String(f.get('color')) }; USERS[ME.id] = { ...USERS[ME.id], name: ME.name, color: ME.color }; if (r.users) SET.users = r.users; toast('Saved'); renderNav('nustatymai'); });
  on('pwform', async (f, el) => { await api('password', { method: 'POST', body: { old: f.get('old'), new: f.get('new') } }); el.reset(); toast('Password changed'); });
  on('invform2', async (f) => { const r = await api('users', { method: 'POST', body: { name: f.get('name'), email: f.get('email') } }); SET.invite = r.link; const me = await api('me'); USERS = Object.fromEntries(me.users.map((u) => [u.id, u])); renderSettings(); });
  on('mbform', async (f) => {
    const body = Object.fromEntries(['label', 'address', 'imap_host', 'imap_user', 'imap_pass', 'daily_limit'].map((k) => [k, String(f.get(k) || '')]));
    if (!body.imap_user) body.imap_user = body.address;
    const r = await api(SET.mbForm.id ? 'mailboxes/' + SET.mbForm.id : 'mailboxes', { method: SET.mbForm.id ? 'PATCH' : 'POST', body });
    SET.mbForm = null; await loadMailboxes(); renderSettings();
    if (r.test?.ok) { toast('Connected. Checking the last 30 days of email…'); syncNow(); }
    else toast(`Saved, but couldn't connect: ${r.test?.error || 'unknown error'}`);
  });
}
async function teamClick(e, t) {
  const b = (sel) => t.closest(sel);
  let x;
  if (b('[data-logout]')) { await api('logout', { method: 'POST', body: {} }).catch(() => {}); showGate('Logged out.'); return true; }
  if ((x = b('[data-msg]')) && !b('[data-co]')) { openMessage(x.dataset.msg); return true; }
  if ((x = b('[data-mk]'))) { MS.k = x.dataset.mk; history.replaceState(null, '', '#/laiskai' + (MS.k ? '?k=' + MS.k : '')); drawMail(); return true; }
  if (b('[data-mb-new]')) { SET.mbForm = { preset: 'hostinger', imap_host: PRESETS.hostinger.host, address: MAILBOXES.some((m) => m.user_id === ME.id) ? '' : ME.email }; renderSettings(); return true; }
  if (b('[data-mb-cancel]')) { SET.mbForm = null; renderSettings(); return true; }
  if ((x = b('[data-preset]'))) { const fm = $('#mbform'); const cur = fm ? Object.fromEntries(new FormData(fm)) : {}; delete cur.imap_pass; SET.mbForm = { ...SET.mbForm, ...cur, preset: x.dataset.preset, imap_host: PRESETS[x.dataset.preset].host }; renderSettings(); return true; }
  if ((x = b('[data-mb-edit]'))) { const m = MAILBOXES.find((y) => y.id === Number(x.dataset.mbEdit)); SET.mbForm = { ...m, preset: m.imap_host === PRESETS.gmail.host ? 'gmail' : m.imap_host === PRESETS.hostinger.host ? 'hostinger' : 'kita' }; renderSettings(); return true; }
  if ((x = b('[data-mb-del]'))) { const m = MAILBOXES.find((y) => y.id === Number(x.dataset.mbDel)); if (!confirmInline(x, 'Disconnect?')) return true; await api('mailboxes/' + m.id, { method: 'DELETE' }); await loadMailboxes(); renderSettings(); toast(`${m.address} disconnected. Its emails stay in the history.`); return true; }
  if ((x = b('[data-mb-sync]'))) { x.disabled = true; try { const r = await api('sync', { method: 'POST', body: { mailbox: Number(x.dataset.mbSync) } }); const m = r.mailboxes?.[0]; toast(m?.error ? `Error: ${m.error}` : `Checked: ${m?.new || 0} new emails, ${m?.events || 0} events`); await reload(false); await loadMailboxes(); loadStats(); renderSettings(); } catch (y) { toast(y.message); x.disabled = false; } return true; }
  if (b('[data-tok-new]')) { const r = await api('tokens', { method: 'POST', body: { name: 'Claude' } }); SET.newToken = r.token; renderSettings(); return true; }
  if ((x = b('[data-tok-del]'))) { if (!confirmInline(x, 'Sure?')) return true; await api('tokens/' + x.dataset.tokDel, { method: 'DELETE' }); renderSettings(); return true; }
  if ((x = b('[data-reinvite]'))) { const r = await api(`users/${x.dataset.reinvite}/invite`, { method: 'POST', body: {} }); SET.invite = r.link; renderSettings(); return true; }
  if ((x = b('[data-user-active]'))) { if (x.dataset.v === '0' && !confirmInline(x, 'Disable?')) return true; await api('users/' + x.dataset.userActive, { method: 'PATCH', body: { active: x.dataset.v === '1' } }); const me = await api('me'); USERS = Object.fromEntries(me.users.map((u) => [u.id, u])); renderSettings(); return true; }
  return false;
}
/* a second click confirms (no browser dialogs) */
function confirmInline(btn, q) {
  if (btn.dataset.armed) return true;
  const old = btn.textContent; btn.dataset.armed = '1'; btn.textContent = q; btn.classList.add('is-armed');
  setTimeout(() => { if (btn.isConnected) { delete btn.dataset.armed; btn.textContent = old; btn.classList.remove('is-armed'); } }, 3500);
  return false;
}
document.addEventListener('change', (e) => {
  const s = e.target.closest('[data-owner]');
  if (s && drawerCo) {
    const c = CO[drawerCo]; const v = Number(s.value); if (Number(c.owner) === v) return;
    commit([{ op: 'patch', coll: 'companies', id: c.id, set: { owner: v } }], `${c.name}: owner is now ${uName(v)}`, [{ op: 'patch', coll: 'companies', id: c.id, set: { owner: c.owner ?? null } }]);
  }
});
document.addEventListener('keydown', (e) => { if (e.key === 'Enter' && e.target.matches('.mrow[data-msg]')) openMessage(e.target.dataset.msg); });

boot();
})();
