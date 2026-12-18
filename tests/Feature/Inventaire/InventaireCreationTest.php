<?php

namespace Tests\Feature\Inventaire;

use App\Models\HistoriqueInventaire;
use App\Models\Inventaire;
use App\Models\InventaireLigne;
use App\Models\MouvementStock;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;
use Tests\Support\EtatStockHistorique;

/** Module Inventaire : constitution des inventaires (général, partiel, exclusivité). */
class InventaireCreationTest extends TestCase
{
    use OutilsInventaire;
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->preparerInventaire();
    }

    public function test_inventaire_general_actifs_et_archives_avec_stock_seulement(): void
    {
        $actif = $this->article('Actif', 5);
        $actifVide = $this->article('Actif vide', 0);
        $archiveAvecStock = $this->article('Archivé avec stock', 3, 100, true);
        $archiveSansStock = $this->article('Archivé sans stock', 0, 100, true);
        // Archivé dont seule la projection porte du stock (écart historique) : inclus.
        $archiveProjection = $this->article('Archivé projection', 0, 100, true);
        EtatStockHistorique::poser($archiveProjection, ['stock_disponible' => 2]);

        $i = $this->creer(Inventaire::TYPE_GENERAL);

        $this->assertSame(Inventaire::BROUILLON, $i->statut);
        $this->assertMatchesRegularExpression('/^INV-\d{4}-\d{4}$/', $i->reference);
        $ids = InventaireLigne::where('inventaire_id', $i->id)->pluck('article_id')->sort()->values()->all();
        $this->assertSame(collect([$actif, $actifVide, $archiveAvecStock, $archiveProjection])->pluck('id')->sort()->values()->all(), $ids);
        $this->assertNotContains($archiveSansStock->id, $ids);
        // Lignes non comptées, aucun stock modifié, aucun mouvement.
        $this->assertSame(4, InventaireLigne::where('inventaire_id', $i->id)->where('statut_comptage', 'NON_COMPTE')->whereNull('quantite_physique')->count());
        $this->assertSame(0, MouvementStock::count());
        $this->assertTrue(HistoriqueInventaire::where('inventaire_id', $i->id)->where('action', 'creation')->exists());
    }

    public function test_inventaire_partiel_avec_selection_puis_ajout_et_retrait(): void
    {
        $a = $this->article('Agrafes');
        $b = $this->article('Bloc-notes');
        $c = $this->article('Crayons');

        $i = $this->creer(Inventaire::TYPE_PARTIEL, [$a, $b]);
        $this->assertSame([$a->id, $b->id], InventaireLigne::where('inventaire_id', $i->id)->orderBy('article_id')->pluck('article_id')->all());

        $this->actingAs($this->controleur)->from('/x')->post(route('inventaires.articles.ajouter', $i), ['articles' => [$c->id, $a->id]])
            ->assertSessionHas('success', '1 article(s) ajouté(s) à l’inventaire.');
        $this->assertSame(3, InventaireLigne::where('inventaire_id', $i->id)->count());

        $lb = $this->ligne($i, $b);
        $this->actingAs($this->controleur)->from('/x')->delete(route('inventaires.lignes.retirer', [$i, $lb->id]))->assertSessionHas('success');
        $this->assertFalse(InventaireLigne::whereKey($lb->id)->exists());
        $this->assertTrue(HistoriqueInventaire::where('inventaire_id', $i->id)->where('action', 'retrait_article')->where('article', 'Bloc-notes')->exists());
        $this->assertTrue(HistoriqueInventaire::where('inventaire_id', $i->id)->where('action', 'ajout_articles')->exists());
    }

    public function test_ligne_comptee_ne_peut_pas_etre_retiree(): void
    {
        $a = $this->article('Agrafes');
        $i = $this->creer(Inventaire::TYPE_PARTIEL, [$a]);
        $this->demarrer($i);
        $this->compter($i, [$a->id => 10]);
        $this->actingAs($this->controleur)->from('/x')->delete(route('inventaires.lignes.retirer', [$i, $this->ligne($i, $a)->id]))
            ->assertSessionHas('error', 'Cet article a déjà été compté : il ne peut plus être retiré de l’inventaire.');
    }

    public function test_article_deja_engage_refuse_dans_un_autre_inventaire(): void
    {
        $a = $this->article('Agrafes');
        $b = $this->article('Bloc-notes');
        $premier = $this->creer(Inventaire::TYPE_PARTIEL, [$a]);

        $this->actingAs($this->controleur)->from('/inventaires/creer')->post(route('inventaires.store'), [
            'type' => 'PARTIEL', 'date_debut' => now()->toDateString(), 'date_fin' => now()->toDateString(), 'articles' => [$a->id, $b->id],
        ])->assertSessionHas('error')->assertSessionHas('details_refus', ['Agrafes ('.$premier->reference.')']);
        $this->assertSame(1, Inventaire::count());

        // Inventaire général refusé tant qu'un article est engagé.
        $this->actingAs($this->controleur)->from('/x')->post(route('inventaires.store'), [
            'type' => 'GENERAL', 'date_debut' => now()->toDateString(), 'date_fin' => now()->toDateString(),
        ])->assertSessionHas('error');
        $this->assertSame(1, Inventaire::count());

        // Ajout dans un autre inventaire partiel : refusé aussi.
        $second = $this->creer(Inventaire::TYPE_PARTIEL, [$b]);
        $this->actingAs($this->controleur)->from('/x')->post(route('inventaires.articles.ajouter', $second), ['articles' => [$a->id]])
            ->assertSessionHas('error');
        $this->assertSame(1, InventaireLigne::where('inventaire_id', $second->id)->count());
    }

    public function test_exclusivite_garantie_en_base_par_l_index_unique(): void
    {
        $a = $this->article('Agrafes');
        $i = $this->creer(Inventaire::TYPE_PARTIEL, [$a]);
        $autre = Inventaire::create(['reference' => 'INV-TEST-0001', 'type' => 'PARTIEL', 'date_debut' => now(), 'date_fin' => now(), 'statut' => 'BROUILLON', 'cree_par' => $this->controleur->id]);

        $this->expectException(UniqueConstraintViolationException::class);
        InventaireLigne::insert(['inventaire_id' => $autre->id, 'article_id' => $a->id, 'article_engage' => $a->id,
            'article_libelle' => 'Agrafes', 'statut_comptage' => 'NON_COMPTE', 'regularisation_projection' => false]);
    }

    public function test_article_libere_apres_abandon_et_apres_validation(): void
    {
        $a = $this->article('Agrafes');
        $i = $this->creer(Inventaire::TYPE_PARTIEL, [$a]);
        $this->actingAs($this->controleur)->from('/x')->put(route('inventaires.abandonner', $i), ['motif_abandon' => 'Erreur de périmètre'])->assertSessionHas('success');
        $this->assertNull($this->ligne($i, $a)->article_engage);

        $j = $this->inventaireSoumis([[$a, 10]]);
        $this->valider($j)->assertSessionHas('success');
        $this->assertNull($this->ligne($j, $a)->article_engage);

        $k = $this->creer(Inventaire::TYPE_PARTIEL, [$a]);
        $this->assertSame(1, InventaireLigne::where('inventaire_id', $k->id)->count());
    }

    public function test_article_archive_sans_stock_refuse_en_partiel_et_dates_controlees(): void
    {
        $archive = $this->article('Ancien', 0, 100, true);
        $this->actingAs($this->controleur)->from('/x')->post(route('inventaires.store'), [
            'type' => 'PARTIEL', 'date_debut' => now()->toDateString(), 'date_fin' => now()->toDateString(), 'articles' => [$archive->id],
        ])->assertSessionHasErrors('articles');

        $this->actingAs($this->controleur)->from('/x')->post(route('inventaires.store'), [
            'type' => 'PARTIEL', 'date_debut' => now()->toDateString(), 'date_fin' => now()->subDay()->toDateString(),
        ])->assertSessionHasErrors(['date_fin' => 'La date de fin doit être postérieure ou égale à la date de début.']);
        $this->assertSame(0, Inventaire::count());
    }

    public function test_ecrans_de_creation_et_de_selection(): void
    {
        $a = $this->article('Agrafes');
        $b = $this->article('Bloc-notes');
        $this->actingAs($this->controleur)->get(route('inventaires.create'))->assertOk()
            ->assertSee('Créer un inventaire')->assertSee('Agrafes')->assertSee('Participants');
        $i = $this->creer(Inventaire::TYPE_PARTIEL, [$a]);
        $this->actingAs($this->controleur)->get(route('inventaires.selection', $i))->assertOk()
            ->assertSee('Bloc-notes')->assertDontSee('value="'.$a->id.'"', false);
    }
}
