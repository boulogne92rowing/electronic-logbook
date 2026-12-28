/* Borne tactile : départs et retours de bateaux. */
'use strict';

const $ = id => document.getElementById(id);
let board = null;                 // dernières données du serveur
// crew : membres dans l'ordre des places, {k: 'r', id} pour un rameur du club, {k: 'g', name, brevet} pour un invité
const state = { step: 'boat', boat: null, crew: [], typeFilter: '', letter: '', search: '' };
let returning = null;             // sortie en cours de retour
let idleTimer = null;

const STEPS = ['boat', 'crew', 'confirm'];
const IDLE_MS = 3 * 60 * 1000;    // l'assistant se ferme après 3 min sans action

/* ---------- Tableau principal ---------- */

async function refresh() {
  try {
    board = await api('board');
    syncServerClock(board.ts, board.tz);
    // Bateaux par nom : ordre alphabétique de la langue, sans tenir compte des majuscules ni des accents,
    // nombres dans l'ordre naturel (« Filippi 2 » avant « Filippi 10 »)
    board.boats.sort((a, b) => a.name.localeCompare(b.name, window.APP.lang, { sensitivity: 'base', numeric: true }));
    renderBoard();
  } catch (e) {
    toast(e.message, 'err');
  }
}

function crewNames(crew) {
  return crew.map(m => esc(m.guest ? t('guest.label', { name: m.name }) : m.name)).join(', ');
}

function renderBoard() {
  const now = nowHM(), today = board.date;
  $('water-count').textContent = board.ongoing.length ? board.ongoing.length : '';

  $('ongoing').innerHTML = board.ongoing.length ? board.ongoing.map(o => {
    const late = o.outing_date !== today;
    const dur = late ? t('kiosk.since_date', { date: fmtDate(o.outing_date) }) : fmtDuration(minutesBetween(o.start_time, now));
    return `<article class="outing-card${late ? ' is-late' : ''}">
      <div class="oc-type">${esc(o.boat_type)}</div>
      <div class="oc-main">
        <h3>${esc(o.boat_name)}</h3>
        <p class="oc-crew">${crewNames(o.crew)}</p>
        <p class="oc-time">${t('kiosk.left_at', { time: esc(o.start_time) })} <span>${esc(dur)}</span></p>
      </div>
      <button type="button" class="btn btn-go btn-lg" data-return="${o.id}">${esc(t('kiosk.return'))}</button>
    </article>`;
  }).join('') : `<p class="empty">${esc(t('kiosk.none_on_water'))}</p>`;

  $('today').innerHTML = board.today.length ? board.today.map(o => `
    <li>
      <span class="lg-time">${esc(o.start_time)}–${esc(o.end_time)}</span>
      <span class="lg-boat"><b>${esc(o.boat_type)}</b> ${esc(o.boat_name)}</span>
      <span class="lg-crew">${crewNames(o.crew)}</span>
    </li>`).join('') : `<li class="empty">${esc(t('kiosk.no_outing_today'))}</li>`;
}

$('ongoing').addEventListener('click', e => {
  const btn = e.target.closest('[data-return]');
  if (btn) openReturn(Number(btn.dataset.return));
});

/* ---------- Assistant de départ ---------- */

function openWizard() {
  Object.assign(state, { step: 'boat', boat: null, crew: [], typeFilter: '', letter: '', search: '' });
  $('rower-search').value = '';
  closeGuestForm();
  $('start-obs').value = '';
  renderStep();
  $('wizard').showModal();
  armIdle();
}

function renderStep() {
  document.querySelectorAll('#wizard [data-pane]').forEach(p => p.hidden = p.dataset.pane !== state.step);
  const idx = STEPS.indexOf(state.step);
  document.querySelectorAll('#steps li').forEach((li, i) => {
    li.classList.toggle('done', i < idx);
    li.toggleAttribute('aria-current', i === idx);
  });
  $('btn-back').style.visibility = idx === 0 ? 'hidden' : 'visible';
  $('btn-next').textContent = state.step === 'confirm' ? t('wizard.go') : t('ui.next');
  $('btn-next').hidden = state.step === 'boat'; // choisir un bateau fait passer à l'étape suivante

  if (state.step === 'boat') renderBoats();
  if (state.step === 'crew') renderCrew();
  if (state.step === 'confirm') renderConfirm();
}

function boatStatus(b) {
  if (b.on_water) return { cls: 'is-out', label: t('status.on_water'), disabled: true };
  if (b.unavailable) return { cls: 'is-off', label: b.unavailable_reason || t('status.unavailable'), disabled: true };
  if (b.open_issues) return { cls: 'is-warn', label: t('status.issues', { n: b.open_issues }), disabled: false };
  return { cls: '', label: '', disabled: false };
}

/** Texte de la réservation d'un bateau : « Réservé : … (jusqu'au …) ». */
function reservedText(b) {
  if (!b.reserved_note) return '';
  return t('reserved.label', { note: b.reserved_note })
    + (b.reserved_until ? ' ' + t('reserved.until', { date: fmtDate(b.reserved_until) }) : '');
}

function seatDots(b, filled = 0) {
  let html = '';
  for (let i = 0; i < b.seats; i++) html += `<i class="${i < filled ? 'on' : ''}"></i>`;
  if (b.coxed) html += `<i class="cox ${filled > b.seats ? 'on' : ''}"></i>`;
  return html;
}

function renderBoats() {
  // Filtres de type dans l'ordre des types (Administration › Types de bateaux), pas dans celui des noms
  const types = [...new Map([...board.boats]
    .sort((a, b) => a.sort_order - b.sort_order || a.type.localeCompare(b.type))
    .map(b => [b.type, true])).keys()];
  $('type-filter').innerHTML = [`<button type="button" data-type="" aria-pressed="${!state.typeFilter}">${esc(t('ui.all'))}</button>`]
    .concat(types.map(ty => `<button type="button" data-type="${esc(ty)}" aria-pressed="${state.typeFilter === ty}">${esc(ty)}</button>`)).join('');

  const list = board.boats.filter(b => !state.typeFilter || b.type === state.typeFilter);
  $('boat-grid').innerHTML = list.length ? list.map(b => {
    const s = boatStatus(b);
    return `<button type="button" class="tile boat-tile ${s.cls}${b.reserved_note ? ' is-reserved' : ''}" data-boat="${b.id}" ${s.disabled ? 'disabled' : ''}>
      <span class="bt-type">${esc(b.type)}</span>
      <span class="bt-name">${esc(b.name)}</span>
      <span class="seats">${seatDots(b)}</span>
      ${b.min_brevet ? `<span class="bt-brevet">${esc(t('brevet.required', { n: b.min_brevet }))}</span>` : ''}
      ${b.reserved_note && !s.disabled ? `<span class="bt-reserved">${esc(reservedText(b))}</span>` : ''}
      ${s.label ? `<span class="bt-status">${esc(s.label)}</span>` : ''}
    </button>`;
  }).join('') : `<p class="empty">${esc(t('wizard.no_boat'))}</p>`;
}

$('type-filter').addEventListener('click', e => {
  const btn = e.target.closest('[data-type]');
  if (!btn) return;
  state.typeFilter = btn.dataset.type;
  renderBoats();
});

$('boat-grid').addEventListener('click', e => {
  const btn = e.target.closest('[data-boat]');
  if (!btn || btn.disabled) return;
  state.boat = board.boats.find(b => b.id === Number(btn.dataset.boat));
  state.crew = [];
  state.step = 'crew';
  renderStep();
  if (state.boat.reserved_note) toast(t('reserved.toast', { text: reservedText(state.boat) }), 'warn');
});

function maxCrew() { return state.boat.seats + state.boat.coxed; }

function brevetLabel(n) { return n > 0 ? t('brevet.level', { n }) : t('brevet.none'); }
function belowBrevet(r) { return state.boat && r.brevet < state.boat.min_brevet; }

/** Nom affiché et brevet d'un membre de l'équipage en cours de constitution. */
function member(e) {
  if (e.k === 'g') return { name: t('guest.label', { name: e.name }), brevet: e.brevet, guest: true };
  const r = board.rowers.find(x => x.id === e.id);
  return { name: `${r.first_name} ${r.last_name}`, brevet: r.brevet, guest: false };
}
const pickedRower = id => state.crew.some(e => e.k === 'r' && e.id === id);

function brevetAlertHtml() {
  const list = state.crew.map(member).filter(belowBrevet);
  if (!list.length) return '';
  const names = list.map(m => esc(`${m.name} (${brevetLabel(m.brevet)})`)).join(', ');
  return `<strong>${esc(t('brevet.alert_title', { min: state.boat.min_brevet }))}</strong> ${names}`;
}

function renderCrew() {
  const b = state.boat;
  $('crew-boat').innerHTML = `<b>${esc(b.type)}</b> ${esc(b.name)} <span class="muted">${esc(t('wizard.crew_count', { n: state.crew.length, max: maxCrew() }))}</span>`
    + (b.min_brevet ? ` <span class="bt-brevet">${esc(t('brevet.required', { n: b.min_brevet }))}</span>` : '');
  const alert = brevetAlertHtml();
  $('crew-brevet').hidden = !alert;
  $('crew-brevet').innerHTML = alert;
  $('crew-reserved').hidden = !b.reserved_note;
  $('crew-reserved').textContent = reservedText(b);
  $('seat-strip').innerHTML = seatDots(b, state.crew.length);
  $('crew-selected').innerHTML = state.crew.length
    ? state.crew.map((e, i) => {
        const m = member(e);
        return `<button type="button" class="chip chip-remove${m.guest ? ' is-guest' : ''}" data-unpick="${i}" aria-label="${esc(t('wizard.remove', { name: m.name }))}">${esc(m.name)}</button>`;
      }).join('')
    : `<span class="muted">${esc(t('wizard.pick_rowers'))}</span>`;

  const letters = [...new Set(board.rowers.map(r => r.last_name.charAt(0).toUpperCase()))].sort();
  $('alpha').innerHTML = [`<button type="button" data-letter="" aria-pressed="${!state.letter}">${esc(t('ui.all'))}</button>`]
    .concat(letters.map(l => `<button type="button" data-letter="${esc(l)}" aria-pressed="${state.letter === l}">${esc(l)}</button>`)).join('');

  const q = state.search.toLowerCase();
  const full = state.crew.length >= maxCrew();
  const list = board.rowers.filter(r =>
    (!state.letter || r.last_name.toUpperCase().startsWith(state.letter)) &&
    (!q || (r.first_name + ' ' + r.last_name + ' ' + r.last_name + ' ' + r.first_name).toLowerCase().includes(q)));

  $('rower-grid').innerHTML = list.length ? list.map(r => {
    const picked = pickedRower(r.id);
    const disabled = r.on_water || (!picked && full);
    const below = belowBrevet(r);
    return `<button type="button" class="tile rower-tile${picked ? ' is-picked' : ''}${r.on_water ? ' is-out' : ''}${below ? ' is-below' : ''}" data-rower="${r.id}"
              aria-pressed="${picked}" ${disabled ? 'disabled' : ''}>
      <span class="rw-name"><b>${esc(r.last_name)}</b> ${esc(r.first_name)}</span>
      <span class="rw-cat">${r.on_water ? esc(t('status.on_water')) : esc(r.category || '')}</span>
      <span class="rw-brevet">${esc(brevetLabel(r.brevet))}${below ? ' · ' + esc(t('brevet.insufficient')) : ''}</span>
    </button>`;
  }).join('') : `<p class="empty">${esc(t('wizard.no_rower'))}</p>`;

  $('btn-next').disabled = state.crew.length === 0;
  $('btn-guest').disabled = full;
  if (full) closeGuestForm();
}

$('alpha').addEventListener('click', e => {
  const btn = e.target.closest('[data-letter]');
  if (!btn) return;
  state.letter = btn.dataset.letter;
  renderCrew();
});

$('rower-search').addEventListener('input', e => {
  state.search = e.target.value.trim();
  state.letter = '';
  renderCrew();
});

$('rower-grid').addEventListener('click', e => {
  const btn = e.target.closest('[data-rower]');
  if (!btn || btn.disabled) return;
  const id = Number(btn.dataset.rower);
  const adding = !pickedRower(id);
  state.crew = adding ? [...state.crew, { k: 'r', id }] : state.crew.filter(e => !(e.k === 'r' && e.id === id));
  renderCrew();
  const r = board.rowers.find(x => x.id === id);
  if (adding && belowBrevet(r)) {
    toast(t('brevet.toast', { name: `${r.first_name} ${r.last_name}`, level: brevetLabel(r.brevet), min: state.boat.min_brevet }), 'warn');
  }
});

$('crew-selected').addEventListener('click', e => {
  const btn = e.target.closest('[data-unpick]');
  if (!btn) return;
  state.crew = state.crew.filter((_, i) => i !== Number(btn.dataset.unpick));
  renderCrew();
});

/* Invité : personne extérieure au club, inscrite seulement pour cette sortie */
function closeGuestForm() {
  $('guest-form').hidden = true;
  $('guest-name').value = '';
  $('guest-brevet').value = '0';
}
$('btn-guest').addEventListener('click', () => {
  $('guest-form').hidden = false;
  $('guest-name').focus();
});
$('guest-cancel').addEventListener('click', closeGuestForm);
function addGuest() {
  const name = $('guest-name').value.trim().replace(/\s+/g, ' ');
  if (!name) { $('guest-name').focus(); toast(t('error.guest_name'), 'err'); return; }
  if (state.crew.length >= maxCrew()) return;
  const g = { k: 'g', name, brevet: Number($('guest-brevet').value) };
  state.crew.push(g);
  closeGuestForm();
  renderCrew();
  if (belowBrevet(g)) {
    toast(t('brevet.toast', { name: t('guest.label', { name }), level: brevetLabel(g.brevet), min: state.boat.min_brevet }), 'warn');
  }
}
$('guest-ok').addEventListener('click', addGuest);
$('guest-name').addEventListener('keydown', e => { if (e.key === 'Enter') { e.preventDefault(); addGuest(); } });

function renderConfirm() {
  const b = state.boat;
  const names = state.crew.map(member).map(m => esc(m.name));
  $('summary').innerHTML = `<div class="sum-type">${esc(b.type)}</div>
    <div><h3>${esc(b.name)}</h3><p>${names.join(', ')}</p></div>`;
  $('start-time').value = nowHM();
  $('start-time').max = nowHM();
  const missing = maxCrew() - state.crew.length;
  $('crew-warning').hidden = missing <= 0;
  $('crew-warning').textContent = missing > 0 ? t('wizard.incomplete', { n: missing }) : '';
  const alert = brevetAlertHtml();
  $('confirm-brevet').hidden = !alert;
  $('confirm-brevet').innerHTML = alert ? alert + `<br>${esc(t('brevet.alert_go'))}` : '';
  $('confirm-reserved').hidden = !b.reserved_note;
  $('confirm-reserved').innerHTML = b.reserved_note
    ? `<strong>${esc(reservedText(b))}</strong><br>${esc(t('reserved.go'))}` : '';
}

$('btn-back').addEventListener('click', () => {
  const idx = STEPS.indexOf(state.step);
  if (idx > 0) { state.step = STEPS[idx - 1]; renderStep(); }
});

$('btn-next').addEventListener('click', async () => {
  if (state.step === 'crew') { state.step = 'confirm'; renderStep(); return; }
  if (state.step !== 'confirm') return;
  const btn = $('btn-next');
  btn.disabled = true;
  try {
    const res = await api('start_outing', { body: {
      boat_id: state.boat.id,
      crew: state.crew.map(e => e.k === 'r' ? { rower_id: e.id } : { guest: { name: e.name, brevet: e.brevet } }),
      start_time: $('start-time').value, observations: $('start-obs').value,
    }});
    $('wizard').close();
    toast(t('wizard.started', { boat: state.boat.name })
          + (res.reserved ? ' ' + t('reserved.logged') : '')
          + (res.brevet_warnings ? ' ' + t('brevet.logged') : ''),
          res.brevet_warnings || res.reserved ? 'warn' : 'ok');
    refresh();
  } catch (e) {
    toast(e.message, 'err');
    refresh().then(() => { if ($('wizard').open) renderStep(); });
  } finally {
    btn.disabled = false;
  }
});

// Entrée dans le champ de recherche ne doit pas fermer l'assistant
$('wizard-form').addEventListener('submit', e => e.preventDefault());

/* ---------- Retour ---------- */

/** Options de la liste des types de problèmes ('boat' ou 'equipment'). */
function typeOptions(scope, withEmpty) {
  return (withEmpty ? `<option value="">${esc(t('issue.choose_type'))}</option>` : `<option value="" disabled selected>${esc(t('issue.choose_type'))}</option>`)
    + board.issue_types[scope].map(o => `<option value="${o.id}">${esc(o.label)}</option>`).join('');
}

function openReturn(id) {
  returning = board.ongoing.find(o => o.id === id);
  if (!returning) return;
  $('return-summary').innerHTML = `<div class="sum-type">${esc(returning.boat_type)}</div>
    <div><h3>${esc(returning.boat_name)}</h3><p>${crewNames(returning.crew)}</p>
    <p class="muted">${esc(t('kiosk.left_at', { time: returning.start_time }))}</p></div>`;
  $('end-time').value = nowHM();
  $('end-obs').value = '';
  $('issue-desc').value = '';
  $('issue-type').innerHTML = typeOptions('boat', true);
  $('issue-unavailable').checked = false;
  document.querySelector('#return-dlg details').open = false;
  $('return-dlg').showModal();
  armIdle();
}

$('return-form').addEventListener('submit', async e => {
  e.preventDefault();
  const btn = e.submitter || e.target.querySelector('[type=submit]');
  btn.disabled = true;
  try {
    await api('end_outing', { body: {
      outing_id: returning.id, end_time: $('end-time').value, observations: $('end-obs').value,
      issue: $('issue-desc').value, issue_type_id: $('issue-type').value, mark_unavailable: $('issue-unavailable').checked,
    }});
    $('return-dlg').close();
    toast(t('return.done', { boat: returning.boat_name }));
    refresh();
  } catch (err) {
    toast(err.message, 'err');
  } finally {
    btn.disabled = false;
  }
});

/* ---------- Signalement hors sortie ---------- */

let reportTarget = 'boat';

function fillReport() {
  document.querySelectorAll('#report-target [data-target]').forEach(b => b.setAttribute('aria-pressed', b.dataset.target === reportTarget));
  const boat = reportTarget === 'boat';
  // Le bloc inactif est masqué et ses champs désactivés (sinon le navigateur bloque l'envoi sur un champ obligatoire caché)
  document.querySelectorAll('#report-dlg .report-block').forEach(el => {
    const on = el.dataset.for === reportTarget;
    el.hidden = !on;
    el.querySelectorAll('select, input').forEach(c => c.disabled = !on);
  });
  if (boat) {
    $('report-boat').innerHTML = `<option value="" disabled selected>${esc(t('report.choose_boat'))}</option>`
      + board.boats.map(b => `<option value="${b.id}">${esc(b.name)} (${esc(b.type)})</option>`).join('');
  } else {
    $('report-category').innerHTML = `<option value="" disabled selected>${esc(t('report.choose_category'))}</option>`
      + board.equipment_categories.map(c => `<option value="${c.id}">${esc(c.label)}</option>`).join('');
    $('report-equipment').value = '';
    fillEquipmentSuggestions();
  }
  $('report-type').innerHTML = typeOptions(reportTarget, false);
  $('report-hint').textContent = t(boat ? 'issue.hint_boat' : 'issue.hint_equipment');
  $('report-desc').placeholder = t(boat ? 'issue.placeholder_boat' : 'issue.placeholder_equipment');
  $('report-desc-label').textContent = t(boat ? 'issue.details' : 'issue.details_equipment');
  $('report-unavailable-label').textContent = t(boat ? 'return.mark_unavailable' : 'report.mark_unavailable_equipment');
}

/** Suggestions : le matériel déjà connu du type choisi. */
function fillEquipmentSuggestions() {
  const cat = Number($('report-category').value);
  $('report-equipment-list').innerHTML = board.equipment
    .filter(e => e.category_id === cat)
    .map(e => `<option value="${esc(e.name)}">${e.unavailable ? esc(t('status.unavailable')) : ''}</option>`).join('');
}
$('report-category').addEventListener('change', fillEquipmentSuggestions);

$('btn-report').addEventListener('click', () => {
  if (!board) { toast(t('error.network'), 'err'); refresh(); return; }
  reportTarget = 'boat';
  $('report-desc').value = '';
  $('report-unavailable').checked = false;
  fillReport();
  $('report-dlg').showModal();
  armIdle();
});

$('report-target').addEventListener('click', e => {
  const b = e.target.closest('[data-target]');
  if (!b || b.dataset.target === reportTarget) return;
  reportTarget = b.dataset.target;
  fillReport();
});

$('report-form').addEventListener('submit', async e => {
  e.preventDefault();
  const btn = e.submitter || e.target.querySelector('[type=submit]');
  const body = { target: reportTarget, issue_type_id: $('report-type').value,
                 description: $('report-desc').value, mark_unavailable: $('report-unavailable').checked };
  if (reportTarget === 'boat') body.id = Number($('report-boat').value);
  else Object.assign(body, { category_id: Number($('report-category').value), equipment: $('report-equipment').value });
  btn.disabled = true;
  try {
    await api('report_issue', { body });
    $('report-dlg').close();
    toast(t('report.done'));
    refresh();
  } catch (err) {
    toast(err.message, 'err');
  } finally {
    btn.disabled = false;
  }
});

/* ---------- Divers ---------- */

function armIdle() {
  clearTimeout(idleTimer);
  idleTimer = setTimeout(() => {
    document.querySelectorAll('dialog[open]').forEach(d => d.close());
  }, IDLE_MS);
}
['pointerdown', 'keydown', 'input'].forEach(ev => document.addEventListener(ev, () => {
  if (document.querySelector('dialog[open]')) armIdle();
}, { passive: true }));

function tick() {
  $('clock').textContent = nowHM();
  if (board) renderBoardTimes();
}
function renderBoardTimes() {
  // Met à jour les durées sans tout redessiner : un rendu complet suffit, la liste est courte.
  if (!document.querySelector('dialog[open]')) renderBoard();
}

$('btn-new').addEventListener('click', () => {
  if (!board) { toast(t('error.network'), 'err'); refresh(); return; }
  openWizard();
});

// Empêche le zoom par double appui sur les écrans tactiles
document.addEventListener('dblclick', e => e.preventDefault(), { passive: false });

refresh();
tick();
setInterval(tick, 15 * 1000);
setInterval(() => { if (!document.querySelector('dialog[open]')) refresh(); }, 60 * 1000);
