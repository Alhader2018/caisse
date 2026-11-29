<?php

namespace App\Support;

use App\Models\TeteDePont;
use App\Models\User;
use App\Services\CaisseService;
use Illuminate\Support\Collection;

/**
 * Contexte de travail : tête de pont et journée affichées.
 * - Tête de pont et agent : toujours leur propre tête de pont.
 * - Admin et consultation : tête de pont choisie dans la barre du haut.
 */
final class Context
{
    public static function tdps(User $user): Collection
    {
        $q = TeteDePont::where('actif', true)->orderBy('nom');
        if ($user->isScoped()) {
            $q->whereKey($user->tete_de_pont_id ?? 0);
        }
        return $q->get();
    }

    public static function tdpId(User $user): ?int
    {
        if ($user->isScoped()) {
            return $user->tete_de_pont_id ? (int) $user->tete_de_pont_id : null;
        }
        $id = (int) session('ctx_tdp_id', 0);
        if ($id > 0 && TeteDePont::whereKey($id)->exists()) {
            return $id;
        }
        $first = TeteDePont::where('actif', true)->orderBy('nom')->value('id');
        return $first ? (int) $first : null;
    }

    public static function tdp(User $user): ?TeteDePont
    {
        $id = self::tdpId($user);
        return $id ? TeteDePont::find($id) : null;
    }

    /** Journée consultée (la saisie, elle, se fait toujours sur la session ouverte). */
    public static function journee(User $user): string
    {
        if ($user->isAgent()) {
            return CaisseService::today();
        }
        $j = (string) session('ctx_journee', '');
        return preg_match('/^\d{4}-\d{2}-\d{2}$/', $j) ? $j : CaisseService::today();
    }
}
