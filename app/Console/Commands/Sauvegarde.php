<?php

namespace App\Console\Commands;

use App\Models\AuditLog;
use App\Support\Sauvegardes;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Symfony\Component\Process\Process;

/**
 * Sauvegarde complète de la base du registre, compressée, dans storage/app/sauvegardes.
 *
 *   php artisan caisse:sauvegarde
 *
 * - PostgreSQL : pg_dump (fichier .sql.gz, restaurable avec psql) ;
 * - SQLite     : copie cohérente de la base (.sqlite.gz) ;
 * - sinon, ou si pg_dump est introuvable : export JSON de toutes les tables (.jsonl.gz).
 * Les sauvegardes de plus de CAISSE_SAUVEGARDE_JOURS jours sont supprimées (les 5 plus récentes sont toujours gardées).
 */
class Sauvegarde extends Command
{
    protected $signature = 'caisse:sauvegarde {--garder= : Nombre de jours de sauvegardes à conserver}';

    protected $description = 'Sauvegarde la base de données du registre (à planifier chaque jour)';

    public function handle(): int
    {
        $dir = Sauvegardes::dossier();
        $stamp = now()->format('Ymd_His');
        $driver = DB::connection()->getDriverName();

        try {
            $file = match ($driver) {
                'pgsql'  => $this->pgDump($dir, $stamp) ?? $this->json($dir, $stamp),
                'sqlite' => $this->sqlite($dir, $stamp) ?? $this->json($dir, $stamp),
                default  => $this->json($dir, $stamp),
            };
        } catch (\Throwable $e) {
            $this->error('Sauvegarde impossible : ' . $e->getMessage());
            report($e);
            return self::FAILURE;
        }

        $size = filesize($file) ?: 0;
        if ($size < 100) {
            @unlink($file);
            $this->error('Sauvegarde vide ou incomplète : fichier supprimé.');
            return self::FAILURE;
        }

        $deleted = Sauvegardes::nettoyer((int) ($this->option('garder') ?: config('caisse.sauvegarde.garder_jours', 30)));
        $name = basename($file);
        $this->info("Sauvegarde créée : {$name} (" . Sauvegardes::taille($size) . ')' . ($deleted ? " · {$deleted} ancienne(s) supprimée(s)" : ''));
        AuditLog::record(null, 'backup.create', 'sauvegarde', $name, "Sauvegarde de la base : {$name} (" . Sauvegardes::taille($size) . ')');

        return self::SUCCESS;
    }

    /** PostgreSQL : pg_dump en SQL texte, compressé au fil de l'eau. Null si pg_dump est indisponible. */
    private function pgDump(string $dir, string $stamp): ?string
    {
        $c = config('database.connections.' . DB::getDefaultConnection());
        $file = "{$dir}/caisse_{$stamp}.sql.gz";
        $gz = gzopen($file, 'wb6');
        $process = new Process(
            [config('caisse.sauvegarde.pg_dump', 'pg_dump'), '--no-owner', '--no-acl', '--format=plain',
                '--host=' . ($c['host'] ?? 'localhost'), '--port=' . ($c['port'] ?? 5432),
                '--username=' . ($c['username'] ?? ''), '--dbname=' . ($c['database'] ?? '')],
            null,
            ['PGPASSWORD' => (string) ($c['password'] ?? ''), 'PGSSLMODE' => (string) ($c['sslmode'] ?? 'prefer')],
            null,
            900
        );
        $errors = '';
        try {
            $process->run(function ($type, $buffer) use ($gz, &$errors) {
                if ($type === Process::OUT) {
                    gzwrite($gz, $buffer);
                } else {
                    $errors .= $buffer;
                }
            });
        } catch (\Throwable $e) {
            $errors .= $e->getMessage();
        }
        gzclose($gz);

        if (!$process->isSuccessful()) {
            @unlink($file);
            $this->warn('pg_dump indisponible ou en échec (' . trim(mb_substr($errors, 0, 300)) . ') : export JSON à la place. Réglez CAISSE_PG_DUMP dans .env.');
            return null;
        }
        return $file;
    }

    /** SQLite : copie cohérente (VACUUM INTO), compressée. */
    private function sqlite(string $dir, string $stamp): ?string
    {
        $tmp = "{$dir}/caisse_{$stamp}.sqlite";
        try {
            DB::statement("VACUUM INTO '" . str_replace("'", "''", $tmp) . "'");
        } catch (\Throwable) {
            $db = (string) config('database.connections.sqlite.database');
            if (!is_file($db) || !copy($db, $tmp)) {
                return null;
            }
        }
        $file = "{$tmp}.gz";
        $in = fopen($tmp, 'rb');
        $out = gzopen($file, 'wb6');
        while (!feof($in)) {
            gzwrite($out, (string) fread($in, 1 << 20));
        }
        fclose($in);
        gzclose($out);
        @unlink($tmp);
        return $file;
    }

    /** Dernier recours : une ligne JSON par enregistrement, toutes tables métier comprises. */
    private function json(string $dir, string $stamp): string
    {
        $file = "{$dir}/caisse_{$stamp}.jsonl.gz";
        $gz = gzopen($file, 'wb6');
        $skip = ['sessions', 'cache', 'cache_locks', 'jobs', 'job_batches', 'failed_jobs'];
        $tables = array_map(fn ($t) => is_array($t) ? ($t['name'] ?? '') : (string) $t, Schema::getTables());
        foreach ($tables as $table) {
            if ($table === '' || in_array($table, $skip, true) || str_starts_with($table, 'sqlite_')) {
                continue;
            }
            gzwrite($gz, json_encode(['table' => $table, 'colonnes' => Schema::getColumnListing($table)], JSON_UNESCAPED_UNICODE) . "\n");
            foreach (DB::table($table)->cursor() as $row) {
                gzwrite($gz, json_encode(['t' => $table, 'r' => $row], JSON_UNESCAPED_UNICODE) . "\n");
            }
        }
        gzclose($gz);
        return $file;
    }
}
