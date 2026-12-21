<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('pdvs', function (Blueprint $table) {
            // Type du PDV dans le fichier de rattachement de l'opérateur : rns, rs ou kiosque (inconnu : null)
            $table->string('type', 12)->nullable()->after('telephone');
        });
        Schema::table('tetes_de_pont', function (Blueprint $table) {
            // Types de PDV dont la tête de pont reçoit les opérations (null : tous)
            $table->json('types_pdv')->nullable()->after('saisie_interface');
        });
    }

    public function down(): void
    {
        Schema::table('pdvs', fn (Blueprint $table) => $table->dropColumn('type'));
        Schema::table('tetes_de_pont', fn (Blueprint $table) => $table->dropColumn('types_pdv'));
    }
};
