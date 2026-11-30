<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

return new class extends Migration
{
    /**
     * Décision : tous les SMS reçus par les téléphones relais sont transmis à la caisse (l'agent ignore
     * ceux qui ne le concernent pas). Les filtres d'expéditeurs existants sont retirés ; les téléphones
     * reçoivent la liste vide au signal de vie suivant (15 min au plus) et renvoient leurs SMS des
     * dernières 24 h (si la permission « Lire les SMS » est accordée). Un filtre reste possible au cas par cas.
     */
    public function up(): void
    {
        DB::table('relais_telephones')->update(['expediteurs' => null, 'expediteurs_ignores' => null]);
    }

    public function down(): void
    {
        // Les anciennes listes ne sont pas restaurées
    }
};
