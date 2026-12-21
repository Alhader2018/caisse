<?php

namespace Database\Seeders;

use App\Models\Commercial;
use App\Models\Pdv;
use App\Models\TeteDePont;
use App\Models\User;
use Illuminate\Database\Seeder;

/**
 * Données de démonstration pour le développement local UNIQUEMENT.
 * En production, utilisez : php artisan caisse:admin <identifiant> "<Nom>"
 */
class DatabaseSeeder extends Seeder
{
    public function run(): void
    {
        if (app()->isProduction()) {
            $this->command?->error('Seeder de démonstration refusé en production. Utilisez : php artisan caisse:admin');
            return;
        }

        $t1 = TeteDePont::firstOrCreate(['code' => 'TDP-01'], ['nom' => 'Tête de pont Principale', 'numero' => '70000001', 'sheet_name' => 'TDP-01']);
        $t2 = TeteDePont::firstOrCreate(['code' => 'TDP-02'], ['nom' => 'Tête de pont Marché', 'numero' => '70000002', 'sheet_name' => 'TDP-02']);

        $pass = 'test1234';
        foreach ([
            ['admin', 'Administrateur Démo', 'admin', null],
            ['tdp', 'Tête de pont Démo', 'tete_de_pont', $t1->id],
            ['tdp2', 'Tête de pont Marché', 'tete_de_pont', $t2->id],
            ['agent', 'Agent de saisie Démo', 'agent_saisie', $t1->id],
            ['consulter', 'Consultation Démo', 'consulter', null],
            ['commercial', 'Commercial Démo', 'commercial', $t1->id],
        ] as [$u, $nom, $role, $tdp]) {
            User::updateOrCreate(['username' => $u], ['nom' => $nom, 'password' => $pass, 'role' => $role, 'tete_de_pont_id' => $tdp, 'actif' => true]);
        }

        // Commercial démo : sa fiche et deux PDV de son portefeuille (proposés en un appui sur son téléphone)
        $fiche = Commercial::firstOrCreate(['nom' => 'Commercial Démo'], ['numero' => '77000001', 'telephone' => '', 'actif' => true]);
        User::where('username', 'commercial')->update(['commercial_id' => $fiche->id]);
        foreach (['76100001' => 'Boutique Démo 1', '76100002' => 'Boutique Démo 2'] as $numero => $resp) {
            Pdv::updateOrCreate(['numero' => $numero], ['responsable' => $resp, 'commercial_id' => $fiche->id, 'actif' => true]);
        }

        $this->command?->info("Comptes de démonstration : admin, tdp, tdp2, agent, consulter, commercial — mot de passe : {$pass}");
    }
}
