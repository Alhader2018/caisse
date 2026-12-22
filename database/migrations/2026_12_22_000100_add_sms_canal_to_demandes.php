<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('demandes', function (Blueprint $table) {
            // Moyen par lequel le SMS est parti : « puce » (téléphone du commercial) ou « orange » (API Orange SMS)
            $table->string('sms_canal', 10)->nullable()->after('sms_statut');
        });
    }

    public function down(): void
    {
        Schema::table('demandes', function (Blueprint $table) {
            $table->dropColumn('sms_canal');
        });
    }
};
