<?php

namespace Tests\Feature;

use App\Models\Commercial;
use App\Models\Demande;
use App\Models\Operation;
use App\Models\Pdv;
use App\Models\TeteDePont;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Tests\TestCase;

/** Demandes de l'application des commerciaux validées dans le mode caisse : opération de caisse et ticket. */
class DemandeCaisseTest extends TestCase
{
    use RefreshDatabase;

    private TeteDePont $t1;
    private User $tdp;
    private Commercial $ci;
    private int $n = 0;

    protected function setUp(): void
    {
        parent::setUp();
        Carbon::setTestNow('2026-11-29 08:00:00');
        $this->t1 = TeteDePont::create(['code' => 'T1', 'nom' => 'Principale', 'numero' => '70000001', 'sheet_name' => 'T1']);
        $this->tdp = User::factory()->create(['username' => 'tdp', 'role' => 'tete_de_pont', 'tete_de_pont_id' => $this->t1->id]);
        $this->ci = Commercial::create(['nom' => 'Badji', 'numero' => '77000001', 'telephone' => '', 'actif' => true]);
        $this->actingAs($this->tdp)->post(route('sessions.open'), ['solde_ouv_especes' => '1000000', 'solde_ouv_uv' => '5000000']);
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        parent::tearDown();
    }

    private function demande(string $type, int $montant, string $pdv = '76000001'): Demande
    {
        $this->n++;
        return Demande::create([
            'tete_de_pont_id' => $this->t1->id, 'commercial_id' => $this->ci->id, 'journee' => '2026-11-29', 'heure' => '09:1' . $this->n,
            'type' => $type, 'pdv_numero' => $type === 'versement' ? '' : $pdv, 'nom_contact' => 'Kaba', 'montant' => $montant,
            'reference' => 'X-' . $this->n, 'client_id' => 'c' . $this->n,
        ]);
    }

    public function test_les_demandes_s_affichent_dans_l_onglet_operations(): void
    {
        $d = $this->demande('achat', 300000);
        $this->actingAs($this->tdp)->get(route('validation'))->assertOk()
            ->assertSee('📱 App · X-1')->assertSee(route('demandes.valider', $d), false)->assertSee('data-c-par="Badji · ' . fpdv('77000001') . '"', false)
            ->assertSee('data-pending-count="1"', false);
        $this->actingAs($this->tdp)->getJson(route('validation.compte'))->assertJsonPath('en_attente', 1);
    }

    public function test_valider_cree_l_operation_de_caisse_et_le_ticket(): void
    {
        $achat = $this->demande('achat', 300000);
        $retour = $this->demande('retrait', 100000);
        $versement = $this->demande('versement', 50000);

        $this->actingAs($this->tdp)->postJson(route('demandes.valider', $achat), ['imprimer' => '1'])
            ->assertOk()->assertJsonPath('ok', true)->assertJsonPath('ticket_url', fn ($u) => str_contains((string) $u, '/ticket'));
        $this->actingAs($this->tdp)->postJson(route('demandes.valider', $retour))->assertOk();
        $this->actingAs($this->tdp)->postJson(route('demandes.valider', $versement))->assertOk();

        $ops = Operation::orderBy('id')->get();
        $this->assertSame([['achat_uv', 'especes'], ['retour_uv', 'especes'], ['apport_caisse', 'especes']],
            $ops->map(fn ($o) => [$o->type_op, $o->reglement])->all());
        $this->assertSame(['validee', 'validee', 'validee'], $ops->pluck('statut')->all());
        $this->assertSame('76000001', $ops[0]->pdv_numero);
        $this->assertSame('X-1', $ops[0]->reference_op);
        $this->assertStringContainsString('Versement de Badji', (string) $ops[2]->compte_libelle);
        $this->assertSame($ops[0]->id, (int) $achat->fresh()->operation_id);
        $this->assertSame('validee', $achat->fresh()->statut);

        // Déjà traitée : refus clair
        $this->actingAs($this->tdp)->postJson(route('demandes.valider', $achat))->assertStatus(422)->assertJsonPath('error', fn ($e) => str_contains($e, 'déjà été traitée'));
    }

    public function test_operation_refusee_la_demande_reste_en_attente(): void
    {
        Pdv::create(['numero' => '76000009', 'type' => 'kiosque']);
        $this->t1->update(['types_pdv' => ['rns']]);
        $d = $this->demande('achat', 300000, '76000009');
        $this->actingAs($this->tdp)->postJson(route('demandes.valider', $d))->assertStatus(422);
        $this->assertSame('en_attente', $d->fresh()->statut);
        $this->assertSame(0, Operation::count());
    }

    public function test_rejeter_en_json_depuis_le_mode_caisse(): void
    {
        $d = $this->demande('achat', 300000);
        $this->actingAs($this->tdp)->postJson(route('demandes.rejeter', $d), ['motif' => 'Doublon'])->assertOk()->assertJsonPath('ok', true);
        $this->assertSame('rejetee', $d->fresh()->statut);
        $this->assertSame(0, Operation::count());
    }
}
