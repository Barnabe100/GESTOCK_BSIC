<?php

namespace Tests\Feature\Stock;

use App\Etats\Valorisation;
use App\Models\Article;
use App\Models\ArticleCommande;
use App\Models\Commande;
use App\Models\Fournisseur;
use App\Models\MouvementStock;
use App\Models\ReceptionCommande;
use App\Stock\CoutStockInitial;
use App\Stock\OrigineMouvement;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Str;
use Tests\Feature\Inventaire\OutilsInventaire;
use Tests\TestCase;

/**
 * H2c-3 : réception des commandes (CommandeController::livrer) migrée vers
 * RegistreStock. Tests de caractérisation écrits et exécutés AVANT la
 * migration, puis rejoués APRÈS : réponses, messages, redirections, droits,
 * quantités, statuts, champs des mouvements et CMUP strictement identiques.
 */
class H2c3ReceptionTest extends TestCase
{
    use OutilsInventaire;
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->preparerInventaire();
    }

    /** @param list<array{0: Article, 1: int, 2: float}> $lignes [article, quantité, prix] */
    private function commande(array $lignes, array $attr = []): Commande
    {
        $montant = array_sum(array_map(fn ($l) => $l[1] * $l[2], $lignes));
        $c = Commande::forceCreate(array_merge(['numero_bon_commande' => 'BC-H2C3-'.Str::random(5), 'date' => now()->subWeek()->toDateString(), 'montant' => $montant,
            'fournisseur_id' => Fournisseur::factory()->create()->id, 'statut' => 'Prête pour validation', 'validation' => 1, 'livraison' => 0, 'archiver' => 0], $attr));
        foreach ($lignes as [$article, $quantite, $prix]) {
            ArticleCommande::create(['commande_id' => $c->id, 'article_id' => $article->id, 'quantite' => $quantite, 'prix_unitaire' => $prix,
                'quantite_livree' => 0, 'quantite_restante' => $quantite]);
        }

        return $c->fresh();
    }

    private function ligne(Commande $c, Article $a): ArticleCommande
    {
        return ArticleCommande::where('commande_id', $c->id)->where('article_id', $a->id)->firstOrFail();
    }

    private function receptionner($par, Commande|string $c, array $quantites, ?string $jeton = null, ?string $date = null)
    {
        return $this->actingAs($par)->from('/commandes')->put(route('commandes.livrer', $c),
            ['date_livraison' => $date ?? now()->toDateString(), 'quantites' => $quantites, 'jeton_reception' => $jeton ?? (string) Str::uuid()]);
    }

    private function rienEcrit(int $mouvements = 0, int $receptions = 0): void
    {
        $this->assertSame([$mouvements, $receptions], [MouvementStock::count(), ReceptionCommande::count()]);
    }

    public function test_reception_multi_articles_partielle_puis_soldee_champs_quantites_statuts_et_cmup(): void
    {
        $a = $this->article('Toner', 10, 100);          // stock initial 10 au coût de la fiche (100), non figé
        $b = $this->article('Ruban', 0, null);
        $c = $this->commande([[$a, 4, 130], [$b, 3, 50]]);
        [$la, $lb] = [$this->ligne($c, $a), $this->ligne($c, $b)];
        $jour = now()->toDateString();
        $jeton = (string) Str::uuid();

        $this->receptionner($this->gestionnaire, $c, [$la->id => 4, $lb->id => 2], $jeton)
            ->assertRedirect('/commandes')->assertSessionHasNoErrors()->assertSessionHas('success', 'Réception enregistrée')->assertSessionMissing('error');

        // Mouvements ENTREE, champ par champ (un par ligne reçue).
        $motif = 'Réception commande N° '.$c->numero_bon_commande;
        $attendu = fn (Article $x, int $q, float $p) => [$x->id, $this->gestionnaire->id, 'ENTREE', $q, $p, $motif, OrigineMouvement::COMMANDE, (int) $c->id, $c->numero_bon_commande, $jour, null, null];
        $lu = fn (MouvementStock $m) => [(int) $m->article_id, (int) $m->user_id, $m->type, (int) $m->quantite, (float) $m->prix_unitaire, $m->motif, $m->source_type,
            (int) $m->source_id, $m->reference_source, substr((string) $m->date_mouvement, 0, 10), $m->sens, $m->inventaire_ligne_id];
        $this->assertSame($attendu($a, 4, 130.0), $lu(MouvementStock::where('article_id', $a->id)->sole()));
        $this->assertSame($attendu($b, 2, 50.0), $lu(MouvementStock::where('article_id', $b->id)->sole()));

        // Réception tracée, quantités des lignes, stocks, statut.
        $r = ReceptionCommande::sole();
        $this->assertSame([(int) $c->id, $jeton, $jour, 6, $this->gestionnaire->id],
            [(int) $r->commande_id, $r->jeton, substr((string) $r->date_reception, 0, 10), (int) $r->quantite_totale, (int) $r->user_id]);
        $this->assertSame([[4, 0], [2, 1]], [[(int) $la->fresh()->quantite_livree, (int) $la->fresh()->quantite_restante], [(int) $lb->fresh()->quantite_livree, (int) $lb->fresh()->quantite_restante]]);
        $this->assertSame([10, 14, 14, 0, 2, 2], [(int) $a->fresh()->stock_initial, (int) $a->fresh()->stock_disponible, $this->registre($a),
            (int) $b->fresh()->stock_initial, (int) $b->fresh()->stock_disponible, $this->registre($b)]);
        $this->assertSame([0, null], [(int) $c->fresh()->livraison, $c->fresh()->date_livraison], 'Réception partielle : commande non soldée.');

        // CMUP et valeur de l'entrée ; gel du coût du stock initial au premier mouvement.
        $v = Valorisation::pour([$a->fresh(), $b->fresh()]);
        $this->assertEqualsWithDelta((10 * 100 + 4 * 130) / 14, $v->cmupA($a->id, $jour), 0.001);
        $this->assertEqualsWithDelta(520.0, $v->valeurMouvement(MouvementStock::where('article_id', $a->id)->sole()->id), 0.001);
        $this->assertEqualsWithDelta(50.0, $v->cmupA($b->id, $jour), 0.001);
        $this->assertSame(CoutStockInitial::FIGE, CoutStockInitial::statut($a->fresh()));
        $this->assertEquals(100, $a->fresh()->cout_stock_initial);

        // Solde de la commande : statut et date de livraison.
        $this->receptionner($this->gestionnaire, $c, [$lb->id => 1])->assertSessionHas('success', 'Réception enregistrée');
        $this->assertSame([1, $jour], [(int) $c->fresh()->livraison, substr((string) $c->fresh()->date_livraison, 0, 10)]);
        $this->assertSame([3, 3, 3], [(int) $b->fresh()->stock_disponible, $this->registre($b), MouvementStock::count()]);
    }

    public function test_refus_messages_et_redirections_identiques_sans_aucune_ecriture(): void
    {
        $a = $this->article('Agrafes', 5, 100);
        $c = $this->commande([[$a, 4, 100]]);
        $l = $this->ligne($c, $a);
        $nonValidee = $this->commande([[$a, 2, 100]], ['validation' => 0, 'statut' => 'En préparation']);
        $autre = $this->commande([[$this->article('Autre', 0), 1, 100]]);

        $this->receptionner($this->gestionnaire, $nonValidee, [$this->ligne($nonValidee, $a)->id => 1])
            ->assertRedirect('/commandes')->assertSessionHas('error', 'Validez d’abord la commande');
        $this->receptionner($this->gestionnaire, $c, [$l->id => 5])
            ->assertRedirect('/commandes')->assertSessionHas('error', 'Quantité reçue supérieure à la quantité restante pour '.$a->libelle);
        $this->receptionner($this->gestionnaire, $c, [$l->id => 0])
            ->assertRedirect('/commandes')->assertSessionHas('error', 'Aucune quantité reçue n’a été saisie.');
        $this->receptionner($this->gestionnaire, $c, [$autre->articles()->first()->id => 1])->assertForbidden();
        $this->receptionner($this->gestionnaire, $c, [$l->id => -1])->assertRedirect('/commandes')->assertSessionHasErrors('quantites.'.$l->id);
        $this->receptionner($this->gestionnaire, $c, [$l->id => 'x'])->assertSessionHasErrors('quantites.'.$l->id);
        $this->actingAs($this->gestionnaire)->from('/commandes')->put(route('commandes.livrer', $c), ['quantites' => [$l->id => 1], 'jeton_reception' => 'j'])
            ->assertRedirect('/commandes')->assertSessionHasErrors('date_livraison');
        $this->actingAs($this->gestionnaire)->from('/commandes')->put(route('commandes.livrer', $c), ['date_livraison' => now()->toDateString(), 'quantites' => [$l->id => 1]])
            ->assertSessionHasErrors('jeton_reception');
        $this->receptionner($this->gestionnaire, 'COMMANDE-INEXISTANTE', [$l->id => 1])->assertNotFound();
        // Plancher du comptage : date antérieure au comptage de l'article.
        $this->inventaireSoumis([[$a, 5]]);
        $this->receptionner($this->gestionnaire, $c, [$l->id => 1], null, now()->subDay()->toDateString())
            ->assertRedirect('/commandes')->assertSessionHas('error', fn ($m) => str_contains($m, 'antérieure au comptage d’inventaire') && str_contains($m, $a->libelle));

        $this->rienEcrit();
        $this->assertSame([5, 0, 4], [(int) $a->fresh()->stock_disponible, (int) $l->fresh()->quantite_livree, (int) $l->fresh()->quantite_restante]);

        // Jeton rejoué : refusé, une seule réception comptée.
        $jeton = (string) Str::uuid();
        $this->receptionner($this->gestionnaire, $c, [$l->id => 1], $jeton)->assertSessionHas('success', 'Réception enregistrée');
        $this->receptionner($this->gestionnaire, $c, [$l->id => 1], $jeton)
            ->assertRedirect('/commandes')->assertSessionHas('error', 'Cette réception a déjà été enregistrée.');
        $this->rienEcrit(1, 1);
        $this->assertSame(6, (int) $a->fresh()->stock_disponible);
    }

    public function test_seul_le_gestionnaire_receptionne(): void
    {
        $a = $this->article('Ramette', 0, 100);
        $c = $this->commande([[$a, 10, 100]]);
        $l = $this->ligne($c, $a);

        foreach ([['ValidateurCommande'], ['SuperAdmin'], ['Consultant'], ['Admin'], ['Demandeur'], ['ControleurStock'], ['ValidateurInventaire']] as $roles) {
            $this->receptionner($this->compte($roles), $c, [$l->id => 1])->assertForbidden();
        }
        $this->rienEcrit();

        $this->receptionner($this->gestionnaire, $c, [$l->id => 1])->assertSessionHas('success', 'Réception enregistrée');
        auth()->logout();
        $this->from('/commandes')->put(route('commandes.livrer', $c), ['date_livraison' => now()->toDateString(), 'quantites' => [$l->id => 1], 'jeton_reception' => 'j'])
            ->assertRedirect(route('login'));
        $this->assertSame([1, 1], [(int) $a->fresh()->stock_disponible, MouvementStock::count()]);
    }

    /** Rejet puis nouvelle soumission : lignes et quantités conservées telles quelles, puis réception complète. */
    public function test_commande_rejetee_puis_resoumise_conserve_ses_quantites_et_se_receptionne(): void
    {
        $validateur = $this->compte(['ValidateurCommande']);
        $a = $this->article('Classeur', 0, 100);
        $c = $this->commande([[$a, 6, 100]], ['validation' => 0, 'statut' => 'En préparation']);
        $l = $this->ligne($c, $a);

        $this->actingAs($this->gestionnaire)->from('/commandes')->put(route('commandes.soumettre', $c))->assertSessionHasNoErrors();
        $this->actingAs($validateur)->from('/commandes')->put(route('commandes.rejeter', $c), ['motif_rejet' => 'Fournisseur à confirmer'])->assertSessionHasNoErrors();
        $this->assertSame(['En préparation', 6, 0, 6], [$c->fresh()->statut, (int) $l->fresh()->quantite, (int) $l->fresh()->quantite_livree, (int) $l->fresh()->quantite_restante]);

        $this->actingAs($this->gestionnaire)->from('/commandes')->put(route('commandes.soumettre', $c))->assertSessionHasNoErrors();
        $this->actingAs($validateur)->from('/commandes')->post(route('commandes.valider', $c))->assertSessionHas('success', 'Commande validée');
        $this->assertSame([6, 6], [(int) $l->fresh()->quantite, (int) $l->fresh()->quantite_restante], 'Quantités conservées après rejet et nouvelle soumission.');

        $this->receptionner($this->gestionnaire, $c, [$l->id => 6])->assertSessionHas('success', 'Réception enregistrée');
        $this->assertSame([6, 0, 1, 6], [(int) $l->fresh()->quantite_livree, (int) $l->fresh()->quantite_restante, (int) $c->fresh()->livraison, (int) $a->fresh()->stock_disponible]);
    }

    /** Après migration : la réception écrit le stock uniquement par le registre (exécuté après la migration seulement). */
    public function test_la_reception_ecrit_le_stock_uniquement_par_le_registre(): void
    {
        $methode = new \ReflectionMethod(\App\Http\Controllers\CommandeController::class, 'livrer');
        $lignes = file($methode->getFileName());
        $corps = implode('', array_slice($lignes, $methode->getStartLine() - 1, $methode->getEndLine() - $methode->getStartLine() + 1));

        $this->assertStringContainsString('new RegistreStock()', $corps);
        $this->assertStringContainsString('->verrouiller(', $corps);
        $this->assertStringContainsString('->entrer(', $corps);
        foreach (['increment(', 'decrement(', 'MouvementStock::', "'stock_disponible'", 'Article::whereKey', 'Article::whereIn'] as $ecritureDirecte) {
            $this->assertStringNotContainsString($ecritureDirecte, $corps, "Écriture directe encore présente : {$ecritureDirecte}");
        }
    }
}
