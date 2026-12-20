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
use App\Models\MouvementStock;
use App\Models\ReceptionCommande;
use App\Models\User;
use App\Stock\Registre\DateHorsChronologie;
use App\Stock\Registre\OrigineOperation;
use App\Stock\RegistreStock;
use Carbon\Carbon;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Tests\Feature\Inventaire\OutilsInventaire;
use Tests\Support\EtatStockHistorique;
use Tests\TestCase;

/**
 * H3 (D-02) : chronologie des dates des mouvements de stock.
 *
 * - réception : jamais future, ni avant la date de la commande, le dernier
 *   comptage d'inventaire, le dernier mouvement de l'article ou, sans
 *   mouvement, sa création ; la date du jour et la date du dernier mouvement
 *   sont permises (ordre date puis identifiant) ;
 * - livraison, mise au rebut, ajustement d'inventaire : date du jour imposée
 *   par le serveur ; une date transmise est sans effet ;
 * - date de commande : valide, jamais future ;
 * - contrôle central dans RegistreStock, sous verrou : une requête construite
 *   ou un appel direct au registre ne le contourne pas.
 *
 * Chaque refus est vérifié sur les données relues en base (aucune écriture).
 */
class H3ChronologieDatesTest extends TestCase
{
    use OutilsInventaire;
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->preparerInventaire();
    }

    private function jour(int $decalage = 0): string
    {
        return now()->addDays($decalage)->toDateString();
    }

    /** Article créé il y a $jours jours (la création borne ses mouvements). */
    private function articleCree(string $libelle, int $stock, ?float $prix, int $jours = 30): Article
    {
        $a = $this->article($libelle, $stock, $prix);
        $a->forceFill(['created_at' => now()->subDays($jours), 'updated_at' => now()->subDays($jours)])->saveQuietly();

        return $a->fresh();
    }

    /** @return array{0: Commande, 1: ArticleCommande} commande validée, une ligne */
    private function commande(Article $a, int $quantite, float $prix, string $date): array
    {
        $c = Commande::forceCreate(['numero_bon_commande' => 'BC-H3-'.Str::random(6), 'date' => $date, 'montant' => $quantite * $prix,
            'fournisseur_id' => Fournisseur::factory()->create()->id, 'statut' => 'Prête pour validation', 'validation' => 1, 'livraison' => 0, 'archiver' => 0]);
        $l = ArticleCommande::create(['commande_id' => $c->id, 'article_id' => $a->id, 'quantite' => $quantite, 'prix_unitaire' => $prix,
            'quantite_livree' => 0, 'quantite_restante' => $quantite]);

        return [$c, $l];
    }

    private function receptionner(Commande $c, ArticleCommande $l, int $q, ?string $date)
    {
        return $this->actingAs($this->gestionnaire)->from('/x')->put(route('commandes.livrer', $c),
            array_filter(['date_livraison' => $date, 'quantites' => [$l->id => $q], 'jeton_reception' => (string) Str::uuid()], fn ($v) => $v !== null));
    }

    private function livrer(Article $a, int $q)
    {
        $d = Demande::factory()->create(['user_id' => User::factory()->create()->id, 'statut' => 'En attente livraison',
            'validation_superieur' => 1, 'validation_gestionnaire' => 1, 'validation_finale' => 1, 'livraison' => 0]);
        ArticleDemande::factory()->create(['demande_id' => $d->id, 'article_id' => $a->id, 'quantite' => $q, 'quantite_accordee' => $q]);

        return [$d, $this->actingAs($this->gestionnaire)->from('/x')->post(route('demandes.livrer', $d))];
    }

    private function rebuter(Article $a, int $q, array $autres = [])
    {
        return $this->actingAs($this->gestionnaire)->from('/x')->put(route('articles.rebut', $a->id), ['quantite' => $q, 'motif' => 'Casse'] + $autres);
    }

    /** Aucune écriture de réception : mouvements, réceptions, ligne et stock inchangés. */
    private function aucuneReception(Article $a, ArticleCommande $l, int $stock, int $mouvements): void
    {
        $this->assertSame([$mouvements, 0, 0, $stock],
            [MouvementStock::where('article_id', $a->id)->count(), ReceptionCommande::count(), (int) $l->fresh()->quantite_livree, (int) $a->fresh()->stock_disponible]);
    }

    /* ------------------------------------------------------------------
     | Réception
     * ------------------------------------------------------------------ */

    public function test_reception_future_refusee_par_le_formulaire_et_par_le_registre(): void
    {
        $a = $this->articleCree('Toner', 10, 100);
        [$c, $l] = $this->commande($a, 5, 100, $this->jour(-10));

        $this->receptionner($c, $l, 2, $this->jour(1))
            ->assertSessionHasErrors(['date_livraison' => 'La date de réception ne peut pas être postérieure à aujourd’hui.']);
        $this->receptionner($c, $l, 2, 'pas-une-date')->assertSessionHasErrors(['date_livraison' => 'La date de réception est invalide.']);
        $this->receptionner($c, $l, 2, '18/12/2026')->assertSessionHasErrors('date_livraison');

        // Appel direct du registre (aucun formulaire) : même refus, sous verrou.
        $this->assertThrows(fn () => DB::transaction(function () use ($a, $c) {
            $r = new RegistreStock();
            $r->verrouiller([$a->id]);
            $r->entrer($a->id, 2, OrigineOperation::commande($c, 100.0, $this->jour(1), $this->gestionnaire->id));
        }), DateHorsChronologie::class, 'postérieure à aujourd’hui');

        $this->aucuneReception($a, $l, 10, 0);
    }

    public function test_reception_anterieure_a_la_commande_refusee(): void
    {
        $a = $this->articleCree('Toner', 10, 100);
        [$c, $l] = $this->commande($a, 5, 100, $this->jour(-2));

        $this->receptionner($c, $l, 2, $this->jour(-3))->assertSessionHas('error',
            'La date de réception '.now()->subDays(3)->format('d-m-Y').' est antérieure à la date de la commande ('.now()->subDays(2)->format('d-m-Y').').');
        $this->aucuneReception($a, $l, 10, 0);
    }

    public function test_reception_anterieure_au_dernier_mouvement_refusee(): void
    {
        $a = $this->articleCree('Toner', 10, 100);
        [$c, $l] = $this->commande($a, 5, 100, $this->jour(-10));
        $this->rebuter($a, 1)->assertSessionHas('success');        // dernier mouvement : aujourd'hui

        $this->receptionner($c, $l, 2, $this->jour(-1))->assertSessionHas('error', fn ($m) => str_contains($m, 'antérieure au dernier mouvement de stock du '.now()->format('d-m-Y'))
            && str_contains($m, 'Toner'));
        $this->aucuneReception($a, $l, 9, 1);
    }

    public function test_reception_anterieure_au_dernier_comptage_refusee(): void
    {
        $a = $this->articleCree('Toner', 10, 100);
        [$c, $l] = $this->commande($a, 5, 100, $this->jour(-10));
        $i = $this->creer(Inventaire::TYPE_PARTIEL, [$a]);
        $this->demarrer($i);
        $this->compter($i, [$a->id => '10'])->assertSessionHas('success');   // comptage : aujourd'hui

        $this->receptionner($c, $l, 2, $this->jour(-1))->assertSessionHas('error', fn ($m) => str_contains($m, 'antérieure au comptage d’inventaire du '.now()->format('d-m-Y')));
        $this->aucuneReception($a, $l, 10, 0);
    }

    public function test_reception_anterieure_a_la_creation_de_l_article_refusee_sans_mouvement(): void
    {
        $a = $this->articleCree('Toner', 0, 100, 2);                      // créé il y a 2 jours, aucun mouvement
        [$c, $l] = $this->commande($a, 5, 100, $this->jour(-10));

        $this->receptionner($c, $l, 2, $this->jour(-3))->assertSessionHas('error', fn ($m) => str_contains($m, 'antérieure à la création de l’article « Toner »')
            && str_contains($m, now()->subDays(2)->format('d-m-Y')));
        $this->aucuneReception($a, $l, 0, 0);

        // Le jour de la création est accepté.
        $this->receptionner($c, $l, 2, $this->jour(-2))->assertSessionHas('success', 'Réception enregistrée');
    }

    public function test_reception_du_jour_et_a_la_date_du_dernier_mouvement_acceptees_ordre_deterministe(): void
    {
        $a = $this->articleCree('Toner', 10, 100);
        [$c, $l] = $this->commande($a, 8, 200, $this->jour(-10));

        // Réception passée (borne basse respectée), puis mouvement du jour, puis réception du même jour.
        $this->receptionner($c, $l, 2, $this->jour(-5))->assertSessionHas('success', 'Réception enregistrée');
        $this->rebuter($a, 1)->assertSessionHas('success');
        $this->receptionner($c, $l, 3, $this->jour())->assertSessionHas('success', 'Réception enregistrée');

        $m = MouvementStock::where('article_id', $a->id)->orderBy('id')->get();
        $this->assertSame([['ENTREE', $this->jour(-5)], ['REBUT', $this->jour()], ['ENTREE', $this->jour()]],
            $m->map(fn ($x) => [$x->type, substr((string) $x->date_mouvement, 0, 10)])->all());
        // Ordre de traitement (date, identifiant) : le rebut du jour précède la réception du jour.
        $ordre = MouvementStock::where('article_id', $a->id)->orderBy('date_mouvement')->orderBy('id')->pluck('type')->all();
        $this->assertSame(['ENTREE', 'REBUT', 'ENTREE'], $ordre);
        $this->assertSame(14, (int) $a->fresh()->stock_disponible);

        // CMUP : stock initial 10 à 100, entrée 2 à 200 → 116,67 ; le rebut est valorisé avant la seconde entrée.
        $v = Valorisation::pour([$a->fresh()]);
        $this->assertEqualsWithDelta((10 * 100 + 2 * 200) / 12, $v->cmupAvant((int) $m[1]->id), 0.01);
    }

    /* ------------------------------------------------------------------
     | Mise au rebut, livraison, ajustement : date du jour imposée
     * ------------------------------------------------------------------ */

    public function test_mise_au_rebut_toujours_datee_du_jour_quelle_que_soit_la_date_transmise(): void
    {
        $a = $this->articleCree('Agrafes', 20, 50);

        foreach ([['date_rebut' => $this->jour(-5)], ['date_rebut' => $this->jour(3)], ['date_rebut' => 'pas-une-date'], []] as $autres) {
            $this->rebuter($a, 1, $autres)->assertSessionHasNoErrors()->assertSessionHas('success', 'Article mis au rebut');
        }
        $this->assertSame(array_fill(0, 4, $this->jour()), MouvementStock::where('type', 'REBUT')->orderBy('id')->pluck('date_mouvement')
            ->map(fn ($d) => substr((string) $d, 0, 10))->all());

        // Les contrôles existants restent applicables.
        $this->rebuter($a, 99, ['date_rebut' => $this->jour(-1)])->assertSessionHas('error', 'Stock insuffisant');
        $this->actingAs($this->gestionnaire)->from('/x')->put(route('articles.rebut', $a->id), ['quantite' => 1])->assertSessionHasErrors('motif');
        $this->assertSame([16, 4], [(int) $a->fresh()->stock_disponible, MouvementStock::count()]);
    }

    public function test_mise_au_rebut_datee_du_jour_du_site(): void
    {
        $this->travelTo(Carbon::parse('2026-12-16 23:50:00', 'Africa/Ouagadougou'));
        $a = $this->article('Agrafes', 5, 50);

        $this->rebuter($a, 1, ['date_rebut' => '2026-12-17'])->assertSessionHas('success');
        $this->assertSame('2026-12-16', substr((string) MouvementStock::sole()->date_mouvement, 0, 10));
    }

    public function test_livraison_et_ajustement_dates_du_jour_par_construction(): void
    {
        $a = $this->articleCree('Ramette', 10, 100);
        [, $reponse] = $this->livrer($a, 2);
        $reponse->assertSessionHas('success', 'Demande livrée');

        $i = $this->inventaireSoumis([[$a->fresh(), 7]]);
        $this->valider($i)->assertSessionHas('success');

        $this->assertSame([['SORTIE', $this->jour()], ['AJUSTEMENT', $this->jour()]],
            MouvementStock::orderBy('id')->get()->map(fn ($m) => [$m->type, substr((string) $m->date_mouvement, 0, 10)])->all());
        // Plus aucune fabrique d'origine n'accepte une date pour ces opérations.
        foreach (['demande', 'miseAuRebut', 'inventaire'] as $fabrique) {
            $params = array_map(fn ($p) => $p->getName(), (new \ReflectionMethod(OrigineOperation::class, $fabrique))->getParameters());
            $this->assertNotContains('date', $params, $fabrique);
        }
    }

    public function test_livraison_et_validation_d_inventaire_refusees_apres_un_mouvement_date_dans_le_futur(): void
    {
        // Donnée ancienne (hors application) : un mouvement daté de demain. La
        // date du jour devient antérieure au dernier mouvement : refus, sans écriture.
        $a = $this->articleCree('Ramette', 10, 100);
        $b = $this->articleCree('Toner', 10, 100);
        foreach ([$a, $b] as $x) {
            EtatStockHistorique::mouvement(['article_id' => $x->id, 'type' => 'ENTREE', 'quantite' => 1, 'prix_unitaire' => 100, 'date_mouvement' => $this->jour(1)]);
            EtatStockHistorique::deplacerDisponible($x->id, 1);
        }

        [$d, $reponse] = $this->livrer($a, 2);
        $reponse->assertSessionHas('error', fn ($m) => str_contains($m, 'antérieure au dernier mouvement de stock du '.now()->addDay()->format('d-m-Y')));
        $this->assertSame([0, 11, 0], [MouvementStock::where('type', 'SORTIE')->count(), (int) $a->fresh()->stock_disponible, (int) $d->fresh()->livraison]);

        $i = $this->inventaireSoumis([[$b->fresh(), 9]]);
        $this->valider($i)->assertSessionHas('error', fn ($m) => str_contains($m, 'Validation impossible') && str_contains($m, 'antérieure au dernier mouvement'));
        $this->assertSame([0, Inventaire::A_VALIDER, 11], [MouvementStock::where('type', 'AJUSTEMENT')->count(), $i->fresh()->statut, (int) $b->fresh()->stock_disponible]);
    }

    /* ------------------------------------------------------------------
     | Date de commande (A-17)
     * ------------------------------------------------------------------ */

    public function test_date_de_commande_valide_et_jamais_future(): void
    {
        $f = Fournisseur::factory()->create();
        $creer = fn (?string $date, string $numero) => $this->actingAs($this->gestionnaire)->from('/x')
            ->post(route('commandes.store'), array_filter(['numero_bon_commande' => $numero, 'date' => $date, 'fournisseur_id' => $f->id,
                // Arbitrage métier : libellé, proforma et montant obligatoires à la création.
                'num_facture_proforma' => 'PF-'.$numero, 'libelle' => 'Fournitures', 'montant' => 100], fn ($v) => $v !== null));

        $creer($this->jour(1), 'BC-F')->assertSessionHasErrors(['date' => 'La date de la commande ne peut pas être postérieure à aujourd’hui.']);
        $creer('pas-une-date', 'BC-I')->assertSessionHasErrors(['date' => 'La date de la commande est invalide.']);
        $creer('18/12/2026', 'BC-J')->assertSessionHasErrors(['date' => 'La date de la commande est invalide.']);
        $creer(null, 'BC-V')->assertSessionHasErrors(['date' => 'La date de la commande est obligatoire.']);
        $this->assertSame(0, Commande::count());

        $creer($this->jour(-3), 'BC-P')->assertSessionHasNoErrors();
        $creer($this->jour(), 'BC-A')->assertSessionHasNoErrors();
        $this->assertSame([$this->jour(-3), $this->jour()], Commande::orderBy('id')->pluck('date')->map(fn ($d) => substr((string) $d, 0, 10))->all());

        // Modification (commande « En préparation ») : mêmes règles.
        $c = Commande::where('numero_bon_commande', 'BC-P')->sole();
        $donnees = ['numero_bon_commande' => 'BC-P', 'num_facture_proforma' => 'PF-1', 'libelle' => 'Fournitures', 'montant' => 100, 'fournisseur_id' => $f->id];
        $this->actingAs($this->gestionnaire)->from('/x')->put(route('commandes.update', $c), $donnees + ['date' => $this->jour(2)])->assertSessionHasErrors('date');
        $this->assertSame($this->jour(-3), substr((string) $c->fresh()->date, 0, 10));
        $this->actingAs($this->gestionnaire)->from('/x')->put(route('commandes.update', $c), $donnees + ['date' => $this->jour(-1)])->assertSessionHasNoErrors();
        $this->assertSame($this->jour(-1), substr((string) $c->fresh()->date, 0, 10));
    }

    /* ------------------------------------------------------------------
     | CMUP et périodes passées
     * ------------------------------------------------------------------ */

    /**
     * Scénario de référence (H1, § 0, point 3) : une réception antidatée à 300
     * placée avant une sortie déjà valorisée à 100 aurait porté son CMUP à 200
     * (valeur 500 → 1 000). Elle est désormais refusée ; la même réception datée
     * du jour est acceptée sans modifier la valorisation passée.
     */
    public function test_scenario_cmup_100_vers_200_impossible(): void
    {
        $a = $this->articleCree('Toner', 0, 100, 10);
        [$c, $l] = $this->commande($a, 20, 100, $this->jour(-10));
        $this->receptionner($c, $l, 10, $this->jour(-5))->assertSessionHas('success');           // 10 à 100
        [, $reponse] = $this->livrer($a, 5);                                                        // sortie du jour, CMUP 100
        $reponse->assertSessionHas('success');
        $sortie = MouvementStock::where('type', 'SORTIE')->sole();
        $etatPasse = Valorisation::pour([$a->fresh()])->etatA($a->id, $this->jour(-1));

        [$c2, $l2] = $this->commande($a, 10, 300, $this->jour(-10));
        $this->receptionner($c2, $l2, 10, $this->jour(-3))->assertSessionHas('error', fn ($m) => str_contains($m, 'antérieure au dernier mouvement de stock'));
        $v = Valorisation::pour([$a->fresh()]);
        $this->assertSame([100.0, 500.0], [$v->cmupAvant((int) $sortie->id), $v->valeurMouvement((int) $sortie->id)]);

        // Même réception datée du jour : acceptée, la sortie passée garde son CMUP.
        $this->receptionner($c2, $l2, 10, $this->jour())->assertSessionHas('success', 'Réception enregistrée');
        $v = Valorisation::pour([$a->fresh()]);
        $this->assertSame([100.0, 500.0], [$v->cmupAvant((int) $sortie->id), $v->valeurMouvement((int) $sortie->id)]);
        $this->assertSame($etatPasse, $v->etatA($a->id, $this->jour(-1)), 'La situation de la veille est inchangée.');
        $this->assertEqualsWithDelta((5 * 100 + 10 * 300) / 15, $v->cmupA($a->id, $this->jour()), 0.01);
    }

    public function test_periodes_passees_inchangees_par_les_operations_du_jour(): void
    {
        $a = $this->articleCree('Ramette', 10, 100, 20);
        [$c, $l] = $this->commande($a, 10, 150, $this->jour(-20));
        $this->receptionner($c, $l, 4, $this->jour(-8))->assertSessionHas('success');
        $avant = [Valorisation::pour([$a->fresh()])->etatA($a->id, $this->jour(-1)), Valorisation::pour([$a->fresh()])->etatA($a->id, $this->jour(-8))];

        $this->rebuter($a, 2)->assertSessionHas('success');
        $this->livrer($a, 3)[1]->assertSessionHas('success');
        $this->receptionner($c, $l, 6, $this->jour())->assertSessionHas('success');
        $this->receptionner($c, $l, 1, $this->jour(-2))->assertSessionHas('error');               // antidatée : refusée

        $apres = [Valorisation::pour([$a->fresh()])->etatA($a->id, $this->jour(-1)), Valorisation::pour([$a->fresh()])->etatA($a->id, $this->jour(-8))];
        $this->assertSame($avant, $apres);
    }
}
