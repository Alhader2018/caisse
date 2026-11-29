<?php
declare(strict_types=1);

/**
 * Vérification locale de la logique backend et de l'intégrité du projet.
 */

require_once __DIR__ . '/../api/db.php';
require_once __DIR__ . '/../api/sync.php';

$failures = 0;

function assert_eq(string $label, mixed $actual, mixed $expected): void
{
    global $failures;
    if ($actual !== $expected) {
        $failures++;
        echo "[FAIL] {$label} : attendu=" . json_encode($expected) . " obtenu=" . json_encode($actual) . "\n";
    } else {
        echo "[OK]   {$label}\n";
    }
}

// 1. Validation des helpers
assert_eq('valid_iso_date valide', valid_iso_date('2026-11-28'), '2026-11-28');
assert_eq('valid_iso_date invalide (mois 13)', valid_iso_date('2026-13-01'), null);
assert_eq('valid_iso_date invalide (format)', valid_iso_date('28/11/2026'), null);

assert_eq('clean_int entier formaté', clean_int('250 000 F'), 250000);
assert_eq('clean_int null autorisé', clean_int('', true), null);
assert_eq('clean_int null non autorisé', clean_int('', false), 0);
assert_eq('clean_str trim + coupe', clean_str('  Bonjour  ', 4), 'Bonj');

// 2. Vérification du schéma SQL
$schema = file_get_contents(__DIR__ . '/../database/schema.sql');
assert_eq('schema.sql présent', $schema !== false && strlen($schema) > 500, true);
foreach (['users', 'tetes_de_pont', 'pdvs', 'operations', 'clotures', 'user_tokens'] as $tbl) {
    assert_eq("Table {$tbl} dans schema.sql", str_contains((string) $schema, "CREATE TABLE IF NOT EXISTS {$tbl}"), true);
}

// 3. Vérification des fichiers PWA essentiels
$requiredFiles = [
    '.htaccess',
    'index.html',
    'manifest.webmanifest',
    'sw.js',
    'icons/icon.svg',
    'css/app.css',
    'js/app.js',
    'js/api.js',
    'js/calc.js',
    'js/db.js',
    'js/sync.js',
    'js/xlsx-reader.js',
    'js/reconcile.js',
    'js/settings.js',
    'api/index.php',
    'api/config.example.php',
];
foreach ($requiredFiles as $rel) {
    assert_eq("Fichier {$rel} présent", is_file(__DIR__ . '/../' . $rel), true);
}

if ($failures > 0) {
    fwrite(STDERR, "\n{$failures} vérification(s) en échec.\n");
    exit(1);
}

echo "\nToutes les vérifications PHP ont réussi.\n";
