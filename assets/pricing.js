// Pricing Calculator: the price maths, the rows shown to people, and the Excel file.
// Used by the calculator (app.html) and by the view-only team page (pricing-view.html).
const CLEAN_PRICES = [99,149,199,249,299,349,399,449,499,549,599,649,699,749,799,849,899,949,
  999,1099,1199,1299,1399,1499,1599,1699,1799,1899,1999,2199,2499,2999,3499,3999,4499,4999];

function cleanPrice(r) {
  for (const p of CLEAN_PRICES) if (p >= r) return p;
  return Math.ceil(r / 100) * 100 - 1;
}

function migrateOrGetGlobals(globalsJson) {
  if (globalsJson && Array.isArray(globalsJson.components)) {
    return globalsJson;
  }
  return {
    components: [],
    target_margin: 15
  };
}

function calcVariant(v, p, globals) {
  const mfgPc = (v.mfgO != null) ? parseFloat(v.mfgO) : (parseFloat(p.mfg_per_pc) || 0);
  const qty   = p.variant_type === 'bundle' ? (v.qty || 1) : 1;
  const mfgCost = mfgPc * qty;

  const packCost = v.packO != null ? parseFloat(v.packO) : 20;
  const shipCost = v.shipO != null ? parseFloat(v.shipO) : 70;

  // Extra Column Charges (Flat or Percentage of Mfg cost)
  let extraCost = 0;
  (p.extras || []).forEach(e => {
    let valStr = (v.extraO && v.extraO[e.label] != null) ? String(v.extraO[e.label]) : String(e.amount || '0');
    valStr = valStr.trim();
    if (valStr.endsWith('%')) {
      const pct = parseFloat(valStr) || 0;
      extraCost += mfgCost * (pct / 100);
    } else {
      extraCost += parseFloat(valStr) || 0;
    }
  });

  const baseCost = mfgCost + packCost + shipCost + extraCost;

  const rtoRate = v.rtoO != null ? parseFloat(v.rtoO) : 15;
  const multiplier = 1 + rtoRate / 100;
  const adjBaseCost = baseCost * multiplier;

  const taxRate = v.taxO != null ? parseFloat(v.taxO) : 18;
  const pgRate = v.pgO != null ? parseFloat(v.pgO) : 2;
  const totalVarPct = (taxRate + pgRate) / 100;

  const targetRoas = v.beRoasO != null ? parseFloat(v.beRoasO) : 3.0;

  let selling = 0;
  let beRoas = 0;

  if (v.sellingO != null) {
    // Case A: User overrides Selling Price
    selling = parseFloat(v.sellingO);
    const contributionMargin = selling * (1 - totalVarPct) - adjBaseCost;
    beRoas = contributionMargin > 0 ? selling / contributionMargin : 99.9;
  } else {
    // Case B: User specifies target ROAS
    const denom = targetRoas * (1 - totalVarPct) - 1;
    const safeDenom = Math.max(0.05, denom);
    const suggestedSelling = (targetRoas * adjBaseCost) / safeDenom;
    selling = cleanPrice(suggestedSelling);
    beRoas = targetRoas;
  }

  // Effective Cost including ad spend
  const adSpend = beRoas > 0 ? selling / beRoas : 0;
  const taxCost = (selling * taxRate) / 100;
  const pgCost = (selling * pgRate) / 100;
  const totalCost = adjBaseCost + taxCost + pgCost + adSpend;

  const comp = v.compO != null ? parseFloat(v.compO) : cleanPrice(selling * 1.5);

  return {
    baseCost,
    multiplier,
    adjC: adjBaseCost,
    effC: totalCost,
    effS: selling,
    selling,
    comp,
    roas: beRoas,
    adSpend,
    pgCost,
    taxCost,
    taxRate,
    pgRate,
    rtoRate,
    shipCost
  };
}

/** Products as the server stores them, ready for the calculator. A price equal to the suggestion is not an override. */
function pricingFromServer(list) {
  return (list || []).map(p => {
    const extras = Array.isArray(p.extras_json) ? p.extras_json : [];
    const globals = migrateOrGetGlobals(p.globals_json);
    const tempP = { ...p, extras, globals };
    return {
      ...p,
      extras,
      globals,
      variants: Array.isArray(p.variants_json) ? p.variants_json.map(v => {
        const calc = calcVariant({ ...v, sellingO: null, compO: null }, tempP, globals);
        const isSellingCalc = v.selling == null || parseFloat(v.selling) === calc.selling;
        const isCompCalc = v.comp == null || parseFloat(v.comp) === calc.comp;
        return {
          ...v,
          sellingO: isSellingCalc ? null : (v.sellingO != null ? parseFloat(v.sellingO) : null),
          compO: isCompCalc ? null : (v.compO != null ? parseFloat(v.compO) : null)
        };
      }) : []
    };
  });
}

// ─── ROWS AND EXCEL ──────────────────────────────────────────────────────────
/** One variant with every figure spelt out. The Excel sheets and the team page both read this. */
function pricingRow(p, v) {
  const c = calcVariant(v, p, p.globals);
  const pieces = p.variant_type === 'bundle' ? (v.qty || 1) : 1;
  const making = ((v.mfgO != null) ? parseFloat(v.mfgO) : (parseFloat(p.mfg_per_pc) || 0)) * pieces;
  const extras = (p.extras || []).map(e => {
    const raw = String((v.extraO && v.extraO[e.label] != null) ? v.extraO[e.label] : (e.amount || '0')).trim();
    const num = parseFloat(raw) || 0, isPct = raw.endsWith('%');
    return { label: e.label, pct: isPct ? num : null, amount: isPct ? making * num / 100 : num };
  });
  const totalCost = c.adjC + c.taxCost + c.pgCost;
  const profit = c.selling - totalCost;
  return {
    name: v.name || 'Default', pieces, making, extras,
    packing: v.packO != null ? parseFloat(v.packO) : 20,
    shipping: c.shipCost,
    rtoRate: c.rtoRate, rto: c.adjC - c.baseCost,
    taxRate: c.taxRate, tax: c.taxCost,
    pgRate: c.pgRate, pg: c.pgCost,
    totalCost, selling: c.selling, mrp: c.comp, profit,
    discount: c.comp > 0 ? 1 - c.selling / c.comp : 0,
    margin: c.selling > 0 ? profit / c.selling : 0,
    breakeven: profit > 0 ? c.selling / profit : null
  };
}

/** Custom column names over all products, each once, in the order they first appear. */
function pricingExtraLabels(list) {
  const seen = new Map();
  list.forEach(p => (p.extras || []).forEach(e => { const k = e.label.toLowerCase(); if (!seen.has(k)) seen.set(k, e.label); }));
  return [...seen.values()];
}

const PRICING_HELP = [
  ['Selling price', 'What the customer pays, tax included.'],
  ['MRP', 'The higher price shown crossed out next to the selling price.'],
  ['Discount', 'How much lower the selling price is than the MRP.'],
  ['Making', 'Cost to make or buy the product.'],
  ['Packing', 'Box, label and packing material for one order.'],
  ['Shipping', 'Courier cost for one order.'],
  ['RTO', 'Return to origin: orders that come back undelivered. This share is added to the making, packing, shipping and other costs.'],
  ['Tax', 'Tax rate × selling price.'],
  ['Payment fee', 'Payment gateway fee, as a share of the selling price.'],
  ['Cost per order', 'All costs above added together. Ads are not included.'],
  ['Profit before ads', 'Selling price minus cost per order. Spend more than this on ads per order and the order makes a loss.'],
  ['Margin', 'Profit before ads as a share of the selling price.'],
  ['Breakeven ROAS', 'Selling price ÷ profit before ads. Ads must bring at least this many rupees of sales per ₹1 spent to avoid a loss.']
];

let _excelLib = null;
function loadExcelLib() {
  if (window.ExcelJS) return Promise.resolve();
  if (!_excelLib) _excelLib = new Promise((ok, no) => {
    const s = document.createElement('script');
    s.src = 'https://cdn.jsdelivr.net/npm/exceljs@4.4.0/dist/exceljs.min.js';
    s.onload = ok;
    s.onerror = () => { _excelLib = null; s.remove(); no(new Error('the Excel tool did not load. Check your internet and try again')); };
    document.head.appendChild(s);
  });
  return _excelLib;
}

function buildPricingWorkbook(ExcelJS, brandName, list) {
  const FONT = 'Franklin Gothic Book', BLUE = 'FF0B57D0', DARK = 'FF1F1F1F', MID = 'FF5E6368';
  const fill = (argb) => ({ type: 'pattern', pattern: 'solid', fgColor: { argb } });
  const line = { style: 'thin', color: { argb: 'FFDADCE0' } };
  const box = { top: line, left: line, bottom: line, right: line };
  const INR = '[>=10000000]"₹"##\\,##\\,##\\,##0;[>=100000]"₹"##\\,##\\,##0;"₹"#,##0';
  const PCT = '0.0%', RATE = '0.0%', X = '0.00"x"';
  const col = (n) => { let s = ''; while (n > 0) { s = String.fromCharCode(65 + (n - 1) % 26) + s; n = Math.floor((n - 1) / 26); } return s; };

  const products = list.filter(p => (p.variants || []).length).map(p => ({ name: p.name || 'Product', rows: p.variants.map(v => pricingRow(p, v)) }));
  const total = products.reduce((n, p) => n + p.rows.length, 0);
  const labels = pricingExtraLabels(list);
  const packs = products.some(p => p.rows.some(r => r.pieces > 1));
  const day = new Date().toLocaleDateString('en-IN', { day: 'numeric', month: 'short', year: 'numeric' });
  const many = (n, w) => `${n} ${w}${n === 1 ? '' : 's'}`;

  const wb = new ExcelJS.Workbook();
  wb.creator = 'Digifyce';
  wb.calcProperties.fullCalcOnLoad = true;

  const newSheet = (name, cols, title, sub, groups) => {
    const head = groups ? 5 : 4;
    const ws = wb.addWorksheet(name, {
      views: [{ state: 'frozen', xSplit: 2, ySplit: head, showGridLines: false }],
      pageSetup: { paperSize: 9, orientation: 'landscape', fitToPage: true, fitToWidth: 1, fitToHeight: 0, printTitlesRow: `1:${head}`, margins: { left: 0.4, right: 0.4, top: 0.5, bottom: 0.6, header: 0.2, footer: 0.3 } },
      headerFooter: { oddFooter: '&L' + day + '&CConfidential @ Digifyce&RPage &P of &N' }
    });
    cols.forEach((c, i) => { ws.getColumn(i + 1).width = c.w; });
    ws.getCell('A1').value = title; ws.getCell('A1').font = { name: FONT, size: 16, bold: true, color: { argb: DARK } };
    ws.getCell('A2').value = sub; ws.getCell('A2').font = { name: FONT, size: 10, color: { argb: MID } };
    ws.getRow(1).height = 24;
    if (groups) {
      let at = 1;
      groups.forEach(([label, span, color]) => {
        if (span > 1) ws.mergeCells(4, at, 4, at + span - 1);
        const c = ws.getCell(4, at);
        c.value = label; c.font = { name: FONT, size: 10, bold: true, color: { argb: DARK } }; c.alignment = { horizontal: 'center' };
        for (let i = 0; i < span; i++) { ws.getCell(4, at + i).fill = fill(color); ws.getCell(4, at + i).border = box; }
        at += span;
      });
    }
    cols.forEach((c, i) => {
      const cell = ws.getCell(head, i + 1);
      cell.value = c.h; cell.font = { name: FONT, size: 10, bold: true, color: { argb: 'FFFFFFFF' } }; cell.fill = fill(BLUE); cell.border = box;
      cell.alignment = { horizontal: i < 2 ? 'left' : 'right', vertical: 'middle', wrapText: true };
    });
    ws.getRow(head).height = 32;
    ws.autoFilter = { from: { row: head, column: 1 }, to: { row: head, column: cols.length } };
    return { ws, head };
  };
  const putHeading = (ws, r, p, n) => {
    for (let i = 1; i <= n; i++) { const c = ws.getCell(r, i); c.fill = fill('FFE8F0FE'); c.border = box; c.font = { name: FONT, size: 11, bold: true, color: { argb: 'FF0842A0' } }; }
    ws.getCell(r, 1).value = p.name;
    ws.getCell(r, 2).value = many(p.rows.length, 'variant');
  };
  const putRow = (ws, r, cols, ctx) => cols.forEach((c, i) => {
    const cell = ws.getCell(r, i + 1), v = c.v(ctx);
    if (v && typeof v === 'object' && v.formula) cell.value = v; else cell.value = v;
    const input = typeof c.input === 'function' ? c.input(ctx) : c.input;
    cell.font = { name: FONT, size: 10, bold: !!c.key, color: { argb: input ? BLUE : DARK } };
    if (c.key) cell.fill = fill('FFE6F4EA');
    if (c.f) cell.numFmt = c.f;
    cell.border = box;
    cell.alignment = { horizontal: i < 2 ? 'left' : 'right', vertical: 'middle', wrapText: i < 2 };
  });
  const redIfLoss = (ws, letters, from, to) => letters.forEach(l => ws.addConditionalFormatting({
    ref: `${l}${from}:${l}${to}`,
    rules: [{ type: 'expression', priority: 1, formulae: [`OR(${l}${from}="Loss",AND(ISNUMBER(${l}${from}),${l}${from}<0))`], style: { font: { color: { argb: 'FFD93025' }, bold: true } } }]
  }));

  // Column order of the cost sheet, needed first because the price list reads from it.
  const costKeys = ['product', 'variant', ...(packs ? ['pieces'] : []), 'making', 'packing', 'shipping', ...labels.map((_, i) => 'x' + i), 'rtoRate', 'rto', 'taxRate', 'tax', 'pgRate', 'pg', 'total', 'selling', 'profit'];
  const L = Object.fromEntries(costKeys.map((k, i) => [k, col(i + 1)]));
  const lastCost = labels.length ? L['x' + (labels.length - 1)] : L.shipping;
  const costAt = (key, row) => `'Cost breakdown'!$${L[key]}$${row}`;
  const COST_TOP = 5, PRICE_TOP = 4;

  // Sheet 1: Price list
  const priceKeys = ['product', 'variant', ...(packs ? ['pieces'] : []), 'selling', 'mrp', 'discount', 'total', 'profit', 'margin', 'breakeven'];
  const P = Object.fromEntries(priceKeys.map((k, i) => [k, col(i + 1)]));
  const priceDefs = {
    product: { h: 'Product', w: 30, v: x => x.p.name },
    variant: { h: 'Variant', w: 22, v: x => x.r.name },
    pieces: { h: 'Pack', w: 11, v: x => x.r.pieces > 1 ? `Pack of ${x.r.pieces}` : 'Single' },
    selling: { h: 'Selling price', w: 13, f: INR, key: true, v: x => ({ formula: costAt('selling', x.cost), result: x.r.selling }) },
    mrp: { h: 'MRP', w: 12, f: INR, input: true, v: x => x.r.mrp },
    discount: { h: 'Discount', w: 11, f: '0%', v: x => ({ formula: `IF(${P.mrp}${x.row}>0,1-${P.selling}${x.row}/${P.mrp}${x.row},0)`, result: x.r.discount }) },
    total: { h: 'Cost per order', w: 13, f: INR, v: x => ({ formula: costAt('total', x.cost), result: x.r.totalCost }) },
    profit: { h: 'Profit before ads', w: 13, f: INR, v: x => ({ formula: `${P.selling}${x.row}-${P.total}${x.row}`, result: x.r.profit }) },
    margin: { h: 'Margin', w: 11, f: PCT, v: x => ({ formula: `IF(${P.selling}${x.row}>0,${P.profit}${x.row}/${P.selling}${x.row},0)`, result: x.r.margin }) },
    breakeven: { h: 'Breakeven ROAS', w: 13, f: X, v: x => ({ formula: `IF(${P.profit}${x.row}>0,${P.selling}${x.row}/${P.profit}${x.row},"Loss")`, result: x.r.breakeven == null ? 'Loss' : x.r.breakeven }) }
  };
  const priceCols = priceKeys.map(k => priceDefs[k]);
  const A = newSheet('Price list', priceCols, `${brandName} · Price list`, `${day} · ${many(products.length, 'product')}, ${many(total, 'variant')} · Prices are for one order`);

  // Sheet 2: Cost breakdown
  const costDefs = {
    product: { h: 'Product', w: 30, v: x => x.p.name },
    variant: { h: 'Variant', w: 22, v: x => x.r.name },
    pieces: priceDefs.pieces,
    making: { h: 'Making', w: 11, f: INR, input: true, v: x => x.r.making },
    packing: { h: 'Packing', w: 11, f: INR, input: true, v: x => x.r.packing },
    shipping: { h: 'Shipping', w: 11, f: INR, input: true, v: x => x.r.shipping },
    rtoRate: { h: 'RTO %', w: 9, f: RATE, input: true, v: x => x.r.rtoRate / 100 },
    rto: { h: 'RTO cost', w: 11, f: INR, v: x => ({ formula: `SUM(${L.making}${x.row}:${lastCost}${x.row})*${L.rtoRate}${x.row}`, result: x.r.rto }) },
    taxRate: { h: 'Tax %', w: 9, f: RATE, input: true, v: x => x.r.taxRate / 100 },
    tax: { h: 'Tax', w: 11, f: INR, v: x => ({ formula: `${L.selling}${x.row}*${L.taxRate}${x.row}`, result: x.r.tax }) },
    pgRate: { h: 'Payment fee %', w: 10, f: RATE, input: true, v: x => x.r.pgRate / 100 },
    pg: { h: 'Payment fee', w: 11, f: INR, v: x => ({ formula: `${L.selling}${x.row}*${L.pgRate}${x.row}`, result: x.r.pg }) },
    total: { h: 'Cost per order', w: 13, f: INR, v: x => ({ formula: `SUM(${L.making}${x.row}:${lastCost}${x.row})+${L.rto}${x.row}+${L.tax}${x.row}+${L.pg}${x.row}`, result: x.r.totalCost }) },
    selling: { h: 'Selling price', w: 13, f: INR, key: true, input: true, v: x => x.r.selling },
    profit: { h: 'Profit before ads', w: 13, f: INR, v: x => ({ formula: `${L.selling}${x.row}-${L.total}${x.row}`, result: x.r.profit }) }
  };
  labels.forEach((label, i) => {
    const find = x => x.r.extras.find(e => e.label.toLowerCase() === label.toLowerCase());
    costDefs['x' + i] = {
      h: label, w: Math.max(11, Math.min(18, label.length + 3)), f: INR, input: x => !!find(x),
      v: x => { const e = find(x); return !e ? '–' : e.pct == null ? e.amount : { formula: `${L.making}${x.row}*${e.pct}%`, result: e.amount }; }
    };
  });
  const costCols = costKeys.map(k => costDefs[k]);
  const B = newSheet('Cost breakdown', costCols, `${brandName} · Cost breakdown`, 'Blue = you can change it and the rest updates. Black = calculated. All amounts are for one order.',
    [['Item', packs ? 3 : 2, 'FFF1F3F4'], ['What it costs', 3 + labels.length, 'FFFEF7E0'], ['Charges', 6, 'FFFCE8E6'], ['Result', 3, 'FFE6F4EA']]);

  let a = PRICE_TOP, b = COST_TOP;
  products.forEach(p => {
    putHeading(A.ws, ++a, p, priceCols.length); putHeading(B.ws, ++b, p, costCols.length);
    p.rows.forEach(r => {
      a++; b++;
      putRow(B.ws, b, costCols, { p, r, row: b });
      putRow(A.ws, a, priceCols, { p, r, row: a, cost: b });
    });
  });
  redIfLoss(A.ws, [P.profit, P.margin, P.breakeven], PRICE_TOP + 1, a);
  redIfLoss(B.ws, [L.profit], COST_TOP + 1, b);
  A.ws.autoFilter.to.row = a; B.ws.autoFilter.to.row = b;

  // Sheet 3: How to read
  const H = wb.addWorksheet('How to read', { views: [{ showGridLines: false }], pageSetup: { paperSize: 9, orientation: 'landscape', fitToPage: true, fitToWidth: 1, fitToHeight: 0 }, headerFooter: { oddFooter: '&CConfidential @ Digifyce' } });
  H.getColumn(1).width = 24; H.getColumn(2).width = 100;
  H.getCell('A1').value = 'How to read this file'; H.getCell('A1').font = { name: FONT, size: 16, bold: true };
  const help = [...PRICING_HELP];
  if (labels.length) help.splice(6, 0, [labels.join(', '), 'Extra cost added for this brand. A dash means it does not apply to that product.']);
  help.push(['Changing a number', 'Change the blue numbers in Cost breakdown, or the MRP in Price list. The selling price stays as it is until you change it. Changes here do not go back to the Digifyce tool.']);
  help.forEach(([k, t], i) => {
    const x = H.getCell(i + 3, 1), y = H.getCell(i + 3, 2);
    x.value = k; y.value = t;
    x.font = { name: FONT, size: 10, bold: true }; y.font = { name: FONT, size: 10 };
    [x, y].forEach(c => { c.border = box; c.alignment = { vertical: 'top', wrapText: true }; });
  });
  return wb;
}

async function downloadPricingExcel(brandName, list) {
  await loadExcelLib();
  const buf = await buildPricingWorkbook(window.ExcelJS, brandName, list).xlsx.writeBuffer();
  const url = URL.createObjectURL(new Blob([buf], { type: 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet' }));
  const d = new Date(), iso = `${d.getFullYear()}-${String(d.getMonth() + 1).padStart(2, '0')}-${String(d.getDate()).padStart(2, '0')}`;
  const el = document.createElement('a');
  el.href = url; el.download = `${brandName.replace(/[\\/:*?"<>|]+/g, ' ').trim()} - Price list - ${iso}.xlsx`;
  document.body.appendChild(el); el.click(); el.remove();
  setTimeout(() => URL.revokeObjectURL(url), 10000);
}
