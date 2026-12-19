<?php

namespace Tests\Feature\Finalisation2026;

use App\Http\Controllers\CommandeController;
use App\Interface\ActionsCommande;
use App\Models\ArticleCommande;
use App\Models\Commande;
use App\Models\Fournisseur;
use App\Models\MouvementStock;
use App\Models\User;
use Database\Seeders\RolesAndPermissionsSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Str;
use Tests\Support\EtatStockHistorique;
use Tests\TestCase;

/**
 * Lot I (E-02, A-18 à A-21) : clôture des commandes validées.
 *
 * - solde (une partie reçue) ou annulation (rien reçu), par le Validateur
 *   commande seulement, motif obligatoire et journalisé ;
 * - aucune réception possible ensuite, aucun mouvement de stock ;
 * - onglet « Clôturées » ; Consultant : soldées visibles, annulées masquées ;
 * - A1 inchangée : seul le Gestionnaire réceptionne ;
 * - archivage motivé d'une commande non validée (M-03).
 */
class E3ClotureCommandesTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed(RolesAndPermissionsSeeder::class);
    }

    private function compte(array $roles): User
    {
        $u = User::factory()->create();
        $u->assignRole($roles);

        return $u;
    }

    private function commande(array $attr = [], int $quantite = 4, int $livree = 0): Commande
    {
        $c = Commande::forceCreate(array_merge(['numero_bon_commande' => 'BC-'.Str::random(6), 'date' => '2026-11-01', 'montant' => 400,
            'fournisseur_id' => Fournisseur::factory()->create()->id, 'statut' => 'Prête pour validation', 'validation' => 1, 'livraison' => 0, 'archiver' => 0], $attr));
        ArticleCommande::create(['commande_id' => $c->id, 'article_id' => EtatStockHistorique::fabrique(['stock_disponible' => 0])->id,
            'quantite' => $quantite, 'prix_unitaire' => 100, 'quantite_livree' => $livree, 'quantite_restante' => $quantite - $livree]);

        return $c->fresh();
    }

    public function test_solde_par_le_validateur_commande_motif_journal_sans_mouvement(): void
    {
        $c = $this->commande([], 4, 1);
        $validateur = $this->compte(['ValidateurCommande']);
        $mouvements = MouvementStock::count();

        $this->actingAs($validateur)->from('/x')->put(route('commandes.solder', $c), ['motif_cloture' => ''])
            ->assertSessionHas('error', 'Le motif du solde est obligatoire.');
        $this->assertSame('Prête pour validation', $c->fresh()->statut);

        $this->actingAs($validateur)->put(route('commandes.solder', $c), ['motif_cloture' => 'Fournisseur en rupture définitive'])
            ->assertRedirect(route('commandes.show', $c))->assertSessionHas('success');

        $c = $c->fresh();
        $this->assertSame(Commande::STATUT_SOLDEE, $c->statut);
        $this->assertTrue($c->estCloturee());
        $this->assertSame([1, 3], [(int) $c->articles()->first()->quantite_livree, (int) $c->articles()->first()->quantite_restante], 'Quantités inchangées.');
        $this->assertSame($mouvements, MouvementStock::count(), 'Aucun mouvement de stock lors d’un solde.');
        $trace = $c->historique()->where('action', 'solde')->sole();
        $this->assertSame('Fournisseur en rupture définitive', $trace->motif);
        $this->assertSame(3, $trace->donnees['lignes'][0]['reliquat']);
        $this->assertSame(Commande::ONGLET_CLOTUREES, $c->ongletSuivi());
    }

    public function test_annulation_sans_reception_et_choix_impose_entre_solde_et_annulation(): void
    {
        $validateur = $this->compte(['ValidateurCommande']);
        $rien = $this->commande();
        $partielle = $this->commande([], 4, 2);

        $this->actingAs($validateur)->from('/x')->put(route('commandes.solder', $rien), ['motif_cloture' => 'x'])
            ->assertSessionHas('error', 'Aucune quantité n’a été reçue : annulez la commande au lieu de la solder.');
        $this->actingAs($validateur)->from('/x')->put(route('commandes.annuler', $partielle), ['motif_cloture' => 'x'])
            ->assertSessionHas('error', 'Une partie de la commande a déjà été reçue : soldez la commande au lieu de l’annuler.');

        $this->actingAs($validateur)->put(route('commandes.annuler', $rien), ['motif_cloture' => 'Besoin abandonné'])->assertSessionHas('success');
        $this->assertSame(Commande::STATUT_ANNULEE, $rien->fresh()->statut);
        $this->assertSame('Besoin abandonné', $rien->historique()->where('action', 'annulation')->value('motif'));

        $this->actingAs($validateur)->from('/x')->put(route('commandes.annuler', $rien), ['motif_cloture' => 'encore'])
            ->assertSessionHas('error', 'Cette commande est déjà close.');
    }

    public function test_seul_le_validateur_commande_cloture_et_jamais_une_commande_non_validee_ou_recue(): void
    {
        $c = $this->commande([], 4, 1);
        foreach ([['Gestionnaire'], ['SuperAdmin'], ['Consultant'], ['Admin'], ['Demandeur']] as $roles) {
            $this->actingAs($this->compte($roles))->put(route('commandes.solder', $c), ['motif_cloture' => 'x'])->assertForbidden();
        }
        $validateur = $this->compte(['ValidateurCommande']);
        $nonValidee = $this->commande(['validation' => 0]);
        $this->actingAs($validateur)->from('/x')->put(route('commandes.annuler', $nonValidee), ['motif_cloture' => 'x'])
            ->assertSessionHas('error', 'Seule une commande validée peut être soldée ou annulée.');
        $recue = $this->commande(['livraison' => 1], 4, 4);
        $this->actingAs($validateur)->from('/x')->put(route('commandes.solder', $recue), ['motif_cloture' => 'x'])
            ->assertSessionHas('error', 'Cette commande est entièrement réceptionnée : rien à solder ni à annuler.');
    }

    public function test_aucune_reception_apres_cloture_et_a1_inchangee(): void
    {
        $c = $this->commande([], 4, 1);
        $this->actingAs($this->compte(['ValidateurCommande']))->put(route('commandes.solder', $c), ['motif_cloture' => 'Reliquat abandonné']);
        $gestionnaire = $this->compte(['Gestionnaire']);
        $mouvements = MouvementStock::count();

        $this->actingAs($gestionnaire)->from('/commandes')->put(route('commandes.livrer', $c), ['date_livraison' => now()->toDateString(),
            'quantites' => [$c->articles()->first()->id => 1], 'jeton_reception' => (string) Str::uuid()])
            ->assertSessionHas('error', CommandeController::MESSAGE_RECEPTION_COMMANDE_CLOSE);
        $this->assertSame($mouvements, MouvementStock::count());
        $this->assertFalse(ActionsCommande::pour($gestionnaire, $c->fresh()->load('articles'))['receptionner']);

        // A1 : le Validateur commande et le SuperAdmin ne réceptionnent toujours pas.
        $ouverte = $this->commande();
        foreach ([['ValidateurCommande'], ['SuperAdmin'], ['Consultant']] as $roles) {
            $this->actingAs($this->compte($roles))->put(route('commandes.livrer', $ouverte), ['date_livraison' => now()->toDateString(),
                'quantites' => [$ouverte->articles()->first()->id => 1], 'jeton_reception' => (string) Str::uuid()])->assertForbidden();
        }
    }

    public function test_onglet_cloturees_boutons_et_visibilite_du_consultant(): void
    {
        $validateur = $this->compte(['ValidateurCommande']);
        $soldee = $this->commande([], 4, 1);
        $annulee = $this->commande();
        $this->actingAs($validateur)->put(route('commandes.solder', $soldee), ['motif_cloture' => 'a']);
        $this->actingAs($validateur)->put(route('commandes.annuler', $annulee), ['motif_cloture' => 'b']);

        $page = $this->actingAs($this->compte(['Gestionnaire']))->get(route('commandes.index'))->assertOk();
        $this->assertEqualsCanonicalizing([$soldee->id, $annulee->id], $page->viewData('onglets')['cloturees']->pluck('id')->all());
        $page->assertSee('Clôturées');

        $ouverte = $this->commande([], 4, 1);
        $this->actingAs($validateur)->get(route('commandes.show', $ouverte))->assertOk()->assertSee('data-action="solder"', false)->assertSee('solderCommandeModal');
        $this->actingAs($this->compte(['Gestionnaire']))->get(route('commandes.show', $ouverte))->assertOk()->assertDontSee('data-action="solder"', false);

        $consultant = $this->compte(['Consultant']);
        $vues = $this->actingAs($consultant)->get(route('commandes.index'))->assertOk()->viewData('commandes')->pluck('id')->all();
        $this->assertContains($soldee->id, $vues);
        $this->assertNotContains($annulee->id, $vues);
        $this->actingAs($consultant)->get(route('commandes.show', $annulee))->assertForbidden();
        $this->actingAs($consultant)->put(route('commandes.solder', $ouverte), ['motif_cloture' => 'x'])->assertForbidden();
    }

    public function test_cloture_exige_le_role_et_la_permission_et_aucun_bouton_pour_le_superadmin(): void
    {
        $c = $this->commande([], 4, 1);

        // Permission seule (sans le rôle) : refus.
        $avecPermissionSeule = $this->compte(['Gestionnaire']);
        $avecPermissionSeule->givePermissionTo('valider-commande');
        $this->actingAs($avecPermissionSeule)->put(route('commandes.solder', $c), ['motif_cloture' => 'x'])->assertForbidden();

        // SuperAdmin : ni droit ni bouton de clôture, ni bouton de réception (A1).
        $superAdmin = $this->compte(['SuperAdmin']);
        $actions = ActionsCommande::pour($superAdmin, $c->load('articles'));
        $this->assertFalse($actions[ActionsCommande::SOLDER]);
        $this->assertFalse($actions[ActionsCommande::ANNULER]);
        $this->assertFalse($actions['receptionner']);
        $this->actingAs($superAdmin)->get(route('commandes.show', $c))->assertOk()
            ->assertDontSee('data-action="solder"', false)->assertDontSee('data-action="annuler"', false);

        // Rôle seul (permission retirée au rôle) : refus.
        $validateur = $this->compte(['ValidateurCommande']);
        \Spatie\Permission\Models\Role::findByName('ValidateurCommande')->revokePermissionTo('valider-commande');
        app(\Spatie\Permission\PermissionRegistrar::class)->forgetCachedPermissions();
        $this->actingAs($validateur->fresh())->put(route('commandes.solder', $c), ['motif_cloture' => 'x'])->assertForbidden();
        $this->assertSame('Prête pour validation', $c->fresh()->statut);
    }

    public function test_annulation_sans_mouvement_et_aucune_reception_ensuite(): void
    {
        $c = $this->commande();
        $mouvements = MouvementStock::count();
        $this->actingAs($this->compte(['ValidateurCommande']))->put(route('commandes.annuler', $c), ['motif_cloture' => 'Fournisseur défaillant'])
            ->assertSessionHas('success');
        $this->assertSame($mouvements, MouvementStock::count(), 'Aucun mouvement de stock lors d’une annulation.');

        $gestionnaire = $this->compte(['Gestionnaire']);
        $this->actingAs($gestionnaire)->from('/commandes')->put(route('commandes.livrer', $c), ['date_livraison' => now()->toDateString(),
            'quantites' => [$c->articles()->first()->id => 1], 'jeton_reception' => (string) Str::uuid()])
            ->assertSessionHas('error', CommandeController::MESSAGE_RECEPTION_COMMANDE_CLOSE);
        $this->assertSame($mouvements, MouvementStock::count());
        $this->assertSame([0, 4], [(int) $c->articles()->first()->quantite_livree, (int) $c->articles()->first()->quantite_restante]);
    }

    public function test_compteurs_a_receptionner_excluent_les_commandes_closes(): void
    {
        $c = $this->commande([], 4, 1);
        $avant = \App\Models\Commande::where('archiver', 0)->where('validation', 1)->where('livraison', 0)->whereNotIn('statut', Commande::STATUTS_CLOTURES)->count();
        $this->actingAs($this->compte(['ValidateurCommande']))->put(route('commandes.solder', $c), ['motif_cloture' => 'a']);
        $this->assertSame($avant - 1, \App\Models\Commande::where('archiver', 0)->where('validation', 1)->where('livraison', 0)->whereNotIn('statut', Commande::STATUTS_CLOTURES)->count());
    }

    public function test_archivage_motive_d_une_commande_non_validee(): void
    {
        $c = $this->commande(['validation' => 0, 'statut' => 'En préparation']);
        $superAdmin = $this->compte(['SuperAdmin']);

        $this->actingAs($superAdmin)->from('/commandes')->delete(route('commandes.destroy', $c), ['motif_archivage' => ''])
            ->assertSessionHas('error', 'Le motif de l’archivage est obligatoire.');
        $this->assertSame(0, (int) $c->fresh()->archiver);

        $this->actingAs($superAdmin)->delete(route('commandes.destroy', $c), ['motif_archivage' => 'Commande saisie en double'])->assertRedirect(route('commandes.index'));
        $this->assertSame(1, (int) $c->fresh()->archiver);
        $this->assertSame('Commande saisie en double', $c->historique()->where('action', 'archivage')->value('motif'));

        $validee = $this->commande();
        $this->actingAs($superAdmin)->from('/commandes')->delete(route('commandes.destroy', $validee), ['motif_archivage' => 'x'])
            ->assertSessionHas('error', 'Impossible de supprimer une commande validée');
    }
}
