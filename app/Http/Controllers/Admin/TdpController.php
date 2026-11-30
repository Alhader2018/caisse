<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Models\AuditLog;
use App\Models\TeteDePont;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;

class TdpController extends Controller
{
    public function index(Request $request)
    {
        $tdps = TeteDePont::withCount('relaisTelephones')->orderBy('nom')->get();
        $editing = $request->filled('edit') ? $tdps->firstWhere('id', (int) $request->query('edit')) : null;
        return view('admin.tdps', compact('tdps', 'editing'));
    }

    private function validated(Request $request, ?TeteDePont $tdp = null): array
    {
        $data = $request->validate([
            'code' => ['required', 'string', 'max:40', Rule::unique('tetes_de_pont', 'code')->ignore($tdp?->id)],
            'nom' => ['required', 'string', 'max:120'],
            'numero' => ['nullable', 'regex:/^\d{8}$/'],
            'sheet_name' => ['nullable', 'string', 'max:120'],
        ], [
            'code.unique' => 'Ce code est déjà utilisé.',
            'numero.regex' => 'Le numéro SIM doit contenir exactement 8 chiffres (ou rester vide).',
        ]);
        return [
            'code' => trim($data['code']),
            'nom' => trim($data['nom']),
            'numero' => (string) ($data['numero'] ?? ''),
            'sheet_name' => trim((string) ($data['sheet_name'] ?? '')) ?: trim($data['code']),
            'actif' => $request->boolean('actif', true),
        ];
    }

    public function store(Request $request)
    {
        $tdp = TeteDePont::create($this->validated($request));
        AuditLog::record($request->user(), 'tdp.create', 'tete_de_pont', $tdp->id, "Création tête de pont {$tdp->label()}", [], $tdp->id);
        return redirect()->route('admin.tdps')->with('success', "Tête de pont {$tdp->nom} créée.");
    }

    public function update(Request $request, TeteDePont $tdp)
    {
        $tdp->update($this->validated($request, $tdp));
        AuditLog::record($request->user(), 'tdp.update', 'tete_de_pont', $tdp->id, "Modification tête de pont {$tdp->label()}" . ($tdp->actif ? '' : ' (désactivée)'), [], $tdp->id);
        return redirect()->route('admin.tdps')->with('success', "Tête de pont {$tdp->nom} mise à jour.");
    }}
