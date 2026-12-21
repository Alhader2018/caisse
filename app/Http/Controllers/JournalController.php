<?php

namespace App\Http\Controllers;

use App\Models\Operation;
use App\Services\CaisseService;
use App\Support\Caisse;
use App\Support\Context;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\StreamedResponse;

class JournalController extends Controller
{
    public function index(Request $request, CaisseService $caisse)
    {
        $user = $request->user();
        $tdp = Context::tdp($user);
        $journee = Context::journee($user);
        $sessionReportee = false;
        // Sans dates choisies : si la session de la veille est restée ouverte, on montre ses opérations
        if (!$request->filled('from') || $user->isAgent()) {
            [$journee, , $sessionReportee] = $caisse->effectiveJournee($tdp?->id, $journee);
        }

        $from = $request->query('from') ?: $journee;
        $to = $request->query('to') ?: $from;
        if (!preg_match('/^\d{4}-\d{2}-\d{2}$/', $from) || !preg_match('/^\d{4}-\d{2}-\d{2}$/', $to) || $from > $to) {
            $from = $to = $journee;
        }
        if ($user->isAgent()) {
            $from = $to = $journee;
        }
        $statut = (string) $request->query('statut', 'all');
        $q = trim((string) $request->query('q', ''));
        $hFrom = (string) $request->query('h_from', '');
        $hTo = (string) $request->query('h_to', '');

        $base = Operation::with(['session', 'pdv', 'createdBy', 'validatedBy', 'liee.teteDePont'])
            ->where('tete_de_pont_id', $tdp?->id ?? 0)
            ->whereDate('journee', '>=', $from)->whereDate('journee', '<=', $to);
        // Un commercial ne voit que ses propres saisies
        if ($user->isCommercial()) {
            $base->where('created_by', $user->id);
        }
        if ($hFrom !== '') {
            $base->where('heure', '>=', $hFrom);
        }
        if ($hTo !== '') {
            $base->where('heure', '<=', $hTo);
        }

        $all = $base->orderBy('journee')->orderBy('heure')->orderBy('id')->limit(5000)->get();
        if ($q !== '') {
            $needle = mb_strtolower($q);
            $all = $all->filter(function (Operation $o) use ($needle) {
                $hay = mb_strtolower(implode(' ', [
                    $o->heure, $o->fullLabel(), $o->reglementLabel(), $o->pdv_numero, $o->pdv?->responsable,
                    $o->compte_libelle, $o->reference_op, $o->commentaire, (string) $o->montant,
                ]));
                return str_contains($hay, $needle);
            })->values();
        }
        $counts = [
            'all' => $all->count(),
            'en_attente' => $all->where('statut', 'en_attente')->count(),
            'validee' => $all->where('statut', 'validee')->count(),
            'annulee' => $all->where('statut', 'annulee')->count(),
        ];
        $rows = $statut === 'all' ? $all : $all->where('statut', $statut)->values();

        if ($request->query('export') === 'csv') {
            return $this->csv($rows, $tdp?->code ?? 'tdp', $from, $to);
        }

        $sessionReportee = $sessionReportee && $from === $journee && $to === $journee;

        return view('journal.index', compact('tdp', 'rows', 'counts', 'from', 'to', 'statut', 'q', 'hFrom', 'hTo', 'sessionReportee'));
    }

    private function csv($rows, string $code, string $from, string $to): StreamedResponse
    {
        $name = "journal_{$code}_{$from}" . ($from !== $to ? "_{$to}" : '') . '.csv';
        return response()->streamDownload(function () use ($rows) {
            $out = fopen('php://output', 'w');
            fwrite($out, "\xEF\xBB\xBF");
            Caisse::csv($out, ['Date', 'Heure', 'Statut', 'Opération', 'Règlement', 'PDV / compte', 'Responsable', 'Montant', 'Référence', 'Commentaire', 'Saisi par', 'Validé par', 'Motif annulation']);
            foreach ($rows as $o) {
                Caisse::csv($out, [
                    $o->journeeIso(), $o->heure, Caisse::OP_STATUTS[$o->statut]['label'] ?? $o->statut, $o->fullLabel(),
                    $o->reglementLabel(), $o->pdv_numero ?: $o->compte_libelle, $o->pdv?->responsable, $o->montant,
                    $o->reference_op, $o->commentaire, $o->createdBy?->nom, $o->validatedBy?->nom, $o->motif_annulation,
                ]);
            }
            fclose($out);
        }, $name, ['Content-Type' => 'text/csv; charset=UTF-8']);
    }
}
