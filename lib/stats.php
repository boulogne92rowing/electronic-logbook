<?php
/**
 * Statistiques sur une période [from, to] (dates incluses).
 * Calculées en PHP pour rester identiques sous SQLite et MySQL.
 */
declare(strict_types=1);

const STATS_MAX_DAYS = 3660; // ~10 ans

/** Saison météorologique : printemps mars-mai, été juin-août, automne sept.-nov., hiver déc.-févr. */
function season_of(DateTimeImmutable $d): string {
    $m = (int)$d->format('n');
    return match (true) {
        $m >= 3 && $m <= 5  => 'spring',
        $m >= 6 && $m <= 8  => 'summer',
        $m >= 9 && $m <= 11 => 'autumn',
        default             => 'winter',
    };
}

function minutes_of(string $hm): int {
    [$h, $m] = array_map('intval', explode(':', $hm));
    return $h * 60 + $m;
}

function median(array $values): ?float {
    if (!$values) return null;
    sort($values);
    $n = count($values);
    $mid = intdiv($n, 2);
    return $n % 2 ? (float)$values[$mid] : ($values[$mid - 1] + $values[$mid]) / 2;
}

/**
 * Regroupement des dates selon la longueur de la période :
 * jour jusqu'à 62 jours, semaine (lundi) jusqu'à 1 an, mois au-delà.
 */
function bucket_unit(int $days): string {
    return $days <= 62 ? 'day' : ($days <= 366 ? 'week' : 'month');
}

function bucket_key(DateTimeImmutable $d, string $unit): string {
    return match ($unit) {
        'day'   => $d->format('Y-m-d'),
        'week'  => $d->modify('monday this week')->format('Y-m-d'),
        'month' => $d->format('Y-m-01'),
    };
}

/** Toutes les tranches de la période, vides comprises, pour un axe continu. */
function empty_buckets(DateTimeImmutable $from, DateTimeImmutable $to, string $unit): array {
    $out = [];
    $cur = new DateTimeImmutable(bucket_key($from, $unit));
    $step = ['day' => '+1 day', 'week' => '+1 week', 'month' => '+1 month'][$unit];
    while ($cur <= $to) {
        $out[$cur->format('Y-m-d')] = 0;
        $cur = $cur->modify($step);
    }
    return $out;
}

function api_stats(string $fromStr, string $toStr): array {
    if (!valid_date($fromStr) || !valid_date($toStr)) throw new ApiError(t('error.date'));
    if ($fromStr > $toStr) throw new ApiError(t('stats.error_order'));
    $from = new DateTimeImmutable($fromStr);
    $to   = new DateTimeImmutable($toStr);
    $days = (int)$from->diff($to)->days + 1;
    if ($days > STATS_MAX_DAYS) throw new ApiError(t('stats.error_range'));

    $pdo  = db();
    $unit = bucket_unit($days);

    /* ---------- Sorties ---------- */
    $st = $pdo->prepare('SELECT o.id, o.outing_date, o.start_time, o.end_time, o.boat_id
                         FROM outings o WHERE o.outing_date BETWEEN ? AND ?');
    $st->execute([$fromStr, $toStr]);
    $outings = $st->fetchAll();

    $byPeriod = empty_buckets($from, $to, $unit);
    $seasons  = [];
    foreach (['spring', 'summer', 'autumn', 'winter'] as $s) $seasons[$s] = array_fill(1, 7, 0);
    $perBoat  = [];
    $minutesTotal = 0;
    $crewTotal = 0;

    $crewCount = [];
    if ($outings) {
        // Places occupées : rameurs du club et invités
        foreach (['outing_rowers', 'outing_guests'] as $table) {
            $st = $pdo->prepare("SELECT x.outing_id, COUNT(*) AS n FROM $table x
                                 JOIN outings o ON o.id = x.outing_id
                                 WHERE o.outing_date BETWEEN ? AND ? GROUP BY x.outing_id");
            $st->execute([$fromStr, $toStr]);
            foreach ($st as $r) $crewCount[(int)$r['outing_id']] = ($crewCount[(int)$r['outing_id']] ?? 0) + (int)$r['n'];
        }
    }

    foreach ($outings as $o) {
        $d = new DateTimeImmutable($o['outing_date']);
        $byPeriod[bucket_key($d, $unit)] = ($byPeriod[bucket_key($d, $unit)] ?? 0) + 1;
        $seasons[season_of($d)][(int)$d->format('N')]++;

        $bid = (int)$o['boat_id'];
        $perBoat[$bid] ??= ['uses' => 0, 'minutes' => 0];
        $perBoat[$bid]['uses']++;
        if ($o['end_time'] !== null && $o['end_time'] >= $o['start_time']) {
            $min = minutes_of($o['end_time']) - minutes_of($o['start_time']);
            $perBoat[$bid]['minutes'] += $min;
            $minutesTotal += $min;
        }
        $crewTotal += $crewCount[(int)$o['id']] ?? 0;
    }

    /* ---------- Bateaux les plus / les moins utilisés ---------- */
    // Tous les bateaux non archivés figurent au classement, même sans sortie,
    // ainsi que les bateaux archivés qui ont servi sur la période.
    $boats = $pdo->query('SELECT b.id, b.name, b.unavailable, b.archived, bt.code AS type
                          FROM boats b JOIN boat_types bt ON bt.id = b.boat_type_id')->fetchAll();
    $ranking = [];
    foreach ($boats as $b) {
        $id = (int)$b['id'];
        if ((int)$b['archived'] && !isset($perBoat[$id])) continue;
        $ranking[] = [
            'id' => $id, 'name' => $b['name'], 'type' => $b['type'],
            'unavailable' => (int)$b['unavailable'], 'archived' => (int)$b['archived'],
            'uses' => $perBoat[$id]['uses'] ?? 0, 'minutes' => $perBoat[$id]['minutes'] ?? 0,
        ];
    }
    $cmp = fn($a, $b) => [$b['uses'], $b['minutes'], $a['name']] <=> [$a['uses'], $a['minutes'], $b['name']];
    usort($ranking, $cmp);
    // 10 premiers / 10 derniers ; une petite flotte est coupée en deux pour ne lister aucun bateau deux fois
    $n = count($ranking);
    $k = min(10, (int)ceil($n / 2));
    $top   = array_slice($ranking, 0, $k);
    $least = array_reverse(array_slice($ranking, max($k, $n - 10)));

    /* ---------- Problèmes ---------- */
    $st = $pdo->prepare('SELECT i.issue_date, i.fixed_date, i.boat_id, b.name AS boat_name, bt.code AS type
                         FROM boat_issues i JOIN boats b ON b.id = i.boat_id JOIN boat_types bt ON bt.id = b.boat_type_id
                         WHERE i.issue_date BETWEEN ? AND ?');
    $st->execute([$fromStr, $toStr]);
    $issues = $st->fetchAll();

    $issuesByPeriod = empty_buckets($from, $to, $unit);
    $issuesByBoat = [];
    $fixDays = [];
    $open = 0;
    foreach ($issues as $i) {
        $d = new DateTimeImmutable($i['issue_date']);
        $issuesByPeriod[bucket_key($d, $unit)] = ($issuesByPeriod[bucket_key($d, $unit)] ?? 0) + 1;
        $bid = (int)$i['boat_id'];
        $issuesByBoat[$bid] ??= ['name' => $i['boat_name'], 'type' => $i['type'], 'count' => 0, 'open' => 0];
        $issuesByBoat[$bid]['count']++;
        if ($i['fixed_date'] === null) {
            $open++;
            $issuesByBoat[$bid]['open']++;
        } else {
            $fixDays[] = max(0, (int)$d->diff(new DateTimeImmutable($i['fixed_date']))->days);
        }
    }
    usort($issuesByBoat, fn($a, $b) => [$b['count'], $a['name']] <=> [$a['count'], $b['name']]);

    $series = fn(array $m) => array_map(fn($k, $v) => ['date' => $k, 'n' => $v], array_keys($m), array_values($m));

    /* ---------- Sorties sans le brevet requis ---------- */
    // On compare les brevets mémorisés au moment de la sortie, pas ceux d'aujourd'hui.
    $common = 'FROM outings o JOIN boats b ON b.id = o.boat_id JOIN boat_types bt ON bt.id = b.boat_type_id';
    $st = $pdo->prepare("SELECT o.id AS outing_id, o.outing_date, o.start_time, o.min_brevet, b.name AS boat, bt.code AS type,
                                r.id AS rower_id, r.first_name, r.last_name, r.brevet AS brevet_now, orw.brevet
                         $common JOIN outing_rowers orw ON orw.outing_id = o.id JOIN rowers r ON r.id = orw.rower_id
                         WHERE o.outing_date BETWEEN ? AND ? AND orw.brevet < o.min_brevet");
    $st->execute([$fromStr, $toStr]);
    $belowRows = $st->fetchAll();
    $st = $pdo->prepare("SELECT o.id AS outing_id, o.outing_date, o.start_time, o.min_brevet, b.name AS boat, bt.code AS type,
                                g.name AS guest_name, g.brevet
                         $common JOIN outing_guests g ON g.outing_id = o.id
                         WHERE o.outing_date BETWEEN ? AND ? AND g.brevet < o.min_brevet");
    $st->execute([$fromStr, $toStr]);
    $belowRows = array_merge($belowRows, $st->fetchAll());

    $people = [];
    $rows = [];
    $outingIds = [];
    foreach ($belowRows as $r) {
        $guest = isset($r['guest_name']);
        $name  = $guest ? $r['guest_name'] : trim($r['first_name'] . ' ' . $r['last_name']);
        $key   = $guest ? 'g:' . mb_strtolower($name) : 'r:' . $r['rower_id'];
        $people[$key] ??= ['name' => $name, 'guest' => $guest, 'count' => 0, 'last' => '',
                           'brevet_now' => $guest ? null : (int)$r['brevet_now'], 'boats' => []];
        $p = &$people[$key];
        $p['count']++;
        if ($r['outing_date'] > $p['last']) $p['last'] = $r['outing_date'];
        $p['boats'][$r['type']] = true;
        unset($p);
        $outingIds[$r['outing_id']] = true;
        $rows[] = ['date' => $r['outing_date'], 'start_time' => $r['start_time'], 'boat' => $r['boat'], 'type' => $r['type'],
                   'name' => $name, 'guest' => $guest, 'brevet' => (int)$r['brevet'], 'required' => (int)$r['min_brevet']];
    }
    foreach ($people as &$p) $p['boats'] = array_keys($p['boats']);
    unset($p);
    usort($people, fn($a, $b) => [$b['count'], $b['last'], $a['name']] <=> [$a['count'], $a['last'], $b['name']]);
    usort($rows, fn($a, $b) => [$b['date'], $b['start_time'], $a['name']] <=> [$a['date'], $a['start_time'], $b['name']]);

    return [
        'from' => $fromStr, 'to' => $toStr, 'days' => $days, 'unit' => $unit,
        'outings' => [
            'total'   => count($outings),
            'minutes' => $minutesTotal,
            'rower_outings' => $crewTotal,
            'by_period' => $series($byPeriod),
            'by_season_weekday' => $seasons,
        ],
        'boats' => ['top' => $top, 'least' => $least, 'fleet' => count($ranking)],
        'below_brevet' => ['outings' => count($outingIds), 'people' => array_values($people), 'rows' => $rows],
        'issues' => [
            'total' => count($issues),
            'open'  => $open,
            'fixed' => count($fixDays),
            'median_fix_days' => median($fixDays),
            'by_period' => $series($issuesByPeriod),
            'by_boat'   => array_slice($issuesByBoat, 0, 10),
        ],
    ];
}
