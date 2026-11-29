<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('pdvs', function (Blueprint $table) {
            $table->string('numero', 8)->primary();
            $table->string('responsable', 160)->default('');
            $table->string('telephone', 40)->default('');
            $table->text('notes')->nullable();
            $table->boolean('actif')->default(true);
            $table->timestamps();
        });

        // Session de caisse : une seule par jour et par tête de pont.
        Schema::create('sessions_caisse', function (Blueprint $table) {
            $table->id();
            $table->foreignId('tete_de_pont_id')->constrained('tetes_de_pont');
            $table->date('journee');
            $table->string('statut', 10)->default('ouverte'); // ouverte | fermee
            $table->timestamp('opened_at')->nullable();
            $table->timestamp('closed_at')->nullable();
            $table->foreignId('opened_by')->nullable()->constrained('users')->nullOnDelete();
            $table->foreignId('closed_by')->nullable()->constrained('users')->nullOnDelete();

            $table->bigInteger('solde_ouv_especes')->default(0);
            $table->bigInteger('solde_ouv_uv')->default(0);
            $table->bigInteger('solde_ferm_especes')->nullable();
            $table->bigInteger('solde_ferm_uv')->nullable();
            $table->bigInteger('theorique_especes')->nullable();
            $table->bigInteger('theorique_uv')->nullable();
            $table->bigInteger('ecart_especes')->nullable();
            $table->bigInteger('ecart_uv')->nullable();

            // Écart de report : ouverture − clôture comptée de la session précédente
            $table->foreignId('previous_session_id')->nullable()->constrained('sessions_caisse')->nullOnDelete();
            $table->bigInteger('report_ref_especes')->nullable();
            $table->bigInteger('report_ref_uv')->nullable();
            $table->bigInteger('ecart_report_especes')->nullable();
            $table->bigInteger('ecart_report_uv')->nullable();
            $table->text('motif_report')->nullable();

            $table->text('note')->nullable();
            $table->timestamps();

            $table->unique(['tete_de_pont_id', 'journee']);
        });

        Schema::create('operations', function (Blueprint $table) {
            $table->id();
            $table->foreignId('tete_de_pont_id')->constrained('tetes_de_pont');
            $table->foreignId('session_caisse_id')->constrained('sessions_caisse');
            $table->date('journee');
            $table->string('heure', 5)->default('');
            $table->string('type_op', 24);
            $table->string('reglement', 20)->default('especes');
            $table->string('pdv_numero', 8)->nullable()->index();
            $table->string('compte_libelle', 160)->default('');
            $table->bigInteger('montant');
            $table->string('reference_op', 120)->default('');
            $table->text('commentaire')->nullable();
            $table->string('statut', 12)->default('validee'); // en_attente | validee | annulee
            $table->text('motif_annulation')->nullable();
            $table->foreignId('created_by')->nullable()->constrained('users')->nullOnDelete();
            $table->foreignId('validated_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamp('validated_at')->nullable();
            $table->timestamps();
            $table->softDeletes();

            $table->index(['tete_de_pont_id', 'journee']);
            $table->index(['session_caisse_id', 'statut']);
        });

        Schema::create('reclamations', function (Blueprint $table) {
            $table->id();
            $table->string('numero_dossier', 40)->unique();
            $table->foreignId('tete_de_pont_id')->constrained('tetes_de_pont');
            $table->date('journee');
            $table->foreignId('operation_id')->nullable()->constrained('operations')->nullOnDelete();
            $table->string('pdv_numero', 8)->default('');
            $table->string('contact_nom', 160)->default('');
            $table->string('categorie', 30)->default('retour_non_confirme');
            $table->bigInteger('montant_declare')->default(0);
            $table->bigInteger('montant_operateur')->default(0);
            $table->bigInteger('ecart')->default(0);
            $table->string('reference_op', 120)->default('');
            $table->text('description')->nullable();
            $table->string('statut', 12)->default('ouverte'); // ouverte | en_cours | resolue | rejetee
            $table->text('resolution_note')->nullable();
            $table->foreignId('created_by')->nullable()->constrained('users')->nullOnDelete();
            $table->foreignId('resolved_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamp('resolved_at')->nullable();
            $table->timestamps();

            $table->index(['tete_de_pont_id', 'statut']);
        });

        Schema::create('audit_logs', function (Blueprint $table) {
            $table->id();
            $table->foreignId('user_id')->nullable()->constrained('users')->nullOnDelete();
            $table->string('username', 64)->default('');
            $table->string('user_nom', 120)->default('');
            $table->string('user_role', 24)->default('');
            $table->string('action', 64);
            $table->string('entity_type', 32)->default('');
            $table->string('entity_id', 64)->default('');
            $table->foreignId('tete_de_pont_id')->nullable()->constrained('tetes_de_pont')->nullOnDelete();
            $table->text('summary');
            $table->text('details_json')->nullable();
            $table->string('ip_address', 64)->default('');
            $table->string('user_agent', 200)->default('');
            $table->timestamp('created_at')->useCurrent();

            $table->index('created_at');
            $table->index(['entity_type', 'created_at']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('audit_logs');
        Schema::dropIfExists('reclamations');
        Schema::dropIfExists('operations');
        Schema::dropIfExists('sessions_caisse');
        Schema::dropIfExists('pdvs');
    }
};
