<?php

namespace Tests\Feature\Stock;

use App\Models\Article;
use App\Models\ArticleCommande;
use App\Models\ArticleDemande;
use App\Models\Commande;
use App\Models\Demande;
use App\Models\Fournisseur;
use App\Models\Inventaire;
use App\Models\MouvementStock;
use App\Models\User;
use App\Stock\CoutStockInitial;
use App\Stock\OrigineMouvement;
use App\Stock\Registre\ConflitDeStock;
use App\Stock\Registre\OrigineOperation;
use App\Stock\Registre\RefusStockInitial;
use App\Stock\Registre\StockInsuffisant;
use App\Stock\Registre\UsageRegistreInvalide;
use App\Stock\RegistreStock;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use RuntimeException;
use Tests\Feature\Inventaire\OutilsInventaire;
use Tests\TestCase;
use Tests\Support\EtatStockHistorique;

/**
 * H2c-1 : registre central des écritures de stock, testé seul (aucun chemin
 * applicatif ne l'utilise encore). Effets vérifiés en base.
 *
 * RefreshDatabase : chaque test s'exécute dans une transaction de test ; les
 * opérations du registre sont faites dans une transaction (imbriquée) ouverte
 * par le test, comme le fera l'appelant. Les cas hors transaction, les verrous
 * périmés et la concurrence réelle sont dans RegistreStockTransactionsTest.
 */
class RegistreStockTest extends TestCase
{
    use OutilsInventaire;
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->preparerInventaire();
    }

    private function registre(Article $a): int
    {
        return app(\App\Inventaires\LectureStock::class)->registres([$a->id])[$a->id];
    }

    /** Exécute $operation dans une transaction de l'appelant ; renvoie son résultat. */
    private function dansUneTransaction(callable $operation): mixed
    {
        return DB::transaction(fn () => $operation(new RegistreStock()));
    }

    private function commande(Article $a, float $prix = 130): Commande
    {
        $c = Commande::forceCreate(['numero_bon_commande' => 'BC-REG-'.$a->id, 'date' => '2026-12-01', 'montant' => 1000,
            'fournisseur_id' => Fournisseur::factory()->create()->id, 'statut' => 'Prête pour validation', 'validation' => 1, 'livraison' => 0, 'archiver' => 0]);
        ArticleCommande::create(['commande_id' => $c->id, 'article_id' => $a->id, 'quantite' => 10, 'prix_unitaire' => $prix, 'quantite_livree' => 0, 'quantite_restante' => 10]);

        return $c;
    }

    private function demande(Article $a, int $q = 3): Demande
    {
        $d = Demande::factory()->create(['user_id' => User::factory()->create()->id, 'statut' => 'En attente livraison',
            'validation_superieur' => 1, 'validation_gestionnaire' => 1, 'validation_finale' => 1, 'livraison' => 0]);
        ArticleDemande::factory()->create(['demande_id' => $d->id, 'article_id' => $a->id, 'quantite' => $q, 'quantite_accordee' => $q]);

        return $d;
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

    /* ------------------------------------------------------------------
     | Verrouillage
     * ------------------------------------------------------------------ */

    public function test_ecriture_refusee_sans_verrou_et_acceptee_avec_verrou(): void
    {
        $a = $this->article('Ramette', 10);
        $d = $this->demande($a);

        $this->attendreRefus(UsageRegistreInvalide::class, fn () => $this->dansUneTransaction(
            fn (RegistreStock $r) => $r->sortir($a->id, 3, OrigineOperation::demande($d, $this->gestionnaire->id))));
        $this->assertSame([10, 0], [(int) $a->fresh()->stock_disponible, MouvementStock::count()], 'Aucune écriture sans verrou.');

        $this->dansUneTransaction(function (RegistreStock $r) use ($a, $d) {
            $r->verrouiller([$a->id]);
            $r->sortir($a->id, 3, OrigineOperation::demande($d, $this->gestionnaire->id));
        });
        $this->assertSame([7, 1], [(int) $a->fresh()->stock_disponible, MouvementStock::count()]);
    }

    public function test_ordre_croissant_impose_et_reverrouillage_permis(): void
    {
        [$a, $b, $c] = [$this->article('A', 5), $this->article('B', 5), $this->article('C', 5)];

        $this->dansUneTransaction(function (RegistreStock $r) use ($a, $b, $c) {
            // Ordre fourni décroissant : verrouillé et rendu par identifiant croissant.
            $this->assertSame([$a->id, $b->id], $r->verrouiller([$b->id, $a->id, $b->id])->keys()->all());
            // Reverrouillage d'un article déjà verrouillé, puis d'un identifiant supérieur : permis.
            $this->assertSame([$a->id, $c->id], $r->verrouiller([$a->id, $c->id])->keys()->all());
            $this->assertTrue($r->estVerrouille($a->id) && $r->estVerrouille($b->id) && $r->estVerrouille($c->id));
        });

        // Identifiant inférieur à un article déjà verrouillé : refusé (risque de cycle).
        $this->attendreRefus(UsageRegistreInvalide::class, fn () => $this->dansUneTransaction(function (RegistreStock $r) use ($a, $b) {
            $r->verrouiller([$b->id]);
            $r->verrouiller([$a->id]);
        }));
    }

    public function test_article_absent_jamais_verrouille_donc_jamais_ecrit(): void
    {
        $a = $this->article('Présent', 5);
        $this->dansUneTransaction(function (RegistreStock $r) use ($a) {
            $this->assertSame([$a->id], $r->verrouiller([$a->id, 999999])->keys()->all());
            $this->assertFalse($r->estVerrouille(999999));
            $this->attendreRefus(UsageRegistreInvalide::class, fn () => $r->etat(999999));
        });
    }

    /* ------------------------------------------------------------------
     | Mouvements, champs et coût
     * ------------------------------------------------------------------ */

    public function test_entree_mouvement_identique_a_la_reception_actuelle_et_gel_du_cout(): void
    {
        $a = $this->article('Toner', 10, 100);       // stock initial 10, coût non figé
        $c = $this->commande($a, 130);
        $this->assertSame(CoutStockInitial::PROVISOIRE, CoutStockInitial::statut($a));

        $m = $this->dansUneTransaction(function (RegistreStock $r) use ($a, $c) {
            $r->verrouiller([$a->id]);

            // H3 : réception datée du jour (l'article vient d'être créé : une date antérieure serait refusée).
            return $r->entrer($a->id, 4, OrigineOperation::commande($c, 130.0, now()->toDateString(), $this->gestionnaire->id));
        });

        $m->refresh();
        $this->assertSame(['ENTREE', 4, 130.0, 'Réception commande N° '.$c->numero_bon_commande, OrigineMouvement::COMMANDE, (int) $c->id, $c->numero_bon_commande, $this->gestionnaire->id, now()->toDateString(), null, null],
            [$m->type, (int) $m->quantite, (float) $m->prix_unitaire, $m->motif, $m->source_type, (int) $m->source_id, $m->reference_source, (int) $m->user_id,
                substr((string) $m->date_mouvement, 0, 10), $m->sens, $m->inventaire_ligne_id]);
        $a->refresh();
        $this->assertSame([10, 14, 14], [(int) $a->stock_initial, (int) $a->stock_disponible, $this->registre($a)]);
        // Gel du coût au premier mouvement, par le modèle MouvementStock (inchangé).
        $this->assertSame(CoutStockInitial::FIGE, CoutStockInitial::statut($a));
        $this->assertEquals(100, $a->cout_stock_initial);
    }

    public function test_sortie_et_rebut_champs_historiques_et_meme_variation_sur_un_article_en_ecart(): void
    {
        $a = $this->article('Classeur', 10);
        EtatStockHistorique::deplacerDisponible($a->id, 3);     // écart historique +3 (registre 10, projection 13)
        $d = $this->demande($a, 4);

        [$sortie, $rebut] = $this->dansUneTransaction(function (RegistreStock $r) use ($a, $d) {
            $r->verrouiller([$a->id]);
            $avant = $r->etat($a->id);
            $this->assertSame([10, 13, 3], [$avant->registre, $avant->projection, $avant->ecart()]);
            $s = $r->sortir($a->id, 4, OrigineOperation::demande($d, $this->gestionnaire->id));
            $b = $r->rebuter($a->id, 2, OrigineOperation::miseAuRebut('Casse', $this->gestionnaire->id));
            $apres = $r->etat($a->id);
            $this->assertSame([4, 7, 3], [$apres->registre, $apres->projection, $apres->ecart()], 'Δ = −6 des deux côtés ; écart conservé.');

            return [$s, $b];
        });

        $sortie->refresh();
        $this->assertSame(['SORTIE', 4, OrigineMouvement::motifLivraisonDemande($d), OrigineMouvement::DEMANDE, (int) $d->id, $d->numero, null],
            [$sortie->type, (int) $sortie->quantite, $sortie->motif, $sortie->source_type, (int) $sortie->source_id, $sortie->reference_source, $sortie->prix_unitaire]);
        $rebut->refresh();
        // H3 : date du jour imposée par OrigineOperation::miseAuRebut.
        $this->assertSame(['REBUT', 2, 'Casse', OrigineMouvement::MISE_AU_REBUT, null, null, now()->toDateString()],
            [$rebut->type, (int) $rebut->quantite, $rebut->motif, $rebut->source_type, $rebut->source_id, $rebut->reference_source, substr((string) $rebut->date_mouvement, 0, 10)]);
    }

    public function test_ajustement_d_inventaire_signe_meme_variation_et_unicite_de_la_ligne(): void
    {
        $a = $this->article('Agrafes', 10);
        $b = $this->article('Bloc-notes', 10);
        $i = $this->inventaireSoumis([[$a, 12], [$b, 9]]);
        [$la, $lb] = [$this->ligne($i, $a), $this->ligne($i, $b)];
        $origine = OrigineOperation::inventaire($i, $this->validateur->id);

        $this->dansUneTransaction(function (RegistreStock $r) use ($a, $b, $la, $lb, $origine) {
            $r->verrouiller([$a->id, $b->id]);
            $this->assertNull($r->ajusterParInventaire($la, 0, 10, $origine), 'Écart nul : aucune écriture.');
            $r->ajusterParInventaire($la, 2, 10, $origine);
            $r->ajusterParInventaire($lb, -1, 10, $origine);
        });

        $plus = MouvementStock::where('article_id', $a->id)->sole();
        $moins = MouvementStock::where('article_id', $b->id)->sole();
        $this->assertSame(['AJUSTEMENT', '+', 2, 'Ajustement d’inventaire '.$i->reference.' (surplus)', OrigineMouvement::INVENTAIRE, (int) $i->id, $i->reference, (int) $la->id, $this->validateur->id],
            [$plus->type, $plus->sens, (int) $plus->quantite, $plus->motif, $plus->source_type, (int) $plus->source_id, $plus->reference_source, (int) $plus->inventaire_ligne_id, (int) $plus->user_id]);
        $this->assertSame(['-', 1, 'Ajustement d’inventaire '.$i->reference.' (manque)'], [$moins->sens, (int) $moins->quantite, $moins->motif]);
        $this->assertSame([12, 12, 9, 9], [(int) $a->fresh()->stock_disponible, $this->registre($a), (int) $b->fresh()->stock_disponible, $this->registre($b)]);

        // Second ajustement pour la même ligne : refusé par l'unicité en base (inventaire_ligne_id).
        $this->attendreRefus(\Illuminate\Database\QueryException::class, fn () => $this->dansUneTransaction(function (RegistreStock $r) use ($a, $la, $origine) {
            $r->verrouiller([$a->id]);
            $r->ajusterParInventaire($la, 1, 12, $origine);
        }));
        $this->assertSame([12, 1], [(int) $a->fresh()->stock_disponible, MouvementStock::where('article_id', $a->id)->count()]);
    }

    public function test_origine_et_quantite_incoherentes_refusees(): void
    {
        $a = $this->article('Stylo', 10);
        $d = $this->demande($a);
        $c = $this->commande($a);

        $this->dansUneTransaction(function (RegistreStock $r) use ($a, $d, $c) {
            $r->verrouiller([$a->id]);
            $this->attendreRefus(UsageRegistreInvalide::class, fn () => $r->sortir($a->id, 0, OrigineOperation::demande($d, null)));
            $this->attendreRefus(UsageRegistreInvalide::class, fn () => $r->sortir($a->id, -2, OrigineOperation::demande($d, null)));
            $this->attendreRefus(UsageRegistreInvalide::class, fn () => $r->entrer($a->id, 2, OrigineOperation::demande($d, null)));
            $this->attendreRefus(UsageRegistreInvalide::class, fn () => $r->sortir($a->id, 2, OrigineOperation::commande($c, 10.0, '2026-12-01', null)));
            $this->attendreRefus(UsageRegistreInvalide::class, fn () => $r->rebuter($a->id, 2, OrigineOperation::demande($d, null)));
        });
        $this->assertSame([10, 0], [(int) $a->fresh()->stock_disponible, MouvementStock::count()]);
    }

    /* ------------------------------------------------------------------
     | Disponibilité et refus métier (sans écriture)
     * ------------------------------------------------------------------ */

    public function test_controle_de_tous_les_besoins_avant_ecriture_et_stock_insuffisant(): void
    {
        [$a, $b] = [$this->article('A', 5), $this->article('B', 2)];
        $d = $this->demande($a);

        $e = $this->attendreRefus(StockInsuffisant::class, fn () => $this->dansUneTransaction(function (RegistreStock $r) use ($a, $b) {
            $r->verrouiller([$a->id, $b->id]);
            $r->controlerDisponibilite([$a->id => 5, $b->id => 3]);
        }));
        $this->assertSame([$b->id, 'B', 2, 3], [$e->articleId, $e->libelle, $e->disponible, $e->demande]);

        // Décrément conditionnel : jamais de stock négatif, aucun mouvement.
        $e = $this->attendreRefus(StockInsuffisant::class, fn () => $this->dansUneTransaction(function (RegistreStock $r) use ($a, $d) {
            $r->verrouiller([$a->id]);
            $r->sortir($a->id, 6, OrigineOperation::demande($d, null));
        }));
        $this->assertSame([5, 6], [$e->disponible, $e->demande]);
        $this->assertSame([5, 2, 0], [(int) $a->fresh()->stock_disponible, (int) $b->fresh()->stock_disponible, MouvementStock::count()]);
    }

    public function test_comparaison_ecriture_refuse_une_projection_inattendue_et_tout_est_annule(): void
    {
        $a = $this->article('Agrafes', 10);
        $i = $this->inventaireSoumis([[$a, 8]]);
        $l = $this->ligne($i, $a);
        DB::table('articles')->where('id', $a->id)->update(['stock_disponible' => 50]);   // écriture hors mouvement

        $e = $this->attendreRefus(ConflitDeStock::class, fn () => $this->dansUneTransaction(function (RegistreStock $r) use ($a, $i, $l) {
            $r->verrouiller([$a->id]);
            $r->ajusterParInventaire($l, -2, 10, OrigineOperation::inventaire($i, $this->validateur->id));
        }));
        $this->assertSame([10, 50], [$e->attendu, $e->constate]);
        $this->assertSame([50, 0], [(int) $a->fresh()->stock_disponible, MouvementStock::count()], 'Mouvement annulé avec la transaction de l’appelant.');
    }

    public function test_realignement_sur_le_registre_relu_sous_verrou(): void
    {
        $a = $this->article('Toner', 10);
        $i = $this->inventaireSoumis([[$a, 10]]);
        $l = $this->ligne($i, $a);
        DB::table('articles')->where('id', $a->id)->update(['stock_disponible' => 14]);   // écart historique +4

        $nouveau = $this->dansUneTransaction(function (RegistreStock $r) use ($a, $l) {
            $r->verrouiller([$a->id]);
            $this->attendreRefus(ConflitDeStock::class, fn () => $r->realignerProjectionParInventaire($l, 13));

            return $r->realignerProjectionParInventaire($l, 14);
        });

        $this->assertSame([10, 10, 10, 0], [$nouveau, (int) $a->fresh()->stock_disponible, $this->registre($a), MouvementStock::count()], 'Réalignement sans mouvement.');
    }

    /* ------------------------------------------------------------------
     | Stock initial et création
     * ------------------------------------------------------------------ */

    public function test_stock_initial_regles_h2b(): void
    {
        $neuf = $this->article('Neuf', 0);
        $mouvemente = $this->article('Mouvementé', 10);
        $this->sortie($mouvemente, 1);
        $enEcart = $this->article('Écart', 10);
        DB::table('articles')->where('id', $enEcart->id)->update(['stock_disponible' => 7]);
        $negatif = $this->article('Négatif', 0);
        DB::table('articles')->where('id', $negatif->id)->update(['stock_initial' => -5, 'stock_disponible' => -5]);

        $raison = fn (Article $x, int $v) => $this->attendreRefus(RefusStockInitial::class, fn () => $this->dansUneTransaction(function (RegistreStock $r) use ($x, $v) {
            $r->verrouiller([$x->id]);
            $r->definirStockInitial($x->id, $v);
        }))->raison;

        $this->assertSame(RefusStockInitial::NEGATIF, $raison($neuf, -1));
        $this->assertSame(RefusStockInitial::MOUVEMENTS, $raison($mouvemente, 20));
        $this->assertSame(RefusStockInitial::DIVERGENCE, $raison($enEcart, 7));
        $this->assertSame(RefusStockInitial::NEGATIF_EXISTANT, $raison($negatif, 2));

        $this->dansUneTransaction(function (RegistreStock $r) use ($neuf, $mouvemente) {
            $r->verrouiller([$neuf->id, $mouvemente->id]);
            $r->definirStockInitial($neuf->id, 25);
            $r->definirStockInitial($mouvemente->id, 10);        // valeur identique : aucune écriture
        });
        $this->assertSame([25, 25], [(int) $neuf->fresh()->stock_initial, (int) $neuf->fresh()->stock_disponible]);
        $this->assertSame([[10, 9], [10, 7], [-5, -5]], [
            [(int) $mouvemente->fresh()->stock_initial, (int) $mouvemente->fresh()->stock_disponible],
            [(int) $enEcart->fresh()->stock_initial, (int) $enEcart->fresh()->stock_disponible],
            [(int) $negatif->fresh()->stock_initial, (int) $negatif->fresh()->stock_disponible],
        ], 'Refus sans écriture ; aucun réalignement.');
    }

    public function test_regularisation_d_un_stock_initial_negatif_sans_toucher_au_stock_disponible(): void
    {
        $a = $this->article('Agrafeuse', 0);
        DB::table('articles')->where('id', $a->id)->update(['stock_initial' => -5, 'stock_disponible' => 4]);
        $positif = $this->article('Positif', 3);

        $ancien = $this->dansUneTransaction(function (RegistreStock $r) use ($a, $positif) {
            $r->verrouiller([$a->id, $positif->id]);
            $this->assertSame(RefusStockInitial::NEGATIF, $this->attendreRefus(RefusStockInitial::class, fn () => $r->regulariserStockInitialNegatif($a->id, -1))->raison);
            $this->assertSame(RefusStockInitial::PAS_NEGATIF, $this->attendreRefus(RefusStockInitial::class, fn () => $r->regulariserStockInitialNegatif($positif->id, 1))->raison);

            return $r->regulariserStockInitialNegatif($a->id, 3);
        });

        $this->assertSame([-5, 3, 4, 0], [$ancien, (int) $a->fresh()->stock_initial, (int) $a->fresh()->stock_disponible, MouvementStock::count()]);
        $this->assertSame(3, (int) $positif->fresh()->stock_initial);
    }

    public function test_creation_d_article_a_zero_jamais_une_valeur_fournie(): void
    {
        $modele = Article::factory()->make()->only(['code', 'libelle', 'prix_unitaire', 'stock_securite', 'archiver', 'categorie_id', 'type_article_id']);

        $article = $this->dansUneTransaction(function (RegistreStock $r) use ($modele) {
            $article = $r->creerArticle($modele);
            $this->assertTrue($r->estVerrouille($article->id), 'Ligne insérée : verrouillée par la transaction.');

            return $article;
        });
        $this->assertSame([0, 0, 0], [(int) $article->fresh()->stock_initial, (int) $article->fresh()->stock_disponible, MouvementStock::count()]);

        $avant = Article::count();
        $this->attendreRefus(UsageRegistreInvalide::class, fn () => $this->dansUneTransaction(
            fn (RegistreStock $r) => $r->creerArticle(['code' => 'X-1', 'stock_disponible' => 5] + $modele)));
        $this->assertSame($avant, Article::count());
    }

    /* ------------------------------------------------------------------
     | Atomicité et transaction de l'appelant
     * ------------------------------------------------------------------ */

    public function test_panne_a_l_ecriture_du_mouvement_tout_est_annule_par_l_appelant(): void
    {
        [$a, $b] = [$this->article('A', 10), $this->article('B', 10)];
        $d = $this->demande($a);
        $appels = 0;
        MouvementStock::creating(function () use (&$appels) {
            if (++$appels === 2) {
                throw new RuntimeException('Interruption simulée');
            }
        });

        $this->attendreRefus(RuntimeException::class, fn () => $this->dansUneTransaction(function (RegistreStock $r) use ($a, $b, $d) {
            $r->verrouiller([$a->id, $b->id]);
            $r->sortir($a->id, 2, OrigineOperation::demande($d, null));   // écrite
            $r->sortir($b->id, 3, OrigineOperation::demande($d, null));   // panne au mouvement, après le décrément
        }));

        $this->assertSame([10, 10, 0], [(int) $a->fresh()->stock_disponible, (int) $b->fresh()->stock_disponible, MouvementStock::count()], 'Aucune écriture partielle.');
    }

    public function test_le_registre_ne_valide_ni_n_annule_la_transaction_de_l_appelant(): void
    {
        $a = $this->article('Ramette', 10);
        $d = $this->demande($a);
        $niveau = DB::transactionLevel();

        DB::beginTransaction();
        $r = new RegistreStock();
        $r->verrouiller([$a->id]);
        $r->sortir($a->id, 4, OrigineOperation::demande($d, null));
        $this->attendreRefus(StockInsuffisant::class, fn () => $r->sortir($a->id, 50, OrigineOperation::demande($d, null)));
        $this->assertSame($niveau + 1, DB::transactionLevel(), 'Niveau de transaction inchangé : ni validation, ni annulation par le registre.');
        $this->assertSame(6, (int) $a->fresh()->stock_disponible, 'Le refus n’annule rien à la place de l’appelant.');
        DB::rollBack();

        $this->assertSame([10, 0], [(int) $a->fresh()->stock_disponible, MouvementStock::count()], 'L’annulation de l’appelant défait tout.');
    }
}
