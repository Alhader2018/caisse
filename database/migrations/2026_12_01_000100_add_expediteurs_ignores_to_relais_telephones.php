<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('relais_telephones', function (Blueprint $table) {
            // Expéditeurs de service (noms, codes courts) écartés par le filtre du téléphone, signalés au
            // signal de vie : [{expediteur, nombre, dernier}] — la caisse propose de les autoriser en un clic
            $table->json('expediteurs_ignores')->nullable()->after('expediteurs');
        });
    }

    public function down(): void
    {
        Schema::table('relais_telephones', function (Blueprint $table) {
            $table->dropColumn('expediteurs_ignores');
        });
    }
};
