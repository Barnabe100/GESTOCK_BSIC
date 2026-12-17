<?php

namespace Tests\Feature\Stock;

use App\Models\Article;
use App\Models\ArticleDemande;
use App\Models\Demande;
use App\Models\Inventaire;
use App\Models\MouvementStock;
use App\Models\RegularisationStockInitial as JournalRegularisation;
use App\Models\User;
use Illuminate\Foundation\Testing\DatabaseMigrations;
use Illuminate\Support\Facades\DB;
use Tests\Feature\Inventaire\OutilsInventaire;
use Tests\Support\RequeteDansUnAutreProcessus;
use Tests\TestCase;

/**
 * H2c-0 : concurrence réelle (seconde connexion dans un processus PHP séparé,
 * vraies routes HTTP) sur les chemins d'écriture que les tests existants
 * n'éprouvaient pas face à une livraison simultanée : paramétrage, mise au
 * rebut, validation d'inventaire, et double régularisation d'un stock initial
 * négatif.
 *
 * Schéma commun : la première opération s'exécute dans une transaction
 * ouverte (verrou de l'article conservé), la seconde démarre dans l'autre
 * processus et doit ATTENDRE ; après validation de la première, la seconde
 * relit l'état réel. DatabaseMigrations : les données doivent être validées
 * pour être visibles de l'autre connexion (base de test isolée).
 */
class H2c0ConcurrenceTest extends TestCase
{
    use DatabaseMigrations;
    use OutilsInventaire;
    use RequeteDansUnAutreProcessus;

    protected function setUp(): void
    {
        parent::setUp();
        $this->preparerInventaire();
    }

    /** @param list<array{0: Article, 1: int}> $lignes */
    private function demandePrete(array $lignes): Demande
    {
        $d = Demande::factory()->create(['user_id' => User::factory()->create()->id, 'statut' => 'En attente livraison',
            'validation_superieur' => 1, 'validation_gestionnaire' => 1, 'validation_finale' => 1, 'livraison' => 0]);
        foreach ($lignes as [$article, $q]) {
            ArticleDemande::factory()->create(['demande_id' => $d->id, 'article_id' => $article->id, 'quantite' => $q, 'quantite_accordee' => $q]);
        }

        return $d;
    }

    /**
     * Livraison dans une transaction ouverte, puis $seconde dans l'autre
     * processus (qui doit attendre le verrou), puis validation de la première.
     */
    private function pendantUneLivraison(Demande $d, int $utilisateurId, string $methode, string $uri, array $donnees): array
    {
        DB::beginTransaction();
        $this->actingAs($this->gestionnaire)->from('/x')->post(route('demandes.livrer', $d))->assertSessionHas('success', 'Demande livrée');

        $autre = $this->requeteDansUnAutreProcessus($utilisateurId, $methode, $uri, $donnees);
        usleep(800_000);
        $this->assertTrue($autre->isRunning(), 'La seconde opération doit attendre le verrou de l’article.');

        DB::commit();

        return $this->resultatProcessus($autre);
    }

    private function chemin(string $url): string
    {
        return (string) parse_url($url, PHP_URL_PATH);
    }

    public function test_parametrage_pendant_une_livraison_aucune_mise_a_jour_perdue(): void
    {
        $a = $this->article('Ramette', 10, 100);   // cohérent, sans mouvement
        $d = $this->demandePrete([[$a, 4]]);

        // Le Gestionnaire paramètre le même article (nouveau prix, stock initial
        // inchangé à l'écran) pendant la livraison.
        $r = $this->pendantUneLivraison($d, $this->gestionnaire->id, 'POST', $this->chemin(route('articles.update', $a->id)),
            ['_method' => 'PUT', 'prix_unitaire' => 150, 'stock_initial' => 10, 'stock_securite' => 2]);

        $this->assertSame('Stock paramétré avec succès.', $r['success'] ?? null, $r['brut']);
        $a->refresh();
        $this->assertSame([10, 6], [(int) $a->stock_initial, (int) $a->stock_disponible], 'La sortie n’est pas écrasée par le paramétrage.');
        $this->assertEquals(150, $a->prix_unitaire);
        $this->assertSame(1, MouvementStock::where('type', 'SORTIE')->count());
    }

    public function test_parametrage_du_stock_initial_pendant_une_livraison_refuse_apres_relecture(): void
    {
        $a = $this->article('Classeur', 10, 100);
        $d = $this->demandePrete([[$a, 4]]);

        // Écran ouvert avant la livraison : l'article n'avait alors aucun mouvement.
        $r = $this->pendantUneLivraison($d, $this->gestionnaire->id, 'POST', $this->chemin(route('articles.update', $a->id)),
            ['_method' => 'PUT', 'prix_unitaire' => 100, 'stock_initial' => 25, 'stock_securite' => 2]);

        $this->assertArrayHasKey('stock_initial', $r['errors'] ?? [], $r['brut']);
        $this->assertStringContainsString('mouvements de stock', $r['errors']['stock_initial'][0]);
        $a->refresh();
        $this->assertSame([10, 6], [(int) $a->stock_initial, (int) $a->stock_disponible], 'Aucun paramétrage tardif.');
    }

    public function test_mise_au_rebut_pendant_une_livraison_jamais_de_stock_negatif(): void
    {
        $a = $this->article('Toner', 5, 100);
        $d = $this->demandePrete([[$a, 4]]);

        $r = $this->pendantUneLivraison($d, $this->gestionnaire->id, 'POST', $this->chemin(route('articles.rebut', $a->id)),
            ['_method' => 'PUT', 'quantite' => 3, 'motif' => 'Casse', 'date_rebut' => now()->toDateString()]);

        $this->assertSame('Stock insuffisant', $r['error'] ?? null, $r['brut']);
        $this->assertSame(1, (int) $a->fresh()->stock_disponible);
        $this->assertSame([1, 0], [MouvementStock::where('type', 'SORTIE')->count(), MouvementStock::where('type', 'REBUT')->count()]);
    }

    /**
     * Comportement ACTUEL constaté en H2c-0 (REPEATABLE READ) : la validation
     * simultanée est refusée à tort (« stock disponible modifié hors
     * mouvement »), car elle lit la projection à jour (lecture verrouillante)
     * mais calcule le registre sur une image antérieure à la livraison. Le refus
     * est SÛR : aucune écriture. Une nouvelle tentative donne le bon résultat.
     * Ce test exige seulement l'absence d'écriture incorrecte ; il reste valable
     * après la correction prévue en H2c-5 (voir le test cible ci-dessous).
     */
    public function test_validation_d_inventaire_pendant_une_livraison_jamais_d_ecriture_incorrecte(): void
    {
        $a = $this->article('Agrafes', 10, 100);
        $i = $this->inventaireSoumis([[$a, 8]]);      // manque de 2 constaté au comptage
        $d = $this->demandePrete([[$a, 3]]);

        $r = $this->pendantUneLivraison($d, $this->validateur->id, 'POST', $this->chemin(route('inventaires.valider', $i)), ['_method' => 'PUT']);

        if (($r['success'] ?? null) === null) {
            // Refus propre : rien n'est écrit, l'inventaire reste à valider.
            $this->assertNotNull($r['error'] ?? null, $r['brut']);
            $this->assertSame(Inventaire::A_VALIDER, $i->fresh()->statut);
            $this->assertSame(0, MouvementStock::where('type', 'AJUSTEMENT')->count());
            $this->assertSame([7, 7], [$this->registre($a), (int) $a->fresh()->stock_disponible], 'Seule la livraison est écrite.');
            // Nouvelle tentative, une fois la livraison validée.
            $this->valider($i)->assertSessionHas('success');
        }

        // Livraison de 3 après le comptage, puis ajustement du seul écart constaté (−2) : 10 − 3 − 2 = 5.
        $this->assertSame(Inventaire::VALIDE, $i->fresh()->statut);
        $ajustement = MouvementStock::where('type', 'AJUSTEMENT')->sole();
        $this->assertSame(['-', 2], [$ajustement->sens, (int) $ajustement->quantite]);
        $this->assertSame([5, 5], [$this->registre($a), (int) $a->fresh()->stock_disponible]);
    }

    /** Comportement CIBLE (H2c-5) : la validation simultanée réussit sans relance. */
    public function test_cible_h2c5_validation_d_inventaire_simultanee_reussit_sans_relance(): void
    {
        $this->markTestSkipped('Comportement cible de H2c-5 (registre relu après verrouillage) : à activer avec H2c-5.');

        $a = $this->article('Agrafes', 10, 100);
        $i = $this->inventaireSoumis([[$a, 8]]);
        $d = $this->demandePrete([[$a, 3]]);

        $r = $this->pendantUneLivraison($d, $this->validateur->id, 'POST', $this->chemin(route('inventaires.valider', $i)), ['_method' => 'PUT']);

        $this->assertNotNull($r['success'] ?? null, $r['brut']);
        $this->assertSame([5, 5], [$this->registre($a), (int) $a->fresh()->stock_disponible]);
    }

    public function test_deux_regularisations_simultanees_du_meme_stock_initial_negatif(): void
    {
        $a = $this->article('Agrafeuse', 0, 4000);
        DB::table('articles')->where('id', $a->id)->update(['stock_initial' => -5, 'stock_disponible' => 4]);
        $donnees = ['stock_initial' => 3, 'motif' => 'Inventaire de reprise du 01/01/2026'];

        DB::beginTransaction();
        $this->actingAs($this->superAdmin)->from('/x')->post(route('articles.stock_initial.regulariser', $a->id), $donnees)->assertSessionHasNoErrors();
        $autre = $this->requeteDansUnAutreProcessus($this->superAdmin->id, 'POST', $this->chemin(route('articles.stock_initial.regulariser', $a->id)),
            ['stock_initial' => 7, 'motif' => 'Inventaire de reprise du 01/01/2026']);
        usleep(800_000);
        $this->assertTrue($autre->isRunning(), 'La seconde régularisation doit attendre le verrou de l’article.');
        DB::commit();
        $r = $this->resultatProcessus($autre);

        $this->assertArrayHasKey('stock_initial', $r['errors'] ?? [], $r['brut']);
        $a->refresh();
        $this->assertSame([3, 4], [(int) $a->stock_initial, (int) $a->stock_disponible]);
        $this->assertSame(1, JournalRegularisation::count());
        $this->assertSame(0, MouvementStock::count());
    }
}
