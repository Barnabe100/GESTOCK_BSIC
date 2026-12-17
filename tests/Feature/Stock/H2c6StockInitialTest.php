<?php

namespace Tests\Feature\Stock;

use App\Etats\Valorisation;
use App\Http\Controllers\ArticleController;
use App\Models\Article;
use App\Models\Categorie;
use App\Models\MouvementStock;
use App\Models\RegularisationStockInitial as JournalRegularisation;
use App\Models\TypeArticle;
use App\Stock\CoutStockInitial;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use RuntimeException;
use Tests\Feature\Inventaire\OutilsInventaire;
use Tests\TestCase;

/**
 * H2c-6 : création d'article, paramétrage du stock initial et régularisation
 * d'un stock initial négatif, migrés vers RegistreStock. Caractérisation
 * écrite et exécutée AVANT la migration, rejouée APRÈS.
 *
 * Rappel du métier existant (inchangé) : le stock initial est un attribut de
 * l'article, sans mouvement d'initialisation ; une création naît à 0 / 0 ; le
 * stock initial se paramètre tant que l'article n'a aucun mouvement et reste
 * cohérent (H2b) ; une régularisation corrige un stock initial négatif sans
 * toucher au stock disponible (P-D5).
 */
class H2c6StockInitialTest extends TestCase
{
    use OutilsInventaire;
    use RefreshDatabase;

    private TypeArticle $type;

    private Categorie $categorie;

    protected function setUp(): void
    {
        parent::setUp();
        $this->preparerInventaire();
        $this->type = TypeArticle::factory()->create(['code' => 'ARTH', 'libelle' => 'Type H2c-6', 'archiver' => 0]);
        $this->categorie = Categorie::factory()->create();
    }

    private function creer(array $donnees)
    {
        return $this->actingAs($this->gestionnaire)->from(route('articles.create'))->post(route('articles.store'), $donnees + [
            'libelle' => 'Ramette H2c-6', 'categorie_id' => $this->categorie->id, 'type_article_id' => $this->type->id, 'prix_unitaire' => 2500, 'stock_securite' => 3]);
    }

    private function parametrer(Article $a, array $donnees)
    {
        return $this->actingAs($this->gestionnaire)->from(route('articles.index'))->put(route('articles.update', $a->id), $donnees + [
            'prix_unitaire' => $a->prix_unitaire, 'stock_initial' => $a->stock_initial, 'stock_securite' => $a->stock_securite]);
    }

    private function regulariser(Article $a, int $stock)
    {
        return $this->actingAs($this->superAdmin)->from(route('articles.show', $a->id))
            ->post(route('articles.stock_initial.regulariser', $a->id), ['stock_initial' => $stock, 'motif' => 'Inventaire de reprise du 01/01/2026']);
    }

    /** Cas 1 à 3 : sans stock, stock nul, stock positif (fourni par une requête directe). */
    public function test_creation_toujours_a_zero_sans_mouvement_messages_et_redirection(): void
    {
        $this->creer(['code_suffixe' => 'A1'])->assertRedirect(route('articles.index'))->assertSessionHas('success', 'Article créé avec succès')->assertSessionHasNoErrors();
        $this->creer(['code_suffixe' => 'A2', 'stock_disponible' => 0, 'stock_initial' => 0])->assertSessionHas('success', 'Article créé avec succès');
        $this->creer(['code_suffixe' => 'A3', 'stock_initial' => 40])->assertSessionHas('success', 'Article créé avec succès');   // ignoré (comportement existant)
        $this->creer(['code_suffixe' => 'A4', 'stock_disponible' => 5])->assertRedirect(route('articles.create'))
            ->assertSessionHasErrors(['stock_disponible' => ArticleController::MESSAGE_STOCK_DISPONIBLE_CREATION]);

        $articles = Article::orderBy('id')->get();
        $this->assertSame(['ARTH_A1', 'ARTH_A2', 'ARTH_A3'], $articles->pluck('code')->all());
        foreach ($articles as $a) {
            $this->assertSame([0, 0, 2500.0, 3, null], [(int) $a->stock_initial, (int) $a->stock_disponible, (float) $a->prix_unitaire, (int) $a->stock_securite, $a->cout_stock_initial_fige_le]);
            $this->assertNotNull($a->parametre_le, 'Prix, stock initial et seuil renseignés : premier paramétrage mémorisé.');
        }
        $this->assertSame(0, MouvementStock::count(), 'Aucun mouvement d’initialisation.');

        // Droits inchangés : sans gerer-stock, refus.
        $this->actingAs($this->consultant)->post(route('articles.store'), ['libelle' => 'X', 'categorie_id' => $this->categorie->id,
            'type_article_id' => $this->type->id, 'code_suffixe' => 'Z9'])->assertForbidden();
        $this->assertSame(3, Article::count());
    }

    /** Cas 4 et 10 : paramétrage avant le premier mouvement, puis nouveau paramétrage (permis tant qu'aucun mouvement). */
    public function test_parametrage_avant_le_premier_mouvement_puis_gel_du_cout_et_cmup(): void
    {
        $a = $this->article('Toner', 0, null);
        $this->parametrer($a, ['prix_unitaire' => 1500, 'stock_initial' => 25, 'stock_securite' => 2])
            ->assertRedirect(route('articles.index'))->assertSessionHas('success', 'Stock paramétré avec succès.')->assertSessionHasNoErrors();
        $a->refresh();
        $this->assertSame([25, 25, 1500.0, 2, 0], [(int) $a->stock_initial, (int) $a->stock_disponible, (float) $a->prix_unitaire, (int) $a->stock_securite, MouvementStock::count()]);
        $this->assertSame(CoutStockInitial::PROVISOIRE, CoutStockInitial::statut($a));

        // Nouveau paramétrage, toujours sans mouvement : permis (règle H2b), article cohérent.
        $this->parametrer($a, ['stock_initial' => 20])->assertSessionHas('success', 'Stock paramétré avec succès.');
        $this->assertSame([20, 20], [(int) $a->fresh()->stock_initial, (int) $a->fresh()->stock_disponible]);

        // Premier mouvement : coût du stock initial figé au prix de la fiche ; CMUP.
        $this->actingAs($this->gestionnaire)->from('/x')->put(route('articles.rebut', $a->id), ['quantite' => 2, 'motif' => 'Casse', 'date_rebut' => now()->toDateString()])
            ->assertSessionHas('success', 'Article mis au rebut');
        $a->refresh();
        $this->assertSame([CoutStockInitial::FIGE, 1500.0], [CoutStockInitial::statut($a), (float) $a->cout_stock_initial]);
        $this->assertEqualsWithDelta(1500.0, Valorisation::pour([$a])->cmupA($a->id, now()->toDateString()), 0.001);
        $this->assertSame([20, 18, 18], [(int) $a->stock_initial, (int) $a->stock_disponible, $this->registre($a)]);
    }

    /** Cas 5 : refus (après le premier mouvement, divergence, négatif, négatif existant), messages identiques, rien n'est écrit. */
    public function test_refus_du_parametrage_messages_identiques_sans_ecriture(): void
    {
        $mouvemente = $this->article('Mouvementé', 10, 100);
        $this->sortie($mouvemente, 1);
        $enEcart = $this->article('Écart', 10, 100);
        DB::table('articles')->where('id', $enEcart->id)->update(['stock_disponible' => 7]);
        $negatif = $this->article('Négatif', 0, 100);
        DB::table('articles')->where('id', $negatif->id)->update(['stock_initial' => -5, 'stock_disponible' => 2]);
        $neuf = $this->article('Neuf', 0, 100);

        $this->parametrer($mouvemente->fresh(), ['stock_initial' => 30])->assertRedirect(route('articles.index'))
            ->assertSessionHasErrors(['stock_initial' => ArticleController::MESSAGE_STOCK_INITIAL_MOUVEMENTS]);
        $this->parametrer($enEcart->fresh(), ['stock_initial' => 7])->assertSessionHasErrors(['stock_initial' =>
            'Le stock disponible (7) diffère déjà du stock initial (10) : modification refusée, sans réalignement automatique. Corrigez l’écart par un inventaire (réalignement tracé).']);
        $this->parametrer($neuf, ['stock_initial' => -3])->assertSessionHasErrors(['stock_initial' => 'Le stock initial ne peut pas être négatif.']);
        $this->parametrer($negatif->fresh(), ['stock_initial' => 2])->assertSessionHasErrors(['stock_initial' =>
            'Stock initial négatif existant : sa correction passe par la régularisation tracée (fiche article).']);
        $this->parametrer($neuf, ['stock_disponible' => 9])->assertSessionHasErrors(['stock_disponible' => ArticleController::MESSAGE_STOCK_DISPONIBLE_NON_MODIFIABLE]);

        $this->assertSame([[10, 9], [10, 7], [-5, 2], [0, 0]], collect([$mouvemente, $enEcart, $negatif, $neuf])
            ->map(fn ($x) => [(int) $x->fresh()->stock_initial, (int) $x->fresh()->stock_disponible])->all());
        $this->assertSame(1, MouvementStock::count());
    }

    public function test_regularisation_messages_redirection_droits_et_stock_disponible_inchange(): void
    {
        $a = $this->article('Agrafeuse', 0, 4000);
        DB::table('articles')->where('id', $a->id)->update(['stock_initial' => -5, 'stock_disponible' => 4]);

        $this->actingAs($this->gestionnaire)->post(route('articles.stock_initial.regulariser', $a->id), ['stock_initial' => 3, 'motif' => 'Inventaire de reprise du 01/01/2026'])
            ->assertForbidden();
        $this->regulariser($a, 3)->assertRedirect(route('articles.show', $a->id))
            ->assertSessionHas('success', 'Stock initial régularisé ; la régularisation est enregistrée dans le journal.');
        $this->assertSame([3, 4, 1, 0], [(int) $a->fresh()->stock_initial, (int) $a->fresh()->stock_disponible, JournalRegularisation::count(), MouvementStock::count()]);

        // Seconde régularisation : plus rien de négatif, refus avec le message existant.
        $this->regulariser($a, 5)->assertSessionHasErrors(['stock_initial' => 'Le stock initial de cet article n’est pas négatif : aucune régularisation à faire.']);
        $this->assertSame([3, 1], [(int) $a->fresh()->stock_initial, JournalRegularisation::count()]);
    }

    /** Cas 8 : échec après l'écriture du stock initial (enregistrement du prix) : tout est annulé. */
    public function test_echec_pendant_le_parametrage_tout_est_annule(): void
    {
        $a = $this->article('Classeur', 0, 100);
        Article::saving(function (Article $x) {
            if ($x->isDirty('prix_unitaire')) {
                throw new RuntimeException('Interruption simulée');
            }
        });

        $this->withoutExceptionHandling();
        try {
            $this->parametrer($a, ['prix_unitaire' => 999, 'stock_initial' => 25]);
            $this->fail('L’interruption simulée devait interrompre le paramétrage.');
        } catch (RuntimeException $e) {
            $this->assertSame('Interruption simulée', $e->getMessage());
        }
        $this->assertSame([0, 0, 100.0], [(int) $a->fresh()->stock_initial, (int) $a->fresh()->stock_disponible, (float) $a->fresh()->prix_unitaire]);
    }

    /** Cas 8 : échec à l'écriture du journal de régularisation : stock initial inchangé. */
    public function test_echec_pendant_la_regularisation_tout_est_annule(): void
    {
        $a = $this->article('Agrafeuse', 0, 4000);
        DB::table('articles')->where('id', $a->id)->update(['stock_initial' => -5, 'stock_disponible' => 4]);
        JournalRegularisation::creating(function () {
            throw new RuntimeException('Interruption simulée');
        });

        $this->withoutExceptionHandling();
        try {
            $this->regulariser($a, 3);
            $this->fail('L’interruption simulée devait interrompre la régularisation.');
        } catch (RuntimeException $e) {
            $this->assertSame('Interruption simulée', $e->getMessage());
        }
        $this->assertSame([-5, 4, 0], [(int) $a->fresh()->stock_initial, (int) $a->fresh()->stock_disponible, JournalRegularisation::count()]);
    }

    /** Après migration : les trois chemins écrivent le stock initial uniquement par le registre. */
    public function test_les_ecritures_de_stock_initial_passent_par_le_registre(): void
    {
        $corps = function (string $classe, string $methode): string {
            $m = new \ReflectionMethod($classe, $methode);
            $l = file($m->getFileName());

            return implode('', array_slice($l, $m->getStartLine() - 1, $m->getEndLine() - $m->getStartLine() + 1));
        };

        $store = $corps(ArticleController::class, 'store');
        $this->assertStringContainsString('->creerArticle(', $store);
        $this->assertStringNotContainsString('Article::create', $store);

        $parametrage = $corps(ArticleController::class, 'parametrerStock');
        foreach (['new RegistreStock()', '->verrouiller(', '->definirStockInitial('] as $attendu) {
            $this->assertStringContainsString($attendu, $parametrage);
        }
        foreach (["\$valeurs['stock_initial']", "\$valeurs['stock_disponible']", 'lockForUpdate', 'MouvementStock::'] as $interdit) {
            $this->assertStringNotContainsString($interdit, $parametrage, "Encore présent : {$interdit}");
        }

        $regularisation = $corps(\App\Stock\RegularisationStockInitial::class, 'regulariser');
        foreach (['new RegistreStock()', '->verrouiller(', '->regulariserStockInitialNegatif('] as $attendu) {
            $this->assertStringContainsString($attendu, $regularisation);
        }
        foreach (['forceFill', 'lockForUpdate', "'stock_initial' => \$nouveauStockInitial]"] as $interdit) {
            $this->assertStringNotContainsString($interdit, $regularisation, "Encore présent : {$interdit}");
        }
    }
}
