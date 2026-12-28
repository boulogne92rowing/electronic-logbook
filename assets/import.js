/* Import de la flotte depuis un inventaire Excel (.xlsx, .xlsm) ou CSV (onglet Bateaux de l'administration). */
'use strict';

(() => {
  const $ = id => document.getElementById(id);
  if (!$('import-dlg')) return;

  let upload = null;       // fichier envoyé : {name, data (base64)} pour un classeur, {csv} pour un CSV
  let fileName = '';
  let preview = null;

  /* ---------- Étape 1 : fichier ---------- */

  function showStep(step) {
    $('import-step-file').hidden = step !== 'file';
    $('import-step-preview').hidden = step !== 'preview';
    $('import-back').hidden = step !== 'preview';
    $('import-go').hidden = step !== 'preview';
  }

  function reset() {
    upload = null;
    preview = null;
    $('import-file').value = '';
    $('import-error').hidden = true;
    $('import-erase').checked = false;
    $('import-erase-confirm').value = '';
    $('import-erase-box').hidden = true;
    $('import-drop-types').checked = false;
    showStep('file');
  }

  $('btn-import').addEventListener('click', () => {
    reset();
    $('import-dlg').showModal();
  });
  $('import-back').addEventListener('click', reset);

  $('import-file').addEventListener('change', async () => {
    const file = $('import-file').files[0];
    if (!file) return;
    $('import-error').hidden = true;
    try {
      upload = await readUpload(file);
      fileName = file.name;
      preview = await api('import_preview', { body: { file: upload, erase: false } });
    } catch (e) {
      $('import-file').value = '';
      return fail(e.message);
    }
    renderPreview();
    showStep('preview');
  });

  function fail(msg) {
    $('import-error').textContent = msg;
    $('import-error').hidden = false;
  }

  /* ---------- Étape 2 : aperçu ---------- */

  function renderPreview() {
    const p = preview;
    const created = p.rows.filter(r => r.action === 'create').length;
    const updated = p.rows.filter(r => r.action === 'update').length;
    const unchanged = p.rows.length - created - updated;
    const newTypes = p.file_types.filter(ft => !ft.suggested).length;
    $('import-summary').textContent = t('import.summary', {
      file: p.sheet ? `${fileName} › ${p.sheet}` : fileName, n: p.rows.length, created, updated, unchanged, skipped: p.skipped,
    }) + (newTypes ? ' ' + t('import.summary_types', { n: newTypes }) : '');

    // Options : effacement de la flotte actuelle
    const c = p.current;
    $('import-erase').disabled = !c.boats;
    $('import-erase-label').textContent = c.boats ? t('import.erase', { boats: c.boats }) : t('import.erase_nothing');
    $('import-erase-text').textContent = t('import.erase_warning', { boats: c.boats, outings: c.outings, issues: c.issues });

    // Correspondance des types
    const brevetOpts = sel => p.brevet_options.map(o => `<option value="${o.id}" ${o.id === sel ? 'selected' : ''}>${esc(o.label)}</option>`).join('');
    $('import-types').innerHTML = `<thead><tr>
        <th scope="col">${esc(t('import.col_file_type'))}</th><th scope="col">${esc(t('import.col_count'))}</th>
        <th scope="col">${esc(t('import.col_app_type'))}</th></tr></thead><tbody>`
      + p.file_types.map((ft, i) => `<tr data-i="${i}">
        <td><b>${esc(ft.raw)}</b></td><td>${ft.count}</td>
        <td>
          <select class="type-choice" aria-label="${esc(t('import.col_app_type'))} : ${esc(ft.raw)}">
            <option value="new" ${ft.suggested ? '' : 'selected'}>${esc(t('import.create_type', { code: ft.new.code }))}</option>
            <optgroup label="${esc(t('import.existing_types'))}">
              ${p.types.map(tp => `<option value="${tp.id}" ${tp.id === ft.suggested ? 'selected' : ''}>${esc(tp.code)}</option>`).join('')}
            </optgroup>
          </select>
          <div class="new-type" ${ft.suggested ? 'hidden' : ''}>
            <label>${esc(t('f.code'))}<input type="text" class="nt-code" maxlength="40" value="${esc(ft.new.code)}"></label>
            <label>${esc(t('f.seats'))}<input type="number" class="nt-seats" min="1" max="20" step="1" inputmode="numeric" value="${ft.new.seats}"></label>
            <label class="check"><input type="checkbox" class="nt-coxed" ${ft.new.coxed ? 'checked' : ''}> ${esc(t('f.coxed'))}</label>
            <label>${esc(t('f.min_brevet'))}<select class="nt-brevet">${brevetOpts(ft.new.min_brevet)}</select></label>
          </div>
        </td></tr>`).join('') + '</tbody>';

    // Alertes
    const warned = p.rows.filter(r => r.warnings.length);
    $('import-warnings').innerHTML = warned.length ? `<h3>${esc(t('import.warnings_title', { n: warned.length }))}</h3>
      <ul class="import-warnings">${warned.map(r => r.warnings.map(w =>
        `<li><span class="muted">${esc(t('import.line', { n: r.line }))}</span> ${esc(w)}</li>`).join('')).join('')}</ul>` : '';

    // Détail des lignes
    $('import-rows-summary').textContent = t('import.rows_details', { n: p.rows.length });
    $('import-rows').innerHTML = `<thead><tr>
        <th scope="col">${esc(t('import.col_line'))}</th><th scope="col">${esc(t('f.boat_type_id'))}</th>
        <th scope="col">${esc(t('f.inventory_number'))}</th><th scope="col">${esc(t('f.manufacturer'))}</th>
        <th scope="col">${esc(t('f.name'))}</th><th scope="col">${esc(t('f.model'))}</th>
        <th scope="col">${esc(t('f.comments'))}</th><th scope="col">${esc(t('import.col_action'))}</th></tr></thead><tbody>`
      + p.rows.map(r => `<tr class="${r.warnings.length ? 'has-warning' : ''}">
        <td>${r.line}</td><td>${esc(r.type)}</td><td>${esc(r.inventory || '–')}</td><td>${esc(r.manufacturer || '–')}</td>
        <td>${esc(r.name)}</td><td>${esc(r.model || '')}</td>
        <td><span class="clip" title="${esc(r.comments || '')}">${esc(r.comments || '')}</span></td>
        <td><span class="badge ${r.action === 'create' ? 'badge-new' : r.action === 'unchanged' ? 'badge-quiet' : ''}">${esc(t('import.action_' + r.action))}</span></td></tr>`).join('')
      + '</tbody>';

    $('import-go').textContent = t('import.go', { n: p.rows.length });
    $('import-go').disabled = !p.rows.length;
  }

  // Effacer avant l'import : l'aperçu est recalculé (tous les bateaux deviennent nouveaux)
  $('import-erase').addEventListener('change', async () => {
    const erase = $('import-erase').checked;
    $('import-erase-box').hidden = !erase;
    $('import-erase-confirm').value = '';
    const keep = mappingState();
    try {
      preview = await api('import_preview', { body: { file: upload, erase } });
    } catch (e) { toast(e.message, 'err'); return; }
    renderPreview();
    restoreMapping(keep);
    if (erase) $('import-erase-confirm').focus();
  });

  /** Choix de types déjà faits, conservés quand l'aperçu est recalculé. */
  function mappingState() {
    const st = {};
    document.querySelectorAll('#import-types tr[data-i]').forEach(tr => {
      st[preview.file_types[Number(tr.dataset.i)].raw] = [...tr.querySelectorAll('select, input')].map(el => el.type === 'checkbox' ? el.checked : el.value);
    });
    return st;
  }
  function restoreMapping(st) {
    document.querySelectorAll('#import-types tr[data-i]').forEach(tr => {
      const v = st[preview.file_types[Number(tr.dataset.i)].raw];
      if (!v) return;
      [...tr.querySelectorAll('select, input')].forEach((el, i) => { if (el.type === 'checkbox') el.checked = v[i]; else el.value = v[i]; });
      tr.querySelector('.new-type').hidden = tr.querySelector('.type-choice').value !== 'new';
    });
  }

  // Choix « nouveau type » : afficher les réglages du type à créer
  $('import-types').addEventListener('change', e => {
    if (!e.target.classList.contains('type-choice')) return;
    e.target.closest('td').querySelector('.new-type').hidden = e.target.value !== 'new';
  });

  function collectMapping() {
    const mapping = {};
    for (const tr of document.querySelectorAll('#import-types tr[data-i]')) {
      const ft = preview.file_types[Number(tr.dataset.i)];
      const choice = tr.querySelector('.type-choice').value;
      if (choice !== 'new') { mapping[ft.raw] = { id: Number(choice) }; continue; }
      const code = tr.querySelector('.nt-code').value.trim();
      const seats = Number(tr.querySelector('.nt-seats').value);
      if (!code || !Number.isInteger(seats) || seats < 1 || seats > 20) {
        tr.querySelector(code ? '.nt-seats' : '.nt-code').focus();
        throw new Error(t('import.error_new_type', { type: ft.raw }));
      }
      mapping[ft.raw] = { create: { code, seats, coxed: tr.querySelector('.nt-coxed').checked,
                                    min_brevet: Number(tr.querySelector('.nt-brevet').value) } };
    }
    return mapping;
  }

  $('import-form').addEventListener('submit', async e => {
    e.preventDefault();
    let types;
    try { types = collectMapping(); } catch (err) { toast(err.message, 'err'); return; }
    const erase = $('import-erase').checked;
    const word = t('import.erase_word');
    const typed = $('import-erase-confirm').value;
    if (erase && fold(typed) !== fold(word)) {
      $('import-erase-confirm').focus();
      toast(t('import.error_erase_confirm', { word }), 'err');
      return;
    }
    if (erase && !confirm(t('import.erase_last_check', { boats: preview.current.boats, outings: preview.current.outings }))) return;
    const btn = $('import-go');
    btn.disabled = true;
    try {
      const r = await api('import_commit', { body: { file: upload, types, options: {
        erase, erase_confirm: typed, drop_unused_types: $('import-drop-types').checked,
      } } });
      $('import-dlg').close();
      let msg = t('import.done', { created: r.created, updated: r.updated, unchanged: r.unchanged, types: r.types_created });
      if (r.erased) msg = t('import.done_erased', { boats: r.erased.boats, outings: r.erased.outings }) + ' ' + msg;
      if (r.types_deleted) msg += ' ' + t('import.done_types_deleted', { n: r.types_deleted });
      toast(msg);
      document.dispatchEvent(new Event('admin:reload'));
    } catch (err) {
      toast(err.message, 'err');
    } finally {
      btn.disabled = false;
    }
  });
})();
