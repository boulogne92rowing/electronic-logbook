<?php
/**
 * Import de la flotte depuis un inventaire : classeur Excel (.xlsx, .xlsm) ou CSV.
 * Dans un classeur, la feuille utilisée est la première dont une ligne d'en-tête contient les colonnes
 * attendues (la feuille « Inventaire » est essayée en premier).
 *
 * Colonnes reconnues dans la ligne d'en-tête, quelle que soit leur position :
 *   Matériel → type de bateau, N° club → n° d'inventaire, Marque → fabricant, Nom (Modèle) → nom.
 *   Facultatives : Commentaires → commentaires, N° constructeur (nom de secours), nombre de places
 *   (colonne sans titre juste après le nom, ou titrée « Places »).
 * Un nom terminé par une parenthèse est coupé en deux : « Davanti (Italia S) » → nom « Davanti », modèle « Italia S ».
 * Les lignes dont le type commence par un des préfixes de 'import_skip_types' (config.php) sont ignorées.
 *
 * Le traitement se fait en deux temps, sans rien garder côté serveur entre les deux :
 *   import_preview(fichier)                    → ce qui serait fait, et les types à faire correspondre
 *   import_commit(fichier, types, options)     → enregistrement ; options : tout effacer avant, supprimer les types inutilisés
 * Un bateau déjà en base est reconnu par son n° d'inventaire (ou, à défaut, nom + fabricant) et mis à jour.
 */
declare(strict_types=1);

require_once __DIR__ . '/xlsx.php';

const IMPORT_MAX_BYTES = 2_000_000;
const IMPORT_MAX_ROWS  = 5000;

/** Minuscules sans accents ni espaces superflus, pour comparer des libellés. */
function fold(string $s): string {
    $s = mb_strtolower(trim($s));
    $s = strtr($s, [
        'à' => 'a', 'â' => 'a', 'ä' => 'a', 'á' => 'a', 'ã' => 'a', 'å' => 'a',
        'é' => 'e', 'è' => 'e', 'ê' => 'e', 'ë' => 'e',
        'î' => 'i', 'ï' => 'i', 'í' => 'i', 'ì' => 'i',
        'ô' => 'o', 'ö' => 'o', 'ó' => 'o', 'ò' => 'o', 'õ' => 'o',
        'ù' => 'u', 'û' => 'u', 'ü' => 'u', 'ú' => 'u',
        'ç' => 'c', 'ñ' => 'n', 'ÿ' => 'y', 'œ' => 'oe', 'æ' => 'ae',
        '°' => ' ', 'º' => ' ', "\u{00A0}" => ' ',
    ]);
    return trim(preg_replace('/\s+/u', ' ', $s));
}

/** Espaces normalisés (y compris retours à la ligne dans une cellule). */
function clean_cell(?string $s): string {
    return trim(preg_replace('/[\s\x{00A0}]+/u', ' ', (string)$s));
}

/** N° d'inventaire : « P476 » et « P 476 » s'écrivent « P 476 » ; « - », « ? » ou vide → aucun. */
function normalize_inventory(string $s): ?string {
    $s = clean_cell($s);
    if ($s === '' || preg_match('/^[-–?]+$/u', $s)) return null;
    if (preg_match('/^([A-Za-z]+)\s*(\d+)$/', $s, $m)) return strtoupper($m[1]) . ' ' . $m[2];
    return mb_substr($s, 0, 40);
}

/** Clé de comparaison d'un n° d'inventaire (sans espaces, majuscules). */
function inventory_key(?string $s): string {
    return $s === null ? '' : strtoupper(preg_replace('/\s+/', '', $s));
}

/** « Davanti (Italia S) » → ['Davanti', 'Italia S'] ; sans parenthèse finale → [nom, null]. */
function split_name_model(string $s): array {
    if (preg_match('/^(.*?)\s*\(([^()]*)\)$/u', $s, $m)) {
        $model = clean_cell($m[2]);
        return [clean_cell($m[1]), $model === '' ? null : mb_substr($model, 0, 120)];
    }
    return [$s, null];
}

/** Texte d'une cellule sur plusieurs lignes : espaces normalisés, retours à la ligne gardés. */
function clean_multiline(?string $s): string {
    $lines = array_map(fn($l) => trim(preg_replace('/[ \t\x{00A0}]+/u', ' ', $l)), preg_split('/\R/u', (string)$s));
    return trim(implode("\n", array_filter($lines, fn($l) => $l !== '')));
}

/** Nom inexploitable : vide, « ? », « - », erreur Excel (#REF!…) ou référence de formule ('Feuille'!B33). */
function is_bad_name(string $s): bool {
    return $s === '' || preg_match('/^[-–?]+$/u', $s) || str_starts_with($s, '#')
        || preg_match('/!\$?[A-Z]{1,3}\$?\d+$/', $s);
}

/** Lignes d'un CSV, pour chaque séparateur possible : [« , » => lignes, « ; » => lignes, tabulation => lignes]. */
function csv_record_sets(string $text): array {
    if (strlen($text) > IMPORT_MAX_BYTES) throw new ApiError(t('import.error_size'));
    $text = preg_replace('/^\xEF\xBB\xBF/', '', $text);           // BOM UTF-8
    if (!mb_check_encoding($text, 'UTF-8')) $text = mb_convert_encoding($text, 'UTF-8', 'Windows-1252');
    $sets = [];
    foreach ([',', ';', "\t"] as $delimiter) {
        $h = fopen('php://temp', 'r+');
        fwrite($h, $text);
        rewind($h);
        $records = [];
        while (($r = fgetcsv($h, null, $delimiter, '"', '')) !== false) {
            $records[] = $r;
            if (count($records) > IMPORT_MAX_ROWS) { fclose($h); throw new ApiError(t('import.error_rows', ['max' => IMPORT_MAX_ROWS])); }
        }
        fclose($h);
        $sets[$delimiter] = $records;
    }
    return $sets;
}

/**
 * Trouve la ligne d'en-tête dans le fichier envoyé (classeur ou CSV).
 * Renvoie [colonnes, lignes, n° de la ligne d'en-tête, nom de la feuille ou null].
 */
function import_parse(array $file): array {
    if (uploaded_kind($file) === 'xlsx') {
        $sheets = xlsx_read(uploaded_binary($file));
        // « Inventaire » d'abord, puis les autres feuilles dans l'ordre du classeur
        uksort($sheets, fn($a, $b) => (fold($b) === 'inventaire') <=> (fold($a) === 'inventaire'));
        $sets = $sheets;
    } else {
        $sets = array_map(fn($r) => $r, csv_record_sets((string)($file['csv'] ?? '')));
    }
    foreach ($sets as $label => $records) {
        // La ligne d'en-tête est cherchée dans les 15 premières lignes
        foreach (array_slice($records, 0, 15, true) as $i => $r) {
            $cols = import_columns($r);
            if ($cols !== null) return [$cols, $records, $i, uploaded_kind($file) === 'xlsx' ? (string)$label : null];
        }
    }
    throw new ApiError(t('import.error_header'));
}

/** Repère les colonnes utiles dans une ligne ; null si ce n'est pas la ligne d'en-tête. */
function import_columns(array $r): ?array {
    $cols = [];
    foreach ($r as $i => $cell) {
        $f = fold((string)$cell);
        if ($f === '') continue;
        if (!isset($cols['type']) && in_array($f, ['materiel', 'type', 'type de bateau'], true)) $cols['type'] = $i;
        elseif (!isset($cols['inventory']) && preg_match('/^(n|no|num|numero)\.? ?club$|^n.? ?d.?inventaire$|^inventaire$/', $f)) $cols['inventory'] = $i;
        elseif (!isset($cols['manufacturer']) && in_array($f, ['marque', 'fabricant', 'constructeur'], true)) $cols['manufacturer'] = $i;
        elseif (!isset($cols['name']) && preg_match('/^nom( \(modele\))?$/', $f)) $cols['name'] = $i;
        elseif (!isset($cols['builder_no']) && preg_match('/^(n|no|num|numero)\.? ?constructeur$/', $f)) $cols['builder_no'] = $i;
        elseif (!isset($cols['seats']) && preg_match('/^(nb |nombre de )?places$/', $f)) $cols['seats'] = $i;
        // « Commentaires inventaire 06/2026 » : le titre peut changer d'une année à l'autre
        elseif (!isset($cols['comments']) && preg_match('/^(commentaires?|remarques?|observations?)\b/', $f)) $cols['comments'] = $i;
    }
    foreach (['type', 'inventory', 'manufacturer', 'name'] as $required) {
        if (!isset($cols[$required])) return null;
    }
    // Colonne sans titre juste après le nom : nombre de places dans l'inventaire de Boulogne 92
    if (!isset($cols['seats']) && isset($r[$cols['name'] + 1]) && clean_cell($r[$cols['name'] + 1]) === '') {
        $cols['seats'] = $cols['name'] + 1;
    }
    return $cols;
}

/** Nombre de places déduit du libellé : « 4x+ » → 4, « (2 places) » → 2, yolette → 4. */
function seats_from_code(string $code): ?int {
    $f = fold($code);
    if (preg_match('/\((\d) places?\)/', $f, $m)) return (int)$m[1];
    if (preg_match('/^(\d)/', $f, $m)) return (int)$m[1];
    if (str_contains($f, 'yolette')) return 4;
    if (str_contains($f, 'skiff')) return 1;
    return null;
}

/** Type existant le plus probable pour un libellé du fichier, ou null. */
function suggest_type(string $raw, array $types): ?int {
    $f = fold($raw);
    $byCode = [];
    foreach ($types as $t) {
        $byCode[fold($t['code'])] = (int)$t['id'];
        if ($t['label'] !== null && $t['label'] !== '') $byCode[fold($t['label'])] ??= (int)$t['id'];
    }
    if (isset($byCode[$f])) return $byCode[$f];
    // Libellés usuels des inventaires
    $alias = null;
    if (preg_match('/^canoe francais \((\d) places?\)$/', $f, $m)) $alias = $m[1] . 'x canoe francais';
    elseif ($f === 'yolette de couple') $alias = '4x+ yolette';
    elseif (preg_match('/^yolette de ?pointe$/', $f)) $alias = '4+ yolette';
    return $alias !== null ? ($byCode[$alias] ?? null) : null;
}

function import_skip_prefixes(): array {
    return array_map('fold', cfg('import_skip_types', ['Aviron', 'Coque de sécurité', 'Moteur']));
}

/**
 * Analyse complète : lignes retenues, ignorées, types rencontrés, correspondance avec la base.
 * $mapping (au moment de l'enregistrement) : [libellé du fichier => type_id] pour connaître les nouveaux types.
 */
function import_analyse(array $file, bool $erase = false): array {
    [$cols, $records, $headerIndex, $sheet] = import_parse($file);
    $pdo = db();
    $types = $pdo->query('SELECT id, code, label, seats, coxed, min_brevet FROM boat_types ORDER BY sort_order, code')->fetchAll();
    $skip = import_skip_prefixes();

    // Bateaux déjà en base, pour reconnaître un réimport (aucun si tout est effacé avant l'import)
    $byInv = []; $byName = [];
    foreach ($erase ? [] : $pdo->query('SELECT id, name, manufacturer, model, comments, inventory_number, boat_type_id FROM boats')->fetchAll() as $b) {
        if ($b['inventory_number'] !== null && $b['inventory_number'] !== '') $byInv[inventory_key($b['inventory_number'])] = $b;
        $byName[fold($b['name']) . '|' . fold((string)$b['manufacturer'])][] = $b;
    }

    $rows = []; $skipped = 0; $typeStats = []; $seenInv = [];
    foreach ($records as $i => $r) {
        if ($i <= $headerIndex) continue;
        $line = $i + 1;                                   // n° de ligne du tableur
        $typeRaw = clean_cell($r[$cols['type']] ?? '');
        if ($typeRaw === '') continue;                    // lignes de suite d'en-tête, lignes vides
        $tf = fold($typeRaw);
        foreach ($skip as $p) if ($p !== '' && str_starts_with($tf, $p)) { $skipped++; continue 2; }

        $warnings = [];
        $manufacturer = mb_substr(clean_cell($r[$cols['manufacturer']] ?? ''), 0, 120);
        $inventory = normalize_inventory((string)($r[$cols['inventory']] ?? ''));
        $key = inventory_key($inventory);
        if ($key !== '' && isset($seenInv[$key])) {
            $warnings[] = t('import.warn_dup_inventory', ['inv' => $inventory, 'line' => $seenInv[$key]]);
            $inventory = null; $key = '';
        } elseif ($key !== '') {
            $seenInv[$key] = $line;
        }

        [$name, $model] = split_name_model(clean_cell($r[$cols['name']] ?? ''));
        $name = mb_substr($name, 0, 120);
        $comments = isset($cols['comments']) ? mb_substr(clean_multiline($r[$cols['comments']] ?? ''), 0, 4000) : null;
        if (is_bad_name($name)) {
            $builderNo = isset($cols['builder_no']) ? normalize_inventory((string)($r[$cols['builder_no']] ?? '')) : null;
            $fallback = trim($manufacturer . ' ' . ($inventory ?? $builderNo ?? t('import.line', ['n' => $line])));
            $warnings[] = $name === '' ? t('import.warn_no_name', ['name' => $fallback])
                                       : t('import.warn_bad_name', ['bad' => $name, 'name' => $fallback]);
            $name = $fallback;
        }

        $seatsCell = isset($cols['seats']) ? clean_cell($r[$cols['seats']] ?? '') : '';
        $typeStats[$typeRaw] ??= ['raw' => $typeRaw, 'count' => 0, 'seats' => []];
        $typeStats[$typeRaw]['count']++;
        if (ctype_digit($seatsCell) && (int)$seatsCell > 0) $typeStats[$typeRaw]['seats'][] = (int)$seatsCell;

        // Bateau déjà connu ?
        $existing = null;
        if ($key !== '' && isset($byInv[$key])) $existing = $byInv[$key];
        elseif ($key === '') {
            // Sans numéro : même nom et fabricant (ancien nom complet « Nom (Modèle) » accepté, pour un premier import antérieur)
            foreach ([$name, $model !== null ? "$name ($model)" : null] as $candidate) {
                if ($candidate === null) continue;
                $same = $byName[fold($candidate) . '|' . fold($manufacturer)] ?? [];
                if (count($same) === 1 && ($same[0]['inventory_number'] ?? '') === '') { $existing = $same[0]; break; }
            }
        }

        $rows[] = ['line' => $line, 'type' => $typeRaw, 'inventory' => $inventory, 'manufacturer' => $manufacturer ?: null,
                   'name' => $name, 'model' => $model, 'comments' => $comments === '' ? null : $comments,
                   'has_comments' => isset($cols['comments']), 'existing' => $existing, 'warnings' => $warnings];
    }

    // Types du fichier : proposition de correspondance, sinon nouveau type à créer
    $fileTypes = [];
    foreach ($typeStats as $raw => $s) {
        $seats = $s['seats'] ? array_search(max($c = array_count_values($s['seats'])), $c) : null;
        $fileTypes[] = [
            'raw' => $raw, 'count' => $s['count'], 'suggested' => suggest_type($raw, $types),
            'new' => ['code' => mb_substr($raw, 0, 40), 'seats' => $seats ?? seats_from_code($raw) ?? 1,
                      'coxed' => (str_contains($raw, '+') || str_contains(fold($raw), 'yolette')) ? 1 : 0, 'min_brevet' => 0],
        ];
    }
    return ['rows' => $rows, 'skipped' => $skipped, 'file_types' => $fileTypes, 'types' => $types, 'sheet' => $sheet];
}

/**
 * Valeurs enregistrées pour une ligne : [name, inventory, manufacturer, model, comments].
 * Modèle : repris du fichier seulement si le nom contient une parenthèse, sinon celui de la base est gardé.
 * Commentaires : copie de la colonne du fichier (une cellule vide efface) ; gardés si le fichier n'a pas cette colonne.
 */
function import_values(array $r): array {
    $e = $r['existing'];
    return [
        $r['name'],
        $r['inventory'] ?? ($e ? ($e['inventory_number'] ?: null) : null),
        $r['manufacturer'],
        $r['model'] ?? ($e ? ($e['model'] ?: null) : null),
        $r['has_comments'] ? $r['comments'] : ($e ? ($e['comments'] ?: null) : null),
    ];
}

function import_unchanged(array $r, int $typeId): bool {
    $e = $r['existing'];
    [$name, $inv, $man, $model, $comments] = import_values($r);
    return $e['name'] === $name && (int)$e['boat_type_id'] === $typeId && (string)$e['manufacturer'] === (string)$man
        && (string)$e['inventory_number'] === (string)$inv && (string)$e['model'] === (string)$model
        && (string)$e['comments'] === (string)$comments;
}

/** Ce qu'un import changerait, sans rien enregistrer. */
function import_preview(array $file, bool $erase = false): array {
    $a = import_analyse($file, $erase);
    $suggested = array_column($a['file_types'], 'suggested', 'raw');
    $rows = array_map(function ($r) use ($suggested) {
        $action = 'create';
        if ($r['existing']) {
            // « inchangé » si rien ne bouge avec le type proposé ; le choix d'un autre type peut encore le modifier
            $action = import_unchanged($r, (int)($suggested[$r['type']] ?? 0)) ? 'unchanged' : 'update';
        }
        [$name, $inv, $man, $model, $comments] = import_values($r);
        return ['line' => $r['line'], 'type' => $r['type'], 'inventory' => $inv, 'manufacturer' => $man,
                'name' => $name, 'model' => $model, 'comments' => $comments, 'action' => $action, 'warnings' => $r['warnings']];
    }, $a['rows']);
    return [
        'rows' => $rows,
        'skipped' => $a['skipped'],
        'file_types' => $a['file_types'],
        'types' => array_map(fn($t) => ['id' => (int)$t['id'], 'code' => $t['code']], $a['types']),
        'brevet_options' => brevet_options(),
        'sheet' => $a['sheet'],
        'current' => import_current_counts(),
    ];
}

/** Ce qui existe déjà en base : annoncé avant de tout effacer. */
function import_current_counts(): array {
    $pdo = db();
    return [
        'boats'   => (int)$pdo->query('SELECT COUNT(*) FROM boats')->fetchColumn(),
        'outings' => (int)$pdo->query('SELECT COUNT(*) FROM outings')->fetchColumn(),
        'issues'  => (int)$pdo->query('SELECT COUNT(*) FROM boat_issues')->fetchColumn(),
    ];
}

/** Mot à taper pour confirmer l'effacement (dans la langue de l'écran). */
function import_erase_word(): string {
    return t('import.erase_word');
}

/**
 * Enregistre l'import.
 * $mapping : [libellé du fichier => ['id' => type existant] | ['create' => ['code', 'seats', 'coxed', 'min_brevet']]]
 */
function import_commit(array $file, array $mapping, array $options = []): array {
    $erase = !empty($options['erase']);
    if ($erase && fold((string)($options['erase_confirm'] ?? '')) !== fold(import_erase_word())) {
        throw new ApiError(t('import.error_erase_confirm', ['word' => import_erase_word()]));
    }
    $a = import_analyse($file, $erase);
    $pdo = db();
    $pdo->beginTransaction();
    try {
        // 0. Tout effacer : sorties (équipages et invités compris), problèmes des bateaux, bateaux
        $erased = $erase ? import_current_counts() : null;
        if ($erase) {
            foreach (['outing_rowers', 'outing_guests', 'outings', 'boat_issues', 'boats'] as $table) $pdo->exec("DELETE FROM $table");
        }

        // 1. Types : existants ou à créer
        $typeIds = [];
        $known = [];
        foreach ($pdo->query('SELECT id, code FROM boat_types')->fetchAll() as $t) $known[fold($t['code'])] = (int)$t['id'];
        $order = (int)$pdo->query('SELECT COALESCE(MAX(sort_order), 0) FROM boat_types')->fetchColumn();
        $created = 0;
        foreach ($a['file_types'] as $ft) {
            $m = $mapping[$ft['raw']] ?? null;
            if (!is_array($m)) throw new ApiError(t('import.error_mapping', ['type' => $ft['raw']]));
            if (isset($m['id'])) {
                if (!in_array((int)$m['id'], $known, true)) throw new ApiError(t('import.error_mapping', ['type' => $ft['raw']]));
                $typeIds[$ft['raw']] = (int)$m['id'];
                continue;
            }
            $c = (array)($m['create'] ?? []);
            $code = mb_substr(clean_cell((string)($c['code'] ?? '')), 0, 40);
            $seats = (int)($c['seats'] ?? 0);
            $minBrevet = (int)($c['min_brevet'] ?? 0);
            if ($code === '' || $seats < 1 || $seats > 20 || $minBrevet < 0 || $minBrevet > brevet_levels()) {
                throw new ApiError(t('import.error_new_type', ['type' => $ft['raw']]));
            }
            if (isset($known[fold($code)])) {                // même code déjà créé (ou déjà en base)
                $typeIds[$ft['raw']] = $known[fold($code)];
                continue;
            }
            $order += 10;
            $pdo->prepare('INSERT INTO boat_types (code, seats, coxed, min_brevet, sort_order) VALUES (?, ?, ?, ?, ?)')
                ->execute([$code, $seats, empty($c['coxed']) ? 0 : 1, $minBrevet, $order]);
            $known[fold($code)] = $typeIds[$ft['raw']] = (int)$pdo->lastInsertId();
            $created++;
        }

        // 2. Bateaux : mise à jour des bateaux reconnus, création des autres
        $ins = $pdo->prepare('INSERT INTO boats (name, inventory_number, manufacturer, model, comments, boat_type_id) VALUES (?, ?, ?, ?, ?, ?)');
        $upd = $pdo->prepare('UPDATE boats SET name = ?, inventory_number = ?, manufacturer = ?, model = ?, comments = ?, boat_type_id = ? WHERE id = ?');
        $n = ['created' => 0, 'updated' => 0, 'unchanged' => 0];
        foreach ($a['rows'] as $r) {
            $typeId = $typeIds[$r['type']];
            $values = [...import_values($r), $typeId];
            if ($e = $r['existing']) {
                if (import_unchanged($r, $typeId)) { $n['unchanged']++; continue; }
                $upd->execute([...$values, $e['id']]);
                $n['updated']++;
            } else {
                $ins->execute($values);
                $n['created']++;
            }
        }
        // 3. Types de bateaux qui ne servent plus à aucun bateau (archivés compris)
        $typesDeleted = 0;
        if (!empty($options['drop_unused_types'])) {
            $typesDeleted = $pdo->exec('DELETE FROM boat_types WHERE id NOT IN (SELECT DISTINCT boat_type_id FROM boats)');
        }
        $pdo->commit();
    } catch (Throwable $e) {
        $pdo->rollBack();
        throw $e;
    }
    return ['ok' => true] + $n + ['types_created' => $created, 'types_deleted' => (int)$typesDeleted,
                                  'skipped' => $a['skipped'], 'erased' => $erased];
}
