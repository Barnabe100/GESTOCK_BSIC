<?php

namespace Tests\Feature\Stock;

use App\Demandes\JournalDemandes;
use App\Etats\Valorisation;
use App\Models\Article;
use App\Models\ArticleDemande;
use App\Models\Demande;
use App\Models\HistoriqueDemande;
use App\Models\MouvementStock;
use App\Models\User;
use App\Stock\OrigineMouvement;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\Feature\Inventaire\OutilsInventaire;
use Tests\TestCase;

/**
 * H2c-4 : livraison des demandes (DemandeController::livrer) migrée vers
 * RegistreStock, avec la correction de l'anomalie de H2c-0 (article disparu).
 *
 * Écrits et exécutés AVANT la migration : les tests de comportement existant
 * passent ; ceux de l'article disparu ÉCHOUENT (anomalie reproduite). Rejoués
 * APRÈS : tous doivent passer.
 */
class H2c4LivraisonTest extends TestCase
{
    use OutilsInventaire;
    use RefreshDatabase;

    public const MESSAGE_ARTICLE_INTROUVABLE = 'introuvable';

    protected function setUp(): void
    {
        parent::setUp();
        $this->preparerInventaire();
    }

    /** @param list<array{0: Article, 1: int}> $lignes [article, quantité accordée] */
    private function demandePrete(array $lignes): Demande
    {
        $d = Demande::factory()->create(['user_id' => User::factory()->create()->id, 'statut' => 'En attente livraison',
            'validation_superieur' => 1, 'validation_gestionnaire' => 1, 'validation_finale' => 1, 'livraison' => 0,
            'commentaire_gestionnaire' => 'Commentaire en cours']);
        foreach ($lignes as [$article, $q]) {
            ArticleDemande::factory()->create(['demande_id' => $d->id, 'article_id' => $article->id, 'quantite' => $q + 1, 'quantite_accordee' => $q]);
        }

        return $d;
    }

    private function livrer($par, Demande $d)
    {
        return $this->actingAs($par)->from('/demandes-gestionnaire')->post(route('demandes.livrer', $d));
    }

    private function supprimerEnBase(Article $a): void
    {
        DB::statement('SET FOREIGN_KEY_CHECKS=0');
        DB::table('articles')->where('id', $a->id)->delete();
        DB::statement('SET FOREIGN_KEY_CHECKS=1');
    }

    /** Aucune trace de livraison : stock, mouvements, quantités, statut, journal. */
    private function rienNEstLivre(Demande $d, array $stocks): void
    {
        foreach ($stocks as [$article, $stock]) {
            $this->assertSame($stock, (int) $article->fresh()->stock_disponible, "Stock de « {$article->libelle} » inchangé.");
        }
        $this->assertSame(0, MouvementStock::where('type', 'SORTIE')->count(), 'Aucune sortie partielle.');
        $d->refresh();
        $this->assertSame(['En attente livraison', 0, null, 'Commentaire en cours'], [$d->statut, (int) $d->livraison, $d->date_livraison, $d->commentaire_gestionnaire]);
        $this->assertSame(0, HistoriqueDemande::where('demande_id', $d->id)->where('action', JournalDemandes::LIVRAISON)->count(), 'Aucun journal de livraison.');
    }

    /* ------------------------------------------------------------------
     | Comportement existant (doit passer avant et après la migration)
     * ------------------------------------------------------------------ */

    public function test_livraison_multi_articles_mouvements_statut_journal_et_valorisation(): void
    {
        $a = $this->article('Ramette', 10, 100);
        $this->entree($a, 10, 160, now()->subDays(2)->toDateString());        // CMUP 130
        $b = $this->article('Stylo', 5, 20);
        $d = $this->demandePrete([[$a, 4], [$b, 2], [$a, 1]]);                  // deux lignes du même article
        $jour = now()->toDateString();

        $this->livrer($this->gestionnaire, $d)->assertRedirect('/demandes-gestionnaire')
            ->assertSessionHas('success', 'Demande livrée')->assertSessionMissing('error');

        // Une sortie par ligne, au format historique.
        $sorties = MouvementStock::where('type', 'SORTIE')->orderBy('id')->get();
        $this->assertSame([[$a->id, 4], [$b->id, 2], [$a->id, 1]], $sorties->map(fn ($m) => [(int) $m->article_id, (int) $m->quantite])->all());
        foreach ($sorties as $m) {
            $this->assertSame([$this->gestionnaire->id, OrigineMouvement::motifLivraisonDemande($d), OrigineMouvement::DEMANDE, (int) $d->id, $d->numero, null, null, null, $jour],
                [(int) $m->user_id, $m->motif, $m->source_type, (int) $m->source_id, $m->reference_source, $m->prix_unitaire, $m->sens, $m->inventaire_ligne_id, substr((string) $m->date_mouvement, 0, 10)]);
        }
        $this->assertSame([15, 15, 3, 3], [(int) $a->fresh()->stock_disponible, $this->registre($a), (int) $b->fresh()->stock_disponible, $this->registre($b)]);

        // Statut, date, commentaires effacés, journal.
        $d->refresh();
        $this->assertSame(['En attente réception demandeur', 1, $jour, null], [$d->statut, (int) $d->livraison, substr((string) $d->date_livraison, 0, 10), $d->commentaire_gestionnaire]);
        $j = HistoriqueDemande::where('demande_id', $d->id)->where('action', JournalDemandes::LIVRAISON)->sole();
        // assertEquals : MySQL 8 réordonne les clés des colonnes JSON (valeurs comparées, ordre des lignes conservé).
        $this->assertEquals([['article_id' => $a->id, 'article' => 'Ramette', 'quantite_livree' => 4], ['article_id' => $b->id, 'article' => 'Stylo', 'quantite_livree' => 2],
            ['article_id' => $a->id, 'article' => 'Ramette', 'quantite_livree' => 1]], $j->donnees['lignes']);

        // Quantités accordées conservées ; CMUP inchangé et sorties valorisées au CMUP.
        $this->assertSame([4, 2, 1], ArticleDemande::where('demande_id', $d->id)->orderBy('id')->pluck('quantite_accordee')->map(fn ($q) => (int) $q)->all());
        $v = Valorisation::pour([$a->fresh()]);
        $this->assertEqualsWithDelta(130.0, $v->cmupA($a->id, $jour), 0.001);
        $this->assertEqualsWithDelta(520.0, $v->valeurMouvement($sorties[0]->id), 0.001);
    }

    public function test_droits_inchanges(): void
    {
        $a = $this->article('Toner', 10);
        $d = $this->demandePrete([[$a, 1]]);

        foreach ([['Consultant'], ['ValidateurDemande'], ['ValidateurCommande'], ['Admin'], ['ControleurStock'], ['ValidateurInventaire'], ['Demandeur']] as $roles) {
            $this->livrer($this->compte($roles), $d)->assertForbidden();
        }
        $this->assertSame([10, 0], [(int) $a->fresh()->stock_disponible, MouvementStock::count()]);

        // Gestionnaire et SuperAdmin (capacité traiter-demandes) : autorisés, comportement actuel conservé.
        $this->livrer($this->superAdmin, $d)->assertSessionHas('success', 'Demande livrée');
        $this->assertSame([9, 1], [(int) $a->fresh()->stock_disponible, MouvementStock::count()]);
        $d2 = $this->demandePrete([[$a, 2]]);
        $this->livrer($this->gestionnaire, $d2)->assertSessionHas('success', 'Demande livrée');
        $this->assertSame(7, (int) $a->fresh()->stock_disponible);
    }

    public function test_stock_insuffisant_refus_global_message_et_redirection(): void
    {
        $a = $this->article('Classeur', 10);
        $b = $this->article('Agrafes', 2);
        $d = $this->demandePrete([[$a, 4], [$b, 3]]);

        $this->livrer($this->gestionnaire, $d)->assertRedirect('/demandes-gestionnaire')->assertSessionHas('error', 'Stock insuffisant pour Agrafes');
        $this->rienNEstLivre($d, [[$a, 10], [$b, 2]]);
    }

    /* ------------------------------------------------------------------
     | Anomalie de H2c-0 : article disparu (échoue avant la correction)
     * ------------------------------------------------------------------ */

    public function test_plusieurs_articles_dont_un_supprime_en_base_livraison_refusee_et_rien_n_est_ecrit(): void
    {
        $a = $this->article('Présent A', 10);
        $disparu = $this->article('Disparu', 10);
        $b = $this->article('Présent B', 10);
        $d = $this->demandePrete([[$a, 2], [$disparu, 3], [$b, 1]]);
        $this->supprimerEnBase($disparu);

        $this->livrer($this->gestionnaire, $d)->assertRedirect('/demandes-gestionnaire')->assertSessionMissing('success')
            ->assertSessionHas('error', fn ($m) => str_contains($m, self::MESSAGE_ARTICLE_INTROUVABLE));

        $this->rienNEstLivre($d, [[$a, 10], [$b, 10]]);
        $this->assertSame([2, 3, 1], ArticleDemande::where('demande_id', $d->id)->orderBy('id')->pluck('quantite_accordee')->map(fn ($q) => (int) $q)->all(), 'Quantités inchangées.');
    }

    public function test_seul_article_introuvable_livraison_refusee_puis_demande_toujours_livrable(): void
    {
        $disparu = $this->article('Disparu', 10);
        $d = $this->demandePrete([[$disparu, 3]]);
        $this->supprimerEnBase($disparu);

        $this->livrer($this->gestionnaire, $d)->assertSessionHas('error', fn ($m) => str_contains($m, self::MESSAGE_ARTICLE_INTROUVABLE));
        $this->rienNEstLivre($d, []);

        // Une nouvelle tentative est refusée de la même façon (jamais un succès partiel).
        $this->livrer($this->gestionnaire, $d)->assertSessionHas('error', fn ($m) => str_contains($m, self::MESSAGE_ARTICLE_INTROUVABLE));
        $this->rienNEstLivre($d, []);
    }

    /** Après migration : la livraison écrit le stock uniquement par le registre (exécuté après la migration seulement). */
    public function test_la_livraison_ecrit_le_stock_uniquement_par_le_registre(): void
    {
        $methode = new \ReflectionMethod(\App\Http\Controllers\DemandeController::class, 'livrer');
        $lignes = file($methode->getFileName());
        $corps = implode('', array_slice($lignes, $methode->getStartLine() - 1, $methode->getEndLine() - $methode->getStartLine() + 1));

        $this->assertStringContainsString('new RegistreStock()', $corps);
        foreach (['->verrouiller(', '->controlerDisponibilite(', '->sortir('] as $appel) {
            $this->assertStringContainsString($appel, $corps);
        }
        foreach (['decrement(', 'increment(', 'MouvementStock::', "'stock_disponible'", 'Article::whereIn', 'Article::whereKey', 'continue;'] as $interdit) {
            $this->assertStringNotContainsString($interdit, $corps, "Encore présent : {$interdit}");
        }
    }
}
