<?php

namespace Tests\Feature\Finalisation2026;

use App\Models\Agence;
use App\Models\ArticleCommande;
use App\Models\ArticleDemande;
use App\Models\Commande;
use App\Models\Demande;
use App\Models\Fournisseur;
use App\Models\User;
use App\Support\ListesPaginees;
use Database\Seeders\RolesAndPermissionsSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Pagination\LengthAwarePaginator;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Tests\Support\EtatStockHistorique;
use Tests\TestCase;

/**
 * Mission complémentaire, point 3 : listes historiques des demandes
 * paginées et filtrées côté serveur, périmètres conservés, nombre de
 * requêtes indépendant du volume (aucune requête par ligne).
 */
class F3PaginationListesTest extends TestCase
{
    use RefreshDatabase;

    private Agence $agence;

    private User $gestionnaire;

    private User $demandeur;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed(RolesAndPermissionsSeeder::class);
        $this->agence = Agence::factory()->create();
        $this->gestionnaire = $this->compte(['Demandeur', 'Gestionnaire']);
        $this->demandeur = $this->compte(['Demandeur']);
    }

    private function compte(array $roles, array $attr = []): User
    {
        $u = User::factory()->create(array_merge(['agence_id' => $this->agence->id], $attr));
        $u->assignRole($roles);

        return $u;
    }

    private function demandes(int $n, array $attr = []): \Illuminate\Support\Collection
    {
        $article = EtatStockHistorique::fabrique(['stock_disponible' => 50]);

        return collect(range(1, $n))->map(function () use ($attr, $article) {
            $d = Demande::factory()->create(array_merge(['user_id' => $this->demandeur->id, 'statut' => 'En attente gestionnaire',
                'validation_superieur' => 1, 'archiver' => 0], $attr));
            ArticleDemande::factory()->create(['demande_id' => $d->id, 'article_id' => $article->id, 'quantite' => 2]);

            return $d;
        });
    }

    public function test_liste_des_demandes_paginee_cote_serveur(): void
    {
        $this->demandes(ListesPaginees::PAR_PAGE + 7);

        $page1 = $this->actingAs($this->gestionnaire)->get(route('demandes.index'))->assertOk();
        $demandes = $page1->viewData('demandes');
        $this->assertInstanceOf(LengthAwarePaginator::class, $demandes);
        $this->assertSame(ListesPaginees::PAR_PAGE + 7, $demandes->total());
        $this->assertCount(ListesPaginees::PAR_PAGE, $demandes->items());
        $page1->assertSee('data-pagination="demandes"', false)->assertSee('data-filtres="demandes"', false)
            ->assertDontSee('table table-bordered table-striped datatable', false);

        $page2 = $this->actingAs($this->gestionnaire)->get(route('demandes.index', ['page' => 2]))->assertOk()->viewData('demandes');
        $this->assertCount(7, $page2->items());
        $this->assertEmpty(array_intersect($demandes->pluck('id')->all(), $page2->pluck('id')->all()), 'Pages disjointes.');
    }

    public function test_filtres_recherche_statut_et_periode_executes_cote_serveur(): void
    {
        [$a, $b, $c] = $this->demandes(3)->all();
        $a->forceFill(['objet' => 'Cartouches imprimante', 'date' => '2026-10-05'])->save();
        $b->forceFill(['objet' => 'Ramettes de papier', 'date' => '2026-11-20', 'statut' => 'En attente validation finale'])->save();
        $c->forceFill(['objet' => 'Agrafes', 'date' => '2026-12-01'])->save();

        $ids = fn (array $f) => $this->actingAs($this->gestionnaire)->get(route('demandes.index', $f))->assertOk()->viewData('demandes')->pluck('id')->sort()->values()->all();

        $this->assertSame([$a->id], $ids(['q' => 'cartouche']));
        $this->assertSame([$b->id], $ids(['q' => $b->fresh()->numero]));
        $this->assertSame([$b->id], $ids(['statut' => 'En attente validation finale']));
        $this->assertSame([$b->id, $c->id], $ids(['du' => '2026-11-01']));
        $this->assertSame([$a->id, $b->id], $ids(['au' => '2026-11-30']));
        // Valeurs invalides : ignorées, jamais exécutées ; caractères joker neutralisés.
        $this->assertSame([$a->id, $b->id, $c->id], $ids(['du' => 'pas-une-date', 'q' => str_repeat('x', 300)]));
        $this->assertSame([], $ids(['q' => '%']));
        // Les filtres sont conservés dans les liens de pagination.
        $this->actingAs($this->gestionnaire)->get(route('demandes.index', ['q' => 'Agrafes']))->assertSee('value="Agrafes"', false);
    }

    public function test_les_filtres_ne_franchissent_jamais_le_perimetre(): void
    {
        $autre = $this->compte(['Demandeur']);
        $mienne = $this->demandes(1, ['user_id' => $autre->id, 'objet' => 'Toner partagé'])->first();
        $this->demandes(1, ['objet' => 'Toner partagé']);

        // Demandeur (non gestionnaire) : ses demandes seulement, même avec une recherche.
        $vues = $this->actingAs($autre)->get(route('demandes.index', ['q' => 'Toner']))->assertOk()->viewData('demandes');
        $this->assertSame([$mienne->id], $vues->pluck('id')->all());
        $this->assertSame([$mienne->id], $this->actingAs($autre)->get(route('mes.demandes', ['q' => 'Toner']))->viewData('demandes')->pluck('id')->all());

        // Demandes de l'entité : jamais celles d'une autre entité.
        $ailleurs = User::factory()->create(['agence_id' => Agence::factory()->create()->id]);
        $ailleurs->assignRole('Demandeur');
        $etrangere = $this->demandes(1, ['user_id' => $ailleurs->id, 'objet' => 'Toner partagé'])->first();
        $entite = $this->actingAs($autre)->get(route('demandes.organisation', ['q' => 'Toner']))->assertOk()->viewData('demandes');
        $this->assertInstanceOf(LengthAwarePaginator::class, $entite);
        $this->assertNotContains($etrangere->id, $entite->pluck('id')->all());
        $this->assertContains($mienne->id, $entite->pluck('id')->all());
    }

    public function test_onglet_receptionnees_du_gestionnaire_pagine_avec_ancre(): void
    {
        $this->demandes(ListesPaginees::PAR_PAGE + 2, ['statut' => 'Livrée - Demande clôturée', 'validation_finale' => 1, 'validation_gestionnaire' => 1]);

        $page = $this->actingAs($this->gestionnaire)->get(route('demandes.gestionnaire'))->assertOk();
        $cloturees = $page->viewData('cloturees');
        $this->assertSame(ListesPaginees::PAR_PAGE + 2, $cloturees->total());
        $this->assertCount(ListesPaginees::PAR_PAGE, $cloturees->items());
        $this->assertStringContainsString('page_cloturees=2', $cloturees->nextPageUrl());
        $this->assertStringContainsString('#cloturees', $cloturees->nextPageUrl());

        $suite = $this->actingAs($this->gestionnaire)->get(route('demandes.gestionnaire', ['page_cloturees' => 2]))->viewData('cloturees');
        $this->assertCount(2, $suite->items());
    }

    public function test_nombre_de_requetes_independant_du_volume(): void
    {
        $compter = function (string $url): int {
            DB::flushQueryLog();
            DB::enableQueryLog();
            $this->actingAs($this->gestionnaire)->get($url)->assertOk();
            $n = count(DB::getQueryLog());
            DB::disableQueryLog();

            return $n;
        };

        $this->demandes(3);
        $compter(route('demandes.index')); // chauffe : cache des permissions et de la configuration
        $peu = $compter(route('demandes.index'));
        $this->demandes(30);
        $this->assertSame($peu, $compter(route('demandes.index')), 'Liste des demandes : aucune requête par ligne.');

        $fournisseur = Fournisseur::factory()->create();
        $commande = function () use ($fournisseur) {
            $c = Commande::forceCreate(['numero_bon_commande' => 'BC-'.Str::random(8), 'date' => '2026-11-01', 'montant' => 100,
                'fournisseur_id' => $fournisseur->id, 'statut' => 'Prête pour validation', 'validation' => 1, 'livraison' => 0, 'archiver' => 0]);
            ArticleCommande::create(['commande_id' => $c->id, 'article_id' => EtatStockHistorique::fabrique(['stock_disponible' => 0])->id,
                'quantite' => 2, 'prix_unitaire' => 50, 'quantite_livree' => 0, 'quantite_restante' => 2]);
        };
        foreach (range(1, 3) as $_) {
            $commande();
        }
        $compter(route('commandes.index'));
        $peuCommandes = $compter(route('commandes.index'));
        foreach (range(1, 20) as $_) {
            $commande();
        }
        $this->assertSame($peuCommandes, $compter(route('commandes.index')), 'Liste des commandes : aucune requête par ligne.');
    }
}
