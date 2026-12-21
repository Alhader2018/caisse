<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('demandes', function (Blueprint $table) {
            // Opération de caisse créée à la validation de la demande (achat / retour en espèces, versement en entrée de caisse)
            $table->foreignId('operation_id')->nullable()->after('traite_le')->constrained('operations')->nullOnDelete();
        });
    }

    public function down(): void
    {
        Schema::table('demandes', function (Blueprint $table) {
            $table->dropConstrainedForeignId('operation_id');
        });
    }
};
