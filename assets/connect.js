'use strict';
// One reconnect box for every tool. When a connection has stopped working, the person fixes it on the
// page they are on, and what they were doing runs again (api/connect.php).
//   connService(text)  which connection a message is about, or ''
//   connButtons(list)  buttons to put next to such a message
//   connNotice(text)   the bar at the bottom of the page; api() calls it for every failed request
//   connRetry(fn)      what to run again once it is connected

const CONN = { brand: '', retry: null, timer: null };
const CONN_NAME = { shopify: 'Shopify', meta: 'Meta Ads', google: 'Google', clarity: 'Clarity', ai: 'AI key' };
const connE = s => String(s ?? '').replace(/[&<>"']/g, c => ({ '&': '&amp;', '<': '&lt;', '>': '&gt;', '"': '&quot;', "'": '&#39;' }[c]));
const connMay = s => CU && (s === 'google' || s === 'ai' ? CU.role === 'superadmin' : CU.role !== 'user');

function connService(text) {
  const t = String(text || '');
  if (/no .*(shopify|meta).*connection/i.test(t)) return 'shopify';
  if (!/shopify/i.test(t) && /x-api-key|incorrect api key|invalid api key|no ai api key/i.test(t)) return 'ai';
  if (/google[^:—]*(not connected|access has expired|invalid_grant)/i.test(t)) return 'google';
  if (/^\s*meta\s*[—:]\s*not connected/i.test(t)) return 'meta';
  if (/shopify|store is not connected|client id|connect store/i.test(t) && /not connected|connect store|access token or client|credentials are not|client (id|secret) (or|and|is)|http 40[13]\b|code 40[13]\b|no longer valid|not installed|no longer accepted|refused the token/i.test(t) && !/read_reports|read_all_orders/i.test(t)) return 'shopify';
  if (/meta|facebook/i.test(t) && /access token|session has|oauth/i.test(t) && /expired|invalid|not valid|validating|malformed|no longer/i.test(t)) return 'meta';
  return '';
}
function connButtons(list, brand) {
  // A status message lists several sources in one text, so each part is judged on its own.
  const all = [list].flat().flatMap(t => String(t).split(/<br>|·/)).map(t => t.replace(/<[^>]*>/g, '')), s = new Set(all.map(connService).filter(Boolean));
  if (all.some(t => /no .*(shopify|meta).*connection/i.test(t))) s.add('meta');
  if (activeBrand && brandWebsiteSource(fullBrand(activeBrand)) === 'custom') s.delete('shopify');   // sales are typed in
  if (!s.size) return '';
  CONN.brand = brand || activeBrand?.slug || '';
  return `<div class="conn-btns">${[...s].map(x => connMay(x) ? `<button type="button" class="btn sm primary" onclick="connOpen('${x}','${connE(CONN.brand)}')">Connect ${CONN_NAME[x]}</button>` : `<span>Ask your ${x === 'google' || x === 'ai' ? 'superadmin' : 'manager'} to connect ${CONN_NAME[x]}.</span>`).join('')}</div>`;
}
function connNotice(text, url) {
  const s = connService(text);
  if (!s || /api\/(connect|admin|shopify-oauth)/.test(url || '') || document.getElementById('conn-box')) return;
  const m = /brand(?:_id)?=([\w-]+)/.exec(url || '') || /api\/pricing\/([\w-]+)\//.exec(url || '');
  CONN.retry = null;
  document.getElementById('conn-bar')?.remove();
  const el = document.createElement('div'); el.id = 'conn-bar'; el.setAttribute('role', 'alert');
  el.innerHTML = `<span>${s === 'ai' ? 'The AI key is not working.' : CONN_NAME[s] + ' needs to be connected again.'}</span>${connButtons(text, m?.[1])}<button type="button" class="conn-x" aria-label="Close" onclick="this.parentNode.remove()">✕</button>`;
  document.body.append(el);
}
function connRetry(fn) { CONN.retry = fn; }

function connClose() { clearInterval(CONN.timer); document.getElementById('conn-box')?.remove(); }
async function connOpen(service, brand) {
  document.getElementById('conn-bar')?.remove(); connClose();
  const m = document.createElement('div'); m.className = 'modal-overlay'; m.id = 'conn-box';
  m.innerHTML = `<div class="modal" role="dialog" aria-label="Connect ${CONN_NAME[service]}" style="max-width:480px"><div class="modal-title">Connect ${CONN_NAME[service]}</div><div id="conn-body"><span class="spinner"></span></div></div>`;
  document.body.append(m);
  let s; try { s = await api(`/api/connect.php?action=status&service=${service}&brand=${encodeURIComponent(brand || '')}`); } catch (e) { s = { error_box: e.message }; }
  if (!s || !document.getElementById('conn-body')) return;
  CONN.s = s; CONN.brand = s.brand?.slug || brand; connDraw(s.error_box ? 'error' : service);
}
const connInput = (id, label, o = {}) => `<div class="field" style="margin-bottom:12px"><label for="conn-${id}">${label}</label><input id="conn-${id}" type="${o.secret ? 'password' : 'text'}" autocomplete="${o.secret ? 'new-password' : 'off'}" value="${connE(o.value)}" placeholder="${connE(o.hint)}"></div>`;
function connDraw(view) {
  const s = CONN.s, who = s.brand ? `<b>${connE(s.brand.name)}</b>` : '', b = document.getElementById('conn-body'); let h = '', act = '';
  if (view === 'error') h = `<p>${connE(s.error_box)}</p>`;
  if (view === 'shopify') {
    const ready = s.subdomain && s.client_id && s.has_secret && s.mode !== 'client_credentials';
    if (ready) { h = `<p>${who} (${connE(s.subdomain)}.myshopify.com). Shopify opens in a new tab; approve there and this page carries on by itself.</p><p><a href="#" onclick="connDraw('shopify_form');return false">Use a different app or store</a></p>`; act = '<button class="btn primary" onclick="connApprove()">Approve in Shopify</button>'; } else return connDraw('shopify_form');
  }
  if (view === 'shopify_form') { h = `<p>For ${who}. Copy these from the app's Settings page in the Shopify Dev Dashboard. You only do this once.</p>${connInput('subdomain', 'Store name', { value: s.subdomain, hint: 'my-store, for my-store.myshopify.com' })}${connInput('client_id', 'Client ID', { value: s.client_id })}${connInput('client_secret', 'Client secret', { secret: 1, hint: s.has_secret ? 'Saved. Leave empty to keep it' : '' })}<p><a href="#" onclick="connDraw('shopify_token');return false">I have an access token (shpat_) instead</a></p>`; act = '<button class="btn primary" onclick="connSave()">Connect</button>'; }
  if (view === 'shopify_token') { h = `<p>For ${who}. This works only for apps made before 1 December 2026.</p>${connInput('subdomain', 'Store name', { value: s.subdomain })}${connInput('access_token', 'Access token', { secret: 1, hint: 'shpat_…' })}<p><a href="#" onclick="connDraw('shopify_form');return false">Use a client ID and secret instead</a></p>`; act = '<button class="btn primary" onclick="connSave()">Connect</button>'; }
  if (view === 'meta') { h = `<p>For ${who}. Create the token for a system user in Meta Business Settings with ads_read; those do not expire.</p>${connInput('accounts', 'Ad account ID', { value: s.accounts, hint: '1234567890' })}${connInput('access_token', 'New access token', { secret: 1 })}`; act = '<button class="btn primary" onclick="connSave()">Connect</button>'; }
  if (view === 'clarity') { h = `<p>For ${who}. In Clarity open this website's project, then Settings, Data Export, and generate a token. It is used once a day.</p>${connInput('access_token', 'Clarity token', { secret: 1 })}`; act = '<button class="btn primary" onclick="connSave()">Connect</button>'; }
  if (view === 'google') { h = s.has_client ? '<p>One Google account is used for Google Ads, GA4 and Search Console of all brands. Google opens in a new tab: sign in, keep every box ticked, and this page carries on by itself.</p>' : '<p>The Google client ID and secret are not saved yet. Add them once under User Management, AI Configuration.</p>'; act = s.has_client ? '<button class="btn primary" onclick="connApprove()">Approve in Google</button>' : ''; }
  if (view === 'ai') { h = `<p>Used by every AI tool. The key is tested before it is saved.</p><div class="field" style="margin-bottom:12px"><label for="conn-provider">AI company</label><select id="conn-provider"><option value="anthropic">Claude (platform.claude.com)</option><option value="openai"${s.provider === 'openai' ? ' selected' : ''}>OpenAI (platform.openai.com)</option></select></div>${connInput('key', 'New key', { secret: 1 })}`; act = '<button class="btn primary" onclick="connSave()">Test and save</button>'; }
  if (view === 'wait') h = '<p><span class="spinner"></span> Waiting for your approval in the other tab…</p>' + (s.service === 'shopify' ? '<p>If that tab shows an error, <a href="#" onclick="clearInterval(CONN.timer);connDraw(\'shopify_form\');return false">check the store name, client ID and secret</a>.</p>' : '');
  b.innerHTML = `${h}<p id="conn-err" class="conn-err" role="alert"></p><div class="conn-acts"><button class="btn" onclick="connClose()">Cancel</button>${act}</div>`;
  b.querySelector('input:not([value]),input[value=""]')?.focus();
}
function connFail(msg) { const e = document.getElementById('conn-err'); if (e) e.textContent = msg; }
async function connSave() {
  const f = {}; document.querySelectorAll('#conn-body [id^=conn-]:is(input,select)').forEach(x => { f[x.id.slice(5)] = x.value; });
  const btn = document.querySelector('#conn-body .btn.primary'), label = btn.textContent, s = CONN.s.service;
  const win = s === 'shopify' && !f.access_token ? window.open('about:blank', '_blank') : null;   // opened on the click, or the browser blocks it
  btn.disabled = true; btn.textContent = 'Checking…'; connFail('');
  try {
    const r = await api('/api/connect.php?action=save', 'POST', { service: s, brand: CONN.brand, ...f });
    if (r.approve) return connApprove(win);
    win?.close(); connDone();
  } catch (e) { win?.close(); connFail(e.message); btn.disabled = false; btn.textContent = label; }
}
/** Send the person to the approval page, then watch until the new connection is there. */
async function connApprove(win) {
  const s = CONN.s, google = s.service === 'google', status = `/api/connect.php?action=status&service=${s.service}&brand=${encodeURIComponent(CONN.brand)}`;
  const url = google ? '/api/google-auth.php?action=authorize' : '/api/shopify-oauth.php?action=start&brand=' + encodeURIComponent(CONN.brand);
  win ||= window.open('about:blank', '_blank');
  if (!win) return connFail('Your browser blocked the new tab. Allow pop-ups for this site and press the button again.');
  win.location.href = url; connDraw('wait');
  clearInterval(CONN.timer); let n = 0;
  CONN.timer = setInterval(async () => {
    if (++n > 200) { clearInterval(CONN.timer); connDraw(s.service); return connFail('No approval came through in 10 minutes. Try again.'); }
    const r = await api(status).catch(() => null);
    if (!r || !document.getElementById('conn-box')) return;
    if (google ? r.mark !== s.mark : r.connected && r.connected_at !== s.connected_at) { win.close(); connDone(); }
  }, 3000);
}
function connDone() {
  const name = CONN_NAME[CONN.s.service], fn = CONN.retry; connClose(); CONN.retry = null;
  showToast(`${name} ${CONN.s.service === 'ai' ? 'is working' : 'is connected'}.${fn ? ' Carrying on…' : ' Try again now.'}`);
  if (fn) fn();
}
