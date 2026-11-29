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
    /** @return array{0:?string,1:?string,2:bool,3:?string} [from, to, allHistory, error] */
    private function period(Request $request): array
    {
        $journee = Context::journee($request->user());
        if ($request->boolean('all')) {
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
            return [$from, $to, false, 'La période ne peut pas dépasser 62 jours (cochez « Tout l’historique » au-delà).'];
        }
        return [$from, $to, false, null];
    }

    private function scopeTdpId(Request $request): ?int
    {
        $user = $request->user();
        if ($user->isScoped()) {
            return (int) $user->tete_de_pont_id;
        }
        return $request->boolean('toutes') ? null : Context::tdpId($user);
    }

    public function index(Request $request, ReportService $reports)
    {
        [$from, $to, $all, $error] = $this->period($request);
        $tdpId = $this->scopeTdpId($request);
        $data = $error ? ['rows' => [], 'totals' => []] : $reports->pdvAccounts($tdpId, $from, $to);

        $rows = collect($data['rows']);
        $q = mb_strtolower(trim((string) $request->query('q', '')));
        if ($q !== '') {
            $rows = $rows->filter(fn ($r) => str_contains(mb_strtolower($r['pdv'] . ' ' . $r['responsable'] . ' ' . $r['telephone'] . ' ' . $r['tdp_names']), $q));
        }
        if ($request->boolean('impayes')) {
            $rows = $rows->filter(fn ($r) => $r['reste_du'] > 0);
        }
        $rows = $rows->values();

        if ($request->query('export') === 'csv') {
            $name = 'comptes_pdv_' . ($all ? 'historique' : "{$from}_{$to}") . '.csv';
            return response()->streamDownload(function () use ($rows) {
                $out = fopen('php://output', 'w');
                fwrite($out, "\xEF\xBB\xBF");
                fputcsv($out, ['PDV', 'Responsable', 'Téléphone', 'Têtes de pont', 'UV reçues', 'Doublons annulés', 'Payé espèces', 'Payé en UV', 'Reste dû', 'Dernier crédit', 'Dernier paiement', 'Jours de retard'], ';');
                foreach ($rows as $r) {
                    fputcsv($out, [$r['pdv'], $r['responsable'], $r['telephone'], $r['tdp_names'], $r['uv_recues'], $r['annule'], $r['paye_especes'], $r['paye_uv'], $r['reste_du'], $r['last_credit_date'], $r['last_retour_date'], $r['days_overdue']], ';');
                }
                fclose($out);
            }, $name, ['Content-Type' => 'text/csv; charset=UTF-8']);
        }

        return view('pdv.index', [
            'rows' => $rows, 'totals' => $data['totals'], 'from' => $from, 'to' => $to, 'all' => $all, 'error' => $error,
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
        return view('pdv.statement', compact('numero', 'pdv', 'st', 'from', 'to', 'all') + ['toutes' => $tdpId === null]);
    }
}
