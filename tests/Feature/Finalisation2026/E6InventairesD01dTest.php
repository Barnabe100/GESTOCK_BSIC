<?php

namespace Tests\Feature\Finalisation2026;

use App\Exports\EtatInventaireExport;
use App\Inventaires\EtatInventaire;
use App\Models\ArticleCommande;
use App\Models\Commande;
use App\Models\Fournisseur;
use App\Models\Inventaire;
use App\TableauxDeBord\Espaces;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Str;
use Maatwebsite\Excel\Facades\Excel;
use Tests\Feature\Inventaire\OutilsInventaire;
use Tests\TestCase;

/**
 * D-01d : état d'inventaire (PDF, Excel), reliquats de commandes à l'examen,
 * nouveaux espaces de tableau de bord ControleurStock et ValidateurInventaire.
 */
class E6InventairesD01dTest extends TestCase
{
    use OutilsInventaire;
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->preparerInventaire();
    }

    private function inventaireSoumisAvecEcart(): array
    {
        $a = $this->article('Agrafes', 10);
        $b = $this->article('Bloc-notes', 4);
        $i = $this->creer(Inventaire::TYPE_PARTIEL, [$a, $b]);
        $this->demarrer($i);
        $this->compter($i, [$a->id => 8, $b->id => 4]);
        $this->soumettre($i)->assertSessionHas('success');

        return [$i->fresh(), $a, $b];
    }

    public function test_etat_d_inventaire_donnees_figees_et_exports(): void
    {
        [$i, $a] = $this->inventaireSoumisAvecEcart();

        $donnees = EtatInventaire::donnees($i);
        $this->assertSame($i->reference, $donnees['entete']['reference']);
        $ligne = collect($donnees['lignes'])->firstWhere('libelle', 'Agrafes');
        $this->assertSame([10, 8, -2], [$ligne['theorique'], $ligne['physique'], $ligne['ecart']]);
        $this->assertSame(['articles' => 2, 'comptes' => 2, 'non_comptes' => 0, 'surplus' => 0, 'manques' => 2], $donnees['totaux']);

        $pdf = $this->actingAs($this->controleur)->get(route('inventaires.etat.pdf', $i))->assertOk();
        $this->assertStringContainsString('application/pdf', (string) $pdf->headers->get('content-type'));

        Excel::fake();
        $this->actingAs($this->validateur)->get(route('inventaires.etat.excel', $i))->assertOk();
        Excel::assertDownloaded('etat_inventaire_'.$i->reference.'.xlsx', function (EtatInventaireExport $export) {
            $lignes = $export->array();

            return $lignes[6][0] === 'CODE' && collect($lignes)->contains(fn ($l) => ($l[1] ?? null) === 'Agrafes' && ($l[5] ?? null) === -2);
        });

        $this->actingAs($this->compte(['Demandeur']))->get(route('inventaires.etat.pdf', $i))->assertForbidden();
        $this->actingAs($this->controleur)->get(route('inventaires.show', $i))->assertSee('data-action="etat-pdf"', false);
    }

    public function test_reliquats_des_commandes_ouvertes_a_l_examen(): void
    {
        [$i, $a, $b] = $this->inventaireSoumisAvecEcart();
        $commande = Commande::forceCreate(['numero_bon_commande' => 'BC-'.Str::random(5), 'date' => '2026-11-01', 'montant' => 300,
            'fournisseur_id' => Fournisseur::factory()->create()->id, 'statut' => 'Prête pour validation', 'validation' => 1, 'livraison' => 0, 'archiver' => 0]);
        ArticleCommande::create(['commande_id' => $commande->id, 'article_id' => $a->id, 'quantite' => 5, 'prix_unitaire' => 60, 'quantite_livree' => 2, 'quantite_restante' => 3]);

        $this->assertSame([$a->id => 3], EtatInventaire::reliquats([$a->id, $b->id]));
        $this->actingAs($this->validateur)->get(route('inventaires.validation', $i))->assertOk()
            ->assertSee('id="reliquats-commandes"', false)->assertSee('Agrafes : 3 unité(s) restant à recevoir');

        // Une commande close n'a plus de reliquat ouvert.
        $commande->forceFill(['statut' => Commande::STATUT_SOLDEE])->save();
        $this->assertSame([], EtatInventaire::reliquats([$a->id]));
    }

    public function test_nouveaux_espaces_de_tableau_de_bord_independants(): void
    {
        [$i] = $this->inventaireSoumisAvecEcart();

        $this->assertContains('controleur-stock', Espaces::accessibles($this->controleur));
        $this->assertContains('validateur-inventaire', Espaces::accessibles($this->validateur));
        $this->assertNotContains('controleur-stock', Espaces::accessibles($this->gestionnaire));
        $this->assertNotContains('validateur-inventaire', Espaces::accessibles($this->superAdmin), 'Aucun accès implicite du SuperAdmin.');

        $this->actingAs($this->controleur)->get(route('dashboard', ['espace' => 'controleur-stock']))->assertOk()
            ->assertSee('Inventaires physiques')->assertSee($i->reference);
        $this->actingAs($this->validateur)->get(route('dashboard', ['espace' => 'validateur-inventaire']))->assertOk()
            ->assertSee('Validation des inventaires')->assertSee(route('inventaires.validation', $i->ulid), false);
        $this->actingAs($this->gestionnaire)->get(route('dashboard', ['espace' => 'controleur-stock']))->assertForbidden();

        // Participant (le ControleurStock qui cumule le rôle de validateur) : décision impossible, signalée.
        $this->controleur->assignRole('ValidateurInventaire');
        $this->actingAs($this->controleur->fresh())->get(route('dashboard', ['espace' => 'validateur-inventaire']))->assertOk()
            ->assertSee('Participation : décision impossible');
    }
}
