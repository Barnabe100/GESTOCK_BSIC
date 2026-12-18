<?php

namespace Tests\Feature\Stock;

use App\Etats\Valorisation;
use App\Models\Article;
use App\Models\ArticleCommande;
use App\Models\ArticleDemande;
use App\Models\Categorie;
use App\Models\Commande;
use App\Models\Demande;
use App\Models\Fournisseur;
use App\Models\MouvementStock;
use App\Models\TypeArticle;
use App\Models\User;
use App\Support\ProtectionsBase;
use Illuminate\Database\QueryException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Tests\Feature\Inventaire\OutilsInventaire;
use Tests\Support\EtatStockHistorique;
use Tests\TestCase;

/**
 * H2e : protections EN BASE de l'intégrité du stock, éprouvées par des
 * écritures SQL directes (constructeur de requêtes de base, SQL brut), donc
 * hors des gardes applicatives H2c et H2d et sans aucun événement Eloquent.
 *
 * - M-1 : un mouvement n'est jamais modifié ni supprimé (déclencheurs) ;
 * - M-2 : un article, une catégorie ou un type d'article encore référencé ne
 *   peut pas être supprimé, et aucune cascade n'efface le journal.
 *
 * Chaque refus est vérifié sur les données relues en base. Les opérations
 * légitimes passent par leurs chemins réels (écrans, RegistreStock).
 */
class H2eProtectionsBaseTest extends TestCase
{
    use OutilsInventaire;
    use RefreshDatabase;

    private const MOTIF = 'Inventaire de reprise du 01/01/2026';

    protected function setUp(): void
    {
        parent::setUp();
        $this->preparerInventaire();
    }

    /** L'écriture SQL est refusée par le serveur ; le message attendu est vérifié. */
    private function refuseeParLaBase(callable $ecriture, string $fragment): void
    {
        try {
            $ecriture();
        } catch (QueryException $e) {
            $this->assertStringContainsString($fragment, $e->getMessage());

            return;
        }
        $this->fail('Écriture SQL acceptée alors qu’elle viole une protection en base.');
    }

    /** @return array<int, array<string, mixed>> mouvements relus en base */
    private function mouvements(): array
    {
        return DB::table('mouvement_stocks')->orderBy('id')->get()->map(fn ($m) => (array) $m)->keyBy('id')->all();
    }

    private function rebuter(Article $a, int $q)
    {
        return $this->actingAs($this->gestionnaire)->from('/x')->put(route('articles.rebut', $a->id),
            ['quantite' => $q, 'motif' => 'Casse', 'date_rebut' => now()->toDateString()]);
    }

    /* ------------------------------------------------------------------
     | État et vérification
     * ------------------------------------------------------------------ */

    public function test_protections_installees_et_conformes_apres_les_migrations(): void
    {
        $controles = ProtectionsBase::verifier();
        $this->assertTrue(ProtectionsBase::conformes($controles), json_encode(array_values(array_filter($controles, fn ($c) => ! $c['conforme'])), JSON_UNESCAPED_UNICODE));
        $this->assertSame(1 + count(ProtectionsBase::DEFINITIONS) + count(ProtectionsBase::CLES_RESTRICT), count($controles));
        $this->assertSame(array_fill_keys(array_keys(ProtectionsBase::DECLENCHEURS), true), ProtectionsBase::etat());

        $commande = $this->artisan('gestok:verifier-protections-base');
        foreach (array_keys(ProtectionsBase::DEFINITIONS) as $nom) {
            $commande->expectsOutputToContain("[OK] Déclencheur {$nom}");
        }
        $commande->expectsOutputToContain('[OK] Clé étrangère mouvement_stocks.article_id → articles')
            ->expectsOutputToContain('[OK] Clé étrangère articles.categorie_id → categories')
            ->expectsOutputToContain('[OK] Clé étrangère articles.type_article_id → type_articles')
            ->expectsOutputToContain('Protections en base présentes et conformes.')
            ->assertExitCode(0)
            ->run();

        $this->artisan('gestok:verifier-prerequis')->expectsOutputToContain('Protections en base : présentes et conformes')->assertSuccessful();
    }

    public function test_verification_en_lecture_seule(): void
    {
        $a = $this->article('Ramette', 10);
        $this->rebuter($a, 2)->assertSessionHas('success');
        $avant = [$this->mouvements(), DB::table('articles')->orderBy('id')->get()->map(fn ($l) => (array) $l)->all()];

        ProtectionsBase::verifier();
        $this->artisan('gestok:verifier-protections-base')->assertExitCode(0);

        $this->assertSame($avant, [$this->mouvements(), DB::table('articles')->orderBy('id')->get()->map(fn ($l) => (array) $l)->all()]);
    }

    /* ------------------------------------------------------------------
     | M-1 : mouvements immuables en base
     * ------------------------------------------------------------------ */

    public function test_m1_modification_sql_directe_refusee_pour_chaque_colonne(): void
    {
        $a = $this->article('Ramette', 10);
        $autre = $this->article('Toner', 5);
        $this->rebuter($a, 3)->assertSessionHas('success');
        $m = MouvementStock::sole();
        $avant = $this->mouvements();

        foreach ([
            ['quantite' => 99], ['date_mouvement' => '2020-01-01'], ['type' => 'ENTREE'], ['sens' => '+'],
            ['article_id' => $autre->id], ['prix_unitaire' => 1], ['inventaire_ligne_id' => 123456], ['motif' => 'Réécrit'],
            ['user_id' => null], ['created_at' => now()->subYear()], ['updated_at' => now()->addDay()],
            ['source_type' => null, 'source_id' => null, 'reference_source' => null],
        ] as $modification) {
            $this->refuseeParLaBase(fn () => DB::table('mouvement_stocks')->where('id', $m->id)->update($modification), 'immuable');
        }
        // SQL brut, mise à jour de masse, et Eloquent sans événements par le constructeur de base.
        $this->refuseeParLaBase(fn () => DB::update('UPDATE mouvement_stocks SET quantite = quantite + 1'), 'immuable');
        $this->refuseeParLaBase(fn () => DB::statement('UPDATE mouvement_stocks SET motif = ? WHERE id = ?', ['x', $m->id]), 'immuable');
        $this->refuseeParLaBase(fn () => MouvementStock::withoutEvents(fn () => MouvementStock::whereKey($m->id)->toBase()->update(['quantite' => 1])), 'immuable');
        $this->refuseeParLaBase(fn () => DB::table('mouvement_stocks')->where('id', $m->id)->increment('quantite'), 'immuable');

        $this->assertSame($avant, $this->mouvements(), 'Mouvement inchangé en base.');
    }

    public function test_m1_suppression_sql_directe_refusee(): void
    {
        $a = $this->article('Ramette', 10);
        $this->rebuter($a, 3)->assertSessionHas('success');
        $m = MouvementStock::sole();
        $avant = $this->mouvements();

        $this->refuseeParLaBase(fn () => DB::table('mouvement_stocks')->where('id', $m->id)->delete(), 'suppression interdite');
        $this->refuseeParLaBase(fn () => DB::table('mouvement_stocks')->delete(), 'suppression interdite');
        $this->refuseeParLaBase(fn () => DB::delete('DELETE FROM mouvement_stocks WHERE id = ?', [$m->id]), 'suppression interdite');
        $this->refuseeParLaBase(fn () => MouvementStock::withoutEvents(fn () => MouvementStock::query()->toBase()->delete()), 'suppression interdite');
        // REPLACE supprime puis réinsère : refusé ; ON DUPLICATE KEY UPDATE modifie : refusé.
        $ligne = DB::table('mouvement_stocks')->where('id', $m->id)->first();
        $this->refuseeParLaBase(fn () => DB::table('mouvement_stocks')->upsert([(array) $ligne], ['id'], ['quantite']), 'immuable');
        $this->refuseeParLaBase(fn () => DB::statement('REPLACE INTO mouvement_stocks (id, article_id, type, quantite, created_at, updated_at) VALUES (?, ?, ?, ?, NOW(), NOW())',
            [$m->id, $a->id, 'REBUT', 1]), 'suppression interdite');

        $this->assertSame($avant, $this->mouvements(), 'Journal intact.');
    }

    public function test_m1_insertion_toujours_possible(): void
    {
        $a = $this->article('Ramette', 10);
        // Par RegistreStock (écran) et par le constructeur de base (jeu d'essai) : l'insertion n'est pas visée par M-1.
        $this->rebuter($a, 1)->assertSessionHas('success');
        EtatStockHistorique::mouvement(['article_id' => $a->id, 'type' => 'ENTREE', 'quantite' => 4, 'prix_unitaire' => 100, 'date_mouvement' => now()->toDateString()]);

        $this->assertSame(2, MouvementStock::count());
    }

    /* ------------------------------------------------------------------
     | M-2 : suppressions refusées, aucune cascade vers le journal
     * ------------------------------------------------------------------ */

    public function test_m2_suppression_d_un_article_ayant_des_mouvements_refusee(): void
    {
        $a = $this->article('Ramette', 10);
        $this->rebuter($a, 2)->assertSessionHas('success');
        $avant = $this->mouvements();

        $this->refuseeParLaBase(fn () => DB::table('articles')->where('id', $a->id)->delete(), '1451');
        $this->refuseeParLaBase(fn () => Article::withoutEvents(fn () => Article::whereKey($a->id)->toBase()->delete()), '1451');
        $this->refuseeParLaBase(fn () => DB::delete('DELETE FROM articles WHERE id = ?', [$a->id]), '1451');

        $this->assertTrue(DB::table('articles')->where('id', $a->id)->exists());
        $this->assertSame($avant, $this->mouvements());
    }

    public function test_m2_suppression_d_une_categorie_ou_d_un_type_reference_refusee(): void
    {
        $a = $this->article('Ramette', 10);   // fabrique : catégorie et type propres, sans mouvement
        $avec = $this->article('Toner', 10);
        $this->rebuter($avec, 1)->assertSessionHas('success');
        $avant = [$this->mouvements(), DB::table('articles')->count()];

        foreach ([$a, $avec] as $article) {
            $this->refuseeParLaBase(fn () => DB::table('categories')->where('id', $article->categorie_id)->delete(), '1451');
            $this->refuseeParLaBase(fn () => DB::table('type_articles')->where('id', $article->type_article_id)->delete(), '1451');
            $this->refuseeParLaBase(fn () => Categorie::withoutEvents(fn () => Categorie::whereKey($article->categorie_id)->delete()), '1451');
            $this->refuseeParLaBase(fn () => TypeArticle::withoutEvents(fn () => TypeArticle::whereKey($article->type_article_id)->delete()), '1451');
        }

        $this->assertSame($avant, [$this->mouvements(), DB::table('articles')->count()], 'Aucune suppression en cascade.');
        $this->assertSame(2, DB::table('categories')->whereIn('id', [$a->categorie_id, $avec->categorie_id])->count());
        $this->assertSame(2, DB::table('type_articles')->whereIn('id', [$a->type_article_id, $avec->type_article_id])->count());
    }

    public function test_m2_suppressions_non_referencees_toujours_possibles(): void
    {
        $categorie = Categorie::factory()->create();
        $type = TypeArticle::factory()->create();
        $sansMouvement = $this->article('Agrafes', 0);

        $this->assertSame(1, DB::table('categories')->where('id', $categorie->id)->delete());
        $this->assertSame(1, DB::table('type_articles')->where('id', $type->id)->delete());
        $this->assertSame(1, DB::table('articles')->where('id', $sansMouvement->id)->delete(), 'Article sans mouvement : suppression SQL possible (règle applicative D-2 inchangée).');
    }

    /* ------------------------------------------------------------------
     | Opérations métier du stock : inchangées avec les protections
     * ------------------------------------------------------------------ */

    public function test_operations_du_stock_fonctionnent_avec_les_protections(): void
    {
        $a = $this->article('Ramette', 10, 100);

        // Réception de commande.
        $c = Commande::forceCreate(['numero_bon_commande' => 'BC-H2E-'.Str::random(5), 'date' => now()->subWeek()->toDateString(), 'montant' => 600,
            'fournisseur_id' => Fournisseur::factory()->create()->id, 'statut' => 'Prête pour validation', 'validation' => 1, 'livraison' => 0, 'archiver' => 0]);
        $l = ArticleCommande::create(['commande_id' => $c->id, 'article_id' => $a->id, 'quantite' => 5, 'prix_unitaire' => 120, 'quantite_livree' => 0, 'quantite_restante' => 5]);
        $this->actingAs($this->gestionnaire)->from('/x')->put(route('commandes.livrer', $c), [
            'date_livraison' => now()->toDateString(), 'quantites' => [$l->id => 5], 'jeton_reception' => (string) Str::uuid(),
        ])->assertSessionHasNoErrors()->assertSessionMissing('error');

        // Livraison d'une demande.
        $d = Demande::factory()->create(['user_id' => User::factory()->create()->id, 'statut' => 'En attente livraison',
            'validation_superieur' => 1, 'validation_gestionnaire' => 1, 'validation_finale' => 1, 'livraison' => 0]);
        ArticleDemande::factory()->create(['demande_id' => $d->id, 'article_id' => $a->id, 'quantite' => 3, 'quantite_accordee' => 3]);
        $this->actingAs($this->gestionnaire)->from('/x')->post(route('demandes.livrer', $d))->assertSessionHas('success', 'Demande livrée');

        // Mise au rebut.
        $this->rebuter($a, 2)->assertSessionHas('success');

        // Validation d'inventaire (manque de 1).
        $i = $this->inventaireSoumis([[$a->fresh(), 9]]);
        $this->valider($i)->assertSessionHas('success');

        $this->assertSame([10, 9], [(int) $a->fresh()->stock_initial, (int) $a->fresh()->stock_disponible]);
        $this->assertSame(['ENTREE', 'SORTIE', 'REBUT', 'AJUSTEMENT'], MouvementStock::orderBy('id')->pluck('type')->all());
        $this->assertSame(9, $this->registre($a));

        // Stock initial : paramétrage d'un article sans mouvement, régularisation d'un stock initial négatif.
        $neuf = Article::create(['code' => 'H2E-N', 'libelle' => 'Neuf', 'prix_unitaire' => 50, 'stock_securite' => 1,
            'categorie_id' => $a->categorie_id, 'type_article_id' => $a->type_article_id]);
        $this->actingAs($this->gestionnaire)->from(route('articles.index'))->put(route('articles.update', $neuf->id),
            ['prix_unitaire' => 50, 'stock_initial' => 8, 'stock_securite' => 1])->assertSessionHas('success');
        $this->assertSame([8, 8], [(int) $neuf->fresh()->stock_initial, (int) $neuf->fresh()->stock_disponible]);
        $negatif = EtatStockHistorique::poser($this->article('Toner', 0), ['stock_initial' => -5, 'stock_disponible' => 4]);
        $this->actingAs($this->superAdmin)->from(route('articles.show', $negatif->id))
            ->post(route('articles.stock_initial.regulariser', $negatif->id), ['stock_initial' => 3, 'motif' => self::MOTIF])->assertSessionHasNoErrors();
        $this->assertSame([3, 4], [(int) $negatif->fresh()->stock_initial, (int) $negatif->fresh()->stock_disponible]);

        // Consultation des mouvements et valorisation CMUP.
        $this->actingAs($this->gestionnaire)->get(route('mouvements.index'))->assertOk()->assertSee('Ramette');
        $cmup = Valorisation::pour([$a->fresh()])->cmupA((int) $a->id, now()->toDateString());
        $this->assertEqualsWithDelta((10 * 100 + 5 * 120) / 15, $cmup, 0.01, 'CMUP : stock initial au prix de la fiche, puis réception à 120.');

        // Les mouvements créés restent immuables en base.
        $avant = $this->mouvements();
        foreach (array_keys($avant) as $id) {
            $this->refuseeParLaBase(fn () => DB::table('mouvement_stocks')->where('id', $id)->update(['quantite' => 0]), 'immuable');
            $this->refuseeParLaBase(fn () => DB::table('mouvement_stocks')->where('id', $id)->delete(), 'suppression interdite');
        }
        $this->assertSame($avant, $this->mouvements());
    }
}
