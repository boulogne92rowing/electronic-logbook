<?php
declare(strict_types=1);
require __DIR__ . '/lib/bootstrap.php';
if (!is_installed()) { header('Location: install.php'); exit; }
ensure_schema();

page_head(cfg('club_name') . ' – ' . t('kiosk.title'));
?>
<body class="kiosk">
<header class="topbar">
  <div class="brand">
    <span class="brand-club"><?= h(cfg('club_name')) ?></span>
    <span class="brand-app"><?= h(t('kiosk.title')) ?></span>
  </div>
  <div class="clock" id="clock" aria-live="off">--:--</div>
  <?= lang_switcher() ?>
  <a class="btn btn-ghost" href="admin.php"><?= h(t('nav.admin')) ?></a>
</header>

<main class="kiosk-main">
  <section class="panel panel-water" aria-labelledby="h-water">
    <div class="panel-head">
      <h1 id="h-water"><?= h(t('kiosk.on_water')) ?> <span class="count" id="water-count"></span></h1>
      <div class="panel-actions">
        <button type="button" id="btn-report" class="btn btn-ghost btn-lg"><?= h(t('report.open')) ?></button>
        <button type="button" id="btn-new" class="btn btn-primary btn-xl"><?= h(t('kiosk.new_outing')) ?></button>
      </div>
    </div>
    <div id="ongoing" class="outing-cards"></div>
  </section>

  <section class="panel panel-log" aria-labelledby="h-log">
    <h2 id="h-log"><?= h(t('kiosk.today')) ?></h2>
    <ol id="today" class="logbook"></ol>
  </section>
</main>

<!-- Assistant de départ : bateau → équipage → départ -->
<dialog id="wizard" class="sheet">
  <form method="dialog" class="sheet-inner" id="wizard-form">
    <header class="sheet-head">
      <ol class="steps" id="steps">
        <li data-step="boat"><?= h(t('wizard.step_boat')) ?></li>
        <li data-step="crew"><?= h(t('wizard.step_crew')) ?></li>
        <li data-step="confirm"><?= h(t('wizard.step_confirm')) ?></li>
      </ol>
      <button type="button" class="btn btn-ghost" data-close><?= h(t('ui.cancel')) ?></button>
    </header>

    <div class="sheet-body">
      <section data-pane="boat">
        <div class="chips" id="type-filter" role="group" aria-label="<?= h(t('wizard.filter_type')) ?>"></div>
        <div class="tile-grid boats" id="boat-grid"></div>
      </section>

      <section data-pane="crew" hidden>
        <div class="crew-bar">
          <div>
            <div class="crew-boat" id="crew-boat"></div>
            <div class="seats" id="seat-strip" aria-hidden="true"></div>
          </div>
          <div class="crew-selected" id="crew-selected" aria-live="polite"></div>
        </div>
        <p class="notice reserved" id="crew-reserved" role="status" hidden></p>
        <p class="notice alert" id="crew-brevet" role="alert" hidden></p>
        <div class="finder">
          <div class="finder-row">
            <input type="search" id="rower-search" placeholder="<?= h(t('wizard.search_rower')) ?>" autocomplete="off">
            <button type="button" class="btn btn-ghost btn-lg" id="btn-guest"><?= h(t('guest.add')) ?></button>
          </div>
          <div class="guest-form" id="guest-form" hidden>
            <label><?= h(t('guest.name')) ?>
              <input type="text" id="guest-name" maxlength="120" autocomplete="off" placeholder="<?= h(t('guest.name_placeholder')) ?>">
            </label>
            <label><?= h(t('f.brevet')) ?>
              <select id="guest-brevet">
                <?php foreach (brevet_options() as $o): ?>
                  <option value="<?= (int)$o['id'] ?>"><?= h($o['label']) ?></option>
                <?php endforeach; ?>
              </select>
            </label>
            <button type="button" class="btn btn-primary btn-lg" id="guest-ok"><?= h(t('guest.confirm')) ?></button>
            <button type="button" class="btn btn-ghost btn-lg" id="guest-cancel"><?= h(t('ui.cancel')) ?></button>
            <p class="guest-help"><?= h(t('guest.help')) ?></p>
          </div>
          <div class="alpha" id="alpha" role="group" aria-label="<?= h(t('wizard.initial')) ?>"></div>
        </div>
        <div class="tile-grid rowers" id="rower-grid"></div>
      </section>

      <section data-pane="confirm" hidden>
        <div class="summary" id="summary"></div>
        <div class="form form-wide">
          <label><?= h(t('f.start_time')) ?>
            <input type="time" id="start-time" required>
          </label>
          <label><?= h(t('f.observations')) ?>
            <textarea id="start-obs" rows="3"></textarea>
          </label>
          <p class="notice reserved" id="confirm-reserved" role="status" hidden></p>
          <p class="notice alert" id="confirm-brevet" role="alert" hidden></p>
          <p class="notice warn" id="crew-warning" hidden></p>
        </div>
      </section>
    </div>

    <footer class="sheet-foot">
      <button type="button" class="btn btn-ghost btn-lg" id="btn-back"><?= h(t('ui.back')) ?></button>
      <button type="button" class="btn btn-primary btn-lg" id="btn-next"><?= h(t('ui.next')) ?></button>
    </footer>
  </form>
</dialog>

<!-- Retour d'un bateau -->
<dialog id="return-dlg" class="sheet sheet-small">
  <form method="dialog" class="sheet-inner" id="return-form">
    <header class="sheet-head">
      <h2><?= h(t('return.title')) ?></h2>
      <button type="button" class="btn btn-ghost" data-close><?= h(t('ui.cancel')) ?></button>
    </header>
    <div class="sheet-body">
      <div class="summary" id="return-summary"></div>
      <div class="form form-wide">
        <label><?= h(t('f.end_time')) ?>
          <input type="time" id="end-time" required>
        </label>
        <label><?= h(t('f.observations')) ?>
          <textarea id="end-obs" rows="2"></textarea>
        </label>
        <details class="issue-box">
          <summary><?= h(t('return.report_issue')) ?></summary>
          <label><?= h(t('f.issue_type_id')) ?>
            <select id="issue-type"></select>
          </label>
          <p class="notice hint" id="issue-hint"><?= h(t('issue.hint_boat')) ?></p>
          <label><?= h(t('issue.details')) ?>
            <input type="text" id="issue-desc" maxlength="255" placeholder="<?= h(t('issue.placeholder_boat')) ?>">
          </label>
          <label class="check"><input type="checkbox" id="issue-unavailable"> <?= h(t('return.mark_unavailable')) ?></label>
        </details>
      </div>
    </div>
    <footer class="sheet-foot">
      <span></span>
      <button type="submit" class="btn btn-primary btn-lg"><?= h(t('return.submit')) ?></button>
    </footer>
  </form>
</dialog>

<!-- Signalement d'un problème hors sortie : bateau ou matériel -->
<dialog id="report-dlg" class="sheet sheet-small">
  <form method="dialog" class="sheet-inner" id="report-form">
    <header class="sheet-head">
      <h2><?= h(t('report.title')) ?></h2>
      <button type="button" class="btn btn-ghost" data-close><?= h(t('ui.cancel')) ?></button>
    </header>
    <div class="sheet-body">
      <div class="form form-wide">
        <div class="chips" role="group" aria-label="<?= h(t('report.target')) ?>" id="report-target">
          <button type="button" data-target="boat" aria-pressed="true"><?= h(t('report.target_boat')) ?></button>
          <button type="button" data-target="equipment" aria-pressed="false"><?= h(t('report.target_equipment')) ?></button>
        </div>
        <div class="report-block" data-for="boat">
          <label><?= h(t('f.boat_id')) ?>
            <select id="report-boat" required></select>
          </label>
        </div>
        <div class="report-block" data-for="equipment" hidden>
          <label><?= h(t('report.equipment_category')) ?>
            <select id="report-category" required disabled></select>
          </label>
          <label><?= h(t('report.equipment_label')) ?>
            <input type="text" id="report-equipment" maxlength="120" required disabled autocomplete="off"
                   list="report-equipment-list" placeholder="<?= h(t('report.equipment_placeholder')) ?>">
            <datalist id="report-equipment-list"></datalist>
          </label>
          <p class="field-hint" id="report-equipment-help"><?= h(t('report.equipment_help')) ?></p>
        </div>
        <label><?= h(t('f.issue_type_id')) ?>
          <select id="report-type" required></select>
        </label>
        <p class="notice hint" id="report-hint"></p>
        <label><span id="report-desc-label"><?= h(t('issue.details')) ?></span>
          <input type="text" id="report-desc" maxlength="255" required autocomplete="off">
        </label>
        <label class="check"><input type="checkbox" id="report-unavailable"> <span id="report-unavailable-label"></span></label>
      </div>
    </div>
    <footer class="sheet-foot">
      <span></span>
      <button type="submit" class="btn btn-primary btn-lg"><?= h(t('report.submit')) ?></button>
    </footer>
  </form>
</dialog>

<div class="toast" id="toast" role="status" aria-live="polite"></div>
<script src="<?= asset('assets/kiosk.js') ?>" defer></script>
</body>
</html>
