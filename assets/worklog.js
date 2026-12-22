'use strict';
// Work Log screens: My Day, Team, Clients, Performance, Setup, plus the user editor and password change.
// Every button carries data-wl="handler"; no user text ever goes into an inline handler.

const WL = { cfg: null, date: null, day: null, edit: null, tab: 'day', month: null, setup: null, stab: 'people', people: null, perf: null, clients: null, last: {} };
const wlE = s => String(s ?? '').replace(/[&<>"']/g, c => ({ '&': '&amp;', '<': '&lt;', '>': '&gt;', '"': '&quot;', "'": '&#39;' }[c]));
const wlHM = m => { m = Math.round(m || 0); const h = Math.floor(m / 60), r = m % 60; return h && r ? `${h}h ${r}m` : h ? `${h}h` : `${r}m`; };
const wlPct = (a, b) => b ? Math.round(a / b * 100) + '%' : 'N/A';
const wlInr = n => '₹' + Math.round(n).toLocaleString('en-IN');
const wlShift = (d, n) => { const x = new Date(d + 'T00:00:00Z'); x.setUTCDate(x.getUTCDate() + n); return x.toISOString().slice(0, 10); };
const wlNice = d => new Date(d + 'T00:00:00Z').toLocaleDateString('en-IN', { weekday: 'short', day: 'numeric', month: 'short', timeZone: 'UTC' });
const wl$ = id => document.getElementById(id);
const WL_STATE = { draft: ['Draft', 'gray'], submitted: ['Submitted', 'blue'], reviewed: ['Approved', 'green'], returned: ['Returned', 'red'] };
const WL_STATUS = { completed: ['Completed', 'green'], in_progress: ['In progress', 'blue'], blocked: ['Blocked', 'red'] };
const wlBadge = ([t, c]) => `<span class="wl-badge ${c}">${t}</span>`;
const wlOpts = (list, sel, empty) => (empty !== undefined ? `<option value="">${wlE(empty)}</option>` : '') + list.map(([v, t]) => `<option value="${wlE(v)}"${String(v) === String(sel ?? '') ? ' selected' : ''}>${wlE(t)}</option>`).join('');
const wlStat = (v, l, sub = '') => `<div class="wl-stat"><div class="wl-stat-v">${v}</div><div class="wl-stat-l">${l}</div>${sub ? `<div class="wl-stat-s">${sub}</div>` : ''}</div>`;
const wlEmpty = (t, s = '') => `<div class="empty"><div class="empty-title">${t}</div><div class="empty-sub">${s}</div></div>`;
const wlHead = (t, s, right = '') => `<div class="page-hd wl-hd"><div><div class="page-title">${t}</div><div class="page-sub">${s}</div></div><div class="wl-tools">${right}</div></div>`;
const wlTabs = (tabs, cur, h) => `<div class="bgt-tabs">${tabs.map(([k, t]) => `<button class="bgt-tab${k === cur ? ' active' : ''}" data-wl="${h}" data-v="${k}">${t}</button>`).join('')}</div>`;
const wlTable = (heads, rows, empty) => rows.length ? `<div class="card wl-tablecard"><table class="admin-table"><thead><tr>${heads.map(h => `<th>${h}</th>`).join('')}</tr></thead><tbody>${rows.join('')}</tbody></table></div>` : wlEmpty(empty);
// The kind of work, asked once per entry in every role.
const WL_KIND = { new: ['New', 'Made from scratch'], variation: ['Variation', 'Improved or another version'], redo: ['Redo', 'Not approved, doing it again'] };
const wlKindTag = l => !l.kind || l.kind === 'new' ? '' : ` ${wlBadge([WL_KIND[l.kind][0], l.kind === 'redo' ? 'amber' : 'blue'])}`;
const wlExtra = o => [o.variations ? `${o.variations} variation${o.variations > 1 ? 's' : ''}` : '', o.redos ? `${o.redos} redone` : ''].filter(Boolean).join(', ');
const wlOut = list => list.length ? list.map(o => `<span class="wl-out"><b>${o.qty}</b> ${wlE(o.unit)}<small>${wlE(o.category)}${wlExtra(o) ? ` · plus ${wlExtra(o)}` : ''}</small></span>`).join('') : '<span class="wl-dim">None yet</span>';

async function wlTry(fn, btn) {
  if (btn) btn.disabled = true;
  try { return await fn(); } catch (e) { showToast(e.message, 'error'); return undefined; } finally { if (btn) btn.disabled = false; }
}
async function wlConfig(force) { if (!WL.cfg || force) WL.cfg = await api('/api/worklog/config'); if (!WL.date) WL.date = WL.cfg.today; return WL.cfg; }
async function wlPage(id, fn) {
  const el = wl$('page-' + id); if (!el.innerHTML) el.innerHTML = '<div class="wl-dim" style="padding:24px">Loading…</div>';
  try { await wlConfig(); await fn(el); } catch (e) { el.innerHTML = wlEmpty('Could not load this page', wlE(e.message)); }
}

// ── My Day ───────────────────────────────────────────────────
function initWorklog() { return wlPage('worklog', async el => {
  if (!WL.cfg.profile) { el.innerHTML = wlHead('My Work', 'Record your time and output') + wlEmpty('Your work profile is not set up', WL.cfg.perms.setup ? 'You can still use Team, Clients, Performance and Setup. To log your own work, add your job role in Setup.' : 'Ask an admin to add your job role.'); return; }
  await ({ day: wlRenderDay, sheet: wlRenderSheet, results: wlRenderResults }[WL.tab])(el);
}); }

async function wlRenderDay(el) {
  const t0 = WL.cfg.today, mon = wlShift(t0, -((new Date(t0 + 'T00:00:00Z').getUTCDay() + 6) % 7));
  const [d0, wk] = await Promise.all([api(`/api/worklog/day?date=${WL.date}`), api(`/api/worklog/range?from=${mon}&to=${t0}`)]), d = WL.day = d0, p = WL.cfg.profile;
  const total = d.logs.reduce((a, l) => a + +l.minutes, 0), ret = d.events.find(e => e.action === 'return' || e.action === 'reopen');
  el.innerHTML = wlHead('My Work', `${wlE(CU.name)} · ${wlE(p.role_label)}${p.pod ? ' · ' + wlE(p.pod) : ''}`,
    `<button class="btn icon sm" data-wl="shift" data-v="-1" aria-label="Previous day">‹</button><input type="date" class="wl-in" id="wl-date" max="${WL.cfg.today}" value="${WL.date}" aria-label="Work date"><button class="btn icon sm" data-wl="shift" data-v="1" aria-label="Next day" ${WL.date >= WL.cfg.today ? 'disabled' : ''}>›</button>`)
    + wlTabs(WL_MYTABS, 'day', 'tab')
    + (d.pending.some(x => x !== WL.date) ? `<div class="wl-note"><b>Not submitted yet:</b> ${d.pending.filter(x => x !== WL.date).map(x => `<button class="wl-chip" data-wl="openday" data-v="${x}">${wlNice(x)}</button>`).join(' ')}</div>` : '')
    + (d.state === 'returned' && ret ? `<div class="wl-note red"><b>Returned by ${wlE(ret.actor_name)}:</b> ${wlE(ret.reason)}</div>` : '')
    + `<div class="wl-stats">${wlStat(wlHM(total), 'Logged', d.expected ? `of ${wlHM(d.expected)}` : 'day off, extra work counts')}${wlStat(d.logs.filter(l => l.status === 'completed').length, 'Completed entries')}${wlStat(wlBadge(WL_STATE[d.state]), 'Day status')}${wlStat(wlHM(wk.stats.logged), 'This week', `of ${wlHM(wk.stats.available)}`)}</div>`
    + (d.editable ? `<form class="card wl-form" id="wl-form" autocomplete="off"></form>` : `<div class="wl-note">${['submitted', 'reviewed'].includes(d.state) ? d.state === 'reviewed' ? 'Your lead approved this day.' : 'This day is submitted and waiting for your lead. Ask them to return it if something is wrong.' : 'This day is closed for editing. Ask your reviewer to reopen it.'}</div>`)
    + (d.logs.length ? `<div class="wl-list">${d.logs.map(l => wlEntryRow(l, d.editable)).join('')}</div>` : wlEmpty('Nothing logged for this day', d.editable ? 'Add your first entry above.' : ''))
    + (d.editable && d.logs.length ? `<div class="wl-submit"><button class="btn primary" data-wl="submit">Submit day</button></div>` : '');
  if (d.editable) wlForm();
}
const wlEntryRow = (l, edit) => `<div class="wl-entry"><div class="wl-entry-main"><div class="wl-entry-t">${wlE(l.description)}${wlKindTag(l)}</div>
  <div class="wl-dim">${wlE(l.brand_name)} · ${wlE(l.category_name)}${/^https?:\/\//i.test(l.evidence_url) ? ` · <a href="${wlE(l.evidence_url)}" target="_blank" rel="noopener noreferrer">Link</a>` : ''}</div></div>
  <div class="wl-entry-n"><b>${wlHM(l.approved_minutes ?? l.minutes)}</b><span class="wl-dim">${l.approved_minutes !== null && +l.approved_minutes !== +l.minutes ? `logged ${wlHM(l.minutes)} · ` : ''}${l.unit_id ? `${l.qty} ${wlE(l.unit_label)}` : 'Time only'}</span></div>${l.approved_minutes === null ? wlBadge(WL_STATUS[l.status]) : `<div>${wlResult(l)}</div>`}
  ${edit ? `<div class="wl-entry-a"><button class="btn sm" data-wl="edit" data-id="${l.id}">Edit</button><button class="btn sm" data-wl="dup" data-id="${l.id}">Duplicate</button><button class="btn sm danger" data-wl="del" data-id="${l.id}">Delete</button></div>` : ''}</div>`;

const wlGroup = (t, list, sel) => list.length ? `<optgroup label="${wlE(t)}">${wlOpts(list.map(b => [b.id, b.name]), sel)}</optgroup>` : '';
const WL_EG = { graphic: 'e.g. New Year sale ad, 3 sizes', video: 'e.g. New Year reel, 30 sec', leadgen_video: 'e.g. Property tour ad, 30 sec', pb_video: 'e.g. Founder story reel', content: 'e.g. Script for the New Year reel', tech: 'e.g. Product page speed fix', camera: 'e.g. Product shoot, 12 items' };
function wlForm(v) {
  const f = wl$('wl-form'), c = WL.cfg, e = WL.edit; v = v || e || { ctx: WL.last.ctx, category_id: WL.last.cat, status: 'completed' };
  const ctx = v.ctx ?? (v.context_type === 'client' ? v.brand_id : v.context_type);
  const own = c.categories.filter(x => x.job_role !== '*'), sh = c.categories.filter(x => x.job_role === '*'), m = +v.minutes || 0;
  const rec = e ? [] : WL.day.recent.filter(r => c.categories.some(x => x.id === r.category_id) && (r.context_type !== 'client' || c.clients.some(b => b.id === r.brand_id))); WL.recent = rec;
  f.innerHTML = `${rec.length ? `<div class="wl-recent"><span class="wl-dim">Same work as before? Tap it:</span><div class="wl-chips">${rec.map((r, i) => `<button type="button" class="wl-chip" data-wl="recent" data-v="${i}">${wlE(r.description.length > 34 ? r.description.slice(0, 33) + '…' : r.description)}<small> ${wlE(r.brand_name)}</small></button>`).join('')}</div></div>` : ''}<div class="wl-grid">
    <div class="field"><label for="wl-ctx">Client</label><select id="wl-ctx" required><option value="">Choose…</option>${wlGroup('My clients', c.clients.filter(b => b.mine), ctx)}${wlOpts([['internal', 'Internal'], ...(c.new_business ? [['new_business', 'New Business']] : [])], ctx)}${wlGroup('Other clients (helping out)', c.clients.filter(b => !b.mine), ctx)}${e && e.context_type === 'client' && !c.clients.some(b => b.id === e.brand_id) ? wlGroup('Inactive', [{ id: e.brand_id, name: e.brand_name }], ctx) : ''}</select></div>
    <div class="field"><label for="wl-cat">Work category</label><select id="wl-cat" required><option value="">Choose…</option><optgroup label="${wlE(c.profile.role_label)}">${wlOpts(own.map(x => [x.id, x.name]), v.category_id)}</optgroup><optgroup label="Everyone">${wlOpts(sh.map(x => [x.id, x.name]), v.category_id)}</optgroup></select></div>
    <fieldset class="field wl-wide wl-kinds" id="wl-kinds"><legend>Type of work</legend>${Object.entries(WL_KIND).map(([k, [n, h]]) => `<label class="wl-kind"><input type="radio" name="wl-k" value="${k}" ${(v.kind === undefined ? 'new' : v.kind) === k ? 'checked' : ''}><span><b>${n}</b><small>${h}</small></span></label>`).join('')}</fieldset>
    <div class="field wl-wide"><label for="wl-desc">What did you do?</label><input id="wl-desc" maxlength="250" required placeholder="${WL_EG[c.profile.job_role] || 'e.g. New Year campaign plan'}" value="${wlE(v.description)}"></div>
    <div class="field"><label for="wl-h">Time spent</label><div class="wl-time"><input id="wl-h" type="number" min="0" max="24" placeholder="0" value="${m ? Math.floor(m / 60) : ''}" aria-label="Hours"><span>h</span><input id="wl-m" type="number" min="0" max="59" placeholder="0" value="${m ? m % 60 : ''}" aria-label="Minutes"><span>m</span></div>
      <div class="wl-chips">${[15, 30, 60, 120].map(x => `<button type="button" class="wl-chip" data-wl="mins" data-v="${x}">${wlHM(x)}</button>`).join('')}</div></div>
    <div class="field" id="wl-qtybox"></div>
    <div class="field"><label for="wl-st">Status</label><select id="wl-st">${wlOpts(Object.entries(WL_STATUS).map(([k, x]) => [k, x[0]]), v.status || 'completed')}</select></div></div>
    <details${v.evidence_url ? ' open' : ''}><summary>More details</summary><div class="field"><label for="wl-url">Link to the work (optional)</label><input id="wl-url" type="url" placeholder="https://" value="${wlE(v.evidence_url)}"></div></details>
    <div class="wl-err" id="wl-err" role="alert"></div>
    <div class="wl-actions"><button class="btn primary" type="submit">${e ? 'Save changes' : 'Add work log'}</button>${e ? '<button class="btn" type="button" data-wl="canceledit">Cancel</button>' : ''}</div>`;
  wlQty(v.unit_id, v.qty); WL.key = crypto.randomUUID ? crypto.randomUUID() : String(Date.now()) + Math.random();
}
function wlQty(unit, qty) {
  const c = WL.cfg.categories.find(x => x.id === wl$('wl-cat').value), box = wl$('wl-qtybox'); wl$('wl-kinds').hidden = !c || !!+c.time_only;
  if (!c || c.time_only) { box.innerHTML = c ? '<label>Output</label><div class="wl-dim" style="padding-top:12px">Time only for this category</div>' : ''; return; }
  box.innerHTML = `<label for="wl-qty">Finished output</label><div class="wl-time"><input id="wl-qty" type="number" min="0" step="1" value="${qty ?? (wl$('wl-st')?.value === 'completed' ? 1 : 0)}">${c.units.length > 1 ? `<select id="wl-unit" aria-label="Output unit">${wlOpts(c.units.map(u => [u.id, u.label]), unit)}</select>` : `<span>${wlE(c.units[0]?.label)}</span><input type="hidden" id="wl-unit" value="${wlE(c.units[0]?.id)}">`}</div>`;
}
async function wlSave(btn) {
  const ctx = wl$('wl-ctx').value, client = !['internal', 'new_business'].includes(ctx), err = wl$('wl-err'); err.textContent = '';
  const b = { date: WL.date, context: client ? 'client' : ctx, brand_id: client ? ctx : null, category_id: wl$('wl-cat').value, description: wl$('wl-desc').value, minutes: (+wl$('wl-h').value || 0) * 60 + (+wl$('wl-m').value || 0),
    unit_id: wl$('wl-unit')?.value || null, qty: wl$('wl-qty') ? +wl$('wl-qty').value : null, status: wl$('wl-st').value, evidence_url: wl$('wl-url').value, client_key: WL.key };
  if (!wl$('wl-kinds').hidden) { b.kind = document.querySelector('[name=wl-k]:checked')?.value; if (!b.kind) { err.textContent = 'Choose New, Variation or Redo'; return; } }
  btn.disabled = true;
  try {
    if (WL.edit) await api('PUT', '/api/worklog/log/' + WL.edit.id, { ...b, version: +WL.edit.version }); else await api('POST', '/api/worklog/log', b);
    WL.last = { ctx, cat: b.category_id }; WL.edit = null; await initWorklog(); wl$('wl-desc')?.focus();
  } catch (e) { err.textContent = e.message; btn.disabled = false; }   // keeps what was typed
}

async function wlRenderSheet(el) {
  WL.month = WL.month || WL.cfg.today.slice(0, 7);
  const [y, m] = WL.month.split('-').map(Number), from = WL.month + '-01', to = `${WL.month}-${String(new Date(Date.UTC(y, m, 0)).getUTCDate()).padStart(2, '0')}`;
  const r = await api(`/api/worklog/range?from=${from}&to=${to}`), s = r.stats, pad = (new Date(from + 'T00:00:00Z').getUTCDay() + 6) % 7;
  el.innerHTML = wlHead('My Work', 'Your month at a glance', `<input type="month" class="wl-in" id="wl-month" max="${WL.cfg.today.slice(0, 7)}" value="${WL.month}" aria-label="Month">`) + wlTabs(WL_MYTABS, 'sheet', 'tab')
    + `<div class="wl-stats">${wlStat(wlHM(s.logged), 'Logged', `of ${wlHM(s.available)} available`)}${wlStat(wlPct(s.client, s.logged), 'On client work')}${wlStat(`${s.submitted_days}/${s.due_days}`, 'Days submitted')}${wlStat(s.missing.length, 'Missing days')}</div>
    <div class="card"><div class="wl-cal">${['Mon', 'Tue', 'Wed', 'Thu', 'Fri', 'Sat', 'Sun'].map(x => `<div class="wl-cal-h">${x}</div>`).join('')}${'<div></div>'.repeat(pad)}${r.days.map(d => `<button class="wl-cal-d ${d.state || (s.missing.includes(d.date) ? 'missing' : '')} ${d.expected ? '' : 'off'}" data-wl="openday" data-v="${d.date}" ${d.date > WL.cfg.today ? 'disabled' : ''}><b>${+d.date.slice(8)}</b><span>${d.minutes ? wlHM(d.minutes) : d.expected ? '' : 'Off'}</span><small>${d.state ? WL_STATE[d.state][0] : s.missing.includes(d.date) ? 'Missing' : ''}</small></button>`).join('')}</div></div>
    <div class="card"><div class="wl-h">What you finished</div>${wlOut(s.output)}</div>${Object.keys(s.by_client).length ? `<div class="card" style="margin-top:16px"><div class="wl-h">Where your time went</div>${wlBars(s.by_client)}</div>` : ''}`;
}

const wlBars = o => { const e = Object.entries(o), mx = Math.max(1, ...e.map(i => i[1])); return e.map(([n, v]) => `<div class="wl-row"><span>${wlE(n)}</span><div class="wl-bar"><i style="width:${v / mx * 100}%"></i></div><b>${wlHM(v)}</b></div>`).join(''); };

// ── Date range used by Team and Clients ──────────────────────
function wlRangeOf(k) { const t = WL.cfg.today; WL[k + 'R'] = WL[k + 'R'] || [wlShift(t, -((new Date(t + 'T00:00:00Z').getUTCDay() + 6) % 7)), t]; return WL[k + 'R']; }
const wlRangeUi = (k, extra = '') => { const [f, t] = wlRangeOf(k); return `<input type="date" class="wl-in" data-range="${k}" data-i="0" value="${f}" aria-label="From"><span class="wl-dim">to</span><input type="date" class="wl-in" data-range="${k}" data-i="1" value="${t}" aria-label="To">${extra}<button class="btn sm" data-wl="csv" data-v="${k}">Export CSV</button>`; };

// ── Team ─────────────────────────────────────────────────────
function initWlTeam() { return wlPage('wl_team', async el => {
  const [f, t] = wlRangeOf('team'), r = WL.teamData = await api(`/api/worklog/team?from=${f}&to=${t}`);
  const groups = [...new Set(r.rows.map(x => x.pod || x.team))], g = WL.teamG || '', rows = r.rows.filter(x => !g || (x.pod || x.team) === g);
  const sum = k => rows.reduce((a, x) => a + x[k], 0);
  el.innerHTML = wlHead('Team', 'Who did what, and what needs your attention. Totals include drafts.', `<select class="wl-in" id="wl-teamg" aria-label="Pod or team">${wlOpts(groups.map(x => [x, x]), g, 'All pods and teams')}</select>` + wlRangeUi('team'))
    + `<div class="wl-stats">${wlStat(wlPct(sum('logged'), sum('available')), 'Time logged', `${wlHM(sum('logged'))} of ${wlHM(sum('available'))}`)}${wlStat(wlPct(sum('client'), sum('available')), 'Client utilisation')}${wlStat(wlPct(sum('submitted_days'), sum('due_days')), 'Days submitted')}${wlStat(r.queue.length, 'Waiting for your approval')}${wlStat(sum('blocked'), 'Blocked entries')}</div>`
    + (r.detected.length ? `<div class="wl-note"><b>Counted as days off</b> because most of the team did not log: ${r.detected.map(x => `${wlNice(x.date)} (${x.logged} of ${x.expected} logged)`).join(', ')}.${WL.cfg.perms.setup ? ' You can change this in Setup > Working days.' : ''}</div>` : '')
    + (r.queue.length ? `<div class="wl-h">Waiting for your approval</div>` + wlTable(['Person', 'Day', 'Logged', 'Entries', ''], r.queue.map(q => `<tr><td><b>${wlE(q.name)}</b>${q.escalated ? '<div class="wl-dim">Not approved by their lead yet</div>' : ''}</td><td>${wlNice(q.work_date)}</td><td>${wlHM(q.minutes)} <span class="wl-dim">of ${wlHM(q.expected_minutes)}</span></td><td>${q.entries}${+q.blocked ? ` ${wlBadge([q.blocked + ' blocked', 'red'])}` : ''}</td><td><button class="btn sm primary" data-wl="openrev" data-id="${q.user_id}" data-v="${q.work_date}">Review</button></td></tr>`), '') : '')
    + `<div class="wl-h">People</div>` + wlTable(['Person', 'Time', 'On clients', 'Submitted', 'Missing days', 'Output'], rows.map(x => `<tr><td><b>${wlE(x.name)}</b><div class="wl-dim">${wlE(x.role_label)}${x.pod ? ' · ' + wlE(x.pod) : ''}</div></td><td>${wlPct(x.logged, x.available)}<div class="wl-dim">${wlHM(x.logged)} of ${wlHM(x.available)}${x.offday ? `<br>${wlHM(x.offday)} on days off` : ''}</div></td><td>${wlPct(x.client, x.available)}</td><td>${x.submitted_days}/${x.due_days}</td>
      <td>${x.missing.slice(-5).map(d => `<button class="wl-chip red" data-wl="openrev" data-id="${x.user_id}" data-v="${d}">${+d.slice(8)} ${wlNice(d).split(' ').pop()}</button>`).join('') || '<span class="wl-dim">None</span>'}${x.missing.length > 5 ? ` <span class="wl-dim">+${x.missing.length - 5}</span>` : ''}</td><td>${wlOut(x.output)}</td></tr>`), 'No team members yet')
    + (r.blocked.length ? `<div class="wl-h">Blocked work</div>` + wlTable(['Person', 'Day', 'Client', 'Work'], r.blocked.map(b => `<tr><td>${wlE(b.name)}</td><td>${wlNice(b.work_date)}</td><td>${wlE(b.brand_name)}</td><td>${wlE(b.description)}<div class="wl-dim">${wlE(b.category_name)}</div></td></tr>`), '') : '');
}); }
async function wlOpenReview(uid, date) {
  const d = WL.rev = await api(`/api/worklog/day?date=${date}&user_id=${encodeURIComponent(uid)}`), tot = d.logs.reduce((a, l) => a + +l.minutes, 0);
  const acts = !d.can_review ? '' : d.state === 'submitted' ? '<button class="btn danger" data-wl="rev" data-v="return">Return with reason</button><button class="btn primary" data-wl="rev" data-v="review">Approve work and time</button>' : d.state === 'returned' ? '' : `<button class="btn" data-wl="rev" data-v="reopen">${d.state === 'reviewed' ? 'Reopen' : 'Open for logging'}</button>`;
  const leave = !d.can_review ? '' : d.on_leave ? '<button class="btn" data-wl="rev" data-v="unleave">Remove leave</button>' : ['draft', 'returned'].includes(d.state) && !d.logs.length ? '<button class="btn" data-wl="rev" data-v="leave">Mark as leave</button>' : '';
  wlModal(`${wlE(d.name)} · ${wlNice(date)}`, `<div class="wl-dim" style="margin-bottom:12px">${d.on_leave ? wlBadge(['On leave', 'blue']) : wlBadge(WL_STATE[d.state])} ${wlHM(tot)} of ${wlHM(d.expected)}</div>${d.logs.length ? d.logs.map(l => d.can_review && d.state === 'submitted' ? wlApproveRow(l) : wlEntryRow(l, false)).join('') : wlEmpty('Nothing logged')}
    ${d.events.length ? `<details><summary>History</summary>${d.events.map(e => `<div class="wl-dim">${wlE(e.actor_name)}: ${wlE(e.action)}${e.reason ? ` (${wlE(e.reason)})` : ''}</div>`).join('')}</details>` : ''}
    ${acts && d.state !== 'submitted' ? '' : ''}${acts ? `<div class="field" style="margin-top:14px"><label for="wl-reason">Reason (needed to return or reopen)</label><input id="wl-reason" maxlength="500"></div>` : ''}<div class="wl-err" id="wl-merr" role="alert"></div>`, leave + acts, true);
}

// ── Clients ──────────────────────────────────────────────────
function initWlClients() { return wlPage('wl_clients', async el => {
  const [f, t] = wlRangeOf('clients'), inc = WL.inc || 'final', r = WL.clients = await api(`/api/worklog/clients?from=${f}&to=${t}&include=${inc}`);
  const cl = r.rows.filter(x => x.client), tot = r.rows.reduce((a, x) => a + x.minutes, 0), ctot = cl.reduce((a, x) => a + x.minutes, 0), max = Math.max(1, ...r.rows.map(x => x.minutes));
  const unc = r.cost ? r.rows.reduce((a, x) => a + x.uncosted, 0) : 0;
  el.innerHTML = wlHead('Clients', 'Time and output per client', `<select class="wl-in" id="wl-inc" aria-label="Days to include">${wlOpts([['final', 'Submitted days only'], ['all', 'Include drafts']], inc)}</select>` + wlRangeUi('clients'))
    + `<div class="wl-stats">${wlStat(wlHM(ctot), 'Client time', `${cl.length} client${cl.length === 1 ? '' : 's'}`)}${wlStat(wlHM(tot - ctot), 'Internal and new business')}${r.cost ? wlStat(wlInr(r.rows.reduce((a, x) => a + x.cost, 0)), 'Labour cost') : ''}</div>`
    + (unc ? `<div class="wl-note">${wlHM(unc)} of this time has no hourly cost set, so labour cost is understated. Add hourly costs in Setup.</div>` : '')
    + wlTable(['Client', 'Time', 'Output', ...(r.cost ? ['Labour cost', 'Retainer less labour'] : [])], r.rows.map(x => `<tr class="wl-click" data-wl="client" data-v="${wlE(x.key)}" tabindex="0"><td><b>${wlE(x.name)}</b><div class="wl-dim">${wlE(x.pod)}</div></td><td style="min-width:160px">${wlHM(x.minutes)}<div class="wl-bar"><i style="width:${x.minutes / max * 100}%"></i></div></td><td>${Object.entries(x.output).slice(0, 4).map(([n, q]) => `<span class="wl-out"><b>${q}</b> ${wlE(n.split(' · ')[1])}<small>${wlE(n.split(' · ')[0])}</small></span>`).join('') || '<span class="wl-dim">None yet</span>'}</td>
      ${r.cost ? `<td>${x.uncosted === x.minutes ? '<span class="wl-dim">No cost set</span>' : wlInr(x.cost) + (x.uncosted ? '<div class="wl-dim">partial</div>' : '')}</td><td>${x.retainer === null || x.uncosted ? `<span class="wl-dim">${!x.client ? '' : x.retainer === null ? 'No retainer set' : 'Costs incomplete'}</span>` : `<b class="${x.retainer - x.cost < 0 ? 'wl-neg' : ''}">${wlInr(x.retainer - x.cost)}</b><div class="wl-dim">of ${wlInr(x.retainer)}</div>`}</td>` : ''}</tr>`), 'No time logged in these dates')
    + (r.cost ? '<div class="wl-dim">The retainer is spread evenly over the days chosen. This is before ad tools, freelancers and overheads, so it is not net profit.</div>' : '')
    + (r.brands ? wlBrandSwitch(r.brands) : '');
}); }
function wlBrandSwitch(list) {
  const off = list.filter(b => !+b.active), row = b => `<div class="wl-brand"><div><b>${wlE(b.name)}</b>${+b.active ? '' : `<div class="wl-dim">Inactive${b.inactive_at ? ` since ${wlNice(b.inactive_at.slice(0, 10))}` : ''}${b.inactive_by ? `, by ${wlE(b.inactive_by)}` : ''}</div>`}</div><button class="btn sm" data-wl="brandask" data-v="${b.id}">${+b.active ? 'Make inactive' : 'Make active'}</button></div>`;
  return `<div class="card" style="margin-top:16px"><div class="wl-h">Brands we work with</div><p class="wl-dim">Has a brand left? Make it inactive and nobody can log work for it.</p><div class="wl-brands">${list.filter(b => +b.active).map(row).join('') || '<div class="wl-dim">No active brands</div>'}</div>
    ${off.length ? `<div class="wl-h">Inactive brands</div><div class="wl-brands">${off.map(row).join('')}</div>` : ''}</div>`;
}
function wlBrandAsk(id) {
  const b = WL.sw = WL.clients.brands.find(x => x.id === id), on = !+b.active;
  wlModal(on ? `Make ${wlE(b.name)} active again?` : `Make ${wlE(b.name)} inactive?`, `<p>${on ? 'People can log work for it again, and it comes back in Budget, Reports, Strategy and POA with everything it had.' : 'Nobody can log work for it, it leaves Budget, Reports, Strategy and POA, and its numbers stop filling in.'}</p>${on ? '' : '<p class="wl-dim">Past work, budgets and reports are kept. You can make it active again at any time.</p>'}<div class="wl-err" id="wl-merr" role="alert"></div>`, `<button class="btn ${on ? 'primary' : 'danger'}" data-wl="brandset">${on ? 'Make active' : 'Make inactive'}</button>`);
}
function wlClientDetail(key) {
  const x = WL.clients.rows.find(r => r.key === key); if (!x) return;
  const part = (t, o, f) => { const e = Object.entries(o), mx = Math.max(1, ...e.map(i => i[1])); return e.length ? `<div class="wl-h">${t}</div>${e.map(([n, v]) => `<div class="wl-row"><span>${wlE(n)}</span><div class="wl-bar"><i style="width:${f ? v / mx * 100 : 0}%"></i></div><b>${f ? wlHM(v) : v}</b></div>`).join('')}` : ''; };
  wlModal(wlE(x.name), `<div class="wl-dim">${wlHM(x.minutes)} total${x.variation ? ` · ${wlHM(x.variation)} on variations` : ''}${x.rework ? ` · ${wlHM(x.rework)} on redos${x.redo_own ? `, ${wlHM(x.redo_own)} of it our mistake` : ''}` : ''}</div>` + part('By person', x.people, 1) + part('By role', x.roles, 1) + part('By category', x.categories, 1) + (Object.keys(x.weeks).length > 1 ? part('Week by week', Object.fromEntries(Object.entries(x.weeks).map(([d, m]) => ['Week of ' + wlNice(d), m])), 1) : '') + part('Output', x.output, 0), '', true);
}

// ── Performance: teams > one team > one person ───────────────
// The Pod Lead rates, the Growth Head confirms, the Founder decides (months only).
const WL_DEC = { '': 'Not decided', incentive: 'Incentive', raise: 'Raise', hold: 'Hold', support: 'Support plan' };
const WL_LEVEL = { above: ['Above', 'green'], meets: ['On target', 'blue'], below: ['Below', 'red'], none: ['No data', 'gray'] };
const WL_STAGE = { draft: ['Draft', 'gray'], rated: ['Waiting for Growth Head', 'amber'], confirmed: ['Confirmed', 'green'], sent_back: ['Sent back', 'red'] };
const WL_AREA = { output: 'Output', quality: 'Quality', reliability: 'Reliability', kpi: 'Role KPIs', results: 'Client results', delivery: 'Delivery', balance: 'Workload balance' };
const WL_AREA_HELP = { output: 'Approved output against target', quality: 'Work accepted the first time', reliability: 'Days submitted and work on time, whichever is lower', kpi: 'Actual against target', results: 'Sales against target, plus results you enter', delivery: 'Output and on-time work, whichever is lower', balance: 'People with 60% to 110% of their hours logged' };
const wlLevel = a => !a || a.status === 'none' ? '<span class="wl-dim">No data</span>' : `${wlBadge(WL_LEVEL[a.status])}<div class="wl-dim">${a.value}%</div>`;
const wlIso = d => { const x = new Date(d + 'T00:00:00Z'); x.setUTCDate(x.getUTCDate() + 4 - (x.getUTCDay() || 7)); const y = x.getUTCFullYear(); return `${y}-W${String(Math.ceil(((x - Date.UTC(y, 0, 1)) / 864e5 + 1) / 7)).padStart(2, '0')}`; };
const wlMonday = k => { const [y, w] = k.split('-W').map(Number), j = new Date(Date.UTC(y, 0, 4)); j.setUTCDate(j.getUTCDate() - ((j.getUTCDay() + 6) % 7) + (w - 1) * 7); return j.toISOString().slice(0, 10); };
const wlKeyOf = (type, d) => type === 'week' ? wlIso(d) : type === 'month' ? d.slice(0, 7) : `${d.slice(0, 4)}-Q${Math.ceil(+d.slice(5, 7) / 3)}`;
function wlKeyName(k) {
  if (k.includes('W')) { const m = wlMonday(k); return `${wlNice(m).split(', ')[1]} – ${wlNice(wlShift(m, 6)).split(', ')[1]} ${wlShift(m, 6).slice(0, 4)}`; }
  if (k.includes('Q')) return `${k.slice(5)} ${k.slice(0, 4)}`;
  return new Date(k + '-01T00:00:00Z').toLocaleDateString('en-IN', { month: 'long', year: 'numeric', timeZone: 'UTC' });
}
const wlPQ = () => WL.pt === 'custom' ? `from=${WL.pr[0]}&to=${WL.pr[1]}` : `period=${WL.pk}`;
const wlDelta = (now, was) => !was || WL.perf.to >= WL.cfg.today ? '' : `<div class="wl-dim">${now >= was ? '+' : '−'}${Math.abs(Math.round((now - was) / was * 100))}% on last period</div>`;
const wlRating = c => c && c.quality ? `${c.quality} / ${c.results} / ${c.teamwork}` : '<span class="wl-dim">Not rated</span>';
const wlFlags = f => f.length ? f.map(x => `<span class="wl-flag">${wlE(x)}</span>`).join('') : '<span class="wl-dim">Nothing</span>';

function initWlPerf() { return wlPage('wl_perf', async el => {
  WL.pt = WL.pt || 'week'; WL.pk = WL.pk || wlKeyOf('week', WL.cfg.today); WL.pr = WL.pr || [wlShift(WL.cfg.today, -13), WL.cfg.today];
  const r = WL.perf = await api('/api/worklog/overview?' + wlPQ()), known = new Set(r.teams.map(t => t.name)), solo = r.people.filter(p => !known.has(p.team));
  let v = WL.pv; if (v && !(v.startsWith('t:') ? r.teams : r.people).some(x => x.subject === v)) v = null;
  if (!v && r.teams.length === 1 && !solo.length) v = r.teams[0].subject;
  WL.pv = v; const x = v && (v.startsWith('t:') ? r.teams : r.people).find(i => i.subject === v), team = x && v.startsWith('u:') && r.teams.find(t => t.name === x.team);
  const crumbs = [r.teams.length > 1 || solo.length ? ['', 'All teams'] : null, team ? [team.subject, team.name] : null, x ? [null, x.name] : null].filter(Boolean);
  const nav = WL.pt === 'custom' ? `<input type="date" class="wl-in" id="wl-pf" value="${WL.pr[0]}" max="${WL.cfg.today}" aria-label="From"><span class="wl-dim">to</span><input type="date" class="wl-in" id="wl-pto" value="${WL.pr[1]}" max="${WL.cfg.today}" aria-label="To">`
    : `<button class="btn icon sm" data-wl="pshift" data-v="-1" aria-label="Previous period">‹</button><b class="wl-pname">${wlKeyName(WL.pk)}</b><button class="btn icon sm" data-wl="pshift" data-v="1" aria-label="Next period" ${WL.pk >= wlKeyOf(WL.pt, WL.cfg.today) ? 'disabled' : ''}>›</button>`;
  const head = wlHead('Performance', 'Only work and time the lead has approved counts here.', `<select class="wl-in" id="wl-ptype" aria-label="Period">${wlOpts([['week', 'Weekly'], ['month', 'Monthly'], ['quarter', 'Quarterly'], ['custom', 'Custom dates']], WL.pt)}</select>${nav}`)
    + (crumbs.length > 1 ? `<nav class="wl-crumbs" aria-label="Level">${crumbs.map(([s, n]) => s === null || s === v ? `<b>${wlE(n)}</b>` : `<button data-wl="pview" data-v="${wlE(s)}">${wlE(n)}</button>`).join('<span>›</span>')}</nav>` : '');
  if (!x) { el.innerHTML = head + wlTodo(r) + wlTeamsTable(r.teams) + (solo.length ? `<div class="wl-h">People</div>` + wlPeopleTable(solo) : ''); if (!r.teams.length && !solo.length) el.innerHTML = head + wlEmpty('No one to evaluate yet', 'People appear here once they are added to your team.'); return; }
  const d = WL.pd = await api(`/api/worklog/evaldetail?subject=${encodeURIComponent(v)}&${wlPQ()}`);
  el.innerHTML = head + (v.startsWith('t:') ? wlTodo(r) + wlTeamView(x, r, d) : wlPersonView(x, r, d));
}); }
/** What the hierarchy is waiting for in this period. */
function wlTodo(r) {
  if (!r.period || !r.done) return '';
  const all = [...r.teams, ...r.people], chip = x => `<button class="wl-chip" data-wl="card" data-v="${wlE(x.subject)}">${wlE(x.name)}</button>`;
  const conf = r.can_confirm ? all.filter(x => x.can_rate && x.card?.stage === 'rated') : [], back = all.filter(x => x.can_rate && x.card?.stage === 'sent_back');
  // Founder: Growth Head and Sales. Growth Head: teams, leads and anyone outside a pod. Lead: their pod.
  const inPod = x => r.teams.some(t => t.name === x.team && /^pod/i.test(t.name)), open = x => x.can_rate && (!x.card || x.card.stage === 'draft');
  const rate = [...r.teams.filter(x => open(x) && (!r.can_decide || x.name === 'Sales')), ...r.people.filter(x => open(x) && (r.can_decide ? ['growth_head', 'sales'].includes(x.job_role) : !r.can_confirm || x.job_role === 'executionist' || !inPod(x)))], dec = r.can_decide && r.type === 'month' ? all.filter(x => x.card?.stage === 'confirmed' && !x.card.decision) : [];
  return [['Sent back', back], [r.can_decide ? 'Waiting for the Growth Head to confirm' : 'Waiting for you to confirm', conf], ['Still to be rated', rate], ['Waiting for your decision', dec]].filter(i => i[1].length).map(([t, l]) => `<div class="wl-note"><b>${t}:</b> ${l.map(chip).join(' ')}</div>`).join('');
}
const wlTeamsTable = t => t.length ? `<div class="wl-h">Teams</div>` + wlTable(['Team', 'Client results', 'Delivery', 'Quality', 'Workload', 'Approved time', 'Needs attention', 'Rating'], t.map(x => `<tr class="wl-click" data-wl="pview" data-v="${wlE(x.subject)}" tabindex="0"><td><b>${wlE(x.name)}</b><div class="wl-dim">${x.people} ${x.people === 1 ? 'person' : 'people'}</div></td>${['results', 'delivery', 'quality', 'balance'].map(k => `<td>${wlLevel(x.areas[k])}</td>`).join('')}<td>${wlHM(x.logged)}${wlDelta(x.logged, x.prev.logged)}</td><td>${x.attention ? `${x.attention} of ${x.people}` : '<span class="wl-dim">No one</span>'}</td><td>${wlRating(x.card)}</td></tr>`), '') : '';
const wlPeopleTable = p => wlTable(['Person', 'Output', 'Quality', 'Reliability', 'Role KPIs', 'Approved time', 'Needs attention', 'Rating'], p.map(x => `<tr class="wl-click" data-wl="pview" data-v="${wlE(x.subject)}" tabindex="0"><td><b>${wlE(x.name)}</b><div class="wl-dim">${wlE(x.role_label)}</div></td>${['output', 'quality', 'reliability', 'kpi'].map(k => `<td>${wlLevel(x.areas[k])}</td>`).join('')}<td>${wlHM(x.logged)}${wlDelta(x.logged, x.prev.logged)}</td><td>${wlFlags(x.flags)}</td><td>${wlRating(x.card)}${x.card ? `<div>${wlBadge(WL_STAGE[x.card.stage])}</div>` : ''}</td></tr>`), 'No one in this team yet');
const wlAreaCards = (a, keys) => `<div class="wl-stats">${keys.map(k => `<div class="wl-stat"><div class="wl-stat-l">${WL_AREA[k]}</div><div class="wl-area">${wlBadge(WL_LEVEL[a[k].status])}${a[k].value === null ? '' : `<b>${a[k].value}%</b>`}</div><div class="wl-stat-s">${WL_AREA_HELP[k]}</div></div>`).join('')}</div>`;
const wlTrendTable = t => { const mx = Math.max(1, ...t.map(w => w.minutes)); return `<div class="wl-h">Last 8 weeks</div>` + wlTable(['Week of', 'Approved time', 'Output against target', 'Accepted first time'], t.slice().reverse().map(w => `<tr><td>${wlNice(w.week)}</td><td style="min-width:150px">${wlHM(w.minutes)}<div class="wl-bar"><i style="width:${w.minutes / mx * 100}%"></i></div></td><td>${w.output === null ? '–' : w.output + '%'}</td><td>${w.quality === null ? '–' : w.quality + '%'}</td></tr>`), ''); };
const wlRateBar = (x, r) => !r.period ? '<div class="wl-note">Choose a week or a month to rate.</div>' : `<div class="card wl-ratebar"><div><b>${r.type === 'week' ? 'Weekly' : 'Monthly'} evaluation</b> ${x.card ? wlBadge(WL_STAGE[x.card.stage]) : ''}<div class="wl-dim">${x.card?.quality ? `Quality ${x.card.quality}, results ${x.card.results ?? '–'}, teamwork ${x.card.teamwork ?? '–'}` : 'Not rated yet'}${x.card?.decision ? ` · Decision: ${WL_DEC[x.card.decision]}` : ''}</div></div>${x.can_rate || x.card ? `<button class="btn primary" data-wl="card" data-v="${wlE(x.subject)}">${!x.can_rate ? 'View' : !x.card || ['draft', 'sent_back'].includes(x.card.stage) ? 'Rate' : 'Open'}</button>` : ''}</div>`;
const wlWaitNote = x => x.waiting ? `<div class="wl-note">${wlHM(x.submitted_minutes - x.logged)} in ${x.waiting} submitted day${x.waiting > 1 ? 's' : ''} is waiting for approval, so it is not counted yet.</div>` : '';
function wlTeamView(x, r, d) {
  return wlRateBar(x, r) + wlWaitNote(x) + wlAreaCards(x.areas, ['results', 'delivery', 'quality', 'balance'])
    + `<div class="wl-h">People</div>` + wlPeopleTable(r.people.filter(p => p.team === x.name))
    + (x.results.length ? `<div class="wl-h">Client sales from the Budget Tracker</div>` + wlTable(['Client', 'Sales', 'Target for those days', 'Result'], x.results.map(c => `<tr><td><b>${wlE(c.name)}</b><div class="wl-dim">${c.days} day${c.days === 1 ? '' : 's'} entered</div></td><td>${wlInr(c.sales)}</td><td>${wlInr(c.target)}</td><td>${c.pct}%</td></tr>`), '') : '')
    + `<div class="wl-two"><div class="card"><div class="wl-h">Output</div>${wlOut(x.output)}</div><div class="card"><div class="wl-h">Time by client</div>${Object.keys(x.by_client).length ? wlBars(x.by_client) : '<span class="wl-dim">None yet</span>'}</div></div>` + wlTrendTable(d.trend) + wlHistory(d.history);
}
const WL_VERDICT = { accepted: ['Accepted', 'green'], changes: ['Needed changes', 'amber'], rejected: ['Rejected', 'red'] };
function wlPersonView(x, r, d) {
  const it = x.areas.output.items || [];
  return wlRateBar(x, r) + wlWaitNote(x) + (x.flags.length ? `<div class="wl-note"><b>Needs attention:</b> ${wlFlags(x.flags)}</div>` : '') + wlAreaCards(x.areas, ['output', 'quality', 'reliability', 'kpi'])
    + `<div class="wl-stats">${wlStat(wlHM(x.logged), 'Approved time', `of ${wlHM(x.available)}`)}${wlStat(wlPct(x.client, x.logged), 'On client work')}${wlStat(`${x.submitted_days}/${x.due_days}`, 'Days submitted')}${wlStat(wlHM(x.variation), 'Variations')}${wlStat(wlHM(x.rework - x.redo_own), 'Redos: client or brief change')}${wlStat(wlHM(x.redo_own), 'Redos: our mistake')}${wlStat(wlHM(x.trimmed), 'Time not approved')}${wlStat(wlHM(x.helped), 'Helped other teams')}</div>`
    + (it.length ? `<div class="wl-h">Output against target</div><div class="wl-dim" style="margin-bottom:8px">Targets count new work. Time spent on variations and client changes makes the target smaller.</div>` + wlTable(['Work', 'Finished', 'Target'], it.map(i => `<tr><td><b>${wlE(i.unit)}</b><div class="wl-dim">${wlE(i.category)}</div></td><td>${i.qty}</td><td>${i.expected}</td></tr>`), '') : `<div class="wl-note">No output target is set for this role, so output cannot be judged yet.${WL.cfg.perms.setup ? ' Add one in Setup > Targets.' : ''}</div>`)
    + (x.output.length ? `<div class="wl-h">Speed compared</div>` + wlTable(['Work', 'Finished', 'Time each', 'Own last 12 weeks', 'Same role average'], x.output.map(o => `<tr><td><b>${wlE(o.unit)}</b><div class="wl-dim">${wlE(o.category)}</div></td><td>${o.qty} new${wlExtra(o) ? `<div class="wl-dim">plus ${wlExtra(o)}</div>` : ''}</td><td>${o.mpu ? wlHM(o.mpu) : '–'}</td><td>${o.past_mpu ? wlHM(o.past_mpu) + ' each' : '–'}</td><td>${o.peers ? `${o.peer_qty} finished · ${wlHM(o.peer_mpu)} each` : 'No one to compare'}</td></tr>`), '') : '')
    + (Object.keys(x.by_client).length ? `<div class="card" style="margin-bottom:16px"><div class="wl-h">Time by client</div>${wlBars(x.by_client)}</div>` : '') + wlTrendTable(d.trend) + wlHistory(d.history)
    + `<div class="wl-h">Work in this period</div>` + wlTable(['Day', 'Work', 'Time', 'Output', 'Result'], d.work.map(l => `<tr><td>${wlNice(l.work_date)}</td><td>${wlE(l.description)}${/^https?:\/\//i.test(l.evidence_url) ? ` <a href="${wlE(l.evidence_url)}" target="_blank" rel="noopener noreferrer">Link</a>` : ''}${wlKindTag(l)}<div class="wl-dim">${wlE(l.brand_name)} · ${wlE(l.category_name)}</div></td><td>${wlHM(l.approved_minutes ?? l.minutes)}${l.approved_minutes !== null && +l.approved_minutes !== +l.minutes ? `<div class="wl-dim">logged ${wlHM(l.minutes)}</div>` : ''}</td><td>${l.unit_label ? `${l.qty} ${wlE(l.unit_label)}` : '–'}</td><td>${wlResult(l)}</td></tr>`), 'No submitted work in this period');
}
const wlResult = l => l.state && l.state !== 'reviewed' ? '<span class="wl-dim">Waiting for approval</span>' : `${l.verdict ? wlBadge(WL_VERDICT[l.verdict]) : '<span class="wl-dim">Not finished</span>'}${l.on_time === null ? '' : +l.on_time ? ' <span class="wl-dim">On time</span>' : ' ' + wlBadge(['Late', 'red'])}${l.redo_own === null || l.redo_own === undefined ? '' : `<div class="wl-dim">Redone: ${+l.redo_own ? 'our mistake' : 'client or brief change'}</div>`}${l.review_note ? `<div class="wl-dim">${wlE(l.review_note)}</div>` : ''}`;
const wlHistory = h => h.length ? `<div class="wl-h">Past evaluations</div>` + wlTable(['Period', 'Quality / Results / Teamwork', 'Comments', 'Status'], h.sort((a, b) => wlKeyDate(b.period).localeCompare(wlKeyDate(a.period))).map(c => `<tr><td>${wlKeyName(c.period)}</td><td>${wlRating(c)}</td><td>${wlE(c.comments) || '–'}<div class="wl-dim">${wlE(c.rated_by)}</div></td><td>${wlBadge(WL_STAGE[c.stage])}${c.decision ? `<div class="wl-dim">${WL_DEC[c.decision]}</div>` : ''}</td></tr>`), '') : '';
const wlKeyDate = k => k.includes('W') ? wlShift(wlMonday(k), 6) : k + '-32';

async function wlCard(sub) {
  const r = WL.perf, team = sub.startsWith('t:'), x = (team ? r.teams : r.people).find(i => i.subject === sub), c = x.card || {}, stage = c.stage || 'draft';
  const edit = x.can_rate && (stage !== 'confirmed' || r.can_confirm) && (!c.decision || r.can_decide), done = new Map((c.kpis || []).map(k => [k.name, k]));
  const month = r.type === 'month', names = month ? [...new Set([...x.kpi_names.map(k => k.name), ...done.keys()])] : []; WL.card = { sub, names };
  let weeks = []; if (month) { const h = (await api(`/api/worklog/evaldetail?subject=${encodeURIComponent(sub)}&${wlPQ()}`)).history; weeks = h.filter(w => w.period.includes('W') && wlShift(wlMonday(w.period), 3).slice(0, 7) === r.period && ['rated', 'confirmed'].includes(w.stage) && w.quality).sort((a, b) => a.period.localeCompare(b.period)); }
  const avg = k => weeks.length ? Math.round(weeks.reduce((a, w) => a + +w[k], 0) / weeks.length) : '', dis = edit ? '' : 'disabled';
  const rate = (k, t) => `<div class="field"><label for="wl-r-${k}">${t}</label><select id="wl-r-${k}" ${dis}>${wlOpts([[5, '5 · Outstanding'], [4, '4 · Strong'], [3, '3 · Meets expectations'], [2, '2 · Below'], [1, '1 · Well below']], c[k] ?? avg(k), 'Not rated')}</select></div>`;
  const top = r.can_confirm, acts = (r.can_confirm && x.can_rate && ['rated', 'confirmed'].includes(stage) && !(team && !r.can_decide) && (!c.decision || r.can_decide) ? '<button class="btn danger" data-wl="stage" data-v="send_back">Send back</button>' : '') + (r.can_confirm && x.can_rate && stage === 'rated' ? '<button class="btn primary" data-wl="stage" data-v="confirm">Confirm rating</button>' : '')
    + (edit ? (stage === 'confirmed' ? '' : '<button class="btn" data-wl="savecard">Save draft</button>') + `<button class="btn ${stage === 'rated' ? '' : 'primary'}" data-wl="submitcard" ${r.done ? '' : 'disabled title="You can submit once the period is over"'}>${stage === 'rated' || stage === 'confirmed' ? 'Save changes' : top ? 'Submit' : 'Submit to Growth Head'}</button>` : '');
  wlModal(`${wlE(x.name)} · ${wlKeyName(r.period)}`, `<div class="wl-dim" style="margin-bottom:12px">${wlBadge(WL_STAGE[stage])} ${c.rated_by ? `Rated by ${wlE(c.rated_by)}` : ''}${c.checked_by && stage === 'confirmed' && c.checked_by !== c.rated_by ? `, confirmed by ${wlE(c.checked_by)}` : ''}</div>
    ${stage === 'sent_back' ? `<div class="wl-note red"><b>Sent back by ${wlE(c.checked_by)}:</b> ${wlE(c.check_note)}</div>` : ''}${x.waiting ? `<div class="wl-note">${x.waiting} submitted day${x.waiting > 1 ? 's are' : ' is'} still waiting for approval. Approve ${x.waiting > 1 ? 'them' : 'it'} in Team before you submit this rating.</div>` : ''}
    ${wlAreaCards(x.areas, team ? ['results', 'delivery', 'quality', 'balance'] : ['output', 'quality', 'reliability', 'kpi'])}
    ${weeks.length ? `<div class="wl-h">Weekly ratings this month</div>${wlTable(['Week', 'Quality / Results / Teamwork', 'Comments'], weeks.map(w => `<tr><td>${wlKeyName(w.period)}</td><td>${wlRating(w)}</td><td>${wlE(w.comments) || '–'}</td></tr>`), '')}` : ''}
    ${names.length ? `<div class="wl-h">${team ? 'Results for clients without Budget Tracker sales' : 'Role KPIs for the month'}</div>${names.map((n, i) => { const k = done.get(n) || {}, t = x.kpi_names.find(z => z.name === n)?.target; return `<div class="wl-kpi"><span>${wlE(n)}</span><input class="wl-in" id="wl-k-t${i}" placeholder="Target" maxlength="40" aria-label="${wlE(n)} target" value="${wlE(k.target || t)}" ${dis}><input class="wl-in" id="wl-k-a${i}" placeholder="Actual" maxlength="40" aria-label="${wlE(n)} actual" value="${wlE(k.actual)}" ${dis}></div>`; }).join('')}` : ''}
    <div class="wl-h">Rating</div><div class="wl-grid">${rate('quality', 'Quality of work')}${rate('results', 'Results')}${rate('teamwork', 'Ownership and teamwork')}<div class="field wl-wide"><label for="wl-r-c">Comments${team ? '' : ' (the person can read these)'}</label><textarea id="wl-r-c" ${dis} placeholder="What went well, and what to improve next">${wlE(c.comments)}</textarea></div></div>
    ${r.can_confirm && x.can_rate && ['rated', 'confirmed'].includes(stage) ? `<div class="field" style="margin-top:12px"><label for="wl-r-back">Reason, if you send it back</label><input id="wl-r-back" maxlength="500"></div>` : ''}
    ${r.can_decide && month ? `<div class="wl-h">Your decision (only you see this)</div>${stage === 'confirmed' ? `<div class="wl-grid"><div class="field"><label for="wl-r-d">Decision</label><select id="wl-r-d">${wlOpts(Object.entries(WL_DEC), c.decision || '')}</select></div><div class="field wl-wide"><label for="wl-r-n">Note</label><textarea id="wl-r-n">${wlE(c.decision_note)}</textarea></div></div><button class="btn primary" data-wl="stage" data-v="decide">Save decision</button>` : '<div class="wl-dim">Available once the rating is confirmed.</div>'}` : ''}<div class="wl-err" id="wl-merr" role="alert"></div>`, acts, true);
}
const wlSaveCard = submit => wlModalTry(async () => {
  const c = WL.card, v = k => wl$('wl-r-' + k)?.value ?? '';
  await api('PUT', '/api/worklog/scorecard', { period: WL.perf.period, subject: c.sub, quality: v('quality'), results: v('results'), teamwork: v('teamwork'), comments: v('c'), submit, kpis: c.names.map((n, i) => ({ name: n, target: wl$('wl-k-t' + i).value, actual: wl$('wl-k-a' + i).value })) });
  wlClose(); showToast(submit ? 'Evaluation submitted' : 'Draft saved'); return initWlPerf();
});
const wlStage = v => wlModalTry(async () => {
  await api('POST', '/api/worklog/cardstage', { period: WL.perf.period, subject: WL.card.sub, do: v, note: v === 'send_back' ? wl$('wl-r-back').value : v === 'decide' ? wl$('wl-r-n').value : '', decision: v === 'decide' ? wl$('wl-r-d').value : '' });
  wlClose(); showToast({ confirm: 'Rating confirmed', send_back: 'Sent back', decide: 'Decision saved' }[v]); return initWlPerf();
});

// ── My Results (the person's own view) ───────────────────────
async function wlRenderResults(el) {
  const r = await api('/api/worklog/myresults'), line = c => `<div class="wl-chips">${['quality', 'results', 'teamwork'].map(k => `<span class="wl-dim">${{ quality: 'Quality', results: 'Results', teamwork: 'Teamwork' }[k]}: <b>${c[k] ?? '–'}</b> of 5</span>`).join('')}</div>`;
  el.innerHTML = wlHead('My Work', 'Your progress and finished evaluations') + wlTabs(WL_MYTABS, 'results', 'tab')
    + r.now.map(n => `<div class="wl-h">${n.name}</div><div class="wl-dim" style="margin-bottom:10px">${wlHM(n.approved)} approved${n.waiting ? `, ${n.waiting} day${n.waiting > 1 ? 's' : ''} waiting for your lead` : ''}</div>${wlAreaCards(n.areas, ['output', 'quality', 'reliability'])}${n.areas.output.items.length ? `<div class="wl-chips" style="margin-bottom:16px">${n.areas.output.items.map(i => `<span class="wl-out"><b>${i.qty}</b> of ${i.expected} ${wlE(i.unit)}<small>${wlE(i.category)}</small></span>`).join('')}</div>` : ''}`).join('')
    + `<div class="wl-h">Evaluations</div>` + (r.results.length ? r.results.map(c => `<div class="card" style="margin-bottom:12px"><b>${c.type === 'week' ? 'Week' : 'Month'}: ${wlKeyName(c.period)}</b> <span class="wl-dim">by ${wlE(c.rated_by)}</span>${line(c)}${c.comments ? `<p class="wl-pre">${wlE(c.comments)}</p>` : ''}</div>`).join('') : wlEmpty('No evaluations yet', 'Weekly ratings appear once your lead submits them. Monthly ones appear after the month is over and confirmed.'));
}
const WL_MYTABS = [['day', 'My Day'], ['sheet', 'My Timesheet'], ['results', 'My Results']];

// ── Approve a day: each entry's result, timing and time ──────
const wlApproveRow = l => `<div class="wl-entry wl-approve" data-entry="${l.id}"><div class="wl-entry-main"><div class="wl-entry-t">${wlE(l.description)}</div><div class="wl-dim">${wlE(l.brand_name)} · ${wlE(l.category_name)} · ${l.unit_id ? `${l.qty} ${wlE(l.unit_label)}` : 'Time only'}${/^https?:\/\//i.test(l.evidence_url) ? ` · <a href="${wlE(l.evidence_url)}" target="_blank" rel="noopener noreferrer">Link</a>` : ''}</div></div>${wlBadge(WL_STATUS[l.status])}
  <div class="wl-approve-f">${l.unit_id ? `<div class="field"><label>Type<select class="wl-ak${l.kind === 'redo' ? ' wl-ask' : ''}">${l.kind === 'redo' ? '<option value="redo">Redo: choose why</option>' : ''}${wlOpts([['new', 'New'], ['variation', 'Variation'], ['redo_client', 'Redo: client or brief change'], ['redo_own', 'Redo: our mistake']], l.kind === 'redo' ? 'redo' : l.kind)}</select></label></div>` : ''}<div class="field"><label>Work<select class="wl-av">${wlOpts([...(l.status === 'completed' ? [] : [['', 'Not finished yet']]), ['accepted', 'Accepted'], ['changes', 'Needed changes'], ['rejected', 'Rejected']], l.status === 'completed' ? 'accepted' : '')}</select></label></div>
  <div class="field"><label>Timing<select class="wl-ao">${wlOpts([['', 'No deadline'], ['1', 'On time'], ['0', 'Late']], '')}</select></label></div>
  <div class="field"><label>Approved minutes (logged ${wlHM(l.minutes)})<input class="wl-am" type="number" min="0" max="1440" value="${+l.minutes}"></label></div>
  <div class="field wl-wide"><label>Note (needed if you change the time or the work is not accepted)<input class="wl-an" maxlength="300"></label></div></div></div>`;
const wlApproval = () => [...document.querySelectorAll('.wl-approve')].map(e => ({ id: e.dataset.entry, kind: e.querySelector('.wl-ak')?.value, verdict: e.querySelector('.wl-av').value, on_time: e.querySelector('.wl-ao').value, approved_minutes: e.querySelector('.wl-am').value, note: e.querySelector('.wl-an').value }));

// ── Setup > Targets ──────────────────────────────────────────
async function wlTargetsTab(s) {
  const t = (WL.targets = (await api('/api/worklog/targets')).targets), subs = [...Object.entries(s.roles).filter(([k]) => k !== 'founder').map(([k, r]) => ['r:' + k, r.label])], ppl = s.people.filter(p => p.job_role && p.active && p.job_role !== 'founder').map(p => ['u:' + p.user_id, p.name]);
  const sub = WL.tsub = WL.tsub || 'r:graphic', person = sub.startsWith('u:'), role = person ? s.people.find(p => 'u:' + p.user_id === sub)?.job_role : sub.slice(2), cur = t[sub] || {}, base = person ? t['r:' + role] || {} : {};
  const row = (m, n, d) => `<div class="wl-kpi"><span>${wlE(n)}<div class="wl-dim">${wlE(d)}</div></span><input class="wl-in wl-tg" data-m="${wlE(m)}" type="number" min="0" step="any" placeholder="${base[m] ?? 'None'}" value="${cur[m] ?? ''}" aria-label="${wlE(n)} target"></div>`;
  return `<div class="card"><div class="wl-h">Targets</div><div class="field" style="max-width:360px"><label for="wl-tsub">For</label><select id="wl-tsub"><optgroup label="Everyone in a role">${wlOpts(subs, sub)}</optgroup><optgroup label="One person">${wlOpts(ppl, sub)}</optgroup></select></div>
    <p class="wl-dim">Pick 2 or 3 that matter most and leave the rest empty. ${person ? 'Empty boxes use the role target.' : 'Targets are for a full week and shrink automatically for leave, holidays and shorter hours.'}</p>
    <div class="wl-h">Output per week</div>${s.categories.filter(c => c.job_role === role && !c.is_rework).flatMap(c => c.units.map(u => row(`out:${c.id}|${u.id}`, u.label, c.name))).join('') || '<span class="wl-dim">This role has no output units</span>'}
    <div class="wl-h">Role KPIs per month</div>${(s.roles[role]?.kpis || []).map(k => row('kpi:' + k, k, 'The lead enters the actual each month')).join('') || '<span class="wl-dim">None for this role</span>'}
    <div class="wl-actions"><button class="btn primary" data-wl="savetargets">Save targets</button></div></div>`;
}

// ── Setup > Requests from the join link ──────────────────────
async function wlRequestsTab(s) {
  const r = WL.req = await api('/api/worklog/requests'); r.link = location.origin + '/join';
  const wait = r.rows.filter(x => x.status === 'pending'), old = r.rows.filter(x => x.status !== 'pending'), role = k => wlE(s.roles[k]?.label || k); CU.wl.requests = wait.length; wlSetupBadge();
  return `<div class="card" style="margin-bottom:16px"><div class="wl-h">Link for your team</div><div class="wl-dim" style="margin-bottom:8px">Share this link. Each person enters their name, email, role and a password. They can sign in only after you approve them.</div><div class="wl-tools"><code>${wlE(r.link)}</code><button class="btn sm primary" data-wl="copylink">Copy link</button></div>
    <details><summary>Link settings</summary><div class="wl-grid" style="margin-top:10px"><div class="field"><label for="wl-jd">Allowed email domains, separated by commas</label><input id="wl-jd" value="${wlE(r.domains)}"></div></div><label class="wl-check"><input type="checkbox" id="wl-jon" ${r.on ? 'checked' : ''}> Accept new requests</label><div class="wl-actions"><button class="btn sm" data-wl="savejoin">Save</button></div></details></div>
    <div class="wl-h">Waiting for you</div>${wlTable(['Person', 'Asked for', 'Sent', ''], wait.map(x => `<tr><td><b>${wlE(x.name)}</b><div class="wl-dim">${wlE(x.email)}</div></td><td>${role(x.job_role)}</td><td>${wlNice(x.created_at.slice(0, 10))}</td><td><button class="btn sm primary" data-wl="openreq" data-v="${x.id}">Review</button></td></tr>`), 'No requests waiting')}
    ${old.length ? `<div class="wl-h">Earlier requests</div>${wlTable(['Person', 'Result', 'By'], old.map(x => `<tr><td>${wlE(x.name)}<div class="wl-dim">${wlE(x.email)}</div></td><td>${wlBadge(x.status === 'approved' ? ['Approved', 'green'] : ['Declined', 'gray'])}</td><td>${wlE(x.decided_by)}</td></tr>`), '')}` : ''}`;
}
function wlOpenRequest(id) {
  const s = WL.setup, x = WL.req.rows.find(r => r.id === id), pods = [...new Set([...s.people, ...s.clients].map(p => p.pod).filter(Boolean))]; WL.rq = x;
  wlModal('Approve access', `<p>${wlE(x.email)} asked to join as <b>${wlE(s.roles[x.job_role]?.label)}</b>. Check that you know this person.</p><div class="wl-grid"><div class="field"><label for="wl-q-n">Full name</label><input id="wl-q-n" value="${wlE(x.name)}"></div><div class="field"><label for="wl-q-j">Job role</label><select id="wl-q-j">${wlOpts(Object.entries(s.roles).map(([k, r]) => [k, r.label]), x.job_role)}</select></div><div class="field"><label for="wl-q-p">Pod</label><input id="wl-q-p" list="wl-qpods" placeholder="e.g. Pod 1"><datalist id="wl-qpods">${pods.map(p => `<option value="${wlE(p)}">`).join('')}</datalist></div></div>
    <div class="wl-note" id="wl-q-can" aria-live="polite"></div><details><summary>Clients outside their pod</summary><p class="wl-dim">Their pod's clients are added automatically.</p><label class="wl-check"><input type="checkbox" id="wl-q-all"> All clients</label><div class="wl-chips wl-brandpick">${s.clients.filter(c => +c.active).map(c => `<label class="wl-check"><input type="checkbox" class="wl-qbr" value="${wlE(c.slug)}"> ${wlE(c.name)}</label>`).join('')}</div></details><div class="wl-err" id="wl-merr" role="alert"></div>`, '<button class="btn danger" data-wl="decide" data-v="decline">Decline</button><button class="btn primary" data-wl="decide" data-v="approve">Approve</button>', true);
  const can = () => { const k = wl$('wl-q-j').value; wl$('wl-q-can').innerHTML = `<b>Can open:</b> ${k === 'founder' ? 'Everything, including pay decisions' : wlE(s.roles[k].pages.map(wlPageName).join(', '))}`; }; can(); wl$('wl-q-j').onchange = can;
}
async function wlDecide(v) {
  await api('POST', '/api/worklog/requests', { id: WL.rq.id, do: v, name: wl$('wl-q-n').value, job_role: wl$('wl-q-j').value, pod: wl$('wl-q-p').value, brands: wl$('wl-q-all').checked ? '*' : [...document.querySelectorAll('.wl-qbr:checked')].map(x => x.value).join(';') });
  wlClose(); showToast(v === 'approve' ? `${WL.rq.name} can sign in now` : 'Request declined'); return initWlSetup();
}
function wlSetupBadge() { const n = CU.wl?.requests, i = NAV.flatMap(g => g.items).find(x => x.id === 'wl_setup'), l = n ? `Work Log Setup (${n})` : 'Work Log Setup'; if (i.label !== l) { i.label = l; renderSidebar(); } }
async function wlMergeAsk(i) {
  const d = WL.dup = WL.setup.duplicates[i], r = await api(`/api/worklog/merge?keep=${d.keep}&remove=${d.remove}`);
  wlModal(`Merge ${wlE(r.name)} into one client`, `<p>Everything from both records goes into one ${wlE(r.name)}.</p>${wlTable(['', 'First record', 'Second record'], r.counts.map(([l, a, b]) => `<tr><td>${l}</td><td>${a}</td><td>${b}</td></tr>`), '')}
    ${r.months.map(m => `<div class="wl-note"><b>${wlE(m.label)} is in both.</b> The one with ${m.days} days entered stays${m.added ? `, and takes ${m.added} missing day${m.added > 1 ? 's' : ''} from the other` : ''}. Dates entered in both are counted once.</div>`).join('')}
    <div class="wl-note red">You cannot undo this in the app. A backup copy of anything left out is kept in the database.</div><div class="wl-err" id="wl-merr" role="alert"></div>`, '<button class="btn primary" data-wl="domerge">Merge</button>', true);
}

// ── Setup ────────────────────────────────────────────────────
function initWlSetup() { return wlPage('wl_setup', async el => {
  const s = WL.setup = await api('/api/worklog/setup'), t = WL.stab, nm = Object.fromEntries(s.people.map(p => [p.user_id, p.name]));
  let b = '';
  if (t === 'people') b = `<div class="wl-tools" style="margin-bottom:12px"><button class="btn primary sm" data-wl="addone">+ Add person</button><button class="btn sm" data-wl="import">Add many</button></div>` + wlTable(['Person', 'Role', 'Can open', 'Clients', 'Reviewer', 'Hourly cost', ''], s.people.map(p => `<tr${p.active ? '' : ' class="wl-off"'}><td><b>${wlE(p.name)}</b><div class="wl-dim">${wlE(p.email)}${p.active ? +p.must_change_pw ? ' · has not signed in yet' : '' : ' · switched off'}</div></td><td>${p.job_role ? wlE(s.roles[p.job_role]?.label) + (p.pod ? `<div class="wl-dim">${wlE(p.pod)}</div>` : '') : '<span class="wl-dim">Not set</span>'}</td><td class="wl-dim">${p.role === 'superadmin' ? 'Everything' : wlE(p.pages.map(wlPageName).join(', '))}</td><td class="wl-dim">${p.role === 'superadmin' || p.brands === '*' ? 'All' : p.brands.length}</td><td>${wlE(nm[p.reviewer_id] || '–')}</td><td>${p.rate ? wlInr(p.rate.hourly_cost) : '–'}</td><td><button class="btn sm" data-wl="person" data-v="${p.user_id}">Edit</button></td></tr>`), 'No people yet');
  if (t === 'clients') b = `<div class="wl-tools" style="margin-bottom:12px"><button class="btn primary sm" data-wl="clientedit" data-v="">Add client</button></div>` + s.duplicates.map((d, i) => `<div class="wl-note"><b>${wlE(d.name)} is in the list twice.</b> <button class="btn sm" data-wl="merge" data-v="${i}">Merge into one</button></div>`).join('') + wlTable(['Client', 'Service', 'Pod', 'Shown in', 'Monthly retainer', ''], s.clients.map(c => `<tr${+c.active ? '' : ' class="wl-off"'}><td><b>${wlE(c.name)}</b>${+c.active ? '' : '<div class="wl-dim">Switched off</div>'}</td><td>${wlE(s.service_lines[c.service_line])}</td><td>${wlE(c.pod) || '–'}</td><td>${+c.worklog_only ? 'Work Log only' : 'All tools'}</td><td>${c.retainer === null ? '–' : wlInr(c.retainer)}</td><td><button class="btn sm" data-wl="clientedit" data-v="${c.id}">Edit</button></td></tr>`), 'No clients yet');
  if (t === 'calendar') { const w = s.settings.workdays.split(','); b = `<div class="card"><div class="wl-h">Working week</div><div class="wl-chips">${['Mon', 'Tue', 'Wed', 'Thu', 'Fri', 'Sat', 'Sun'].map((d, i) => `<label class="wl-check"><input type="checkbox" class="wl-wd" value="${i + 1}" ${w.includes(String(i + 1)) ? 'checked' : ''}> ${d}</label>`).join('')}</div><div class="field" style="max-width:320px;margin:12px 0"><label for="wl-ed">Working days people can go back and log</label><input id="wl-ed" type="number" min="0" max="31" value="${wlE(s.settings.edit_days)}"></div><button class="btn primary sm" data-wl="savesettings">Save</button></div>
    <div class="card"><div class="wl-h">Add a holiday or leave</div><div class="wl-grid"><div class="field"><label for="wl-cf">From</label><input type="date" id="wl-cf"></div><div class="field"><label for="wl-ct">To</label><input type="date" id="wl-ct"></div><div class="field"><label for="wl-cu">Who</label><select id="wl-cu">${wlOpts(s.people.filter(p => p.job_role && p.active).map(p => [p.user_id, p.name]), '', 'Everyone (holiday)')}</select></div><div class="field"><label for="wl-cl">Reason</label><input id="wl-cl" maxlength="120" placeholder="e.g. Pongal"></div></div><div class="wl-actions"><button class="btn primary sm" data-wl="addoff">Add</button></div></div>`
    + (s.detected.length ? `<div class="wl-h">Days off found automatically</div>` + wlTable(['Date', 'Who logged', ''], s.detected.map(x => `<tr><td>${wlNice(x.date)} ${x.date.slice(0, 4)}</td><td>${x.logged} of ${x.expected}</td><td><button class="btn sm" data-wl="forcework" data-v="${x.date}">It was a working day</button></td></tr>`), '') : '<div class="wl-dim" style="margin:12px 0">You do not need to list every holiday. If fewer than half the team logs on a working day, it counts as a day off once the logging window closes.</div>')
    + `<div class="wl-h">Holidays and leave you added</div>` + wlTable(['Date', 'Who', 'Reason', ''], s.calendar.map(c => `<tr><td>${wlNice(c.off_date)} ${c.off_date.slice(0, 4)}</td><td>${c.user_id === '*work' ? 'Everyone (working day)' : c.user_id ? wlE(c.name) : 'Everyone'}</td><td>${wlE(c.label)}</td><td><button class="btn sm danger" data-wl="deloff" data-v="${c.id}">Remove</button></td></tr>`), 'No holidays or leave added'); }
  if (t === 'requests') b = await wlRequestsTab(s);
  if (t === 'targets') b = await wlTargetsTab(s);
  if (t === 'categories') b = `<div class="card"><div class="wl-h">Add a category</div><div class="wl-grid"><div class="field"><label for="wl-nr">Role</label><select id="wl-nr">${wlOpts([['*', 'Everyone'], ...Object.entries(s.roles).map(([k, r]) => [k, r.label])], '*')}</select></div><div class="field"><label for="wl-nn">Name</label><input id="wl-nn" maxlength="80"></div><div class="field"><label for="wl-nu">Output units, separated by commas</label><input id="wl-nu" placeholder="Leave empty for time only"></div></div><div class="wl-actions"><button class="btn primary sm" data-wl="addcat">Add category</button></div></div>`
    + wlTable(['Role', 'Category', 'Units', ''], [...s.categories].sort((a, b) => a.job_role.localeCompare(b.job_role)).map(c => `<tr><td>${wlE(c.job_role === '*' ? 'Everyone' : s.roles[c.job_role]?.label)}</td><td>${wlE(c.name)}</td><td class="wl-dim">${c.time_only ? 'Time only' : wlE(c.units.map(u => u.label).join(', '))}</td><td><button class="btn sm" data-wl="catoff" data-v="${wlE(c.id)}" data-on="0">Archive</button></td></tr>`).concat(s.archived.map(c => `<tr class="wl-off"><td>${wlE(s.roles[c.job_role]?.label || 'Everyone')}</td><td>${wlE(c.name)}</td><td>Archived</td><td><button class="btn sm" data-wl="catoff" data-v="${wlE(c.id)}" data-on="1">Restore</button></td></tr>`)), '');
  el.innerHTML = wlHead('Work Log Setup', 'People, access, clients, working days and categories') + wlTabs([['people', 'People and access'], ['requests', `Requests${CU.wl.requests ? ` (${CU.wl.requests})` : ''}`], ['clients', 'Clients'], ['calendar', 'Working days'], ['targets', 'Targets'], ['categories', 'Categories']], t, 'stab') + b;
}); }
const wlPageName = p => ({ dashboard: 'Dashboard', strategy: 'Strategy', poa: 'POA', pricing: 'Pricing', budget: 'Budget', reports: 'Weekly reports', monthly_reports: 'Monthly reports', worklog: 'My Work', admin: 'Admin' }[p] || p);

async function openEditUser(id) {
  const s = WL.setup = await api('/api/worklog/setup'), p = s.people.find(x => x.user_id === id); if (!p) return;
  WL.person = p; const me = id === CU.id, others = s.people.filter(x => x.user_id !== id && x.active).map(x => [x.user_id, x.name]), all = p.brands === '*', pods = [...new Set([...s.people, ...s.clients].map(x => x.pod).filter(Boolean))];
  wlModal('Edit ' + wlE(p.name), `<div class="wl-grid"><div class="field"><label for="wl-p-n">Name</label><input id="wl-p-n" value="${wlE(p.name)}"></div><div class="field"><label for="wl-p-e">Email</label><input id="wl-p-e" type="email" value="${wlE(p.email)}"></div>
    <div class="field"><label for="wl-p-j">Job role</label><select id="wl-p-j">${wlOpts(Object.entries(s.roles).map(([k, r]) => [k, r.label]), p.job_role, 'No work profile')}</select></div><div class="field"><label for="wl-p-pod">Pod</label><input id="wl-p-pod" list="wl-pods" value="${wlE(p.pod)}" placeholder="e.g. Pod 1"><datalist id="wl-pods">${pods.map(x => `<option value="${wlE(x)}">`).join('')}</datalist></div>
    <div class="field"><label for="wl-p-r">Reviewer</label><select id="wl-p-r">${wlOpts(others, p.reviewer_id, 'None')}</select></div><div class="field"><label for="wl-p-f">Backup reviewer</label><select id="wl-p-f">${wlOpts(others, p.fallback_reviewer_id, 'None')}</select></div>
    <div class="field"><label for="wl-p-h">Hours per day</label><input id="wl-p-h" type="number" min="0.5" max="24" step="0.25" value="${(p.daily_minutes || 480) / 60}"></div><div class="field"><label for="wl-p-s">Logs from</label><input id="wl-p-s" type="date" value="${wlE(p.start_date || WL.cfg?.today || '')}"></div></div>
    <div class="wl-h">What they can open</div><div class="field" style="max-width:320px"><label for="wl-p-l">Access level</label><select id="wl-p-l" ${me ? 'disabled' : ''}>${wlOpts([['user', 'User (view and enter data)'], ['manager', 'Manager (edit brands and generate)'], ['superadmin', 'Superadmin (everything)']], p.role)}</select></div>
    <div class="wl-chips" style="margin-top:10px">${s.pages.map(x => `<label class="wl-check"><input type="checkbox" class="wl-pg" value="${x}" ${p.pages.includes(x) ? 'checked' : ''}> ${wlPageName(x)}</label>`).join('')}</div>
    <div class="wl-h">Clients</div><label class="wl-check"><input type="checkbox" id="wl-p-all" ${all ? 'checked' : ''}> All clients</label><div class="wl-chips wl-brandpick" id="wl-p-br" ${all ? 'hidden' : ''}>${s.clients.map(c => `<label class="wl-check"><input type="checkbox" class="wl-br" value="${wlE(c.slug)}" ${!all && p.brands.includes(c.slug) ? 'checked' : ''}> ${wlE(c.name)}</label>`).join('')}</div>
    <div class="wl-h">Cost (only admins see this)</div><div class="wl-grid"><div class="field"><label for="wl-p-c">Hourly cost ₹</label><input id="wl-p-c" type="number" min="0" step="0.01" value="${wlE(p.rate?.hourly_cost)}"></div><div class="field"><label for="wl-p-cd">Applies from</label><input id="wl-p-cd" type="date" value="${wlE(p.rate?.effective_from || p.start_date || WL.cfg?.today || '')}"></div></div><label class="wl-check"><input type="checkbox" id="wl-p-ca" ${+p.cost_access ? 'checked' : ''}> Can see labour cost and retainers</label><div class="wl-err" id="wl-merr" role="alert"></div>`,
    `${me ? '' : `<button class="btn" data-wl="resetpw">Reset password</button><button class="btn ${p.active ? 'danger' : ''}" data-wl="onoff">${p.active ? 'Switch off' : 'Switch on'}</button>`}<button class="btn primary" data-wl="saveperson">Save</button>`, true);
}
async function wlSavePerson() {
  const p = WL.person, id = p.user_id, v = x => wl$('wl-p-' + x).value, ck = c => [...document.querySelectorAll(c + ':checked')].map(x => x.value);
  const u = { name: v('n'), email: v('e'), pages: ck('.wl-pg').concat(p.pages.includes('admin') ? ['admin'] : []), brands: wl$('wl-p-all').checked ? '*' : ck('.wl-br') };
  if (id !== CU.id) u.role = v('l');
  await api('PUT', '/api/admin/users/' + id, u);
  if (v('j')) await api('PUT', '/api/worklog/people/' + id, { job_role: v('j'), pod: v('pod'), reviewer_id: v('r'), fallback_reviewer_id: v('f'), daily_minutes: Math.round(+v('h') * 60), start_date: v('s'), cost_access: wl$('wl-p-ca').checked });
  if (v('c') && (+v('c') !== +(p.rate?.hourly_cost || 0) || v('cd') !== p.rate?.effective_from)) { if (!v('j')) throw new Error('Choose a job role before setting a cost'); await api('POST', '/api/worklog/cost', { user_id: id, hourly_cost: +v('c'), effective_from: v('cd') }); }
  wlClose(); showToast('Saved'); WL.cfg = null; curPage === 'admin' ? renderAdmin() : initWlSetup();
}
// One person at a time; opens from Setup and from Admin > Add User.
async function wlAddOne() {
  const s = WL.setup = await api('/api/worklog/setup'), pods = [...new Set([...s.people, ...s.clients].map(x => x.pod).filter(Boolean))];
  wlModal('Add person', `<div class="wl-grid"><div class="field"><label for="wl-a-n">Full name</label><input id="wl-a-n"></div><div class="field"><label for="wl-a-e">Work email</label><input id="wl-a-e" type="email" autocomplete="off"></div>
    <div class="field"><label for="wl-a-j">Job role</label><select id="wl-a-j">${wlOpts(Object.entries(s.roles).map(([k, r]) => [k, r.label]), '', 'Choose…')}</select></div><div class="field"><label for="wl-a-p">Pod</label><input id="wl-a-p" list="wl-apods" placeholder="e.g. Pod 1"><datalist id="wl-apods">${pods.map(x => `<option value="${wlE(x)}">`).join('')}</datalist></div></div>
    <div class="wl-note" id="wl-a-can" aria-live="polite">Choose a job role to see what they can open.</div>
    <div class="wl-h">Clients</div><p class="wl-dim">Their pod's clients are added automatically. Tick any others they handle.</p><label class="wl-check"><input type="checkbox" id="wl-a-all"> All clients</label><div class="wl-chips wl-brandpick" id="wl-a-br">${s.clients.filter(c => +c.active).map(c => `<label class="wl-check"><input type="checkbox" class="wl-abr" value="${wlE(c.slug)}"> ${wlE(c.name)}</label>`).join('')}</div>
    <p class="wl-dim">You get a one-time password to send them. They choose their own at first sign-in.</p><div class="wl-err" id="wl-merr" role="alert"></div>`, '<button class="btn primary" data-wl="saveone">Create login</button>', true);
  wl$('wl-a-j').onchange = e => { const r = s.roles[e.target.value]; wl$('wl-a-can').innerHTML = r ? `<b>Can open:</b> ${e.target.value === 'founder' ? 'Everything' : wlE(r.pages.map(wlPageName).join(', '))}` : 'Choose a job role to see what they can open.'; };
  wl$('wl-a-all').onchange = e => { wl$('wl-a-br').hidden = e.target.checked; };
}
async function wlSaveOne() {
  const v = x => wl$('wl-a-' + x).value.trim(), email = v('e').toLowerCase();
  if (!v('n') || !email || !v('j')) throw new Error('Enter a name, email and job role');
  if (WL.setup.people.some(p => p.email.toLowerCase() === email)) throw new Error('This email already has a login. Edit that person instead.');
  await wlCreate([{ name: v('n'), email, job_role: v('j'), pod: v('p'), brands: wl$('wl-a-all').checked ? '*' : [...document.querySelectorAll('.wl-abr:checked')].map(x => x.value).join(';') }]);
}
function wlImport() {
  const s = WL.setup;
  wlModal('Add people', `<p class="wl-dim">Paste one person per line, straight from a spreadsheet or separated by commas:<br><b>Name, Email, Job role, Pod, Extra clients</b></p><p class="wl-dim">Each role gets its own pages. Pod members get their pod's clients automatically. For anyone else, list client names separated by ; or write all. Existing emails are updated.</p>
    <div class="field"><label for="wl-imp">People</label><textarea id="wl-imp" style="height:190px" placeholder="Asha R, asha@yourcompany.com, Graphic Designer, Pod 1&#10;Vikram S, vikram@yourcompany.com, Lead Gen Specialist, , Client A; Client B"></textarea></div>
    <details><summary>Job roles you can use</summary><div class="wl-dim">${Object.values(s.roles).map(r => wlE(r.label)).join(', ')}</div></details><div class="wl-err" id="wl-merr" role="alert"></div>`, '<button class="btn primary" data-wl="doimport">Create logins</button>', true);
}
async function wlDoImport() {
  const rows = wl$('wl-imp').value.split(/\r?\n/).filter(l => l.trim()).map(l => { const c = l.split(l.includes('\t') ? '\t' : ',').map(x => x.trim()); return { name: c[0], email: c[1], job_role: c[2], pod: c[3] || '', brands: c.slice(4).filter(Boolean).join(';') }; }).filter(r => !/^e-?mail$/i.test(r.email || ''));
  await wlCreate(rows);
}
async function wlCreate(rows) {
  const r = await api('POST', '/api/worklog/people', { rows }); WL.made = r.created;
  wlModal('Logins created', `<p>${r.created.length} new, ${r.updated} updated.</p>${r.created.length ? `<div class="wl-note red">Copy these now. They are shown only once. Each person must choose their own password at first sign-in.</div><table class="admin-table wl-small"><thead><tr><th>Name</th><th>Email</th><th>One-time password</th></tr></thead><tbody>${r.created.map(x => `<tr><td>${wlE(x.name)}</td><td>${wlE(x.email)}</td><td><code>${wlE(x.password)}</code></td></tr>`).join('')}</tbody></table>` : ''}`, r.created.length ? '<button class="btn" data-wl="copymade">Copy all</button>' : '', true);
  WL.cfg = null; curPage === 'admin' ? renderAdmin() : initWlSetup();
}
function wlClientEdit(id) {
  const s = WL.setup, c = s.clients.find(x => x.id === id) || { service_line: 'ecommerce', active: 1, worklog_only: 1 }; WL.cl = id;
  wlModal(id ? wlE(c.name) : 'Add client', `<div class="wl-grid">${id ? '' : '<div class="field wl-wide"><label for="wl-c-n">Client name</label><input id="wl-c-n"></div>'}<div class="field"><label for="wl-c-s">Service</label><select id="wl-c-s">${wlOpts(Object.entries(s.service_lines), c.service_line)}</select></div><div class="field"><label for="wl-c-p">Pod</label><input id="wl-c-p" value="${wlE(c.pod)}" placeholder="e.g. Pod 1"><div class="field-hint">Everyone in this pod gets access to the client.</div></div><div class="field"><label for="wl-c-r">Monthly retainer ₹</label><input id="wl-c-r" type="number" min="0" value="${wlE(c.retainer)}"></div></div>
    <label class="wl-check"><input type="checkbox" id="wl-c-w" ${+c.worklog_only ? 'checked' : ''}> Work Log only (hide from Budget, Reports and Strategy)</label><label class="wl-check"><input type="checkbox" id="wl-c-a" ${+c.active ? 'checked' : ''}> Active</label><div class="wl-err" id="wl-merr" role="alert"></div>`, '<button class="btn primary" data-wl="saveclient">Save</button>');
}

// ── Password ─────────────────────────────────────────────────
function wlPassword(forced) {
  wlModal(forced ? 'Choose your own password' : 'Change password', `${forced ? '<p class="wl-dim">You signed in with a one-time password. Set your own to continue.</p>' : ''}<div style="display:flex;flex-direction:column;gap:12px"><div class="field"><label for="wl-pw0">${forced ? 'One-time password' : 'Current password'}</label><input type="password" id="wl-pw0" autocomplete="current-password"></div><div class="field"><label for="wl-pw1">New password (8 characters or more)</label><input type="password" id="wl-pw1" autocomplete="new-password"></div><div class="field"><label for="wl-pw2">New password again</label><input type="password" id="wl-pw2" autocomplete="new-password"></div></div><div class="wl-err" id="wl-merr" role="alert"></div>`, '<button class="btn primary" data-wl="savepw">Save password</button>', false, forced);
}

// ── Modal, CSV, events ───────────────────────────────────────
function wlModal(title, body, actions = '', wide = false, locked = false) {
  let o = wl$('wl-modal'); if (!o) { o = document.createElement('div'); o.id = 'wl-modal'; document.body.appendChild(o); }
  o.className = 'wl-overlay'; o.dataset.locked = locked ? 1 : ''; o.style.display = 'flex';
  o.innerHTML = `<div class="modal${wide ? ' wl-widemodal' : ''}" role="dialog" aria-modal="true" aria-label="${title}"><div class="modal-title">${title}</div>${body}<div class="wl-actions wl-right">${locked ? '<button class="btn" data-wl="signout">Sign out</button>' : '<button class="btn" data-wl="close">Close</button>'}${actions}</div></div>`;
  o.querySelectorAll('input[type=password]').forEach(i => { const w = document.createElement('div'); w.className = 'wl-pw'; i.replaceWith(w); w.innerHTML = '<button type="button" data-wl="showpw" aria-label="Show password">Show</button>'; w.prepend(i); });
  o.querySelector('input:not([type=checkbox]),select,button')?.focus();
}
function wlClose() { const o = wl$('wl-modal'); if (o && !o.dataset.locked) o.style.display = 'none'; }
function wlCsv(k) {
  const rows = k === 'team' ? [['Person', 'Role', 'Pod or team', 'Logged minutes', 'Available minutes', 'Client minutes', 'Days submitted', 'Days due', 'Blocked', 'Output'], ...WL.teamData.rows.map(x => [x.name, x.role_label, x.pod || x.team, x.logged, x.available, x.client, x.submitted_days, x.due_days, x.blocked, x.output.map(o => `${o.qty} ${o.unit} (${o.category})${wlExtra(o) ? ` plus ${wlExtra(o)}` : ''}`).join('; ')])]
    : [['Client', 'Minutes', 'Variation minutes', 'Redo minutes', 'Redo minutes, our mistake', 'People', 'Output', ...(WL.clients.cost ? ['Labour cost', 'Minutes without cost', 'Retainer for period'] : [])], ...WL.clients.rows.map(x => [x.name, x.minutes, x.variation, x.rework, x.redo_own, Object.entries(x.people).map(([n, m]) => `${n}: ${m}m`).join('; '), Object.entries(x.output).map(([n, q]) => `${q} ${n}`).join('; '), ...(WL.clients.cost ? [x.cost, x.uncosted, x.retainer ?? ''] : [])])];
  const cell = v => { v = String(v); if (/^[=+\-@\t\r]/.test(v) && isNaN(v)) v = "'" + v; return `"${v.replace(/"/g, '""')}"`; };   // stop spreadsheet formulas hidden in text
  const a = document.createElement('a'), [f, t] = wlRangeOf(k); a.href = URL.createObjectURL(new Blob(['\ufeff' + rows.map(r => r.map(cell).join(',')).join('\r\n')], { type: 'text/csv' })); a.download = `work-log-${k}-${f}-to-${t}.csv`; a.click(); setTimeout(() => URL.revokeObjectURL(a.href), 1000);
}
const wlModalTry = async fn => { try { await fn(); } catch (e) { const x = wl$('wl-merr'); if (x) x.textContent = e.message; else showToast(e.message, 'error'); } };
const WL_ON = {
  tab: v => { WL.tab = v; WL.edit = null; return initWorklog(); }, stab: v => { WL.stab = v; return initWlSetup(); }, pview: v => { WL.pv = v || null; return initWlPerf(); },
  shift: v => { WL.date = wlShift(WL.date, +v); WL.edit = null; return initWorklog(); }, openday: v => { WL.date = v; WL.tab = 'day'; return initWorklog(); },
  mins: v => { wl$('wl-h').value = Math.floor(v / 60); wl$('wl-m').value = v % 60; },
  recent: v => { const r = WL.recent[v]; wlForm({ ...r, kind: r.status === 'completed' ? null : r.kind, minutes: 0, qty: undefined, status: 'completed' }); wl$('wl-h').focus(); },
  edit: (v, id) => { WL.edit = WL.day.logs.find(l => l.id === id); wlForm(); wl$('wl-form').scrollIntoView({ block: 'center' }); wl$('wl-desc').focus(); },
  dup: (v, id) => { WL.edit = null; const l = WL.day.logs.find(x => x.id === id); wlForm({ ...l, minutes: 0, qty: '', status: 'completed', evidence_url: '' }); wl$('wl-form').scrollIntoView({ block: 'center' }); wl$('wl-h').focus(); },
  del: async (v, id) => { const l = WL.day.logs.find(x => x.id === id); if (!confirm(`Delete "${l.description}"?`)) return; await api(`/api/worklog/log/${id}?version=${l.version}`, 'DELETE'); if (WL.edit?.id === id) WL.edit = null; return initWorklog(); },
  canceledit: () => { WL.edit = null; wlForm(); },
  submit: async () => { const tot = WL.day.logs.reduce((a, l) => a + +l.minutes, 0), e = WL.day.expected; if (!confirm(e && tot < e * .75 ? `You logged ${wlHM(tot)} of ${wlHM(e)}. Submit anyway?` : 'Submit this day? You cannot edit it afterwards.')) return; await api('POST', '/api/worklog/submit', { date: WL.date }); showToast('Day submitted'); return initWorklog(); },
  openrev: (v, id) => wlOpenReview(id, v), rev: v => wlModalTry(() => wlModalRev(v)), csv: wlCsv, client: wlClientDetail, card: wlCard, close: wlClose, signout: () => doLogout(),
  savecard: () => wlSaveCard(false), submitcard: () => wlSaveCard(true), stage: v => wlStage(v),
  pshift: v => { const d = WL.pt === 'week' ? wlShift(wlMonday(WL.pk), 7 * v) : (() => { const n = WL.pt === 'month' ? 1 : 3, [y, m] = WL.pt === 'month' ? WL.pk.split('-').map(Number) : [+WL.pk.slice(0, 4), WL.pk.slice(6) * 3 - 2]; return new Date(Date.UTC(y, m - 1 + n * v, 1)).toISOString().slice(0, 10); })(); WL.pk = wlKeyOf(WL.pt, d); return initWlPerf(); },
  savetargets: async () => { await api('PUT', '/api/worklog/targets', { subject: WL.tsub, targets: Object.fromEntries([...document.querySelectorAll('.wl-tg')].map(i => [i.dataset.m, i.value])) }); showToast('Targets saved'); return initWlSetup(); },
  person: openEditUser, saveperson: () => wlModalTry(wlSavePerson), addone: wlAddOne, saveone: () => wlModalTry(wlSaveOne), import: wlImport, doimport: () => wlModalTry(wlDoImport),
  copymade: async () => { await navigator.clipboard.writeText(WL.made.map(x => `${x.name}\t${x.email}\t${x.password}`).join('\n')); showToast('Copied'); },
  resetpw: async () => { if (!confirm(`Reset the password for ${WL.person.name}? They will be signed out.`)) return; const r = await api('PUT', '/api/admin/users/' + WL.person.user_id, { reset_password: 1 }); wlModal('New one-time password', `<p>For ${wlE(WL.person.email)}. Shown only once.</p><p><code>${wlE(r.temp_password)}</code></p>`); },
  onoff: async () => { const on = WL.person.active; if (on && !confirm(`Switch off ${WL.person.name}? They can no longer sign in. Their history stays.`)) return; await api('PUT', '/api/admin/users/' + WL.person.user_id, { active: on ? 0 : 1 }); wlClose(); return curPage === 'admin' ? renderAdmin() : initWlSetup(); },
  clientedit: wlClientEdit, saveclient: () => wlModalTry(async () => { const v = k => wl$('wl-c-' + k); await api(WL.cl ? 'PUT' : 'POST', '/api/worklog/client' + (WL.cl ? '/' + WL.cl : ''), { name: v('n')?.value, service_line: v('s').value, pod: v('p').value, retainer: v('r').value, worklog_only: v('w').checked, active: v('a').checked }); wlClose(); WL.cfg = null; return initWlSetup(); }),
  savesettings: async () => { await api('POST', '/api/worklog/settings', { workdays: [...document.querySelectorAll('.wl-wd:checked')].map(x => +x.value), edit_days: wl$('wl-ed').value }); showToast('Saved'); },
  addoff: async () => { await api('POST', '/api/worklog/calendar', { from: wl$('wl-cf').value, to: wl$('wl-ct').value, user_id: wl$('wl-cu').value, label: wl$('wl-cl').value }); return initWlSetup(); }, deloff: async v => { await api('/api/worklog/calendar/' + v, 'DELETE'); return initWlSetup(); },
  forcework: async v => { await api('POST', '/api/worklog/calendar', { from: v, user_id: '*work', label: 'Normal working day' }); return initWlSetup(); },
  addcat: async () => { await api('POST', '/api/worklog/category', { job_role: wl$('wl-nr').value, name: wl$('wl-nn').value, units: wl$('wl-nu').value }); return initWlSetup(); }, catoff: async (v, id, el) => { await api('PUT', '/api/worklog/category/' + encodeURIComponent(v), { active: +el.dataset.on }); return initWlSetup(); },
  showpw: (v, id, b) => { const i = b.previousElementSibling, show = i.type === 'password'; i.type = show ? 'text' : 'password'; b.textContent = show ? 'Hide' : 'Show'; b.setAttribute('aria-label', `${b.textContent} password`); },
  copylink: async () => { await navigator.clipboard.writeText(WL.req.link); showToast('Link copied'); },
  savejoin: async () => { await api('PUT', '/api/worklog/requests', { on: wl$('wl-jon').checked, domains: wl$('wl-jd').value }); showToast('Saved'); return initWlSetup(); },
  openreq: wlOpenRequest, decide: v => wlModalTry(() => wlDecide(v)),
  brandask: wlBrandAsk, brandset: () => wlModalTry(async () => { const b = WL.sw, on = !+b.active; await api('PUT', '/api/worklog/brand/' + b.id, { active: on }); wlClose(); showToast(`${b.name} is ${on ? 'active' : 'inactive'}`); WL.cfg = null; allBrands = await api('/api/brands'); return initWlClients(); }),
  merge: wlMergeAsk, domerge: () => wlModalTry(async () => { await api('POST', '/api/worklog/merge', { keep: WL.dup.keep, remove: WL.dup.remove }); wlClose(); showToast('Merged into one client'); WL.cfg = null; allBrands = await api('/api/brands'); return initWlSetup(); }),
  savepw: () => wlModalTry(async () => { if (wl$('wl-pw1').value !== wl$('wl-pw2').value) throw new Error('The new passwords do not match'); await api('POST', '/api/auth/change-password', { current_password: wl$('wl-pw0').value, new_password: wl$('wl-pw1').value }); if (CU.must_change_pw) return location.reload(); wlClose(); showToast('Password changed'); }),
};
async function wlModalRev(v) { const d = WL.rev; await api('POST', '/api/worklog/review', { user_id: d.user_id, date: d.date, do: v, reason: wl$('wl-reason')?.value || '', items: v === 'review' ? wlApproval() : undefined }); wlClose(); showToast({ review: 'Work and time approved', return: 'Returned', reopen: 'Opened for editing', leave: 'Marked as leave', unleave: 'Leave removed' }[v]); return initWlTeam(); }

document.addEventListener('click', e => { if (e.target.id === 'wl-modal') return wlClose(); const b = e.target.closest('[data-wl]'); if (!b || b.disabled) return; const h = WL_ON[b.dataset.wl]; if (h) wlTry(() => h(b.dataset.v, b.dataset.id, b), b.tagName === 'BUTTON' ? b : null); });
document.addEventListener('keydown', e => { if (e.key === 'Escape') wlClose(); if (e.key === 'Enter' && e.target.matches?.('tr[data-wl]')) e.target.click(); });
document.addEventListener('submit', e => { if (e.target.id === 'wl-form') { e.preventDefault(); wlSave(e.target.querySelector('[type=submit]')); } });
document.addEventListener('change', e => {
  const t = e.target, go = fn => wlTry(fn);
  if (t.id === 'wl-date' && t.value) { WL.date = t.value; WL.edit = null; go(initWorklog); } if (t.id === 'wl-month' && t.value) { WL.month = t.value; go(initWorklog); }
  if (t.id === 'wl-ptype') { WL.pt = t.value; if (WL.pt !== 'custom') WL.pk = wlKeyOf(WL.pt, WL.cfg.today); go(initWlPerf); } if ((t.id === 'wl-pf' || t.id === 'wl-pto') && t.value) { WL.pr[t.id === 'wl-pf' ? 0 : 1] = t.value; go(initWlPerf); } if (t.id === 'wl-tsub') { WL.tsub = t.value; go(initWlSetup); } if (t.id === 'wl-cat') wlQty(); if (t.id === 'wl-st' && wl$('wl-qty')) { const q = wl$('wl-qty'); if (t.value !== 'completed') q.value = 0; else if (!+q.value) q.value = 1; } if (t.id === 'wl-inc') { WL.inc = t.value; go(initWlClients); } if (t.id === 'wl-teamg') { WL.teamG = t.value; go(initWlTeam); }
  if (t.id === 'wl-p-all') wl$('wl-p-br').hidden = t.checked;
  if (t.id === 'wl-p-j' && t.value) { const r = WL.setup.roles[t.value]; document.querySelectorAll('.wl-pg').forEach(c => c.checked = r.pages.includes(c.value)); if (!wl$('wl-p-l').disabled) wl$('wl-p-l').value = r.app; }
  if (t.dataset?.range && t.value) { WL[t.dataset.range + 'R'][+t.dataset.i] = t.value; go(t.dataset.range === 'team' ? initWlTeam : initWlClients); }
});
