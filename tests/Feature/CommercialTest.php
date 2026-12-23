<?php

namespace Tests\Feature;

use App\Models\Commercial;
use App\Models\Operation;
use App\Models\Pdv;
use App\Models\TeteDePont;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Tests\TestCase;

/** Commerciaux qui saisissent depuis leur téléphone ; la tête de pont valide en « Mode caisse » et imprime. */
class CommercialTest extends TestCase
{
    use RefreshDatabase;

    private TeteDePont $t1;
    private User $tdp;
    private User $com;
    private User $com2;

    protected function setUp(): void
    {
        parent::setUp();
        Carbon::setTestNow('2026-11-29 08:00:00');
        $this->t1 = TeteDePont::create(['code' => 'T1', 'nom' => 'Principale', 'numero' => '70000001', 'sheet_name' => 'T1']);
        $this->tdp = User::factory()->create(['username' => 'tdp', 'role' => 'tete_de_pont', 'tete_de_pont_id' => $this->t1->id]);
        $fiche = Commercial::create(['nom' => 'Awa', 'numero' => '77000000', 'telephone' => '', 'actif' => true]);
        Pdv::create(['numero' => '76000001', 'responsable' => 'Boutique Kaba', 'commercial_id' => $fiche->id]);
        $this->com = User::factory()->create(['username' => 'awa', 'nom' => 'Awa', 'role' => 'commercial', 'tete_de_pont_id' => $this->t1->id, 'commercial_id' => $fiche->id]);
        $this->com2 = User::factory()->create(['username' => 'issa', 'nom' => 'Issa', 'role' => 'commercial', 'tete_de_pont_id' => $this->t1->id]);
        $this->actingAs($this->tdp)->post(route('sessions.open'), ['solde_ouv_especes' => '1000000', 'solde_ouv_uv' => '5000000']);
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        parent::tearDown();
    }

    private function saisir(User $u, int $montant, string $pdv = '76000001')
    {
        return $this->actingAs($u)->post(route('operations.store'), [
            'tile' => 'achat_uv:especes', 'montant' => (string) $montant, 'pdv_numero' => $pdv,
            'montant_confirme' => (string) $montant, 'pdv_nouveau_confirme' => $pdv,
        ]);
    }

    public function test_le_commercial_saisit_et_l_operation_attend_la_validation(): void
    {
        $this->saisir($this->com, 300000)->assertSessionMissing('error');
        $op = Operation::firstOrFail();
        $this->assertSame('en_attente', $op->statut);
        $this->assertSame($this->com->id, (int) $op->created_by);
    }

    public function test_ecran_telephone_avec_ses_pdv_et_ses_seules_saisies(): void
    {
        $this->saisir($this->com, 300000);
        $this->saisir($this->com2, 450000, '76000002');

        $this->actingAs($this->com)->get(route('saisie'))->assertOk()
            ->assertSee('Boutique Kaba')->assertSee('Mes saisies')
            ->assertSee(fcfa(300000), false)->assertDontSee(fcfa(450000), false)
            ->assertDontSee('Solde espèces')
            ->assertSee('data-tile="achat_uv:especes"', false)->assertDontSee('<select id="smType"', false)
            ->assertDontSee('Mode caisse');

        $this->actingAs($this->com)->get(route('journal'))->assertOk()->assertSee(fcfa(300000), false)->assertDontSee(fcfa(450000), false);
    }

    public function test_le_commercial_n_accede_ni_a_la_validation_ni_aux_sms(): void
    {
        $this->saisir($this->com, 300000);
        $op = Operation::firstOrFail();
        $this->actingAs($this->com)->get(route('validation'))->assertForbidden();
        $this->actingAs($this->com)->post(route('operations.validate', $op))->assertForbidden();
        $this->actingAs($this->com)->get(route('sms'))->assertForbidden();
    }

    public function test_mode_caisse_valide_et_demande_le_ticket_meme_sans_impression_auto(): void
    {
        $this->saisir($this->com, 300000);
        $op = Operation::firstOrFail();

        $page = $this->actingAs($this->tdp)->get(route('validation'))->assertOk();
        $page->assertSee('Mode caisse')->assertSee('data-c-par="Awa · ' . fpdv('77000000') . '"', false)
            ->assertSee(route('saisie'), false)->assertSee('class="pos-onglet active"', false)->assertSee('Opérations');

        $this->actingAs($this->tdp)->postJson(route('operations.validate', $op), ['imprimer' => '1'])
            ->assertOk()->assertJsonPath('ok', true)
            ->assertJsonPath('ticket_url', route('operations.ticket', [$op, 'auto' => 1]));
        $this->assertSame('validee', $op->fresh()->statut);
    }

    public function test_onglet_operations_compte_les_operations_a_valider(): void
    {
        $this->saisir($this->com, 300000);
        $this->saisir($this->com2, 450000, '76000002');
        $this->actingAs($this->tdp)->getJson(route('validation.compte'))->assertOk()->assertJsonPath('en_attente', 2);
        $this->actingAs($this->tdp)->get(route('saisie'))->assertOk()->assertSee('pos-onglets', false)->assertSee('id="mcNb"', false);
        $this->actingAs($this->com)->getJson(route('validation.compte'))->assertForbidden();
    }

    public function test_saisie_de_la_tete_de_pont_achat_et_retour(): void
    {
        // Banques choisies dans Paramètres › Écran de saisie
        $this->actingAs($this->tdp)->put(route('admin.agents.banques'), ['banques' => "BDM\n  BOA \n\nBDM"])->assertRedirect(route('admin.agents'));
        $this->assertSame(['BDM', 'BOA'], $this->t1->fresh()->banques());

        $page = $this->actingAs($this->tdp)->get(route('saisie'))->assertOk();
        // Trois boutons : Achat (bleu), Retour (rouge), Banque (vert, nom de la banque d'un clic) ; plus d'« Autre TDP »
        $page->assertSee('sm-type sm-type-blue', false)->assertSee('sm-type sm-type-red', false)->assertSee('sm-type sm-type-green', false)
            ->assertSee('data-tile="achat_uv:especes"', false)->assertSee('data-tile="retour_uv:especes"', false)->assertSee('data-tile="appro_uv:especes"', false)
            ->assertSee('data-banque="BOA"', false)->assertDontSee('Autre TDP')
            ->assertSee('id="smSoldes"', false)
            ->assertDontSee('data-tile="achat_uv:credit"', false)->assertDontSee('🏦 Banques');
        // Lien « Autres opérations » : les autres types
        $this->actingAs($this->tdp)->get(route('saisie', ['onglet' => 'autres']))->assertOk()
            ->assertSee('data-tile="achat_uv:credit"', false)->assertSee('data-tile="depot_caisse:especes"', false)
            ->assertDontSee('data-tile="achat_uv:especes"', false)->assertSee('name="onglet" value="autres"', false);

        // Achat d'UV à la banque payé en espèces : sans téléphone, la banque est gardée, caisse −, stock UV +
        $avant = app(\App\Services\CaisseService::class)->available(\App\Models\SessionCaisse::where('tete_de_pont_id', $this->t1->id)->where('statut', 'ouverte')->firstOrFail());
        $this->actingAs($this->tdp)->post(route('operations.store'), [
            'tile' => 'appro_uv:especes', 'montant' => '200000', 'montant_confirme' => '200000', 'compte_libelle' => 'BOA',
        ])->assertSessionHasNoErrors()->assertSessionMissing('error');
        $op = Operation::latest('id')->firstOrFail();
        $this->assertSame(['appro_uv', 'especes', 'BOA', 'validee'], [$op->type_op, $op->reglement, $op->compte_libelle, $op->statut]);
        $this->assertSame([-200000, 200000, 0], \App\Support\Caisse::deltas('appro_uv', 'especes', 200000));
        $apres = app(\App\Services\CaisseService::class)->available(\App\Models\SessionCaisse::where('tete_de_pont_id', $this->t1->id)->where('statut', 'ouverte')->firstOrFail());
        $this->assertSame([$avant['especes'] - 200000, $avant['uv'] + 200000], [$apres['especes'], $apres['uv']]);

        // Depuis « Autres opérations », on y revient après l'enregistrement
        $this->actingAs($this->tdp)->post(route('operations.store'), [
            'tile' => 'apport_caisse:especes', 'montant' => '200000', 'montant_confirme' => '200000', 'onglet' => 'autres',
        ])->assertRedirect(route('saisie', ['onglet' => 'autres']));
    }

    public function test_sans_mode_caisse_le_ticket_suit_le_reglage_de_la_tete_de_pont(): void
    {
        $this->saisir($this->com, 300000);
        $op = Operation::firstOrFail();
        $this->actingAs($this->tdp)->postJson(route('operations.validate', $op))->assertOk()->assertJsonPath('ticket_url', null);
    }

    public function test_l_admin_cree_un_compte_commercial_lie_a_sa_fiche(): void
    {
        $admin = User::factory()->create(['username' => 'admin', 'role' => 'admin']);
        $fiche = Commercial::firstOrFail();
        $this->actingAs($admin)->post(route('admin.users.store'), [
            'username' => 'moussa', 'nom' => 'Moussa', 'role' => 'commercial', 'tete_de_pont_id' => $this->t1->id,
            'commercial_id' => $fiche->id, 'password' => 'motdepasse1', 'actif' => '1',
        ])->assertSessionMissing('error');
        $u = User::where('username', 'moussa')->firstOrFail();
        $this->assertTrue($u->isCommercial());
        $this->assertSame($fiche->id, (int) $u->commercial_id);
    }
}
