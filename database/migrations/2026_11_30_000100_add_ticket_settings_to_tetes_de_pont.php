<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('tetes_de_pont', function (Blueprint $table) {
            // Impression automatique du ticket POS 80 mm après chaque validation
            $table->boolean('ticket_auto')->default(false);
            // Message libre imprimé en bas du ticket
            $table->string('ticket_pied', 160)->default('');
        });
    }

    public function down(): void
    {
        Schema::table('tetes_de_pont', function (Blueprint $table) {
            $table->dropColumn(['ticket_auto', 'ticket_pied']);
        });
    }
};
