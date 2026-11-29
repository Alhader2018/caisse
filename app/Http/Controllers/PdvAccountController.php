<?php

namespace App\Http\Controllers;

use App\Models\Pdv;
use App\Services\ReportService;
use App\Support\Caisse;
use App\Support\Context;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;

class PdvAccountController extends Controller
{
    /**
     * Périmètre : tout l'historique (par défaut) ou période précise de 62 jours maximum.
     *
     * @return array{0:?string,1:?string,2:bool,3:?string} [from, to, allHistory, error]
     */
    private function period(Request $request): array
    {
        $journee = Context::journee($request->user());
        if ($request->query('perimetre') !== 'range') {
            return [null, null, true, null];
        }
        $to = (string) $request->query('to', $journee);
        $from = (string) $request->query('from', Carbon::parse($to)->subDays(29)->toDateString());
        if (!preg_match('/^\d{4}-\d{2}-\d{2}$/', $from) || !preg_match('/^\d{4}-\d{2}-\d{2}$/', $to)) {
            return [$journee, $journee, false, 'Dates invalides.'];
        }
        if ($from > $to) {
            return [$from, $to, false, 'La date de début doit être antérieure ou égale à la date de fin.'];
        }
        if (Carbon::parse($from)->diffInDays(Carbon::parse($to)) + 1 > 62) {
            return [$from, $to, false, 'La période ne peut pas dépasser 62 jours (choisissez « Tout l’historique » au-delà).'];
        }
        return [$from, $to, false, null];
    }

    private function scopeTdpId(Request $request): ?int
    {
        $user = $request->user();
        if ($user->isScoped()) {
            return (int) $user->tete_de_pont_id;
        }
        return $request->query('tdp') === 'courante' ? Context::tdpId($user) : null;
    }

    public function index(Request $request, ReportService $reports)
    {
        [$from, $to, $all, $error] = $this->period($request);
        $tdpId = $this->scopeTdpId($request);
        $data = $error ? ['rows' => [], 'totals' => array_fill_keys(['total_debt', 'debtors_count', 'unreturned_count', 'unreturned_amount', 'overdue_count'], 0)] : $reports->pdvAccounts($tdpId, $from, $to);

        $allRows = collect($data['rows']);
        $q = mb_strtolower(trim((string) $request->query('q', '')));
        if ($q !== '') {
            $allRows = $allRows->filter(fn ($r) => str_contains(mb_strtolower($r['pdv'] . ' ' . $r['responsable'] . ' ' . $r['telephone'] . ' ' . $r['tdp_names']), $q))->values();
        }
        $sets = [
            'debtors' => $allRows->filter(fn ($r) => $r['reste_du'] > 0)->values(),
            'unreturned' => $allRows->filter(fn ($r) => $r['reste_du'] > 0 && $r['never_returned'])->values(),
            'overdue' => $allRows->filter(fn ($r) => $r['reste_du'] > 0 && $r['days_overdue'] >= 3)->values(),
            'all' => $allRows,
        ];
        $filtre = array_key_exists($request->query('filtre'), $sets) ? $request->query('filtre') : 'debtors';
        $rows = $sets[$filtre];

        if ($request->query('export') === 'csv') {
            $rowsCsv = $request->query('csv') === 'impayes' ? $sets['debtors'] : $allRows;
            $name = ($request->query('csv') === 'impayes' ? 'impayes_pdv_' : 'comptes_pdv_') . ($all ? 'historique' : "{$from}_{$to}") . '.csv';
            return response()->streamDownload(function () use ($rowsCsv) {
                $out = fopen('php://output', 'w');
                fwrite($out, "\xEF\xBB\xBF");
                fputcsv($out, ['PDV', 'Responsable', 'Téléphone', 'Têtes de pont', 'UV reçues', 'Annulé', 'Payé espèces', 'Payé en UV', 'Reste dû', 'Dernier crédit', 'Dernier retour', 'Jours de retard', 'Non retourné'], ';');
                foreach ($rowsCsv as $r) {
                    fputcsv($out, [$r['pdv'], $r['responsable'], $r['telephone'], $r['tdp_names'], $r['uv_recues'], $r['annule'], $r['paye_especes'], $r['paye_uv'], $r['reste_du'], $r['last_credit_date'], $r['last_retour_date'], $r['days_overdue'], $r['never_returned'] ? 'oui' : 'non'], ';');
                }
                fclose($out);
            }, $name, ['Content-Type' => 'text/csv; charset=UTF-8']);
        }

        return view('pdv.index', [
            'rows' => $rows, 'counts' => array_map(fn ($s) => $s->count(), $sets), 'filtre' => $filtre,
            'totals' => $data['totals'], 'from' => $from, 'to' => $to, 'all' => $all, 'error' => $error,
            'toutes' => $tdpId === null, 'tdp' => Context::tdp($request->user()),
        ]);
    }

    public function statement(Request $request, string $numero, ReportService $reports)
    {
        $numero = Caisse::digits($numero);
        [$from, $to, $all, $error] = $this->period($request);
        if ($error) {
            [$from, $to] = [null, null];
        }
        $tdpId = $this->scopeTdpId($request);
        $pdv = Pdv::find($numero);
        $st = $reports->pdvStatement($numero, $tdpId, $from, $to);
        $account = collect($reports->pdvAccounts($tdpId, $from, $to)['rows'])->firstWhere('pdv', $numero);
        return view('pdv.statement', compact('numero', 'pdv', 'st', 'from', 'to', 'all', 'account') + ['toutes' => $tdpId === null]);
    }
}
