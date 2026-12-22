<?php

namespace App\Console\Commands;

use App\Services\DemandeSmsService;
use Illuminate\Console\Command;

/**
 * Renvoie à la tête de pont les SMS des demandes des commerciaux qui ne sont pas partis
 * (réseau Orange indisponible, jeton expiré…) et prend le relais de la puce du commercial resté sans nouvelles.
 * Planifié toutes les minutes (routes/console.php).
 */
class RenvoyerSmsDemandes extends Command
{
    protected $signature = 'demandes:renvoyer-sms';

    protected $description = 'Renvoie les SMS des demandes des commerciaux non encore envoyés à la tête de pont';

    public function handle(DemandeSmsService $service): int
    {
        $n = $service->renvoyerEnAttente();
        $this->info($n . ' SMS traité(s).');
        return self::SUCCESS;
    }
}
