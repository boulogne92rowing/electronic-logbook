<?php
/**
 * Schéma de la base. Compatible SQLite et MySQL/MariaDB.
 * Les tables sont créées si elles n'existent pas : relancer install.php est sans danger.
 */
declare(strict_types=1);

function schema_statements(string $driver): array {
    $pk     = $driver === 'mysql' ? 'INT AUTO_INCREMENT PRIMARY KEY' : 'INTEGER PRIMARY KEY AUTOINCREMENT';
    $engine = $driver === 'mysql' ? ' ENGINE=InnoDB DEFAULT CHARSET=utf8mb4' : '';
    $ref    = $driver === 'mysql' ? 'INT' : 'INTEGER';

    return [
        "CREATE TABLE IF NOT EXISTS settings (
            name  VARCHAR(64) PRIMARY KEY,
            value TEXT
        )$engine",

        // Types de bateaux : liste ouverte (1x, 2-, 4x+ Yolette, Canoë français…)
        "CREATE TABLE IF NOT EXISTS boat_types (
            id         $pk,
            code       VARCHAR(40)  NOT NULL UNIQUE,
            label      VARCHAR(120),
            seats      INT NOT NULL DEFAULT 1,   -- nombre de rameurs
            coxed      INT NOT NULL DEFAULT 0,   -- 1 = barré
            min_brevet INT NOT NULL DEFAULT 0,   -- brevet minimum (0 = aucun)
            sort_order INT NOT NULL DEFAULT 0
        )$engine",

        "CREATE TABLE IF NOT EXISTS boats (
            id                 $pk,
            name               VARCHAR(120) NOT NULL,
            boat_type_id       $ref NOT NULL,
            inventory_number   VARCHAR(40) UNIQUE,
            manufacturer       VARCHAR(120),
            model              VARCHAR(120),
            purchase_date      DATE,
            unavailable        INT NOT NULL DEFAULT 0,
            unavailable_reason VARCHAR(255),
            reserved_note      VARCHAR(255),        -- réservation (usage prioritaire), saisie par un administrateur ; ne bloque pas
            reserved_until     DATE,                -- fin de la réservation (incluse) ; vide = sans limite
            comments           TEXT,                -- commentaires repris de l'inventaire (remplacés à chaque import)
            notes              TEXT,                -- notes saisies dans l'application (jamais touchées par l'import)
            archived           INT NOT NULL DEFAULT 0,
            FOREIGN KEY (boat_type_id) REFERENCES boat_types(id)
        )$engine",

        // Types de problèmes : liste ouverte. scope = boat (bateaux), equipment (matériel) ou all (les deux)
        "CREATE TABLE IF NOT EXISTS issue_types (
            id         $pk,
            label      VARCHAR(120) NOT NULL UNIQUE,
            scope      VARCHAR(12) NOT NULL DEFAULT 'all',
            sort_order INT NOT NULL DEFAULT 0
        )$engine",

        "CREATE TABLE IF NOT EXISTS boat_issues (
            id            $pk,
            boat_id       $ref NOT NULL,
            issue_type_id $ref,
            description   VARCHAR(255) NOT NULL,   -- précisions libres : place, côté…
            issue_date    DATE NOT NULL,
            fixed_date    DATE,
            notes         TEXT,
            FOREIGN KEY (boat_id) REFERENCES boats(id) ON DELETE CASCADE,
            FOREIGN KEY (issue_type_id) REFERENCES issue_types(id) ON DELETE SET NULL
        )$engine",

        // Matériel hors bateaux : catégories (liste ouverte) et objets
        "CREATE TABLE IF NOT EXISTS equipment_categories (
            id         $pk,
            label      VARCHAR(120) NOT NULL UNIQUE,
            sort_order INT NOT NULL DEFAULT 0
        )$engine",

        "CREATE TABLE IF NOT EXISTS equipment (
            id                 $pk,
            name               VARCHAR(120) NOT NULL,
            category_id        $ref NOT NULL,
            inventory_number   VARCHAR(40) UNIQUE,
            unavailable        INT NOT NULL DEFAULT 0,
            unavailable_reason VARCHAR(255),
            notes              TEXT,
            archived           INT NOT NULL DEFAULT 0,
            FOREIGN KEY (category_id) REFERENCES equipment_categories(id)
        )$engine",

        "CREATE TABLE IF NOT EXISTS equipment_issues (
            id            $pk,
            equipment_id  $ref NOT NULL,
            issue_type_id $ref,
            description   VARCHAR(255) NOT NULL,
            issue_date    DATE NOT NULL,
            fixed_date    DATE,
            notes         TEXT,
            FOREIGN KEY (equipment_id) REFERENCES equipment(id) ON DELETE CASCADE,
            FOREIGN KEY (issue_type_id) REFERENCES issue_types(id) ON DELETE SET NULL
        )$engine",

        // Catégories de rameurs : liste ouverte (loisir, handi, U17…)
        "CREATE TABLE IF NOT EXISTS rower_categories (
            id         $pk,
            label      VARCHAR(80) NOT NULL UNIQUE,
            sort_order INT NOT NULL DEFAULT 0
        )$engine",

        "CREATE TABLE IF NOT EXISTS rowers (
            id             $pk,
            last_name      VARCHAR(80) NOT NULL,
            first_name     VARCHAR(80) NOT NULL,
            license_number VARCHAR(40) UNIQUE,
            category_id    $ref,
            brevet         INT NOT NULL DEFAULT 0,   -- plus haut brevet obtenu (0 = aucun)
            archived       INT NOT NULL DEFAULT 0,
            FOREIGN KEY (category_id) REFERENCES rower_categories(id) ON DELETE SET NULL
        )$engine",

        "CREATE TABLE IF NOT EXISTS outings (
            id           $pk,
            outing_date  DATE NOT NULL,
            start_time   VARCHAR(5) NOT NULL,   -- HH:MM
            end_time     VARCHAR(5),            -- NULL = bateau sur l'eau
            boat_id      $ref NOT NULL,
            min_brevet   INT,                   -- brevet exigé pour ce bateau au moment de la sortie
            observations TEXT,
            FOREIGN KEY (boat_id) REFERENCES boats(id)
        )$engine",

        "CREATE TABLE IF NOT EXISTS outing_rowers (
            outing_id $ref NOT NULL,
            rower_id  $ref NOT NULL,
            seat      INT NOT NULL DEFAULT 0,
            brevet    INT,                      -- brevet du rameur au moment de la sortie
            PRIMARY KEY (outing_id, rower_id),
            FOREIGN KEY (outing_id) REFERENCES outings(id) ON DELETE CASCADE,
            FOREIGN KEY (rower_id)  REFERENCES rowers(id)
        )$engine",

        // Personnes extérieures au club, inscrites seulement pour une sortie
        "CREATE TABLE IF NOT EXISTS outing_guests (
            id        $pk,
            outing_id $ref NOT NULL,
            name      VARCHAR(120) NOT NULL,
            brevet    INT NOT NULL DEFAULT 0,
            seat      INT NOT NULL DEFAULT 0,
            FOREIGN KEY (outing_id) REFERENCES outings(id) ON DELETE CASCADE
        )$engine",
    ];
}

/** Version du schéma : à incrémenter à chaque évolution ajoutée dans schema_migrations(). */
const SCHEMA_VERSION = 6;

/**
 * Évolutions des bases déjà installées.
 * [version => ['columns' => [[table, colonne, définition], …], 'run' => fonction exécutée une fois]]
 * Les nouvelles tables sont créées automatiquement (CREATE TABLE IF NOT EXISTS).
 */
function schema_migrations(): array {
    return [
        2 => ['columns' => [
            ['boat_types', 'min_brevet', 'INT NOT NULL DEFAULT 0'],
            ['rowers',     'brevet',     'INT NOT NULL DEFAULT 0'],
        ]],
        3 => [
            'columns' => [
                ['boat_issues',   'issue_type_id', 'INT REFERENCES issue_types(id) ON DELETE SET NULL'],
                ['outings',       'min_brevet',    'INT'],
                ['outing_rowers', 'brevet',        'INT'],
            ],
            'run' => function (PDO $pdo): void {
                // Sorties déjà enregistrées : on reprend les brevets actuels, faute de mieux.
                $pdo->exec('UPDATE outings SET min_brevet = (SELECT bt.min_brevet FROM boats b JOIN boat_types bt ON bt.id = b.boat_type_id
                            WHERE b.id = outings.boat_id) WHERE min_brevet IS NULL');
                $pdo->exec('UPDATE outing_rowers SET brevet = (SELECT r.brevet FROM rowers r WHERE r.id = outing_rowers.rower_id)
                            WHERE brevet IS NULL');
                seed_lists($pdo, ['issue_types', 'equipment_categories']);
            },
        ],
        4 => ['columns' => [
            ['boats', 'comments', 'TEXT'],
        ]],
        5 => ['run' => fn(PDO $pdo) => ensure_other_issue_type($pdo)],
        6 => ['columns' => [
            ['boats', 'reserved_note',  'VARCHAR(255)'],
            ['boats', 'reserved_until', 'DATE'],
        ]],
    ];
}

function column_exists(PDO $pdo, string $table, string $column): bool {
    try {
        $pdo->query("SELECT $column FROM $table LIMIT 1");
        return true;
    } catch (PDOException $e) {
        return false;
    }
}

/** Met la base au niveau de SCHEMA_VERSION ; sans effet si elle l'est déjà. */
function migrate(PDO $pdo): void {
    $current = (int)(setting('schema_version') ?? '1');
    if ($current >= SCHEMA_VERSION) return;
    foreach (schema_statements($pdo->getAttribute(PDO::ATTR_DRIVER_NAME)) as $sql) $pdo->exec($sql);
    foreach (schema_migrations() as $version => $m) {
        if ($version <= $current) continue;
        foreach ($m['columns'] ?? [] as [$table, $column, $definition]) {
            if (!column_exists($pdo, $table, $column)) $pdo->exec("ALTER TABLE $table ADD COLUMN $column $definition");
        }
        if (isset($m['run'])) $m['run']($pdo);
    }
    $pdo->prepare('DELETE FROM settings WHERE name = ?')->execute(['schema_version']);
    $pdo->prepare('INSERT INTO settings (name, value) VALUES (?, ?)')->execute(['schema_version', (string)SCHEMA_VERSION]);
}

/**
 * Le type de problème « autre » existe toujours, en dernier : sans lui, un problème qui ne correspond
 * à aucun élément de la liste ne pourrait pas être signalé (le type est obligatoire).
 */
function ensure_other_issue_type(PDO $pdo): void {
    foreach ($pdo->query('SELECT label FROM issue_types')->fetchAll(PDO::FETCH_COLUMN) as $label) {
        if (mb_strtolower(trim($label)) === 'autre') return;
    }
    $order = (int)$pdo->query('SELECT COALESCE(MAX(sort_order), 0) FROM issue_types')->fetchColumn() + 10;
    $pdo->prepare("INSERT INTO issue_types (label, scope, sort_order) VALUES ('autre', 'all', ?)")->execute([$order]);
}

/** Remplit les listes ouvertes avec les valeurs proposées, sans doublon. */
function seed_lists(PDO $pdo, array $which): void {
    $seed = seed_data();
    foreach ($which as $table) {
        foreach ($seed[$table] as $i => $row) {
            $row = (array)$row;
            $key = $table === 'boat_types' ? 'code' : 'label';
            $exists = $pdo->prepare("SELECT COUNT(*) FROM $table WHERE $key = ?");
            $exists->execute([$row[0]]);
            if ($exists->fetchColumn()) continue;
            switch ($table) {
                case 'boat_types':
                    $pdo->prepare('INSERT INTO boat_types (code, seats, coxed, min_brevet, sort_order) VALUES (?, ?, ?, ?, ?)')
                        ->execute([$row[0], $row[1], $row[2], $row[3], $i * 10]);
                    break;
                case 'issue_types':
                    $pdo->prepare('INSERT INTO issue_types (label, scope, sort_order) VALUES (?, ?, ?)')
                        ->execute([$row[0], $row[1], $i * 10]);
                    break;
                default: // rower_categories, equipment_categories
                    $pdo->prepare("INSERT INTO $table (label, sort_order) VALUES (?, ?)")->execute([$row[0], $i * 10]);
            }
        }
    }
}

/** Données initiales proposées à l'installation (modifiables ensuite dans l'administration). */
function seed_data(): array {
    return [
        'boat_types' => [
            // code, rameurs, barré, brevet minimum (modifiable dans l'administration)
            ['1x', 1, 0, 3], ['2x', 2, 0, 2], ['2-', 2, 0, 2], ['2+', 2, 1, 2],
            ['4x', 4, 0, 2], ['4-', 4, 0, 2], ['4+', 4, 1, 1], ['4x+', 4, 1, 1],
            ['8+', 8, 1, 1], ['8x+', 8, 1, 1],
            ['4x+ Yolette', 4, 1, 0], ['4+ Yolette', 4, 1, 0],
            ['1x Canoë français', 1, 0, 1], ['2x Canoë français', 2, 0, 0],
        ],
        'rower_categories' => [
            'Loisir', 'Handi', 'Adapté', 'Compétition Sénior', 'Compétition U23',
            'Compétition U19', 'Compétition U17', 'Compétition U15', 'Master',
        ],
        // Éléments défectueux (liste du club, feuille « Bateaux et avirons ») : bateaux et matériel
        'issue_types' => [
            ['barre / safran', 'all'], ['barre de force', 'all'], ['bouchon', 'all'], ['boule', 'all'], ['câble', 'all'],
            ['cale-pieds', 'all'], ['chaussure', 'all'], ['collier', 'all'], ['cox box / câblage', 'all'], ['crémaillère', 'all'],
            ['croisillon', 'all'], ['dame de nage', 'all'], ['dérive', 'all'], ['hiloire', 'all'], ['lacet', 'all'],
            ['palette', 'all'], ['pelle', 'all'], ['pètes sur coque', 'all'], ['poignée', 'all'], ['portant', 'all'],
            ['porte-numéro', 'all'], ['rail', 'all'], ['roulette', 'all'], ['sangle', 'all'], ['sellette', 'all'],
            ['tige de barre', 'all'], ['visserie', 'all'],
            ['autre', 'all'],                       // toujours présent : voir ensure_other_issue_type()
        ],
        // Matériel autre que les bateaux (liste du club, feuille « Autre matériel »)
        'equipment_categories' => [
            'camion', 'chariot à yolette', 'chariot à sécus', 'ergomètre', 'skierg', 'bike_erg',
            'strengtherg', 'slide', 'hangars / rangement', 'remorque', 'sécus',
        ],
    ];
}
