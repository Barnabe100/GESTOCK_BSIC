<?php

namespace Tests\Feature\Stock;

use App\Models\MouvementStock;
use Illuminate\Foundation\Testing\DatabaseMigrations;
use Illuminate\Support\Facades\DB;
use RuntimeException;
use Tests\Feature\Inventaire\OutilsInventaire;
use Tests\Support\RequeteDansUnAutreProcessus;
use Tests\TestCase;

/**
 * H2c-2 : mise au rebut et transactions RÉELLES (DatabaseMigrations, aucune
 * transaction de test englobante) : reprise sur interblocage (3 tentatives),
 * échec après 3 interblocages sans écriture, et deux mises au rebut
 * simultanées du même article (second processus, vraie route).
 * Écrits et exécutés avant la migration, rejoués après.
 */
class H2c2MiseAuRebutTransactionsTest extends TestCase
{
    use DatabaseMigrations;
    use OutilsInventaire;
    use RequeteDansUnAutreProcessus;

    protected function setUp(): void
    {
        parent::setUp();
        $this->preparerInventaire();
    }

    private function donnees(int $quantite): array
    {
        return ['quantite' => $quantite, 'motif' => 'Casse', 'date_rebut' => now()->toDateString()];
    }

    /** Interblocage simulé à l'écriture du mouvement, pour les $n premières tentatives. */
    private function interblocages(int $n): \stdClass
    {
        $compteur = (object) ['appels' => 0];
        MouvementStock::creating(function () use ($compteur, $n) {
            if (++$compteur->appels <= $n) {
                throw new RuntimeException('Deadlock found when trying to get lock; try restarting transaction');
            }
        });

        return $compteur;
    }

    public function test_interblocage_a_la_premiere_tentative_operation_rejouee_une_seule_ecriture(): void
    {
        $a = $this->article('Toner', 10);
        $compteur = $this->interblocages(1);

        $this->actingAs($this->gestionnaire)->from('/x')->put(route('articles.rebut', $a->id), $this->donnees(4))
            ->assertRedirect('/x')->assertSessionHas('success', 'Article mis au rebut');

        $this->assertSame(2, $compteur->appels, 'Deux tentatives : la première annulée, la seconde validée.');
        $this->assertSame([6, 1], [(int) $a->fresh()->stock_disponible, MouvementStock::count()], 'Décrément et mouvement écrits une seule fois.');
    }

    public function test_trois_interblocages_echec_sans_aucune_ecriture(): void
    {
        $a = $this->article('Classeur', 10);
        $compteur = $this->interblocages(3);

        $this->withoutExceptionHandling();
        try {
            $this->actingAs($this->gestionnaire)->from('/x')->put(route('articles.rebut', $a->id), $this->donnees(4));
            $this->fail('L’interblocage persistant devait faire échouer la mise au rebut.');
        } catch (RuntimeException $e) {
            $this->assertStringContainsString('Deadlock', $e->getMessage());
        }

        $this->assertSame(3, $compteur->appels, 'Trois tentatives au total.');
        $this->assertSame([10, 0], [(int) $a->fresh()->stock_disponible, MouvementStock::count()]);
        $this->assertSame(0, DB::transactionLevel());
    }

    public function test_deux_mises_au_rebut_simultanees_jamais_de_stock_negatif(): void
    {
        $a = $this->article('Agrafes', 5);

        DB::beginTransaction();
        $this->actingAs($this->gestionnaire)->from('/x')->put(route('articles.rebut', $a->id), $this->donnees(4))
            ->assertSessionHas('success', 'Article mis au rebut');
        $autre = $this->requeteDansUnAutreProcessus($this->gestionnaire->id, 'POST', (string) parse_url(route('articles.rebut', $a->id), PHP_URL_PATH),
            ['_method' => 'PUT'] + $this->donnees(3));
        usleep(800_000);
        $this->assertTrue($autre->isRunning(), 'La seconde mise au rebut attend le verrou de l’article.');
        DB::commit();
        $resultat = $this->resultatProcessus($autre);

        $this->assertSame('Stock insuffisant', $resultat['error'] ?? null, $resultat['brut']);
        $this->assertSame([1, 1], [(int) $a->fresh()->stock_disponible, MouvementStock::where('type', 'REBUT')->count()]);
    }
}
