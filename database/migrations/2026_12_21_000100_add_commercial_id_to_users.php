<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('users', function (Blueprint $table) {
            // Compte « Commercial » : fiche commercial liée (son portefeuille de PDV est proposé à la saisie)
            $table->foreignId('commercial_id')->nullable()->after('tete_de_pont_id')->constrained('commerciaux')->nullOnDelete();
        });
    }

    public function down(): void
    {
        Schema::table('users', function (Blueprint $table) {
            $table->dropConstrainedForeignId('commercial_id');
        });
    }
};
