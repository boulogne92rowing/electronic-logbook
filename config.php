<?php
/**
 * Configuration du registre de sorties.
 * Copier ce fichier en config.local.php pour surcharger sans toucher à l'original.
 */
return [
    'club_name' => 'Club d\'aviron',

    // Base de données (PDO). SQLite par défaut : aucun serveur à installer.
    // Exemple MySQL/MariaDB :
    //   'dsn' => 'mysql:host=localhost;dbname=aviron;charset=utf8mb4',
    //   'db_user' => 'aviron', 'db_pass' => 'secret',
    'dsn'     => 'sqlite:' . __DIR__ . '/data/aviron.sqlite',
    'db_user' => null,
    'db_pass' => null,

    // Langues : le code doit correspondre à un fichier lang/<code>.json
    'default_lang' => 'fr',
    'languages'    => ['fr' => 'Français', 'en' => 'English'],

    // Le mot de passe d'administration est choisi lors de l'installation (install.php)
    // et stocké, haché, dans la table settings.

    'timezone' => 'Europe/Paris',

    // Brevets d'aviron : niveaux 1 à brevet_levels (0 = pas de brevet)
    'brevet_levels' => 3,

    // Import de la flotte (CSV) : lignes ignorées quand la colonne « Matériel » commence par…
    // (majuscules et accents indifférents)
    'import_skip_types' => ['Aviron', 'Coque de sécurité', 'Moteur'],
];
