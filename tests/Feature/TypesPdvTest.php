<?php

namespace Tests\Feature;

use App\Models\Operation;
use App\Models\Pdv;
use App\Models\TeteDePont;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Tests\TestCase;

/** Fichier de rattachement : type de PDV (RNS, RS, kiosque) et types reçus par chaque tête de pont. */
class TypesPdvTest extends TestCase
{
    use RefreshDatabase;

    private TeteDePont $t1;
    private User $admin;
    private User $tdp;

    protected function setUp(): void
    {
        parent::setUp();
        Carbon::setTestNow('2026-11-29 08:00:00');
        $this->t1 = TeteDePont::create(['code' => 'T1', 'nom' => 'Principale', 'numero' => '70000001', 'sheet_name' => 'T1']);
        $this->admin = User::factory()->create(['username' => 'admin', 'role' => 'admin']);
        $this->tdp = User::factory()->create(['username' => 'tdp', 'role' => 'tete_de_pont', 'tete_de_pont_id' => $this->t1->id]);
        $this->actingAs($this->tdp)->post(route('sessions.open'), ['solde_ouv_especes' => '1000000', 'solde_ouv_uv' => '5000000']);
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        parent::tearDown();
    }

    private function saisir(User $u, string $pdv)
    {
        return $this->actingAs($u)->post(route('operations.store'), [
            'tile' => 'achat_uv:especes', 'montant' => '300000', 'pdv_numero' => $pdv,
            'montant_confirme' => '300000', 'pdv_nouveau_confirme' => $pdv,
        ]);
    }

    private function majCompteTdp(array $types)
    {
        return $this->actingAs($this->admin)->put(route('admin.users.update', $this->tdp), [
            'username' => 'tdp', 'nom' => $this->tdp->nom, 'role' => 'tete_de_pont', 'tete_de_pont_id' => $this->t1->id,
            'actif' => '1', 'types_pdv_present' => '1', 'types_pdv' => $types,
        ]);
    }

    public function test_import_lit_la_colonne_type_du_fichier_de_rattachement(): void
    {
        Pdv::create(['numero' => '70011842', 'responsable' => 'Boutique', 'type' => null]);
        $this->actingAs($this->admin)->postJson(route('admin.pdvs.import'), ['items' => [
            ['numero' => '70011842', 'responsable' => '', 'telephone' => '', 'type' => 'RNS'],
            ['numero' => '70050764', 'responsable' => '', 'telephone' => '', 'type' => 'rs'],
            ['numero' => '70000099', 'responsable' => '', 'telephone' => '', 'type' => 'KIOSQUE'],
            ['numero' => '70000098', 'responsable' => '', 'telephone' => '', 'type' => 'SW'],
        ]])->assertOk()->assertJsonPath('imported', 4);

        $this->assertSame('rns', Pdv::find('70011842')->type);
        $this->assertSame('Boutique', Pdv::find('70011842')->responsable);
        $this->assertSame('rs', Pdv::find('70050764')->type);
        $this->assertSame('kiosque', Pdv::find('70000099')->type);
        $this->assertNull(Pdv::find('70000098')->type);
    }

    public function test_compte_tete_de_pont_definit_les_types_recus(): void
    {
        $this->majCompteTdp(['rns', 'rs'])->assertSessionMissing('error');
        $this->assertSame(['rns', 'rs'], $this->t1->fresh()->typesPdv());

        $this->majCompteTdp([])->assertSessionHas('error');
        $this->assertSame(['rns', 'rs'], $this->t1->fresh()->typesPdv());

        // Tout coché : aucune restriction
        $this->majCompteTdp(['rns', 'rs', 'kiosque']);
        $this->assertNull($this->t1->fresh()->types_pdv);
        $this->actingAs($this->admin)->get(route('admin.users', ['edit' => $this->tdp->id]))->assertOk()->assertSee('Types de PDV reçus');
    }

    public function test_saisie_refusee_pour_un_type_de_pdv_non_recu(): void
    {
        Pdv::create(['numero' => '70000099', 'responsable' => 'Kiosque gare', 'type' => 'kiosque']);
        Pdv::create(['numero' => '70011842', 'responsable' => 'Boutique', 'type' => 'rns']);
        Pdv::create(['numero' => '70000077', 'responsable' => 'Sans type']);
        $this->majCompteTdp(['rns', 'rs']);
        $commercial = User::factory()->create(['username' => 'awa', 'role' => 'commercial', 'tete_de_pont_id' => $this->t1->id]);

        $this->saisir($this->tdp, '70000099')->assertSessionHas('error', fn ($m) => str_contains($m, 'Kiosque') && str_contains($m, 'RNS, RS'));
        $this->saisir($commercial, '70000099')->assertSessionHas('error');
        $this->assertSame(0, Operation::count());

        $this->saisir($commercial, '70011842')->assertSessionMissing('error');
        $this->saisir($this->tdp, '70000077')->assertSessionMissing('error');
        $this->saisir($this->tdp, '70000055')->assertSessionMissing('error'); // nouveau PDV, type inconnu
        $this->assertSame(3, Operation::count());
    }
}
