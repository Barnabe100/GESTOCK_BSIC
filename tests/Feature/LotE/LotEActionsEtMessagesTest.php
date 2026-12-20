<?php

namespace Tests\Feature\LotE;

use App\Http\Controllers\CommandeController;
use App\Models\Agence;
use App\Models\Article;
use App\Models\ArticleCommande;
use App\Models\Commande;
use App\Models\Demande;
use App\Models\Fournisseur;
use App\Models\User;
use Database\Seeders\RolesAndPermissionsSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Str;
use Tests\TestCase;
use Tests\Support\EtatStockHistorique;

/**
 * E6.1 et E6.2 : actions des détails (position, présentation homogène,
 * cohérence avec les listes, contrôles serveur) et message après la
 * création d'une commande. Données fictives, base gestok_test.
 */
class LotEActionsEtMessagesTest extends TestCase
{
    use RefreshDatabase;

    private Agence $agence;

    private User $demandeur;

    private User $superieur;

    private User $gestionnaire;

    private User $validateur;

    private User $validateurCommande;

    private Article $article;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed(RolesAndPermissionsSeeder::class);
        $this->agence = Agence::factory()->create();
        $this->demandeur = $this->compte('Demandeur');
        $this->superieur = $this->compte(['Demandeur', 'Superieur'], ['superieur' => 1]);
        $this->gestionnaire = $this->compte(['Demandeur', 'Gestionnaire']);
        $this->validateur = $this->compte(['Demandeur', 'ValidateurDemande']);
        $this->validateurCommande = $this->compte(['Demandeur', 'ValidateurCommande']);
        $this->article = EtatStockHistorique::fabrique(['stock_disponible' => 50, 'libelle' => 'Ramette']);
    }

    private function compte(string|array $roles, array $attr = []): User
    {
        $u = User::factory()->create(array_merge(['agence_id' => $this->agence->id], $attr));
        $u->assignRole($roles);

        return $u;
    }

    /** Demande menée jusqu'à l'étape voulue par les vraies routes. */
    private function demande(string $etape): Demande
    {
        $this->actingAs($this->demandeur)->post(route('demandes.store'), ['objet' => 'Fournitures', 'description' => 'x']);
        $d = Demande::latest('id')->first();
        $this->actingAs($this->demandeur)->from('/x')->post(route('article_demande.store'), ['demande_id' => $d->id, 'article_id' => $this->article->id, 'quantite' => 5]);
        if ($etape === 'preparation') {
            return $d->fresh();
        }
        $this->actingAs($this->demandeur)->put(route('demandes.soumettre', $d));
        $this->actingAs($this->superieur)->from('/x')->put(route('demandes.valider.superieur', $d));
        $this->actingAs($this->gestionnaire)->from('/x')->put(route('demandes.valider', $d), ['quantite_accordee' => [$this->article->id => 4]]);
        $this->actingAs($this->validateur)->from('/x')->put(route('demandes.validation.finale', $d));
        $this->assertSame('En attente livraison', $d->fresh()->statut);

        return $d->fresh();
    }

    private function commande(string $etat = 'preparation', ?User $soumetteur = null): Commande
    {
        $c = Commande::forceCreate(['numero_bon_commande' => 'BC-'.Str::random(6), 'date' => '2026-11-20', 'montant' => 300,
            'fournisseur_id' => Fournisseur::factory()->create()->id, 'statut' => 'En préparation', 'validation' => 0, 'livraison' => 0, 'archiver' => 0]);
        ArticleCommande::create(['commande_id' => $c->id, 'article_id' => $this->article->id, 'quantite' => 3, 'prix_unitaire' => 100,
            'quantite_livree' => 0, 'quantite_restante' => 3]);
        if ($etat !== 'preparation') {
            $this->actingAs($soumetteur ?? $this->gestionnaire)->put(route('commandes.soumettre', $c));
        }
        if ($etat === 'validee') {
            $this->actingAs($this->validateurCommande)->post(route('commandes.valider', $c))->assertSessionHas('success');
        }

        return $c->fresh();
    }

    private function page(User $u, string $route, $element): string
    {
        return $this->actingAs($u)->get(route($route, $element))->assertOk()->getContent();
    }

    // ---------------- E1.1 et E1.2 ----------------

    public function test_e1_boutons_du_detail_demande_apres_le_tableau_et_homogenes(): void
    {
        $d = $this->demande('preparation');
        $html = $this->page($this->demandeur, 'demandes.show', $d);

        $tableau = strpos($html, '<th>Quantité demandée</th>');
        $zone = strpos($html, 'id="actions-demande"');
        $this->assertNotFalse($tableau);
        $this->assertNotFalse($zone);
        $this->assertGreaterThan($tableau, $zone, 'La zone d’actions suit le tableau des articles.');
        $this->assertLessThan(strpos($html, 'Historique des décisions'), $zone);

        // Présentation homogène : zone commune, boutons pleine taille (pas de btn-sm), style unique.
        $this->assertMatchesRegularExpression('#id="actions-demande">.*?<div class="card-body zone-actions">#s', $html);
        preg_match('#<div class="card-body zone-actions">(.*?)</div>\s*</div>#s', $html, $m);
        $this->assertStringNotContainsString('btn-sm', $m[1]);
        $this->assertSame(['modifier', 'soumettre'], $this->actionsDe($m[1]));
        $this->assertSame(1, substr_count($html, '.zone-actions .btn { min-height: 2.5rem;'), 'Style déclaré une seule fois.');
        // Un seul bouton « Soumettre » sur la page (plus de doublon sous le tableau).
        $this->assertSame(1, substr_count($html, route('demandes.soumettre', $d)));
    }

    public function test_e1_boutons_du_detail_commande_apres_le_tableau(): void
    {
        $c = $this->commande('preparation');
        $html = $this->page($this->gestionnaire, 'commandes.show', $c);
        $this->assertGreaterThan(strpos($html, '<th>Quantité commandée</th>'), strpos($html, 'id="actions-commande"'));
        preg_match('#id="actions-commande">.*?<div class="card-body zone-actions">(.*?)</div>\s*</div>#s', $html, $m);
        $this->assertSame(['modifier', 'soumettre'], $this->actionsDe($m[1]));
        $this->assertStringNotContainsString('btn-sm', $m[1]);
        $this->assertSame(1, substr_count($html, route('commandes.soumettre', $c)));
    }

    /** @return list<string> */
    private function actionsDe(string $zone): array
    {
        preg_match_all('/data-action="([a-z-]+)"/', $zone, $m);

        return $m[1];
    }

    // ---------------- E1.3 : demandes ----------------

    public function test_e1_livrer_dans_le_detail_comme_dans_la_liste(): void
    {
        $d = $this->demande('livraison');

        $liste = $this->actingAs($this->gestionnaire)->get(route('demandes.gestionnaire'))->getContent();
        $this->assertStringContainsString(route('demandes.livrer', $d), $liste);
        $html = $this->page($this->gestionnaire, 'demandes.show', $d);
        $this->assertStringContainsString('data-action="livrer"', $html);
        $this->assertSame(1, substr_count($html, route('demandes.livrer', $d)), 'Aucun doublon.');

        // Jamais pour le demandeur ni le valideur final.
        foreach ([$this->demandeur, $this->validateur] as $u) {
            $this->assertStringNotContainsString('data-action="livrer"', $this->page($u, 'demandes.show', $d));
        }
        // Accès direct refusé hors droits, puis livraison réelle depuis le détail.
        $this->actingAs($this->demandeur)->post(route('demandes.livrer', $d))->assertForbidden();
        $this->actingAs($this->gestionnaire)->from(route('demandes.show', $d))->post(route('demandes.livrer', $d))
            ->assertRedirect(route('demandes.show', $d))->assertSessionHas('success', 'Demande livrée');
        $html = $this->page($this->gestionnaire, 'demandes.show', $d);
        $this->assertStringNotContainsString('data-action="livrer"', $html, 'Étape franchie : plus de livraison.');
        $this->actingAs($this->gestionnaire)->from('/x')->post(route('demandes.livrer', $d))->assertSessionHas('error');
        // La confirmation de réception prend le relais dans le détail.
        $this->assertStringContainsString('data-action="confirmer-reception"', $this->page($this->demandeur, 'demandes.show', $d));
    }

    // ---------------- E1.3 et E3 : commandes ----------------

    public function test_e1_e3_validation_et_rejet_dans_la_liste_et_le_detail(): void
    {
        $c = $this->commande('soumise');

        $liste = $this->actingAs($this->validateurCommande)->get(route('commandes.index'))->assertOk()->getContent();
        $this->assertStringContainsString(route('commandes.valider', $c), $liste);
        $this->assertStringContainsString('data-url="'.route('commandes.rejeter', $c).'"', $liste);
        $this->assertSame(1, substr_count($liste, 'id="rejetCommandeModal"'), 'Fenêtre de rejet unique.');
        $detail = $this->page($this->validateurCommande, 'commandes.show', $c);
        $this->assertSame(['valider', 'rejeter'], array_values(array_intersect(['valider', 'rejeter'], $this->actionsDe($detail))));
        $this->assertStringContainsString('action="'.route('commandes.rejeter', $c).'"', $detail);

        // Le soumetteur (décision 3.6) ne voit ni ne peut rien, liste comme détail.
        foreach (['commandes.index' => null, 'commandes.show' => $c] as $route => $param) {
            $html = $this->actingAs($this->gestionnaire)->get(route($route, $param))->getContent();
            $this->assertStringNotContainsString(route('commandes.valider', $c), $html, $route);
            $this->assertStringNotContainsString(route('commandes.rejeter', $c), $html, $route);
        }
        $this->actingAs($this->gestionnaire)->from('/x')->put(route('commandes.rejeter', $c), ['motif_rejet' => 'x'])->assertForbidden();

        // Rejet depuis la LISTE : même route, même contrôle du motif, même journal.
        $this->actingAs($this->validateurCommande)->from(route('commandes.index'))->put(route('commandes.rejeter', $c), ['motif_rejet' => ''])
            ->assertSessionHas('error', 'Le motif du rejet est obligatoire.');
        $this->actingAs($this->validateurCommande)->from(route('commandes.index'))->put(route('commandes.rejeter', $c), ['motif_rejet' => 'Montant erroné'])
            ->assertRedirect(route('commandes.index'))->assertSessionHas('success');
        $this->assertSame('En préparation', $c->fresh()->statut);
        $rejet = $c->historique()->get()->last();
        $this->assertSame(['rejet', 'Montant erroné', $this->validateurCommande->id], [$rejet->action, $rejet->motif, (int) $rejet->effectue_par]);
        $this->assertNotNull($rejet->created_at);

        // Plus aucune décision possible hors de l'étape.
        $this->actingAs($this->validateurCommande)->post(route('commandes.valider', $c))->assertForbidden();
        $this->actingAs($this->validateurCommande)->put(route('commandes.rejeter', $c), ['motif_rejet' => 'x'])->assertForbidden();
    }

    public function test_e1_reception_des_commandes_dans_le_detail(): void
    {
        $c = $this->commande('validee');

        $liste = $this->actingAs($this->gestionnaire)->get(route('commandes.index'))->getContent();
        $this->assertStringContainsString('data-bs-target="#livrer'.$c->ulid.'"', $liste);
        $html = $this->page($this->gestionnaire, 'commandes.show', $c);
        $this->assertStringContainsString('data-action="receptionner"', $html);
        $this->assertStringContainsString('<div class="modal fade" id="livrer'.$c->ulid.'">', $html);
        $this->assertSame(1, substr_count($html, 'action="'.route('commandes.livrer', $c).'"'));
        // Le Validateur commande ne réceptionne pas (A1), ni en liste ni en détail.
        $this->assertStringNotContainsString('data-action="receptionner"', $this->page($this->validateurCommande, 'commandes.show', $c));
        $this->actingAs($this->validateurCommande)->put(route('commandes.livrer', $c), ['date_livraison' => now()->toDateString(), 'quantites' => [], 'jeton_reception' => (string) Str::uuid()])
            ->assertForbidden();

        // Réception réelle depuis le détail, puis plus de bouton une fois tout reçu.
        $ligne = $c->articles()->first();
        $this->actingAs($this->gestionnaire)->from(route('commandes.show', $c))->put(route('commandes.livrer', $c),
            ['date_livraison' => now()->toDateString(), 'quantites' => [$ligne->id => 3], 'jeton_reception' => (string) Str::uuid()])
            ->assertSessionHas('success');
        $this->assertStringNotContainsString('data-action="receptionner"', $this->page($this->gestionnaire, 'commandes.show', $c));
    }

    // ---------------- E2 ----------------

    public function test_e2_message_d_accompagnement_apres_creation_de_commande(): void
    {
        $f = Fournisseur::factory()->create();
        $this->actingAs($this->gestionnaire)->post(route('commandes.store'), ['numero_bon_commande' => 'BC-E2', 'date' => '2026-12-01', 'fournisseur_id' => $f->id, 'montant' => 100,
            'num_facture_proforma' => 'PF-E2', 'libelle' => 'Fournitures'])
            ->assertRedirect(route('commandes.index'))
            ->assertSessionHas('success', 'Commande créée')
            ->assertSessionHas('accompagnement', CommandeController::MESSAGE_APRES_CREATION);

        $page = $this->actingAs($this->gestionnaire)->get(route('commandes.index'))->assertOk()->getContent();
        $message = e(CommandeController::MESSAGE_APRES_CREATION);
        $this->assertStringContainsString($message, $page);
        $this->assertGreaterThan(strpos($page, 'Commande créée'), strpos($page, $message), 'Juste sous la confirmation.');
        $this->assertMatchesRegularExpression('#Commande créée\s*</div>\s*.*?<div class="alert alert-info m-3 mt-0" role="status">#s', $page);
        $this->actingAs($this->gestionnaire)->get(route('commandes.index'))->assertDontSee(CommandeController::MESSAGE_APRES_CREATION);

        // Échec (numéro déjà utilisé, fournisseur absent) : ni création ni message.
        $this->actingAs($this->gestionnaire)->from(route('commandes.create'))->post(route('commandes.store'), ['numero_bon_commande' => 'BC-E2', 'date' => '2026-12-01'])
            ->assertRedirect(route('commandes.create'))
            ->assertSessionHasErrors(['numero_bon_commande', 'fournisseur_id'])
            ->assertSessionMissing('accompagnement');
        $this->assertSame(1, Commande::where('numero_bon_commande', 'BC-E2')->count());
    }
}
