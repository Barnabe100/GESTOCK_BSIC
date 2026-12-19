<?php

namespace Tests\Feature\Stock;

use App\Etats\Valorisation;
use App\Models\Article;
use App\Models\ArticleCommande;
use App\Models\ArticleDemande;
use App\Models\Commande;
use App\Models\Demande;
use App\Models\Fournisseur;
use App\Models\Inventaire;
use App\Models\InventaireLigne;
use App\Models\MouvementStock;
use App\Models\ReceptionCommande;
use App\Models\User;
use App\Stock\Registre\OrigineOperation;
use App\Stock\RegistreStock;
use Illuminate\Foundation\Testing\DatabaseMigrations;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Symfony\Component\Process\Process;
use Tests\Feature\Inventaire\OutilsInventaire;
use Tests\Support\RequeteDansUnAutreProcessus;
use Tests\TestCase;

/**
 * H3, risques R1 et R2 de l'audit final : interblocages entre opérations de
 * stock et inventaire (R1), et entre opérations sur des articles différents
 * par les verrous d'intervalle de mouvement_stocks (R2).
 *
 * Tests de concurrence RÉELS : deux processus PHP, deux connexions, deux
 * transactions indépendantes. La première transaction (ce processus) prend
 * d'abord, par les MÊMES requêtes que l'opération d'inventaire, les verrous
 * qu'elle détient au moment où elle attend l'article (inventaire puis lignes),
 * puis exécute l'opération réelle ; la seconde (autre processus, vraie route
 * HTTP) est une opération de stock.
 *
 * Absence de cycle : l'opération de stock ne doit JAMAIS attendre un verrou
 * d'inventaire (elle se termine alors que la transaction d'inventaire est
 * ouverte) ; un cycle d'attente est donc impossible. Le compteur
 * d'interblocages du moteur est en outre relevé quand il est lisible.
 *
 * Absence de contournement : sous le verrou de l'article, le plancher
 * (comptage, dernier mouvement) est relu à jour, y compris quand l'image de
 * lecture de la transaction est antérieure à la validation concurrente.
 */
class H3InterblocagesTest extends TestCase
{
    use DatabaseMigrations;
    use OutilsInventaire;
    use RequeteDansUnAutreProcessus;

    private ?int $interblocagesAvant = null;

    protected function setUp(): void
    {
        parent::setUp();
        $this->preparerInventaire();
        $this->interblocagesAvant = $this->interblocages();
    }

    protected function tearDown(): void
    {
        while (DB::transactionLevel() > 0) {
            DB::rollBack();
        }
        parent::tearDown();
    }

    /* ------------------------------------------------------------------
     | Outils
     * ------------------------------------------------------------------ */

    /** Compteur global d'interblocages du moteur (null s'il n'est pas lisible). */
    private function interblocages(): ?int
    {
        try {
            $r = DB::selectOne("SHOW GLOBAL STATUS LIKE 'Innodb_deadlocks'");     // MariaDB
            if ($r !== null) {
                return (int) $r->Value;
            }
        } catch (\Throwable) {
        }
        try {
            $r = DB::selectOne("SELECT `COUNT` AS n FROM information_schema.INNODB_METRICS WHERE NAME = 'lock_deadlocks'"); // MySQL 8
            if ($r !== null) {
                return (int) $r->n;
            }
        } catch (\Throwable) {
        }

        return null;
    }

    private function aucunInterblocage(): void
    {
        $apres = $this->interblocages();
        if ($this->interblocagesAvant !== null && $apres !== null) {
            $this->assertSame($this->interblocagesAvant, $apres, 'Le moteur a détecté un interblocage.');
        }
    }

    private function articleCree(string $libelle, int $stock, float $prix, int $jours = 30): Article
    {
        $a = $this->article($libelle, $stock, $prix);
        $a->forceFill(['created_at' => now()->subDays($jours), 'updated_at' => now()->subDays($jours)])->saveQuietly();

        return $a->fresh();
    }

    /** @return array{0: Commande, 1: ArticleCommande} */
    private function commande(Article $a, int $quantite, float $prix): array
    {
        $c = Commande::forceCreate(['numero_bon_commande' => 'BC-R-'.Str::random(6), 'date' => now()->subDays(20)->toDateString(), 'montant' => $quantite * $prix,
            'fournisseur_id' => Fournisseur::factory()->create()->id, 'statut' => 'Prête pour validation', 'validation' => 1, 'livraison' => 0, 'archiver' => 0]);
        $l = ArticleCommande::create(['commande_id' => $c->id, 'article_id' => $a->id, 'quantite' => $quantite, 'prix_unitaire' => $prix,
            'quantite_livree' => 0, 'quantite_restante' => $quantite]);

        return [$c, $l];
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

    private function receptionAilleurs(Commande $c, ArticleCommande $l, int $q, string $date): Process
    {
        return $this->requeteDansUnAutreProcessus($this->gestionnaire->id, 'PUT', $this->chemin(route('commandes.livrer', $c)),
            ['date_livraison' => $date, 'quantites' => [$l->id => $q], 'jeton_reception' => (string) Str::uuid()]);
    }

    private function livraisonAilleurs(Demande $d): Process
    {
        return $this->requeteDansUnAutreProcessus($this->gestionnaire->id, 'POST', $this->chemin(route('demandes.livrer', $d)));
    }

    private function rebutAilleurs(Article $a, int $q): Process
    {
        return $this->requeteDansUnAutreProcessus($this->gestionnaire->id, 'PUT', $this->chemin(route('articles.rebut', $a->id)),
            ['quantite' => $q, 'motif' => 'Casse']);
    }

    /**
     * L'opération de l'autre processus se termine SANS attendre la transaction
     * ouverte ici (aucune dépendance de verrou envers elle : aucun cycle possible).
     */
    private function termineeSansAttendre(Process $p, string $contexte): array
    {
        $limite = microtime(true) + 8;
        while ($p->isRunning() && microtime(true) < $limite) {
            usleep(50_000);
        }
        $this->assertFalse($p->isRunning(), "{$contexte} : l’opération attend un verrou détenu par l’autre transaction (dépendance qui fermerait un cycle d’interblocage).");

        return $this->resultatProcessus($p);
    }

    /** L'opération de l'autre processus attend le verrou de l'article (sérialisation attendue). */
    private function enAttente(Process $p, string $contexte): void
    {
        usleep(800_000);
        $this->assertTrue($p->isRunning(), "{$contexte} : l’opération doit attendre le verrou de l’article.");
    }

    /** Verrous que la validation d'un inventaire détient avant de verrouiller les articles (mêmes requêtes que valider()). */
    private function verrousDeLaValidation(Inventaire $i): void
    {
        Inventaire::whereKey($i->id)->lockForUpdate()->firstOrFail();
        InventaireLigne::where('inventaire_id', $i->id)->orderBy('id')->lockForUpdate()->get();
    }

    /** Verrous que la saisie d'un comptage détient avant de verrouiller les articles (mêmes requêtes que saisir()). */
    private function verrousDeLaSaisie(Inventaire $i, array $ligneIds): void
    {
        Inventaire::whereKey($i->id)->lockForUpdate()->firstOrFail();
        InventaireLigne::where('inventaire_id', $i->id)->whereIn('id', $ligneIds)->orderBy('id')->lockForUpdate()->get();
    }

    /** Inventaire partiel en comptage, article compté (écart −2 si $quantite = stock − 2). */
    private function inventaireCompte(Article $a, int $quantite): Inventaire
    {
        $i = $this->creer(Inventaire::TYPE_PARTIEL, [$a]);
        $this->demarrer($i);
        $this->compter($i, [$a->id => $quantite])->assertSessionHas('success');

        return $i->fresh();
    }

    private function mouvements(Article $a): array
    {
        return MouvementStock::where('article_id', $a->id)->orderBy('date_mouvement')->orderBy('id')->get()
            ->map(fn ($m) => [$m->type, (int) $m->quantite, substr((string) $m->date_mouvement, 0, 10)])->all();
    }

    /* ------------------------------------------------------------------
     | R1 : opérations de stock contre inventaire
     * ------------------------------------------------------------------ */

    /** 1. Livraison contre validation d'inventaire (la validation tient l'inventaire et ses lignes). */
    public function test_livraison_contre_validation_d_inventaire_sans_interblocage(): void
    {
        $a = $this->articleCree('Ramette', 10, 100);
        $i = $this->inventaireCompte($a, 8);
        $this->soumettre($i)->assertSessionHas('success');
        $d = $this->demande($a, 3);
        $jour = now()->toDateString();

        DB::beginTransaction();
        $this->verrousDeLaValidation($i);
        $resultat = $this->termineeSansAttendre($this->livraisonAilleurs($d), 'Livraison pendant la validation');
        $this->assertNotNull($resultat['success'] ?? null, $resultat['brut']);

        // Validation réelle, dans la même transaction : l'article est libre.
        $this->valider($i)->assertSessionHas('success');
        DB::commit();

        $this->assertSame(Inventaire::VALIDE, $i->fresh()->statut);
        $this->assertSame([['SORTIE', 3, $jour], ['AJUSTEMENT', 2, $jour]], $this->mouvements($a));
        $this->assertSame(5, (int) $a->fresh()->stock_disponible);
        $this->assertSame(5, $this->registre($a));
        $this->assertEqualsWithDelta(100.0, Valorisation::pour([$a->fresh()])->cmupA($a->id, $jour), 0.01);
        $this->aucunInterblocage();
    }

    /** 2. Réception contre validation : antidatée avant le comptage refusée, du jour acceptée, sans attente ni cycle. */
    public function test_reception_contre_validation_d_inventaire_sans_interblocage_ni_contournement(): void
    {
        $a = $this->articleCree('Toner', 10, 100);
        $i = $this->inventaireCompte($a, 8);
        $this->soumettre($i)->assertSessionHas('success');
        [$c, $l] = $this->commande($a, 10, 200);
        $jour = now()->toDateString();

        DB::beginTransaction();
        $this->verrousDeLaValidation($i);

        $refus = $this->termineeSansAttendre($this->receptionAilleurs($c, $l, 5, now()->subDay()->toDateString()), 'Réception antidatée pendant la validation');
        $this->assertStringContainsString('antérieure au comptage d’inventaire du '.now()->format('d-m-Y'), (string) ($refus['error'] ?? ''), $refus['brut']);

        $accord = $this->termineeSansAttendre($this->receptionAilleurs($c, $l, 5, $jour), 'Réception du jour pendant la validation');
        $this->assertSame('Réception enregistrée', $accord['success'] ?? null, $accord['brut']);

        $this->valider($i)->assertSessionHas('success');
        DB::commit();

        $this->assertSame([['ENTREE', 5, $jour], ['AJUSTEMENT', 2, $jour]], $this->mouvements($a));
        $this->assertSame([13, 13, 5, 1], [(int) $a->fresh()->stock_disponible, $this->registre($a), (int) $l->fresh()->quantite_livree, ReceptionCommande::count()]);
        $this->assertEqualsWithDelta((10 * 100 + 5 * 200) / 15, Valorisation::pour([$a->fresh()])->cmupA($a->id, $jour), 0.01);
        $this->aucunInterblocage();
    }

    /** 3a. Réception contre saisie de comptage (la saisie tient l'inventaire et la ligne). */
    public function test_reception_contre_saisie_de_comptage_sans_interblocage(): void
    {
        $a = $this->articleCree('Toner', 10, 100);
        $i = $this->inventaireCompte($a, 10);
        [$c, $l] = $this->commande($a, 10, 200);
        $ligne = $this->ligne($i, $a);
        $jour = now()->toDateString();

        DB::beginTransaction();
        $this->verrousDeLaSaisie($i, [$ligne->id]);

        $refus = $this->termineeSansAttendre($this->receptionAilleurs($c, $l, 5, now()->subDay()->toDateString()), 'Réception antidatée pendant la saisie');
        $this->assertStringContainsString('antérieure au comptage d’inventaire du '.now()->format('d-m-Y'), (string) ($refus['error'] ?? ''), $refus['brut']);
        $accord = $this->termineeSansAttendre($this->receptionAilleurs($c, $l, 5, $jour), 'Réception du jour pendant la saisie');
        $this->assertSame('Réception enregistrée', $accord['success'] ?? null, $accord['brut']);

        // Recomptage réel : il voit la réception (registre 15, écart nul).
        $this->compter($i, [$a->id => ['quantite' => '15', 'recompter' => '1']])->assertSessionHas('success');
        DB::commit();

        $ligne->refresh();
        $this->assertSame([15, 15, 0], [(int) $ligne->stock_theorique, (int) $ligne->quantite_physique, (int) $ligne->ecart]);
        $this->assertSame([['ENTREE', 5, $jour]], $this->mouvements($a));
        $this->assertSame(15, (int) $a->fresh()->stock_disponible);
        $this->aucunInterblocage();
    }

    /**
     * 3b. Plancher jamais obsolète : la saisie (verrou de l'article, comptage
     * écrit, non validé) précède ; la réception antidatée attend, puis relit
     * le comptage validé entre-temps et est refusée — alors que l'image de
     * lecture de sa transaction est antérieure à ce comptage.
     */
    public function test_reception_antidatee_concurrente_d_une_saisie_refusee_apres_attente(): void
    {
        $a = $this->articleCree('Toner', 10, 100);
        $i = $this->creer(Inventaire::TYPE_PARTIEL, [$a]);
        $this->demarrer($i);
        [$c, $l] = $this->commande($a, 10, 200);

        DB::beginTransaction();
        $this->compter($i, [$a->id => 10])->assertSessionHas('success');           // premier comptage, non validé
        $autre = $this->receptionAilleurs($c, $l, 5, now()->subDay()->toDateString());
        $this->enAttente($autre, 'Réception antidatée pendant la saisie');
        DB::commit();

        $resultat = $this->resultatProcessus($autre);
        $this->assertStringContainsString('antérieure au comptage d’inventaire du '.now()->format('d-m-Y'), (string) ($resultat['error'] ?? ''), $resultat['brut']);
        $this->assertSame([[], 0, 0, 10], [$this->mouvements($a), ReceptionCommande::count(), (int) $l->fresh()->quantite_livree, (int) $a->fresh()->stock_disponible]);
        $this->aucunInterblocage();
    }

    /** 4. Mise au rebut contre saisie de comptage, dans les deux ordres. */
    public function test_mise_au_rebut_contre_saisie_de_comptage_sans_interblocage(): void
    {
        $a = $this->articleCree('Agrafes', 10, 50);
        $i = $this->inventaireCompte($a, 10);
        $ligne = $this->ligne($i, $a);
        $jour = now()->toDateString();

        // La saisie tient l'inventaire et la ligne : le rebut ne l'attend pas.
        DB::beginTransaction();
        $this->verrousDeLaSaisie($i, [$ligne->id]);
        $r = $this->termineeSansAttendre($this->rebutAilleurs($a, 1), 'Rebut pendant la saisie');
        $this->assertSame('Article mis au rebut', $r['success'] ?? null, $r['brut']);
        $this->compter($i, [$a->id => ['quantite' => '9', 'recompter' => '1']])->assertSessionHas('success');
        DB::commit();
        $this->assertSame([9, 0], [(int) $ligne->fresh()->stock_theorique, (int) $ligne->fresh()->ecart]);

        // La saisie tient l'article : le rebut attend, puis passe (date du jour, même jour que le comptage).
        DB::beginTransaction();
        $this->compter($i, [$a->id => ['quantite' => '9', 'recompter' => '1']])->assertSessionHas('success');
        $autre = $this->rebutAilleurs($a, 2);
        $this->enAttente($autre, 'Rebut pendant le recomptage');
        DB::commit();
        $r = $this->resultatProcessus($autre);
        $this->assertSame('Article mis au rebut', $r['success'] ?? null, $r['brut']);

        $this->assertSame([['REBUT', 1, $jour], ['REBUT', 2, $jour]], $this->mouvements($a));
        $this->assertSame([7, 7], [(int) $a->fresh()->stock_disponible, $this->registre($a)]);
        $this->aucunInterblocage();
    }

    /**
     * 5. Ajustement d'inventaire contre réception : la validation (ajustement
     * du jour écrit, non validé) précède ; une réception antidatée attend puis
     * est refusée ; une réception du jour est ensuite acceptée, après
     * l'ajustement (ordre date puis identifiant), CMUP cohérent.
     */
    public function test_ajustement_d_inventaire_contre_reception(): void
    {
        $a = $this->articleCree('Toner', 10, 100);
        $i = $this->inventaireCompte($a, 8);
        $this->soumettre($i)->assertSessionHas('success');
        [$c, $l] = $this->commande($a, 10, 200);
        $jour = now()->toDateString();

        DB::beginTransaction();
        $this->valider($i)->assertSessionHas('success');
        $autre = $this->receptionAilleurs($c, $l, 5, now()->subDay()->toDateString());
        $this->enAttente($autre, 'Réception antidatée pendant la validation');
        DB::commit();

        $refus = $this->resultatProcessus($autre);
        $this->assertStringContainsString('antérieure', (string) ($refus['error'] ?? ''), $refus['brut']);
        $this->assertSame([['AJUSTEMENT', 2, $jour]], $this->mouvements($a));

        $accord = $this->resultatProcessus($this->receptionAilleurs($c, $l, 4, $jour));
        $this->assertSame('Réception enregistrée', $accord['success'] ?? null, $accord['brut']);

        $this->assertSame([['AJUSTEMENT', 2, $jour], ['ENTREE', 4, $jour]], $this->mouvements($a));
        $this->assertSame([12, 12, 4], [(int) $a->fresh()->stock_disponible, $this->registre($a), (int) $l->fresh()->quantite_livree]);
        $this->assertEqualsWithDelta((8 * 100 + 4 * 200) / 12, Valorisation::pour([$a->fresh()])->cmupA($a->id, $jour), 0.01);
        $this->aucunInterblocage();
    }

    /* ------------------------------------------------------------------
     | Même article, puis R2 (articles différents)
     * ------------------------------------------------------------------ */

    /** 6. Réception et livraison simultanées du même article, le même jour : sérialisées, ordre déterministe, CMUP cohérent. */
    public function test_reception_et_livraison_simultanees_du_meme_article(): void
    {
        $a = $this->articleCree('Ramette', 10, 100);
        [$c, $l] = $this->commande($a, 10, 200);
        $d = $this->demande($a, 12);
        $jour = now()->toDateString();

        DB::beginTransaction();
        $this->actingAs($this->gestionnaire)->from('/x')->put(route('commandes.livrer', $c),
            ['date_livraison' => $jour, 'quantites' => [$l->id => 10], 'jeton_reception' => (string) Str::uuid()])->assertSessionHas('success');
        $autre = $this->livraisonAilleurs($d);
        $this->enAttente($autre, 'Livraison pendant la réception');
        DB::commit();

        $r = $this->resultatProcessus($autre);
        $this->assertNotNull($r['success'] ?? null, $r['brut']);          // 12 livrés : possible seulement après la réception
        $this->assertSame([['ENTREE', 10, $jour], ['SORTIE', 12, $jour]], $this->mouvements($a));
        $this->assertSame([8, 8], [(int) $a->fresh()->stock_disponible, $this->registre($a)]);
        $this->assertEqualsWithDelta((10 * 100 + 10 * 200) / 20, Valorisation::pour([$a->fresh()])->cmupA($a->id, $jour), 0.01);
        $this->aucunInterblocage();
    }

    /**
     * 7. R2 : deux opérations sur deux articles DIFFÉRENTS, voisins dans
     * l'index (article_id, date_mouvement, id). La première a contrôlé sa
     * chronologie et n'a pas encore écrit ; la seconde (premier mouvement de
     * l'autre article) s'exécute entièrement ; puis la première écrit.
     *
     */
    #[\PHPUnit\Framework\Attributes\DataProvider('premierArticle')]
    public function test_r2_articles_differents_sans_interblocage(bool $avecMouvement): void
    {
        $x = $this->articleCree('Agrafes', 10, 50);
        if ($avecMouvement) {
            $this->entree($x, 2, 50, now()->subDays(5)->toDateString());
        }
        $y = $this->articleCree('Toner', 0, 100);                          // identifiant supérieur, aucun mouvement
        $this->assertGreaterThan($x->id, $y->id);
        [$c, $l] = $this->commande($y, 5, 100);
        $jour = now()->toDateString();

        DB::beginTransaction();
        $registre = new RegistreStock();
        $registre->verrouiller([$x->id]);
        $origine = OrigineOperation::miseAuRebut('Casse', $this->gestionnaire->id);
        $registre->controlerChronologie([$x->id], $origine);

        $r = $this->termineeSansAttendre($this->receptionAilleurs($c, $l, 5, $jour), 'Réception d’un autre article');
        $this->assertSame('Réception enregistrée', $r['success'] ?? null, $r['brut']);

        $registre->rebuter($x->id, 1, $origine);                             // aucune exception (pas d'interblocage)
        DB::commit();

        $this->assertSame([['ENTREE', 5, $jour]], $this->mouvements($y));
        $mx = $this->mouvements($x);
        $this->assertSame(['REBUT', 1, $jour], end($mx));
        $this->assertSame([$avecMouvement ? 11 : 9, 5], [(int) $x->fresh()->stock_disponible, (int) $y->fresh()->stock_disponible]);
        $this->aucunInterblocage();
    }

    public static function premierArticle(): array
    {
        return ['article voisin avec mouvements' => [true], 'deux articles sans mouvement' => [false]];
    }
}
