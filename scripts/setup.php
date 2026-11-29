<?php
declare(strict_types=1);

/**
 * Assistant d'installation initiale (Web ou CLI).
 * - Si api/config.local.php n'existe pas encore : propose un formulaire complet
 *   pour renseigner PostgreSQL, générer api/config.local.php, créer les tables et le compte Admin.
 * - Si api/config.local.php existe déjà : exige setup_key pour relancer l'installation.
 * IMPORTANT : Supprimez ou renommez ce fichier après l'installation en production.
 */

require_once __DIR__ . '/../api/db.php';

$isCli = (PHP_SAPI === 'cli');
$localCfgPath = __DIR__ . '/../api/config.local.php';
$hasLocalConfig = is_file($localCfgPath);

if ($isCli) {
    // Mode CLI : php scripts/setup.php admin "Administrateur" "MonMotDePasse"
    $username = strtolower($argv[1] ?? 'admin');
    $nom = $argv[2] ?? 'Administrateur';
    $password = $argv[3] ?? '';
    if (strlen($password) < 6) {
        fwrite(STDERR, "Usage: php scripts/setup.php <username> <nom> <password(min 6)>\n");
        exit(1);
    }
    // Aucun compte de démonstration en ligne de commande (production).
    echo run_installation(db(), $username, $nom, $password, false) . "\n";
    exit(0);
}

header('Content-Type: text/html; charset=utf-8');
$cfg = app_config();
$expectedKey = $cfg['setup_key'] ?? '';

if ($hasLocalConfig && $expectedKey === '') {
    http_response_code(403);
    echo render_page(
        'Installation déjà terminée',
        '<div class="err"><strong>Installation verrouillée :</strong> <code>api/config.local.php</code> existe déjà et <code>setup_key</code> est vide.<br><br>'
        . 'Pour ré-exécuter l’installation, renseignez temporairement une valeur <code>setup_key</code> dans <code>api/config.local.php</code> ou supprimez le fichier.</div>'
        . '<p><a class="btn-link" href="../">Retour à l’application →</a></p>'
    );
    exit;
}

$message = '';
$error = '';
$pdoPgsqlLoaded = extension_loaded('pdo_pgsql');

// Valeurs par défaut du formulaire
$form = [
    'db_host'   => (string) ($_POST['db_host'] ?? ($cfg['db']['host'] ?: '127.0.0.1')),
    'db_port'   => (string) ($_POST['db_port'] ?? ($cfg['db']['port'] ?: '5432')),
    'db_name'   => (string) ($_POST['db_name'] ?? ($cfg['db']['name'] ?: '')),
    'db_user'   => (string) ($_POST['db_user'] ?? ($cfg['db']['user'] ?: '')),
    'db_pass'   => (string) ($_POST['db_pass'] ?? ''),
    'timezone'  => (string) ($_POST['timezone'] ?? ($cfg['timezone'] ?: 'Africa/Bamako')),
    'setup_key' => (string) ($_POST['setup_key'] ?? $_GET['key'] ?? ''),
    'username'  => strtolower(clean_str($_POST['username'] ?? 'admin', 64)),
    'nom'       => clean_str($_POST['nom'] ?? 'Mamadou Diallo', 120),
    // Comptes de démonstration désactivés par défaut : ne jamais les créer en production.
    'seed_defaults' => isset($_POST['seed_defaults']),
    'default_pass'  => (string) ($_POST['default_pass'] ?? ''),
];

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $password = (string) ($_POST['password'] ?? '');

    if (!$pdoPgsqlLoaded) {
        $error = 'Extension PHP pdo_pgsql non chargée. Activez pdo_pgsql dans cPanel (Select PHP Version) ou lancez PHP avec -d extension=pdo_pgsql.';
    } elseif ($hasLocalConfig && !hash_equals($expectedKey, $form['setup_key'])) {
        $error = 'Clé d’installation (setup_key) incorrecte.';
    } elseif ($form['username'] === '' || strlen($password) < 6) {
        $error = 'Identifiant administrateur requis et mot de passe de 6 caractères minimum.';
    } else {
        try {
            if (!$hasLocalConfig) {
                if ($form['db_name'] === '' || $form['db_user'] === '') {
                    throw new RuntimeException('Nom de la base et utilisateur PostgreSQL requis.');
                }

                // 1. Tester la connexion PostgreSQL avant d'écrire config.local.php
                $dsn = sprintf(
                    'pgsql:host=%s;port=%s;dbname=%s;sslmode=prefer',
                    $form['db_host'],
                    $form['db_port'],
                    $form['db_name']
                );
                $pdo = new PDO($dsn, $form['db_user'], $form['db_pass'], [
                    PDO::ATTR_ERRMODE            => PDO::ERRMODE_EXCEPTION,
                    PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
                    PDO::ATTR_EMULATE_PREPARES   => false,
                ]);
                $pdo->exec("SET TIME ZONE 'UTC'");

                // 2. Exécuter le schéma et créer le compte Admin (+ comptes par défaut)
                $result = run_installation(
                    $pdo,
                    $form['username'],
                    $form['nom'],
                    $password,
                    $form['seed_defaults'],
                    $form['default_pass']
                );

                // 3. Générer api/config.local.php avec une clé secrète aléatoire
                $secret = bin2hex(random_bytes(32));
                $export = var_export([
                    'db' => [
                        'host'    => $form['db_host'],
                        'port'    => $form['db_port'],
                        'name'    => $form['db_name'],
                        'user'    => $form['db_user'],
                        'pass'    => $form['db_pass'],
                        'sslmode' => 'prefer',
                    ],
                    'app_secret'     => $secret,
                    'token_ttl_days' => 30,
                    'timezone'       => $form['timezone'] ?: 'Africa/Bamako',
                    'debug'          => false,
                    'setup_key'      => '', // Verrouille setup.php automatiquement après succès
                ], true);

                $phpCode = "<?php\ndeclare(strict_types=1);\n\nreturn {$export};\n";
                if (file_put_contents($localCfgPath, $phpCode) === false) {
                    throw new RuntimeException('Base créée, mais impossible d’écrire api/config.local.php (vérifiez les permissions du dossier api/).');
                }
                $hasLocalConfig = true;
                $message = $result . ' Fichier api/config.local.php généré automatiquement.';
            } else {
                $message = run_installation(
                    db(),
                    $form['username'],
                    $form['nom'],
                    $password,
                    $form['seed_defaults'],
                    $form['default_pass']
                );
            }
        } catch (Throwable $e) {
            $error = 'Erreur : ' . $e->getMessage();
        }
    }
}

$h = static fn(string $v): string => htmlspecialchars($v, ENT_QUOTES, 'UTF-8');

$body = '';
if (!$pdoPgsqlLoaded) {
    $body .= '<div class="warn"><strong>Attention :</strong> l’extension PHP <code>pdo_pgsql</code> n’est pas encore active sur ce serveur PHP. Activez-la avant de lancer l’installation.</div>';
}
if ($message !== '') {
    $body .= '<div class="ok">' . $h($message)
        . '<br><br><strong>Sécurité :</strong> supprimez maintenant <code>scripts/setup.php</code> en production, puis '
        . '<a href="../"><strong>ouvrez l’application →</strong></a></div>';
}
if ($error !== '') {
    $body .= '<div class="err">' . $h($error) . '</div>';
}

if ($message === '') {
    $body .= '<form method="post">';
    if (!$hasLocalConfig) {
        $body .= '<p class="sub">Renseignez vos identifiants <strong>PostgreSQL</strong> (cPanel ou local) : cet assistant va créer <code>api/config.local.php</code>, installer les tables et créer votre compte Administrateur.</p>'
            . '<div class="grid2">'
            . '<div><label>Hôte PostgreSQL</label><input name="db_host" value="' . $h($form['db_host']) . '" required></div>'
            . '<div><label>Port</label><input name="db_port" value="' . $h($form['db_port']) . '" required></div>'
            . '</div>'
            . '<label>Nom de la base PostgreSQL</label><input name="db_name" value="' . $h($form['db_name']) . '" placeholder="ex. cpaneluser_caisse_uv" required>'
            . '<div class="grid2">'
            . '<div><label>Utilisateur PostgreSQL</label><input name="db_user" value="' . $h($form['db_user']) . '" placeholder="ex. postgres ou cpaneluser_db" required></div>'
            . '<div><label>Mot de passe PostgreSQL</label><input type="password" name="db_pass" value="' . $h($form['db_pass']) . '"></div>'
            . '</div>'
            . '<label>Fuseau horaire</label><input name="timezone" value="' . $h($form['timezone']) . '">'
            . '<hr>';
    } else {
        $body .= '<label>Clé d’installation (setup_key de api/config.local.php)</label>'
            . '<input name="setup_key" value="' . $h($form['setup_key']) . '" required>';
    }

    $body .= '<div class="grid2">'
        . '<div><label>Identifiant administrateur</label><input name="username" value="' . $h($form['username']) . '" required></div>'
        . '<div><label>Nom complet</label><input name="nom" value="' . $h($form['nom']) . '" required></div>'
        . '</div>'
        . '<label>Mot de passe administrateur (min. 6 caractères)</label>'
        . '<input type="password" name="password" minlength="6" required>'
        . '<hr>'
        . '<label style="display:flex;align-items:center;gap:8px;cursor:pointer">'
        . '<input type="checkbox" name="seed_defaults" value="1" style="width:auto"' . ($form['seed_defaults'] ? ' checked' : '') . '>'
        . 'Créer aussi les comptes de démonstration (tdp, tdp2, agent, agent2) — test uniquement, pas en production'
        . '</label>'
        . '<label>Mot de passe provisoire des comptes par défaut</label>'
        . '<input type="text" name="default_pass" value="' . $h($form['default_pass']) . '" minlength="6">'
        . '<button type="submit">Installer PostgreSQL et créer les comptes</button>'
        . '</form>'
        . '<p class="sub" style="margin-top:14px;text-align:center">Pas encore de base PostgreSQL ? <a href="../">Tester l’application en mode hors ligne local →</a></p>';
}

echo render_page('Installation — Caisse UV de la tête de pont', $body);

function run_installation(
    PDO $pdo,
    string $username,
    string $nom,
    string $password,
    bool $seedDefaults = false,
    string $defaultPass = ''
): string {
    $schemaPath = __DIR__ . '/../database/schema.sql';
    $sql = file_get_contents($schemaPath);
    if ($sql === false) {
        throw new RuntimeException('Fichier database/schema.sql introuvable.');
    }

    $pdo->exec($sql);

    $stmt = $pdo->prepare(
        'INSERT INTO users (username, nom, password_hash, role, actif)
         VALUES (:u, :nom, :hash, :role, TRUE)
         ON CONFLICT (username) DO UPDATE SET
            nom = EXCLUDED.nom,
            password_hash = EXCLUDED.password_hash,
            role = EXCLUDED.role,
            actif = TRUE,
            updated_at = NOW()'
    );
    $stmt->execute([
        ':u'    => $username,
        ':nom'  => $nom,
        ':hash' => password_hash($password, PASSWORD_DEFAULT),
        ':role' => 'admin',
    ]);

    $extraMsg = '';
    if ($seedDefaults && strlen($defaultPass) >= 6) {
        $defaults = [
            ['tdp',       'Oumar Traoré',     'tete_de_pont', 'tdp-principale'],
            ['tdp2',      'Fatoumata Keïta',  'tete_de_pont', 'tdp-principale'],
            ['agent',     'Seydou Coulibaly', 'agent_saisie', 'tdp-principale'],
            ['agent2',    'Aminata Sidibé',   'agent_saisie', 'tdp-principale'],
            ['consulter', 'Ibrahim Sangaré',  'consulter',    null],
        ];
        $stmtDef = $pdo->prepare(
            'INSERT INTO users (username, nom, password_hash, role, tete_de_pont_id, actif)
             VALUES (:u, :nom, :hash, :role, :tdp, TRUE)
             ON CONFLICT (username) DO NOTHING'
        );
        foreach ($defaults as [$du, $dnom, $drole, $dtdp]) {
            if ($du === $username) continue;
            $stmtDef->execute([
                ':u'    => $du,
                ':nom'  => $dnom,
                ':hash' => password_hash($defaultPass, PASSWORD_DEFAULT),
                ':role' => $drole,
                ':tdp'  => $dtdp,
            ]);
        }
        $extraMsg = ' Comptes par défaut créés : tdp, tdp2, agent, agent2, consulter.';
    }

    return "Tables PostgreSQL créées et compte administrateur « {$username} » prêt.{$extraMsg}";
}

function render_page(string $title, string $innerHtml): string
{
    $t = htmlspecialchars($title, ENT_QUOTES, 'UTF-8');
    return '<!doctype html><html lang="fr"><head><meta charset="utf-8"><meta name="viewport" content="width=device-width,initial-scale=1">'
        . "<title>{$t}</title>"
        . '<style>'
        . 'body{font-family:system-ui,-apple-system,sans-serif;max-width:560px;margin:32px auto;padding:0 16px;color:#0f172a;background:#f3f5f7}'
        . '.card{background:#fff;border:1px solid #dfe5ec;border-radius:14px;padding:26px;box-shadow:0 4px 16px rgba(15,23,42,.06)}'
        . 'h1{margin:0 0 12px;font-size:20px}'
        . '.sub{color:#526071;font-size:13px;line-height:1.45;margin:0 0 14px}'
        . '.grid2{display:grid;grid-template-columns:1fr 1fr;gap:12px}'
        . '@media(max-width:520px){.grid2{grid-template-columns:1fr}}'
        . 'label{display:block;font-weight:600;margin:10px 0 4px;font-size:13px}'
        . 'input{width:100%;padding:9px 11px;border:1px solid #c7d1dc;border-radius:8px;box-sizing:border-box;font-size:14px}'
        . 'hr{border:0;border-top:1px solid #e2e8f0;margin:16px 0 6px}'
        . 'button{margin-top:18px;width:100%;padding:11px;background:#0f766e;color:#fff;border:0;border-radius:8px;font-weight:700;font-size:15px;cursor:pointer}'
        . 'button:hover{background:#0d5f59}'
        . '.ok{background:#ecfdf5;border:1px solid #10b981;color:#065f46;padding:12px;border-radius:8px;margin-bottom:14px;font-size:14px}'
        . '.err{background:#fef2f2;border:1px solid #ef4444;color:#991b1b;padding:12px;border-radius:8px;margin-bottom:14px;font-size:14px}'
        . '.warn{background:#fffbeb;border:1px solid #f59e0b;color:#92400e;padding:12px;border-radius:8px;margin-bottom:14px;font-size:13px}'
        . 'a{color:#0f766e}'
        . '</style></head><body><div class="card">'
        . "<h1>{$t}</h1>{$innerHtml}</div></body></html>";
}
