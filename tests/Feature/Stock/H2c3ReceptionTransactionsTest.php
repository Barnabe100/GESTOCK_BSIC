<?php

namespace Tests\Feature\Stock;

use App\Models\Article;
use App\Models\ArticleCommande;
use App\Models\ArticleDemande;
use App\Models\Commande;
use App\Models\Demande;
use App\Models\Fournisseur;
use App\Models\MouvementStock;
use App\Models\ReceptionCommande;
use App\Models\User;
use Illuminate\Foundation\Testing\DatabaseMigrations;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use RuntimeException;
use Tests\Feature\Inventaire\OutilsInventaire;
use Tests\Support\RequeteDansUnAutreProcessus;
use Tests\TestCase;

/**
 * H2c-3 : réception et transactions RÉELLES (DatabaseMigrations) :
 * - interblocage : opération complète rejouée, 3 tentatives (DC-2, porté de 1
 *   à 3 en H2c-3), sans double réception ni double mouvement ;
 * - interblocage persistant : échec après 3 tentatives, aucune écriture ;
 * - réception pendant une livraison du même article (second processus).
 */
class H2c3ReceptionTransactionsTest extends TestCase
{
    use DatabaseMigrations;
    use OutilsInventaire;
    use RequeteDansUnAutreProcessus;

    protected function setUp(): void
    {
        parent::setUp();
        $this->preparerInventaire();
    }

    /** @return array{0: Commande, 1: ArticleCommande, 2: ArticleCommande} */
    private function commandeDeuxLignes(Article $a, Article $b): array
    {
        $c = Commande::forceCreate(['numero_bon_commande' => 'BC-T-'.Str::random(5), 'date' => now()->subWeek()->toDateString(), 'montant' => 900,
            'fournisseur_id' => Fournisseur::factory()->create()->id, 'statut' => 'Prête pour validation', 'validation' => 1, 'livraison' => 0, 'archiver' => 0]);
        $la = ArticleCommande::create(['commande_id' => $c->id, 'article_id' => $a->id, 'quantite' => 5, 'prix_unitaire' => 100, 'quantite_livree' => 0, 'quantite_restante' => 5]);
        $lb = ArticleCommande::create(['commande_id' => $c->id, 'article_id' => $b->id, 'quantite' => 4, 'prix_unitaire' => 100, 'quantite_livree' => 0, 'quantite_restante' => 4]);

        return [$c, $la, $lb];
    }

    private function donnees(array $quantites): array
    {
        return ['date_livraison' => now()->toDateString(), 'quantites' => $quantites, 'jeton_reception' => (string) Str::uuid()];
    }

    /** Interblocage simulé au 2e mouvement (après une première ligne écrite) pour les $n premières tentatives. */
    private function interblocages(int $n): \stdClass
    {
        $compteur = (object) ['mouvements' => 0, 'tentatives' => 0];
        MouvementStock::creating(function () use ($compteur, $n) {
            if (++$compteur->mouvements % 2 === 0 && $compteur->tentatives < $n) {
                $compteur->tentatives++;
                throw new RuntimeException('Deadlock found when trying to get lock; try restarting transaction');
            }
        });

        return $compteur;
    }

    private function etat(Commande $c, Article $a, Article $b, ArticleCommande $la, ArticleCommande $lb): array
    {
        return [(int) $a->fresh()->stock_disponible, (int) $b->fresh()->stock_disponible, MouvementStock::count(), ReceptionCommande::count(),
            (int) $la->fresh()->quantite_livree, (int) $lb->fresh()->quantite_livree, (int) $c->fresh()->livraison];
    }

    public function test_interblocage_operation_complete_rejouee_une_seule_reception(): void
    {
        [$a, $b] = [$this->article('A', 0), $this->article('B', 0)];
        [$c, $la, $lb] = $this->commandeDeuxLignes($a, $b);
        $compteur = $this->interblocages(1);

        $this->actingAs($this->gestionnaire)->from('/commandes')->put(route('commandes.livrer', $c), $this->donnees([$la->id => 5, $lb->id => 4]))
            ->assertRedirect('/commandes')->assertSessionHas('success', 'Réception enregistrée');

        $this->assertSame(1, $compteur->tentatives, 'Une tentative annulée par l’interblocage, puis une tentative validée.');
        $this->assertSame([5, 4, 2, 1, 5, 4, 1], $this->etat($c, $a, $b, $la, $lb), 'Aucune double réception ni double mouvement.');
    }

    public function test_interblocage_persistant_echec_apres_trois_tentatives_sans_ecriture(): void
    {
        [$a, $b] = [$this->article('A', 0), $this->article('B', 0)];
        [$c, $la, $lb] = $this->commandeDeuxLignes($a, $b);
        $compteur = $this->interblocages(99);

        $this->withoutExceptionHandling();
        try {
            $this->actingAs($this->gestionnaire)->from('/commandes')->put(route('commandes.livrer', $c), $this->donnees([$la->id => 5, $lb->id => 4]));
            $this->fail('L’interblocage persistant devait faire échouer la réception.');
        } catch (RuntimeException $e) {
            $this->assertStringContainsString('Deadlock', $e->getMessage());
        }

        $this->assertSame(3, $compteur->tentatives, 'Trois tentatives au total (DC-2).');
        $this->assertSame([0, 0, 0, 0, 0, 0, 0], $this->etat($c, $a, $b, $la, $lb), 'Aucune écriture partielle.');
        $this->assertSame(0, DB::transactionLevel());
    }

    public function test_reception_pendant_une_livraison_du_meme_article_aucune_mise_a_jour_perdue(): void
    {
        $a = $this->article('Toner', 10);
        $b = $this->article('Ruban', 0);
        [$c, $la] = $this->commandeDeuxLignes($a, $b);
        $d = Demande::factory()->create(['user_id' => User::factory()->create()->id, 'statut' => 'En attente livraison',
            'validation_superieur' => 1, 'validation_gestionnaire' => 1, 'validation_finale' => 1, 'livraison' => 0]);
        ArticleDemande::factory()->create(['demande_id' => $d->id, 'article_id' => $a->id, 'quantite' => 4, 'quantite_accordee' => 4]);

        DB::beginTransaction();
        $this->actingAs($this->gestionnaire)->from('/x')->post(route('demandes.livrer', $d))->assertSessionHas('success', 'Demande livrée');
        $autre = $this->requeteDansUnAutreProcessus($this->gestionnaire->id, 'POST', (string) parse_url(route('commandes.livrer', $c), PHP_URL_PATH),
            ['_method' => 'PUT'] + $this->donnees([$la->id => 5]));
        usleep(800_000);
        $this->assertTrue($autre->isRunning(), 'La réception attend le verrou de l’article.');
        DB::commit();
        $resultat = $this->resultatProcessus($autre);

        $this->assertSame('Réception enregistrée', $resultat['success'] ?? null, $resultat['brut']);
        $this->assertSame([11, 11], [(int) $a->fresh()->stock_disponible, $this->registre($a)], '10 − 4 + 5 : aucune variation perdue.');
        $this->assertSame([1, 1], [MouvementStock::where('type', 'SORTIE')->count(), MouvementStock::where('type', 'ENTREE')->count()]);
    }
}
