<?php

namespace Tests\Feature\Stock;

use App\Inventaires\LectureStock;
use App\Models\Article;
use App\Models\ArticleDemande;
use App\Models\Demande;
use App\Models\MouvementStock;
use App\Models\User;
use App\Stock\Registre\ConflitDeStock;
use App\Stock\Registre\OrigineOperation;
use App\Stock\Registre\UsageRegistreInvalide;
use App\Stock\RegistreStock;
use Illuminate\Foundation\Testing\DatabaseMigrations;
use Illuminate\Support\Facades\DB;
use RuntimeException;
use Tests\Feature\Inventaire\OutilsInventaire;
use Tests\Support\RequeteDansUnAutreProcessus;
use Tests\TestCase;

/**
 * H2c-1 : registre et transactions RÉELLES (aucune transaction de test
 * englobante, DatabaseMigrations) :
 * - refus hors transaction ;
 * - aucune validation autonome (contrôle depuis une seconde connexion) ;
 * - verrou périmé refusé après la fin de la transaction ou d'une tentative ;
 * - tentative rejouée après un interblocage, sans état conservé ;
 * - verrou réel face à une livraison d'un autre processus ;
 * - scénario de concurrence de H2c-0 : registre relu après le verrou, sans
 *   faux refus, alors que l'image de lecture de la transaction est périmée.
 */
class RegistreStockTransactionsTest extends TestCase
{
    use DatabaseMigrations;
    use OutilsInventaire;
    use RequeteDansUnAutreProcessus;

    protected function setUp(): void
    {
        parent::setUp();
        $this->preparerInventaire();
        config(['database.connections.verification' => config('database.connections.mysql')]);
    }

    protected function tearDown(): void
    {
        while (DB::transactionLevel() > 0) {
            DB::rollBack();
        }
        DB::purge('verification');
        parent::tearDown();
    }

    /** Stock disponible vu par une SECONDE connexion (données validées seulement). */
    private function vuDeLExterieur(Article $a): int
    {
        return (int) DB::connection('verification')->table('articles')->where('id', $a->id)->value('stock_disponible');
    }

    private function demande(Article $a, int $q): Demande
    {
        $d = Demande::factory()->create(['user_id' => User::factory()->create()->id, 'statut' => 'En attente livraison',
            'validation_superieur' => 1, 'validation_gestionnaire' => 1, 'validation_finale' => 1, 'livraison' => 0]);
        ArticleDemande::factory()->create(['demande_id' => $d->id, 'article_id' => $a->id, 'quantite' => $q, 'quantite_accordee' => $q]);

        return $d;
    }

    private function chemin(string $url): string
    {
        return (string) parse_url($url, PHP_URL_PATH);
    }

    private function attendreRefus(string $classe, callable $operation): \Throwable
    {
        try {
            $operation();
        } catch (\Throwable $e) {
            $this->assertInstanceOf($classe, $e, $e->getMessage());

            return $e;
        }
        $this->fail("Exception {$classe} attendue.");
    }

    public function test_toute_ecriture_est_refusee_hors_transaction(): void
    {
        $a = $this->article('Ramette', 10);
        $d = $this->demande($a, 2);
        $r = new RegistreStock();
        $this->assertSame(0, DB::transactionLevel());

        $this->attendreRefus(UsageRegistreInvalide::class, fn () => $r->verrouiller([$a->id]));
        $this->attendreRefus(UsageRegistreInvalide::class, fn () => $r->sortir($a->id, 2, OrigineOperation::demande($d, null)));
        $this->attendreRefus(UsageRegistreInvalide::class, fn () => $r->definirStockInitial($a->id, 3));
        $this->attendreRefus(UsageRegistreInvalide::class, fn () => $r->creerArticle(['libelle' => 'Hors transaction']));

        $this->assertSame([10, 0], [(int) $a->fresh()->stock_disponible, MouvementStock::count()]);
        $this->assertSame(0, DB::transactionLevel(), 'Le registre n’a ouvert aucune transaction.');
    }

    public function test_aucune_validation_autonome_l_appelant_decide(): void
    {
        $a = $this->article('Toner', 10);
        $d = $this->demande($a, 3);

        DB::beginTransaction();
        $r = new RegistreStock();
        $r->verrouiller([$a->id]);
        $r->sortir($a->id, 3, OrigineOperation::demande($d, null));
        $this->assertSame(7, (int) $a->fresh()->stock_disponible);
        $this->assertSame(10, $this->vuDeLExterieur($a), 'Rien n’est validé tant que l’appelant ne valide pas.');
        DB::rollBack();
        $this->assertSame([10, 10, 0], [(int) $a->fresh()->stock_disponible, $this->vuDeLExterieur($a), MouvementStock::count()]);

        DB::transaction(function () use ($a, $d) {
            $r = new RegistreStock();
            $r->verrouiller([$a->id]);
            $r->sortir($a->id, 3, OrigineOperation::demande($d, null));
        });
        $this->assertSame([7, 1], [$this->vuDeLExterieur($a), MouvementStock::count()], 'Validé par l’appelant seulement.');
    }

    public function test_verrou_perime_apres_la_fin_de_la_transaction(): void
    {
        $a = $this->article('Classeur', 10);
        $d = $this->demande($a, 1);
        $r = new RegistreStock();

        DB::beginTransaction();
        $r->verrouiller([$a->id]);
        $this->assertTrue($r->estVerrouille($a->id));
        DB::commit();

        DB::beginTransaction();
        $this->assertFalse($r->estVerrouille($a->id), 'Verrou relâché par le moteur à la validation : périmé.');
        $this->attendreRefus(UsageRegistreInvalide::class, fn () => $r->sortir($a->id, 1, OrigineOperation::demande($d, null)));
        $r->verrouiller([$a->id]);
        DB::rollBack();

        DB::beginTransaction();
        $this->assertFalse($r->estVerrouille($a->id), 'Verrou périmé après une annulation.');
        DB::rollBack();
        $this->assertSame([10, 0], [(int) $a->fresh()->stock_disponible, MouvementStock::count()]);
    }

    public function test_tentative_rejouee_apres_interblocage_sans_etat_conserve(): void
    {
        $a = $this->article('Agrafes', 10);
        $d = $this->demande($a, 2);
        $r = new RegistreStock();          // réutilisée par erreur entre les tentatives
        $compteur = (object) ['tentatives' => 0];

        // Tentative 1 : écrit puis subit un interblocage (annulation complète par le moteur et Laravel).
        // Tentative 2 : sans reverrouiller, l'ancien verrou de la tentative annulée est refusé.
        $this->attendreRefus(UsageRegistreInvalide::class, fn () => DB::transaction(function () use ($r, $a, $d, $compteur) {
            $compteur->tentatives++;
            if ($compteur->tentatives === 1) {
                $r->verrouiller([$a->id]);
                $r->sortir($a->id, 2, OrigineOperation::demande($d, null));
                throw new RuntimeException('Deadlock found when trying to get lock; try restarting transaction');
            }
            $r->sortir($a->id, 2, OrigineOperation::demande($d, null));
        }, 3));
        $this->assertSame([2, 10, 0], [$compteur->tentatives, (int) $a->fresh()->stock_disponible, MouvementStock::count()], 'Tentative 1 entièrement annulée.');

        // Même scénario avec reverrouillage à chaque tentative : une seule écriture au total.
        $tentatives = 0;
        DB::transaction(function () use ($a, $d, &$tentatives) {
            $tentatives++;
            $r = new RegistreStock();
            $r->verrouiller([$a->id]);
            $r->sortir($a->id, 2, OrigineOperation::demande($d, null));
            if ($tentatives === 1) {
                throw new RuntimeException('Deadlock found when trying to get lock; try restarting transaction');
            }
        }, 3);
        $this->assertSame([2, 8, 1], [$tentatives, $this->vuDeLExterieur($a), MouvementStock::count()]);
    }

    public function test_le_verrou_du_registre_bloque_reellement_une_livraison_concurrente(): void
    {
        $a = $this->article('Stylo', 5);
        $d = $this->demande($a, 4);

        DB::beginTransaction();
        $r = new RegistreStock();
        $r->verrouiller([$a->id]);
        $autre = $this->requeteDansUnAutreProcessus($this->gestionnaire->id, 'POST', $this->chemin(route('demandes.livrer', $d)));
        usleep(800_000);
        $this->assertTrue($autre->isRunning(), 'La livraison de l’autre processus attend le verrou du registre.');
        $r->rebuter($a->id, 3, OrigineOperation::miseAuRebut('Casse', now()->toDateString(), $this->gestionnaire->id));
        DB::commit();
        $resultat = $this->resultatProcessus($autre);

        $this->assertSame('Stock insuffisant pour '.$a->libelle, $resultat['error'] ?? null, $resultat['brut']);
        $this->assertSame([2, 1, 0], [(int) $a->fresh()->stock_disponible,
            MouvementStock::where('type', 'REBUT')->count(), MouvementStock::where('type', 'SORTIE')->count()]);
    }

    /**
     * Scénario de H2c-0 (§ 7.2 du rapport H2c-0) : une lecture ordinaire faite
     * AVANT le verrou fige l'image de lecture ; une livraison concurrente est
     * validée ensuite. LectureStock (lecture ordinaire) voit alors un registre
     * périmé (10) face à une projection à jour (7) : d'où le faux refus actuel.
     * Le registre relit sous verrou : 7 / 7, cohérent, et l'ajustement s'écrit.
     */
    public function test_scenario_h2c0_registre_relu_apres_le_verrou_sans_faux_refus(): void
    {
        $a = $this->article('Agrafes', 10);
        $i = $this->inventaireSoumis([[$a, 8]]);             // manque de 2 au comptage
        $l = $this->ligne($i, $a);
        $d = $this->demande($a, 3);

        DB::beginTransaction();
        $this->assertSame(10, app(LectureStock::class)->registres([$a->id])[$a->id], 'Lecture ordinaire : fige l’image de lecture.');

        $livraison = $this->requeteDansUnAutreProcessus($this->gestionnaire->id, 'POST', $this->chemin(route('demandes.livrer', $d)));
        $resultat = $this->resultatProcessus($livraison);
        $this->assertSame('Demande livrée', $resultat['success'] ?? null, $resultat['brut']);

        $r = new RegistreStock();
        $verrouille = $r->verrouiller([$a->id])->get($a->id);
        $perime = app(LectureStock::class)->etat($verrouille);
        $this->assertSame([10, 7], [$perime['registre'], $perime['projection']], 'Piège reproduit : registre périmé, projection à jour.');

        $etat = $r->etat($a->id);
        $this->assertSame([7, 7, true], [$etat->registre, $etat->projection, $etat->estCoherent()], 'Registre relu sous verrou : à jour et cohérent.');

        $r->ajusterParInventaire($l, -2, $etat->projection, OrigineOperation::inventaire($i, $this->validateur->id));
        DB::commit();

        $this->assertSame([5, 5], [(int) $a->fresh()->stock_disponible, app(LectureStock::class)->registres([$a->id])[$a->id]]);
        $this->assertSame(['-', 2], [MouvementStock::where('type', 'AJUSTEMENT')->sole()->sens, (int) MouvementStock::where('type', 'AJUSTEMENT')->sole()->quantite]);
    }

    /** Incohérence RÉELLE (écriture hors mouvement par une autre connexion) : détectée, aucune écriture. */
    public function test_incoherence_reelle_detectee_sous_verrou(): void
    {
        $a = $this->article('Toner', 10);
        $i = $this->inventaireSoumis([[$a, 8]]);
        $l = $this->ligne($i, $a);

        DB::beginTransaction();
        $this->assertSame(10, (int) Article::whereKey($a->id)->value('stock_disponible'));      // image de lecture figée
        DB::connection('verification')->table('articles')->where('id', $a->id)->update(['stock_disponible' => 15]);   // validé ailleurs, sans mouvement

        $r = new RegistreStock();
        $r->verrouiller([$a->id]);
        $etat = $r->etat($a->id);
        $this->assertSame([10, 15, 5], [$etat->registre, $etat->projection, $etat->ecart()], 'Écart réel visible sous verrou.');
        $this->attendreRefus(ConflitDeStock::class, fn () => $r->ajusterParInventaire($l, -2, 10, OrigineOperation::inventaire($i, $this->validateur->id)));
        DB::rollBack();

        $this->assertSame([15, 0], [(int) $a->fresh()->stock_disponible, MouvementStock::count()]);
    }
}
