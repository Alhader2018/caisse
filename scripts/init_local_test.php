<?php
declare(strict_types=1);

/**
 * Initialise la base SQLite de test local avec des comptes et données d'exemple.
 * Usage: php -d extension=pdo_sqlite scripts/init_local_test.php
 */

require_once __DIR__ . '/../api/db.php';

if (db_driver() !== 'sqlite') {
    fwrite(STDERR, "Ce script s'utilise uniquement quand api/config.local.php est en mode driver => 'sqlite'.\n");
    exit(1);
}

$pdo = db();
$sql = file_get_contents(__DIR__ . '/../database/schema.sqlite.sql');
$pdo->exec($sql);

// Migration douce si les tables existaient déjà sans les nouvelles colonnes
$userCols = array_column($pdo->query('PRAGMA table_info(users)')->fetchAll(), 'name');
if (!in_array('tete_de_pont_id', $userCols, true)) {
    $pdo->exec('ALTER TABLE users ADD COLUMN tete_de_pont_id TEXT NULL');
}

$tdpCols = array_column($pdo->query('PRAGMA table_info(tetes_de_pont)')->fetchAll(), 'name');
if (!in_array('numero', $tdpCols, true)) {
    $pdo->exec("ALTER TABLE tetes_de_pont ADD COLUMN numero TEXT NOT NULL DEFAULT ''");
}

$cols = array_column($pdo->query('PRAGMA table_info(operations)')->fetchAll(), 'name');
$alterCols = [
    'session_id'        => 'TEXT NULL',
    'statut'            => "TEXT NOT NULL DEFAULT 'validee'",
    'created_by_name'   => "TEXT NOT NULL DEFAULT ''",
    'validated_by'      => 'INTEGER NULL',
    'validated_by_name' => "TEXT NOT NULL DEFAULT ''",
    'validated_at'      => 'TEXT NULL',
];
foreach ($alterCols as $col => $def) {
    if (!in_array($col, $cols, true)) {
        $pdo->exec("ALTER TABLE operations ADD COLUMN {$col} {$def}");
    }
}

$sesCols = array_column($pdo->query('PRAGMA table_info(sessions)')->fetchAll(), 'name');
$sesAlterCols = [
    'previous_session_id'  => 'TEXT NULL',
    'report_ref_especes'   => 'INTEGER NULL',
    'report_ref_uv'        => 'INTEGER NULL',
    'ecart_report_especes' => 'INTEGER NULL',
    'ecart_report_uv'      => 'INTEGER NULL',
    'motif_report'         => "TEXT NOT NULL DEFAULT ''",
];
foreach ($sesAlterCols as $col => $def) {
    if (!in_array($col, $sesCols, true)) {
        $pdo->exec("ALTER TABLE sessions ADD COLUMN {$col} {$def}");
    }
}

$now = iso_utc_now();

// Comptes par défaut (noms maliens, mot de passe local : test1234)
// Chaque agent de saisie est affecté à une seule tête de pont
$pdo->exec("DELETE FROM users WHERE username = 'caissier'");
$users = [
    ['admin',     'Mamadou Diallo',    'test1234', 'admin',        null],
    ['tdp',       'Oumar Traoré',      'test1234', 'tete_de_pont', 'tdp-principale'],
    ['tdp2',      'Fatoumata Keïta',   'test1234', 'tete_de_pont', 'tdp-marche'],
    ['agent',     'Seydou Coulibaly',  'test1234', 'agent_saisie', 'tdp-principale'],
    ['agent2',    'Aminata Sidibé',    'test1234', 'agent_saisie', 'tdp-marche'],
    ['consulter', 'Ibrahim Sangaré',   'test1234', 'consulter',    null],
];
$stmtU = $pdo->prepare(
    'INSERT INTO users (username, nom, password_hash, role, tete_de_pont_id, actif, created_at, updated_at)
     VALUES (:u, :nom, :hash, :role, :tdp, 1, :now, :now)
     ON CONFLICT (username) DO UPDATE SET
        nom = EXCLUDED.nom,
        password_hash = EXCLUDED.password_hash,
        role = EXCLUDED.role,
        tete_de_pont_id = EXCLUDED.tete_de_pont_id,
        actif = 1,
        updated_at = EXCLUDED.updated_at'
);
foreach ($users as [$u, $nom, $pass, $role, $tdpId]) {
    $stmtU->execute([
        ':u'    => $u,
        ':nom'  => $nom,
        ':hash' => password_hash($pass, PASSWORD_DEFAULT),
        ':role' => $role,
        ':tdp'  => $tdpId,
        ':now'  => $now,
    ]);
}

// Têtes de pont d'exemple (avec numéros SIM pour empêcher la confusion avec un PDV)
$tdps = [
    ['tdp-principale', 'TDP-01', 'Tête de pont Principale', '77989926', '77989926'],
    ['tdp-marche', 'TDP-02', 'Tête de pont Secondaire', '77991583', '77991583'],
];
$stmtT = $pdo->prepare(
    'INSERT INTO tetes_de_pont (id, code, nom, numero, sheet_name, actif, created_at, updated_at, server_updated_at)
     VALUES (:id, :code, :nom, :num, :sheet, 1, :now, :now, :now)
     ON CONFLICT (id) DO UPDATE SET
        numero = CASE WHEN tetes_de_pont.numero = \'\' THEN EXCLUDED.numero ELSE tetes_de_pont.numero END'
);
foreach ($tdps as [$id, $code, $nom, $num, $sheet]) {
    $stmtT->execute([
        ':id'    => $id,
        ':code'  => $code,
        ':nom'   => $nom,
        ':num'   => $num,
        ':sheet' => $sheet,
        ':now'   => $now,
    ]);
}

// Quelques PDV d'exemple (8 chiffres — noms maliens)
$pdo->exec("DELETE FROM pdvs WHERE LENGTH(numero) <> 8");
$pdo->exec("DELETE FROM users WHERE username = 'testuser1'");
$pdvs = [
    ['70112233', 'Aminata Konaté', '70 11 22 33', 'Grand Marché Bamako'],
    ['75445566', 'Ibrahim Traoré', '75 44 55 66', 'Hamdallaye ACI'],
    ['77778899', 'Bakary Coulibaly', '77 77 88 99', 'Kalaban Coura'],
];
$stmtP = $pdo->prepare(
    'INSERT INTO pdvs (numero, responsable, telephone, notes, actif, created_at, updated_at, server_updated_at)
     VALUES (:num, :resp, :tel, :notes, 1, :now, :now, :now)
     ON CONFLICT (numero) DO UPDATE SET
        responsable = EXCLUDED.responsable,
        notes = EXCLUDED.notes'
);
foreach ($pdvs as [$num, $resp, $tel, $notes]) {
    $stmtP->execute([
        ':num'   => $num,
        ':resp'  => $resp,
        ':tel'   => $tel,
        ':notes' => $notes,
        ':now'   => $now,
    ]);
}

echo "Base de test local prête : database/local_test.sqlite\n";
echo "Admin           : admin  (Mamadou Diallo)   / test1234\n";
echo "Tête de pont 1  : tdp    (Oumar Traoré)     / test1234\n";
echo "Tête de pont 2  : tdp2   (Fatoumata Keïta)  / test1234\n";
echo "Agent saisie 1  : agent  (Seydou Coulibaly) / test1234\n";
echo "Agent saisie 2  : agent2 (Aminata Sidibé)   / test1234\n";
