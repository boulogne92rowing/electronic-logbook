/* Import d'une liste de référence (types de problèmes, catégories) depuis un classeur ou un CSV. */
'use strict';

(() => {
  const $ = id => document.getElementById(id);
  if (!$('list-dlg')) return;

  let entity = '';
  let upload = null;
  let preview = null;

  const mode = () => document.querySelector('input[name="list-mode"]:checked').value;

  function showStep(step) {
    $('list-step-file').hidden = step !== 'file';
    $('list-step-preview').hidden = step !== 'preview';
    $('list-back').hidden = step !== 'preview';
    $('list-go').hidden = step !== 'preview';
  }

  function reset() {
    upload = null;
    preview = null;
    $('list-file').value = '';
    $('list-error').hidden = true;
    document.querySelector('input[name="list-mode"][value="replace"]').checked = true;
    showStep('file');
  }

  $('btn-list-import').addEventListener('click', () => {
    entity = document.body.dataset.entity;
    $('list-title').textContent = t('lists.title', { list: t('entity.' + entity) });
    reset();
    $('list-dlg').showModal();
  });
  $('list-back').addEventListener('click', reset);

  async function load(sheet = null) {
    preview = await api('list_preview', { params: { entity }, body: { file: upload, sheet } });
    render();
  }

  $('list-file').addEventListener('change', async () => {
    const file = $('list-file').files[0];
    if (!file) return;
    $('list-error').hidden = true;
    try {
      upload = await readUpload(file);
      await load();
    } catch (e) {
      $('list-file').value = '';
      $('list-error').textContent = e.message;
      $('list-error').hidden = false;
      return;
    }
    showStep('preview');
  });

  $('list-sheet').addEventListener('change', async () => {
    try { await load($('list-sheet').value); } catch (e) { toast(e.message, 'err'); }
  });
  document.querySelectorAll('input[name="list-mode"]').forEach(r => r.addEventListener('change', renderCleanup));

  function render() {
    const p = preview;
    $('list-sheet-field').hidden = p.sheets.length < 2 && !p.sheets[0].name;
    $('list-sheet').innerHTML = p.sheets.map(s =>
      `<option value="${esc(s.name)}" ${s.name === p.sheet ? 'selected' : ''}>${esc(s.name || '—')} (${s.count})</option>`).join('');
    $('list-scope-field').hidden = !p.has_scope;
    const title = p.sheets.find(s => s.name === p.sheet).title;
    $('list-summary').textContent = t('lists.summary', { n: p.items.length, title });
    $('list-items').innerHTML = p.items.map(i => `<li>${esc(i)}</li>`).join('');
    $('list-go').textContent = t('lists.go', { n: p.items.length });
    renderCleanup();
  }

  /** Remplacement : ce que deviennent les éléments actuels absents du fichier. */
  function renderCleanup() {
    const p = preview;
    if (mode() !== 'replace') { $('list-cleanup').innerHTML = ''; return; }
    const used = p.current.filter(c => c.status === 'used');
    const deleted = p.current.filter(c => c.status === 'delete');
    const same = p.current.filter(c => c.status === 'same');
    const opts = c => [
      ...(p.nullable ? [['none', t(entity === 'issue_types' ? 'lists.choice_none_type' : 'lists.choice_none')]] : []),
      ['keep', t('lists.choice_keep')],
      ...p.items.map(i => ['item:' + i, t('lists.choice_item', { label: i })]),
    ].map(([v, l]) => `<option value="${esc(v)}" ${v === c.suggest ? 'selected' : ''}>${esc(l)}</option>`).join('');

    let html = `<h3>${esc(t('lists.cleanup_title'))}</h3>`;
    if (!used.length && !deleted.length) html += `<p class="muted">${esc(t('lists.cleanup_nothing'))}</p>`;
    if (used.length) {
      html += `<p>${esc(t('lists.cleanup_used'))}</p><div class="table-wrap"><table class="data">
        <thead><tr><th scope="col">${esc(t('lists.col_current'))}</th><th scope="col">${esc(t('lists.col_used'))}</th>
        <th scope="col">${esc(t('lists.col_becomes'))}</th></tr></thead><tbody>`
        + used.map(c => `<tr><td>${esc(c.label)}</td><td>${c.used}</td>
            <td><select data-choice="${c.id}" aria-label="${esc(t('lists.col_becomes'))} : ${esc(c.label)}">${opts(c)}</select></td></tr>`).join('')
        + '</tbody></table></div>';
    }
    if (deleted.length) {
      html += `<p>${esc(t('lists.cleanup_deleted', { n: deleted.length }))} <span class="muted">${deleted.map(c => esc(c.label)).join(' · ')}</span></p>`;
    }
    if (same.length) html += `<p class="muted">${esc(t('lists.cleanup_same', { n: same.length }))}</p>`;
    if (p.keeps_other) html += `<p class="muted">${esc(t('lists.keeps_other'))}</p>`;
    $('list-cleanup').innerHTML = html;
  }

  $('list-form').addEventListener('submit', async e => {
    e.preventDefault();
    const choices = {};
    document.querySelectorAll('#list-cleanup [data-choice]').forEach(s => { choices[s.dataset.choice] = s.value; });

    // Confirmation quand des éléments existants sont supprimés ou des données rattachées ailleurs
    if (mode() === 'replace') {
      const p = preview;
      const used = p.current.filter(c => c.status === 'used');
      const removed = p.current.filter(c => c.status === 'delete').length + used.filter(c => choices[c.id] !== 'keep').length;
      const moved = used.filter(c => choices[c.id].startsWith('item:')).reduce((n, c) => n + c.used, 0);
      const cleared = used.filter(c => choices[c.id] === 'none').reduce((n, c) => n + c.used, 0);
      if (removed && !confirm(t('lists.confirm', { removed, moved, cleared }))) return;
    }

    const btn = $('list-go');
    btn.disabled = true;
    try {
      const r = await api('list_commit', { params: { entity }, body: {
        file: upload, sheet: preview.sheet, mode: mode(), scope: $('list-scope').value, choices,
      } });
      $('list-dlg').close();
      toast(t('lists.done', { added: r.added, total: r.total, deleted: r.deleted, moved: r.moved_refs }));
      document.dispatchEvent(new Event('admin:reload'));
    } catch (err) {
      toast(err.message, 'err');
    } finally {
      btn.disabled = false;
    }
  });
})();
