<?php
/**
 * API JSON du registre.
 *   Public (borne tactile) : board, start_outing, end_outing, report_issue
 *   Administration         : login, logout, meta, list, get, save, delete, options, stats
 */
declare(strict_types=1);
require __DIR__ . '/lib/bootstrap.php';

class ApiError extends Exception {
    private array $extra;
    public function __construct(string $message, int $code = 400, array $extra = []) { parent::__construct($message, $code); $this->extra = $extra; }
    public function payload(): array { return ['error' => $this->getMessage()] + $this->extra; }
}
class ApiErrorFields extends ApiError {
    private array $fields;
    public function __construct(array $fields) { parent::__construct(t('error.form'), 422); $this->fields = $fields; }
    public function payload(): array { return ['error' => $this->getMessage(), 'fields' => $this->fields]; }
}

require __DIR__ . '/lib/entities.php';

header('Content-Type: application/json; charset=utf-8');
header('Cache-Control: no-store');

try {
    if (!is_installed()) throw new ApiError(t('error.not_installed'), 503);
    ensure_schema();

    $action = (string)($_GET['action'] ?? '');
    $isPost = $_SERVER['REQUEST_METHOD'] === 'POST';
    $body   = $isPost ? (json_decode((string)file_get_contents('php://input'), true) ?: []) : [];

    if ($isPost && !hash_equals(csrf_token(), (string)($_SERVER['HTTP_X_CSRF_TOKEN'] ?? ''))) {
        throw new ApiError(t('error.csrf'), 403);
    }

    $public = ['board' => false, 'start_outing' => true, 'end_outing' => true, 'report_issue' => true, 'login' => true, 'logout' => true];
    if (!array_key_exists($action, $public) && !is_admin()) throw new ApiError(t('error.forbidden'), 403);
    if (isset($public[$action]) && $public[$action] && !$isPost) throw new ApiError('POST required', 405);

    switch ($action) {
        case 'login':        $out = api_login($body); break;
        case 'logout':       $_SESSION['admin'] = false; $out = ['ok' => true]; break;
        case 'board':        $out = api_board(); break;
        case 'start_outing': $out = api_start_outing($body); break;
        case 'end_outing':   $out = api_end_outing($body); break;
        case 'report_issue': $out = api_report_issue($body); break;
        case 'meta':         $out = api_meta(); break;
        case 'import_preview':
        case 'import_commit': if (!$isPost) throw new ApiError('POST required', 405);
                             require_once __DIR__ . '/lib/import.php';
                             $file = (array)($body['file'] ?? []);
                             $out = $action === 'import_preview'
                                  ? import_preview($file, !empty($body['erase']))
                                  : import_commit($file, (array)($body['types'] ?? []), (array)($body['options'] ?? []));
                             break;
        case 'list_preview':
        case 'list_commit':  if (!$isPost) throw new ApiError('POST required', 405);
                             require_once __DIR__ . '/lib/lists.php';
                             $entity = (string)($_GET['entity'] ?? '');
                             $sheet  = isset($body['sheet']) ? (string)$body['sheet'] : null;
                             $out = $action === 'list_preview'
                                  ? list_preview($entity, (array)($body['file'] ?? []), $sheet)
                                  : list_commit($entity, (array)($body['file'] ?? []), $sheet, (string)($body['mode'] ?? ''),
                                                (string)($body['scope'] ?? 'all'), (array)($body['choices'] ?? []));
                             break;
        case 'stats':        require_once __DIR__ . '/lib/stats.php';
                             $out = api_stats((string)($_GET['from'] ?? ''), (string)($_GET['to'] ?? '')); break;
        case 'list':         $out = api_list((string)($_GET['entity'] ?? ''), (string)($_GET['q'] ?? '')); break;
        case 'get':          $out = api_get((string)($_GET['entity'] ?? ''), (int)($_GET['id'] ?? 0)); break;
        case 'options':      $out = api_options((string)($_GET['entity'] ?? ''), (string)($_GET['filter'] ?? '')); break;
        case 'save':         if (!$isPost) throw new ApiError('POST required', 405);
                             $out = api_save((string)($_GET['entity'] ?? ''), $body); break;
        case 'delete':       if (!$isPost) throw new ApiError('POST required', 405);
                             $out = api_delete((string)($_GET['entity'] ?? ''), (int)($body['id'] ?? 0)); break;
        case 'archive':      if (!$isPost) throw new ApiError('POST required', 405);
                             $out = api_archive((string)($_GET['entity'] ?? ''), (int)($body['id'] ?? 0)); break;
        default:             throw new ApiError(t('error.unknown_action'), 404);
    }
    echo json_encode($out, JSON_UNESCAPED_UNICODE);
} catch (ApiError $e) {
    http_response_code($e->getCode() ?: 400);
    echo json_encode($e->payload(), JSON_UNESCAPED_UNICODE);
} catch (PDOException $e) {
    http_response_code(409);
    // 23000 = violation de contrainte (doublon, élément encore utilisé…)
    $msg = $e->getCode() === '23000' || str_contains($e->getMessage(), 'constraint')
         ? t('error.constraint') : t('error.database');
    error_log($e->getMessage());
    echo json_encode(['error' => $msg], JSON_UNESCAPED_UNICODE);
} catch (Throwable $e) {
    http_response_code(500);
    error_log((string)$e);
    echo json_encode(['error' => t('error.server')], JSON_UNESCAPED_UNICODE);
}

/* =================== Outils =================== */

function now_time(): string { return date('H:i'); }

function valid_time(?string $v): bool { return $v !== null && (bool)preg_match('/^([01]\d|2[0-3]):[0-5]\d$/', $v); }
function valid_date(?string $v): bool {
    if ($v === null || !preg_match('/^\d{4}-\d{2}-\d{2}$/', $v)) return false;
    [$y, $m, $d] = array_map('intval', explode('-', $v));
    return checkdate($m, $d, $y);
}

function rower_name(array $r): string { return trim($r['first_name'] . ' ' . $r['last_name']); }

/**
 * Équipages des sorties données, rameurs du club et invités dans l'ordre des places :
 * [outing_id => [ {id, name, brevet, seat} | {guest: true, name, brevet, seat}, … ]]
 */
function crews(array $outingIds): array {
    if (!$outingIds) return [];
    $ids = array_values($outingIds);
    $in = implode(',', array_fill(0, count($ids), '?'));
    $out = [];
    $st = db()->prepare("SELECT orw.outing_id, orw.seat, orw.brevet, r.id, r.first_name, r.last_name
                         FROM outing_rowers orw JOIN rowers r ON r.id = orw.rower_id WHERE orw.outing_id IN ($in)");
    $st->execute($ids);
    foreach ($st as $r) {
        $out[$r['outing_id']][] = ['id' => (int)$r['id'], 'name' => rower_name($r),
                                   'brevet' => $r['brevet'] === null ? null : (int)$r['brevet'], 'seat' => (int)$r['seat']];
    }
    $st = db()->prepare("SELECT outing_id, name, brevet, seat FROM outing_guests WHERE outing_id IN ($in)");
    $st->execute($ids);
    foreach ($st as $g) {
        $out[$g['outing_id']][] = ['guest' => true, 'name' => $g['name'], 'brevet' => (int)$g['brevet'], 'seat' => (int)$g['seat']];
    }
    foreach ($out as &$crew) usort($crew, fn($a, $b) => $a['seat'] <=> $b['seat']);
    unset($crew);
    return $out;
}

/** Réservation en cours : un texte, et pas de date de fin dépassée. */
function reservation_active(array $boat): bool {
    return trim((string)($boat['reserved_note'] ?? '')) !== ''
        && (empty($boat['reserved_until']) || $boat['reserved_until'] >= date('Y-m-d'));
}

/** Nom affiché d'un membre d'équipage (invité signalé). */
function crew_label(array $m): string {
    return !empty($m['guest']) ? t('guest.label', ['name' => $m['name']]) : $m['name'];
}

/**
 * Lit l'équipage envoyé par la borne ou l'administration.
 * Format : crew = [{rower_id: 12} | {guest: {name: "…", brevet: 1}}, …] dans l'ordre des places.
 * Renvoie [[rower_id, …], [[name, brevet, seat], …], [rower_id => seat]].
 */
function parse_crew(array $crew): array {
    $rowers = []; $guests = []; $seats = [];
    $seat = 0;
    foreach ($crew as $m) {
        if (!is_array($m)) continue;
        if (isset($m['rower_id'])) {
            $rid = (int)$m['rower_id'];
            if ($rid <= 0 || isset($seats[$rid])) continue;
            $seats[$rid] = ++$seat;
            $rowers[] = $rid;
        } elseif (isset($m['guest']) && is_array($m['guest'])) {
            $name = trim(preg_replace('/\s+/u', ' ', (string)($m['guest']['name'] ?? '')));
            if ($name === '') throw new ApiError(t('error.guest_name'));
            $brevet = (int)($m['guest']['brevet'] ?? 0);
            if ($brevet < 0 || $brevet > brevet_levels()) throw new ApiError(t('error.choice'));
            $guests[] = [mb_substr($name, 0, 120), $brevet, ++$seat];
        }
    }
    return [$rowers, $guests, $seats];
}

/** Enregistre l'équipage d'une sortie, en conservant le brevet mémorisé des rameurs déjà inscrits. */
function save_crew(PDO $pdo, int $outingId, array $rowers, array $guests, array $seats): void {
    $st = $pdo->prepare('SELECT rower_id, brevet FROM outing_rowers WHERE outing_id = ?');
    $st->execute([$outingId]);
    $kept = [];
    foreach ($st as $r) $kept[(int)$r['rower_id']] = $r['brevet'];

    $current = [];
    if ($rowers) {
        $in = implode(',', array_fill(0, count($rowers), '?'));
        $st = $pdo->prepare("SELECT id, brevet FROM rowers WHERE id IN ($in)");
        $st->execute($rowers);
        foreach ($st as $r) $current[(int)$r['id']] = (int)$r['brevet'];
    }

    $pdo->prepare('DELETE FROM outing_rowers WHERE outing_id = ?')->execute([$outingId]);
    $pdo->prepare('DELETE FROM outing_guests WHERE outing_id = ?')->execute([$outingId]);
    $ins = $pdo->prepare('INSERT INTO outing_rowers (outing_id, rower_id, seat, brevet) VALUES (?, ?, ?, ?)');
    foreach ($rowers as $rid) {
        if (!array_key_exists($rid, $current)) throw new ApiError(t('error.rower_unknown'));
        $ins->execute([$outingId, $rid, $seats[$rid], array_key_exists($rid, $kept) && $kept[$rid] !== null ? (int)$kept[$rid] : $current[$rid]]);
    }
    $ins = $pdo->prepare('INSERT INTO outing_guests (outing_id, name, brevet, seat) VALUES (?, ?, ?, ?)');
    foreach ($guests as [$name, $brevet, $seat]) $ins->execute([$outingId, $name, $brevet, $seat]);
}

/** Types de problèmes applicables à 'boat' ou 'equipment'. */
function issue_types_for(string $scope): array {
    $st = db()->prepare("SELECT id, label FROM issue_types WHERE scope IN (?, 'all') ORDER BY sort_order, label");
    $st->execute([$scope]);
    return array_map(fn($r) => ['id' => (int)$r['id'], 'label' => $r['label']], $st->fetchAll());
}

/**
 * Enregistre un problème sur un bateau ou un objet du matériel.
 * Le type (liste) et les précisions (texte libre : place, côté…) sont obligatoires.
 */
function create_issue(PDO $pdo, string $target, int $id, $typeId, string $description, bool $markUnavailable): void {
    $description = trim($description);
    $typeId = (int)$typeId;
    $valid = array_column(issue_types_for($target), 'label', 'id');
    if (!isset($valid[$typeId])) throw new ApiError(t('error.issue_type'));
    if ($description === '') throw new ApiError(t('error.issue_desc'));
    [$table, $col, $parent] = $target === 'boat' ? ['boat_issues', 'boat_id', 'boats'] : ['equipment_issues', 'equipment_id', 'equipment'];
    $pdo->prepare("INSERT INTO $table ($col, issue_type_id, description, issue_date) VALUES (?, ?, ?, ?)")
        ->execute([$id, $typeId, mb_substr($description, 0, 255), date('Y-m-d')]);
    if ($markUnavailable) {
        $pdo->prepare("UPDATE $parent SET unavailable = 1, unavailable_reason = ? WHERE id = ?")
            ->execute([mb_substr($valid[$typeId] . ' : ' . $description, 0, 255), $id]);
    }
}

/* =================== Authentification =================== */

function api_login(array $b): array {
    $hash = setting('admin_password_hash');
    usleep(300000); // ralentit les essais en série
    if (!$hash || !password_verify((string)($b['password'] ?? ''), $hash)) throw new ApiError(t('admin.bad_password'), 401);
    session_regenerate_id(true);
    $_SESSION['admin'] = true;
    return ['ok' => true];
}

/* =================== Borne tactile =================== */

function api_board(): array {
    $pdo = db();

    $ongoing = $pdo->query("SELECT o.id, o.outing_date, o.start_time, o.observations, o.boat_id,
                                   b.name AS boat_name, bt.code AS boat_type
                            FROM outings o JOIN boats b ON b.id = o.boat_id JOIN boat_types bt ON bt.id = b.boat_type_id
                            WHERE o.end_time IS NULL ORDER BY o.outing_date, o.start_time")->fetchAll();

    $st = $pdo->prepare("SELECT o.id, o.start_time, o.end_time, o.observations, b.name AS boat_name, bt.code AS boat_type
                         FROM outings o JOIN boats b ON b.id = o.boat_id JOIN boat_types bt ON bt.id = b.boat_type_id
                         WHERE o.end_time IS NOT NULL AND o.outing_date = ? ORDER BY o.end_time DESC");
    $st->execute([date('Y-m-d')]);
    $today = $st->fetchAll();

    $c = crews(array_merge(array_column($ongoing, 'id'), array_column($today, 'id')));
    $onWaterBoats = [];
    $onWaterRowers = [];
    foreach ($ongoing as &$o) {
        $o['id'] = (int)$o['id'];
        $o['boat_id'] = (int)$o['boat_id'];
        $o['crew'] = $c[$o['id']] ?? [];
        $onWaterBoats[$o['boat_id']] = (int)$o['id'];
        foreach ($o['crew'] as $m) if (empty($m['guest'])) $onWaterRowers[$m['id']] = true;
    }
    unset($o);
    foreach ($today as &$o) { $o['id'] = (int)$o['id']; $o['crew'] = $c[$o['id']] ?? []; }
    unset($o);

    $st = $pdo->prepare("SELECT b.id, b.name, b.unavailable, b.unavailable_reason, b.boat_type_id, b.reserved_note, b.reserved_until,
                                 bt.code AS type, bt.seats, bt.coxed, bt.min_brevet, bt.sort_order,
                                 (SELECT COUNT(*) FROM boat_issues i WHERE i.boat_id = b.id AND i.fixed_date IS NULL) AS open_issues
                          FROM boats b JOIN boat_types bt ON bt.id = b.boat_type_id
                          WHERE b.archived = 0 ORDER BY bt.sort_order, bt.code, b.name");
    $st->execute();
    $boats = $st->fetchAll();
    foreach ($boats as &$b) {
        $b['on_water'] = $onWaterBoats[$b['id']] ?? null;
        // Réservation en cours seulement (une réservation échue n'est plus affichée)
        if (!reservation_active($b)) { $b['reserved_note'] = null; $b['reserved_until'] = null; }
        foreach (['id', 'unavailable', 'seats', 'coxed', 'min_brevet', 'open_issues', 'boat_type_id'] as $k) $b[$k] = (int)$b[$k];
    }
    unset($b);

    $rowers = $pdo->query("SELECT r.id, r.first_name, r.last_name, r.brevet, c.label AS category
                           FROM rowers r LEFT JOIN rower_categories c ON c.id = r.category_id
                           WHERE r.archived = 0 ORDER BY r.last_name, r.first_name")->fetchAll();
    foreach ($rowers as &$r) {
        $r['id'] = (int)$r['id'];
        $r['brevet'] = (int)$r['brevet'];
        $r['on_water'] = isset($onWaterRowers[$r['id']]);
    }
    unset($r);

    $equipment = $pdo->query("SELECT id, name, category_id, unavailable FROM equipment WHERE archived = 0 ORDER BY name")->fetchAll();
    foreach ($equipment as &$e) foreach (['id', 'category_id', 'unavailable'] as $k) $e[$k] = (int)$e[$k];
    unset($e);
    $categories = $pdo->query('SELECT id, label FROM equipment_categories ORDER BY sort_order, label')->fetchAll();
    foreach ($categories as &$c) $c['id'] = (int)$c['id'];
    unset($c);

    return ['now' => now_time(), 'ts' => time(), 'tz' => (int)date('Z'), 'date' => date('Y-m-d'), 'boats' => $boats, 'rowers' => $rowers,
            'brevet_levels' => brevet_levels(), 'equipment' => $equipment, 'equipment_categories' => $categories,
            'issue_types' => ['boat' => issue_types_for('boat'), 'equipment' => issue_types_for('equipment')],
            'ongoing' => $ongoing, 'today' => $today];
}

function api_start_outing(array $b): array {
    $pdo    = db();
    $boatId = (int)($b['boat_id'] ?? 0);
    // Ancien format (rower_ids) encore accepté
    $crewIn = isset($b['crew']) ? (array)$b['crew'] : array_map(fn($id) => ['rower_id' => $id], (array)($b['rower_ids'] ?? []));
    [$rowerIds, $guests, $seats] = parse_crew($crewIn);
    $start  = (string)($b['start_time'] ?? '') ?: now_time();
    if (!valid_time($start)) throw new ApiError(t('error.time'));
    if ($start > now_time()) throw new ApiError(t('error.start_future', ['now' => now_time()]));

    $pdo->beginTransaction();
    try {
        $st = $pdo->prepare('SELECT b.*, bt.seats, bt.coxed, bt.min_brevet FROM boats b JOIN boat_types bt ON bt.id = b.boat_type_id WHERE b.id = ? AND b.archived = 0');
        $st->execute([$boatId]);
        $boat = $st->fetch();
        if (!$boat) throw new ApiError(t('error.boat_unknown'));
        if ((int)$boat['unavailable']) throw new ApiError(t('error.boat_unavailable', ['reason' => $boat['unavailable_reason'] ?: '—']));

        $st = $pdo->prepare('SELECT COUNT(*) FROM outings WHERE boat_id = ? AND end_time IS NULL');
        $st->execute([$boatId]);
        if ($st->fetchColumn()) throw new ApiError(t('error.boat_on_water'));

        $max = (int)$boat['seats'] + (int)$boat['coxed'];
        $count = count($rowerIds) + count($guests);
        if (!$count) throw new ApiError(t('error.no_rower'));
        if ($count > $max) throw new ApiError(t('error.too_many', ['max' => $max]));
        $min = (int)$boat['min_brevet'];

        $below = [];
        if ($rowerIds) {
            $in = implode(',', array_fill(0, count($rowerIds), '?'));
            $st = $pdo->prepare("SELECT COUNT(*) FROM rowers WHERE archived = 0 AND id IN ($in)");
            $st->execute($rowerIds);
            if ((int)$st->fetchColumn() !== count($rowerIds)) throw new ApiError(t('error.rower_unknown'));

            $st = $pdo->prepare("SELECT r.first_name, r.last_name FROM outing_rowers orw
                                 JOIN outings o ON o.id = orw.outing_id JOIN rowers r ON r.id = orw.rower_id
                                 WHERE o.end_time IS NULL AND orw.rower_id IN ($in)");
            $st->execute($rowerIds);
            if ($busy = $st->fetch()) throw new ApiError(t('error.rower_on_water', ['name' => rower_name($busy)]));

            $st = $pdo->prepare("SELECT first_name, last_name, brevet FROM rowers WHERE brevet < ? AND id IN ($in) ORDER BY last_name");
            $st->execute([$min, ...$rowerIds]);
            foreach ($st as $r) $below[] = [rower_name($r), (int)$r['brevet']];
        }
        foreach ($guests as [$name, $brevet]) if ($brevet < $min) $below[] = [t('guest.label', ['name' => $name]), $brevet];

        // Brevet insuffisant : on n'empêche pas le départ, on le note dans les observations.
        $notes = array_map(fn($x) => t('brevet.below_note', ['name' => $x[0], 'level' => brevet_short($x[1]), 'min' => $min]), $below);
        // Bateau réservé : le départ reste possible, la réservation est rappelée dans les observations
        $reserved = reservation_active($boat);
        if ($reserved) array_unshift($notes, t('reserved.outing_note', ['note' => trim($boat['reserved_note'])]));
        $obs = trim(implode("\n", array_filter([trim((string)($b['observations'] ?? '')), ...$notes])));
        $pdo->prepare('INSERT INTO outings (outing_date, start_time, boat_id, min_brevet, observations) VALUES (?, ?, ?, ?, ?)')
            ->execute([date('Y-m-d'), $start, $boatId, $min, $obs ?: null]);
        $id = (int)$pdo->lastInsertId();
        save_crew($pdo, $id, $rowerIds, $guests, $seats);
        $pdo->commit();
    } catch (Throwable $e) {
        $pdo->rollBack();
        throw $e;
    }
    return ['ok' => true, 'id' => $id, 'brevet_warnings' => count($below), 'reserved' => $reserved];
}

function api_end_outing(array $b): array {
    $pdo = db();
    $id  = (int)($b['outing_id'] ?? 0);
    $end = (string)($b['end_time'] ?? '') ?: now_time();
    if (!valid_time($end)) throw new ApiError(t('error.time'));

    $st = $pdo->prepare('SELECT * FROM outings WHERE id = ? AND end_time IS NULL');
    $st->execute([$id]);
    $o = $st->fetch();
    if (!$o) throw new ApiError(t('error.outing_unknown'));
    if ($o['outing_date'] === date('Y-m-d') && $end < $o['start_time']) throw new ApiError(t('error.end_before_start'));

    $pdo->beginTransaction();
    try {
        $obs = trim(implode("\n", array_filter([(string)$o['observations'], trim((string)($b['observations'] ?? ''))])));
        $pdo->prepare('UPDATE outings SET end_time = ?, observations = ? WHERE id = ?')->execute([$end, $obs ?: null, $id]);

        // Signalement d'un problème au retour : dès qu'un des deux champs est rempli
        $issue = trim((string)($b['issue'] ?? ''));
        if ($issue !== '' || !empty($b['issue_type_id'])) {
            create_issue($pdo, 'boat', (int)$o['boat_id'], $b['issue_type_id'] ?? 0, $issue, !empty($b['mark_unavailable']));
        }
        $pdo->commit();
    } catch (Throwable $e) {
        $pdo->rollBack();
        throw $e;
    }
    return ['ok' => true];
}

/**
 * Matériel désigné depuis la borne par son type et une identification libre (« PM5 numéro 32 »).
 * Réutilise l'objet déjà connu sous ce nom dans ce type (sans tenir compte des majuscules ni des espaces),
 * sinon l'ajoute à la liste du matériel.
 */
function find_or_create_equipment(PDO $pdo, int $categoryId, string $label): int {
    $st = $pdo->prepare('SELECT COUNT(*) FROM equipment_categories WHERE id = ?');
    $st->execute([$categoryId]);
    if (!$st->fetchColumn()) throw new ApiError(t('error.equipment_category'));
    $label = mb_substr(trim(preg_replace('/\s+/u', ' ', $label)), 0, 120);
    if ($label === '') throw new ApiError(t('error.equipment_label'));

    $norm = fn(string $s) => mb_strtolower(preg_replace('/\s+/u', '', $s));
    $st = $pdo->prepare('SELECT id, name, archived FROM equipment WHERE category_id = ? ORDER BY archived, id');
    $st->execute([$categoryId]);
    foreach ($st as $e) {
        if ($norm($e['name']) === $norm($label)) {
            if ((int)$e['archived']) $pdo->prepare('UPDATE equipment SET archived = 0 WHERE id = ?')->execute([$e['id']]);
            return (int)$e['id'];
        }
    }
    $pdo->prepare('INSERT INTO equipment (name, category_id) VALUES (?, ?)')->execute([$label, $categoryId]);
    return (int)$pdo->lastInsertId();
}

/** Signalement depuis la borne d'un problème sur un bateau ou du matériel, hors sortie. */
function api_report_issue(array $b): array {
    $target = (string)($b['target'] ?? '');
    if (!in_array($target, ['boat', 'equipment'], true)) throw new ApiError(t('error.choice'));
    $pdo = db();
    if ($target === 'boat') {
        $id = (int)($b['id'] ?? 0);
        $st = $pdo->prepare('SELECT COUNT(*) FROM boats WHERE id = ? AND archived = 0');
        $st->execute([$id]);
        if (!$st->fetchColumn()) throw new ApiError(t('error.boat_unknown'));
    }
    $pdo->beginTransaction();
    try {
        if ($target === 'equipment') $id = find_or_create_equipment($pdo, (int)($b['category_id'] ?? 0), (string)($b['equipment'] ?? ''));
        create_issue($pdo, $target, $id, $b['issue_type_id'] ?? 0, (string)($b['description'] ?? ''), !empty($b['mark_unavailable']));
        $pdo->commit();
    } catch (Throwable $e) {
        $pdo->rollBack();
        throw $e;
    }
    return ['ok' => true];
}

/* =================== Administration =================== */

function api_meta(): array {
    $out = [];
    foreach (entities() as $name => $e) {
        $out[$name] = ['list' => $e['list'], 'fields' => $e['fields']];
    }
    return ['entities' => $out];
}

/** Libellés des lignes d'une table référencée : [id => libellé] */
function option_map(string $entity, string $filter = ''): array {
    $e = entity($entity);
    $cols = $e['option_label'] ?? ['id'];
    $where = '';
    $params = [];
    if ($entity === 'issue_types' && in_array($filter, ['boat', 'equipment'], true)) {
        $where = " WHERE scope IN (?, 'all')";
        $params = [$filter];
    }
    if (isset($e['option_query'])) {
        $st = db()->query($e['option_query']);          // requête fixe, sans paramètre
    } else {
        $st = db()->prepare('SELECT id, ' . implode(', ', $cols) . ' FROM ' . $e['table'] . $where . ' ORDER BY ' . $e['order']);
        $st->execute($params);
    }
    $rows = $st->fetchAll();
    $map = [];
    foreach ($rows as $r) {
        $map[(int)$r['id']] = trim(implode($e['option_sep'] ?? ' ', array_map(fn($c) => (string)$r[$c], $cols)));
    }
    return $map;
}

function api_options(string $entity, string $filter = ''): array {
    $out = [];
    foreach (option_map($entity, $filter) as $id => $label) $out[] = ['id' => $id, 'label' => $label];
    return ['options' => $out];
}

function api_list(string $entity, string $q): array {
    $e = entity($entity);
    $sql = 'SELECT ' . $e['table'] . '.*' . (isset($e['extra_select']) ? ', ' . $e['extra_select'] : '') . ' FROM ' . $e['table'];
    $params = [];
    if ($q !== '' && !empty($e['search'])) {
        $sql .= ' WHERE (' . implode(' OR ', array_map(fn($c) => "$c LIKE ?", $e['search'])) . ')';
        $params = array_fill(0, count($e['search']), '%' . $q . '%');
    }
    $sql .= ' ORDER BY ' . $e['order'] . ' LIMIT 1000';
    $st = db()->prepare($sql);
    $st->execute($params);
    $rows = $st->fetchAll();

    // Libellés des clés étrangères pour l'affichage
    foreach ($e['fields'] as $f => $def) {
        if ($def['type'] === 'ref') {
            $map = option_map($def['ref']);
            foreach ($rows as &$r) $r[$f . '__label'] = $map[(int)$r[$f]] ?? '';
            unset($r);
        }
    }
    if ($entity === 'outings') {
        $c = crews(array_column($rows, 'id'));
        foreach ($rows as &$r) {
            $crew = $c[$r['id']] ?? [];
            $r['rowers__label'] = implode(', ', array_column(array_filter($crew, fn($m) => empty($m['guest'])), 'name'));
            $r['guests__label'] = implode(', ', array_column(array_filter($crew, fn($m) => !empty($m['guest'])), 'name'));
        }
        unset($r);
    }
    return ['rows' => $rows];
}

function api_get(string $entity, int $id): array {
    $e = entity($entity);
    $st = db()->prepare('SELECT * FROM ' . $e['table'] . ' WHERE id = ?');
    $st->execute([$id]);
    $row = $st->fetch();
    if (!$row) throw new ApiError(t('error.not_found'), 404);
    if ($entity === 'outings') {
        $crew = crews([$id])[$id] ?? [];
        $row['rowers'] = array_column(array_filter($crew, fn($m) => empty($m['guest'])), 'id');
        $row['guests'] = array_values(array_map(fn($m) => ['name' => $m['name'], 'brevet' => $m['brevet']],
                                                array_filter($crew, fn($m) => !empty($m['guest']))));
    }
    return ['row' => $row];
}

function api_save(string $entity, array $data): array {
    $e = entity($entity);
    $id = (int)($data['id'] ?? 0);
    $values = [];
    $errors = [];

    foreach ($e['fields'] as $f => $def) {
        if (!empty($def['virtual'])) continue;
        $v = $data[$f] ?? null;
        if (is_string($v)) $v = trim($v);
        if ($v === '') $v = null;

        switch ($def['type']) {
            case 'bool': $v = $v ? 1 : 0; break;
            case 'int':
            case 'ref':
                if ($v !== null) {
                    if (filter_var($v, FILTER_VALIDATE_INT) === false) { $errors[$f] = t('error.int'); break; }
                    $v = (int)$v;
                    if (isset($def['min']) && $v < $def['min']) $errors[$f] = t('error.min', ['min' => $def['min']]);
                }
                break;
            case 'enum':
                $allowed = array_map('strval', array_column($def['options'], 'id'));
                if ($v === null) $v = $def['default'] ?? null;
                elseif (!in_array((string)$v, $allowed, true)) $errors[$f] = t('error.choice');
                else $v = is_numeric($v) ? (int)$v : $v;
                break;
            case 'date': if ($v !== null && !valid_date($v)) $errors[$f] = t('error.date'); break;
            case 'time': if ($v !== null && !valid_time($v)) $errors[$f] = t('error.time'); break;
            default:     if ($v !== null) $v = mb_substr((string)$v, 0, $def['type'] === 'textarea' ? 10000 : 255);
        }
        if (!empty($def['required']) && $v === null && $def['type'] !== 'bool') $errors[$f] = t('error.required');
        $values[$f] = $v;
    }

    // Une sortie ne peut pas commencer dans le futur
    if ($entity === 'outings' && empty($errors['outing_date']) && $values['outing_date'] !== null) {
        if ($values['outing_date'] > date('Y-m-d')) {
            $errors['outing_date'] = t('error.date_future');
        } elseif ($values['outing_date'] === date('Y-m-d') && empty($errors['start_time'])
                  && $values['start_time'] !== null && $values['start_time'] > now_time()) {
            $errors['start_time'] = t('error.start_future', ['now' => now_time()]);
        }
    }
    if ($entity === 'outings' && empty($errors['end_time']) && $values['end_time'] !== null && $values['start_time'] !== null
        && $values['end_time'] < $values['start_time']) {
        $errors['end_time'] = t('error.end_before_start');
    }
    if ($entity === 'boats' && $values['reserved_until'] !== null && $values['reserved_note'] === null && empty($errors['reserved_until'])) {
        $errors['reserved_note'] = t('reserved.error_note');
    }

    // Type de problème cohérent avec la cible (bateau / matériel)
    foreach ($e['fields'] as $f => $def) {
        if (!empty($def['ref_filter']) && $values[$f] !== null && empty($errors[$f])
            && !isset(option_map($def['ref'], $def['ref_filter'])[$values[$f]])) {
            $errors[$f] = t('error.choice');
        }
    }
    $crew = null;
    if ($entity === 'outings') {
        $list = array_map(fn($rid) => ['rower_id' => $rid], (array)($data['rowers'] ?? []));
        foreach ((array)($data['guests'] ?? []) as $g) {
            if (is_array($g) && trim((string)($g['name'] ?? '')) !== '') $list[] = ['guest' => $g];
        }
        $crew = parse_crew($list);
    }
    if ($errors) throw new ApiErrorFields($errors);

    $pdo = db();
    $pdo->beginTransaction();
    try {
        $oldBoat = null;
        if ($entity === 'outings' && $id) {
            $st = $pdo->prepare('SELECT boat_id FROM outings WHERE id = ?');
            $st->execute([$id]);
            $oldBoat = $st->fetchColumn();
        }
        $cols = array_keys($values);
        if ($id) {
            $sql = 'UPDATE ' . $e['table'] . ' SET ' . implode(', ', array_map(fn($c) => "$c = ?", $cols)) . ' WHERE id = ?';
            $pdo->prepare($sql)->execute([...array_values($values), $id]);
        } else {
            $sql = 'INSERT INTO ' . $e['table'] . ' (' . implode(', ', $cols) . ') VALUES (' . implode(', ', array_fill(0, count($cols), '?')) . ')';
            $pdo->prepare($sql)->execute(array_values($values));
            $id = (int)$pdo->lastInsertId();
        }
        if ($entity === 'outings') {
            save_crew($pdo, $id, ...$crew);
            // Brevet exigé : mémorisé à la création, recalculé seulement si le bateau change
            if ($oldBoat === null || $oldBoat === false || (int)$oldBoat !== (int)$values['boat_id']) {
                $pdo->prepare('UPDATE outings SET min_brevet = (SELECT bt.min_brevet FROM boats b JOIN boat_types bt ON bt.id = b.boat_type_id
                               WHERE b.id = outings.boat_id) WHERE id = ?')->execute([$id]);
            }
        }
        $pdo->commit();
    } catch (Throwable $ex) {
        $pdo->rollBack();
        throw $ex;
    }
    return ['ok' => true, 'id' => $id];
}

/**
 * Éléments encore utilisés ailleurs : [entité => [[requête de comptage, clé du message, archivable], …]]
 * Un bateau ou un rameur qui a des sorties ne peut pas être supprimé sans effacer l'historique :
 * on propose de l'archiver (il disparaît de la borne, l'historique reste).
 */
function delete_blockers(): array {
    return [
        'boats'                => [['SELECT COUNT(*) FROM outings WHERE boat_id = ?', 'delete.boat_has_outings', true]],
        'rowers'               => [['SELECT COUNT(*) FROM outing_rowers WHERE rower_id = ?', 'delete.rower_has_outings', true]],
        'boat_types'           => [['SELECT COUNT(*) FROM boats WHERE boat_type_id = ?', 'delete.type_has_boats', false]],
        'equipment_categories' => [['SELECT COUNT(*) FROM equipment WHERE category_id = ?', 'delete.category_has_equipment', false]],
    ];
}

function api_delete(string $entity, int $id): array {
    $e = entity($entity);
    foreach (delete_blockers()[$entity] ?? [] as [$sql, $messageKey, $archivable]) {
        $st = db()->prepare($sql);
        $st->execute([$id]);
        $n = (int)$st->fetchColumn();
        if ($n > 0) {
            $archived = $archivable && (int)db()->query('SELECT archived FROM ' . $e['table'] . ' WHERE id = ' . $id)->fetchColumn();
            throw new ApiError(t($messageKey, ['n' => $n]) . ($archivable ? ' ' . t($archived ? 'delete.already_archived' : 'delete.archive_instead') : ''),
                               409, ['can_archive' => $archivable && !$archived]);
        }
    }
    db()->prepare('DELETE FROM ' . $e['table'] . ' WHERE id = ?')->execute([$id]);
    return ['ok' => true];
}

/** Archive un bateau ou un rameur (proposé quand la suppression est impossible). */
function api_archive(string $entity, int $id): array {
    if (!in_array($entity, ['boats', 'rowers'], true)) throw new ApiError(t('error.unknown_entity'), 404);
    $e = entity($entity);
    $st = db()->prepare('UPDATE ' . $e['table'] . ' SET archived = 1 WHERE id = ?');
    $st->execute([$id]);
    if (!$st->rowCount()) throw new ApiError(t('error.not_found'), 404);
    return ['ok' => true];
}
