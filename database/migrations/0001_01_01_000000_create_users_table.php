<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('tetes_de_pont', function (Blueprint $table) {
            $table->id();
            $table->string('code', 40)->unique();
            $table->string('nom', 120);
            $table->string('numero', 8)->default('');      // n° SIM de la tête de pont (8 chiffres)
            $table->string('sheet_name', 120)->default(''); // onglet du fichier opérateur
            $table->boolean('actif')->default(true);
            $table->timestamps();
        });

        Schema::create('users', function (Blueprint $table) {
            $table->id();
            $table->string('username', 64)->unique();
            $table->string('nom', 120);
            $table->string('password');
            $table->string('role', 20)->default('agent_saisie'); // admin | tete_de_pont | agent_saisie | consulter
            $table->foreignId('tete_de_pont_id')->nullable()->constrained('tetes_de_pont')->nullOnDelete();
            $table->boolean('actif')->default(true);
            $table->rememberToken();
            $table->timestamps();
        });

        Schema::create('sessions', function (Blueprint $table) {
            $table->string('id')->primary();
            $table->foreignId('user_id')->nullable()->index();
            $table->string('ip_address', 45)->nullable();
            $table->text('user_agent')->nullable();
            $table->longText('payload');
            $table->integer('last_activity')->index();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('sessions');
        Schema::dropIfExists('users');
        Schema::dropIfExists('tetes_de_pont');
    }
};
