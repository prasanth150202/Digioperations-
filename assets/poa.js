'use strict';
// Monthly plan of action: brand profile → products → what the data says → monthly inputs → approvals → plan (api/poa.php).
// Fields carry data-p, the path of their value in POA (for example "profile.tone"); poaEdit() writes it.

const POA = { brand: '', month: '', step: 1, tab: 'overview', ctx: null, dirty: {}, busy: '', open: {}, pick: {}, missing: null, notes: '', load: 0, pull: '' };
const poaH = s => String(s ?? '').replace(/[&<>"']/g, c => ({ '&': '&amp;', '<': '&lt;', '>': '&gt;', '"': '&quot;', "'": '&#39;' }[c]));
const poaRs = n => '₹' + Math.round(Number(n) || 0).toLocaleString('en-IN');
const poaMon = m => new Date(m.slice(0, 7) + '-01T00:00:00').toLocaleDateString('en-IN', { month: 'long', year: 'numeric' });
const poaSum = o => Object.values(o || {}).reduce((a, b) => a + (Number(b) || 0), 0);
const poaTok = t => t && (t.in + t.out) ? `${(t.in + t.out).toLocaleString('en-IN')} tokens (${t.in.toLocaleString('en-IN')} in, ${t.out.toLocaleString('en-IN')} out)` : '';
const poaPost = (action, body) => api('/api/poa?action=' + action, 'POST', { brand_id: POA.brand, ...body });
const POA_GOALS = ['Get new customers', 'Grow repeat orders', 'Launch a product', 'Clear stock', 'Improve website conversion'];
const POA_ROLE_HELP = { Scale: 'Proven, gets most of the spend', Test: 'New product, persona or angle', Maintain: 'Keep running on low spend', Skip: 'Not this month' };
const POA_PER = [['name', 'Persona name'], ['who', 'Who they are'], ['pain', 'Pain point'], ['value', 'Value proposition'], ['objection', 'Why they hesitate'], ['proof', 'Proof'], ['angle', 'Best angle']];

function initPoaPage() {
  const d = new Date();
  if (d.getDate() > 20) d.setMonth(d.getMonth() + 1, 1);   // late in the month people plan the next one
  POA.month ||= `${d.getFullYear()}-${String(d.getMonth() + 1).padStart(2, '0')}`;
  const want = activeBrand?.id || POA.brand;
  if (want !== POA.brand || !POA.ctx) { POA.brand = want; poaLoad(); } else poaDraw();
}

async function poaLoad(step) {
  POA.ctx = null; POA.dirty = {}; POA.missing = null; POA.pick = {}; POA.open = {}; POA.notes = ''; POA.hold = null;
  if (!POA.brand) return poaDraw();
  const n = ++POA.load; poaDraw();
  try {
    const c = await api(`/api/poa?action=context&brand_id=${POA.brand}&month=${POA.month}`);
    if (n !== POA.load || !c) return;
    POA.ctx = c; c.inputs ||= poaNewInputs(c); poaSyncInputs();
    if (c.poa?.old) c.poa = null;   // sample-text plans open from History only
    POA.step = step || (c.poa ? 6 : poaHasReview(c.review) ? 5 : c.profile_status !== 'approved' ? 1 : c.products.some(p => p.status === 'approved') ? 3 : 2);
    if (c.data.due) setTimeout(poaPull, 300);
    POA.tab = 'overview';
  } catch (e) { if (n === POA.load) POA.ctx = { error: e.message }; }
  poaDraw();
}
function poaNewInputs(c) {
  const b = c.budget || {};
  return { targets: { revenue: b.revenue || 0, roas: b.revenue ? b.roas : 0, cpa: 0, aov: 0 }, budgets: { ads: {}, ugc: 0, influencer: 0, shipping: 0 }, products: [], goal: '', offer: '', discount_cap: '', problems: '', fixes: '', competitors: c.profile.competitors || '', notes: '', angles: 3, languages: [], team: Array.isArray(c.last_team) ? {} : c.last_team };
}
/** Give every product and channel a line in the inputs. PHP sends empty maps as []. */
function poaSyncInputs() {
  const c = POA.ctx, i = c.inputs;
  if (Array.isArray(i.budgets.ads)) i.budgets.ads = {};
  if (Array.isArray(i.team)) i.team = {};
  i.languages ||= []; i.angles ||= 3;
  c.profile.channels.forEach(ch => { i.budgets.ads[ch] ??= 0; });
  i.products = i.products.filter(p => c.products.some(x => x.id === p.id));
  c.products.forEach(p => { if (!i.products.some(x => x.id === p.id)) i.products.push({ id: p.id, role: 'Skip', personas: [], budget: 0, note: '' }); });
}
const poaCanLeave = () => !Object.keys(POA.dirty).length || confirm('You have changes that are not saved. Leave without saving?');
function poaPickBrand(id) { if (!poaCanLeave()) return poaDraw(); POA.brand = id; POA.dirty = {}; const b = allBrands.find(x => x.id === id); if (b && activeBrand?.id !== id) { POA.ctx = null; selectBrand(id); } else poaLoad(); }
function poaPickMonth(m) { if (!m || !poaCanLeave()) return poaDraw(); POA.month = m; poaLoad(); }
function poaGo(s) { POA.step = s; poaDraw(); document.getElementById('page-poa').scrollTop = 0; }

// ── Drawing ──────────────────────────────────────────────────
function poaDraw() {
  const el = document.getElementById('page-poa'), c = POA.ctx, y = el.scrollTop, tw = el.querySelector('.poa-tw')?.scrollLeft || 0;
  const head = `<div class="page-hd"><div><div class="page-title">Monthly plan of action</div><div class="page-sub">A plan built from each brand's own profile, products and budget</div></div>
    <div class="poa-top"><div class="field"><label for="poa-b">Brand</label><select id="poa-b" onchange="poaPickBrand(this.value)"><option value="">Choose a brand</option>${allBrands.map(b => `<option value="${b.id}"${b.id === POA.brand ? ' selected' : ''}>${poaH(b.name)}</option>`).join('')}</select></div>
    <div class="field"><label for="poa-m">Month</label><input type="month" id="poa-m" value="${POA.month}" onchange="poaPickMonth(this.value)"></div>
    <button class="btn" onclick="poaHistory()"${POA.brand ? '' : ' disabled'}>History</button></div></div>`;
  let body;
  if (!POA.brand) body = '<div class="card"><h3>Choose a brand to start</h3><p class="hint">Each brand has its own profile, products and plan.</p></div>';
  else if (!c) body = '<div class="card"><span class="spinner"></span> Loading…</div>';
  else if (c.error) body = `<div class="poa-note bad">Could not load this brand: ${poaH(c.error)}</div><button class="btn" onclick="poaLoad()">Try again</button>`;
  else {
    const ap = c.products.filter(p => p.status === 'approved').length, on = c.inputs.products.filter(p => p.role !== 'Skip').length;
    const steps = [['Brand profile', c.profile_status === 'approved' ? 'Approved' : c.profile_status === 'draft' ? 'Draft, not approved' : 'Not started', c.profile_status === 'approved'],
      ['Products', c.products.length ? `${ap} ready to use` : 'None yet', ap > 0], ['Data', c.data.at ? poaAgo(c.data.at).replace('Data from ', '') : 'No data yet', !!c.data.at], ['Monthly inputs', on ? `${on} product${on > 1 ? 's' : ''} this month` : 'Not filled', on > 0 && c.inputs.targets.revenue > 0],
      ['Approve', poaLeft().length ? `${POA_PARTS.length - poaLeft().length} of ${POA_PARTS.length} approved` : 'All approved', !poaLeft().length],
      ['Plan', c.poa ? (c.poa.old ? 'Old version' : 'Ready to edit') : 'Not generated', !!c.poa && !c.poa.old]];
    const un = poaUnsaved(true).map(x => x[1]); steps.forEach((s, i) => { if (un.includes(i + 1)) s[1] = 'Changes not saved'; });
    body = `<div class="poa-steps">${steps.map(([t, s, ok], i) => `<button class="poa-step${POA.step === i + 1 ? ' on' : ''}${ok ? ' ok' : ''}" onclick="poaGo(${i + 1})"><i>${ok ? '✓' : i + 1}</i><span>${t}<small>${s}</small></span></button>`).join('')}</div>`
      + (POA.busy ? `<div class="poa-note"><span class="spinner"></span> ${poaH(POA.busy)}</div>` : '') + poaHoldNote() + [poaProfileView, poaProductsView, poaDataView, poaInputsView, poaApproveView, poaPlanView][POA.step - 1]();
  }
  el.innerHTML = `<div class="poa">${head}${body}</div>`;
  if (POA.busy) el.querySelectorAll('.poa .btn:not([data-live])').forEach(b => { b.disabled = true; });
  el.scrollTop = y; const t = el.querySelector('.poa-tw'); if (t) t.scrollLeft = tw;
}
function poaField(path, label, o = {}) {
  const v = poaGet(path), id = 'poa-' + path.replace(/[^\w]+/g, '-');
  const at = `id="${id}" data-p="${poaH(path)}"${o.type === 'num' ? ' data-num="1" inputmode="decimal"' : ''}${o.list ? ' data-list="1"' : ''}`;
  const val = o.list ? (v || []).join(', ') : o.type === 'num' ? (v || '') : v ?? '';
  const f = o.options ? `<select ${at}><option value="">Choose</option>${[...new Set([...o.options, ...(v ? [v] : [])])].map(x => `<option${x === v ? ' selected' : ''}>${poaH(x)}</option>`).join('')}</select>`
    : o.long ? `<textarea ${at} rows="3" placeholder="${poaH(o.hint || '')}">${poaH(val)}</textarea>` : `<input ${at} type="${o.colour ? 'color' : 'text'}" value="${poaH(val)}" placeholder="${poaH(o.hint || '')}">`;
  return `<div class="field${String(v).includes('Ask the client:') ? ' ask' : ''}"><label for="${id}">${poaH(label)}${o.need ? ' *' : ''}</label>${f}${o.under ? `<div class="field-hint">${poaH(o.under)}</div>` : ''}</div>`;
}
// Paths are split on "." except inside [..], so a channel or heading may itself contain a dot.
const poaPath = p => (p.match(/\[[^\]]*\]|[^.[]+/g) || []).map(k => k.startsWith('[') ? k.slice(1, -1) : k);
const poaGet = p => poaPath(p).reduce((o, k) => o?.[k], POA.ctx);
document.addEventListener('input', e => {
  const el = e.target, p = el.dataset?.p;
  if (!p || !el.closest('#page-poa') || !POA.ctx) return;
  const k = poaPath(p), last = k.pop(), o = k.reduce((a, x) => a[x] ??= {}, POA.ctx);
  o[last] = el.type === 'checkbox' ? el.checked : el.dataset.num ? Number(el.value.replace(/[^\d.]/g, '')) || 0 : el.dataset.list ? el.value.split(',').map(s => s.trim()).filter(Boolean) : el.value;
  if (k[0] === 'review') { poaTouch(k[1]); const t = k[1] === 'channels' && document.getElementById('poa-chsum'); if (t) t.innerHTML = poaChSum(); return; }
  POA.dirty[k[0] || last] = 1;
  if (k[0] === 'products') POA.dirty['product' + k[1]] = 1;
  const s = document.getElementById('poa-state'); if (s) s.textContent = 'Changes not saved';
  if (k[0] === 'inputs') { const t = document.getElementById('poa-totals'); if (t) t.innerHTML = poaTotals(); }
});

/** Run one request: show what is happening, stop double clicks, and say what went wrong. */
async function poaRun(msg, fn) {
  if (POA.busy) return;
  POA.busy = msg; poaDraw();
  const brand = POA.brand;
  try { await fn(); } catch (e) { showToast(e.message, 'error'); POA.err = e.message; connRetry(() => poaRun(msg, fn)); }
  POA.busy = '';
  if (brand === POA.brand) poaDraw();
}

/** A product someone added but never filled in: nothing to save. */
const poaBlank = p => !p.id && !p.name.trim() && !p.details.personas.length && !Object.values(p.details).some(v => v && !Array.isArray(v));
/** Edits on other steps that are not saved yet: [what it is, step]. Monthly inputs save themselves on the way to the plan. */
function poaUnsaved(all) {
  const c = POA.ctx, o = [], d = POA.dirty; if (!c || c.error) return o;
  if (d.profile) o.push(['Brand profile', 1]);
  c.products.forEach((p, i) => { if (d['product' + i] && !poaBlank(p) || !p.id && !poaBlank(p)) o.push([`Products: ${p.name || 'new product'}`, 2]); });
  if (d.data) o.push(['Competitors, in Data', 3]);
  if (all && d.inputs) o.push(['Monthly inputs', 4]);
  if (all && Object.keys(d).some(k => k.startsWith('review_'))) o.push(['Approve', 5]);
  if (d.poa) o.push(['The open plan', 6]);
  return o;
}
/** Go on when everything is saved; otherwise say what is not, with one button that saves it and goes on. */
function poaWhenSaved(next) { if (POA.busy) return; if (!poaUnsaved().length) { POA.hold = null; return next(); } POA.hold = next; poaDraw(); document.getElementById('page-poa').scrollTop = 0; }
function poaHoldNote() {
  const l = POA.hold ? poaUnsaved() : []; if (!l.length) { POA.hold = null; return ''; }
  return `<div class="poa-note warn" role="alert"><b>These changes are not saved yet:</b><ul>${l.map(([t, s]) => `<li>${poaH(t)} <button class="btn sm" onclick="poaGo(${s})">Look at it</button></li>`).join('')}</ul><div class="poa-acts" style="margin-top:10px"><button class="btn primary" onclick="poaSaveRest()">Save and continue</button><button class="btn" onclick="POA.hold=null;poaDraw()">Not now</button></div></div>`;
}
async function poaSaveRest() {
  const next = POA.hold; let ok = false;
  await poaRun('Saving…', async () => {
    const c = POA.ctx, d = POA.dirty;
    if (d.profile) { const r = await poaPost('save_profile', { profile: c.profile, approve: c.profile_status === 'approved' }); c.profile = r.profile; c.profile_status = r.status; delete d.profile; poaSyncInputs(); }
    for (let i; (i = c.products.findIndex((p, n) => !poaBlank(p) && (d['product' + n] || !p.id))) >= 0;) { const p = c.products[i]; poaTakeProducts((await poaPost('save_product', { product: p, approve: p.status === 'approved' })).products, i); }
    if (d.data) { c.data.competitors = (await poaPost('save_competitors', { list: c.data.competitors.list })).competitors; delete d.data; }
    if (d.poa) await poaStorePlan();
    ok = true;
  });
  if (ok && next) { POA.hold = null; next(); }
}

// ── Step 1 ───────────────────────────────────────────────────
function poaProfileView() {
  const c = POA.ctx, t = { competitors: 'Competitors', website: 'Website', retention: 'Retention', ugc: 'UGC sheet', influencer: 'Influencer sheet' }, ok = c.profile_status === 'approved';
  const f = Object.entries(c.profile_fields), box = ([k, [h, hint, need]]) => poaField('profile.' + k, h, { long: 1, hint, need });
  return poaGuide(ok ? 'This brand is set up. Come back only when something about the brand changes.' : 'Do this once for each brand: let AI draft it, correct what is wrong, then approve.', ok && ['Next: Products', 2])
    + poaFold('draft', ok ? 'Draft again with AI' : 'Draft it with AI', 'AI reads the website, products and past results. It writes "Ask the client" where it does not know.', `
      <div class="poa-grid">${poaField('profile.website', 'Website', { hint: 'https://' })}<div class="field"><label for="poa-notes">Notes from your team</label><textarea id="poa-notes" rows="3" oninput="POA.notes=this.value" placeholder="What the website does not say: margins, founder's wishes, past results">${poaH(POA.notes)}</textarea></div></div>
      <div class="poa-acts"><button class="btn primary" onclick="poaDraftProfile()">${ok ? 'Draft again' : 'Draft profile'}</button></div>`, !ok)
    + `<div class="card"><h3>About the brand</h3><p class="hint">Everything in the plan follows this. Fields marked * are needed.</p>
      <div class="poa-grid">${f.filter(x => x[1][2]).map(box).join('')}${poaField('profile.channels', 'Ad channels in use', { list: 1, need: 1, hint: 'Meta, Google', under: 'Separate with commas. Each one gets a budget line.' })}</div></div>`
    + poaFold('more', 'Proof, past results and creators (optional)', 'These make the plan more specific.', `<div class="poa-grid">${f.filter(x => !x[1][2]).map(box).join('')}</div>`)
    + poaFold('setup', 'Tabs and colour (optional)', 'AI has already chosen these for the brand. Communication and Creative are always there.', `
      ${Object.entries(t).map(([k, l]) => `<label class="poa-chk"><input type="checkbox" data-p="profile.tabs.${k}"${c.profile.tabs[k] ? ' checked' : ''}>${l}</label>`).join('')}
      <div class="poa-grid">${poaField('profile.colour', 'Brand colour for the Excel file', { colour: 1 })}</div>`)
    + `<div class="poa-bar"><span class="sp" id="poa-state">${POA.dirty.profile ? 'Changes not saved' : ok ? 'Approved' + (c.profile_by ? ' by ' + poaH(c.profile_by) : '') : 'Not approved yet'}</span>
      ${ok ? '' : '<button class="btn" onclick="poaSaveProfile(false)">Save as draft</button>'}<button class="btn primary" onclick="poaSaveProfile(true)">${ok ? 'Save changes' : 'Approve profile'}</button></div>`;
}
/** One line that says what to do on this step, with a button to the next step once this one is done. */
function poaGuide(text, next) { return `<div class="poa-guide"><span>${text}</span>${next ? `<button class="btn primary" onclick="poaGo(${next[1]})">${next[0]}</button>` : ''}</div>`; }
/** A card that stays folded until opened, and remembers it when the page is drawn again. */
function poaFold(key, title, hint, html, open) { return `<details class="card poa-fold"${(POA.open[key] ?? open) ? ' open' : ''} ontoggle="POA.open['${key}']=this.open"><summary><h3>${title}</h3><span>${hint}</span></summary>${html}</details>`; }
function poaDraftProfile() {
  const c = POA.ctx, filled = Object.keys(c.profile_fields).some(k => c.profile[k]);
  if (filled && !confirm('This replaces what is in the profile fields. Nothing is saved until you press save. Continue?')) return;
  poaRun('Reading the brand and drafting its profile. This can take a minute.', async () => {
    const r = await poaPost('draft_profile', { website: c.profile.website, notes: POA.notes });
    c.profile = r.profile; POA.dirty.profile = 1; poaSyncInputs();
    showToast(r.site_read || !c.profile.website ? 'Draft ready. Check it, then approve.' : 'Draft ready, but the website could not be read. Check it carefully.');
  });
}
function poaSaveProfile(approve) {
  poaRun(approve ? 'Approving…' : 'Saving…', async () => {
    const r = await poaPost('save_profile', { profile: POA.ctx.profile, approve });
    POA.ctx.profile = r.profile; POA.ctx.profile_status = r.status; POA.ctx.profile_by = CU?.name || ''; delete POA.dirty.profile; poaSyncInputs();
    showToast(approve ? 'Profile approved' : 'Saved as draft'); if (approve) POA.step = 2;
  });
}

// ── Step 2 ───────────────────────────────────────────────────
function poaProductsView() {
  const c = POA.ctx, n = Object.values(POA.pick).filter(Boolean).length, all = c.products.map((p, i) => [p, i]), ready = c.products.some(p => p.status === 'approved');
  const used = all.filter(([p, i]) => !p.id || p.status === 'approved' || p.details.personas.length || POA.dirty['product' + i]), rest = used.length ? all.filter(x => !used.includes(x)) : [];
  const cards = l => l.map(([p, i]) => poaProductCard(p, i)).join('');
  return poaGuide(!c.products.length ? 'Bring in this brand\'s products, or add them by hand.' : ready ? 'These products are ready. You choose which ones to run in Monthly inputs.' : 'Tick the products you plan to advertise and draft their personas. Leave copies and old items alone.', ready && ['Next: Data', 3])
    + `<div class="poa-acts" style="margin:0 0 16px"><button class="btn${n ? ' primary' : ''}" onclick="poaDraftPersonas()"${n ? '' : ' disabled'}>Draft personas with AI${n ? ` (${n})` : ''}</button>${n ? `<button class="btn danger" onclick="poaDeleteTicked()">Remove ticked (${n})</button>` : ''}<span style="flex:1"></span>
      <button class="btn" onclick="poaAddProduct()">Add a product</button><button class="btn" onclick="poaImport(false)">From Price Catalog</button>${c.can_shopify ? '<button class="btn" onclick="poaImport(true)">From Shopify</button>' : ''}</div>`
    + cards(used.length ? used : all) + (rest.length ? poaFold('rest', `Other products (${rest.length})`, 'Not used in plans. Tick one to draft its personas, or remove it.', cards(rest)) : '');
}
function poaDeleteTicked() {
  const ids = Object.keys(POA.pick).filter(k => POA.pick[k]), names = POA.ctx.products.filter(p => ids.includes(p.id)).map(p => p.name);
  if (!confirm(`Remove these from POA, with their personas?\n\n${names.join('\n')}\n\nThe Price Catalog and Shopify are not changed.`)) return;
  poaRun('Removing…', async () => { for (const id of ids) { const i = POA.ctx.products.findIndex(p => p.id === id), r = await poaPost('delete_product', { id }); poaTakeProducts(r.products, i); delete POA.pick[id]; } });
}
function poaProductCard(p, i) {
  const open = POA.open[p.id || 'new' + i], d = p.details, at = `products.${i}.details.`;
  return `<section class="poa-prod"><header>${p.id ? `<input type="checkbox" aria-label="Choose ${poaH(p.name)} for AI" onchange="poaTick('${p.id}',this)"${POA.pick[p.id] ? ' checked' : ''}>` : ''}<b>${poaH(p.name || 'New product')}</b>${d.price ? `<span>${poaRs(d.price)}</span>` : ''}
      <span class="pill ${p.status === 'approved' ? 'good' : 'warn'}">${p.status === 'approved' ? 'Ready' : d.personas.length ? 'Check the personas' : 'No personas yet'}</span><span>${d.personas.map(x => poaH(x.name)).join(', ')}</span><span class="sp"></span>
      <button class="btn sm" data-live aria-expanded="${!!open}" onclick="poaToggle('${p.id || 'new' + i}')">${open ? 'Close' : p.status !== 'approved' && d.personas.length ? 'Check' : 'Open'}</button></header>
    ${open ? `<div><div class="poa-grid s" style="margin-top:12px">${poaField(`products.${i}.name`, 'Product name')}${poaField(at + 'price', 'Selling price (₹)', { type: 'num' })}${poaField(at + 'cost', 'Cost (₹)', { type: 'num' })}${poaField(at + 'type', 'Type', { options: ['Main product', 'Supporting product', 'New launch', 'Combo'] })}${poaField(at + 'stock', 'Stock', { hint: 'e.g. 400 units, low' })}</div>
      <div class="poa-grid" style="margin-top:14px">${poaField(at + 'facts', 'Known facts', { long: 1, hint: 'Material, ingredients, size, tests, reviews, what is special' })}${poaField(at + 'last_result', 'Last result', { long: 1, hint: 'When it was tested and what happened' })}${poaField(at + 'winning_angle', 'Angle that worked', { long: 1 })}</div>
      ${d.personas.map((x, j) => `<div class="poa-per"><div class="poa-grid">${POA_PER.map(([k, l], n) => poaField(`${at}personas.${j}.${k}`, l, { long: n > 0 })).join('')}</div><button class="btn sm danger" style="margin-top:10px" onclick="poaPersona(${i},${j})">Remove persona</button></div>`).join('')}
      <div class="poa-acts">${d.personas.length < 3 ? `<button class="btn" onclick="poaPersona(${i})">Add persona</button>` : ''}<button class="btn" onclick="poaSaveProduct(${i},false)">Save as draft</button><button class="btn primary" onclick="poaSaveProduct(${i},true)">Save and approve</button><button class="btn danger" onclick="poaDeleteProduct(${i})">Delete</button></div></div>` : ''}</section>`;
}
function poaToggle(id) { POA.open[id] = !POA.open[id]; poaDraw(); }
function poaTick(id, el) { if (el.checked && Object.values(POA.pick).filter(Boolean).length >= 5) { el.checked = false; return showToast('Choose up to 5 at a time', 'error'); } POA.pick[id] = el.checked; poaDraw(); }
function poaPersona(i, j) { const l = POA.ctx.products[i].details.personas; if (j === undefined) l.push(Object.fromEntries(POA_PER.map(([k]) => [k, '']))); else l.splice(j, 1); POA.dirty.products = POA.dirty['product' + i] = 1; poaDraw(); }
function poaAddProduct() { const l = POA.ctx.products; l.push({ id: '', name: '', status: 'draft', details: { price: 0, cost: 0, type: '', stock: '', facts: '', last_result: '', winning_angle: '', personas: [] } }); POA.open['new' + (l.length - 1)] = true; POA.dirty.products = 1; poaDraw(); }
/** Take the server's product list but keep edits in other open cards. */
function poaTakeProducts(list, saved) {
  const old = POA.ctx.products, keep = {};
  old.forEach((p, i) => { if (i !== saved && POA.dirty['product' + i] && p.id) keep[p.id] = p; });
  const fresh = old.filter((p, i) => !p.id && i !== saved);
  Object.keys(POA.dirty).filter(k => k.startsWith('product')).forEach(k => delete POA.dirty[k]);
  POA.ctx.products = list.map(p => keep[p.id] || p).concat(fresh);
  POA.ctx.products.forEach((p, i) => { if (!p.id) POA.open['new' + i] = true; if (!p.id || keep[p.id]) POA.dirty.products = POA.dirty['product' + i] = 1; });
  poaSyncInputs();
}
function poaSaveProduct(i, approve) {
  const p = POA.ctx.products[i];
  poaRun('Saving…', async () => { const r = await poaPost('save_product', { product: p, approve }); poaTakeProducts(r.products, i); POA.open[r.id] = !approve; showToast(approve ? `${p.name} approved` : 'Saved as draft'); });
}
function poaDeleteProduct(i) {
  const p = POA.ctx.products[i];
  if (!p.id) {   // the marks for unsaved products go by position, so set them again without this one
    const l = POA.ctx.products, had = l.filter((x, n) => n !== i && POA.dirty['product' + n]);
    Object.keys(POA.dirty).filter(k => k.startsWith('product')).forEach(k => delete POA.dirty[k]); delete POA.open['new' + i];
    l.splice(i, 1); l.forEach((x, n) => { if (!x.id) POA.open['new' + n] = true; if (had.includes(x)) POA.dirty.products = POA.dirty['product' + n] = 1; });
    return poaDraw();
  }
  if (!confirm(`Delete ${p.name} and its personas from POA? Plans already made keep it.`)) return;
  poaRun('Deleting…', async () => { const r = await poaPost('delete_product', { id: p.id }); poaTakeProducts(r.products, i); delete POA.pick[p.id]; });
}
function poaImport(shopify) {
  poaRun(shopify ? 'Reading products from Shopify…' : 'Reading the Price Catalog…', async () => {
    if (shopify) await api(`/api/pricing/${POA.ctx.brand.slug}/sync_shopify`, 'POST');
    const r = await poaPost('import_products', {}); poaTakeProducts(r.products);
    showToast(r.added ? `${r.added} product${r.added > 1 ? 's' : ''} added${r.skipped ? `, ${r.skipped} without a real name left out` : ''}` : r.skipped ? 'The Price Catalog only has products without a real name. Name them there or add them here.' : 'No new products found');
  });
}
function poaDraftPersonas() {
  const ids = Object.keys(POA.pick).filter(k => POA.pick[k]), has = POA.ctx.products.filter(p => ids.includes(p.id) && p.details.personas.length);
  if (POA.ctx.products.some((p, i) => ids.includes(p.id) && POA.dirty['product' + i])) return showToast('Save your changes to the ticked products first', 'error');
  if (has.length && !confirm(`This replaces the personas of ${has.map(p => p.name).join(', ')}. Continue?`)) return;
  poaRun('Drafting personas. This can take a minute.', async () => { const r = await poaPost('draft_personas', { ids }); poaTakeProducts(r.products); POA.pick = {}; ids.forEach(id => { POA.open[id] = true; }); showToast(`Personas drafted for ${r.drafted} product${r.drafted > 1 ? 's' : ''}. Check and approve them.`); });
}

// ── Step 3: what the data says ───────────────────────────────
const poaAgo = t => { if (!t) return 'No data yet'; const d = new Date(t * 1000), n = new Date(); return `Data from ${d.toDateString() === n.toDateString() ? 'today' : d.toLocaleDateString('en-IN', { day: 'numeric', month: 'short' })}, ${d.toLocaleTimeString('en-IN', { hour: 'numeric', minute: '2-digit' })}`; };
const poaPc = (a, b) => b ? (a / b * 100).toFixed(1) + '%' : '–';
/** Fill what is old, one small part at a time, while the person keeps working. The server refuses a second run. */
async function poaPull(refresh) {
  const brand = POA.brand, say = t => { POA.pull = t; const e = document.getElementById('poa-pull'); if (e) e.innerHTML = poaPullText(); };
  if (POA.pull) return;
  say('Getting new data…'); let wait = 0;
  try {
    for (let i = 0; i < 40 && brand === POA.brand; i++) {
      const r = await poaPost('data_pull', { month: POA.month, refresh: !!refresh });
      if (r.busy) { if (++wait > 6) { showToast('Another brand is being updated. Try again in a few minutes.'); break; } await new Promise(f => setTimeout(f, 8000)); continue; }
      if (r.data) { if (brand === POA.brand && POA.ctx) { r.data.competitors = POA.dirty.data ? POA.ctx.data.competitors : r.data.competitors; POA.ctx.data = r.data; } break; }
      say(`Getting ${r.next}… ${r.left} left`); await new Promise(f => setTimeout(f, 1000));
    }
  } catch (e) { showToast(e.message, 'error'); }
  POA.pull = '';
  if (brand !== POA.brand) return;
  const typing = document.activeElement?.closest?.('#page-poa')?.contains(document.activeElement) && document.activeElement.dataset?.p;
  if (POA.step === 3 && !POA.busy && !typing) poaDraw(); else say('');
}
function poaPullText() { const d = POA.ctx.data; return POA.pull ? `<span class="spinner"></span> ${poaH(POA.pull)}` : `${poaAgo(d.at)}. New data comes once a day, when someone opens the brand.`; }
function poaDataView() {
  const d = POA.ctx.data, s = d.show, v = s.visits?.now, slug = POA.ctx.brand.slug, r = d.reality;
  const T = (head, rows) => rows.length ? `<div class="poa-tw"><table class="poa-t num"><thead><tr>${head.map(h => `<th>${h}</th>`).join('')}</tr></thead><tbody>${rows.map(x => `<tr>${x.map(c => `<td class="plain">${poaH(c)}</td>`).join('')}</tr>`).join('')}</tbody></table></div>` : '<p class="hint">No data yet.</p>';
  const E = o => Object.entries(o || {}), fun = o => E(o).map(([k, x]) => [k, x.visits, x.cart, x.checkout, x.bought, poaPc(x.bought, x.visits)]), H = ['Visits', 'Added to cart', 'Reached checkout', 'Orders', 'Visits that buy'];
  const conn = { shopify: 'shopify', meta: 'meta', clarity: 'clarity' };
  const src = E(d.sources).map(([k, [n, on]]) => on ? `<span class="pill good">${n}</span>` : conn[k] && connMay(k) ? `<button class="btn sm" onclick="connRetry(()=>poaPull(true));connOpen('${conn[k]}','${poaH(slug)}')">Connect ${n}</button>` : `<span class="pill">${n}: not set up</span>`).join(' ');
  const err = E(d.errors), rep = E(s.repeat?.groups).map(([, g]) => [g.cohort_month, g.cohort_size, ...g.months.slice(1).map(x => x === null ? '' : (Math.round(x * 10) / 10) + '%')]);
  return poaGuide('Real numbers from the store and ads, for the last 28 days. The plan is written from these.', ['Next: Monthly inputs', 4])
    + `<div class="card"><div class="poa-top" style="justify-content:space-between"><div id="poa-pull" aria-live="polite">${poaPullText()}</div><button class="btn sm" data-live onclick="poaPull(true)">Refresh data</button></div><div class="poa-acts">${src}</div>
      ${err.length ? `<div class="poa-note warn" style="margin:14px 0 0"><b>Not updated this time. The last saved numbers are used:</b><ul>${err.map(([k, m]) => `<li>${poaH(k)}: ${poaH(m)}</li>`).join('')}</ul>${connButtons(err.map(x => x[1]), slug)}</div>` : ''}</div>
    <div class="card"><h3>What needs attention</h3><p class="hint">Worked out from the numbers, biggest effect on sales first. Amounts are estimates for four weeks.</p>
      ${d.findings.length ? `<ol class="poa-find">${d.findings.slice(0, POA.open.find ? 99 : 6).map(f => `<li><div><b>${poaH(f.title)}</b> <span class="pill">${poaH(f.area)}</span>${f.impact ? ` <span class="poa-imp">about ${poaRs(f.impact)}</span>` : ''}</div><div>${poaH(f.number)}</div><div class="fx">${poaH(f.fix)}</div></li>`).join('')}</ol>${d.findings.length > 6 && !POA.open.find ? `<button class="btn sm" data-live onclick="POA.open.find=1;poaDraw()">Show all ${d.findings.length}</button>` : ''}` : '<p>Nothing yet. Connect the store and ads, or wait for the first data.</p>'}</div>
    ${v ? `<div class="card"><h3>From visit to order</h3>${T(['', ...H], [...fun({ 'Last 28 days': v }), ...(s.visits.before?.visits ? fun({ '28 days before': s.visits.before }) : []), ...fun(s.visits.device)])}</div>` : ''}
    ${r ? `<div class="card"><h3>What the target needs</h3><p>At today's average order of ${poaRs(r.aov)}, the target needs <b>${r.need_orders.toLocaleString('en-IN')} orders</b> (last 28 days: ${r.orders}) and about <b>${r.need_visits.toLocaleString('en-IN')} visits</b> (last 28 days: ${r.visits.toLocaleString('en-IN')}).${!r.likely ? '' : r.likely < POA.ctx.inputs.targets.revenue ? ` If today's ${r.roas}x (all sales for each rupee on Meta) holds, this ad budget brings about <b>${poaRs(r.likely)}</b>. Return usually falls as spend grows.` : ` If today's ${r.roas}x (all sales for each rupee on Meta) holds, this ad budget is enough. Return usually falls as spend grows.`}</p></div>` : ''}
    ${s.site ? `<div class="card"><h3>Website check</h3><p class="hint">Read on ${poaH(s.site.read)}, once a week: ${s.site.pages.map(x => x === '/' ? 'Home page' : poaH(x)).join(', ')}</p>${s.site.faults.length ? `<ul class="poa-site">${Object.values(s.site.faults.reduce((o, f) => { (o[f.title] ||= { ...f, at: [] }).at.push(f.page === '/' ? 'Home page' : f.page); return o; }, {})).map(f => `<li><b>${poaH(f.title)}</b> on ${poaH(f.at.join(', '))}<br>${poaH(f.saw)}. <span class="fx">${poaH(f.fix)}</span></li>`).join('')}</ul>` : '<p>No faults found by the automatic check. The plan still reads the page texts for unclear or conflicting claims.</p>'}</div>` : POA.ctx.profile.website ? '' : '<div class="poa-note warn">Add the website address in the brand profile, so the tool can check the site for real problems.</div>'}
    ${poaCompetitors()}
    ${poaFold('d-sales', 'Sales, products and repeat customers', 'Six months, new and returning, discounts, stock', `<h4>By month</h4>${T(['Month', 'Orders', 'Sales', 'Average order', 'Discounts', 'Customers', 'Came back'], E(s.months?.months).map(([k, m]) => [poaMon(k), m.orders, poaRs(m.sales), poaRs(m.aov), poaRs(m.discounts), m.customers, `${m.returning} (${poaPc(m.returning, m.customers)})`]))}
      <h4>New and returning, last 28 days</h4>${T(['Customer', 'Orders', 'Sales', 'Average order'], E(s.months?.who).map(([k, m]) => [k, m.orders, poaRs(m.sales), poaRs(m.aov)]))}
      <h4>First order month, and how many came back</h4>${T(['First order', 'Customers', 'After 1 month', '2', '3', '4', '5'], rep)}
      <h4>Products</h4>${T(['Product', 'Orders', 'Sales', 'Returned or cancelled', 'Left at checkout', 'In stock'], E(s.products?.products).map(([k, p]) => [k, p.orders, poaRs(p.sales), poaRs(p.returned), s.carts?.products?.[k] ?? '', s.stock?.stock?.[k]?.units ?? '']))}`)}
    ${poaFold('d-traffic', 'Pages, traffic and ads', 'Which pages, sources and campaigns bring orders', `<h4>First page people land on</h4>${T(['Page', ...H], fun(s.pages?.pages))}<h4>Where visits come from</h4>${T(['Source', ...H], fun(s.pages?.sources))}
      <h4>Meta campaigns</h4>${T(['Campaign', 'Spend', 'Sales in Meta', 'Orders', 'Return'], E(s.meta?.campaigns).map(([k, x]) => [k, poaRs(x[0]), poaRs(x[1]), x[2], x[0] ? (x[1] / x[0]).toFixed(1) + 'x' : '']))}
      <h4>Google searches</h4>${T(['Search', 'Clicks', 'Seen', 'Position'], E(s.gsc?.queries).slice(0, 25).map(([k, x]) => [k, x[0], x[1], x[2]]))}`)}
    ${poaFold('d-places', 'Cities and states', 'Used to suggest languages', `${T(['State', 'Orders', 'Sales'], E(s.places?.states).map(([k, x]) => [k, x[0], poaRs(x[1])]))}<h4>Cities</h4>${T(['City', 'Orders', 'Sales'], E(s.places?.cities).map(([k, x]) => [k, x[0], poaRs(x[1])]))}`)}`;
}
function poaCompetitors() {
  const c = POA.ctx.data.competitors, l = c.list, f = (i, k, label, long) => `<td${long ? ' class="long"' : ''}>${long ? `<textarea data-p="data.competitors.list.${i}.${k}" aria-label="${label}, row ${i + 1}">${poaH(l[i][k])}</textarea>` : `<input data-p="data.competitors.list.${i}.${k}" aria-label="${label}, row ${i + 1}" value="${poaH(l[i][k])}">`}</td>`;
  return `<div class="card"><h3>Competitors</h3><p class="hint">AI finds brands that sell the same product to the same buyer, then the tool opens each link to see if the price is really there. Tick the ones that are right. Only ticked ones go into the plan.${c.at ? ` Last changed ${new Date(c.at * 1000).toLocaleDateString('en-IN')}.` : ''}</p>
    ${l.length ? `<div class="poa-tw"><table class="poa-t"><thead><tr><th>Use</th><th>Name</th><th>Why they compete</th><th>Price and pack</th><th>Offer</th><th>Their message</th><th>Their ads now</th><th>Link</th><th></th></tr></thead><tbody>${l.map((x, i) => `<tr><td class="plain"><input type="checkbox" data-p="data.competitors.list.${i}.ok" aria-label="Checked, row ${i + 1}"${x.ok ? ' checked' : ''}></td>${f(i, 'name', 'Name')}${f(i, 'why', 'Why they compete', 1)}<td><textarea data-p="data.competitors.list.${i}.price" aria-label="Price and pack, row ${i + 1}">${poaH(x.price)}</textarea>${x.seen ? `<span class="poa-seen${/^Price seen/.test(x.seen) ? ' ok' : ''}">${poaH(x.seen)}</span>` : ''}</td>${f(i, 'offer', 'Offer', 1)}${f(i, 'message', 'Their message', 1)}<td class="long"><textarea data-p="data.competitors.list.${i}.ads" aria-label="Their ads, row ${i + 1}">${poaH(x.ads)}</textarea><a class="poa-lnk" target="_blank" rel="noopener" href="https://www.facebook.com/ads/library/?active_status=active&ad_type=all&country=IN&search_type=keyword_unordered&q=${encodeURIComponent(x.name)}">See their live ads</a></td><td><input data-p="data.competitors.list.${i}.link" aria-label="Link, row ${i + 1}" value="${poaH(x.link)}">${/^https?:\/\//.test(x.link) ? `<a class="poa-lnk" target="_blank" rel="noopener" href="${poaH(x.link)}">Open</a>` : ''}</td><td class="x"><button class="poa-x" aria-label="Remove row ${i + 1}" onclick="POA.ctx.data.competitors.list.splice(${i},1);POA.dirty.data=1;poaDraw()">✕</button></td></tr>`).join('')}</tbody></table></div>` : ''}
    <div class="poa-acts"><button class="btn" onclick="poaFindCompetitors()">Find with AI</button><a class="btn" target="_blank" rel="noopener" href="https://www.facebook.com/ads/library/?active_status=active&ad_type=all&country=IN&search_type=keyword_unordered&q=${encodeURIComponent(POA.ctx.profile.category.split(/[,.(]/)[0].split(' ').slice(0, 4).join(' '))}">Who advertises this now</a><button class="btn" onclick="POA.ctx.data.competitors.list.push({name:'',why:'',seen:'',price:'',offer:'',message:'',ads:'',link:'',ok:true});POA.dirty.data=1;poaDraw()">Add one</button>${l.length || POA.dirty.data ? '<button class="btn primary" onclick="poaSaveCompetitors()">Save competitors</button>' : ''}</div></div>`;
}
function poaFindCompetitors() { poaRun('Searching the web for competitors. This can take a minute.', async () => { POA.ctx.data.competitors = (await poaPost('find_competitors', { list: POA.ctx.data.competitors.list })).competitors; POA.busy = 'Opening each link to check the price…'; poaDraw(); POA.ctx.data.competitors = (await poaPost('check_competitors', { list: POA.ctx.data.competitors.list })).competitors; delete POA.dirty.data; showToast('Look at each one, then tick the right ones.'); }); }
function poaSaveCompetitors() { poaRun('Saving…', async () => { POA.ctx.data.competitors = (await poaPost('save_competitors', { list: POA.ctx.data.competitors.list })).competitors; delete POA.dirty.data; showToast('Competitors saved'); }); }

// ── Step 4 ───────────────────────────────────────────────────
function poaInputsView() {
  const c = POA.ctx, i = c.inputs, pv = c.previous, tabs = c.profile.tabs, roles = c.dropdowns.team_roles || [];
  const list = i.products.map((x, n) => [x, n, c.products.find(q => q.id === x.id)]), show = list.filter(([x, , p]) => p.status === 'approved' || x.role !== 'Skip'), hid = list.length - show.length;
  return poaGuide('Fill the parts below for this month. Next, you approve what the plan is built from. Fields marked * are needed.') + `${POA.missing?.length ? `<div class="poa-note warn"><b>Before generating:</b><ul>${POA.missing.map(m => `<li>${poaH(m)}</li>`).join('')}</ul></div>` : ''}
    <div class="card"><h3>1. Targets for ${poaMon(POA.month)}</h3><p class="hint">${c.budget?.revenue ? 'Started from the Budget Tracker.' : 'The Budget Tracker has no target for this month, so enter it here.'}${pv ? ` Last month: sales ${poaRs(pv.sales)}, ad spend ${poaRs(pv.spend)}${pv.actual_roas ? `, ROAS ${pv.actual_roas}x` : ''}.` : ''}</p>
      <div class="poa-grid s">${poaField('inputs.targets.revenue', 'Revenue (₹)', { type: 'num', need: 1 })}${poaField('inputs.targets.roas', 'ROAS', { type: 'num', need: 1 })}${poaField('inputs.targets.cpa', 'Cost per order (₹)', { type: 'num' })}${poaField('inputs.targets.aov', 'Average order value (₹)', { type: 'num' })}${poaField('inputs.goal', 'Goal this month', { options: POA_GOALS })}</div></div>
    <div class="card"><h3>2. Budgets</h3><p class="hint">Only the total ad spend is fixed here. You approve how it is shared between channels in the next step. Creator budgets are separate from ad spend.</p>
      <div class="poa-grid s">${Object.keys(i.budgets.ads).map(ch => poaField(`inputs.budgets.ads[${ch}]`, `Ads: ${ch} (₹)`, { type: 'num' })).join('') || '<p>Add ad channels in the brand profile first.</p>'}${tabs.ugc ? poaField('inputs.budgets.ugc', 'UGC creator fees (₹)', { type: 'num' }) : ''}${tabs.influencer ? poaField('inputs.budgets.influencer', 'Influencer fees (₹)', { type: 'num' }) : ''}${tabs.ugc || tabs.influencer ? poaField('inputs.budgets.shipping', 'Product and shipping (₹)', { type: 'num' }) : ''}</div>
      <div id="poa-totals" style="margin-top:14px">${poaTotals()}</div></div>
    <div class="card"><h3>3. Products this month</h3><p class="hint">You don't need to test everything. Choose a few and leave the rest on Skip. No persona ticked means all of that product's personas.</p>
      ${show.length ? `<div class="poa-tw"><table class="poa-t"><thead><tr><th>Product</th><th>Role</th><th>Personas</th><th>Ad budget (₹)</th><th>Note, or why it is skipped</th></tr></thead><tbody>${show.map(([x, n, p]) => {
        const off = x.role === 'Skip';
        return `<tr><td class="plain"><b>${poaH(p.name)}</b>${p.status !== 'approved' ? '<br><span class="pill warn">Not approved</span>' : ''}</td><td><select aria-label="Role of ${poaH(p.name)}" data-p="inputs.products.${n}.role" onchange="poaDraw()">${Object.keys(POA_ROLE_HELP).map(r => `<option value="${r}"${r === x.role ? ' selected' : ''}>${r}: ${POA_ROLE_HELP[r]}</option>`).join('')}</select></td>
          <td class="plain">${off ? '' : p.details.personas.map((q, m) => `<label class="poa-chk"><input type="checkbox" onchange="poaPickPersona(${n},${m},this.checked)"${x.personas.includes(q.name) ? ' checked' : ''}>${poaH(q.name)}</label>`).join('') || 'None yet'}</td>
          <td>${off ? '' : `<input aria-label="Ad budget of ${poaH(p.name)}" data-num="1" inputmode="decimal" data-p="inputs.products.${n}.budget" value="${x.budget || ''}">`}</td><td class="long"><input aria-label="Note for ${poaH(p.name)}" data-p="inputs.products.${n}.note" value="${poaH(x.note)}"></td></tr>`; }).join('')}</tbody></table></div>${hid ? `<p class="hint" style="margin:10px 0 0">${hid} other product${hid > 1 ? 's are' : ' is'} not approved, so not shown. Approve in step 2 to use ${hid > 1 ? 'them' : 'it'}.</p>` : ''}` : '<p>No approved products yet. <button class="btn sm" onclick="poaGo(2)">Go to Products</button></p>'}</div>
    <div class="card"><h3>4. How many angles</h3><p class="hint">Choose what your team can make this month. You approve the angles and languages in the next step.</p>
      <div class="field" style="max-width:340px;margin-top:8px"><label for="poa-ang">Creative angles this month</label><select id="poa-ang" onchange="POA.ctx.inputs.angles=+this.value;POA.dirty.inputs=1">${[1, 2, 3, 4, 5, 6].map(n => `<option value="${n}"${n === i.angles ? ' selected' : ''}>${n} (${n * 6} pieces)</option>`).join('')}</select><div class="field-hint">Each angle gets a UGC, an influencer, a brand shoot and 3 creatives.</div></div></div>
    <div class="card"><h3>5. What is happening this month</h3><p class="hint">Specific notes give a specific plan.</p>
      <div class="poa-grid">${poaField('inputs.offer', 'Offer', { long: 1, hint: 'Leave empty if there is none' })}${poaField('inputs.discount_cap', 'Discount limit', { long: 1, hint: 'e.g. 15%, never on new launches' })}${poaField('inputs.problems', 'Problems seen, with numbers', { long: 1, hint: 'Only what the data step does not show' })}${poaField('inputs.fixes', 'Fixes you want', { long: 1 })}${poaField('inputs.notes', 'Anything else', { long: 1, hint: 'Festivals, stock dates, founder requests' })}</div></div>
    ${poaFold('team', '6. Team (optional)', Object.values(i.team).filter(Boolean).map(poaH).join(', ') || 'Fill only the roles working on this brand.', `<div class="poa-grid s">${roles.map(r => poaField(`inputs.team[${r}]`, r)).join('')}</div>`)}
    <div class="poa-bar"><span class="sp" id="poa-state">${POA.dirty.inputs ? 'Changes not saved' : ''}</span><button class="btn" onclick="poaSaveInputs()">Save inputs</button><button class="btn primary" onclick="poaToApprove()">${poaHasReview(c.review) ? 'Next: Approve' : 'Next: Get suggestions'}</button></div>`;
}
function poaPickPersona(n, m, on) { const x = POA.ctx.inputs.products[n], name = POA.ctx.products.find(p => p.id === x.id).details.personas[m].name; x.personas = x.personas.filter(q => q !== name).concat(on ? [name] : []); POA.dirty.inputs = 1; const t = document.getElementById('poa-totals'); if (t) t.innerHTML = poaTotals(); }
function poaTotals() {
  const c = POA.ctx, i = c.inputs, b = i.budgets, t = i.targets, tabs = c.profile.tabs, ads = poaSum(b.ads);
  const all = ads + (tabs.ugc ? b.ugc : 0) + (tabs.influencer ? b.influencer : 0) + (tabs.ugc || tabs.influencer ? b.shipping : 0), on = i.products.filter(p => p.role !== 'Skip'), given = on.reduce((a, p) => a + (p.budget || 0), 0);
  const test = on.filter(p => p.role === 'Test'), tb = test.reduce((a, p) => a + (p.budget || 0), 0), tests = test.reduce((a, p) => a + (p.personas.length || c.products.find(q => q.id === p.id)?.details.personas.length || 1), 0), fit = t.cpa ? Math.floor(tb / (t.cpa * 10)) : 0;
  const w = [];
  if (ads && t.revenue && t.roas && ads > t.revenue / t.roas * 1.02) w.push(`Ad spend is above ${poaRs(t.revenue / t.roas)}, the most this revenue and ROAS target allow`);
  if (given > ads && ads) w.push(`Product budgets add up to ${poaRs(given)}, more than the ad spend`);
  if (test.length && !t.cpa) w.push('Enter the cost per order target to see how many tests the budget can carry');
  if (test.length && t.cpa && tests > fit) w.push(`The test budget of ${poaRs(tb)} can carry ${fit} test${fit === 1 ? '' : 's'} at 10 orders each, but ${tests} ${tests === 1 ? 'is' : 'are'} planned`);
  return `<div class="poa-note">Ad spend <b>${poaRs(ads)}</b> · Total budget <b>${poaRs(all)}</b>${ads && t.revenue ? ` · ROAS on ads <b>${(t.revenue / ads).toFixed(1)}x</b> · Return on total budget <b>${(t.revenue / all).toFixed(1)}x</b>` : ''}</div>${w.length ? `<div class="poa-note warn"><ul>${w.map(x => `<li>${x}</li>`).join('')}</ul></div>` : ''}`;
}
async function poaStoreInputs() { const r = await poaPost('save_inputs', { month: POA.month, inputs: POA.ctx.inputs }); POA.ctx.inputs = r.inputs; POA.missing = r.missing; delete POA.dirty.inputs; poaTakeReview(r.review); poaSyncInputs(); return r.missing; }
function poaSaveInputs() { poaRun('Saving…', async () => { await poaStoreInputs(); showToast('Inputs saved'); }); }

// ── Step 5: approvals ────────────────────────────────────────
const POA_PARTS = [['problems', 'Current problems', 'The plan works on these and nothing else. Biggest effect on sales first.'], ['languages', 'Languages', 'Choose only what you can make well.'], ['theme', 'Monthly theme', 'One idea that joins the whole month.'],
  ['channels', 'Channels and budget', 'Most money stays on the channel that works; others get a small test. Each ad channel gets its own tab in the plan. WhatsApp and email stay in Retention.'],
  ['days', 'Special days', 'Only days that suit this brand and the places its orders come from. It is fine to have none.'], ['angles', 'Angles', 'Each one is a reason to buy, and gets 6 creatives. Link a day only when it helps this buyer.'], ['creatives', 'Creatives', 'What will be made for each angle. Full scripts are written after you approve.']];
const poaHasReview = r => !!(r.problems.length || r.angles.length || r.theme.name);
const poaIsOk = k => !!POA.ctx.review.ok[k] && !POA.dirty['review_' + k];
const poaLeft = () => POA_PARTS.filter(([k]) => !poaIsOk(k));
/** An edited part has to be approved again. */
function poaTouch(k, draw) {
  POA.dirty['review_' + k] = 1; if (draw) return poaDraw();
  const s = document.getElementById('poa-ok-' + k); if (s) { s.className = 'pill warn'; s.textContent = 'Changed, approve again'; }
  const b = document.getElementById('poa-okb-' + k); if (b) { b.textContent = 'Approve'; b.classList.add('primary'); }
  const g = document.getElementById('poa-gen'); if (g) g.disabled = true;
}
/** Take the saved approvals but keep parts being edited here. */
function poaTakeReview(r, done = []) {
  const old = POA.ctx.review; done.forEach(k => delete POA.dirty['review_' + k]);
  POA_PARTS.forEach(([k]) => { if (POA.dirty['review_' + k]) r[k] = old[k]; });
  POA.ctx.review = r;
}
function poaToApprove() {
  poaWhenSaved(() => poaRun('Checking your inputs…', async () => {
    if ((await poaStoreInputs()).length) { document.getElementById('page-poa').scrollTop = 0; return showToast('A few things are still needed', 'error'); }
    POA.step = 5; document.getElementById('page-poa').scrollTop = 0;
    if (!poaHasReview(POA.ctx.review)) await poaDraftParts(['problems', 'theme', 'channels', 'days', 'angles']);
  }));
}
async function poaDraftParts(parts) {
  POA.busy = parts[0] === 'creatives' ? 'Suggesting the creatives. This can take a minute.' : 'Suggesting from your data and notes. This can take a minute.'; poaDraw();
  poaTakeReview((await poaPost('draft_review', { month: POA.month, parts })).review, parts); showToast('Suggestions ready. Correct them, then approve.');
}
function poaSuggest(k) {
  const v = POA.ctx.review[k], has = Array.isArray(v) ? v.length : v.name;
  if (has && !confirm(`This replaces the ${POA_PARTS.find(x => x[0] === k)[1].toLowerCase()} shown here, and you approve them again. Continue?`)) return;
  if (POA.dirty.inputs) return poaRun('Saving…', async () => { if ((await poaStoreInputs()).length) { POA.step = 4; return showToast('A few things are still needed', 'error'); } await poaDraftParts([k]); });
  poaRun('Suggesting…', () => poaDraftParts([k]));
}
function poaApprove(k) { poaRun('Saving your approval…', async () => { poaTakeReview((await poaPost('approve_review', { month: POA.month, part: k, value: POA.ctx.review[k] })).review, [k]); showToast(POA_PARTS.find(x => x[0] === k)[1] + ' approved'); }); }
function poaRevAdd(k) { POA.ctx.review[k].push({ problems: { title: '', number: '', fix: '' }, channels: { name: '', budget: 0, job: '', rule: '' }, days: { name: '', date: '', why: '', campaign: '' }, angles: { product: '', persona: '', angle: '', day: '', reason: '' } }[k]); poaTouch(k, true); }
function poaRevDel(k, i) { POA.ctx.review[k].splice(i, 1); poaTouch(k, true); }
function poaRevDay(i) { const d = POA.ctx.review.calendar[i]; POA.ctx.review.days.push({ name: d.name, date: d.date, check: d.check, why: '', campaign: '' }); poaTouch('days', true); }
function poaRevLang(l, on) { const r = POA.ctx.review; r.languages = r.languages.filter(x => x !== l).concat(on ? [l] : []); poaTouch('languages', true); }
/** How far the channel budgets are from the ad spend, kept right while typing. */
function poaChSum() {
  const have = POA.ctx.review.channels.reduce((a, c) => a + (Number(c.budget) || 0), 0), all = poaSum(POA.ctx.inputs.budgets.ads), d = all - have;
  return `Ad spend <b>${poaRs(all)}</b> · Shared out <b>${poaRs(have)}</b>${d ? ` · <b>${poaRs(Math.abs(d))} ${d > 0 ? 'still to share' : 'too much'}</b>` : ' · Adds up'}`;
}
function poaMoneyNote() {
  const m = POA.ctx.review.money || {}, l = [], h = Object.values(m.channels || {}), say = { main: 'Main channel', good: 'Good', weak: 'Weak', stopped: 'Stopped' };
  if (m.order_limit) l.push(`Most an order may cost: <b>${poaRs(m.order_limit)}</b>, from ${poaH(m.order_limit_from)}.`);
  h.forEach(c => l.push(`<b>${poaH(c.name)}: ${say[c.verdict]}.</b> ${poaRs(c.spend)} spent, ${c.return}x${c.order_cost ? `, ${poaRs(c.order_cost)} an order` : ''} ${c.verdict === 'stopped' ? 'when it last ran' : 'in the last 3 months'}.${m.has_history && c.verdict !== 'main' && c.most ? ` Keep it under ${poaRs(c.most)}.` : ''}${c.too_costly && c.verdict === 'main' ? ' An order costs more than the limit: repair it before adding money.' : ''}${c.stops ? ` It ran only ${c.ran_days} of ${c.of_days} days last month: check the balance.` : ''}${c.kinds && c.never_ran?.includes('Search') ? ' Search ads have never run.' : ''}`));
  if (!m.has_history) l.push(`${h.length ? 'No ads in the last 3 months.' : 'No ad history for this brand yet.'} Start with one main channel, spend about ${poaRs(m.first_test)} in the first 10 days, then decide.`);
  if (m.extra_return) l.push(`Last month's extra ${poaRs(m.extra_spend)} of ads brought ${poaRs(m.extra_sales)} more sales: <b>${m.extra_return}x</b>.`);
  if (m.break_even_return) l.push(`Break-even return after all costs: <b>${m.break_even_return}x</b>.`);
  if (m.left_for_ads <= 0) l.push('<b>One order loses money before any ads.</b> Check the price and costs in the Pricing Calculator.');
  if (m.cost_missing?.length) l.push(`Add the cost in the Pricing Calculator to see the break-even return: ${m.cost_missing.map(poaH).join(', ')}.`);
  return l.length ? `<ul class="poa-site" style="margin-bottom:12px">${l.map(x => `<li>${x}</li>`).join('')}</ul>` : '';
}
/** Things in the inputs that do not fit each other or the data. They never stop the plan. */
function poaChecks() {
  const c = POA.ctx, i = c.inputs, t = i.targets, r = c.data.reality, ads = poaSum(i.budgets.ads), w = [], on = i.products.filter(p => p.role !== 'Skip'), name = p => c.products.find(x => x.id === p.id)?.name || '';
  if (r?.roas && ads * r.roas < t.revenue * 0.95) w.push(`${poaRs(ads)} on ads brings about ${poaRs(ads * r.roas)} at today's ${r.roas}x return, but the target is ${poaRs(t.revenue)}.`);
  const said = [...new Set([c.profile.primary_kpi, i.notes].flatMap(s => String(s || '').split(/\n/)).filter(l => !/current|now|last|was/i.test(l)).map(l => (l.match(/ROAS\D{0,12}(\d+(?:\.\d+)?)/i) || l.match(/(\d+(?:\.\d+)?)\s*x\s*ROAS/i) || [])[1]).filter(Boolean).map(Number))].filter(n => n !== t.roas);
  if (said.length && t.roas) w.push(`The ROAS target here is ${t.roas}x, but your notes or the brand profile say ${said.join('x and ')}x.`);
  const given = on.reduce((a, p) => a + (p.budget || 0), 0); if (given && ads && given < ads * 0.98) w.push(`${poaRs(ads - given)} of the ad budget is not given to any product.`);
  const f = c.data.findings, co = f.find(x => x.key === 'checkout'); if (co && c.review.problems.length && !c.review.problems.some(p => /check\s?out/i.test(p.title + p.number + p.fix))) w.push(`Checkout is not in your current problems. ${co.number}`);
  on.forEach(p => { const x = f.find(q => q.key === 'view:' + name(p)); if (x) w.push(`${x.number} It has ${poaRs(p.budget)} of ad budget: check its product page first.`); });
  const lg = Array.isArray(c.data.languages) ? {} : c.data.languages, miss = Object.entries(lg).filter(([l, n]) => n >= 10 && !c.review.languages.includes(l)); if (miss.length) w.push(`Not chosen, but brings orders: ${miss.map(([l, n]) => `${l} (${n}%)`).join(', ')}.`);
  if (c.review.angles.length) { const no = on.map(name).filter(n => !c.review.angles.some(a => a.product === n)); if (no.length) w.push(`No angle for: ${no.join(', ')}.`); }
  const mo = c.review.money || {}, key = n => /meta|facebook|instagram/i.test(n) ? 'meta' : /google|youtube/i.test(n) ? 'google' : /whats\s?app/i.test(n) ? 'whatsapp' : n.toLowerCase().replace(/[^a-z0-9]+/g, '');
  c.review.channels.forEach(x => { const h = (mo.channels || {})[key(x.name)]; if (mo.has_history && h && h.verdict !== 'main' && h.most && x.budget > h.most) w.push(`${x.name} has ${poaRs(x.budget)}, but its record is ${h.verdict === 'good' ? 'good only on a smaller budget' : h.verdict}. Keep it under ${poaRs(h.most)}.`); });
  if (!c.profile.proof) w.push('The brand profile has no proof (reviews, tests, certificates), so scripts have little to build trust with.');
  if (c.profile.tabs.competitors && !c.data.competitors.list.some(x => x.ok)) w.push('No competitor is ticked in Data, so the Competitors tab will be empty.');
  return w;
}
function poaApproveView() {
  const c = POA.ctx, r = c.review, left = poaLeft(), lg = Array.isArray(c.data.languages) ? {} : c.data.languages, on = c.inputs.products.filter(p => p.role !== 'Skip'), prods = on.map(p => c.products.find(x => x.id === p.id)).filter(Boolean), checks = poaChecks();
  const T = (k, i, f, l, rows = 2) => `<textarea rows="${rows}" data-p="review.${k}.${i}.${f}" aria-label="${l}, row ${i + 1}">${poaH(r[k][i][f])}</textarea>`;
  const S = (k, i, f, l, opts, v, extra = '') => `<select data-p="review.${k}.${i}.${f}" aria-label="${l}, row ${i + 1}"${extra}><option value="">${f === 'day' ? 'No special day' : 'Choose'}</option>${[...new Set([...opts, ...(v ? [v] : [])])].map(o => `<option${o === v ? ' selected' : ''}>${poaH(o)}</option>`).join('')}</select>`;
  const X = (k, i) => `<td class="x"><button class="poa-x" aria-label="Remove row ${i + 1}" onclick="poaRevDel('${k}',${i})">✕</button></td>`;
  const tab = (heads, rows) => rows.length ? `<div class="poa-tw"><table class="poa-t rev"><thead><tr>${heads.map(h => `<th>${h}</th>`).join('')}</tr></thead><tbody>${rows.join('')}</tbody></table></div>` : '<p class="hint">Nothing here yet.</p>';
  const add = (k, t) => `<button class="btn sm" onclick="poaRevAdd('${k}')">${t}</button>`, early = ['languages', 'theme', 'days', 'angles'].filter(k => !poaIsOk(k)).map(k => POA_PARTS.find(x => x[0] === k)[1].toLowerCase());
  const body = {
    problems: () => tab(['Problem', 'Number that shows it', 'What we do', ''], r.problems.map((x, i) => `<tr${x._flag ? ' class="flag"' : ''}><td class="long">${T('problems', i, 'title', 'Problem')}</td><td class="long">${T('problems', i, 'number', 'Number')}</td><td class="long">${T('problems', i, 'fix', 'What we do')}</td>${X('problems', i)}</tr>${x._flag ? `<tr class="why"><td colspan="4">${poaH(x._flag)}. Check it before you approve.</td></tr>` : ''}`)) + `<div class="poa-acts">${add('problems', 'Add a problem')}</div>`,
    languages: () => `<p class="hint">${Object.keys(lg).length ? `Orders in the last 8 weeks came from states where people mainly speak ${Object.entries(lg).map(([k, n]) => `${k} (${n}%)`).join(', ')}.` : 'There is no order data by state yet.'}</p>${c.languages.map(l => `<label class="poa-chk"><input type="checkbox" onchange="poaRevLang('${l}',this.checked)"${r.languages.includes(l) ? ' checked' : ''}>${l}${lg[l] ? ` <b class="poa-imp">${lg[l]}%</b>` : ''}</label>`).join('')}`,
    theme: () => `<div class="poa-grid">${poaField('review.theme.name', 'Theme', { long: 1 })}${poaField('review.theme.why', 'Why this theme', { long: 1 })}</div>`,
    channels: () => poaMoneyNote() + tab(['Channel', 'Budget (₹)', 'Used for', 'Stop or scale rule', ''], r.channels.map((x, i) => `<tr><td>${T('channels', i, 'name', 'Channel', 1)}</td><td><input data-num="1" inputmode="decimal" data-p="review.channels.${i}.budget" aria-label="Budget, row ${i + 1}" value="${x.budget || ''}"></td><td class="long">${T('channels', i, 'job', 'Used for')}</td><td class="long">${T('channels', i, 'rule', 'Rule')}</td>${X('channels', i)}</tr>`))
      + `<div class="poa-note" id="poa-chsum" style="margin:12px 0 0">${poaChSum()}</div><div class="poa-acts">${r.channels.length < 5 ? add('channels', 'Add a channel') : ''}</div>`,
    days: () => tab(['Day', 'Date', 'Why it suits this brand', 'What we run', ''], r.days.map((x, i) => `<tr><td>${T('days', i, 'name', 'Day', 1)}</td><td><input type="date" data-p="review.days.${i}.date" aria-label="Date, row ${i + 1}" value="${poaH(x.date)}">${x.check ? '<span class="poa-seen">Check this date</span>' : ''}</td><td class="long">${T('days', i, 'why', 'Why')}</td><td class="long">${T('days', i, 'campaign', 'What we run')}</td>${X('days', i)}</tr>`))
      + `<div class="poa-acts">${r.calendar.map((d, i) => r.days.some(x => x.name === d.name) ? '' : `<button class="btn sm" onclick="poaRevDay(${i})">Add ${poaH(d.name)}, ${new Date(d.date + 'T00:00:00').toLocaleDateString('en-IN', { day: 'numeric', month: 'short' })}</button>`).join('')}${add('days', 'Add another day')}</div>`,
    angles: () => tab(['Product', 'Persona', 'Angle', 'Special day', 'Why this angle', ''], r.angles.map((x, i) => { const p = prods.find(q => q.name === x.product), pick = on.find(q => q.id === p?.id)?.personas || [];
      return `<tr><td class="long">${S('angles', i, 'product', 'Product', prods.map(q => q.name), x.product, ` onchange="POA.ctx.review.angles[${i}].persona='';poaDraw()"`)}</td><td>${S('angles', i, 'persona', 'Persona', (p?.details.personas || []).map(q => q.name).filter(n => !pick.length || pick.includes(n)), x.persona)}</td><td>${T('angles', i, 'angle', 'Angle')}</td><td>${S('angles', i, 'day', 'Special day', r.days.map(d => d.name).filter(Boolean), x.day)}</td><td class="long">${T('angles', i, 'reason', 'Why')}</td>${X('angles', i)}</tr>`; }))
      + `<div class="poa-acts">${r.angles.length < 6 ? add('angles', 'Add an angle') : ''}</div>`,
    creatives: () => early.length ? `<p class="hint">First approve: ${early.join(', ')}. The creatives follow from them.</p>` : r.creatives.length ? r.angles.map((a, n) => `<h4>${n + 1}. ${poaH(a.angle)} <span class="pill">${poaH(a.product)}</span>${a.day ? ` <span class="pill good">${poaH(a.day)}</span>` : ''}</h4>` + tab(['Type', 'Language', 'Hook and picture'], r.creatives.map((x, i) => x.n !== n + 1 ? '' : `<tr><td class="plain">${poaH(x.type)}</td><td>${S('creatives', i, 'language', 'Language', r.languages, x.language)}</td><td class="long wide">${T('creatives', i, 'idea', 'Idea')}</td></tr>`))).join('') : '<p class="hint">Press Suggest with AI to get 6 pieces for each approved angle.</p>',
  };
  return (poaHasReview(r) ? '' : `<div class="poa-guide"><span>AI can suggest the problems, theme, special days and angles from your data and notes. You correct and approve them.</span><button class="btn primary" onclick="poaToApprove()">Get suggestions</button></div>`)
    + poaGuide(left.length ? 'Check each part, correct it, then approve it. The plan is written only when all are approved.' : 'Everything is approved. You can write the plan.')
    + (checks.length ? `<div class="poa-note warn"><b>Worth checking first:</b><ul>${checks.map(x => `<li>${poaH(x)}</li>`).join('')}</ul><button class="btn sm" style="margin-top:8px" onclick="poaGo(4)">Change monthly inputs</button></div>` : '')
    + POA_PARTS.map(([k, t, h], n) => { const ok = poaIsOk(k), o = r.ok[k], wait = k === 'creatives' && early.length, none = !(Array.isArray(r[k]) ? r[k].length : r[k].name), empty = k === 'creatives' && none;
      return `<div class="card"><div class="poa-top" style="justify-content:space-between"><h3>${n + 1}. ${t}</h3><span class="pill ${ok ? 'good' : 'warn'}" id="poa-ok-${k}">${ok ? `Approved${o.by ? ' by ' + poaH(o.by) : ''}` : POA.dirty['review_' + k] ? 'Changed, approve again' : 'Not approved'}</span></div><p class="hint">${h}</p>
      ${!ok && r.gaps[k] && !/^Approve the /.test(r.gaps[k]) ? `<div class="poa-note warn">${poaH(r.gaps[k])}</div>` : ''}${body[k]()}
      <div class="poa-acts">${k === 'languages' || wait ? '' : `<button class="btn${empty ? ' primary' : ''}" onclick="poaSuggest('${k}')">${none ? 'Suggest with AI' : 'Suggest again'}</button>`}${wait || empty ? '' : `<button class="btn${ok ? '' : ' primary'}" id="poa-okb-${k}" onclick="poaApprove('${k}')">${ok ? 'Approve again' : 'Approve'}</button>`}</div></div>`; }).join('')
    + `<div class="poa-bar"><span class="sp">${left.length ? 'Still to approve: ' + left.map(x => x[1].toLowerCase()).join(', ') : 'All approved'}</span><button class="btn primary" id="poa-gen" onclick="poaGenerate()"${left.length ? ' disabled' : ''}>${c.poa ? 'Generate a new plan' : 'Generate plan'}</button></div>`;
}

// ── Step 6 ───────────────────────────────────────────────────
/** Which tabs to ask for together. The first call writes the messages the others build on. */
function poaParts(p) { const has = p.tabs, g = [['overview', 'communication'], ['creative'], Object.keys(has).filter(t => t.startsWith('ch_')), ['website', 'retention', 'competitors']]; return g.map(x => x.filter(t => t === 'overview' || has[t])).filter(x => x.length); }
function poaGenerate() {
  poaWhenSaved(() => poaRun('Checking your approvals…', async () => {
    if ((await poaStoreInputs()).length) { POA.step = 4; document.getElementById('page-poa').scrollTop = 0; return showToast('A few things are still needed', 'error'); }
    if (poaLeft().length) return showToast('Approve every part first', 'error');
    POA.ctx.poa = (await poaPost('start', { month: POA.month })).poa; POA.step = 6; POA.tab = 'overview';
    await poaWrite(poaParts(POA.ctx.poa));
  }));
}
async function poaWrite(parts, rewrite = false) {
  const names = t => t.map(x => x === 'overview' ? 'Overview' : POA.ctx.poa.tabs[x].label).join(' and ');
  for (let i = 0; i < parts.length; i++) {
    if (parts[i][0] === 'creative') { await poaWriteCreative(rewrite); continue; }
    POA.busy = `Writing ${names(parts[i])}${parts.length > 1 ? ` (${i + 1} of ${parts.length})` : ''}. Each part can take a minute.`; poaDraw();
    POA.ctx.poa = (await poaPost('generate', { id: POA.ctx.poa.id, tabs: parts[i], rewrite })).poa;
  }
  showToast('Plan ready. Check the rows marked in yellow.');
}
/** One request per angle. An angle with weak or crowded lines is sent back once. */
async function poaWriteCreative(rewrite) {
  const n = POA.ctx.poa.inputs.angles, have = new Set(POA.ctx.poa.rows.creative.map(r => r.product + '|' + r.angle)).size;
  for (let a = rewrite ? 1 : Math.min(n, have + 1); a <= n; a++) for (let again = 0; again < 2; again++) {
    POA.busy = again ? `Improving weak lines in angle ${a} of ${n}…` : `Writing scripts and images, angle ${a} of ${n}. Each one can take a minute.`; poaDraw();
    const r = await poaPost('generate', { id: POA.ctx.poa.id, tabs: ['creative'], angle: a, rewrite: rewrite || !!again }); POA.ctx.poa = r.poa;
    if (!r.weak) break;
  }
}
function poaContinue() { const p = POA.ctx.poa; if (POA.dirty.poa) return showToast('Save your changes first', 'error'); poaRun('Continuing…', () => poaWrite(poaParts(p).map(x => x.filter(t => !p.done.includes(t))).filter(x => x.length))); }
function poaRewrite() {
  if (POA.dirty.poa) return showToast('Save your changes first', 'error');
  const t = POA.tab, l = t === 'overview' ? 'Overview' : POA.ctx.poa.tabs[t].label;
  if (confirm(`AI will write the ${l} tab again. Your edits in this tab will be replaced.`)) poaRun(`Writing ${l} again…`, () => poaWrite([[t]], true));
}
function poaPlanView() {
  const c = POA.ctx, p = c.poa;
  if (!p) return `<div class="card"><h3>No plan for ${poaMon(POA.month)} yet</h3><p class="hint">Fill the monthly inputs and approve what the plan is built from. Earlier plans are in History.</p><button class="btn primary" onclick="poaGo(4)">Go to monthly inputs</button></div>`;
  const left = p.old || p.v < 2 ? [] : ['overview', ...Object.keys(p.tabs)].filter(t => !p.done.includes(t)), flags = Object.values(p.rows).flat().concat(p.overview.sheet || []).filter(r => r._flag).length;
  const tabs = [['overview', 'Overview'], ...Object.entries(p.tabs).map(([k, v]) => [k, v.label]), ['lists', 'Dropdown options']];
  const off = p.month.slice(0, 7) !== POA.month;
  return `${p.old ? '<div class="poa-note bad"><b>This plan was made with the old version, which used sample text instead of AI.</b> Don\'t send it to a client. Generate a new one from Monthly inputs.</div>' : ''}
    ${!p.old && p.v < 2 ? '<div class="poa-note">This plan has the earlier, longer layout. You can still edit and download it. Generate a new plan to get the simpler one.</div>' : ''}
    ${off ? `<div class="poa-note warn">You are looking at the plan for ${poaMon(p.month)}, opened from History.</div>` : ''}
    ${left.length && !POA.busy ? `<div class="poa-note warn">${left.length} part${left.length > 1 ? 's are' : ' is'} not written yet. <button class="btn sm" onclick="poaContinue()">Continue</button></div>` : ''}
    ${flags ? `<div class="poa-note warn">${flags} row${flags > 1 ? 's' : ''} ${flags > 1 ? 'need' : 'needs'} a check. The reason is under each one, in yellow. Edit, or write the tab again.</div>` : ''}
    <div class="bgt-tabs">${tabs.map(([k, l]) => `<button class="bgt-tab${POA.tab === k ? ' active' : ''}" onclick="POA.tab='${k}';poaDraw()">${poaH(l)}${(p.rows[k] || []).some(r => r._flag) ? ' •' : ''}</button>`).join('')}</div>
    ${POA.tab === 'overview' ? poaOverview(p) : POA.tab === 'lists' ? poaLists() : p.v > 1 && ['communication', 'creative'].includes(POA.tab) ? poaGroups(p, POA.tab) : poaTable(p, POA.tab)}
    <div class="poa-bar"><span class="sp"><span id="poa-state">${POA.dirty.poa ? 'Changes not saved' : 'Saved'}</span>${poaTok(p.tokens) ? ' · AI used ' + poaTok(p.tokens) + ' on this plan' : ''}</span>
      ${p.v > 1 && POA.tab !== 'lists' ? '<button class="btn" onclick="poaRewrite()">Write this tab again</button>' : ''}<button class="btn" onclick="poaExport()">Download Excel</button><button class="btn primary" onclick="poaSave()">Save</button></div>`;
}
function poaOverview(p) {
  if (p.v > 1) {
    const l = p.overview.sheet ||= [];
    return `<div class="card"><h3>Overview</h3><p class="hint">One heading, one answer. Edit any answer. To change targets or budgets, change them in Monthly inputs and generate again.</p><div class="poa-tw"><table class="poa-t poa-ov"><tbody>${l.map((x, n) => `<tr${x._flag ? ' class="flag"' : ''}><th scope="row">${x.own ? `<input data-p="poa.overview.sheet.${n}.k" aria-label="Heading, row ${n + 1}" value="${poaH(x.k)}">` : poaH(x.k)}</th><td><textarea rows="${Math.max(1, x.v.split('\n').length, Math.ceil(x.v.length / 95))}" data-p="poa.overview.sheet.${n}.v" aria-label="${poaH(x.k)}">${poaH(x.v)}</textarea></td><td class="x"><button class="poa-x" aria-label="Remove ${poaH(x.k)}" onclick="POA.ctx.poa.overview.sheet.splice(${n},1);POA.dirty.poa=1;poaDraw()">✕</button></td></tr>${x._flag ? `<tr class="why"><td colspan="3">${poaH(x._flag)}</td></tr>` : ''}`).join('')}</tbody></table></div><div class="poa-acts"><button class="btn sm" onclick="POA.ctx.poa.overview.sheet.push({k:'',v:'',own:1});POA.dirty.poa=1;poaDraw()">Add row</button></div></div>`;
  }
  const o = p.overview, i = p.inputs, b = i?.budgets, ms = o.milestones ||= [];
  if (Array.isArray(o.team) || !o.team) o.team = {};
  const line = (l, v) => `<tr><td class="plain">${poaH(l)}</td><td class="plain">${poaRs(v)}</td></tr>`;
  const ads = b ? poaSum(b.ads) : 0, cr = b ? [['UGC creator fees', b.ugc], ['Influencer fees', b.influencer], ['Product and shipping', b.shipping]].filter(x => x[1]) : [], all = ads + cr.reduce((a, x) => a + x[1], 0);
  return `<div class="card"><h3>This month</h3>${poaField('poa.overview.executive_summary', 'Summary', { long: 1 }).replace('rows="3"', 'rows="7"')}</div>
    ${b ? `<div class="card"><h3>Budget</h3><p class="hint">Target: ${poaRs(i.targets.revenue)} at ${i.targets.roas}x ROAS${i.targets.cpa ? `, ${poaRs(i.targets.cpa)} per order` : ''}. Change these in Monthly inputs and generate again.</p><div class="poa-tw"><table class="poa-t"><tbody>${Object.entries(b.ads).filter(x => x[1]).map(([k, v]) => line('Ads: ' + k, v)).join('')}${cr.map(x => line(...x)).join('')}</tbody><tfoot><tr><td>Total</td><td>${poaRs(all)}</td></tr><tr><td>ROAS on ad spend</td><td>${(i.targets.revenue / ads).toFixed(1)}x</td></tr><tr><td>Return on total budget</td><td>${(i.targets.revenue / all).toFixed(1)}x</td></tr></tfoot></table></div></div>
    <div class="card"><h3>Products this month</h3><div class="poa-tw"><table class="poa-t"><thead><tr><th>Product</th><th>Role</th><th>Ad budget</th><th>Personas</th></tr></thead><tbody>${p.chosen.map(x => `<tr><td class="plain">${poaH(x.name)}</td><td class="plain">${x.role}</td><td class="plain">${x.budget ? poaRs(x.budget) : ''}</td><td class="plain">${x.personas.map(q => poaH(q.name)).join(', ')}</td></tr>`).join('')}</tbody></table></div></div>` : ''}
    <div class="card"><h3>Milestones</h3>${ms.map((m, n) => `<div style="display:flex;gap:6px;margin-bottom:8px"><div class="field" style="flex:1"><input aria-label="Milestone ${n + 1}" data-p="poa.overview.milestones.${n}" value="${poaH(m)}"></div><button class="poa-x" aria-label="Remove milestone" onclick="poaMilestone(${n})">✕</button></div>`).join('')}<button class="btn sm" onclick="poaMilestone()">Add milestone</button></div>
    ${Object.keys(o.team).length ? `<div class="card"><h3>Team</h3><div class="poa-grid s">${Object.keys(o.team).map(r => poaField(`poa.overview.team[${r}]`, r)).join('')}</div></div>` : ''}`;
}
function poaMilestone(n) { const m = POA.ctx.poa.overview.milestones; if (n === undefined) m.push(''); else m.splice(n, 1); POA.dirty.poa = 1; poaDraw(); }
function poaTable(p, t) {
  const all = Object.entries(p.tabs[t].cols), cols = all.filter(x => POA.track || x[1][2] !== 'team'), rows = p.rows[t] ||= [], dd = POA.ctx.dropdowns;
  const cell = (r, i, k, [h, type]) => {
    const at = `data-p="poa.rows.${t}.${i}[${poaH(k)}]" aria-label="${poaH(h)}, row ${i + 1}"`, v = r[k] ?? '', opt = type === 'priority' ? ['High', 'Medium', 'Low'] : type === 'product' ? p.chosen.map(x => x.name) : dd[type];
    if (opt?.length) return `<select ${at}><option></option>${[...new Set([...opt, ...(v ? [v] : [])])].map(o => `<option${o === v ? ' selected' : ''}>${poaH(o)}</option>`).join('')}</select>`;
    return type === 'long' ? `<textarea ${at}>${poaH(v)}</textarea>` : `<input ${at} type="${type === 'date' ? 'date' : type === 'number' ? 'number' : 'text'}" value="${poaH(v)}">`;
  };
  return `<div class="poa-tw"><table class="poa-t"><thead><tr>${cols.map(([, c]) => `<th>${poaH(c[0])}</th>`).join('')}<th></th></tr></thead><tbody>${rows.map((r, i) => `<tr${r._flag ? ' class="flag"' : ''}>${cols.map(([k, c]) => `<td class="${c[1]}">${cell(r, i, k, c)}</td>`).join('')}<td class="x"><button class="poa-x" aria-label="Remove row ${i + 1}" onclick="poaRowDel('${t}',${i})">✕</button></td></tr>${r._flag ? `<tr class="why"><td colspan="${cols.length + 1}">${poaH(r._flag)}</td></tr>` : ''}`).join('') || `<tr><td class="plain" colspan="${cols.length + 1}">Nothing here yet.</td></tr>`}</tbody></table></div>
    <div class="poa-acts"><button class="btn sm" onclick="poaRowAdd('${t}')">Add row</button>${all.some(x => x[1][2] === 'team') ? `<label class="poa-chk" style="margin:0"><input type="checkbox" onchange="POA.track=this.checked;poaDraw()"${POA.track ? ' checked' : ''}>Show tracking columns (status, dates, links, results)</label>` : ''}</div>`;
}
/** Rows that belong together (a product's messages, an angle's six pieces) in one card each. */
function poaGroups(p, t) {
  const comm = t === 'communication', rows = p.rows[t] ||= [], dd = POA.ctx.dropdowns, cols = Object.entries(p.tabs[t].cols).filter(([k, c]) => !['item', 'product', 'angle'].includes(k) && (POA.track || k === 'status' || c[2] !== 'team'));
  const gs = []; rows.forEach((r, i) => { const k = comm ? r.item : r.product + '|' + r.angle, g = gs.at(-1); if (g && g.k === k) g.to = i; else gs.push({ k, from: i, to: i }); });
  const opts = { pieces: ['UGC', 'Influencer', 'Brand shoot', 'Image 1', 'Image 2', 'Image 3'], frameworks: ['Problem, Agitate, Solve', 'Before, After, Bridge', 'Hook, Story, Offer', 'Doubt, Proof, Offer', 'Show, Explain, Ask', 'AIDA', 'Old way, new way', 'Question, answer', 'One bold claim', 'Real customer words', 'Price made simple', 'Point at the part'], languages: p.overview.languages || [], statuses: dd.statuses || [] };
  const sel = (at, l, v) => `<select ${at}>${['', ...new Set([...l, ...(v ? [v] : [])])].map(o => `<option${o === v ? ' selected' : ''}>${poaH(o)}</option>`).join('')}</select>`;
  const cell = (i, k, [h, type]) => { const v = rows[i][k] ?? '', at = `data-p="poa.rows.${t}.${i}.${k}" aria-label="${poaH(h)}, row ${i + 1}"`; return opts[type] ? sel(at, opts[type], v) : `<textarea ${at}${k === 'script' || k === 'idea' ? ` rows="${Math.min(16, Math.max(3, String(v).split('\n').reduce((n, l) => n + Math.max(1, Math.ceil(l.length / 42)), 0)))}"` : ''}>${poaH(v)}</textarea>`; };
  const names = p.chosen.map(x => x.name);
  return gs.map((g, n) => { const r = rows[g.from], set = k => `onchange="poaGroupSet('${t}',${g.from},${g.to},'${k}',this.value)"`, why = rows.slice(g.from, g.to + 1).map(x => x._flag).filter(Boolean);
    return `<div class="card poa-ang${why.length ? ' flag' : ''}"><div class="hd${comm ? ' one' : ''}">${comm ? `<h3>${r.item && r.item.toLowerCase() !== 'brand' ? sel(`aria-label="Product, group ${n + 1}" ${set('item')}`, names, r.item) : r.item ? 'Overall brand' : sel(`aria-label="Brand or product" ${set('item')}`, ['Brand', ...names], '')}</h3>`
      : `<div class="field"><label for="poa-gp${n}">Product</label>${sel(`id="poa-gp${n}" ${set('product')}`, names, r.product)}</div><div class="field"><label for="poa-ga${n}">Angle ${n + 1}</label><textarea rows="2" id="poa-ga${n}" ${set('angle')}>${poaH(r.angle)}</textarea></div>`}</div>
      ${why.length ? `<p class="why">${why.map(poaH).join('<br>')}</p>` : ''}<div class="poa-tw"><table class="poa-t grp ${t}"><thead><tr>${cols.map(([k, c]) => `<th class="c-${k}">${poaH(c[0])}</th>`).join('')}<th></th></tr></thead><tbody>${rows.slice(g.from, g.to + 1).map((x, j) => `<tr${x._flag ? ' class="flag"' : ''}>${cols.map(([k, c]) => `<td class="c-${k}">${cell(g.from + j, k, c)}</td>`).join('')}<td class="x"><button class="poa-x" aria-label="Remove row ${g.from + j + 1}" onclick="poaRowDel('${t}',${g.from + j})">✕</button></td></tr>`).join('')}</tbody></table></div>
      <div class="poa-acts"><button class="btn sm" onclick="poaGroupAdd('${t}',${g.to})">Add row</button></div></div>`; }).join('')
    + (rows.length ? '' : '<div class="card"><p>Nothing here yet.</p></div>') + `<div class="poa-acts"><button class="btn sm" onclick="poaGroupAdd('${t}',-1)">${comm ? 'Add product' : 'Add angle'}</button>${comm ? '' : `<label class="poa-chk" style="margin:0"><input type="checkbox" onchange="POA.track=this.checked;poaDraw()"${POA.track ? ' checked' : ''}>Show results column</label>`}</div>`;
}
function poaGroupSet(t, a, b, k, v) { for (let i = a; i <= b; i++) POA.ctx.poa.rows[t][i][k] = v; POA.dirty.poa = 1; const s = document.getElementById('poa-state'); if (s) s.textContent = 'Changes not saved'; }
function poaGroupAdd(t, after) {
  const l = POA.ctx.poa.rows[t], o = l[after];
  if (o) l.splice(after + 1, 0, t === 'communication' ? { item: o.item } : { product: o.product, angle: o.angle, status: 'Planned' });
  else if (t === 'communication') l.push({ item: '' }); else for (const type of ['UGC', 'Influencer', 'Brand shoot', 'Image 1', 'Image 2', 'Image 3']) l.push({ product: '', angle: 'New angle', type, status: 'Planned' });
  POA.dirty.poa = 1; poaDraw();
}
function poaRowAdd(t) { POA.ctx.poa.rows[t].push({ status: 'Planned' }); POA.dirty.poa = 1; poaDraw(); }
function poaRowDel(t, i) { POA.ctx.poa.rows[t].splice(i, 1); POA.dirty.poa = 1; poaDraw(); }
function poaSave() { poaRun('Saving…', async () => { await poaStorePlan(); showToast('Plan saved'); }); }
async function poaStorePlan() { const p = POA.ctx.poa; POA.ctx.poa = (await poaPost('save', { id: p.id, overview: p.overview, rows: p.rows })).poa; delete POA.dirty.poa; }
function poaExport() { poaRun('Preparing the Excel file…', async () => { if (POA.dirty.poa) await poaStorePlan(); const a = document.createElement('a'); a.href = `api/poa?action=export_xlsx&id=${POA.ctx.poa.id}`; a.download = ''; document.body.append(a); a.click(); a.remove(); }); }

const POA_LISTS = { content_styles: 'Content styles', creative_angles: 'Creative angles', website_areas: 'Website pages', website_kpis: 'Website KPIs', retention_types: 'Retention types', retention_rfm: 'Customer segments', retention_channels: 'Retention channels', team_roles: 'Team roles', statuses: 'Statuses' };
function poaLists() {
  const k = POA.list ||= 'content_styles';
  return `<div class="card"><h3>Dropdown options for ${poaH(POA.ctx.brand.name)}</h3><p class="hint">Options you add here are only for this brand.</p><div class="poa-top"><div class="field"><label for="poa-l">List</label><select id="poa-l" onchange="POA.list=this.value;poaDraw()">${Object.entries(POA_LISTS).map(([v, l]) => `<option value="${v}"${v === k ? ' selected' : ''}>${l}</option>`).join('')}</select></div>
    <div class="field"><label for="poa-lv">New option</label><input id="poa-lv"></div><button class="btn" onclick="poaAddOption()">Add</button></div><div style="margin-top:16px">${(POA.ctx.dropdowns[k] || []).map(x => `<span class="page-tag">${poaH(x)}</span>`).join('')}</div></div>`;
}
function poaAddOption() { const value = document.getElementById('poa-lv').value; poaRun('Adding…', async () => { POA.ctx.dropdowns = (await poaPost('save_dropdowns', { category: POA.list, value })).dropdowns; }); }

// ── History ──────────────────────────────────────────────────
async function poaHistory() {
  document.getElementById('poa-hist')?.remove();
  const m = document.createElement('div'); m.className = 'modal-overlay'; m.id = 'poa-hist';
  m.innerHTML = '<div class="modal" role="dialog" aria-label="POA history" style="max-width:640px"><div class="modal-title">Earlier plans</div><div id="poa-hl"><span class="spinner"></span></div><div class="poa-acts" style="justify-content:flex-end"><button class="btn" onclick="document.getElementById(\'poa-hist\').remove()">Close</button></div></div>';
  m.onclick = e => { if (e.target === m) m.remove(); }; document.body.append(m);
  let h;
  try {
    const l = (await api('/api/poa?action=list&brand_id=' + POA.brand)).list;
    h = l.map(x => `<div style="display:flex;gap:12px;align-items:center;padding:12px 0;border-bottom:1px solid var(--border)"><div style="flex:1"><b>${poaMon(x.poa_month)}</b> ${Number(x.old) ? '<span class="pill bad">Sample text, don\'t send</span>' : ''}<div style="font-size:13px;color:var(--mid)">Made by ${poaH(x.created_by)} on ${new Date(x.created_at.replace(' ', 'T')).toLocaleDateString('en-IN')}</div></div><button class="btn sm" onclick="poaOpen('${x.id}')">Open</button></div>`).join('') || 'No plans for this brand yet.';
  } catch (e) { h = `<div class="poa-note bad">${poaH(e.message)}</div>`; }
  const b = document.getElementById('poa-hl'); if (b) b.innerHTML = h;
}
async function poaOpen(id) {
  if (!POA.ctx || POA.dirty.poa && !confirm('The open plan has changes that are not saved. Leave without saving?')) return;
  document.getElementById('poa-hist')?.remove();
  poaRun('Opening…', async () => { POA.ctx.poa = (await api('/api/poa?action=load&id=' + id)).poa; delete POA.dirty.poa; POA.step = 6; POA.tab = 'overview'; });
}
