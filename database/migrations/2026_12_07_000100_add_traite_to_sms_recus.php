<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('sms_recus', function (Blueprint $table) {
            // SMS traité : une opération a été enregistrée depuis ce SMS, ou il a été marqué traité à la main
            // (SMS sans opération à saisir). Statut partagé par tous les postes de la tête de pont.
            $table->timestamp('traite_le')->nullable()->after('empreinte');
            $table->foreignId('traite_par')->nullable()->after('traite_le')->constrained('users')->nullOnDelete();
            $table->foreignId('operation_id')->nullable()->after('traite_par')->constrained('operations')->nullOnDelete();
        });
    }

    public function down(): void
    {
        Schema::table('sms_recus', function (Blueprint $table) {
            $table->dropConstrainedForeignId('operation_id');
            $table->dropConstrainedForeignId('traite_par');
            $table->dropColumn('traite_le');
        });
    }
};
