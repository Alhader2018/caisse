<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('relais_telephones', function (Blueprint $table) {
            // false (par défaut) : le téléphone transmet les SMS des numéros connus de la caisse (PDV, commerciaux,
            // têtes de pont) et des expéditeurs ajoutés à la main ; true : tous les SMS, sans filtre
            $table->boolean('tous_les_sms')->default(false)->after('expediteurs');
        });
    }

    public function down(): void
    {
        Schema::table('relais_telephones', function (Blueprint $table) {
            $table->dropColumn('tous_les_sms');
        });
    }
};
