<?php
declare(strict_types=1);

/**
 * Seed de production : crée (ou réinitialise) le compte administrateur.
 *
 * - Ligne de commande uniquement (Terminal cPanel / SSH), jamais via le navigateur.
 * - Applique d'abord database/schema.sql (idempotent) sauf avec --skip-schema.
 * - Ne crée AUCUN compte de démonstration : les autres comptes se créent ensuite
 *   dans l'application (Paramètres → Utilisateurs).
 *
 * Usage :
 *   php scripts/seed_admin.php <identifiant> "<Nom complet>" [--reset] [--skip-schema]
 *
 * Mot de passe :
 *   - par défaut, un mot de passe fort est généré et affiché UNE seule fois ;
 *   - ou fournissez-le via la variable d'environnement CAISSE_ADMIN_PASSWORD
 *     (évite qu'il apparaisse dans l'historique du terminal) :
 *       read -s CAISSE_ADMIN_PASSWORD && export CAISSE_ADMIN_PASSWORD
 *       php scripts/seed_admin.php admin "Nom Prénom"
 *
 * --reset : autorise la réinitialisation du mot de passe d'un compte existant.
 */

if (PHP_SAPI !== 'cli') {
    http_response_code(403);
    exit('Accès refusé.');
}

require_once __DIR__ . '/../api/db.php';

$args = array_slice($argv, 1);
$flags = array_values(array_filter($args, static fn(string $a): bool => str_starts_with($a, '--')));
$positional = array_values(array_filter($args, static fn(string $a): bool => !str_starts_with($a, '--')));
$reset = in_array('--reset', $flags, true);
$skipSchema = in_array('--skip-schema', $flags, true);

$username = strtolower(trim($positional[0] ?? ''));
$nom = trim($positional[1] ?? '');

if ($username === '' || $nom === '' || !preg_match('/^[a-z0-9._-]{3,64}$/', $username)) {
    fwrite(STDERR, "Usage : php scripts/seed_admin.php <identifiant> \"<Nom complet>\" [--reset] [--skip-schema]\n");
    fwrite(STDERR, "L'identifiant : 3 à 64 caractères (lettres minuscules, chiffres, . _ -).\n");
    exit(1);
}

$password = (string) (getenv('CAISSE_ADMIN_PASSWORD') ?: '');
$generated = false;
if ($password === '') {
    // 18 caractères sans caractères ambigus (0/O, 1/l/I)
    $alphabet = 'ABCDEFGHJKLMNPQRSTUVWXYZabcdefghijkmnpqrstuvwxyz23456789-_!';
    $password = '';
    for ($i = 0; $i < 18; $i++) {
        $password .= $alphabet[random_int(0, strlen($alphabet) - 1)];
    }
    $generated = true;
} elseif (strlen($password) < 10) {
    fwrite(STDERR, "CAISSE_ADMIN_PASSWORD doit contenir au moins 10 caractères.\n");
    exit(1);
}

$cfg = app_config();
if (db_driver() === 'pgsql' && ($cfg['debug'] ?? false)) {
    fwrite(STDERR, "Attention : 'debug' => true dans api/config.local.php. Passez-le à false en production.\n");
}
if (db_driver() === 'pgsql' && strlen((string) ($cfg['app_secret'] ?? '')) < 32) {
    fwrite(STDERR, "Attention : 'app_secret' absent ou trop court (min. 32 caractères) dans api/config.local.php.\n");
}

// Diagnostic détaillé de la connexion PostgreSQL (la ligne de commande peut afficher la vraie cause).
if (db_driver() === 'pgsql') {
    $d = $cfg['db'];
    if (!extension_loaded('pdo_pgsql')) {
        fwrite(STDERR, "Extension pdo_pgsql absente pour ce PHP en ligne de commande.\n"
            . "Essayez le PHP de cPanel, par ex. : /opt/cpanel/ea-php82/root/usr/bin/php scripts/seed_admin.php ...\n");
        exit(1);
    }
    if (($d['name'] ?? '') === '' || ($d['user'] ?? '') === '') {
        fwrite(STDERR, "Base non configurée : renseignez 'name' et 'user' dans api/config.local.php.\n");
        exit(1);
    }
    try {
        new PDO(
            sprintf('pgsql:host=%s;port=%s;dbname=%s;sslmode=%s', $d['host'], $d['port'], $d['name'], $d['sslmode']),
            $d['user'],
            $d['pass'],
            [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION, PDO::ATTR_TIMEOUT => 10]
        );
    } catch (PDOException $e) {
        $msg = $e->getMessage();
        fwrite(STDERR, "Connexion PostgreSQL impossible.\n");
        fwrite(STDERR, "  Hôte : {$d['host']}:{$d['port']} · Base : {$d['name']} · Utilisateur : {$d['user']}\n");
        fwrite(STDERR, "  Cause : {$msg}\n\n");
        $hint = 'Vérifiez les accès PostgreSQL dans api/config.local.php.';
        if (stripos($msg, 'password authentication failed') !== false) {
            $hint = "Mot de passe ou utilisateur incorrect. Dans cPanel, les noms ont un préfixe (ex. moncompte_utilisateur).";
        } elseif (stripos($msg, 'does not exist') !== false) {
            $hint = "Base ou utilisateur inexistant. Utilisez le nom complet avec le préfixe cPanel (ex. moncompte_caisse).";
        } elseif (stripos($msg, 'permission denied') !== false) {
            $hint = "L'utilisateur n'a pas accès à la base : cPanel → PostgreSQL Databases → « Add User to Database ».";
        } elseif (stripos($msg, 'pg_hba') !== false || stripos($msg, 'refused') !== false || stripos($msg, 'could not connect') !== false || stripos($msg, 'timeout') !== false) {
            $hint = "Le serveur refuse la connexion à cet hôte. Essayez 'host' => 'localhost' (au lieu de 127.0.0.1), ou 'sslmode' => 'disable'.";
        }
        fwrite(STDERR, "  À faire : {$hint}\n");
        exit(1);
    }
}

try {
    $pdo = db();

    if (!$skipSchema) {
        $schemaFile = db_driver() === 'sqlite' ? 'schema.sqlite.sql' : 'schema.sql';
        $sql = file_get_contents(__DIR__ . '/../database/' . $schemaFile);
        if ($sql === false) {
            throw new RuntimeException("Fichier database/{$schemaFile} introuvable.");
        }
        $pdo->exec($sql);
        echo "✔ Schéma de base appliqué ({$schemaFile}).\n";
    }

    $pdo->beginTransaction();

    $st = $pdo->prepare('SELECT id, role FROM users WHERE username = :u LIMIT 1');
    $st->execute([':u' => $username]);
    $existing = $st->fetch();

    $now = iso_utc_now();
    $hash = password_hash($password, PASSWORD_DEFAULT);

    if ($existing && !$reset) {
        $pdo->rollBack();
        fwrite(STDERR, "Le compte « {$username} » existe déjà. Relancez avec --reset pour réinitialiser son mot de passe.\n");
        exit(1);
    }

    if ($existing) {
        $upd = $pdo->prepare(
            "UPDATE users
             SET nom = :nom, password_hash = :hash, role = 'admin', tete_de_pont_id = NULL,
                 actif = :actif, updated_at = :now
             WHERE id = :id"
        );
        $upd->execute([':nom' => $nom, ':hash' => $hash, ':actif' => db_bool(true), ':now' => $now, ':id' => $existing['id']]);
        // Déconnecte tous les appareils de ce compte (anciens jetons invalidés)
        $pdo->prepare('DELETE FROM user_tokens WHERE user_id = :id')->execute([':id' => $existing['id']]);
        $action = 'réinitialisé (tous ses appareils ont été déconnectés)';
    } else {
        $ins = $pdo->prepare(
            "INSERT INTO users (username, nom, password_hash, role, tete_de_pont_id, actif, created_at, updated_at)
             VALUES (:u, :nom, :hash, 'admin', NULL, :actif, :now, :now2)"
        );
        $ins->execute([':u' => $username, ':nom' => $nom, ':hash' => $hash, ':actif' => db_bool(true), ':now' => $now, ':now2' => $now]);
        $action = 'créé';
    }

    $pdo->prepare(
        'INSERT INTO audit_logs (created_at, username, user_nom, user_role, action, entity_type, entity_id, summary, details_json)
         VALUES (:now, :u, :nom, :role, :act, :et, :eid, :sum, :det)'
    )->execute([
        ':now' => $now,
        ':u'   => 'cli',
        ':nom' => 'Seed administrateur',
        ':role' => 'system',
        ':act' => $existing ? 'user.admin_reset' : 'user.admin_seed',
        ':et'  => 'user',
        ':eid' => $username,
        ':sum' => "Compte administrateur {$username} {$action} en ligne de commande",
        ':det' => '{}',
    ]);

    $pdo->commit();
} catch (Throwable $e) {
    if (isset($pdo) && $pdo instanceof PDO && $pdo->inTransaction()) {
        $pdo->rollBack();
    }
    fwrite(STDERR, 'Erreur : ' . $e->getMessage() . "\n");
    exit(1);
}

echo "✔ Compte administrateur « {$username} » ({$nom}) {$action}.\n";
if ($generated) {
    echo "\n  Mot de passe : {$password}\n\n";
    echo "  Notez-le maintenant : il ne sera plus jamais affiché.\n";
    echo "  Changez-le après la première connexion (menu du compte).\n";
}
echo "\nÉtapes suivantes :\n";
echo "  1. Connectez-vous à l'application avec ce compte.\n";
echo "  2. Paramètres → Têtes de pont : renommez/ajoutez vos têtes de pont.\n";
echo "  3. Paramètres → Utilisateurs : créez les comptes tête de pont et agents de saisie.\n";
echo "  4. Effacez l'historique du terminal si vous y avez tapé un mot de passe : history -c\n";
