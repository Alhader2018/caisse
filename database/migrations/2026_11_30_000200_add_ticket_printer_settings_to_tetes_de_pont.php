<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('tetes_de_pont', function (Blueprint $table) {
            // Impression directe par l'agent « Caisse UV Print » : caractères par ligne (48 = 80 mm, 42 = 80 mm police large, 32 = 58 mm)
            $table->unsignedTinyInteger('ticket_largeur')->default(48);
            // Ouvrir le tiroir-caisse à chaque ticket (imprimante reliée au tiroir)
            $table->boolean('ticket_tiroir')->default(false);
        });
    }

    public function down(): void
    {
        Schema::table('tetes_de_pont', function (Blueprint $table) {
            $table->dropColumn(['ticket_largeur', 'ticket_tiroir']);
        });
    }
};
