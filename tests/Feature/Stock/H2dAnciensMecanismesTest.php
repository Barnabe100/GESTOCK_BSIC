<?php

namespace Tests\Feature\Stock;

use App\Models\Article;
use App\Models\CorrectionCoutStockInitial;
use App\Models\RegularisationStockInitial as JournalRegularisation;
use App\Stock\CoutStockInitial;
use App\Stock\Protection\AutorisationEcriture;
use App\Stock\Protection\EcritureStockInterdite;
use App\Stock\Registre\OrigineOperation;
use App\Stock\RegistreStock;
use App\Stock\RegularisationStockInitial;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Foundation\Testing\DatabaseMigrations;
use Illuminate\Support\Facades\DB;
use RuntimeException;
use Tests\Feature\Inventaire\OutilsInventaire;
use Tests\Support\EtatStockHistorique;
use Tests\TestCase;

/**
 * H2d, points D-4 et D-5 : suppression des anciens drapeaux
 * `RegularisationStockInitial::enCours` (D-4) et
 * `CoutStockInitial::correctionEnCours` (D-5, unifié avec l'autorisation à
 * usage unique de nature « correction »).
 *
 * Transactions RÉELLES (DatabaseMigrations) : les reprises après
 * interblocage (3 tentatives) et les annulations sont celles de la
 * production, sans transaction englobante de test.
 */
class H2dAnciensMecanismesTest extends TestCase
{
    use DatabaseMigrations;
    use OutilsInventaire;

    private const INTERBLOCAGE = 'Deadlock found when trying to get lock; try restarting transaction';

    private const MOTIF = 'Inventaire de reprise du 01/01/2026';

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

    /** @return array{0: int, 1: int} stock initial et stock disponible relus en base */
    private function stock(Article $a): array
    {
        $l = DB::table('articles')->where('id', $a->id)->first();

        return [(int) $l->stock_initial, (int) $l->stock_disponible];
    }

    /** @return array{0: ?string, 1: ?string} coût et date de gel relus en base */
    private function cout(Article $a): array
    {
        $l = DB::table('articles')->where('id', $a->id)->first();

        return [$l->cout_stock_initial === null ? null : (string) $l->cout_stock_initial, $l->cout_stock_initial_fige_le];
    }

    private function articleNegatif(string $libelle): Article
    {
        return EtatStockHistorique::poser($this->article($libelle, 0, 900), ['stock_initial' => -5, 'stock_disponible' => 4]);
    }

    /** Aucune autorisation d'écriture n'est restée ouverte, chez aucun propriétaire. */
    private function aucuneAutorisationOuverte(Article $a): void
    {
        $connexion = DB::connection()->getName();
        foreach ([RegistreStock::class, CoutStockInitial::class] as $proprietaire) {
            foreach ([[AutorisationEcriture::MISE_A_JOUR, 'articles', []], [AutorisationEcriture::INSERTION, 'mouvement_stocks', []]] as [$operation, $table, $colonnes]) {
                $this->assertFalse($proprietaire::autorisationOuverte($connexion, $table, $operation, (int) $a->id, $colonnes), "$proprietaire : $table");
            }
        }
        $this->assertFalse(CoutStockInitial::correctionAutorisee($a->fresh()->forceFill(['cout_stock_initial' => 1])));
    }

    private function rebuter(Article $a, int $q): void
    {
        DB::transaction(function () use ($a, $q) {
            $registre = new RegistreStock();
            $registre->verrouiller([$a->id]);
            $registre->rebuter($a->id, $q, OrigineOperation::miseAuRebut('Casse', now()->toDateString(), $this->gestionnaire->id));
        });
    }

    /* ------------------------------------------------------------------
     | D-4 : RegularisationStockInitial::enCours supprimé
     * ------------------------------------------------------------------ */

    public function test_d4_le_drapeau_n_existe_plus(): void
    {
        $this->assertFalse(method_exists(RegularisationStockInitial::class, 'enCours'));
        $this->assertFalse(property_exists(RegularisationStockInitial::class, 'enCours'));
    }

    public function test_d4_regularisation_normale(): void
    {
        $a = $this->articleNegatif('Agrafeuse');

        $this->actingAs($this->superAdmin)->from(route('articles.show', $a->id))
            ->post(route('articles.stock_initial.regulariser', $a->id), ['stock_initial' => 3, 'motif' => self::MOTIF])
            ->assertRedirect(route('articles.show', $a->id))->assertSessionHas('success')->assertSessionHasNoErrors();

        $this->assertSame([3, 4], $this->stock($a), 'Stock initial régularisé, stock disponible inchangé (P-D5).');
        $j = JournalRegularisation::sole();
        $this->assertSame([-5, 3, self::MOTIF, 'ecran', $this->superAdmin->id], [$j->ancien_stock_initial, $j->nouveau_stock_initial, $j->motif, $j->origine, $j->effectue_par]);
        $this->aucuneAutorisationOuverte($a);
    }

    public function test_d4_regularisation_non_autorisee_et_ecriture_directe_refusees(): void
    {
        $a = $this->articleNegatif('Agrafeuse');

        // Sans la permission de correction exceptionnelle : refus, rien n'est écrit.
        $this->actingAs($this->gestionnaire)->from(route('articles.show', $a->id))
            ->post(route('articles.stock_initial.regulariser', $a->id), ['stock_initial' => 3, 'motif' => self::MOTIF])->assertForbidden();
        $this->assertThrows(fn () => RegularisationStockInitial::regulariser($a, 3, self::MOTIF, $this->gestionnaire), AuthorizationException::class);

        // Écritures directes : message d'origine (stock initial négatif existant) puis garde H2d.
        $this->assertThrows(fn () => $a->fresh()->update(['stock_initial' => 3]), \Illuminate\Validation\ValidationException::class);
        $this->assertThrows(fn () => $a->fresh()->forceFill(['stock_initial' => 3])->saveQuietly(), EcritureStockInterdite::class);
        $this->assertThrows(fn () => Article::whereKey($a->id)->update(['stock_initial' => 3]), EcritureStockInterdite::class);

        $this->assertSame([-5, 4], $this->stock($a));
        $this->assertSame(0, JournalRegularisation::count());
    }

    public function test_d4_nouvelle_regularisation_apres_une_premiere_reussie_refusee(): void
    {
        $a = $this->articleNegatif('Agrafeuse');
        $this->actingAs($this->superAdmin)->from('/x')
            ->post(route('articles.stock_initial.regulariser', $a->id), ['stock_initial' => 3, 'motif' => self::MOTIF])->assertSessionHas('success');

        $this->actingAs($this->superAdmin)->from('/x')
            ->post(route('articles.stock_initial.regulariser', $a->id), ['stock_initial' => 7, 'motif' => self::MOTIF])
            ->assertRedirect('/x')->assertSessionHasErrors(['stock_initial' => 'Le stock initial de cet article n’est pas négatif : aucune régularisation à faire.']);

        $this->assertSame([3, 4], $this->stock($a));
        $this->assertSame(1, JournalRegularisation::count());
        $this->aucuneAutorisationOuverte($a);
    }

    public function test_d4_echec_pendant_l_ecriture_autorisation_refermee_et_rien_n_est_ecrit(): void
    {
        $a = $this->articleNegatif('Agrafeuse');

        // Panne APRÈS l'exécution de la requête autorisée du registre, encore dans sa fenêtre d'autorisation.
        $panne = (object) ['active' => true];
        DB::listen(function ($requete) use ($panne) {
            if ($panne->active && str_starts_with(strtolower($requete->sql), 'update `articles` set `stock_initial`')) {
                $panne->active = false;
                throw new RuntimeException('Panne pendant l’écriture du stock initial');
            }
        });
        $this->assertThrows(fn () => RegularisationStockInitial::regulariser($a, 3, self::MOTIF, $this->superAdmin), RuntimeException::class, 'Panne');
        $this->assertSame([-5, 4], $this->stock($a), 'Transaction annulée.');
        $this->assertSame(0, JournalRegularisation::count());
        $this->aucuneAutorisationOuverte($a);

        // Panne au journal (après l'écriture du registre) : même résultat.
        JournalRegularisation::creating(function () use ($panne) {
            if ($panne->journal ?? true) {
                $panne->journal = false;
                throw new RuntimeException('Panne au journal');
            }
        });
        $this->assertThrows(fn () => RegularisationStockInitial::regulariser($a, 3, self::MOTIF, $this->superAdmin), RuntimeException::class, 'Panne au journal');
        $this->assertSame([-5, 4], $this->stock($a));
        $this->assertSame(0, JournalRegularisation::count());
        $this->aucuneAutorisationOuverte($a);

        // Aucune autorisation périmée : écriture directe refusée, régularisation suivante normale.
        $this->assertThrows(fn () => Article::whereKey($a->id)->update(['stock_initial' => 3]), EcritureStockInterdite::class);
        RegularisationStockInitial::regulariser($a, 3, self::MOTIF, $this->superAdmin);
        $this->assertSame([3, 4], $this->stock($a));
        $this->assertSame(1, JournalRegularisation::count());
    }

    public function test_d4_trois_tentatives_apres_interblocage_transitoire_puis_persistant(): void
    {
        $a = $this->articleNegatif('Agrafeuse');
        $b = $this->articleNegatif('Perforatrice');
        $compteur = (object) ['n' => 0, 'limite' => 2];
        JournalRegularisation::creating(function () use ($compteur) {
            if (++$compteur->n <= $compteur->limite) {
                throw new RuntimeException(self::INTERBLOCAGE);
            }
        });

        // Deux interblocages puis succès à la 3e tentative.
        RegularisationStockInitial::regulariser($a, 3, self::MOTIF, $this->superAdmin);
        $this->assertSame([3, [3, 4], 1], [$compteur->n, $this->stock($a), JournalRegularisation::count()]);
        $this->aucuneAutorisationOuverte($a);

        // Interblocage persistant : 3 tentatives, puis échec sans écriture.
        [$compteur->n, $compteur->limite] = [0, 99];
        $this->assertThrows(fn () => RegularisationStockInitial::regulariser($b, 2, self::MOTIF, $this->superAdmin), RuntimeException::class, 'Deadlock');
        $this->assertSame([3, [-5, 4], 1], [$compteur->n, $this->stock($b), JournalRegularisation::count()]);
        $this->aucuneAutorisationOuverte($b);
    }

    /* ------------------------------------------------------------------
     | D-5 : CoutStockInitial::correctionEnCours unifié
     * ------------------------------------------------------------------ */

    public function test_d5_le_drapeau_n_existe_plus_et_la_nature_est_exigee(): void
    {
        $this->assertFalse(method_exists(CoutStockInitial::class, 'correctionEnCours'));
        $this->assertFalse(property_exists(CoutStockInitial::class, 'correctionEnCours'));

        // Une autorisation de GEL ne vaut jamais correction (et réciproquement).
        $gel = new AutorisationEcriture('mysql', 'articles', AutorisationEcriture::MISE_A_JOUR, 5, ['cout_stock_initial', 'cout_stock_initial_fige_le'], CoutStockInitial::AUTORISATION_GEL);
        $this->assertFalse($gel->permet('mysql', 'articles', AutorisationEcriture::MISE_A_JOUR, 5, ['cout_stock_initial'], CoutStockInitial::AUTORISATION_CORRECTION));
        $this->assertTrue($gel->permet('mysql', 'articles', AutorisationEcriture::MISE_A_JOUR, 5, ['cout_stock_initial'], CoutStockInitial::AUTORISATION_GEL));
        $this->assertTrue($gel->permet('mysql', 'articles', AutorisationEcriture::MISE_A_JOUR, 5, ['cout_stock_initial']), 'garde du constructeur : toute nature du propriétaire');
        $correction = new AutorisationEcriture('mysql', 'articles', AutorisationEcriture::MISE_A_JOUR, 5, ['cout_stock_initial', 'cout_stock_initial_fige_le'], CoutStockInitial::AUTORISATION_CORRECTION);
        $this->assertFalse($correction->permet('mysql', 'articles', AutorisationEcriture::MISE_A_JOUR, 6, ['cout_stock_initial'], CoutStockInitial::AUTORISATION_CORRECTION), 'autre article');
        $this->assertFalse($correction->permet('mysql', 'articles', AutorisationEcriture::MISE_A_JOUR, 5, ['stock_initial'], CoutStockInitial::AUTORISATION_CORRECTION), 'autre colonne');
    }

    public function test_d5_gel_au_premier_mouvement_puis_modifications_directes_refusees(): void
    {
        $a = $this->article('Toner', 10, 2500);
        $this->assertSame([null, null], $this->cout($a));

        // Avant le gel : aucune écriture directe du coût (garde H2d).
        $this->assertThrows(function () use ($a) { $f = $a->fresh(); $f->cout_stock_initial = 1; $f->save(); }, EcritureStockInterdite::class);
        $this->assertThrows(fn () => $a->fresh()->forceFill(['cout_stock_initial' => 1, 'cout_stock_initial_fige_le' => now()])->save(), EcritureStockInterdite::class);
        $this->assertSame([null, null], $this->cout($a));

        // Gel légitime au premier mouvement (crochet du modèle, autorisation de nature « gel »).
        $this->rebuter($a, 1);
        [$cout, $figeLe] = $this->cout($a);
        $this->assertSame('2500.00', $cout);
        $this->assertNotNull($figeLe);
        $this->rebuter($a, 1);
        $this->assertSame([$cout, $figeLe], $this->cout($a), 'Gelé une seule fois.');

        // Après le gel : message R-03 d'origine (modèle), garde H2d (masse, sans événements).
        $this->assertThrows(function () use ($a) { $f = $a->fresh(); $f->cout_stock_initial = 1; $f->save(); }, \LogicException::class, 'Le coût du stock initial est figé : seule une correction exceptionnelle peut le modifier.');
        $this->assertThrows(fn () => $a->fresh()->forceFill(['cout_stock_initial' => 1])->save(), \LogicException::class, 'Le coût du stock initial est figé');
        $this->assertThrows(fn () => $a->fresh()->forceFill(['cout_stock_initial' => 1])->saveQuietly(), EcritureStockInterdite::class);
        $this->assertThrows(fn () => Article::query()->update(['cout_stock_initial' => 1]), EcritureStockInterdite::class);
        $this->assertThrows(fn () => Article::whereKey($a->id)->update(['cout_stock_initial_fige_le' => null]), EcritureStockInterdite::class);
        $this->assertSame([$cout, $figeLe], $this->cout($a));
        $this->aucuneAutorisationOuverte($a);
    }

    public function test_d5_correction_legitime_apres_gel_et_tentative_non_autorisee(): void
    {
        $a = $this->article('Toner', 10, 2500);
        $this->rebuter($a, 1);
        [, $figeLe] = $this->cout($a);

        // Sans permission : refus, rien n'est écrit.
        $this->assertThrows(fn () => CoutStockInitial::corriger($a->fresh(), 2000, 'Facture fournisseur n° 12', $this->gestionnaire), AuthorizationException::class);
        $this->assertSame(['2500.00', $figeLe], $this->cout($a));
        $this->assertSame(0, CorrectionCoutStockInitial::count());

        // Correction exceptionnelle légitime : coût modifié, date de gel conservée, journal.
        $correction = CoutStockInitial::corriger($a->fresh(), 2000, 'Facture fournisseur n° 12', $this->superAdmin);
        $this->assertSame(['2000.00', $figeLe], $this->cout($a));
        $this->assertSame([2500.0, 2000.0], [(float) $correction->fresh()->ancien_cout, (float) $correction->fresh()->nouveau_cout]);
        $this->assertSame(1, CorrectionCoutStockInitial::count());

        // Autorisation refermée après le succès : une écriture ordinaire suivante est refusée.
        $this->aucuneAutorisationOuverte($a);
        $this->assertThrows(fn () => $a->fresh()->forceFill(['cout_stock_initial' => 1])->save(), \LogicException::class, 'Le coût du stock initial est figé');
        $this->assertSame(['2000.00', $figeLe], $this->cout($a));
    }

    public function test_d5_autorisation_refermee_apres_une_exception_pendant_la_correction(): void
    {
        $a = $this->article('Toner', 10, 2500);
        $this->rebuter($a, 1);
        $avant = $this->cout($a);

        // Panne PENDANT l'enregistrement autorisé (après les gardes du modèle).
        $panne = (object) ['active' => true];
        Article::saving(function () use ($panne) {
            if ($panne->active) {
                $panne->active = false;
                throw new RuntimeException('Panne pendant la correction');
            }
        });
        $this->assertThrows(fn () => CoutStockInitial::corriger($a->fresh(), 2000, 'Facture fournisseur n° 12', $this->superAdmin), RuntimeException::class, 'Panne pendant la correction');

        $this->assertSame($avant, $this->cout($a), 'Coût inchangé.');
        $this->assertSame(0, CorrectionCoutStockInitial::count(), 'Journal annulé avec la transaction.');
        $this->aucuneAutorisationOuverte($a);
        $this->assertThrows(fn () => $a->fresh()->forceFill(['cout_stock_initial' => 1])->save(), \LogicException::class, 'Le coût du stock initial est figé');

        // Aucune autorisation périmée (« déjà ouverte ») : la correction suivante aboutit.
        CoutStockInitial::corriger($a->fresh(), 2000, 'Facture fournisseur n° 12', $this->superAdmin);
        $this->assertSame('2000.00', $this->cout($a)[0]);
        $this->assertSame(1, CorrectionCoutStockInitial::count());
    }
}
