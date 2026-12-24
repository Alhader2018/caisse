<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Gestion des journées par date : une journée ouverte automatiquement (à la date des opérations) reprend les
 * soldes de fermeture de la précédente, et ses soldes d'ouverture suivent cette dernière tant qu'elle n'est pas clôturée.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('sessions_caisse', function (Blueprint $table) {
            $table->boolean('ouverture_auto')->default(false)->after('previous_session_id');
        });
    }

    public function down(): void
    {
        Schema::table('sessions_caisse', function (Blueprint $table) {
            $table->dropColumn('ouverture_auto');
        });
    }
};
