<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('tetes_de_pont', function (Blueprint $table) {
            // Nombre d'exemplaires du ticket imprimés à chaque fois (1 à 3)
            $table->unsignedTinyInteger('ticket_copies')->default(1);
        });
    }

    public function down(): void
    {
        Schema::table('tetes_de_pont', function (Blueprint $table) {
            $table->dropColumn('ticket_copies');
        });
    }
};
