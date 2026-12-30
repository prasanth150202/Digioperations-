'use strict';
// Monthly plan of action: brand profile → products → monthly inputs → plan (api/poa.php).
// Fields carry data-p, the path of their value in POA (for example "profile.tone"); poaEdit() writes it.

const POA = { brand: '', month: '', step: 1, tab: 'overview', ctx: null, dirty: {}, busy: '', open: {}, pick: {}, missing: null, notes: '', load: 0 };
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
  POA.ctx = null; POA.dirty = {}; POA.missing = null; POA.pick = {}; POA.open = {}; POA.notes = '';
  if (!POA.brand) return poaDraw();
  const n = ++POA.load; poaDraw();
  try {
    const c = await api(`/api/poa?action=context&brand_id=${POA.brand}&month=${POA.month}`);
    if (n !== POA.load || !c) return;
    POA.ctx = c; c.inputs ||= poaNewInputs(c); poaSyncInputs();
    if (c.poa?.old) c.poa = null;   // sample-text plans open from History only
    POA.step = step || (c.poa ? 4 : c.profile_status !== 'approved' ? 1 : c.products.some(p => p.status === 'approved') ? 3 : 2);
    POA.tab = 'overview';
  } catch (e) { if (n === POA.load) POA.ctx = { error: e.message }; }
  poaDraw();
}
function poaNewInputs(c) {
  const b = c.budget || {};
  return { targets: { revenue: b.revenue || 0, roas: b.revenue ? b.roas : 0, cpa: 0, aov: 0 }, budgets: { ads: {}, ugc: 0, influencer: 0, shipping: 0 }, products: [], goal: '', offer: '', discount_cap: '', problems: '', fixes: '', competitors: c.profile.competitors || '', notes: '', creative_qty: 0, team: Array.isArray(c.last_team) ? {} : c.last_team };
}
/** Give every product and channel a line in the inputs. PHP sends empty maps as []. */
function poaSyncInputs() {
  const c = POA.ctx, i = c.inputs;
  if (Array.isArray(i.budgets.ads)) i.budgets.ads = {};
  if (Array.isArray(i.team)) i.team = {};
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
      ['Products', c.products.length ? `${ap} ready to use` : 'None yet', ap > 0], ['Monthly inputs', on ? `${on} product${on > 1 ? 's' : ''} this month` : 'Not filled', on > 0 && c.inputs.targets.revenue > 0],
      ['Plan', c.poa ? (c.poa.old ? 'Old version' : 'Ready to edit') : 'Not generated', !!c.poa && !c.poa.old]];
    body = `<div class="poa-steps">${steps.map(([t, s, ok], i) => `<button class="poa-step${POA.step === i + 1 ? ' on' : ''}${ok ? ' ok' : ''}" onclick="poaGo(${i + 1})"><i>${ok ? '✓' : i + 1}</i><span>${t}<small>${s}</small></span></button>`).join('')}</div>`
      + (POA.busy ? `<div class="poa-note"><span class="spinner"></span> ${poaH(POA.busy)}</div>` : '') + [poaProfileView, poaProductsView, poaInputsView, poaPlanView][POA.step - 1]();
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
    + poaFold('setup', 'Tabs, extra columns and colour (optional)', 'AI has already chosen these for the brand. Communication and Creative are always there.', `
      ${Object.entries(t).map(([k, l]) => `<label class="poa-chk"><input type="checkbox" data-p="profile.tabs.${k}"${c.profile.tabs[k] ? ' checked' : ''}>${l}</label>`).join('')}
      <p class="hint" style="margin-top:14px">Extra columns only this brand needs, separated by commas. For example baby's age for cloth diapers, or skin type for a face wash.</p>
      <div class="poa-grid">${[['communication', 'Communication'], ['creative', 'Creative'], ['website', 'Website'], ['retention', 'Retention'], ['ugc', 'UGC sheet'], ['influencer', 'Influencer sheet']].map(([k, l]) => poaField('profile.extra.' + k, l, { list: 1 })).join('')}${poaField('profile.colour', 'Brand colour for the Excel file', { colour: 1 })}</div>`)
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
  return poaGuide(!c.products.length ? 'Bring in this brand\'s products, or add them by hand.' : ready ? 'These products are ready. You choose which ones to run in the next step.' : 'Tick the products you plan to advertise and draft their personas. Leave copies and old items alone.', ready && ['Next: Monthly inputs', 3])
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
  if (!p.id) { POA.ctx.products.splice(i, 1); return poaDraw(); }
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

// ── Step 3 ───────────────────────────────────────────────────
function poaInputsView() {
  const c = POA.ctx, i = c.inputs, pv = c.previous, tabs = c.profile.tabs, roles = c.dropdowns.team_roles || [];
  const list = i.products.map((x, n) => [x, n, c.products.find(q => q.id === x.id)]), show = list.filter(([x, , p]) => p.status === 'approved' || x.role !== 'Skip'), hid = list.length - show.length;
  return poaGuide('Fill the five parts below for this month, then generate. Fields marked * are needed.') + `${POA.missing?.length ? `<div class="poa-note warn"><b>Before generating:</b><ul>${POA.missing.map(m => `<li>${poaH(m)}</li>`).join('')}</ul></div>` : ''}
    <div class="card"><h3>1. Targets for ${poaMon(POA.month)}</h3><p class="hint">${c.budget?.revenue ? 'Started from the Budget Tracker.' : 'The Budget Tracker has no target for this month, so enter it here.'}${pv ? ` Last month: sales ${poaRs(pv.sales)}, ad spend ${poaRs(pv.spend)}${pv.actual_roas ? `, ROAS ${pv.actual_roas}x` : ''}.` : ''}</p>
      <div class="poa-grid s">${poaField('inputs.targets.revenue', 'Revenue (₹)', { type: 'num', need: 1 })}${poaField('inputs.targets.roas', 'ROAS', { type: 'num', need: 1 })}${poaField('inputs.targets.cpa', 'Cost per order (₹)', { type: 'num' })}${poaField('inputs.targets.aov', 'Average order value (₹)', { type: 'num' })}${poaField('inputs.goal', 'Goal this month', { options: POA_GOALS })}</div></div>
    <div class="card"><h3>2. Budgets</h3><p class="hint">Ad spend by channel comes from the channels in the brand profile. Creator budgets are separate from ad spend.</p>
      <div class="poa-grid s">${Object.keys(i.budgets.ads).map(ch => poaField(`inputs.budgets.ads[${ch}]`, `Ads: ${ch} (₹)`, { type: 'num' })).join('') || '<p>Add ad channels in the brand profile first.</p>'}${tabs.ugc ? poaField('inputs.budgets.ugc', 'UGC creator fees (₹)', { type: 'num' }) : ''}${tabs.influencer ? poaField('inputs.budgets.influencer', 'Influencer fees (₹)', { type: 'num' }) : ''}${tabs.ugc || tabs.influencer ? poaField('inputs.budgets.shipping', 'Product and shipping (₹)', { type: 'num' }) : ''}</div>
      <div id="poa-totals" style="margin-top:14px">${poaTotals()}</div></div>
    <div class="card"><h3>3. Products this month</h3><p class="hint">You don't need to test everything. Choose a few and leave the rest on Skip. No persona ticked means all of that product's personas.</p>
      ${show.length ? `<div class="poa-tw"><table class="poa-t"><thead><tr><th>Product</th><th>Role</th><th>Personas</th><th>Ad budget (₹)</th><th>Note, or why it is skipped</th></tr></thead><tbody>${show.map(([x, n, p]) => {
        const off = x.role === 'Skip';
        return `<tr><td class="plain"><b>${poaH(p.name)}</b>${p.status !== 'approved' ? '<br><span class="pill warn">Not approved</span>' : ''}</td><td><select aria-label="Role of ${poaH(p.name)}" data-p="inputs.products.${n}.role" onchange="poaDraw()">${Object.keys(POA_ROLE_HELP).map(r => `<option value="${r}"${r === x.role ? ' selected' : ''}>${r}: ${POA_ROLE_HELP[r]}</option>`).join('')}</select></td>
          <td class="plain">${off ? '' : p.details.personas.map((q, m) => `<label class="poa-chk"><input type="checkbox" onchange="poaPickPersona(${n},${m},this.checked)"${x.personas.includes(q.name) ? ' checked' : ''}>${poaH(q.name)}</label>`).join('') || 'None yet'}</td>
          <td>${off ? '' : `<input aria-label="Ad budget of ${poaH(p.name)}" data-num="1" inputmode="decimal" data-p="inputs.products.${n}.budget" value="${x.budget || ''}">`}</td><td class="long"><input aria-label="Note for ${poaH(p.name)}" data-p="inputs.products.${n}.note" value="${poaH(x.note)}"></td></tr>`; }).join('')}</tbody></table></div>${hid ? `<p class="hint" style="margin:10px 0 0">${hid} other product${hid > 1 ? 's are' : ' is'} not approved, so not shown. Approve in step 2 to use ${hid > 1 ? 'them' : 'it'}.</p>` : ''}` : '<p>No approved products yet. <button class="btn sm" onclick="poaGo(2)">Go to Products</button></p>'}</div>
    <div class="card"><h3>4. What is happening this month</h3><p class="hint">Specific notes give a specific plan.</p>
      <div class="poa-grid">${poaField('inputs.offer', 'Offer', { long: 1, hint: 'Leave empty if there is none' })}${poaField('inputs.discount_cap', 'Discount limit', { long: 1, hint: 'e.g. 15%, never on new launches' })}${poaField('inputs.problems', 'Problems seen, with numbers', { long: 1, hint: 'e.g. Mobile add-to-cart 2.1%, was 3.4%' })}${poaField('inputs.fixes', 'Fixes you want', { long: 1 })}${poaField('inputs.competitors', 'Competitors to check', { long: 1, hint: 'Names, and any offer you have seen' })}${poaField('inputs.notes', 'Anything else', { long: 1, hint: 'Festivals, stock dates, founder requests' })}${poaField('inputs.creative_qty', 'Creatives this month', { type: 'num' })}</div></div>
    ${poaFold('team', '5. Team (optional)', Object.values(i.team).filter(Boolean).map(poaH).join(', ') || 'Fill only the roles working on this brand.', `<div class="poa-grid s">${roles.map(r => poaField(`inputs.team[${r}]`, r)).join('')}</div>`)}
    <div class="poa-bar"><span class="sp" id="poa-state">${POA.dirty.inputs ? 'Changes not saved' : ''}</span><button class="btn" onclick="poaSaveInputs()">Save inputs</button><button class="btn primary" onclick="poaGenerate()">${c.poa ? 'Generate a new plan' : 'Generate plan'}</button></div>`;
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
async function poaStoreInputs() { const r = await poaPost('save_inputs', { month: POA.month, inputs: POA.ctx.inputs }); POA.ctx.inputs = r.inputs; POA.missing = r.missing; delete POA.dirty.inputs; poaSyncInputs(); return r.missing; }
function poaSaveInputs() { poaRun('Saving…', async () => { await poaStoreInputs(); showToast('Inputs saved'); }); }

// ── Step 4 ───────────────────────────────────────────────────
/** Which tabs to ask for together. The first call writes the messages the others build on. */
function poaParts(p) { const has = p.tabs, g = [['overview', 'communication'], ['creative', 'retention'], ['competitors', 'website']]; return g.map(x => x.filter(t => t === 'overview' || has[t])).filter(x => x.length); }
function poaGenerate() {
  if (Object.keys(POA.dirty).some(k => k !== 'inputs')) return showToast('Save your other changes first', 'error');
  poaRun('Checking your inputs…', async () => {
    if ((await poaStoreInputs()).length) { document.getElementById('page-poa').scrollTop = 0; return showToast('A few things are still needed', 'error'); }
    POA.ctx.poa = (await poaPost('start', { month: POA.month })).poa; POA.step = 4; POA.tab = 'overview';
    await poaWrite(poaParts(POA.ctx.poa));
  });
}
async function poaWrite(parts, rewrite = false) {
  const names = t => t.map(x => x === 'overview' ? 'Overview' : POA.ctx.poa.tabs[x].label).join(' and ');
  for (let i = 0; i < parts.length; i++) {
    POA.busy = `Writing ${names(parts[i])}${parts.length > 1 ? ` (${i + 1} of ${parts.length})` : ''}. Each part can take a minute.`; poaDraw();
    POA.ctx.poa = (await poaPost('generate', { id: POA.ctx.poa.id, tabs: parts[i], rewrite })).poa;
  }
  showToast('Plan ready. Check the rows marked in yellow.');
}
function poaContinue() { const p = POA.ctx.poa; if (POA.dirty.poa) return showToast('Save your changes first', 'error'); poaRun('Continuing…', () => poaWrite(poaParts(p).map(x => x.filter(t => !p.done.includes(t))).filter(x => x.length))); }
function poaRewrite() {
  if (POA.dirty.poa) return showToast('Save your changes first', 'error');
  const t = POA.tab, l = t === 'overview' ? 'Overview' : POA.ctx.poa.tabs[t].label;
  if (confirm(`AI will write the ${l} tab again. Your edits in this tab will be replaced.`)) poaRun(`Writing ${l} again…`, () => poaWrite([[t]], true));
}
function poaPlanView() {
  const c = POA.ctx, p = c.poa;
  if (!p) return `<div class="card"><h3>No plan for ${poaMon(POA.month)} yet</h3><p class="hint">Fill the monthly inputs, then generate it. Earlier plans are in History.</p><button class="btn primary" onclick="poaGo(3)">Go to monthly inputs</button></div>`;
  const left = p.old ? [] : ['overview', ...Object.keys(p.tabs)].filter(t => !p.done.includes(t)), flags = Object.values(p.rows).flat().filter(r => r._flag).length;
  const tabs = [['overview', 'Overview'], ...Object.entries(p.tabs).map(([k, v]) => [k, v.label]), ['lists', 'Dropdown options']];
  const off = p.month.slice(0, 7) !== POA.month;
  return `${p.old ? '<div class="poa-note bad"><b>This plan was made with the old version, which used sample text instead of AI.</b> Don\'t send it to a client. Generate a new one from Monthly inputs.</div>' : ''}
    ${off ? `<div class="poa-note warn">You are looking at the plan for ${poaMon(p.month)}, opened from History.</div>` : ''}
    ${left.length && !POA.busy ? `<div class="poa-note warn">${left.length} part${left.length > 1 ? 's are' : ' is'} not written yet. <button class="btn sm" onclick="poaContinue()">Continue</button></div>` : ''}
    ${flags ? `<div class="poa-note warn">${flags} row${flags > 1 ? 's' : ''} could belong to any brand or ${flags > 1 ? 'have' : 'has'} no reason behind ${flags > 1 ? 'them' : 'it'}. They are marked in yellow. Edit them, or write the tab again.</div>` : ''}
    <div class="bgt-tabs">${tabs.map(([k, l]) => `<button class="bgt-tab${POA.tab === k ? ' active' : ''}" onclick="POA.tab='${k}';poaDraw()">${poaH(l)}${(p.rows[k] || []).some(r => r._flag) ? ' •' : ''}</button>`).join('')}</div>
    ${POA.tab === 'overview' ? poaOverview(p) : POA.tab === 'lists' ? poaLists() : poaTable(p, POA.tab)}
    <div class="poa-bar"><span class="sp"><span id="poa-state">${POA.dirty.poa ? 'Changes not saved' : 'Saved'}</span>${poaTok(p.tokens) ? ' · AI used ' + poaTok(p.tokens) + ' on this plan' : ''}</span>
      ${!p.old && POA.tab !== 'lists' ? '<button class="btn" onclick="poaRewrite()">Write this tab again</button>' : ''}<button class="btn" onclick="poaExport()">Download Excel</button><button class="btn primary" onclick="poaSave()">Save</button></div>`;
}
function poaOverview(p) {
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
  poaRun('Opening…', async () => { POA.ctx.poa = (await api('/api/poa?action=load&id=' + id)).poa; delete POA.dirty.poa; POA.step = 4; POA.tab = 'overview'; });
}
