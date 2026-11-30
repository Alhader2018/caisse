<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Models\AuditLog;
use App\Support\Sauvegardes;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Artisan;

/** Paramètres → Sauvegardes (administrateur) : liste, sauvegarde immédiate, téléchargement. */
class SauvegardeController extends Controller
{
    public function index()
    {
        $liste = Sauvegardes::liste();
        $derniere = $liste[0] ?? null;

        return view('admin.sauvegardes', [
            'liste'    => $liste,
            'derniere' => $derniere,
            'enRetard' => !$derniere || $derniere['date']->lt(now()->subHours(26)),
            'cron'     => '* * * * * cd ' . base_path() . ' && php artisan schedule:run >> /dev/null 2>&1',
        ]);
    }

    public function store()
    {
        @set_time_limit(900);
        $code = Artisan::call('caisse:sauvegarde');
        $sortie = trim(Artisan::output());

        return redirect()->route('admin.sauvegardes')
            ->with($code === 0 ? 'success' : 'error', $sortie !== '' ? $sortie : ($code === 0 ? 'Sauvegarde créée.' : 'Sauvegarde impossible.'));
    }

    public function download(Request $request, string $nom)
    {
        $path = Sauvegardes::chemin($nom);
        abort_unless($path, 404);
        AuditLog::record($request->user(), 'backup.download', 'sauvegarde', $nom, "Téléchargement de la sauvegarde {$nom}");

        return response()->download($path, $nom, ['Content-Type' => 'application/gzip']);
    }
}
