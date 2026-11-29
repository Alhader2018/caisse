<?php

namespace App\Http\Controllers;

use App\Exceptions\CaisseException;
use App\Models\AuditLog;
use App\Models\Operation;
use App\Models\Reclamation;
use App\Support\Caisse;
use App\Support\Context;
use Illuminate\Http\Request;
use Illuminate\Support\Str;

class ReclamationController extends Controller
{
    public function index(Request $request)
    {
        $user = $request->user();
        $tdp = Context::tdp($user);
        $filtre = (string) $request->query('filtre', 'actives');

        $q = Reclamation::with(['createdBy', 'resolvedBy'])->where('tete_de_pont_id', $tdp?->id ?? 0)->orderByDesc('journee')->orderByDesc('id');
        $all = $q->limit(1000)->get();
        $active = $all->filter->isActive();
        $list = match ($filtre) {
            'toutes' => $all,
            'resolues' => $all->reject->isActive(),
            default => $active,
        };
        $search = mb_strtolower(trim((string) $request->query('q', '')));
        if ($search !== '') {
            $list = $list->filter(fn ($r) => str_contains(mb_strtolower(implode(' ', [
                $r->numero_dossier, $r->pdv_numero, $r->contact_nom, Caisse::REC_CATEGORIES[$r->categorie] ?? '', $r->reference_op, $r->description, $r->resolution_note,
            ])), $search));
        }
        $list = $list->values();

        if ($request->query('export') === 'csv') {
            return response()->streamDownload(function () use ($list) {
                $out = fopen('php://output', 'w');
                fwrite($out, "\xEF\xBB\xBF");
                fputcsv($out, ['Dossier', 'Date', 'PDV', 'Contact', 'Catégorie', 'Montant déclaré', 'Montant opérateur', 'Écart', 'Référence', 'Statut', 'Description', 'Résolution'], ';');
                foreach ($list as $r) {
                    fputcsv($out, [$r->numero_dossier, $r->journee->format('Y-m-d'), $r->pdv_numero, $r->contact_nom, Caisse::REC_CATEGORIES[$r->categorie] ?? $r->categorie,
                        $r->montant_declare, $r->montant_operateur, $r->ecart, $r->reference_op, Caisse::REC_STATUTS[$r->statut]['label'] ?? $r->statut, $r->description, $r->resolution_note], ';');
                }
                fclose($out);
            }, 'reclamations.csv', ['Content-Type' => 'text/csv; charset=UTF-8']);
        }

        $editing = $request->filled('edit') ? $all->firstWhere('id', (int) $request->query('edit')) : null;
        $prefill = [
            'operation_id' => $request->query('operation_id'),
            'pdv_numero' => Caisse::digits($request->query('pdv')),
            'contact_nom' => (string) $request->query('contact', ''),
            'categorie' => (string) $request->query('categorie', 'retour_non_confirme'),
            'montant_declare' => Caisse::parseMontant($request->query('declare')),
            'montant_operateur' => Caisse::parseMontant($request->query('operateur')),
            'reference_op' => (string) $request->query('ref', ''),
            'description' => (string) $request->query('description', ''),
        ];

        return view('reclamations.index', [
            'tdp' => $tdp, 'list' => $list, 'filtre' => $filtre, 'editing' => $editing, 'prefill' => $prefill,
            'activeCount' => $active->count(), 'activeEcart' => $active->sum(fn ($r) => abs($r->ecart)),
            'canEdit' => $user->canManage(),
        ]);
    }

    private function fields(Request $request): array
    {
        $data = $request->validate([
            'pdv_numero' => ['nullable', 'string', 'max:20'],
            'contact_nom' => ['nullable', 'string', 'max:160'],
            'categorie' => ['required', 'in:' . implode(',', array_keys(Caisse::REC_CATEGORIES))],
            'montant_declare' => ['nullable', 'string', 'max:20'],
            'montant_operateur' => ['nullable', 'string', 'max:20'],
            'reference_op' => ['nullable', 'string', 'max:120'],
            'description' => ['nullable', 'string', 'max:2000'],
            'operation_id' => ['nullable', 'integer'],
        ]);
        $dec = Caisse::parseMontant($data['montant_declare'] ?? null) ?? 0;
        $opr = Caisse::parseMontant($data['montant_operateur'] ?? null) ?? 0;
        return [
            'pdv_numero' => Caisse::digits($data['pdv_numero'] ?? ''),
            'contact_nom' => trim((string) ($data['contact_nom'] ?? '')),
            'categorie' => $data['categorie'],
            'montant_declare' => $dec,
            'montant_operateur' => $opr,
            'ecart' => $dec - $opr,
            'reference_op' => trim((string) ($data['reference_op'] ?? '')),
            'description' => trim((string) ($data['description'] ?? '')) ?: null,
        ];
    }

    public function store(Request $request)
    {
        $user = $request->user();
        $tdp = Context::tdp($user);
        if (!$tdp) {
            throw new CaisseException('Aucune tête de pont sélectionnée.');
        }
        $f = $this->fields($request);
        $opId = (int) $request->input('operation_id');
        $op = $opId ? Operation::where('tete_de_pont_id', $tdp->id)->find($opId) : null;
        $journee = Context::journee($user);

        $statut = (string) $request->input('statut', 'ouverte');
        if (!isset(Caisse::REC_STATUTS[$statut])) {
            $statut = 'ouverte';
        }
        $closing = in_array($statut, ['resolue', 'rejetee'], true);
        $note = trim((string) $request->input('resolution_note', ''));
        if ($closing && mb_strlen($note) < 3) {
            throw new CaisseException('Indiquez la note de résolution pour une réclamation résolue ou rejetée.');
        }

        $rec = Reclamation::create($f + [
            'numero_dossier' => 'REC-' . str_replace('-', '', $journee) . '-' . strtoupper(Str::random(4)),
            'tete_de_pont_id' => $tdp->id,
            'journee' => $op?->journeeIso() ?? $journee,
            'operation_id' => $op?->id,
            'statut' => $statut,
            'resolution_note' => $note !== '' ? $note : null,
            'resolved_by' => $closing ? $user->id : null,
            'resolved_at' => $closing ? now() : null,
            'created_by' => $user->id,
        ]);
        AuditLog::record($user, 'reclamation.create', 'reclamation', $rec->id,
            "Réclamation {$rec->numero_dossier} ({$rec->categorie}) · PDV " . ($rec->pdv_numero ?: '—') . ' · Écart ' . Caisse::formatF($rec->ecart, true), [], $tdp->id);

        return redirect()->route('reclamations')->with('success', "Réclamation {$rec->numero_dossier} enregistrée.");
    }

    public function update(Request $request, Reclamation $reclamation)
    {
        $user = $request->user();
        abort_unless($user->canAccessTdp((int) $reclamation->tete_de_pont_id), 403);

        $statut = (string) $request->input('statut', $reclamation->statut);
        if (!isset(Caisse::REC_STATUTS[$statut])) {
            throw new CaisseException('Statut invalide.');
        }
        $f = $request->has('categorie') ? $this->fields($request) : [];
        $closing = in_array($statut, ['resolue', 'rejetee'], true);
        $note = trim((string) $request->input('resolution_note', $reclamation->resolution_note ?? ''));
        if ($closing && mb_strlen($note) < 3) {
            throw new CaisseException('Indiquez la note de résolution avant de clôturer la réclamation.');
        }

        $reclamation->update($f + [
            'statut' => $statut,
            'resolution_note' => $note !== '' ? $note : null,
            'resolved_by' => $closing ? $user->id : null,
            'resolved_at' => $closing ? ($reclamation->resolved_at ?? now()) : null,
        ]);
        AuditLog::record($user, $closing ? 'reclamation.resolve' : 'reclamation.update', 'reclamation', $reclamation->id,
            "Réclamation {$reclamation->numero_dossier} → " . (Caisse::REC_STATUTS[$statut]['label'] ?? $statut), [], (int) $reclamation->tete_de_pont_id);

        return redirect()->route('reclamations')->with('success', "Réclamation {$reclamation->numero_dossier} mise à jour.");
    }

    public function fiche(Request $request, Reclamation $reclamation)
    {
        abort_unless($request->user()->canAccessTdp((int) $reclamation->tete_de_pont_id), 403);
        $reclamation->load(['teteDePont', 'createdBy', 'resolvedBy', 'operation']);
        return view('reclamations.fiche', ['r' => $reclamation]);
    }
}
