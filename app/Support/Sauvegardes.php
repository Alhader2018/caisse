<?php

namespace App\Support;

use Illuminate\Support\Carbon;

/** Fichiers de sauvegarde de la base (storage/app/sauvegardes), jamais accessibles depuis le web. */
final class Sauvegardes
{
    /** Nom accepté pour un fichier de sauvegarde (protège contre « ../ » dans les téléchargements). */
    public const MOTIF = '/^caisse_\d{8}_\d{6}\.(sql|sqlite|jsonl)\.gz$/';

    public static function dossier(): string
    {
        $dir = (string) config('caisse.sauvegarde.dossier', storage_path('app/sauvegardes'));
        if (!is_dir($dir)) {
            mkdir($dir, 0750, true);
        }
        // Filet de sécurité si le dossier storage était un jour exposé par le serveur web
        if (!is_file("{$dir}/.htaccess")) {
            file_put_contents("{$dir}/.htaccess", "Require all denied\nDeny from all\n");
        }
        return $dir;
    }

    /** @return array<int, array{nom:string, chemin:string, taille:int, date:Carbon, format:string}> du plus récent au plus ancien */
    public static function liste(): array
    {
        $out = [];
        foreach (glob(self::dossier() . '/caisse_*.gz') ?: [] as $path) {
            $name = basename($path);
            if (!preg_match(self::MOTIF, $name, $m)) {
                continue;
            }
            $out[] = [
                'nom'    => $name,
                'chemin' => $path,
                'taille' => (int) filesize($path),
                'date'   => Carbon::createFromTimestamp((int) filemtime($path)),
                'format' => ['sql' => 'PostgreSQL (pg_dump)', 'sqlite' => 'SQLite', 'jsonl' => 'Export JSON'][$m[1]],
            ];
        }
        usort($out, fn ($a, $b) => $b['date'] <=> $a['date']);
        return $out;
    }

    public static function derniere(): ?array
    {
        return self::liste()[0] ?? null;
    }

    public static function chemin(string $nom): ?string
    {
        if (!preg_match(self::MOTIF, $nom)) {
            return null;
        }
        $path = self::dossier() . '/' . $nom;
        return is_file($path) ? $path : null;
    }

    /** Supprime les sauvegardes de plus de $jours jours, en gardant toujours les 5 plus récentes. */
    public static function nettoyer(int $jours): int
    {
        $limite = now()->subDays(max(1, $jours));
        $deleted = 0;
        foreach (array_slice(self::liste(), 5) as $b) {
            if ($b['date']->lt($limite) && @unlink($b['chemin'])) {
                $deleted++;
            }
        }
        return $deleted;
    }

    public static function taille(int $octets): string
    {
        return $octets >= 1048576 ? number_format($octets / 1048576, 1, ',', ' ') . ' Mo' : number_format(max(1, $octets / 1024), 0, ',', ' ') . ' Ko';
    }
}
