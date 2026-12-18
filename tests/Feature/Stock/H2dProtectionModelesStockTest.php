<?php

namespace Tests\Feature\Stock;

use App\Models\Article;
use App\Models\MouvementStock;
use App\Models\RegularisationStockInitial as JournalRegularisation;
use App\Stock\CoutStockInitial;
use App\Stock\Protection\AutorisationEcriture;
use App\Stock\Protection\EcritureStockInterdite;
use App\Stock\Registre\OrigineOperation;
use App\Stock\RegistreStock;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\Feature\Inventaire\OutilsInventaire;
use Tests\Support\EtatStockHistorique;
use Tests\TestCase;

/**
 * H2d : protections des modèles Article et MouvementStock contre les
 * écritures Eloquent qui contournent RegistreStock (quantités, mouvements)
 * ou CoutStockInitial (coût du stock initial).
 *
 * Chaque refus est vérifié sur les données RÉELLEMENT persistées (ligne
 * relue en base, identique avant et après), pas seulement sur l'exception.
 * Les opérations légitimes passent par leurs chemins réels (écrans,
 * RegistreStock, CoutStockInitial).
 */
class H2dProtectionModelesStockTest extends TestCase
{
    use OutilsInventaire;
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->preparerInventaire();
    }

    /** L'écriture est refusée par la garde H2d (et non par une autre erreur). */
    private function refuse(callable $ecriture, string $fragment = ''): EcritureStockInterdite
    {
        try {
            $ecriture();
        } catch (EcritureStockInterdite $e) {
            $this->addToAssertionCount(1);
            if ($fragment !== '') {
                $this->assertStringContainsString($fragment, $e->getMessage());
            }

            return $e;
        }
        $this->fail('Écriture acceptée alors qu’elle contourne le propriétaire de la donnée de stock.');
    }

    /** @return array<string, mixed> ligne relue en base */
    private function ligneArticle(Article $a): array
    {
        return (array) DB::table('articles')->where('id', $a->id)->first();
    }

    /** @return array<int, array<string, mixed>> mouvements relus en base */
    private function mouvementsEnBase(): array
    {
        return DB::table('mouvement_stocks')->orderBy('id')->get()->map(fn ($m) => (array) $m)->all();
    }

    private function attributsArticle(array $autres = []): array
    {
        $modele = Article::factory()->make()->only(['code', 'libelle', 'prix_unitaire', 'stock_securite', 'archiver', 'categorie_id', 'type_article_id']);

        return $autres + $modele;
    }

    /** Mise au rebut par le registre, dans la transaction de l'appelant (chemin légitime). */
    private function rebuterParLeRegistre(Article $a, int $quantite): MouvementStock
    {
        return DB::transaction(function () use ($a, $quantite) {
            $registre = new RegistreStock();
            $registre->verrouiller([$a->id]);

            return $registre->rebuter($a->id, $quantite, OrigineOperation::miseAuRebut('Casse H2d', now()->toDateString(), $this->gestionnaire->id));
        });
    }

    /* ------------------------------------------------------------------
     | Article : matrice 1 à 9
     * ------------------------------------------------------------------ */

    /** Article 1 : création à stock nul, par Eloquent ou par RegistreStock. */
    public function test_article_1_creation_a_stock_nul_autorisee(): void
    {
        $direct = Article::create($this->attributsArticle(['stock_initial' => 0, 'stock_disponible' => 0]));
        $sansStock = Article::create($this->attributsArticle());
        $parRegistre = DB::transaction(fn () => (new RegistreStock())->creerArticle($this->attributsArticle()));

        foreach ([$direct, $sansStock, $parRegistre] as $a) {
            $ligne = $this->ligneArticle($a);
            $this->assertSame([0, 0, null, null], [(int) $ligne['stock_initial'], (int) $ligne['stock_disponible'], $ligne['cout_stock_initial'], $ligne['cout_stock_initial_fige_le']]);
        }
        $this->assertSame(3, Article::count());
        $this->assertSame(0, MouvementStock::count());
    }

    /** Article 2 : création avec une quantité (ou un coût) injectée directement, par toutes les voies Eloquent. */
    public function test_article_2_creation_avec_stock_injecte_refusee(): void
    {
        $this->refuse(fn () => Article::create($this->attributsArticle(['stock_initial' => 5])), 'stock_initial');
        $this->refuse(fn () => Article::create($this->attributsArticle(['stock_disponible' => 5])), 'stock_disponible');
        $this->refuse(fn () => Article::forceCreate($this->attributsArticle(['stock_initial' => 5, 'stock_disponible' => 5])));
        $this->refuse(fn () => (new Article($this->attributsArticle(['stock_disponible' => 7])))->save());
        $this->refuse(fn () => (new Article($this->attributsArticle(['stock_disponible' => 7])))->saveQuietly());
        $this->refuse(fn () => Article::withoutEvents(fn () => Article::create($this->attributsArticle(['stock_initial' => 2]))));
        $this->refuse(fn () => Article::factory()->create(['stock_disponible' => 3]));
        $this->refuse(fn () => Article::insert([$this->attributsArticle(['stock_disponible' => 4])]));
        $this->refuse(fn () => Article::query()->insertGetId($this->attributsArticle(['stock_initial' => 4])));
        $this->refuse(fn () => Article::query()->insertOrIgnore([$this->attributsArticle(['stock_initial' => 4])]));
        $this->refuse(fn () => Article::firstOrCreate(['code' => 'H2D-1'], $this->attributsArticle(['stock_disponible' => 9])));
        $this->refuse(fn () => Article::forceCreate($this->attributsArticle(['cout_stock_initial' => 12, 'cout_stock_initial_fige_le' => now()])), 'cout_stock_initial');
        // Création par le registre : une quantité non nulle reste une erreur d'usage (H2c-1, inchangé).
        $this->assertThrows(fn () => DB::transaction(fn () => (new RegistreStock())->creerArticle($this->attributsArticle(['stock_initial' => 5]))),
            \App\Stock\Registre\UsageRegistreInvalide::class);

        $this->assertSame(0, Article::count(), 'Aucun article créé.');
    }

    /** Article 3 à 8 : modification de la quantité d'un article existant par le modèle. */
    public function test_article_3_a_8_modification_par_le_modele_refusee(): void
    {
        $a = $this->article('Ramette', 10);
        $avant = $this->ligneArticle($a);

        // 3 et 7 : affectation directe puis save().
        $this->refuse(function () use ($a) { $a->stock_disponible = 99; $a->save(); }, 'stock_disponible');
        $this->refuse(function () use ($a) { $a->refresh(); $a->stock_initial = 99; $a->save(); }, 'stock_initial');
        // 4 : fill().
        $this->refuse(fn () => $a->refresh()->fill(['stock_disponible' => 50])->save());
        // 5 : forceFill().
        $this->refuse(fn () => $a->refresh()->forceFill(['stock_initial' => 50, 'stock_disponible' => 50])->save());
        // 6 : update().
        $this->refuse(fn () => $a->refresh()->update(['stock_disponible' => 0]));
        $this->refuse(fn () => $a->refresh()->update(['stock_initial' => 0, 'libelle' => 'Renommé']));
        // 8 : saveQuietly() (sans événements) et écritures sans événements.
        $this->refuse(fn () => $a->refresh()->forceFill(['stock_disponible' => 12])->saveQuietly());
        $this->refuse(fn () => $a->refresh()->updateQuietly(['stock_disponible' => 12]));
        $this->refuse(fn () => Article::withoutEvents(fn () => $a->refresh()->update(['stock_disponible' => 12])));
        // Variantes Eloquent : increment()/decrement() d'un modèle, updateOrCreate(), push().
        $this->refuse(fn () => $a->refresh()->increment('stock_disponible', 5));
        $this->refuse(fn () => $a->refresh()->decrement('stock_disponible', 5));
        $this->refuse(fn () => Article::updateOrCreate(['id' => $a->id], ['stock_disponible' => 1]));
        $this->refuse(function () use ($a) { $a->refresh(); $a->stock_disponible = 3; $a->push(); });

        $this->assertSame($avant, $this->ligneArticle($a), 'Ligne de l’article inchangée en base.');
    }

    /** Article 9 : mises à jour en masse par le constructeur de requêtes Eloquent. */
    public function test_article_9_mises_a_jour_en_masse_refusees(): void
    {
        $a = $this->article('Ramette', 10);
        $b = $this->article('Toner', 4);
        $avant = [$this->ligneArticle($a), $this->ligneArticle($b)];

        $this->refuse(fn () => Article::where('libelle', 'Ramette')->update(['stock_disponible' => 0]));
        $this->refuse(fn () => Article::query()->update(['stock_initial' => 0]));
        $this->refuse(fn () => Article::whereKey($a->id)->update(['stock_disponible' => 0]), 'stock_disponible');
        $this->refuse(fn () => Article::whereKey($a->id)->update(['articles.stock_disponible' => 0]));
        $this->refuse(fn () => Article::whereKey($a->id)->update(['`stock_disponible`' => 0]));
        $this->refuse(fn () => Article::query()->increment('stock_disponible', 3));
        $this->refuse(fn () => Article::whereKey($a->id)->decrement('stock_disponible'));
        $this->refuse(fn () => Article::whereKey($a->id)->increment(DB::raw('stock_disponible')));
        $this->refuse(fn () => Article::whereKey($a->id)->increment('stock_securite', 1, ['stock_disponible' => 0]));
        $this->refuse(fn () => Article::query()->incrementEach(['stock_disponible' => 1]));
        $this->refuse(fn () => Article::query()->decrementEach(['stock_initial' => 1]));
        $this->refuse(fn () => Article::upsert([['id' => $a->id] + $this->attributsArticle(['stock_disponible' => 0])], ['id'], ['stock_disponible']));
        $this->refuse(fn () => Article::query()->updateOrInsert(['id' => $a->id], ['stock_disponible' => 0]));
        $this->refuse(fn () => Article::query()->insertUsing(['code', 'stock_disponible'], DB::table('articles')->select('code', 'stock_disponible')));
        $this->refuse(fn () => Article::whereKey($a->id)->update(['cout_stock_initial' => 1, 'cout_stock_initial_fige_le' => now()]), 'cout_stock_initial');
        // Par une relation : $mouvement->article()->update(...).
        $mouvement = $this->rebuterParLeRegistre($a, 1);
        $avant[0] = $this->ligneArticle($a);
        $this->refuse(fn () => $mouvement->article()->update(['stock_disponible' => 100]));

        $this->assertSame($avant, [$this->ligneArticle($a), $this->ligneArticle($b)], 'Lignes inchangées en base.');

        // Les champs sans lien avec les quantités restent modifiables, en masse comme par le modèle.
        Article::whereKey($a->id)->update(['stock_securite' => 7]);
        $b->update(['prix_unitaire' => 999, 'libelle' => 'Toner noir']);
        $this->assertSame([7, '999.00', 'Toner noir', 4], [(int) $this->ligneArticle($a)['stock_securite'], (string) $this->ligneArticle($b)['prix_unitaire'],
            $this->ligneArticle($b)['libelle'], (int) $this->ligneArticle($b)['stock_disponible']]);
    }

    /** Coût du stock initial (valorisation R-03) : écrit par CoutStockInitial seul, même avant le gel. */
    public function test_cout_du_stock_initial_protege_avant_et_apres_le_gel(): void
    {
        $a = $this->article('Ramette', 10, 2500);
        $avant = $this->ligneArticle($a);

        $this->refuse(fn () => $a->refresh()->forceFill(['cout_stock_initial' => 1])->save(), 'cout_stock_initial');
        $this->refuse(fn () => $a->refresh()->forceFill(['cout_stock_initial_fige_le' => now()])->saveQuietly());
        $this->refuse(fn () => Article::whereKey($a->id)->update(['cout_stock_initial' => 1]));
        $this->assertSame($avant, $this->ligneArticle($a));

        // Gel légitime au premier mouvement (crochet du modèle, sous le registre).
        $this->rebuterParLeRegistre($a, 1);
        $fige = $this->ligneArticle($a);
        $this->assertSame('2500.00', (string) $fige['cout_stock_initial']);
        $this->assertNotNull($fige['cout_stock_initial_fige_le']);

        // Après le gel : refus d'origine (R-03) par le modèle, refus H2d par requête.
        $this->assertThrows(fn () => $a->refresh()->forceFill(['cout_stock_initial' => 1])->save(), \LogicException::class, 'Le coût du stock initial est figé');
        $this->refuse(fn () => Article::whereKey($a->id)->update(['cout_stock_initial' => 1]));
        $this->assertSame($fige, $this->ligneArticle($a));

        // Correction exceptionnelle légitime (permission, motif, journal).
        CoutStockInitial::corriger($a->refresh(), 2600, 'Facture fournisseur n° 42 retrouvée', $this->superAdmin);
        $this->assertSame('2600.00', (string) $this->ligneArticle($a)['cout_stock_initial']);
    }

    /** Suppression d'un article : refusée s'il a des mouvements (la cascade SQL effacerait le journal). */
    public function test_suppression_d_article_avec_mouvements_refusee(): void
    {
        $a = $this->article('Ramette', 10);
        $this->rebuterParLeRegistre($a, 2);
        $mouvements = $this->mouvementsEnBase();

        $this->refuse(fn () => $a->delete(), 'mouvements');
        $this->refuse(fn () => Article::destroy($a->id));
        $this->refuse(fn () => Article::whereKey($a->id)->delete());
        $this->refuse(fn () => Article::query()->forceDelete());
        $this->refuse(fn () => $a->deleteQuietly());
        $this->refuse(fn () => Article::query()->truncate());
        $this->assertSame($mouvements, $this->mouvementsEnBase());
        $this->assertTrue(Article::whereKey($a->id)->exists());

        // Sans mouvement : comportement Eloquent ordinaire (aucune donnée de stock perdue de façon non tracée).
        $neuf = Article::create($this->attributsArticle());
        $neuf->delete();
        $this->assertFalse(Article::whereKey($neuf->id)->exists());
    }

    /* ------------------------------------------------------------------
     | Article : matrice 10 à 12 (chemins légitimes)
     * ------------------------------------------------------------------ */

    /** Article 10 : paramétrage du stock initial par l'écran (règles H2b/H2c inchangées). */
    public function test_article_10_parametrage_legitime_du_stock_initial(): void
    {
        $a = Article::create($this->attributsArticle(['prix_unitaire' => 100, 'stock_securite' => 2]));

        $this->actingAs($this->gestionnaire)->from(route('articles.index'))->put(route('articles.update', $a->id), [
            'prix_unitaire' => 150, 'stock_initial' => 40, 'stock_securite' => 5,
        ])->assertRedirect(route('articles.index'))->assertSessionHas('success', 'Stock paramétré avec succès.');

        $ligne = $this->ligneArticle($a);
        $this->assertSame([40, 40, '150.00', 5], [(int) $ligne['stock_initial'], (int) $ligne['stock_disponible'], (string) $ligne['prix_unitaire'], (int) $ligne['stock_securite']]);
        $this->assertSame(0, MouvementStock::count(), 'Aucun mouvement d’initialisation.');
    }

    /** Article 11 : régularisation d'un stock initial négatif (stock disponible inchangé, journal). */
    public function test_article_11_regularisation_legitime_du_stock_initial(): void
    {
        $a = $this->article('Ramette', 0);
        EtatStockHistorique::poser($a, ['stock_initial' => -5, 'stock_disponible' => 4]);   // donnée ancienne

        $this->actingAs($this->superAdmin)->from(route('articles.show', $a->id))
            ->post(route('articles.stock_initial.regulariser', $a->id), ['stock_initial' => 3, 'motif' => 'Inventaire de reprise du 01/01/2026'])
            ->assertSessionHasNoErrors();

        $ligne = $this->ligneArticle($a);
        $this->assertSame([3, 4], [(int) $ligne['stock_initial'], (int) $ligne['stock_disponible']]);
        $this->assertSame([-5, 3], [JournalRegularisation::sole()->ancien_stock_initial, JournalRegularisation::sole()->nouveau_stock_initial]);
    }

    /** Article 12 et Mouvement 4 : écritures légitimes du registre ; l'autorisation ne survit pas à l'écriture. */
    public function test_article_12_et_mouvement_4_ecritures_legitimes_du_registre(): void
    {
        $a = $this->article('Ramette', 10, 2500);

        $mouvement = $this->rebuterParLeRegistre($a, 3);
        $this->assertSame([10, 7], [(int) $this->ligneArticle($a)['stock_initial'], (int) $this->ligneArticle($a)['stock_disponible']]);
        $this->assertSame([['REBUT', 3, 'MISE_AU_REBUT', 'Casse H2d']], array_map(fn ($m) => [$m['type'], (int) $m['quantite'], $m['source_type'], $m['motif']], $this->mouvementsEnBase()));
        $this->assertTrue($mouvement->exists);
        $this->assertNotNull($this->ligneArticle($a)['cout_stock_initial_fige_le'], 'Crochet de gel du coût exécuté.');

        $neuf = Article::create($this->attributsArticle());
        DB::transaction(function () use ($neuf) {
            $registre = new RegistreStock();
            $registre->verrouiller([$neuf->id]);
            $registre->definirStockInitial($neuf->id, 12);
        });
        $this->assertSame([12, 12], [(int) $this->ligneArticle($neuf)['stock_initial'], (int) $this->ligneArticle($neuf)['stock_disponible']]);

        $negatif = $this->article('Toner', 0);
        EtatStockHistorique::poser($negatif, ['stock_initial' => -2, 'stock_disponible' => 1]);
        DB::transaction(function () use ($negatif) {
            $registre = new RegistreStock();
            $registre->verrouiller([$negatif->id]);
            $registre->regulariserStockInitialNegatif($negatif->id, 0);
        });
        $this->assertSame([0, 1], [(int) $this->ligneArticle($negatif)['stock_initial'], (int) $this->ligneArticle($negatif)['stock_disponible']]);

        // Après l'écriture du registre, aucune autorisation ne subsiste.
        $this->refuse(fn () => Article::whereKey($a->id)->update(['stock_disponible' => 100]));
        $this->refuse(fn () => MouvementStock::create(['article_id' => $a->id, 'type' => 'REBUT', 'quantite' => 1, 'date_mouvement' => now()]));
        $this->assertSame(7, (int) $this->ligneArticle($a)['stock_disponible']);
        $this->assertSame(1, MouvementStock::count());
    }

    /** Le verrou du registre ne donne aucun droit d'écriture : seule l'opération du registre écrit. */
    public function test_verrou_du_registre_sans_effet_sur_une_ecriture_directe(): void
    {
        $a = $this->article('Ramette', 10);

        $this->refuse(fn () => DB::transaction(function () use ($a) {
            (new RegistreStock())->verrouiller([$a->id]);
            Article::whereKey($a->id)->update(['stock_disponible' => 1]);
        }));
        $this->refuse(fn () => DB::transaction(function () use ($a) {
            (new RegistreStock())->verrouiller([$a->id]);
            MouvementStock::create(['article_id' => $a->id, 'type' => 'REBUT', 'quantite' => 1, 'date_mouvement' => now()]);
        }));

        $this->assertSame(10, (int) $this->ligneArticle($a)['stock_disponible']);
        $this->assertSame(0, MouvementStock::count());
    }

    /** Autorisation : à usage unique, limitée à une connexion, une table, une opération, un article et des colonnes. */
    public function test_autorisation_a_usage_unique_et_ciblee(): void
    {
        $autorisation = new AutorisationEcriture('mysql', 'articles', AutorisationEcriture::MISE_A_JOUR, 5, ['stock_disponible']);

        $this->assertFalse($autorisation->permet('mysql', 'articles', AutorisationEcriture::MISE_A_JOUR, 6, ['stock_disponible']), 'autre article');
        $this->assertFalse($autorisation->permet('mysql', 'articles', AutorisationEcriture::MISE_A_JOUR, null, ['stock_disponible']), 'écriture de masse');
        $this->assertFalse($autorisation->permet('mysql', 'articles', AutorisationEcriture::MISE_A_JOUR, 5, ['stock_initial']), 'autre colonne');
        $this->assertFalse($autorisation->permet('autre', 'articles', AutorisationEcriture::MISE_A_JOUR, 5, ['stock_disponible']), 'autre connexion');
        $this->assertFalse($autorisation->permet('mysql', 'mouvement_stocks', AutorisationEcriture::INSERTION, 5, []), 'autre table');
        $this->assertTrue($autorisation->permet('mysql', 'articles', AutorisationEcriture::MISE_A_JOUR, 5, ['stock_disponible']));
        $autorisation->consommer();
        $this->assertFalse($autorisation->permet('mysql', 'articles', AutorisationEcriture::MISE_A_JOUR, 5, ['stock_disponible']), 'usage unique');

        // Seuls RegistreStock et CoutStockInitial ouvrent leur autorisation (méthode privée), hors écriture aucune n'est ouverte.
        foreach ([RegistreStock::class, CoutStockInitial::class] as $proprietaire) {
            $this->assertTrue((new \ReflectionMethod($proprietaire, 'sousAutorisation'))->isPrivate(), $proprietaire);
            $this->assertFalse($proprietaire::autorisationOuverte(DB::connection()->getName(), 'articles', AutorisationEcriture::MISE_A_JOUR, 1, []));
            $this->assertFalse($proprietaire::consommerAutorisation(DB::connection()->getName(), 'mouvement_stocks', AutorisationEcriture::INSERTION, 1));
        }
    }

    /* ------------------------------------------------------------------
     | MouvementStock : matrice 1 à 13
     * ------------------------------------------------------------------ */

    /** Mouvement 1 à 3 : création directe par toutes les voies Eloquent, sans effet de bord (pas de gel du coût). */
    public function test_mouvement_1_a_3_creation_directe_refusee_sans_effet_de_bord(): void
    {
        $a = $this->article('Ramette', 10, 2500);
        $avant = $this->ligneArticle($a);
        $valeurs = ['article_id' => $a->id, 'type' => 'ENTREE', 'quantite' => 5, 'prix_unitaire' => 100, 'motif' => 'Réception', 'date_mouvement' => now()->toDateString()];

        $this->refuse(fn () => MouvementStock::create($valeurs), 'RegistreStock');                       // 1
        $this->refuse(fn () => MouvementStock::forceCreate($valeurs));                                    // 2
        $this->refuse(fn () => (new MouvementStock($valeurs))->save());                                   // 3
        $this->refuse(fn () => (new MouvementStock($valeurs))->saveQuietly());
        $this->refuse(fn () => MouvementStock::withoutEvents(fn () => MouvementStock::create($valeurs)));
        $this->refuse(fn () => $a->mouvements()->create($valeurs));
        $this->refuse(fn () => MouvementStock::insert([$valeurs]));
        $this->refuse(fn () => MouvementStock::query()->insertGetId($valeurs));
        $this->refuse(fn () => MouvementStock::query()->insertOrIgnore([$valeurs]));
        $this->refuse(fn () => MouvementStock::query()->insertUsing(array_keys($valeurs), DB::table('mouvement_stocks')->select(array_keys($valeurs))));
        $this->refuse(fn () => MouvementStock::firstOrCreate(['article_id' => $a->id, 'type' => 'ENTREE'], $valeurs));

        $this->assertSame([], $this->mouvementsEnBase(), 'Aucun mouvement créé.');
        $this->assertSame($avant, $this->ligneArticle($a), 'Aucun gel du coût : la garde passe avant le crochet.');
    }

    /** Mouvement 5 à 9 : modification d'un mouvement existant par le modèle. */
    public function test_mouvement_5_a_9_modification_par_le_modele_refusee(): void
    {
        $a = $this->article('Ramette', 10);
        $m = $this->rebuterParLeRegistre($a, 2);
        $avant = $this->mouvementsEnBase();

        $this->refuse(fn () => $m->fresh()->fill(['quantite' => 9])->save(), 'immuable');                  // 5
        $this->refuse(fn () => $m->fresh()->forceFill(['type' => 'ENTREE', 'article_id' => $a->id])->save()); // 6
        $this->refuse(fn () => $m->fresh()->update(['prix_unitaire' => 1, 'date_mouvement' => '2020-01-01'])); // 7
        $this->refuse(function () use ($m) { $f = $m->fresh(); $f->motif = 'Autre motif'; $f->save(); });   // 8
        $this->refuse(function () use ($m) { $f = $m->fresh(); $f->user_id = null; $f->save(); });
        $this->refuse(fn () => $m->fresh()->forceFill(['quantite' => 9])->saveQuietly());                     // 9
        $this->refuse(fn () => $m->fresh()->updateQuietly(['quantite' => 9]));
        $this->refuse(fn () => $m->fresh()->increment('quantite'));
        $this->travel(2)->minutes();   // touch() dans la même seconde ne modifie rien (aucune écriture tentée)
        $this->refuse(fn () => $m->fresh()->touch());
        $this->refuse(fn () => MouvementStock::updateOrCreate(['id' => $m->id], ['quantite' => 9]));

        $this->assertSame($avant, $this->mouvementsEnBase(), 'Mouvement inchangé en base.');
    }

    /** Mouvement 10 : mises à jour en masse. */
    public function test_mouvement_10_mises_a_jour_en_masse_refusees(): void
    {
        $a = $this->article('Ramette', 10);
        $this->rebuterParLeRegistre($a, 2);
        $avant = $this->mouvementsEnBase();

        $this->refuse(fn () => MouvementStock::query()->update(['quantite' => 0]));
        $this->refuse(fn () => MouvementStock::where('article_id', $a->id)->update(['motif' => 'x']));
        $this->refuse(fn () => MouvementStock::query()->increment('quantite'));
        $this->refuse(fn () => MouvementStock::query()->decrement('quantite'));
        $this->refuse(fn () => MouvementStock::query()->incrementEach(['quantite' => 1]));
        $this->refuse(fn () => MouvementStock::query()->decrementEach(['quantite' => 1]));
        $this->refuse(fn () => MouvementStock::query()->touch());
        $this->refuse(fn () => MouvementStock::upsert([['id' => 1, 'quantite' => 0]], ['id']));
        $this->refuse(fn () => MouvementStock::query()->updateOrInsert(['id' => 1], ['quantite' => 0]));
        $this->refuse(fn () => $a->mouvements()->update(['quantite' => 0]));

        $this->assertSame($avant, $this->mouvementsEnBase());
    }

    /** Mouvement 11 à 13 : suppression, unitaire ou en masse. */
    public function test_mouvement_11_a_13_suppression_refusee(): void
    {
        $a = $this->article('Ramette', 10);
        $m = $this->rebuterParLeRegistre($a, 2);
        $avant = $this->mouvementsEnBase();

        $this->refuse(fn () => $m->fresh()->delete(), 'suppression');   // 11
        $this->refuse(fn () => $m->fresh()->forceDelete());              // 12
        $this->refuse(fn () => $m->fresh()->deleteQuietly());
        $this->refuse(fn () => MouvementStock::destroy($m->id));         // 13
        $this->refuse(fn () => MouvementStock::query()->delete());
        $this->refuse(fn () => MouvementStock::where('article_id', $a->id)->forceDelete());
        $this->refuse(fn () => $a->mouvements()->delete());
        $this->refuse(fn () => MouvementStock::query()->truncate());

        $this->assertSame($avant, $this->mouvementsEnBase(), 'Journal intact.');
    }

    /* ------------------------------------------------------------------
     | Intégration et limites
     * ------------------------------------------------------------------ */

    /** Mise au rebut, paramétrage et régularisation par les écrans, protections actives. */
    public function test_integration_chemins_ecran_inchanges(): void
    {
        $a = $this->article('Ramette', 10, 2500);
        $this->actingAs($this->gestionnaire)->from('/x')->put(route('articles.rebut', $a->id), ['quantite' => 4, 'motif' => 'Casse', 'date_rebut' => now()->toDateString()])
            ->assertSessionHasNoErrors();
        $this->assertSame(6, (int) $this->ligneArticle($a)['stock_disponible']);
        $this->assertSame(1, MouvementStock::where('type', 'REBUT')->count());

        // Paramétrage refusé après un mouvement : même message qu'avant H2d.
        $this->actingAs($this->gestionnaire)->from(route('articles.index'))->put(route('articles.update', $a->id), [
            'prix_unitaire' => 2500, 'stock_initial' => 20, 'stock_securite' => 1,
        ])->assertSessionHasErrors(['stock_initial' => \App\Http\Controllers\ArticleController::MESSAGE_STOCK_INITIAL_MOUVEMENTS]);
        $this->assertSame([10, 6], [(int) $this->ligneArticle($a)['stock_initial'], (int) $this->ligneArticle($a)['stock_disponible']]);
    }

    /**
     * Limite résiduelle DOCUMENTÉE (H2e) : le constructeur de requêtes de base
     * (DB::table, toBase(), getQuery()) et le SQL brut ne passent pas par les
     * gardes Eloquent. Ce test échouera le jour où H2e les couvrira : il devra
     * alors être inversé.
     */
    public function test_limite_residuelle_le_constructeur_de_base_n_est_pas_couvert_par_h2d(): void
    {
        $a = $this->article('Ramette', 10);

        Article::whereKey($a->id)->toBase()->update(['stock_disponible' => 11]);
        $this->assertSame(11, (int) $this->ligneArticle($a)['stock_disponible']);
        DB::table('articles')->where('id', $a->id)->update(['stock_disponible' => 12]);
        $this->assertSame(12, (int) $this->ligneArticle($a)['stock_disponible']);
    }
}
