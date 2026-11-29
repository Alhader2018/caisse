<?php

namespace App\Console\Commands;

use App\Models\AuditLog;
use App\Models\User;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;

/**
 * Crée (ou réinitialise) le compte administrateur de production.
 * Aucun compte de démonstration n'est créé.
 *
 *   php artisan caisse:admin admin "Prénom Nom"
 *   php artisan caisse:admin admin "Prénom Nom" --reset
 *
 * Mot de passe : généré et affiché une seule fois, ou lu dans CAISSE_ADMIN_PASSWORD.
 */
class CreateAdmin extends Command
{
    protected $signature = 'caisse:admin {username : Identifiant de connexion} {nom : Nom complet} {--reset : Réinitialise le mot de passe si le compte existe}';

    protected $description = "Crée le compte administrateur (production) et affiche son mot de passe une seule fois";

    public function handle(): int
    {
        $username = strtolower(trim((string) $this->argument('username')));
        $nom = trim((string) $this->argument('nom'));
        if (!preg_match('/^[a-z0-9._-]{3,64}$/', $username) || $nom === '') {
            $this->error("Identifiant invalide : 3 à 64 caractères (lettres minuscules, chiffres, . _ -), et nom complet requis.");
            return self::FAILURE;
        }

        try {
            DB::connection()->getPdo();
        } catch (\Throwable $e) {
            $this->error('Connexion à la base impossible.');
            $this->line('  Base : ' . config('database.default') . ' · hôte ' . config('database.connections.' . config('database.default') . '.host')
                . ' · base ' . config('database.connections.' . config('database.default') . '.database'));
            $this->line('  Cause : ' . $e->getMessage());
            $this->line("  À faire : vérifiez DB_HOST (essayez localhost), DB_DATABASE et DB_USERNAME avec le préfixe cPanel, DB_PASSWORD dans le fichier .env, puis : php artisan config:clear");
            return self::FAILURE;
        }

        $password = (string) (getenv('CAISSE_ADMIN_PASSWORD') ?: '');
        $generated = false;
        if ($password === '') {
            $alphabet = 'ABCDEFGHJKLMNPQRSTUVWXYZabcdefghijkmnpqrstuvwxyz23456789-_!';
            for ($i = 0; $i < 18; $i++) {
                $password .= $alphabet[random_int(0, strlen($alphabet) - 1)];
            }
            $generated = true;
        } elseif (strlen($password) < 10) {
            $this->error('CAISSE_ADMIN_PASSWORD doit contenir au moins 10 caractères.');
            return self::FAILURE;
        }

        $existing = User::where('username', $username)->first();
        if ($existing && !$this->option('reset')) {
            $this->error("Le compte « {$username} » existe déjà. Relancez avec --reset pour réinitialiser son mot de passe.");
            return self::FAILURE;
        }

        DB::transaction(function () use ($existing, $username, $nom, $password) {
            if ($existing) {
                $existing->update(['nom' => $nom, 'password' => $password, 'role' => 'admin', 'tete_de_pont_id' => null, 'actif' => true]);
                DB::table('sessions')->where('user_id', $existing->id)->delete();
            } else {
                User::create(['username' => $username, 'nom' => $nom, 'password' => $password, 'role' => 'admin', 'actif' => true]);
            }
            AuditLog::record(null, $existing ? 'user.admin_reset' : 'user.admin_seed', 'user', $username,
                "Compte administrateur {$username} " . ($existing ? 'réinitialisé' : 'créé') . ' en ligne de commande');
        });

        $this->info("✔ Compte administrateur « {$username} » ({$nom}) " . ($existing ? 'réinitialisé (ses sessions ont été fermées)' : 'créé') . '.');
        if ($generated) {
            $this->newLine();
            $this->line("  Mot de passe : <fg=yellow;options=bold>{$password}</>");
            $this->newLine();
            $this->line('  Notez-le maintenant : il ne sera plus jamais affiché. Changez-le après la première connexion.');
        }
        return self::SUCCESS;
    }
}
