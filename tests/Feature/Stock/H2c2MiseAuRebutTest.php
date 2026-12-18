<?php

namespace Tests\Feature\Stock;

use App\Etats\Valorisation;
use App\Models\Article;
use App\Models\MouvementStock;
use App\Stock\OrigineMouvement;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\Feature\Inventaire\OutilsInventaire;
use Tests\Support\EtatStockHistorique;
use Tests\TestCase;

/**
 * H2c-2 : mise au rebut (ArticleController::miseRebut) migrée vers
 * RegistreStock. Tests de caractérisation écrits et exécutés AVANT la
 * migration (comportement d'origine), puis rejoués APRÈS : réponses,
 * messages, redirections, ordre des contrôles, droits, champs du mouvement et
 * valorisation doivent être strictement identiques.
 */
class H2c2MiseAuRebutTest extends TestCase
{
    use OutilsInventaire;
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->preparerInventaire();
    }

    private function rebuter($par, Article|int $article, array $donnees)
    {
        $id = $article instanceof Article ? $article->id : $article;

        return $this->actingAs($par)->from('/page-precedente')->put(route('articles.rebut', $id), $donnees);
    }

    private function donnees(int|string $quantite, ?string $date = null): array
    {
        return ['quantite' => $quantite, 'motif' => 'Casse constatée', 'date_rebut' => $date ?? now()->toDateString()];
    }

    public function test_succes_redirection_message_champs_du_mouvement_et_valorisation(): void
    {
        $a = $this->article('Toner', 10, 100);
        $this->entree($a, 10, 160, now()->subDays(2)->toDateString());     // CMUP (10 × 100 + 10 × 160) / 20 = 130
        $jour = now()->toDateString();
        $cmupAvant = Valorisation::pour([$a->fresh()])->cmupA($a->id, $jour);

        $this->rebuter($this->gestionnaire, $a, $this->donnees(4))
            ->assertRedirect('/page-precedente')->assertSessionHasNoErrors()
            ->assertSessionHas('success', 'Article mis au rebut')->assertSessionMissing('error');

        $m = MouvementStock::where('type', 'REBUT')->sole();
        $this->assertSame(
            [$a->id, $this->gestionnaire->id, 'REBUT', 4, 'Casse constatée', OrigineMouvement::MISE_AU_REBUT, null, null, null, null, null, $jour],
            [(int) $m->article_id, (int) $m->user_id, $m->type, (int) $m->quantite, $m->motif, $m->source_type, $m->source_id, $m->reference_source,
                $m->prix_unitaire, $m->sens, $m->inventaire_ligne_id, substr((string) $m->date_mouvement, 0, 10)]
        );
        $this->assertSame([16, 16], [(int) $a->fresh()->stock_disponible, $this->registre($a)], 'Δ = −4 du stock disponible et du registre.');

        $v = Valorisation::pour([$a->fresh()]);
        $this->assertEqualsWithDelta(130.0, $cmupAvant, 0.001);
        $this->assertEqualsWithDelta(130.0, $v->cmupA($a->id, $jour), 0.001, 'Le rebut ne change pas le CMUP.');
        $this->assertEqualsWithDelta(520.0, $v->valeurMouvement($m->id), 0.001, 'Rebut valorisé au CMUP courant : 4 × 130.');
    }

    public function test_quantite_superieure_au_stock_refusee_et_quantite_egale_acceptee(): void
    {
        $a = $this->article('Classeur', 3);

        $this->rebuter($this->gestionnaire, $a, $this->donnees(4))
            ->assertRedirect('/page-precedente')->assertSessionHas('error', 'Stock insuffisant')->assertSessionMissing('success');
        $this->assertSame([3, 0], [(int) $a->fresh()->stock_disponible, MouvementStock::count()]);

        $this->rebuter($this->gestionnaire, $a, $this->donnees(3))->assertSessionHas('success', 'Article mis au rebut');
        $this->assertSame([0, 1], [(int) $a->fresh()->stock_disponible, MouvementStock::count()]);
    }

    public function test_saisies_invalides_refusees_sans_aucune_ecriture(): void
    {
        $a = $this->article('Stylo', 10);
        $cas = [
            [$this->donnees(0), 'quantite'],
            [$this->donnees(-2), 'quantite'],
            [$this->donnees('abc'), 'quantite'],
            [$this->donnees('2.5'), 'quantite'],
            [['motif' => 'Casse', 'date_rebut' => now()->toDateString()], 'quantite'],
            [['quantite' => 1, 'date_rebut' => now()->toDateString()], 'motif'],
            // H3 (D-02) : la date de mise au rebut n'est plus saisie (date du
            // jour imposée par le serveur) : elle n'est plus un champ validé.
            // Couverture : H3ChronologieDatesTest.
        ];
        foreach ($cas as [$donnees, $champ]) {
            $this->rebuter($this->gestionnaire, $a, $donnees)->assertRedirect('/page-precedente')->assertSessionHasErrors($champ);
        }
        $this->assertSame([10, 0], [(int) $a->fresh()->stock_disponible, MouvementStock::count()]);
    }

    /**
     * Ordre d'origine : « Stock insuffisant » est contrôlé AVANT la chronologie.
     * H3 : la mise au rebut étant datée du jour, la chronologie ne la refuse
     * plus qu'après un mouvement daté au-delà d'aujourd'hui (donnée ancienne).
     */
    public function test_ordre_des_controles_stock_puis_chronologie(): void
    {
        $a = $this->article('Agrafes', 5);
        $demain = now()->addDay()->toDateString();
        EtatStockHistorique::mouvement(['article_id' => $a->id, 'type' => 'ENTREE', 'quantite' => 1, 'prix_unitaire' => 10, 'date_mouvement' => $demain]);
        EtatStockHistorique::deplacerDisponible($a->id, 1);   // projection 6 (registre 6)

        $this->rebuter($this->gestionnaire, $a, $this->donnees(9))->assertSessionHas('error', 'Stock insuffisant');
        $this->rebuter($this->gestionnaire, $a, $this->donnees(2))->assertRedirect('/page-precedente')
            ->assertSessionHas('error', fn ($m) => str_contains($m, 'antérieure au dernier mouvement de stock') && str_contains($m, 'Agrafes'));
        $this->assertSame([6, 1], [(int) $a->fresh()->stock_disponible, MouvementStock::count()]);
    }

    /** Après migration : le chemin passe par le registre, sans écriture directe (exécuté après la migration seulement). */
    public function test_la_mise_au_rebut_ecrit_uniquement_par_le_registre(): void
    {
        $methode = new \ReflectionMethod(\App\Http\Controllers\ArticleController::class, 'miseRebut');
        $lignes = file($methode->getFileName());
        $corps = implode('', array_slice($lignes, $methode->getStartLine() - 1, $methode->getEndLine() - $methode->getStartLine() + 1));

        $this->assertStringContainsString('new RegistreStock()', $corps);
        $this->assertStringContainsString('->verrouiller(', $corps);
        $this->assertStringContainsString('->rebuter(', $corps);
        foreach (['decrement(', 'increment(', 'MouvementStock::', 'lockForUpdate(', "'stock_disponible'"] as $ecritureDirecte) {
            $this->assertStringNotContainsString($ecritureDirecte, $corps, "Écriture directe encore présente : {$ecritureDirecte}");
        }
    }

    public function test_droits_inchanges(): void
    {
        $a = $this->article('Ramette', 10);

        foreach ([$this->consultant, $this->controleur, $this->validateur, $this->compte(['Demandeur']), $this->compte(['Admin'])] as $refuse) {
            $this->rebuter($refuse, $a, $this->donnees(1))->assertForbidden();
        }
        $this->assertSame([10, 0], [(int) $a->fresh()->stock_disponible, MouvementStock::count()]);

        // Capacité gerer-stock : Gestionnaire, et SuperAdmin par la permission (comportement actuel conservé).
        $this->rebuter($this->gestionnaire, $a, $this->donnees(1))->assertSessionHas('success', 'Article mis au rebut');
        $this->rebuter($this->superAdmin, $a, $this->donnees(1))->assertSessionHas('success', 'Article mis au rebut');
        $this->assertSame([8, 2], [(int) $a->fresh()->stock_disponible, MouvementStock::count()]);

        $this->rebuter($this->gestionnaire, 999999, $this->donnees(1))->assertNotFound();
        auth()->logout();
        $this->from('/page-precedente')->put(route('articles.rebut', $a->id), $this->donnees(1))->assertRedirect(route('login'));
        $this->assertSame(8, (int) $a->fresh()->stock_disponible);
    }
}
