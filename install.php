<?php
declare(strict_types=1);
require __DIR__ . '/lib/bootstrap.php';

$error = '';
$done  = false;

if (is_installed() && !is_admin()) {
    http_response_code(403);
    page_head(t('install.title'));
    echo '<body class="page-install"><main class="narrow"><h1>' . h(t('install.title')) . '</h1><p>'
       . h(t('install.already')) . '</p><p><a class="btn" href="admin.php">' . h(t('nav.admin')) . '</a></p></main></body></html>';
    exit;
}

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $pwd = (string)($_POST['password'] ?? '');
    if (!hash_equals(csrf_token(), (string)($_POST['csrf'] ?? ''))) {
        $error = t('error.csrf');
    } elseif (mb_strlen($pwd) < 6) {
        $error = t('install.password_short');
    } else {
        try {
            $pdo = db();
            $fresh = !is_installed() && setting('schema_version') === null;
            foreach (schema_statements(db_driver()) as $sql) $pdo->exec($sql);
            if ($fresh) {
                // Base neuve : les tables viennent d'être créées à la dernière version, aucune migration à jouer
                $pdo->prepare('INSERT INTO settings (name, value) VALUES (?, ?)')->execute(['schema_version', (string)SCHEMA_VERSION]);
            }
            migrate($pdo);

            if (!empty($_POST['seed'])) {
                seed_lists($pdo, ['boat_types', 'rower_categories', 'issue_types', 'equipment_categories']);
            }

            $pdo->prepare('DELETE FROM settings WHERE name = ?')->execute(['admin_password_hash']);
            $pdo->prepare('INSERT INTO settings (name, value) VALUES (?, ?)')
                ->execute(['admin_password_hash', password_hash($pwd, PASSWORD_DEFAULT)]);
            $done = true;
        } catch (Throwable $e) {
            $error = t('install.failed') . ' ' . $e->getMessage();
        }
    }
}

page_head(t('install.title'));
?>
<body class="page-install">
<main class="narrow">
  <h1><?= h(t('install.title')) ?></h1>
  <?php if ($done): ?>
    <p class="notice ok"><?= h(t('install.done')) ?></p>
    <p><a class="btn btn-primary" href="admin.php"><?= h(t('nav.admin')) ?></a></p>
  <?php else: ?>
    <?php if ($error): ?><p class="notice err"><?= h($error) ?></p><?php endif; ?>
    <form method="post" class="form">
      <input type="hidden" name="csrf" value="<?= h(csrf_token()) ?>">
      <label><?= h(t('install.password')) ?>
        <input type="password" name="password" minlength="6" required autocomplete="new-password">
      </label>
      <label class="check"><input type="checkbox" name="seed" value="1" checked> <?= h(t('install.seed')) ?></label>
      <button class="btn btn-primary" type="submit"><?= h(t('install.submit')) ?></button>
    </form>
  <?php endif; ?>
</main>
</body>
</html>
