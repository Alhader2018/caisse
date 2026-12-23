<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Models\AuditLog;
use App\Models\Pdv;
use App\Support\Caisse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

class PdvController extends Controller
{
    public function index(Request $request)
    {
        $q = trim((string) $request->query('q', ''));
        $query = Pdv::with('commercial')->orderBy('numero');
        if ($q !== '') {
            $digits = Caisse::digits($q, 20);
            $query->where(function ($w) use ($q, $digits) {
                $w->whereRaw('LOWER(responsable) LIKE ?', ['%' . mb_strtolower($q) . '%'])
                    ->orWhere('telephone', 'like', "%{$q}%");
                if ($digits !== '') {
                    $w->orWhere('numero', 'like', "%{$digits}%");
                }
            });
        }
        $pdvs = $query->paginate(50)->withQueryString();
        $editing = $request->filled('edit') ? Pdv::find(Caisse::digits($request->query('edit'))) : null;
        return view('admin.pdvs', ['pdvs' => $pdvs, 'q' => $q, 'editing' => $editing, 'total' => Pdv::count()]);
    }

    public function store(Request $request)
    {
        $data = $request->validate([
            'numero' => ['required', 'string'],
            'responsable' => ['nullable', 'string', 'max:160'],
            'telephone' => ['nullable', 'string', 'max:40'],
            'notes' => ['nullable', 'string', 'max:1000'],
        ]);
        $numero = Caisse::digits($data['numero'], 20);
        if (strlen($numero) !== 8) {
            return back()->withInput()->with('error', 'Le numéro du PDV doit contenir exactement 8 chiffres.');
        }
        $pdv = Pdv::updateOrCreate(['numero' => $numero], [
            'responsable' => trim((string) ($data['responsable'] ?? '')),
            'telephone' => trim((string) ($data['telephone'] ?? '')),
            'notes' => trim((string) ($data['notes'] ?? '')) ?: null,
            'actif' => $request->boolean('actif', true),
        ]);
        AuditLog::record($request->user(), 'pdv.save', 'pdv', $numero, "PDV {$numero}" . ($pdv->responsable ? " ({$pdv->responsable})" : ''));
        return redirect()->route('admin.pdvs')->with('success', 'PDV ' . Caisse::formatPdv($numero) . ' enregistré.');
    }

    /**
     * Import en masse (lignes lues dans le navigateur depuis un fichier Excel/CSV).
     * Un champ vide n'écrase jamais une valeur existante.
     */
    public function import(Request $request)
    {
        $items = $request->input('items');
        if (!is_array($items) || $items === []) {
            return response()->json(['ok' => false, 'error' => 'Aucun PDV à importer.'], 422);
        }
        if (count($items) > 5000) {
            return response()->json(['ok' => false, 'error' => 'Import limité à 5 000 PDV par fichier.'], 422);
        }
        $count = 0;
        $skipped = 0;
        DB::transaction(function () use ($items, &$count, &$skipped) {
            foreach ($items as $it) {
                $num = Caisse::digits(is_array($it) ? ($it['numero'] ?? '') : '', 20);
                if (strlen($num) !== 8) {
                    $skipped++;
                    continue;
                }
                $resp = mb_substr(trim((string) ($it['responsable'] ?? '')), 0, 160);
                $tel = mb_substr(trim((string) ($it['telephone'] ?? '')), 0, 40);
                // Type du fichier de rattachement (RNS, RS, kiosque) : gardé s'il est absent du fichier
                $type = Caisse::typePdv($it['type'] ?? null);
                $pdv = Pdv::find($num);
                if ($pdv) {
                    $pdv->update(array_filter(['responsable' => $resp, 'telephone' => $tel, 'type' => $type ?? ''], fn ($v) => $v !== '') + ['actif' => true]);
                } else {
                    Pdv::create(['numero' => $num, 'responsable' => $resp, 'telephone' => $tel, 'type' => $type, 'actif' => true]);
                }
                $count++;
            }
        });
        AuditLog::record($request->user(), 'pdv.import', 'pdv', 'import', "Import de {$count} PDV ({$skipped} ignoré(s))", ['count' => $count, 'skipped' => $skipped]);
        return response()->json(['ok' => true, 'imported' => $count, 'skipped' => $skipped]);
    }

    /** Annuaire léger pour l'aide à la saisie : { "76000001": "Nom", ... } */
    public function lookup()
    {
        // Les numéros des têtes de pont sont reconnus (achat / retour d'UV avec une autre tête de pont)
        $tdps = \App\Models\TeteDePont::where('actif', true)->whereNotNull('numero')->pluck('nom', 'numero')
            ->mapWithKeys(fn ($nom, $numero) => [$numero => 'Tête de pont ' . $nom]);
        return response()->json($tdps->union(Pdv::where('actif', true)->pluck('responsable', 'numero')));
    }
}
