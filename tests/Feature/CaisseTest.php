<?php

namespace Tests\Feature;

use App\Models\Operation;
use App\Models\SessionCaisse;
use App\Models\TeteDePont;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Tests\TestCase;

class CaisseTest extends TestCase
{
    use RefreshDatabase;

    private TeteDePont $t1;
    private TeteDePont $t2;
    private User $admin;
    private User $tdp;
    private User $tdp2;
    private User $agent;
    private User $consult;

    protected function setUp(): void
    {
        parent::setUp();
        Carbon::setTestNow('2026-11-29 08:00:00');
        $this->t1 = TeteDePont::create(['code' => 'T1', 'nom' => 'Principale', 'numero' => '70000001', 'sheet_name' => 'T1']);
        $this->t2 = TeteDePont::create(['code' => 'T2', 'nom' => 'Marché', 'numero' => '70000002', 'sheet_name' => 'T2']);
        $this->admin = User::factory()->create(['username' => 'admin', 'role' => 'admin']);
        $this->tdp = User::factory()->create(['username' => 'tdp', 'role' => 'tete_de_pont', 'tete_de_pont_id' => $this->t1->id]);
        $this->tdp2 = User::factory()->create(['username' => 'tdp2', 'role' => 'tete_de_pont', 'tete_de_pont_id' => $this->t2->id]);
        $this->agent = User::factory()->create(['username' => 'agent', 'role' => 'agent_saisie', 'tete_de_pont_id' => $this->t1->id]);
        $this->consult = User::factory()->create(['username' => 'consult', 'role' => 'consulter']);
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        parent::tearDown();
    }

    private function open(User $u, int $esp, int $uv, ?string $motif = null)
    {
        return $this->actingAs($u)->post(route('sessions.open'), array_filter([
            'solde_ouv_especes' => (string) $esp, 'solde_ouv_uv' => (string) $uv, 'motif_report' => $motif,
        ], fn ($v) => $v !== null));
    }

    private function op(User $u, string $tile, int $montant, string $pdv = '76000001', array $extra = [])
    {
        // Par défaut le montant est confirmé (garde-fou « montant en milliers » testé à part)
        return $this->actingAs($u)->post(route('operations.store'), array_merge(['tile' => $tile, 'montant' => (string) $montant, 'pdv_numero' => $pdv, 'montant_confirme' => (string) $montant], $extra));
    }

    private function sessionT1(): SessionCaisse
    {
        return SessionCaisse::where('tete_de_pont_id', $this->t1->id)->orderByDesc('id')->firstOrFail();
    }

    private function close(User $u, int $esp, int $uv, ?string $note = null)
    {
        return $this->actingAs($u)->post(route('sessions.close', $this->sessionT1()), array_filter([
            'solde_ferm_especes' => (string) $esp, 'solde_ferm_uv' => (string) $uv, 'note' => $note, 'confirm' => '1',
        ], fn ($v) => $v !== null));
    }

    /* ---------- Connexion ---------- */

    public function test_connexion_par_identifiant_et_compte_desactive_refuse(): void
    {
        $this->post(route('login.post'), ['username' => 'tdp', 'password' => 'password123'])->assertRedirect(route('home'));
        $this->assertAuthenticatedAs($this->tdp);
        auth()->logout();

        $this->tdp->update(['actif' => false]);
        $this->post(route('login.post'), ['username' => 'tdp', 'password' => 'password123'])->assertSessionHasErrors('username');
        $this->assertGuest();
        $this->post(route('login.post'), ['username' => 'agent', 'password' => 'mauvais'])->assertSessionHasErrors('username');
    }

    /* ---------- Sessions ---------- */

    public function test_une_seule_session_par_jour(): void
    {
        $this->open($this->tdp, 100000, 1000000)->assertSessionHasNoErrors()->assertSessionMissing('error');
        $this->close($this->tdp, 100000, 1000000);
        $this->open($this->tdp, 100000, 1000000)->assertSessionHas('error', fn ($m) => str_contains($m, 'Une seule session par jour'));
        $this->assertSame(1, SessionCaisse::count());
    }

    public function test_ecart_de_report_calcule_et_motif_obligatoire(): void
    {
        $this->open($this->tdp, 100000, 1000000);
        $this->op($this->tdp, 'achat_uv:especes', 50000);
        $this->close($this->tdp, 150000, 950000);

        Carbon::setTestNow('2026-11-30 08:00:00');
        $this->open($this->tdp, 120000, 950000)->assertSessionHas('error', fn ($m) => str_contains($m, "écart de report"));
        $this->assertSame(1, SessionCaisse::count());

        $this->open($this->tdp, 120000, 950000, 'Versement banque 30 000')->assertSessionMissing('error');
        $s = $this->sessionT1();
        $this->assertSame('2026-11-30', $s->journeeIso());
        $this->assertSame(-30000, $s->ecart_report_especes);
        $this->assertSame(0, $s->ecart_report_uv);
        $this->assertSame(150000, $s->report_ref_especes);
        $this->assertSame('Versement banque 30 000', $s->motif_report);
    }

    public function test_session_de_la_veille_non_cloturee_bloque_l_ouverture(): void
    {
        $this->open($this->tdp, 100000, 1000000);
        Carbon::setTestNow('2026-11-30 08:00:00');
        $this->open($this->tdp, 100000, 1000000)->assertSessionHas('error', fn ($m) => str_contains($m, "n'a pas été clôturée"));
        // On peut toujours clôturer la session de la veille
        $this->close($this->tdp, 100000, 1000000)->assertSessionMissing('error');
        $this->open($this->tdp, 100000, 1000000)->assertSessionMissing('error');
    }

    public function test_agent_et_consultation_ne_peuvent_pas_ouvrir(): void
    {
        $this->open($this->agent, 1000, 1000)->assertForbidden();
        $this->open($this->consult, 1000, 1000)->assertForbidden();
    }

    /* ---------- Opérations ---------- */

    public function test_saisie_refusee_sans_session(): void
    {
        $this->op($this->tdp, 'achat_uv:especes', 50000)->assertSessionHas('error', fn ($m) => str_contains($m, 'Aucune session ouverte'));
        $this->op($this->agent, 'achat_uv:especes', 50000)->assertSessionHas('error');
        $this->assertSame(0, Operation::count());
    }

    public function test_agent_saisit_en_attente_et_la_tete_de_pont_valide(): void
    {
        $this->open($this->tdp, 100000, 1000000);
        $this->op($this->agent, 'achat_uv:credit', 200000)->assertSessionMissing('error');
        $op = Operation::firstOrFail();
        $this->assertSame('en_attente', $op->statut);

        // L'agent ne peut pas valider
        $this->actingAs($this->agent)->post(route('operations.validate', $op))->assertForbidden();
        // Une autre tête de pont non plus
        $this->actingAs($this->tdp2)->post(route('operations.validate', $op))->assertSessionHas('error');

        $this->actingAs($this->tdp)->post(route('operations.validate', $op))->assertSessionMissing('error');
        $this->assertSame('validee', $op->fresh()->statut);
        $this->assertSame($this->tdp->id, $op->fresh()->validated_by);

        // L'agent ne peut plus modifier ni supprimer une opération validée
        $this->actingAs($this->agent)->delete(route('operations.destroy', $op))->assertSessionHas('error');
        $this->actingAs($this->agent)->put(route('operations.update', $op), ['tile' => 'achat_uv:credit', 'montant' => '1000', 'pdv_numero' => '76000001'])->assertSessionHas('error');
        $this->assertSame(200000, $op->fresh()->montant);
    }

    public function test_soldes_insuffisants_refuses_y_compris_avec_les_attentes_de_l_agent(): void
    {
        $this->open($this->tdp, 100000, 300000);
        $this->op($this->tdp, 'depot_caisse:especes', 150000, '')->assertSessionHas('error', fn ($m) => str_contains($m, 'espèces insuffisant'));
        $this->op($this->tdp, 'achat_uv:especes', 400000)->assertSessionHas('error', fn ($m) => str_contains($m, "UV insuffisant"));

        // L'agent réserve 200 000 d'UV en attente : une 2e saisie de 200 000 dépasse le stock
        $this->op($this->agent, 'achat_uv:credit', 200000)->assertSessionMissing('error');
        $this->op($this->agent, 'achat_uv:credit', 200000)->assertSessionHas('error', fn ($m) => str_contains($m, 'UV insuffisant'));
        $this->assertSame(1, Operation::count());
    }

    public function test_numero_pdv_et_numero_de_tete_de_pont(): void
    {
        $this->open($this->tdp, 100000, 1000000);
        $this->op($this->tdp, 'achat_uv:especes', 1000, '7600')->assertSessionHas('error', fn ($m) => str_contains($m, '8 chiffres'));
        $this->op($this->tdp, 'achat_uv:especes', 1000, '70 00 00 02')->assertSessionHas('error', fn ($m) => str_contains($m, 'tête de pont'));
        $this->op($this->tdp, 'achat_uv:especes', 1000, '76 12 34 56')->assertSessionMissing('error');
        $this->assertDatabaseHas('pdvs', ['numero' => '76123456']);
    }

    public function test_suppression_qui_rendrait_la_caisse_negative_refusee(): void
    {
        $this->open($this->tdp, 0, 1000000);
        $this->op($this->tdp, 'achat_uv:especes', 100000);           // +100 000 espèces
        $this->op($this->tdp, 'depot_caisse:especes', 80000, '');    // −80 000 espèces
        $entree = Operation::where('type_op', 'achat_uv')->firstOrFail();
        $this->actingAs($this->tdp)->delete(route('operations.destroy', $entree))->assertSessionHas('error', fn ($m) => str_contains($m, 'négatif'));
        $this->assertNull($entree->fresh()->deleted_at);
    }

    public function test_envoi_uv_cree_la_reception_chez_la_tete_de_pont_destinataire(): void
    {
        $this->open($this->tdp, 0, 500000);
        $this->open($this->tdp2, 0, 0);
        $this->op($this->tdp, 'envoi_uv:banque', 200000, '', ['mirror' => '1', 'mirror_tdp_id' => (string) $this->t2->id])->assertSessionMissing('error');
        $recu = Operation::where('tete_de_pont_id', $this->t2->id)->first();
        $this->assertNotNull($recu);
        $this->assertSame('appro_uv', $recu->type_op);
        $this->assertSame(200000, $recu->montant);
        $this->assertSame('validee', $recu->statut);
    }

    /* ---------- Clôture et verrouillage ---------- */

    public function test_cloture_bloquee_par_les_attentes_et_ecart_a_justifier(): void
    {
        $this->open($this->tdp, 100000, 1000000);
        $this->op($this->tdp, 'achat_uv:especes', 50000);
        $this->op($this->agent, 'achat_uv:especes', 10000, '76000002');
        $this->close($this->tdp, 150000, 950000)->assertSessionHas('error', fn ($m) => str_contains($m, 'en attente'));
        $this->assertTrue($this->sessionT1()->isOpen());

        $pending = Operation::where('statut', 'en_attente')->firstOrFail();
        $this->actingAs($this->tdp)->post(route('operations.cancel', $pending), ['motif' => ''])->assertSessionHas('error');
        $this->actingAs($this->tdp)->post(route('operations.cancel', $pending), ['motif' => 'Doublon'])->assertSessionMissing('error');

        // Écart de −5 000 espèces sans explication : refusé
        $this->close($this->tdp, 145000, 950000)->assertSessionHas('error', fn ($m) => str_contains($m, "expliquez l'écart"));
        $this->close($this->tdp, 145000, 950000, 'Billet de 5 000 manquant, signalé')->assertSessionMissing('error');

        $s = $this->sessionT1();
        $this->assertSame('fermee', $s->statut);
        $this->assertSame(150000, $s->theorique_especes);   // calculé par le serveur
        $this->assertSame(950000, $s->theorique_uv);
        $this->assertSame(-5000, $s->ecart_especes);
        $this->assertSame(0, $s->ecart_uv);
    }

    public function test_journee_cloturee_verrouillee(): void
    {
        $this->open($this->tdp, 100000, 1000000);
        $this->op($this->tdp, 'achat_uv:especes', 50000);
        $op = Operation::firstOrFail();
        $this->close($this->tdp, 150000, 950000);

        $this->actingAs($this->tdp)->put(route('operations.update', $op), ['tile' => 'achat_uv:especes', 'montant' => '10000', 'montant_confirme' => '10000', 'pdv_numero' => '76000001'])
            ->assertSessionHas('error', fn ($m) => str_contains($m, 'verrouillée'));
        $this->actingAs($this->admin)->delete(route('operations.destroy', $op))->assertSessionHas('error');
        $this->actingAs($this->tdp)->post(route('operations.cancel', $op), ['motif' => 'Erreur'])->assertSessionHas('error');
        $this->op($this->tdp, 'achat_uv:especes', 1000)->assertSessionHas('error');
        $this->close($this->tdp, 1, 1)->assertSessionHas('error', fn ($m) => str_contains($m, 'déjà clôturée'));

        $this->assertSame(50000, $op->fresh()->montant);
        $this->assertSame('validee', $op->fresh()->statut);
        $this->assertSame(150000, $this->sessionT1()->solde_ferm_especes);
    }

    /* ---------- Rapports ---------- */

    public function test_dette_pdv(): void
    {
        $this->open($this->tdp, 100000, 1000000);
        $this->op($this->tdp, 'achat_uv:credit', 300000);
        $this->op($this->tdp, 'reglement_especes:especes', 100000);
        $this->op($this->tdp, 'retour_uv:reglement_dette', 50000);
        $this->op($this->tdp, 'annulation_uv:aucun', 20000);
        $this->op($this->tdp, 'achat_uv:especes', 40000);

        $rows = app(\App\Services\ReportService::class)->pdvAccounts($this->t1->id, null, null)['rows'];
        $this->assertCount(1, $rows);
        $this->assertSame(130000, $rows[0]['reste_du']); // 300 000 − 100 000 − 50 000 − 20 000

        $st = app(\App\Services\ReportService::class)->pdvStatement('76000001', $this->t1->id, null, null);
        $this->assertSame(130000, $st['closing']);
    }

    /* ---------- Pages et droits ---------- */

    public function test_chaque_profil_voit_ses_pages(): void
    {
        $this->open($this->tdp, 100000, 1000000);
        $this->op($this->tdp, 'achat_uv:especes', 50000);
        $s = $this->sessionT1();

        $pages = [
            'admin' => ['saisie', 'journal', 'validation', 'sessions', 'pdv', 'rapprochement', 'reclamations', 'bilan', 'tableau', 'admin.tdps', 'admin.users', 'admin.pdvs', 'admin.audit', 'account.password'],
            'tdp' => ['saisie', 'journal', 'validation', 'sessions', 'pdv', 'reclamations', 'bilan', 'admin.pdvs'],
            'agent' => ['saisie', 'journal'],
            'consult' => ['journal', 'sessions', 'pdv', 'reclamations', 'bilan', 'tableau'],
        ];
        $forbidden = [
            'tdp' => ['tableau', 'admin.users', 'admin.tdps', 'admin.audit', 'rapprochement'],
            'agent' => ['validation', 'sessions', 'pdv', 'bilan', 'admin.pdvs', 'reclamations'],
            'consult' => ['saisie', 'validation', 'admin.users'],
        ];
        $users = ['admin' => $this->admin, 'tdp' => $this->tdp, 'agent' => $this->agent, 'consult' => $this->consult];

        foreach ($pages as $who => $routes) {
            foreach ($routes as $r) {
                $this->actingAs($users[$who])->get(route($r))->assertOk();
            }
        }
        foreach ($forbidden as $who => $routes) {
            foreach ($routes as $r) {
                $this->actingAs($users[$who])->get(route($r))->assertForbidden();
            }
        }

        $this->actingAs($this->tdp)->get(route('sessions.fiche', $s))->assertOk()->assertSee('Fiche de session de caisse');
        $this->actingAs($this->tdp)->get(route('pdv.statement', '76000001'))->assertOk();
        $this->actingAs($this->tdp)->get(route('journal', ['export' => 'csv']))->assertOk();
        $this->actingAs($this->tdp2)->get(route('sessions.fiche', $s))->assertForbidden();
        $this->actingAs($this->admin)->withSession(['ctx_tdp_id' => $this->t1->id])->getJson(route('rapprochement.operations'))->assertOk()->assertJsonCount(1, 'operations');
        $this->actingAs($this->agent)->get(route('home'))->assertRedirect(route('saisie'));
    }

    public function test_montant_en_milliers_doit_etre_confirme(): void
    {
        $this->open($this->tdp, 100000, 5000000);

        // « Retour 1300 » : 1 300 F sans confirmation → refusé, rien n'est enregistré
        $this->op($this->agent, 'achat_uv:especes', 1300, '76000001', ['montant_confirme' => ''])
            ->assertSessionHas('error', fn ($m) => str_contains($m, "ne s'agit-il pas de") && str_contains($m, '× 1 000'));
        // Confirmation d'un autre montant que celui saisi → refusé aussi
        $this->op($this->agent, 'achat_uv:especes', 1300, '76000001', ['montant_confirme' => '1000'])->assertSessionHas('error');
        $this->assertSame(0, Operation::count());

        // Montant confirmé explicitement → accepté
        $this->op($this->agent, 'achat_uv:especes', 1300, '76000001', ['montant_confirme' => '1300'])->assertSessionMissing('error');
        // Montant normal → aucune confirmation demandée
        $this->op($this->agent, 'achat_uv:especes', 1300000, '76000002', ['montant_confirme' => ''])->assertSessionMissing('error');
        $this->assertSame(2, Operation::count());

        // La tête de pont voit l'alerte sur la carte à valider
        $this->actingAs($this->tdp)->get(route('validation'))->assertOk()->assertSee('Montant inhabituellement petit');
    }

    public function test_commande_creation_admin(): void
    {
        $this->artisan('caisse:admin', ['username' => 'patron', 'nom' => 'Le Patron'])->assertSuccessful();
        $u = User::where('username', 'patron')->firstOrFail();
        $this->assertSame('admin', $u->role);
        $this->artisan('caisse:admin', ['username' => 'patron', 'nom' => 'Le Patron'])->assertFailed();
        $this->artisan('caisse:admin', ['username' => 'patron', 'nom' => 'Le Patron', '--reset' => true])->assertSuccessful();
    }
}
