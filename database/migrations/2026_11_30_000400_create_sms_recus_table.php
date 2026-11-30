<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        // Téléphones « Relais SMS » d'une tête de pont : un jeton par téléphone (seule son empreinte est gardée)
        Schema::create('relais_telephones', function (Blueprint $table) {
            $table->id();
            $table->foreignId('tete_de_pont_id')->constrained('tetes_de_pont')->cascadeOnDelete();
            $table->string('nom', 100);
            $table->char('jeton_hash', 64)->unique();
            // Expéditeurs autorisés (un par ligne ; vide = tous), transmis au téléphone à chaque signal de vie
            $table->text('expediteurs')->nullable();
            // Dernier contact du téléphone (SMS ou signal de vie) : sert à détecter un relais en panne
            $table->dateTime('dernier_contact_le')->nullable();
            $table->timestamps();
        });

        // SMS de l'opérateur Mobile Money relayés depuis le téléphone de la tête de pont (lecture seule)
        Schema::create('sms_recus', function (Blueprint $table) {
            $table->id();
            // Tête de pont dont le téléphone a relayé le SMS (null = jeton global SMS_RELAIS_TOKEN, visible par l'admin seul)
            $table->foreignId('tete_de_pont_id')->nullable()->constrained('tetes_de_pont')->nullOnDelete();
            $table->foreignId('relais_telephone_id')->nullable()->constrained('relais_telephones')->nullOnDelete();
            $table->string('expediteur', 50);
            $table->text('message');
            $table->dateTime('recu_le')->index();
            $table->string('appareil', 100)->nullable();
            // sha256(expediteur|message|recu_le), préfixé de la tête de pont et suivi de l'identifiant envoyé
            // par le téléphone : un SMS renvoyé n'est enregistré qu'une fois
            $table->char('empreinte', 64)->unique();
            $table->timestamps();

            $table->index(['tete_de_pont_id', 'recu_le']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('sms_recus');
        Schema::dropIfExists('relais_telephones');
    }
};
