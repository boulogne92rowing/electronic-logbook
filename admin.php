<?php
declare(strict_types=1);
require __DIR__ . '/lib/bootstrap.php';
if (!is_installed()) { header('Location: install.php'); exit; }
ensure_schema();

page_head(cfg('club_name') . ' – ' . t('admin.title'));
// Onglets regroupés : flotte, matériel, personnes, listes de référence
$groups = [
    'nav.group_fleet'     => ['boats', 'boat_issues'],
    'nav.group_equipment' => ['equipment', 'equipment_issues'],
    'nav.group_people'    => ['rowers', 'outings'],
    'nav.group_lists'     => ['boat_types', 'issue_types', 'equipment_categories', 'rower_categories'],
];
?>
<body class="admin">
<header class="topbar">
  <div class="brand">
    <span class="brand-club"><?= h(cfg('club_name')) ?></span>
    <span class="brand-app"><?= h(t('admin.title')) ?></span>
  </div>
  <span class="spacer"></span>
  <?= lang_switcher() ?>
  <a class="btn btn-ghost" href="index.php"><?= h(t('nav.kiosk')) ?></a>
  <?php if (is_admin()): ?>
    <a class="btn btn-ghost" href="stats.php"><?= h(t('nav.stats')) ?></a>
    <button type="button" class="btn btn-ghost" id="btn-logout"><?= h(t('admin.logout')) ?></button>
  <?php endif; ?>
</header>

<?php if (!is_admin()): ?>
<main class="narrow">
  <h1><?= h(t('admin.login_title')) ?></h1>
  <form class="form" id="login-form">
    <label><?= h(t('admin.password')) ?>
      <input type="password" id="login-password" required autocomplete="current-password" autofocus>
    </label>
    <p class="notice err" id="login-error" hidden></p>
    <button class="btn btn-primary btn-lg" type="submit"><?= h(t('admin.login')) ?></button>
  </form>
</main>
<?php else: ?>
<div class="admin-layout">
  <nav class="admin-nav" aria-label="<?= h(t('admin.title')) ?>">
    <?php foreach ($groups as $group => $tabs): ?>
      <div class="nav-group">
        <span class="nav-group-label"><?= h(t($group)) ?></span>
        <?php foreach ($tabs as $tab): ?>
          <button type="button" data-entity="<?= h($tab) ?>"><?= h(t('entity.' . $tab)) ?></button>
        <?php endforeach; ?>
      </div>
    <?php endforeach; ?>
  </nav>
  <main class="admin-main">
    <div class="toolbar">
      <h1 id="entity-title"></h1>
      <input type="search" id="admin-search" placeholder="<?= h(t('ui.search')) ?>">
      <button type="button" class="btn btn-ghost btn-lg" id="btn-import"><?= h(t('import.open')) ?></button>
      <button type="button" class="btn btn-ghost btn-lg" id="btn-list-import"><?= h(t('lists.open')) ?></button>
      <button type="button" class="btn btn-primary btn-lg" id="btn-add"><?= h(t('ui.add')) ?></button>
    </div>
    <div class="table-wrap"><table class="data" id="data-table"></table></div>
  </main>
</div>

<!-- Import de la flotte depuis un inventaire CSV : choix du fichier, puis aperçu à valider -->
<dialog id="import-dlg" class="sheet">
  <form method="dialog" class="sheet-inner" id="import-form" novalidate>
    <header class="sheet-head">
      <h2><?= h(t('import.title')) ?></h2>
      <button type="button" class="btn btn-ghost" data-close><?= h(t('ui.cancel')) ?></button>
    </header>
    <div class="sheet-body">
      <section id="import-step-file">
        <p><?= h(t('import.intro')) ?></p>
        <table class="data import-map-help">
          <thead><tr><th scope="col"><?= h(t('import.col_file')) ?></th><th scope="col"><?= h(t('import.col_app')) ?></th></tr></thead>
          <tbody>
            <tr><td>Matériel</td><td><?= h(t('f.boat_type_id')) ?></td></tr>
            <tr><td>N° club</td><td><?= h(t('f.inventory_number')) ?></td></tr>
            <tr><td>Marque</td><td><?= h(t('f.manufacturer')) ?></td></tr>
            <tr><td>Nom (Modèle)</td><td><?= h(t('import.map_name_model')) ?></td></tr>
            <tr><td>Commentaires</td><td><?= h(t('f.comments')) ?></td></tr>
          </tbody>
        </table>
        <p class="muted"><?= h(t('import.skip_note', ['list' => implode(', ', cfg('import_skip_types', []))])) ?></p>
        <label class="file-pick">
          <span class="btn btn-primary btn-lg"><?= h(t('import.choose_file')) ?></span>
          <input type="file" id="import-file" accept=".xlsx,.xlsm,.csv,text/csv">
        </label>
        <p class="notice err" id="import-error" hidden></p>
      </section>

      <section id="import-step-preview" hidden>
        <p class="import-summary" id="import-summary"></p>
        <h3><?= h(t('import.types_title')) ?></h3>
        <p class="sub"><?= h(t('import.types_help')) ?></p>
        <div class="table-wrap"><table class="data import-types" id="import-types"></table></div>
        <div id="import-warnings"></div>

        <h3><?= h(t('import.options_title')) ?></h3>
        <label class="check"><input type="checkbox" id="import-erase"> <span id="import-erase-label"></span></label>
        <div class="erase-box" id="import-erase-box" hidden>
          <p id="import-erase-text"></p>
          <label><?= h(t('import.erase_type', ['word' => t('import.erase_word')])) ?>
            <input type="text" id="import-erase-confirm" autocomplete="off" spellcheck="false">
          </label>
        </div>
        <label class="check"><input type="checkbox" id="import-drop-types"> <?= h(t('import.drop_types')) ?></label>
        <details class="as-table">
          <summary id="import-rows-summary"></summary>
          <div class="table-wrap"><table class="data" id="import-rows"></table></div>
        </details>
      </section>
    </div>
    <footer class="sheet-foot">
      <button type="button" class="btn btn-ghost btn-lg" id="import-back" hidden><?= h(t('import.other_file')) ?></button>
      <button type="submit" class="btn btn-primary btn-lg" id="import-go" hidden></button>
    </footer>
  </form>
</dialog>

<!-- Import d'une liste de référence (types de problèmes, catégories) -->
<dialog id="list-dlg" class="sheet">
  <form method="dialog" class="sheet-inner" id="list-form" novalidate>
    <header class="sheet-head">
      <h2 id="list-title"></h2>
      <button type="button" class="btn btn-ghost" data-close><?= h(t('ui.cancel')) ?></button>
    </header>
    <div class="sheet-body">
      <section id="list-step-file">
        <p><?= h(t('lists.intro')) ?></p>
        <label class="file-pick">
          <span class="btn btn-primary btn-lg"><?= h(t('import.choose_file')) ?></span>
          <input type="file" id="list-file" accept=".xlsx,.xlsm,.csv,text/csv">
        </label>
        <p class="notice err" id="list-error" hidden></p>
      </section>
      <section id="list-step-preview" hidden>
        <div class="list-settings">
          <label id="list-sheet-field"><?= h(t('lists.sheet')) ?> <select id="list-sheet"></select></label>
          <label id="list-scope-field"><?= h(t('f.scope')) ?>
            <select id="list-scope">
              <option value="all"><?= h(t('scope.all')) ?></option>
              <option value="boat"><?= h(t('scope.boat')) ?></option>
              <option value="equipment"><?= h(t('scope.equipment')) ?></option>
            </select>
          </label>
        </div>
        <p class="import-summary" id="list-summary"></p>
        <ul class="list-items" id="list-items"></ul>
        <fieldset class="list-mode">
          <legend><?= h(t('lists.mode')) ?></legend>
          <label class="check"><input type="radio" name="list-mode" value="replace" checked> <?= h(t('lists.mode_replace')) ?></label>
          <label class="check"><input type="radio" name="list-mode" value="add"> <?= h(t('lists.mode_add')) ?></label>
        </fieldset>
        <div id="list-cleanup"></div>
      </section>
    </div>
    <footer class="sheet-foot">
      <button type="button" class="btn btn-ghost btn-lg" id="list-back" hidden><?= h(t('import.other_file')) ?></button>
      <button type="submit" class="btn btn-primary btn-lg" id="list-go" hidden></button>
    </footer>
  </form>
</dialog>

<dialog id="edit-dlg" class="sheet sheet-small">
  <form class="sheet-inner" id="edit-form" novalidate>
    <header class="sheet-head">
      <h2 id="edit-title"></h2>
      <button type="button" class="btn btn-ghost" data-close><?= h(t('ui.cancel')) ?></button>
    </header>
    <div class="sheet-body"><div class="form form-wide" id="edit-fields"></div></div>
    <footer class="sheet-foot">
      <button type="button" class="btn btn-danger" id="btn-delete"><?= h(t('ui.delete')) ?></button>
      <button type="submit" class="btn btn-primary btn-lg"><?= h(t('ui.save')) ?></button>
    </footer>
  </form>
</dialog>
<?php endif; ?>

<div class="toast" id="toast" role="status" aria-live="polite"></div>
<script src="<?= asset('assets/admin.js') ?>" defer></script>
<script src="<?= asset('assets/import.js') ?>" defer></script>
<script src="<?= asset('assets/lists.js') ?>" defer></script>
</body>
</html>
