<?php

namespace Tests\Feature\Stock;

use App\Demandes\JournalDemandes;
use App\Models\Article;
use App\Models\ArticleDemande;
use App\Models\Demande;
use App\Models\HistoriqueDemande;
use App\Models\MouvementStock;
use App\Models\User;
use Illuminate\Foundation\Testing\DatabaseMigrations;
use Illuminate\Support\Facades\DB;
use RuntimeException;
use Tests\Feature\Inventaire\OutilsInventaire;
use Tests\Support\RequeteDansUnAutreProcessus;
use Tests\TestCase;

/**
 * H2c-4 : livraison et transactions RÉELLES (DatabaseMigrations) :
 * - interblocage transitoire après une première sortie : opération rejouée,
 *   une seule série de sorties et un seul journal ;
 * - interblocage persistant : 3 tentatives, aucune trace ;
 * - article supprimé PENDANT la livraison (autre connexion) : refus, aucune
 *   écriture (anomalie de H2c-0, échoue avant la correction).
 * La concurrence livraison/livraison est couverte par L14/LivraisonConcurrenceTest.
 */
class H2c4LivraisonTransactionsTest extends TestCase
{
    use DatabaseMigrations;
    use OutilsInventaire;
    use RequeteDansUnAutreProcessus;

    protected function setUp(): void
    {
        parent::setUp();
        $this->preparerInventaire();
    }

    protected function tearDown(): void
    {
        while (DB::transactionLevel() > 0) {
            DB::rollBack();
        }
        parent::tearDown();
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

    /** Interblocage simulé à la 2e sortie (une première sortie déjà écrite), pour les $n premières tentatives. */
    private function interblocages(int $n): \stdClass
    {
        $compteur = (object) ['sorties' => 0, 'tentatives' => 0];
        MouvementStock::creating(function () use ($compteur, $n) {
            if (++$compteur->sorties % 2 === 0 && $compteur->tentatives < $n) {
                $compteur->tentatives++;
                throw new RuntimeException('Deadlock found when trying to get lock; try restarting transaction');
            }
        });

        return $compteur;
    }

    private function journaux(Demande $d): int
    {
        return HistoriqueDemande::where('demande_id', $d->id)->where('action', JournalDemandes::LIVRAISON)->count();
    }

    public function test_interblocage_transitoire_operation_rejouee_une_seule_livraison(): void
    {
        [$a, $b] = [$this->article('A', 10), $this->article('B', 10)];
        $d = $this->demandePrete([[$a, 3], [$b, 2]]);
        $compteur = $this->interblocages(1);

        $this->actingAs($this->gestionnaire)->from('/x')->post(route('demandes.livrer', $d))->assertSessionHas('success', 'Demande livrée');

        $this->assertSame(1, $compteur->tentatives);
        $this->assertSame([7, 8, 2, 1, 1], [(int) $a->fresh()->stock_disponible, (int) $b->fresh()->stock_disponible,
            MouvementStock::where('type', 'SORTIE')->count(), (int) $d->fresh()->livraison, $this->journaux($d)], 'Aucun doublon.');
    }

    public function test_interblocage_persistant_trois_tentatives_aucune_trace(): void
    {
        [$a, $b] = [$this->article('A', 10), $this->article('B', 10)];
        $d = $this->demandePrete([[$a, 3], [$b, 2]]);
        $compteur = $this->interblocages(99);

        $this->withoutExceptionHandling();
        try {
            $this->actingAs($this->gestionnaire)->from('/x')->post(route('demandes.livrer', $d));
            $this->fail('L’interblocage persistant devait faire échouer la livraison.');
        } catch (RuntimeException $e) {
            $this->assertStringContainsString('Deadlock', $e->getMessage());
        }

        $this->assertSame(3, $compteur->tentatives);
        $this->assertSame([10, 10, 0, 0, 'En attente livraison', 0], [(int) $a->fresh()->stock_disponible, (int) $b->fresh()->stock_disponible,
            MouvementStock::count(), (int) $d->fresh()->livraison, $d->fresh()->statut, $this->journaux($d)]);
    }

    /**
     * L'article est supprimé (SQL direct, contraintes désactivées) par une autre
     * connexion PENDANT la livraison : celle-ci a déjà verrouillé la demande et
     * ses lignes et attend le verrou de l'article ; à la validation de la
     * suppression, elle relit sous verrou et ne le trouve plus.
     */
    public function test_article_supprime_pendant_la_livraison_refus_et_aucune_ecriture(): void
    {
        $a = $this->article('Présent', 10);
        $disparu = $this->article('Disparu', 10);
        $d = $this->demandePrete([[$a, 2], [$disparu, 3]]);

        DB::beginTransaction();
        DB::statement('SET FOREIGN_KEY_CHECKS=0');
        Article::whereKey($disparu->id)->lockForUpdate()->first();          // la suppression tient le verrou de l'article
        DB::table('articles')->where('id', $disparu->id)->delete();
        $livraison = $this->requeteDansUnAutreProcessus($this->gestionnaire->id, 'POST', (string) parse_url(route('demandes.livrer', $d), PHP_URL_PATH));
        usleep(800_000);
        $this->assertTrue($livraison->isRunning(), 'La livraison attend le verrou de l’article en cours de suppression.');
        DB::commit();
        DB::statement('SET FOREIGN_KEY_CHECKS=1');
        $r = $this->resultatProcessus($livraison);

        $this->assertNull($r['success'] ?? null, $r['brut']);
        $this->assertStringContainsString('introuvable', (string) ($r['error'] ?? ''), $r['brut']);
        $this->assertSame([10, 0, 0, 'En attente livraison', 0], [(int) $a->fresh()->stock_disponible, MouvementStock::count(),
            (int) $d->fresh()->livraison, $d->fresh()->statut, $this->journaux($d)]);
    }
}
