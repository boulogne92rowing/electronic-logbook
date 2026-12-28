/* Outils partagés par la borne et l'administration. */
'use strict';

/** Traduction : t('clé', {var: valeur}) */
function t(key, vars) {
  let s = (window.APP.i18n && window.APP.i18n[key]) || key;
  if (vars) for (const k in vars) s = s.split('{' + k + '}').join(vars[k]);
  return s;
}

function esc(v) {
  return String(v ?? '').replace(/[&<>"']/g, c => ({ '&': '&amp;', '<': '&lt;', '>': '&gt;', '"': '&quot;', "'": '&#39;' }[c]));
}

/** Appel à l'API. Lance une Error portant .fields en cas d'erreur de formulaire. */
async function api(action, { params = {}, body = null } = {}) {
  const qs = new URLSearchParams({ action, ...params });
  const opts = { headers: { 'X-CSRF-Token': window.APP.csrf }, credentials: 'same-origin' };
  if (body !== null) {
    opts.method = 'POST';
    opts.headers['Content-Type'] = 'application/json';
    opts.body = JSON.stringify(body);
  }
  let res, data;
  try {
    res = await fetch('api.php?' + qs, opts);
    data = await res.json();
  } catch (e) {
    throw new Error(t('error.network'));
  }
  if (!res.ok || data.error) {
    const err = new Error(data.error || t('error.server'));
    err.fields = data.fields || null;
    err.data = data;
    err.status = res.status;
    throw err;
  }
  return data;
}

let toastTimer;
function toast(msg, kind = 'ok') {
  const el = document.getElementById('toast');
  if (!el) return;
  // Une fenêtre ouverte avec showModal() passe au-dessus de tout le reste de la page :
  // le message est donc placé dans cette fenêtre, sur sa propre ligne au-dessus des boutons, puis rendu à la page.
  const dialogs = document.querySelectorAll('dialog[open]');
  const dialog = dialogs.length ? dialogs[dialogs.length - 1] : null;
  const host = dialog ? (dialog.querySelector('.sheet-foot') || dialog) : document.body;
  if (el.parentElement !== host) host.prepend(el);
  el.textContent = msg;
  el.dataset.kind = kind;
  el.classList.add('show');
  clearTimeout(toastTimer);
  toastTimer = setTimeout(() => el.classList.remove('show'), kind === 'ok' ? 3000 : 6000);
}

function fmtDate(iso) {
  if (!iso) return '';
  const d = new Date(iso + 'T12:00:00');
  return d.toLocaleDateString(window.APP.lang, { day: '2-digit', month: '2-digit', year: 'numeric' });
}

/* Écart entre l'horloge du serveur et celle de l'appareil : l'heure proposée suit le serveur,
   qui refuse les heures de départ futures. */
/* Heure du serveur : écart d'horloge ET fuseau horaire du serveur (tz = secondes à l'est d'UTC),
   pour que l'heure proposée soit la même que celle du serveur, quel que soit le réglage de l'appareil. */
let serverOffsetMs = 0, serverTz = null;
function syncServerClock(ts, tz) {
  if (ts) serverOffsetMs = ts * 1000 - Date.now();
  if (tz !== undefined && tz !== null) serverTz = Number(tz);
}
syncServerClock(window.APP.ts, window.APP.tz);

/** Date et heure murales du serveur, lues avec getUTC…() */
function serverWall() {
  const ms = Date.now() + serverOffsetMs;
  if (serverTz === null) { const d = new Date(ms); return new Date(ms - d.getTimezoneOffset() * 60000); }
  return new Date(ms + serverTz * 1000);
}

function nowHM() {
  const d = serverWall();
  return String(d.getUTCHours()).padStart(2, '0') + ':' + String(d.getUTCMinutes()).padStart(2, '0');
}

function todayISO() {
  return serverWall().toISOString().slice(0, 10);
}

/** Durée en minutes entre deux heures HH:MM (même jour). */
function minutesBetween(a, b) {
  const [ah, am] = a.split(':').map(Number), [bh, bm] = b.split(':').map(Number);
  return (bh * 60 + bm) - (ah * 60 + am);
}

function fmtDuration(min) {
  if (min < 0) min = 0;
  const h = Math.floor(min / 60), m = min % 60;
  return h ? `${h} h ${String(m).padStart(2, '0')}` : `${m} min`;
}

/* Fermeture des fenêtres via les boutons [data-close] */
document.addEventListener('click', e => {
  const btn = e.target.closest('[data-close]');
  if (btn) btn.closest('dialog')?.close();
});

/** Minuscules sans accents ni espaces superflus, pour comparer deux textes. */
function fold(s) {
  return String(s ?? '').normalize('NFD').replace(/[̀-ͯ]/g, '').toLowerCase().trim().replace(/\s+/g, ' ');
}

/**
 * Prépare un fichier choisi par l'utilisateur pour l'envoi au serveur :
 * classeur Excel (.xlsx, .xlsm) → {name, data: base64} ; CSV → {name, csv: texte}
 * (lu en UTF-8, ou en Windows-1252 comme les CSV d'Excel en français).
 */
async function readUpload(file) {
  if (/\.(xlsx|xlsm)$/i.test(file.name)) {
    if (file.size > 10_000_000) throw new Error(t('import.error_size'));
    const bytes = new Uint8Array(await file.arrayBuffer());
    let bin = '';
    for (let i = 0; i < bytes.length; i += 0x8000) bin += String.fromCharCode.apply(null, bytes.subarray(i, i + 0x8000));
    return { name: file.name, data: btoa(bin) };
  }
  if (/\.(csv|txt)$/i.test(file.name) || file.type === 'text/csv') {
    if (file.size > 2_000_000) throw new Error(t('import.error_size'));
    const buf = await file.arrayBuffer();
    let text;
    try { text = new TextDecoder('utf-8', { fatal: true }).decode(buf); }
    catch (e) { text = new TextDecoder('windows-1252').decode(buf); }
    return { name: file.name, csv: text };
  }
  throw new Error(t('import.error_format'));
}
