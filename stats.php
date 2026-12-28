<?php
declare(strict_types=1);
require __DIR__ . '/lib/bootstrap.php';
if (!is_installed()) { header('Location: install.php'); exit; }
ensure_schema();
if (!is_admin()) { header('Location: admin.php'); exit; }

page_head(cfg('club_name') . ' – ' . t('stats.title'));
?>
<body class="admin stats">
<header class="topbar">
  <div class="brand">
    <span class="brand-club"><?= h(cfg('club_name')) ?></span>
    <span class="brand-app"><?= h(t('stats.title')) ?></span>
  </div>
  <span class="spacer"></span>
  <?= lang_switcher() ?>
  <a class="btn btn-ghost" href="index.php"><?= h(t('nav.kiosk')) ?></a>
  <a class="btn btn-ghost" href="admin.php"><?= h(t('nav.admin')) ?></a>
</header>

<main class="stats-main">
  <form class="period" id="period">
    <label><?= h(t('stats.from')) ?> <input type="date" id="from" required></label>
    <label><?= h(t('stats.to')) ?> <input type="date" id="to" required></label>
    <div class="chips" role="group" aria-label="<?= h(t('stats.presets')) ?>">
      <button type="button" data-preset="30d"><?= h(t('stats.preset_30d')) ?></button>
      <button type="button" data-preset="12m"><?= h(t('stats.preset_12m')) ?></button>
      <button type="button" data-preset="year"><?= h(t('stats.preset_year')) ?></button>
      <button type="button" data-preset="lastyear"><?= h(t('stats.preset_lastyear')) ?></button>
    </div>
    <p class="notice err" id="period-error" hidden></p>
  </form>

  <section class="figures" id="figures" aria-live="polite"></section>

  <section class="card wide">
    <h2><?= h(t('stats.uses_over_time')) ?></h2>
    <p class="sub" id="uses-unit"></p>
    <div class="chart" id="chart-uses"></div>
  </section>

  <section class="card wide">
    <h2><?= h(t('stats.week_by_season')) ?></h2>
    <p class="sub"><?= h(t('stats.week_by_season_sub')) ?></p>
    <div id="heatmap" class="heatmap-wrap"></div>
  </section>

  <section class="card">
    <h2><?= h(t('stats.most_used')) ?></h2>
    <ol class="ranking" id="top-boats"></ol>
  </section>
  <section class="card">
    <h2><?= h(t('stats.least_used')) ?></h2>
    <ol class="ranking" id="least-boats"></ol>
  </section>

  <section class="card wide" id="below">
    <h2><?= h(t('stats.below_title')) ?></h2>
    <p class="sub" id="below-sub"></p>
    <div class="table-wrap"><table class="data" id="below-people"></table></div>
    <details class="as-table" id="below-details">
      <summary><?= h(t('stats.below_details')) ?></summary>
      <div class="table-wrap"><table class="data" id="below-rows"></table></div>
    </details>
  </section>

  <section class="card wide">
    <h2><?= h(t('stats.issues_over_time')) ?></h2>
    <p class="sub" id="issues-sub"></p>
    <div class="chart" id="chart-issues"></div>
  </section>

  <section class="card wide">
    <h2><?= h(t('stats.issues_by_boat')) ?></h2>
    <ol class="ranking" id="issue-boats"></ol>
  </section>
</main>

<div class="chart-tip" id="tip" role="status" hidden></div>
<div class="toast" id="toast" role="status" aria-live="polite"></div>
<script src="<?= asset('assets/stats.js') ?>" defer></script>
</body>
</html>
