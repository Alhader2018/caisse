<?php
declare(strict_types=1);

/**
 * Copiez ce fichier vers api/config.local.php et renseignez vos identifiants
 * PostgreSQL cPanel avant de mettre en ligne.
 */
return [
    'db' => [
        'host' => '127.0.0.1',
        'port' => '5432',
        'name' => 'cpaneluser_caisse_uv',
        'user' => 'cpaneluser_dbuser',
        'pass' => 'CHANGEZ_MOI_MOT_DE_PASSE_DB',
        'sslmode' => 'prefer',
    ],
    // Clé secrète longue et aléatoire (min 32 caractères) pour signer les jetons
    'app_secret' => 'CHANGEZ_MOI_CLE_SECRETE_ALEATOIRE_64_CARACTERES_MINIMUM',
    // Durée de validité d'une session hors-ligne (en jours)
    'token_ttl_days' => 30,
    // Fuseau horaire (ex: Africa/Bamako, Africa/Dakar, Africa/Abidjan)
    'timezone' => 'Africa/Bamako',
    // Mettre à false en production
    'debug' => false,
    // Clé de protection temporaire pour scripts/setup.php (à supprimer après installation)
    'setup_key' => 'INSTALL-CAISSE-UV-2026',
];
