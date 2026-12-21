<?php

namespace App\Console\Commands;

use App\Models\SessionCaisse;
use App\Models\User;
use App\Services\CaisseService;
use App\Support\Sauvegardes;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Symfony\Component\Process\Process;

/**
 * Contrôle de la mise en production (à lancer après chaque déploiement) :
 *   php artisan caisse:diagnostic
 * Code de sortie 1 si un point bloquant est trouvé.
 */
class Diagnostic extends Command
{
    protected $signature = 'caisse:diagnostic';

    protected $description = 'Vérifie la configuration de production (sécurité, base, sauvegardes, sessions)';

    private int $errors = 0;

    private int $warnings = 0;

    public function handle(CaisseService $caisse): int
    {
        $prod = app()->environment('production');
        $this->line('<options=bold>Diagnostic de la caisse UV</> — ' . now()->format('d/m/Y H:i'));
        $this->newLine();

        /* ---------- Configuration ---------- */
        $this->section('Configuration');
        $this->check($prod, 'APP_ENV=production', 'APP_ENV vaut « ' . app()->environment() . ' » : mettez APP_ENV=production', false);
        $this->check(!config('app.debug'), 'Mode débogage désactivé', 'APP_DEBUG=true : les erreurs affichent des informations sensibles. Mettez APP_DEBUG=false', !$prod);
        $this->check((string) config('app.key') !== '', 'Clé de chiffrement (APP_KEY) présente', 'APP_KEY vide : lancez php artisan key:generate');
        $https = str_starts_with((string) config('app.url'), 'https://');
        $this->check($https, 'APP_URL en HTTPS', 'APP_URL n\'est pas en https:// : activez le SSL et corrigez APP_URL', !$prod);
        $this->check(!$https || config('session.secure') !== false, 'Cookie de session sécurisé', 'SESSION_SECURE_COOKIE=false alors que le site est en HTTPS', true);
        $this->check(is_writable(storage_path()) && is_writable(base_path('bootstrap/cache')), 'Dossiers storage et bootstrap/cache accessibles en écriture', 'storage ou bootstrap/cache non inscriptible : chmod -R 775 storage bootstrap/cache');

        /* ---------- Base de données ---------- */
        $this->section('Base de données');
        try {
            DB::connection()->getPdo();
            $this->check(true, 'Connexion à la base (' . DB::connection()->getDriverName() . ') : OK', '');
        } catch (\Throwable $e) {
            $this->check(false, '', 'Connexion à la base impossible : ' . $e->getMessage());
            return $this->finish();
        }
        $ran = DB::table('migrations')->pluck('migration')->all();
        $files = array_map(fn ($f) => basename($f, '.php'), glob(database_path('migrations/*.php')) ?: []);
        $pending = array_values(array_diff($files, $ran));
        $this->check($pending === [], 'Migrations à jour', count($pending) . ' migration(s) non appliquée(s) : lancez php artisan migrate --force (' . implode(', ', $pending) . ')');

        /* ---------- Comptes ---------- */
        $this->section('Comptes utilisateurs');
        $this->check(User::where('role', 'admin')->where('actif', true)->exists(), 'Au moins un administrateur actif', 'Aucun administrateur actif : php artisan caisse:admin admin "Prénom Nom"');
        $demo = User::whereIn('username', ['admin', 'tdp', 'tdp2', 'agent', 'consulter'])->get()
            ->filter(fn (User $u) => Hash::check('test1234', $u->password))->pluck('username')->all();
        $this->check($demo === [], 'Aucun compte avec le mot de passe de démonstration', 'Comptes avec le mot de passe de démo « test1234 » : ' . implode(', ', $demo) . ' — changez-les ou désactivez-les immédiatement', !$prod);

        /* ---------- Sauvegardes ---------- */
        $this->section('Sauvegardes');
        $last = Sauvegardes::derniere();
        if (!$last) {
            $this->check(false, '', 'Aucune sauvegarde : lancez php artisan caisse:sauvegarde et ajoutez la tâche Cron « schedule:run »', !$prod);
        } else {
            $age = (int) $last['date']->diffInHours(now());
            $this->check($age <= 26, "Dernière sauvegarde il y a {$age} h ({$last['nom']})", "Dernière sauvegarde il y a {$age} h : la tâche Cron « php artisan schedule:run » ne tourne pas", true);
            $this->check($last['format'] !== 'Export JSON' || DB::connection()->getDriverName() !== 'pgsql',
                'Format de sauvegarde : ' . $last['format'], 'Sauvegarde au format JSON (pg_dump introuvable) : réglez CAISSE_PG_DUMP dans .env', true);
        }
        if (DB::connection()->getDriverName() === 'pgsql') {
            $p = new Process([config('caisse.sauvegarde.pg_dump', 'pg_dump'), '--version']);
            try {
                $p->run();
                $ok = $p->isSuccessful();
            } catch (\Throwable) {
                $ok = false;
            }
            $this->check($ok, 'pg_dump disponible : ' . trim($p->getOutput()), 'pg_dump introuvable : indiquez son chemin dans CAISSE_PG_DUMP', true);
        }

        /* ---------- Sessions de caisse ---------- */
        $this->section('Sessions de caisse');
        $stale = SessionCaisse::where('statut', 'ouverte')->with('teteDePont')->get()->filter(fn ($s) => $caisse->isStale($s) && !$s->especesCloturees()); // espèces clôturées : fermée à la prochaine ouverture
        $this->check($stale->isEmpty(), 'Aucune session de la veille restée ouverte',
            'Session(s) non clôturée(s), saisie bloquée : ' . $stale->map(fn ($s) => ($s->teteDePont?->nom ?? '#' . $s->tete_de_pont_id) . ' (' . $s->journeeIso() . ')')->implode(', '), true);

        return $this->finish();
    }

    private function section(string $title): void
    {
        $this->line("<fg=cyan>{$title}</>");
    }

    private function check(bool $ok, string $okText, string $koText, bool $warnOnly = false): void
    {
        if ($ok) {
            $this->line("  <fg=green>✓</> {$okText}");
        } elseif ($warnOnly) {
            $this->warnings++;
            $this->line("  <fg=yellow>⚠</> {$koText}");
        } else {
            $this->errors++;
            $this->line("  <fg=red>✗</> {$koText}");
        }
    }

    private function finish(): int
    {
        $this->newLine();
        if ($this->errors) {
            $this->error("{$this->errors} point(s) bloquant(s), {$this->warnings} avertissement(s).");
            return self::FAILURE;
        }
        $this->info($this->warnings ? "Aucun point bloquant, {$this->warnings} avertissement(s)." : 'Tout est en ordre.');
        return self::SUCCESS;
    }
}
