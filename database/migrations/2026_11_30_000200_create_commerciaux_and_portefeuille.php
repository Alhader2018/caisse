<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        // Commerciaux : chacun suit un portefeuille de PDV
        Schema::create('commerciaux', function (Blueprint $table) {
            $table->id();
            $table->string('nom', 160);
            $table->string('numero', 8)->default('')->index(); // n° distributeur / partenaire (8 chiffres)
            $table->string('telephone', 40)->default('');
            $table->boolean('actif')->default(true);
            $table->timestamps();
        });

        // Portefeuille : chaque PDV de l'annuaire appartient à (au plus) un commercial
        Schema::table('pdvs', function (Blueprint $table) {
            $table->foreignId('commercial_id')->nullable()->after('telephone')->constrained('commerciaux')->nullOnDelete();
        });
    }

    public function down(): void
    {
        Schema::table('pdvs', function (Blueprint $table) {
            $table->dropConstrainedForeignId('commercial_id');
        });
        Schema::dropIfExists('commerciaux');
    }
};
