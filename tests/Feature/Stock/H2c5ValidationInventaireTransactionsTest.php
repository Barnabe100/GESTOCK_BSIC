<?php

namespace Tests\Feature\Stock;

use App\Inventaires\JournalInventaires;
use App\Models\Article;
use App\Models\ArticleDemande;
use App\Models\Demande;
use App\Models\HistoriqueInventaire;
use App\Models\Inventaire;
use App\Models\MouvementStock;
use App\Models\User;
use Illuminate\Foundation\Testing\DatabaseMigrations;
use Illuminate\Support\Facades\DB;
use RuntimeException;
use Tests\Feature\Inventaire\OutilsInventaire;
use Tests\Support\RequeteDansUnAutreProcessus;
use Tests\TestCase;

/**
 * H2c-5 : validation d'inventaire et transactions RÉELLES (DatabaseMigrations).
 *
 * Scénario principal (faux refus de H2c-0, § 7.2), avec deux processus :
 * 1. la livraison d'un article compté s'exécute dans une transaction ouverte
 *    (verrou de l'article tenu) ;
 * 2. la validation démarre dans un autre processus : elle verrouille
 *    l'inventaire et ses lignes, fait des lectures ordinaires (image de
 *    lecture figée AVANT la livraison), puis attend le verrou de l'article ;
 * 3. la livraison est validée ; la validation obtient le verrou, relit le
 *    registre et décide sur l'état actualisé.
 * Avant H2c-5 : faux refus (« stock disponible modifié hors mouvement »).
 * Après : validation réussie, ajustement du seul écart constaté.
 */
class H2c5ValidationInventaireTransactionsTest extends TestCase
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

    private function demandePrete(Article $a, int $q): Demande
    {
        $d = Demande::factory()->create(['user_id' => User::factory()->create()->id, 'statut' => 'En attente livraison',
            'validation_superieur' => 1, 'validation_gestionnaire' => 1, 'validation_finale' => 1, 'livraison' => 0]);
        ArticleDemande::factory()->create(['demande_id' => $d->id, 'article_id' => $a->id, 'quantite' => $q, 'quantite_accordee' => $q]);

        return $d;
    }

    private function journal(Inventaire $i, string $action): int
    {
        return HistoriqueInventaire::where('inventaire_id', $i->id)->where('action', $action)->count();
    }

    public function test_validation_pendant_une_livraison_registre_relu_apres_le_verrou_sans_faux_refus(): void
    {
        $a = $this->article('Agrafes', 10, 100);
        $b = $this->article('Bloc-notes', 10, 100);
        $i = $this->inventaireSoumis([[$a, 8], [$b, 11]]);     // manque 2 sur A, surplus 1 sur B
        $d = $this->demandePrete($a, 3);

        DB::beginTransaction();
        $this->actingAs($this->gestionnaire)->from('/x')->post(route('demandes.livrer', $d))->assertSessionHas('success', 'Demande livrée');
        $validation = $this->requeteDansUnAutreProcessus($this->validateur->id, 'POST', (string) parse_url(route('inventaires.valider', $i), PHP_URL_PATH), ['_method' => 'PUT']);
        usleep(800_000);
        $this->assertTrue($validation->isRunning(), 'La validation attend le verrou de l’article livré.');
        $commit = microtime(true);
        DB::commit();
        $r = $this->resultatProcessus($validation);

        $this->assertSame('Inventaire validé : 2 mouvement(s) d’ajustement, 0 régularisation(s) de projection, 0 ligne(s) non comptée(s) sans mouvement.',
            $r['success'] ?? null, $r['brut']);
        $this->assertGreaterThanOrEqual($commit - 0.05, $r['fin'], 'La validation s’achève après la livraison.');
        $this->assertSame(Inventaire::VALIDE, $i->fresh()->statut);
        // A : 10 − 3 (livraison après comptage) − 2 (écart constaté) = 5 ; B : 10 + 1 = 11.
        $this->assertSame([5, 5, 11, 11], [(int) $a->fresh()->stock_disponible, $this->registre($a), (int) $b->fresh()->stock_disponible, $this->registre($b)]);
        $this->assertSame([['-', 2], ['+', 1]], MouvementStock::where('type', 'AJUSTEMENT')->orderBy('article_id')->get()
            ->map(fn ($m) => [$m->sens, (int) $m->quantite])->all());
        $this->assertSame([2, 1], [$this->journal($i, JournalInventaires::AJUSTEMENT), $this->journal($i, JournalInventaires::VALIDATION)]);
    }

    public function test_interblocage_transitoire_validation_rejouee_sans_doublon(): void
    {
        [$a, $b] = [$this->article('A', 10), $this->article('B', 10)];
        $i = $this->inventaireSoumis([[$a, 8], [$b, 12]]);
        $compteur = (object) ['ajustements' => 0, 'tentatives' => 0];
        MouvementStock::creating(function () use ($compteur) {
            if (++$compteur->ajustements === 2 && $compteur->tentatives === 0) {    // après un premier ajustement écrit
                $compteur->tentatives++;
                throw new RuntimeException('Deadlock found when trying to get lock; try restarting transaction');
            }
        });

        $this->valider($i)->assertSessionHas('success');

        $this->assertSame(1, $compteur->tentatives);
        $this->assertSame([Inventaire::VALIDE, 2, 8, 12, 2, 1], [$i->fresh()->statut, MouvementStock::where('type', 'AJUSTEMENT')->count(),
            (int) $a->fresh()->stock_disponible, (int) $b->fresh()->stock_disponible,
            $this->journal($i, JournalInventaires::AJUSTEMENT), $this->journal($i, JournalInventaires::VALIDATION)], 'Aucun doublon.');
    }

    public function test_interblocage_persistant_trois_tentatives_aucune_ecriture(): void
    {
        [$a, $b] = [$this->article('A', 10), $this->article('B', 10)];
        $i = $this->inventaireSoumis([[$a, 8], [$b, 12]]);
        $compteur = (object) ['tentatives' => 0];
        MouvementStock::creating(function () use ($compteur) {
            $compteur->tentatives++;
            throw new RuntimeException('Deadlock found when trying to get lock; try restarting transaction');
        });

        $this->withoutExceptionHandling();
        try {
            $this->valider($i);
            $this->fail('L’interblocage persistant devait faire échouer la validation.');
        } catch (RuntimeException $e) {
            $this->assertStringContainsString('Deadlock', $e->getMessage());
        }

        $this->assertSame(3, $compteur->tentatives);
        $this->assertSame([Inventaire::A_VALIDER, 0, 10, 10, 0, 0], [$i->fresh()->statut, MouvementStock::count(),
            (int) $a->fresh()->stock_disponible, (int) $b->fresh()->stock_disponible,
            $this->journal($i, JournalInventaires::AJUSTEMENT), $this->journal($i, JournalInventaires::VALIDATION)]);
        $this->assertSame(0, DB::transactionLevel());
    }
}
