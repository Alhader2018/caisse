<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('operations', function (Blueprint $table) {
            // Transfert entre têtes de pont : l'envoi et la réception pointent l'un vers l'autre
            $table->foreignId('operation_liee_id')->nullable()->after('motif_annulation')->constrained('operations')->nullOnDelete();
            // Raison obligatoire de la dernière modification d'une opération déjà validée
            $table->text('motif_modification')->nullable()->after('operation_liee_id');
        });
    }

    public function down(): void
    {
        Schema::table('operations', function (Blueprint $table) {
            $table->dropConstrainedForeignId('operation_liee_id');
            $table->dropColumn('motif_modification');
        });
    }
};
