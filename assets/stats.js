/* Page de statistiques : graphiques en SVG, sans bibliothèque externe. */
'use strict';

const $ = id => document.getElementById(id);
const L = window.APP.lang;
const SEASONS = ['spring', 'summer', 'autumn', 'winter'];
let data = null;

/* ---------- Période ---------- */

function iso(d) {
  return d.getFullYear() + '-' + String(d.getMonth() + 1).padStart(2, '0') + '-' + String(d.getDate()).padStart(2, '0');
}

function preset(name) {
  const t = new Date(), y = t.getFullYear();
  switch (name) {
    case '30d': { const f = new Date(t); f.setDate(f.getDate() - 29); return [iso(f), iso(t)]; }
    case '12m': { const f = new Date(t); f.setFullYear(y - 1); f.setDate(f.getDate() + 1); return [iso(f), iso(t)]; }
    case 'year': return [`${y}-01-01`, iso(t)];
    case 'lastyear': return [`${y - 1}-01-01`, `${y - 1}-12-31`];
  }
}

function markPreset() {
  document.querySelectorAll('[data-preset]').forEach(b => {
    const [f, to] = preset(b.dataset.preset);
    b.setAttribute('aria-pressed', f === $('from').value && to === $('to').value);
  });
}

async function load() {
  const from = $('from').value, to = $('to').value;
  markPreset();
  if (!from || !to) return;
  const err = $('period-error');
  if (from > to) { err.textContent = t('stats.error_order'); err.hidden = false; return; }
  err.hidden = true;
  try {
    data = await api('stats', { params: { from, to } });
  } catch (e) {
    err.textContent = e.message; err.hidden = false; return;
  }
  try { sessionStorage.setItem('stats-period', JSON.stringify([from, to])); } catch (e) {}
  render();
}

/* ---------- Mise en forme ---------- */

const nf = new Intl.NumberFormat(L);
const nf1 = new Intl.NumberFormat(L, { maximumFractionDigits: 1 });
const d = s => new Date(s + 'T12:00:00');
const fmtDay = s => d(s).toLocaleDateString(L, { day: 'numeric', month: 'short', year: 'numeric' });
const fmtMonth = s => d(s).toLocaleDateString(L, { month: 'long', year: 'numeric' });
const hours = min => nf1.format(min / 60);
const weekdays = [...Array(7)].map((_, i) => new Date(2024, 0, 1 + i).toLocaleDateString(L, { weekday: 'short' })); // 1 janv. 2024 = lundi

function bucketLabel(s, unit) {
  if (unit === 'month') return fmtMonth(s);
  if (unit === 'week') return t('stats.week_of', { date: fmtDay(s) });
  return d(s).toLocaleDateString(L, { weekday: 'short', day: 'numeric', month: 'short', year: 'numeric' });
}
function axisLabel(s, unit) {
  if (unit === 'month') return d(s).toLocaleDateString(L, { month: 'short', year: '2-digit' });
  return d(s).toLocaleDateString(L, { day: 'numeric', month: 'short' });
}

/* ---------- Infobulle ---------- */

const tip = $('tip');
function showTip(html, x, y) {
  tip.innerHTML = html;
  tip.hidden = false;
  const r = tip.getBoundingClientRect();
  tip.style.left = Math.max(8, Math.min(x - r.width / 2, innerWidth - r.width - 8)) + 'px';
  tip.style.top = Math.max(8, y - r.height - 14) + 'px';
}
function hideTip() { tip.hidden = true; }
document.addEventListener('scroll', hideTip, { passive: true });
document.addEventListener('pointerdown', e => { if (!e.target.closest('[data-tip],[data-heat]')) hideTip(); });

/* ---------- Histogramme ---------- */

function niceMax(v) {
  if (v <= 4) return Math.max(v, 1);
  const p = Math.pow(10, Math.floor(Math.log10(v)));
  return [1, 2, 2.5, 5, 10].map(m => m * p).find(m => m >= v);
}

/**
 * Histogramme vertical sur un axe de dates continu.
 * rows : [{date, n}], unit : day|week|month, unitKey : clé de traduction de la valeur (« {n} sorties »)
 */
function barChart(el, rows, unit, unitKey) {
  el._chart = [rows, unit, unitKey];
  const W = Math.max(280, Math.round(el.clientWidth || 960)), H = 260, padL = 36, padR = 8, padT = 12, padB = 28;
  const iw = W - padL - padR, ih = H - padT - padB;
  const max = niceMax(Math.max(0, ...rows.map(r => r.n)));
  const step = iw / Math.max(rows.length, 1);
  const gap = step > 6 ? 2 : 0;
  const bw = Math.max(1, step - gap);
  const y = v => padT + ih - (v / max) * ih;

  const ticks = max <= 4 ? [...Array(max + 1).keys()] : [0, max / 4, max / 2, (3 * max) / 4, max].filter(v => Number.isInteger(v));
  let svg = `<svg viewBox="0 0 ${W} ${H}" width="${W}" height="${H}" role="img" aria-label="${esc(t('stats.chart_aria'))}">`;
  for (const v of ticks) {
    svg += `<line class="grid" x1="${padL}" x2="${W - padR}" y1="${y(v)}" y2="${y(v)}"/>`
         + `<text class="tick" x="${padL - 6}" y="${y(v) + 4}" text-anchor="end">${nf.format(v)}</text>`;
  }
  const every = Math.ceil(rows.length / Math.max(2, Math.floor(iw / 90))); // une étiquette tous les ~90 px
  rows.forEach((r, i) => {
    const x = padL + i * step + gap / 2;
    if (r.n > 0) {
      const h = Math.max(2, (r.n / max) * ih), top = padT + ih - h, rad = Math.min(4, bw / 2, h);
      svg += `<path class="bar" d="M${x},${padT + ih} V${top + rad} Q${x},${top} ${x + rad},${top} H${x + bw - rad} Q${x + bw},${top} ${x + bw},${top + rad} V${padT + ih} Z"/>`;
    }
    if (i % every === 0) svg += `<text class="tick" x="${x + bw / 2}" y="${H - 8}" text-anchor="middle">${esc(axisLabel(r.date, unit))}</text>`;
    // zone de survol / d'appui plus large que la barre
    svg += `<rect class="hit" data-tip="${i}" x="${padL + i * step}" y="${padT}" width="${step}" height="${ih}"/>`;
  });
  svg += `<line class="axis" x1="${padL}" x2="${W - padR}" y1="${padT + ih}" y2="${padT + ih}"/></svg>`;

  const table = `<details class="as-table"><summary>${esc(t('stats.show_table'))}</summary><table class="data">
    <thead><tr><th scope="col">${esc(t('stats.period'))}</th><th scope="col">${esc(t('stats.count'))}</th></tr></thead>
    <tbody>${rows.map(r => `<tr><td>${esc(bucketLabel(r.date, unit))}</td><td>${nf.format(r.n)}</td></tr>`).join('')}</tbody></table></details>`;

  el.innerHTML = `<div class="plot">${svg}</div>` + table;
  const svgEl = el.querySelector('svg');
  const handler = e => {
    const hit = e.target.closest('.hit');
    if (!hit) return hideTip();
    const r = rows[Number(hit.dataset.tip)];
    svgEl.querySelectorAll('.hit.on').forEach(h => h.classList.remove('on'));
    hit.classList.add('on');
    const b = hit.getBoundingClientRect();
    showTip(`<b>${esc(t(unitKey, { n: nf.format(r.n) }))}</b><br>${esc(bucketLabel(r.date, unit))}`, b.left + b.width / 2, b.top + 20);
  };
  svgEl.addEventListener('pointermove', handler);
  svgEl.addEventListener('pointerdown', handler);
  svgEl.addEventListener('pointerleave', e => { if (e.pointerType === 'mouse') { hideTip(); svgEl.querySelectorAll('.hit.on').forEach(h => h.classList.remove('on')); } });
}

/* ---------- Carte de chaleur saisons × jours ---------- */

function heatmap(el, bySeason) {
  const max = Math.max(1, ...SEASONS.flatMap(s => Object.values(bySeason[s])));
  let html = `<table class="heatmap"><thead><tr><th scope="col"></th>${weekdays.map(w => `<th scope="col">${esc(w)}</th>`).join('')}<th scope="col">${esc(t('stats.total'))}</th></tr></thead><tbody>`;
  for (const s of SEASONS) {
    const row = bySeason[s];
    const total = Object.values(row).reduce((a, b) => a + b, 0);
    html += `<tr><th scope="row">${esc(t('season.' + s))}</th>`;
    for (let i = 1; i <= 7; i++) {
      const v = row[i];
      const share = total ? Math.round((v / total) * 100) : 0;
      // séquentiel une seule teinte : de la surface (0) à la couleur pleine (max)
      const pct = v ? 12 + Math.round((v / max) * 88) : 0;
      html += `<td style="--p:${pct}%" class="${pct > 55 ? 'dark' : ''}" data-heat="${esc(t('stats.heat_tip', { n: v, day: weekdays[i - 1], season: t('season.' + s), share }))}">${nf.format(v)}</td>`;
    }
    html += `<td class="tot">${nf.format(total)}</td></tr>`;
  }
  el.innerHTML = html + '</tbody></table>';
  const show = e => {
    const td = e.target.closest('[data-heat]');
    if (!td) return hideTip();
    const b = td.getBoundingClientRect();
    showTip(esc(td.dataset.heat), b.left + b.width / 2, b.top);
  };
  el.querySelector('table').addEventListener('pointermove', show);
  el.querySelector('table').addEventListener('pointerdown', show);
  el.querySelector('table').addEventListener('pointerleave', e => { if (e.pointerType === 'mouse') hideTip(); });
}

/* ---------- Classements ---------- */

function ranking(el, list, valueOf, labelOf, max) {
  if (!list.length) { el.innerHTML = `<li class="empty">${esc(t('stats.no_data'))}</li>`; return; }
  el.innerHTML = list.map(b => {
    const v = valueOf(b);
    const w = max ? Math.max(v ? 2 : 0, (v / max) * 100) : 0;
    const flags = (b.unavailable ? ` <span class="badge badge-off">${esc(t('status.unavailable'))}</span>` : '')
                + (b.archived ? ` <span class="badge">${esc(t('stats.archived'))}</span>` : '');
    return `<li><span class="rk-name"><b>${esc(b.type)}</b> ${esc(b.name)}${flags}</span>
      <span class="rk-val">${labelOf(b)}</span>
      <span class="rk-bar" aria-hidden="true"><i style="width:${w}%"></i></span></li>`;
  }).join('');
}

/* ---------- Sorties sans le brevet requis ---------- */

function renderBelow(b) {
  const brevet = n => n > 0 ? t('brevet.level', { n }) : t('brevet.none');
  const who = (name, guest) => esc(name) + (guest ? ` <span class="badge">${esc(t('guest.badge'))}</span>` : '');
  $('below-sub').textContent = b.people.length
    ? t('stats.below_sub', { people: nf.format(b.people.length), outings: nf.format(b.outings) })
    : t('stats.below_none');
  $('below-people').hidden = !b.people.length;
  $('below-details').hidden = !b.people.length;
  if (!b.people.length) return;

  $('below-people').innerHTML = `<thead><tr>
      <th scope="col">${esc(t('stats.below_person'))}</th><th scope="col">${esc(t('stats.below_count'))}</th>
      <th scope="col">${esc(t('stats.below_boats'))}</th><th scope="col">${esc(t('stats.below_last'))}</th>
      <th scope="col">${esc(t('stats.below_now'))}</th></tr></thead><tbody>`
    + b.people.map(p => `<tr><td>${who(p.name, p.guest)}</td><td>${nf.format(p.count)}</td>
      <td>${esc(p.boats.join(', '))}</td><td>${esc(fmtDay(p.last))}</td>
      <td>${p.guest ? '–' : esc(brevet(p.brevet_now))}</td></tr>`).join('') + '</tbody>';

  $('below-rows').innerHTML = `<thead><tr>
      <th scope="col">${esc(t('f.outing_date'))}</th><th scope="col">${esc(t('f.start_time'))}</th>
      <th scope="col">${esc(t('f.boat_id'))}</th><th scope="col">${esc(t('stats.below_person'))}</th>
      <th scope="col">${esc(t('stats.below_held'))}</th><th scope="col">${esc(t('stats.below_required'))}</th></tr></thead><tbody>`
    + b.rows.map(r => `<tr><td>${esc(fmtDay(r.date))}</td><td>${esc(r.start_time)}</td>
      <td><b>${esc(r.type)}</b> ${esc(r.boat)}</td><td>${who(r.name, r.guest)}</td>
      <td>${esc(brevet(r.brevet))}</td><td>${esc(brevet(r.required))}</td></tr>`).join('') + '</tbody>';
}

/* ---------- Rendu ---------- */

function figure(value, label, note = '') {
  return `<div class="figure"><span class="fig-value">${value}</span><span class="fig-label">${esc(label)}</span>${note ? `<span class="fig-note">${note}</span>` : ''}</div>`;
}

function render() {
  const o = data.outings, i = data.issues;
  const med = i.median_fix_days;
  $('figures').innerHTML =
      figure(nf.format(o.total), t('stats.fig_outings'), esc(t('stats.fig_rowers', { n: nf.format(o.rower_outings) })))
    + figure(hours(o.minutes), t('stats.fig_hours'))
    + figure(med === null ? '–' : nf1.format(med), t('stats.fig_median'),
             esc(med === null ? t('stats.fig_median_none') : t('stats.fig_median_note', { n: nf.format(i.fixed) })))
    + figure(nf.format(i.total), t('stats.fig_issues'), esc(t('stats.fig_open', { n: nf.format(i.open) })));

  $('uses-unit').textContent = t('stats.unit_' + data.unit);
  barChart($('chart-uses'), o.by_period, data.unit, 'stats.n_outings');
  heatmap($('heatmap'), o.by_season_weekday);

  const boatLabel = b => `${esc(t('stats.n_outings', { n: nf.format(b.uses) }))} <span class="muted">· ${esc(t('stats.n_hours', { n: hours(b.minutes) }))}</span>`;
  const maxUses = Math.max(0, ...data.boats.top.map(b => b.uses));
  ranking($('top-boats'), data.boats.top, b => b.uses, boatLabel, maxUses);
  ranking($('least-boats'), data.boats.least, b => b.uses, boatLabel, maxUses);

  renderBelow(data.below_brevet);

  $('issues-sub').textContent = t('stats.unit_' + data.unit);
  barChart($('chart-issues'), i.by_period, data.unit, 'stats.n_issues');
  const maxIss = Math.max(0, ...i.by_boat.map(b => b.count));
  ranking($('issue-boats'), i.by_boat, b => b.count,
    b => esc(t('stats.n_issues', { n: nf.format(b.count) })) + (b.open ? ` <span class="muted">· ${esc(t('stats.n_open', { n: nf.format(b.open) }))}</span>` : ''), maxIss);
}

// Redessine les histogrammes quand la largeur change (rotation de la tablette…)
let resizeTimer, lastWidth = innerWidth;
addEventListener('resize', () => {
  if (innerWidth === lastWidth) return;
  lastWidth = innerWidth;
  clearTimeout(resizeTimer);
  resizeTimer = setTimeout(() => document.querySelectorAll('.chart').forEach(el => el._chart && barChart(el, ...el._chart)), 150);
});

/* ---------- Démarrage ---------- */

document.querySelector('.period .chips').addEventListener('click', e => {
  const b = e.target.closest('[data-preset]');
  if (!b) return;
  [$('from').value, $('to').value] = preset(b.dataset.preset);
  load();
});
$('from').addEventListener('change', load);
$('to').addEventListener('change', load);
$('period').addEventListener('submit', e => { e.preventDefault(); load(); });

let initial = preset('12m');
try { const s = JSON.parse(sessionStorage.getItem('stats-period')); if (Array.isArray(s) && s.length === 2) initial = s; } catch (e) {}
[$('from').value, $('to').value] = initial;
load();
