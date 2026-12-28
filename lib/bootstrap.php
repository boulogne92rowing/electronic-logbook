<?php
/**
 * Chargement commun : configuration, base de données, session, traductions.
 */
declare(strict_types=1);

$config = require __DIR__ . '/../config.php';
if (is_file(__DIR__ . '/../config.local.php')) {
    $config = array_replace($config, require __DIR__ . '/../config.local.php');
}
date_default_timezone_set($config['timezone'] ?? 'UTC');

if (session_status() !== PHP_SESSION_ACTIVE) {
    session_set_cookie_params(['httponly' => true, 'samesite' => 'Strict']);
    session_start();
}

function cfg(string $key, $default = null) {
    global $config;
    return $config[$key] ?? $default;
}

function db(): PDO {
    static $pdo = null;
    if ($pdo === null) {
        $pdo = new PDO(cfg('dsn'), cfg('db_user'), cfg('db_pass'), [
            PDO::ATTR_ERRMODE            => PDO::ERRMODE_EXCEPTION,
            PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
        ]);
        if ($pdo->getAttribute(PDO::ATTR_DRIVER_NAME) === 'sqlite') {
            $pdo->exec('PRAGMA foreign_keys = ON');
        }
    }
    return $pdo;
}

function db_driver(): string {
    return db()->getAttribute(PDO::ATTR_DRIVER_NAME);
}

function setting(string $key, ?string $default = null): ?string {
    try {
        $st = db()->prepare('SELECT value FROM settings WHERE name = ?');
        $st->execute([$key]);
        $v = $st->fetchColumn();
        return $v === false ? $default : (string)$v;
    } catch (PDOException $e) {
        return $default;
    }
}

function is_installed(): bool {
    return setting('admin_password_hash') !== null;
}

require_once __DIR__ . '/schema.php';

/** Ajoute les colonnes apparues depuis l'installation (appelé par chaque page). */
function ensure_schema(): void {
    if ((int)(setting('schema_version') ?? '1') < SCHEMA_VERSION) migrate(db());
}

/* ---------- Brevets ---------- */

function brevet_levels(): int {
    return max(1, (int)cfg('brevet_levels', 3));
}

function brevet_short(int $level): string {
    return $level > 0 ? t('brevet.level', ['n' => $level]) : t('brevet.none');
}

/** Choix proposés dans l'administration : 0 = aucun, puis 1…N */
function brevet_options(): array {
    $out = [];
    for ($i = 0; $i <= brevet_levels(); $i++) $out[] = ['id' => $i, 'label' => brevet_short($i)];
    return $out;
}

/* ---------- Langues ---------- */

function current_lang(): string {
    static $lang = null;
    if ($lang !== null) return $lang;
    $langs = cfg('languages', []);
    if (isset($_GET['lang']) && isset($langs[$_GET['lang']])) {
        $_SESSION['lang'] = $_GET['lang'];
        setcookie('lang', $_GET['lang'], ['expires' => time() + 31536000, 'path' => '/', 'samesite' => 'Lax']);
        return $lang = $_GET['lang'];
    }
    foreach ([$_SESSION['lang'] ?? null, $_COOKIE['lang'] ?? null] as $l) {
        if ($l && isset($langs[$l])) return $lang = $l;
    }
    return $lang = cfg('default_lang', 'fr');
}

function translations(): array {
    static $t = null;
    if ($t === null) {
        $read = function (string $code): array {
            $f = __DIR__ . '/../lang/' . basename($code) . '.json';
            return is_file($f) ? (json_decode((string)file_get_contents($f), true) ?: []) : [];
        };
        // Les clés absentes de la langue choisie retombent sur la langue par défaut.
        $t = array_replace($read(cfg('default_lang', 'fr')), $read(current_lang()));
    }
    return $t;
}

function t(string $key, array $vars = []): string {
    $s = translations()[$key] ?? $key;
    foreach ($vars as $k => $v) $s = str_replace('{' . $k . '}', (string)$v, $s);
    return $s;
}

function h($s): string {
    return htmlspecialchars((string)$s, ENT_QUOTES, 'UTF-8');
}

/* ---------- Sécurité ---------- */

function csrf_token(): string {
    if (empty($_SESSION['csrf'])) $_SESSION['csrf'] = bin2hex(random_bytes(16));
    return $_SESSION['csrf'];
}

function is_admin(): bool {
    return !empty($_SESSION['admin']);
}

/* ---------- Gabarit ---------- */

/**
 * Adresse d'un fichier CSS/JS suivie de sa date de modification (?v=…) :
 * après une mise à jour, le navigateur recharge le fichier au lieu de garder l'ancien en cache.
 */
function asset(string $path): string {
    $file = __DIR__ . '/../' . $path;
    return h($path . (is_file($file) ? '?v=' . filemtime($file) : ''));
}

function lang_switcher(): string {
    $langs = cfg('languages', []);
    if (count($langs) < 2) return '';
    $out = '<nav class="langs" aria-label="' . h(t('ui.language')) . '">';
    foreach ($langs as $code => $label) {
        $cur = $code === current_lang() ? ' aria-current="true"' : '';
        $out .= '<a href="?lang=' . h($code) . '"' . $cur . ' lang="' . h($code) . '" title="' . h($label) . '">'
              . h(strtoupper($code)) . '</a>';
    }
    return $out . '</nav>';
}

function page_head(string $title): void {
    ?><!doctype html>
<html lang="<?= h(current_lang()) ?>">
<head>
<meta charset="utf-8">
<meta name="viewport" content="width=device-width, initial-scale=1, viewport-fit=cover">
<title><?= h($title) ?></title>
<link rel="preconnect" href="https://fonts.googleapis.com">
<link rel="stylesheet" href="https://fonts.googleapis.com/css2?family=Barlow+Condensed:wght@500;600;700&family=Barlow:wght@400;500;600&display=swap">
<link rel="stylesheet" href="<?= asset('assets/style.css') ?>">
<script>
window.APP = <?= json_encode([
    'lang'   => current_lang(),
    'i18n'   => translations(),
    'csrf'   => csrf_token(),
    'ts'     => time(),
    'tz'     => (int)date('Z'),   // fuseau du serveur, en secondes à l'est d'UTC
], JSON_UNESCAPED_UNICODE | JSON_HEX_TAG | JSON_HEX_AMP) ?>;
</script>
<script src="<?= asset('assets/common.js') ?>" defer></script>
</head>
<?php
}
