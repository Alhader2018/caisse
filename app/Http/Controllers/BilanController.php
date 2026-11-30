<?php

namespace App\Http\Controllers;

use App\Models\Operation;
use App\Services\CaisseService;
use App\Services\ReportService;
use App\Support\Caisse;
use App\Support\Context;
use Illuminate\Http\Request;

class BilanController extends Controller
{
    public function index(Request $request, ReportService $reports, CaisseService $caisse)
    {
        $user = $request->user();
        $tdp = Context::tdp($user);
        $journee = Context::journee($user);
        $scope = in_array($request->query('scope'), ['caisse', 'uv', 'global'], true) ? $request->query('scope') : 'global';
        $mode = $request->query('mode') === 'detail' ? 'detail' : 'synthese';
        $periode = $request->query('periode') === 'period';
        $from = (string) $request->query('from', $journee);
        $to = (string) $request->query('to', $journee);
        $error = null;

        $openingCash = $openingUv = 0;
        $includeOpening = true;
        $sessionReportee = false;
        $session = null;
        if ($periode) {
            if (!preg_match('/^\d{4}-\d{2}-\d{2}$/', $from) || !preg_match('/^\d{4}-\d{2}-\d{2}$/', $to) || $from > $to) {
                $error = 'Période invalide : la date de début doit être antérieure ou égale à la date de fin.';
                $from = $to = $journee;
            }
            $includeOpening = false;
        } else {
            [$journee, $session, $sessionReportee] = $caisse->effectiveJournee($tdp?->id, $journee);
            $from = $to = $journee;
            $openingCash = (int) ($session?->solde_ouv_especes ?? 0);
            $openingUv = (int) ($session?->solde_ouv_uv ?? 0);
        }

        $ops = Operation::with('pdv')->where('tete_de_pont_id', $tdp?->id ?? 0)
            ->whereDate('journee', '>=', $from)->whereDate('journee', '<=', $to)->get();
        $bilan = $reports->bilan($ops, $scope, $mode, $openingCash, $openingUv, $includeOpening, $from !== $to);
        $fr = fn (string $d) => \Illuminate\Support\Carbon::parse($d)->format('d/m/Y');
        $periodText = $from === $to ? 'Journée du ' . $fr($from) : 'Période du ' . $fr($from) . ' au ' . $fr($to);

        if ($request->query('export') === 'csv') {
            return response()->streamDownload(function () use ($bilan) {
                $out = fopen('php://output', 'w');
                fwrite($out, "\xEF\xBB\xBF");
                Caisse::csv($out, ['Libellé', 'Détail', 'Crédit', 'Débit']);
                foreach ($bilan['rows'] as $r) {
                    Caisse::csv($out, [$r['libelle'], $r['sub'], $r['credit'] ?: '', $r['debit'] ?: '']);
                }
                Caisse::csv($out, ['TOTAL', '', $bilan['total_credit'], $bilan['total_debit']]);
                Caisse::csv($out, ['SOLDE', '', $bilan['solde'], '']);
                fclose($out);
            }, "bilan_{$scope}_{$from}" . ($from !== $to ? "_{$to}" : '') . '.csv', ['Content-Type' => 'text/csv; charset=UTF-8']);
        }

        $debts = $reports->pdvAccounts($user->isScoped() ? $tdp?->id : null, null, null)['totals'];

        return view('bilan.index', compact('tdp', 'scope', 'mode', 'periode', 'from', 'to', 'bilan', 'periodText', 'error', 'session', 'debts', 'sessionReportee'));
    }
}
