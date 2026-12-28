<?php
/**
 * Description des tables gérées par l'administration.
 * L'écran d'administration et l'API sont générés à partir de ces définitions :
 * ajouter un champ ici (et la colonne en base) suffit à le rendre éditable.
 *
 * Types de champ : text, textarea, int, date, time, bool, ref (clé étrangère), enum (liste fixe 'options'),
 *                  rowers (rameurs du club d'une sortie), guests (invités d'une sortie)
 * Options de champ : required, default, min, hint (clé de traduction d'un message d'aide),
 *                    ref_filter (pour un ref vers issue_types : 'boat' ou 'equipment')
 */
declare(strict_types=1);

function entities(): array {
    return [
        'boats' => [
            'table'  => 'boats',
            'order'  => 'archived, name',
            'search' => ['name', 'inventory_number', 'manufacturer', 'model', 'comments'],
            'option_label' => ['name'],
            'extra_select' => '(SELECT COUNT(*) FROM boat_issues i WHERE i.boat_id = boats.id AND i.fixed_date IS NULL) AS open_issues',
            'list'   => ['name', 'boat_type_id', 'inventory_number', 'manufacturer', 'model', 'unavailable', 'reserved_note', 'open_issues'],
            'fields' => [
                'name'               => ['type' => 'text', 'required' => true],
                'boat_type_id'       => ['type' => 'ref', 'ref' => 'boat_types', 'required' => true],
                'inventory_number'   => ['type' => 'text'],
                'manufacturer'       => ['type' => 'text'],
                'model'              => ['type' => 'text'],
                'purchase_date'      => ['type' => 'date'],
                'unavailable'        => ['type' => 'bool'],
                'unavailable_reason' => ['type' => 'text'],
                'reserved_note'      => ['type' => 'text', 'hint' => 'reserved.hint'],
                'reserved_until'     => ['type' => 'date', 'hint' => 'reserved.until_hint'],
                'comments'           => ['type' => 'textarea', 'hint' => 'boat.comments_hint'],
                'notes'              => ['type' => 'textarea', 'hint' => 'boat.notes_hint'],
                'archived'           => ['type' => 'bool'],
            ],
        ],
        'boat_issues' => [
            'table'  => 'boat_issues',
            'order'  => 'CASE WHEN fixed_date IS NULL THEN 0 ELSE 1 END, issue_date DESC',
            'search' => ['description', 'notes'],
            'list'   => ['boat_id', 'issue_type_id', 'description', 'issue_date', 'fixed_date'],
            'fields' => [
                'boat_id'       => ['type' => 'ref', 'ref' => 'boats', 'required' => true],
                'issue_type_id' => ['type' => 'ref', 'ref' => 'issue_types', 'ref_filter' => 'boat', 'required' => true],
                'description'   => ['type' => 'text', 'required' => true, 'hint' => 'issue.hint_boat'],
                'issue_date'    => ['type' => 'date', 'required' => true, 'default' => 'today'],
                'fixed_date'    => ['type' => 'date'],
                'notes'         => ['type' => 'textarea'],
            ],
        ],
        'equipment' => [
            'table'  => 'equipment',
            'order'  => 'archived, name',
            'search' => ['name', 'inventory_number', 'notes'],
            // Dans les listes : « Ergomètre – PM5 numéro 32 »
            'option_label' => ['category', 'name'],
            'option_sep'   => ' – ',
            'option_query' => 'SELECT e.id, c.label AS category, e.name FROM equipment e
                               JOIN equipment_categories c ON c.id = e.category_id ORDER BY c.sort_order, c.label, e.archived, e.name',
            'extra_select' => '(SELECT COUNT(*) FROM equipment_issues i WHERE i.equipment_id = equipment.id AND i.fixed_date IS NULL) AS open_issues',
            'list'   => ['name', 'category_id', 'inventory_number', 'unavailable', 'open_issues'],
            'fields' => [
                'name'               => ['type' => 'text', 'required' => true, 'hint' => 'report.equipment_help_admin'],
                'category_id'        => ['type' => 'ref', 'ref' => 'equipment_categories', 'required' => true],
                'inventory_number'   => ['type' => 'text'],
                'unavailable'        => ['type' => 'bool'],
                'unavailable_reason' => ['type' => 'text'],
                'notes'              => ['type' => 'textarea'],
                'archived'           => ['type' => 'bool'],
            ],
        ],
        'equipment_issues' => [
            'table'  => 'equipment_issues',
            'order'  => 'CASE WHEN fixed_date IS NULL THEN 0 ELSE 1 END, issue_date DESC',
            'search' => ['description', 'notes'],
            'list'   => ['equipment_id', 'issue_type_id', 'description', 'issue_date', 'fixed_date'],
            'fields' => [
                'equipment_id'  => ['type' => 'ref', 'ref' => 'equipment', 'required' => true],
                'issue_type_id' => ['type' => 'ref', 'ref' => 'issue_types', 'ref_filter' => 'equipment', 'required' => true],
                'description'   => ['type' => 'text', 'required' => true, 'hint' => 'issue.hint_equipment'],
                'issue_date'    => ['type' => 'date', 'required' => true, 'default' => 'today'],
                'fixed_date'    => ['type' => 'date'],
                'notes'         => ['type' => 'textarea'],
            ],
        ],
        'rowers' => [
            'table'  => 'rowers',
            'order'  => 'archived, last_name, first_name',
            'search' => ['last_name', 'first_name', 'license_number'],
            'option_label' => ['last_name', 'first_name'],
            'list'   => ['last_name', 'first_name', 'license_number', 'category_id', 'brevet', 'archived'],
            'fields' => [
                'last_name'      => ['type' => 'text', 'required' => true],
                'first_name'     => ['type' => 'text', 'required' => true],
                'license_number' => ['type' => 'text'],
                'category_id'    => ['type' => 'ref', 'ref' => 'rower_categories'],
                'brevet'         => ['type' => 'enum', 'options' => brevet_options(), 'default' => 0],
                'archived'       => ['type' => 'bool'],
            ],
        ],
        'outings' => [
            'table'  => 'outings',
            'order'  => 'outing_date DESC, start_time DESC',
            'search' => ['observations'],
            'list'   => ['outing_date', 'start_time', 'end_time', 'boat_id', 'rowers', 'guests', 'observations'],
            'fields' => [
                'outing_date'  => ['type' => 'date', 'required' => true, 'default' => 'today'],
                'start_time'   => ['type' => 'time', 'required' => true],
                'end_time'     => ['type' => 'time'],
                'boat_id'      => ['type' => 'ref', 'ref' => 'boats', 'required' => true],
                'rowers'       => ['type' => 'rowers', 'virtual' => true],
                'guests'       => ['type' => 'guests', 'virtual' => true],
                'observations' => ['type' => 'textarea'],
            ],
        ],
        'boat_types' => [
            'table'  => 'boat_types',
            'order'  => 'sort_order, code',
            'search' => ['code', 'label'],
            'option_label' => ['code'],
            'list'   => ['code', 'label', 'seats', 'coxed', 'min_brevet', 'sort_order'],
            'fields' => [
                'code'       => ['type' => 'text', 'required' => true],
                'label'      => ['type' => 'text'],
                'seats'      => ['type' => 'int', 'required' => true, 'min' => 1, 'default' => 1],
                'coxed'      => ['type' => 'bool'],
                'min_brevet' => ['type' => 'enum', 'options' => brevet_options(), 'default' => 0],
                'sort_order' => ['type' => 'int', 'default' => 0],
            ],
        ],
        'issue_types' => [
            'table'  => 'issue_types',
            'order'  => 'sort_order, label',
            'search' => ['label'],
            'option_label' => ['label'],
            'list'   => ['label', 'scope', 'sort_order'],
            'fields' => [
                'label'      => ['type' => 'text', 'required' => true],
                'scope'      => ['type' => 'enum', 'default' => 'all', 'options' => [
                    ['id' => 'boat', 'label' => t('scope.boat')],
                    ['id' => 'equipment', 'label' => t('scope.equipment')],
                    ['id' => 'all', 'label' => t('scope.all')],
                ]],
                'sort_order' => ['type' => 'int', 'default' => 0],
            ],
        ],
        'equipment_categories' => [
            'table'  => 'equipment_categories',
            'order'  => 'sort_order, label',
            'search' => ['label'],
            'option_label' => ['label'],
            'list'   => ['label', 'sort_order'],
            'fields' => [
                'label'      => ['type' => 'text', 'required' => true],
                'sort_order' => ['type' => 'int', 'default' => 0],
            ],
        ],
        'rower_categories' => [
            'table'  => 'rower_categories',
            'order'  => 'sort_order, label',
            'search' => ['label'],
            'option_label' => ['label'],
            'list'   => ['label', 'sort_order'],
            'fields' => [
                'label'      => ['type' => 'text', 'required' => true],
                'sort_order' => ['type' => 'int', 'default' => 0],
            ],
        ],
    ];
}

function entity(string $name): array {
    $all = entities();
    if (!isset($all[$name])) throw new ApiError(t('error.unknown_entity'), 404);
    return $all[$name];
}
