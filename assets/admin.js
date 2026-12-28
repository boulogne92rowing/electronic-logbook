/* Écran d'administration : formulaires générés à partir des définitions de lib/entities.php */
'use strict';

const $ = id => document.getElementById(id);

/* ---------- Connexion ---------- */
if ($('login-form')) {
  $('login-form').addEventListener('submit', async e => {
    e.preventDefault();
    try {
      await api('login', { body: { password: $('login-password').value } });
      location.reload();
    } catch (err) {
      $('login-error').textContent = err.message;
      $('login-error').hidden = false;
    }
  });
}

if ($('btn-logout')) {
  $('btn-logout').addEventListener('click', async () => {
    await api('logout', { body: {} }).catch(() => {});
    location.reload();
  });
}

/* ---------- Gestion des tables ---------- */
if ($('data-table')) initAdmin();

async function initAdmin() {
  let meta, current = null, rows = [], editing = null, searchTimer;
  const optionCache = {};

  try {
    meta = (await api('meta')).entities;
  } catch (e) { toast(e.message, 'err'); return; }

  const label = f => t('f.' + f);

  async function options(entity, fresh = false, filter = '') {
    const key = entity + '|' + filter;
    if (fresh || !optionCache[key]) optionCache[key] = (await api('options', { params: { entity, filter } })).options;
    return optionCache[key];
  }

  const brevetOpts = () => meta.rowers.fields.brevet.options;

  function guestRow(g = { name: '', brevet: 0 }) {
    return `<div class="guest-row">
      <input type="text" class="guest-name" maxlength="120" value="${esc(g.name)}" placeholder="${esc(t('guest.name_placeholder'))}" aria-label="${esc(t('guest.name'))}">
      <select class="guest-brevet" aria-label="${esc(t('f.brevet'))}">
        ${brevetOpts().map(o => `<option value="${o.id}" ${String(o.id) === String(g.brevet) ? 'selected' : ''}>${esc(o.label)}</option>`).join('')}
      </select>
      <button type="button" class="btn btn-ghost" data-guest-remove aria-label="${esc(t('ui.delete'))}">×</button>
    </div>`;
  }

  function cell(row, f, def) {
    const v = row[f];
    if (f === 'open_issues') return v > 0 ? `<span class="badge badge-warn">${esc(v)}</span>` : '';
    if (f === 'reserved_note') {
      if (!v) return '';
      const expired = row.reserved_until && row.reserved_until < todayISO();
      const until = row.reserved_until ? ' ' + t('reserved.until', { date: fmtDate(row.reserved_until) }) : '';
      return `<span class="badge ${expired ? '' : 'badge-reserved'}" title="${esc(v + until)}">${esc(expired ? t('reserved.expired') : t('reserved.badge'))}</span>`
           + ` <span class="clip">${esc(v)}</span>`;
    }
    if (!def) return esc(v);
    switch (def.type) {
      case 'bool':
        if (!Number(v)) return '';
        return f === 'unavailable' ? `<span class="badge badge-off" title="${esc(row.unavailable_reason || '')}">${esc(t('status.unavailable'))}</span>`
                                   : '<span class="yes" aria-label="✓">✓</span>';
      case 'enum': {
        const o = def.options.find(x => String(x.id) === String(v));
        return o ? esc(o.label) : esc(v);
      }
      case 'ref':
      case 'rowers':
      case 'guests': return esc(row[f + '__label']);
      case 'date': return esc(fmtDate(v));
      case 'textarea': return `<span class="clip">${esc(v)}</span>`;
      default: return esc(v);
    }
  }

  async function load(entity) {
    current = entity;
    document.body.dataset.entity = entity;   // la feuille de style affiche « Importer » sur l'onglet Bateaux
    document.querySelectorAll('.admin-nav button').forEach(b => b.setAttribute('aria-current', b.dataset.entity === entity));
    $('entity-title').textContent = t('entity.' + entity);
    history.replaceState(null, '', '#' + entity);
    await reload();
  }

  async function reload() {
    const m = meta[current];
    try {
      rows = (await api('list', { params: { entity: current, q: $('admin-search').value.trim() } })).rows;
    } catch (e) { toast(e.message, 'err'); return; }

    const head = '<thead><tr>' + m.list.map(f => `<th scope="col">${esc(label(f))}</th>`).join('') + '</tr></thead>';
    const body = rows.length
      ? rows.map(r => `<tr data-id="${r.id}" tabindex="0" class="${Number(r.archived) ? 'is-archived' : ''}">`
          + m.list.map(f => `<td>${cell(r, f, m.fields[f])}</td>`).join('') + '</tr>').join('')
      : `<tr><td colspan="${m.list.length}" class="empty">${esc(t('admin.empty'))}</td></tr>`;
    $('data-table').innerHTML = head + '<tbody>' + body + '</tbody>';
  }

  /* ---- Formulaire ---- */

  async function fieldHtml(name, def, value) {
    const id = 'fld-' + name;
    const req = def.required ? ' required' : '';
    const star = def.required ? ' <span class="req" aria-hidden="true">*</span>' : '';
    const err = `<span class="field-err" data-err="${name}"></span>`
              + (def.hint ? `<span class="field-hint">${esc(t(def.hint))}</span>` : '');
    const v = value ?? '';
    switch (def.type) {
      case 'bool':
        return `<label class="check"><input type="checkbox" name="${name}" ${Number(v) ? 'checked' : ''}> ${esc(label(name))}</label>`;
      case 'textarea':
        return `<label for="${id}"><span>${esc(label(name))}${star}</span><textarea id="${id}" name="${name}" rows="3"${req}>${esc(v)}</textarea>${err}</label>`;
      case 'ref': {
        const opts = await options(def.ref, true, def.ref_filter || '');
        return `<label for="${id}"><span>${esc(label(name))}${star}</span><select id="${id}" name="${name}"${req}>
          <option value="">—</option>
          ${opts.map(o => `<option value="${o.id}" ${String(o.id) === String(v) ? 'selected' : ''}>${esc(o.label)}</option>`).join('')}
        </select>${err}</label>`;
      }
      case 'enum':
        return `<label for="${id}"><span>${esc(label(name))}${star}</span><select id="${id}" name="${name}"${req}>
          ${def.options.map(o => `<option value="${esc(o.id)}" ${String(o.id) === String(v) ? 'selected' : ''}>${esc(o.label)}</option>`).join('')}
        </select>${err}</label>`;
      case 'rowers': {
        const opts = await options('rowers', true);
        const sel = (value || []).map(String);
        return `<fieldset class="multi" data-multi="${name}"><legend>${esc(label(name))}</legend>
          <input type="search" class="multi-search" placeholder="${esc(t('ui.search'))}">
          <div class="multi-list">${opts.map(o => `<label class="check"><input type="checkbox" value="${o.id}" ${sel.includes(String(o.id)) ? 'checked' : ''}> ${esc(o.label)}</label>`).join('')}</div>
          ${err}</fieldset>`;
      }
      case 'guests':
        return `<fieldset class="multi" data-guests="${name}"><legend>${esc(label(name))}</legend>
          <div class="guest-list">${(value || []).map(guestRow).join('')}</div>
          <button type="button" class="btn btn-ghost" data-guest-add>${esc(t('guest.add'))}</button>
          ${err}</fieldset>`;
      default: {
        const type = { int: 'number', date: 'date', time: 'time' }[def.type] || 'text';
        const extra = def.type === 'int' ? ` inputmode="numeric" step="1"${def.min !== undefined ? ` min="${def.min}"` : ''}` : '';
        return `<label for="${id}"><span>${esc(label(name))}${star}</span><input id="${id}" type="${type}" name="${name}" value="${esc(v)}"${req}${extra}>${err}</label>`;
      }
    }
  }

  async function openEdit(id) {
    const m = meta[current];
    let row = {};
    if (id) {
      try { row = (await api('get', { params: { entity: current, id } })).row; }
      catch (e) { toast(e.message, 'err'); return; }
    } else {
      for (const [f, def] of Object.entries(m.fields)) {
        if (def.default === 'today') row[f] = todayISO();
        else if (def.default !== undefined) row[f] = def.default;
      }
      if (current === 'outings') row.start_time = nowHM();
    }
    editing = id || null;
    $('edit-title').textContent = (id ? t('ui.edit') : t('ui.add')) + ' – ' + t('entity.' + current);
    const parts = [];
    for (const [f, def] of Object.entries(m.fields)) parts.push(await fieldHtml(f, def, row[f]));
    $('edit-fields').innerHTML = parts.join('');
    $('btn-delete').hidden = !id;
    $('edit-dlg').showModal();
  }

  function collect() {
    const m = meta[current], data = { id: editing };
    for (const [f, def] of Object.entries(m.fields)) {
      if (def.type === 'rowers') {
        data[f] = [...document.querySelectorAll(`[data-multi="${f}"] .multi-list input:checked`)].map(i => Number(i.value));
        continue;
      }
      if (def.type === 'guests') {
        data[f] = [...document.querySelectorAll(`[data-guests="${f}"] .guest-row`)]
          .map(r => ({ name: r.querySelector('.guest-name').value.trim(), brevet: Number(r.querySelector('.guest-brevet').value) }))
          .filter(g => g.name);
        continue;
      }
      const el = $('edit-form').elements[f];
      if (!el) continue;
      data[f] = def.type === 'bool' ? el.checked : el.value;
    }
    return data;
  }

  $('edit-form').addEventListener('submit', async e => {
    e.preventDefault();
    document.querySelectorAll('[data-err]').forEach(s => s.textContent = '');
    try {
      await api('save', { params: { entity: current }, body: collect() });
      $('edit-dlg').close();
      toast(t('admin.saved'));
      reload();
    } catch (err) {
      if (err.fields) {
        for (const [f, msg] of Object.entries(err.fields)) {
          const s = document.querySelector(`[data-err="${f}"]`);
          if (s) s.textContent = msg;
        }
      }
      toast(err.message, 'err');
    }
  });

  $('btn-delete').addEventListener('click', async () => {
    if (!editing || !confirm(t('admin.confirm_delete'))) return;
    try {
      await api('delete', { params: { entity: current }, body: { id: editing } });
      $('edit-dlg').close();
      toast(t('admin.deleted'));
      reload();
    } catch (err) {
      // Bateau ou rameur avec un historique de sorties : proposer de l'archiver
      if (err.data && err.data.can_archive) {
        if (!confirm(err.message)) return;
        try {
          await api('archive', { params: { entity: current }, body: { id: editing } });
          $('edit-dlg').close();
          toast(t('admin.archived'));
          reload();
        } catch (e2) { toast(e2.message, 'err'); }
        return;
      }
      toast(err.message, 'err');
    }
  });

  // Invités : ajout et retrait de lignes
  $('edit-fields').addEventListener('click', e => {
    if (e.target.closest('[data-guest-add]')) {
      const list = e.target.closest('[data-guests]').querySelector('.guest-list');
      list.insertAdjacentHTML('beforeend', guestRow());
      list.lastElementChild.querySelector('input').focus();
    }
    const rm = e.target.closest('[data-guest-remove]');
    if (rm) rm.closest('.guest-row').remove();
  });

  // Filtre de la liste des rameurs dans le formulaire « sortie »
  $('edit-fields').addEventListener('input', e => {
    if (!e.target.classList.contains('multi-search')) return;
    const q = e.target.value.toLowerCase();
    e.target.nextElementSibling.querySelectorAll('label').forEach(l => {
      l.hidden = q && !l.textContent.toLowerCase().includes(q) && !l.querySelector('input').checked;
    });
  });

  /* ---- Navigation ---- */

  document.querySelector('.admin-nav').addEventListener('click', e => {
    const b = e.target.closest('[data-entity]');
    if (b) { $('admin-search').value = ''; load(b.dataset.entity); }
  });
  $('data-table').addEventListener('click', e => {
    const tr = e.target.closest('tr[data-id]');
    if (tr) openEdit(Number(tr.dataset.id));
  });
  $('data-table').addEventListener('keydown', e => {
    const tr = e.target.closest('tr[data-id]');
    if (tr && (e.key === 'Enter' || e.key === ' ')) { e.preventDefault(); openEdit(Number(tr.dataset.id)); }
  });
  $('btn-add').addEventListener('click', () => openEdit(null));
  document.addEventListener('admin:reload', () => reload());
  $('admin-search').addEventListener('input', () => {
    clearTimeout(searchTimer);
    searchTimer = setTimeout(reload, 250);
  });

  const start = location.hash.slice(1);
  load(meta[start] ? start : 'boats');
}
