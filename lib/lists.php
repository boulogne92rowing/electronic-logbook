<?php
/**
 * Import d'une liste de référence depuis un classeur (.xlsx/.xlsm) ou un CSV :
 * types de problèmes, catégories de matériel, catégories de rameurs.
 *
 * La liste est lue dans la première colonne de la feuille choisie ; la première cellule remplie est le titre.
 * Deux modes :
 *   - add     : ajoute les éléments absents, ne touche à rien d'autre ;
 *   - replace : la liste devient celle du fichier. Un élément actuel absent du fichier est supprimé s'il ne sert pas ;
 *               s'il sert (problèmes, matériel, rameurs), il est rattaché à un élément du fichier, ou retiré
 *               (« aucun type », seulement là où c'est permis), ou conservé — au choix de l'utilisateur.
 */
declare(strict_types=1);

require_once __DIR__ . '/xlsx.php';
require_once __DIR__ . '/import.php';

const LIST_MAX_ITEMS = 500;

/** Listes importables : table, tables qui y font référence, retrait possible (référence facultative). */
function list_targets(): array {
    return [
        'issue_types' => ['refs' => [['boat_issues', 'issue_type_id'], ['equipment_issues', 'issue_type_id']], 'nullable' => true, 'scope' => true],
        'equipment_categories' => ['refs' => [['equipment', 'category_id']], 'nullable' => false, 'scope' => false],
        'rower_categories' => ['refs' => [['rowers', 'category_id']], 'nullable' => true, 'scope' => false],
    ];
}

function list_target(string $entity): array {
    $all = list_targets();
    if (!isset($all[$entity])) throw new ApiError(t('error.unknown_entity'), 404);
    return $all[$entity];
}

/** Feuilles du fichier : [nom => [éléments]], titre retiré, doublons retirés. */
function list_sheets(array $file): array {
    if (uploaded_kind($file) === 'xlsx') {
        $sheets = xlsx_read(uploaded_binary($file));
    } else {
        // Une seule colonne utile : le point-virgule (Excel français) ou la tabulation s'ils apparaissent, sinon la virgule
        $csv = (string)($file['csv'] ?? '');
        $sets = csv_record_sets($csv);
        $first = strtok($csv, "\n");
        $d = str_contains((string)$first, ';') ? ';' : (str_contains((string)$first, "\t") ? "\t" : ',');
        $sheets = ['' => $sets[$d]];
    }
    $out = [];
    foreach ($sheets as $name => $rows) {
        $items = []; $seen = []; $title = null;
        foreach ($rows as $r) {
            $v = mb_substr(clean_cell((string)($r[0] ?? '')), 0, 120);
            if ($v === '') continue;
            if ($title === null) { $title = $v; continue; }      // première cellule : titre de la liste
            if (isset($seen[fold($v)])) continue;
            $seen[fold($v)] = true;
            $items[] = $v;
            if (count($items) > LIST_MAX_ITEMS) throw new ApiError(t('lists.error_too_many', ['max' => LIST_MAX_ITEMS]));
        }
        if ($items) $out[(string)$name] = ['title' => $title, 'items' => $items];
    }
    if (!$out) throw new ApiError(t('lists.error_empty'));
    return $out;
}

/** Feuille proposée par défaut : celle dont le nom évoque la liste, sinon la première. */
function list_default_sheet(string $entity, array $sheets): string {
    $hint = ['issue_types' => 'bateau', 'equipment_categories' => 'materiel', 'rower_categories' => 'rameur'][$entity];
    foreach (array_keys($sheets) as $name) if (str_contains(fold((string)$name), $hint)) return (string)$name;
    return (string)array_key_first($sheets);
}

/** Élément du fichier le plus proche d'un libellé actuel : contenu comme mot(s) entier(s), le plus long. */
function list_match(string $old, array $items): ?string {
    $o = fold($old);
    $best = null;
    foreach ($items as $it) {
        $n = fold($it);
        if ($n === $o) return $it;
        if (preg_match('/(^|[^\p{L}\p{N}])' . preg_quote($n, '/') . '($|[^\p{L}\p{N}])/u', $o) && ($best === null || mb_strlen($n) > mb_strlen(fold($best)))) {
            $best = $it;
        }
    }
    return $best;
}

/** Éléments actuels avec leur nombre d'utilisations. */
function list_current(string $entity): array {
    $target = list_target($entity);
    $rows = db()->query("SELECT id, label FROM $entity ORDER BY sort_order, label")->fetchAll();
    foreach ($rows as &$r) {
        $r['id'] = (int)$r['id'];
        $r['used'] = 0;
        foreach ($target['refs'] as [$table, $col]) {
            $st = db()->prepare("SELECT COUNT(*) FROM $table WHERE $col = ?");
            $st->execute([$r['id']]);
            $r['used'] += (int)$st->fetchColumn();
        }
    }
    unset($r);
    return $rows;
}

function list_preview(string $entity, array $file, ?string $sheet): array {
    $target = list_target($entity);
    $sheets = list_sheets($file);
    $sheet = ($sheet !== null && isset($sheets[$sheet])) ? $sheet : list_default_sheet($entity, $sheets);
    $items = $sheets[$sheet]['items'];
    $newFolded = array_flip(array_map('fold', $items));

    $current = array_map(function ($r) use ($items, $newFolded, $target, $entity) {
        if (isset($newFolded[fold($r['label'])])) return $r + ['status' => 'same'];
        if ($entity === 'issue_types' && fold($r['label']) === 'autre') return $r + ['status' => 'protected'];
        if (!$r['used']) return $r + ['status' => 'delete'];
        $match = list_match($r['label'], $items);
        return $r + ['status' => 'used', 'suggest' => $match !== null ? 'item:' . $match : ($target['nullable'] ? 'none' : 'keep')];
    }, list_current($entity));

    return [
        'sheets' => array_map(fn($n, $s) => ['name' => $n, 'title' => $s['title'], 'count' => count($s['items'])], array_keys($sheets), $sheets),
        'sheet' => $sheet, 'items' => $items, 'current' => $current,
        'nullable' => $target['nullable'], 'has_scope' => $target['scope'],
        'keeps_other' => $entity === 'issue_types',
    ];
}

/**
 * $choices : [id actuel => 'item:<libellé du fichier>' | 'none' | 'keep'] pour les éléments utilisés absents du fichier.
 */
function list_commit(string $entity, array $file, ?string $sheet, string $mode, string $scope, array $choices): array {
    $target = list_target($entity);
    if (!in_array($mode, ['add', 'replace'], true)) throw new ApiError(t('error.choice'));
    if ($target['scope'] && !in_array($scope, ['boat', 'equipment', 'all'], true)) throw new ApiError(t('error.choice'));
    $p = list_preview($entity, $file, $sheet);
    $pdo = db();
    $pdo->beginTransaction();
    try {
        // 1. Éléments du fichier : ajoutés, ou remis dans l'ordre du fichier (et à son orthographe) s'ils existent
        $existing = [];
        foreach ($p['current'] as $c) $existing[fold($c['label'])] = $c['id'];
        $ids = [];
        $added = 0;
        foreach ($p['items'] as $i => $label) {
            $order = ($i + 1) * 10;
            if (isset($existing[fold($label)])) {
                $id = $existing[fold($label)];
                $pdo->prepare("UPDATE $entity SET label = ?, sort_order = ?" . ($target['scope'] ? ', scope = ?' : '') . ' WHERE id = ?')
                    ->execute($target['scope'] ? [$label, $order, $scope, $id] : [$label, $order, $id]);
            } else {
                $pdo->prepare("INSERT INTO $entity (label, sort_order" . ($target['scope'] ? ', scope' : '') . ') VALUES (?, ?' . ($target['scope'] ? ', ?' : '') . ')')
                    ->execute($target['scope'] ? [$label, $order, $scope] : [$label, $order]);
                $id = (int)$pdo->lastInsertId();
                $added++;
            }
            $ids[fold($label)] = $id;
        }

        // 2. Remplacement : nettoyage des éléments actuels absents du fichier
        $n = ['deleted' => 0, 'remapped' => 0, 'cleared' => 0, 'kept' => 0, 'moved_refs' => 0];
        if ($mode === 'replace') {
            $last = (count($p['items']) + 1) * 10;
            foreach ($p['current'] as $c) {
                if ($c['status'] === 'same' || $c['status'] === 'protected') continue;
                if ($c['status'] === 'delete') {
                    $pdo->prepare("DELETE FROM $entity WHERE id = ?")->execute([$c['id']]);
                    $n['deleted']++;
                    continue;
                }
                $choice = (string)($choices[$c['id']] ?? $c['suggest']);
                if ($choice === 'keep') {
                    $pdo->prepare("UPDATE $entity SET sort_order = ? WHERE id = ?")->execute([$last += 10, $c['id']]);
                    $n['kept']++;
                    continue;
                }
                if ($choice === 'none') {
                    if (!$target['nullable']) throw new ApiError(t('error.choice'));
                    $newId = null;
                    $n['cleared']++;
                } elseif (str_starts_with($choice, 'item:') && isset($ids[fold(substr($choice, 5))])) {
                    $newId = $ids[fold(substr($choice, 5))];
                    $n['remapped']++;
                } else {
                    throw new ApiError(t('lists.error_choice', ['label' => $c['label']]));
                }
                foreach ($target['refs'] as [$table, $col]) {
                    $st = $pdo->prepare("UPDATE $table SET $col = ? WHERE $col = ?");
                    $st->execute([$newId, $c['id']]);
                    $n['moved_refs'] += $st->rowCount();
                }
                $pdo->prepare("DELETE FROM $entity WHERE id = ?")->execute([$c['id']]);
                $n['deleted']++;
            }
        }
        if ($entity === 'issue_types') {
            // « autre » toujours présent, et toujours en dernier
            ensure_other_issue_type($pdo);
            $max = (int)$pdo->query("SELECT COALESCE(MAX(sort_order), 0) FROM issue_types WHERE LOWER(label) <> 'autre'")->fetchColumn();
            $pdo->prepare("UPDATE issue_types SET sort_order = ? WHERE LOWER(label) = 'autre'")->execute([$max + 10]);
        }
        $pdo->commit();
    } catch (Throwable $e) {
        $pdo->rollBack();
        throw $e;
    }
    return ['ok' => true, 'added' => $added, 'total' => count($p['items'])] + $n;
}
