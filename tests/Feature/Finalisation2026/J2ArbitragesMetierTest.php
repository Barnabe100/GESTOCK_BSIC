<?php

namespace Tests\Feature\Finalisation2026;

use App\Commandes\LignesCommande;
use App\Demandes\JournalDemandes;
use App\Models\Agence;
use App\Models\Article;
use App\Models\ArticleCommande;
use App\Models\ArticleDemande;
use App\Models\Commande;
use App\Models\Demande;
use App\Models\Departement;
use App\Models\Fournisseur;
use App\Models\HistoriqueDemande;
use App\Models\MouvementStock;
use App\Models\Service;
use App\Models\User;
use App\Organisation\RattachementCompte;
use Database\Seeders\RolesAndPermissionsSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Tests\Support\EtatStockHistorique;
use Tests\TestCase;

/**
 * Arbitrages métier appliqués après la refonte des formulaires :
 * 1. libellé, facture proforma et montant global obligatoires à la création
 *    d'une commande (le montant reste un plafond saisi, jamais calculé) ;
 * 2. agence obligatoire et rattachement cohérent des utilisateurs (formulaire
 *    et import), exceptions existantes conservées ;
 * 3. articles archivés refusés dans une nouvelle ligne de commande ; article
 *    sans prix enregistré accepté avec un prix unitaire saisi ;
 * 4. journal des modifications d'en-tête d'une demande soumise ;
 * 5. demande enregistrable sans article, soumission exigeant un article.
 */
class J2ArbitragesMetierTest extends TestCase
{
    use RefreshDatabase;

    private Agence $agence;

    private User $admin;

    private User $demandeur;

    private User $superieur;

    private User $gestionnaire;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed(RolesAndPermissionsSeeder::class);
        $this->agence = Agence::factory()->create();
        $this->admin = $this->compte(['Admin']);
        $this->demandeur = $this->compte(['Demandeur']);
        $this->superieur = $this->compte(['Demandeur', 'Superieur'], ['superieur' => 1]);
        $this->gestionnaire = $this->compte(['Demandeur', 'Gestionnaire']);
    }

    private function compte(array $roles, array $attr = []): User
    {
        $u = User::factory()->create($attr + ['agence_id' => $this->agence->id]);
        $u->assignRole($roles);

        return $u;
    }

    private function article(?float $prix = 100, array $attr = []): Article
    {
        $article = EtatStockHistorique::fabrique(['stock_disponible' => 20, 'stock_initial' => 20, 'parametre_le' => now()] + $attr);
        DB::table('articles')->where('id', $article->id)->update(['prix_unitaire' => $prix]);

        return $article->fresh();
    }

    private function enteteCommande(array $attr = []): array
    {
        return array_merge([
            'numero_bon_commande' => 'BC-'.Str::random(8), 'num_facture_proforma' => 'PF-1', 'date' => now()->toDateString(),
            'libelle' => 'Fournitures', 'montant' => '1000', 'fournisseur_id' => Fournisseur::factory()->create()->id,
        ], $attr);
    }

    private function formulaireUtilisateur(array $attr = []): array
    {
        return $attr + ['name' => 'NOUVEAU', 'prenom' => 'Compte', 'email' => Str::random(8).'@ex.test',
            'password' => 'Provisoire#2026', 'password_confirmation' => 'Provisoire#2026'];
    }

    // ================= 1. Champs obligatoires des commandes =================

    public function test_commande_libelle_proforma_et_montant_obligatoires_a_la_creation(): void
    {
        $this->actingAs($this->gestionnaire)->from(route('commandes.create'))
            ->post(route('commandes.store'), $this->enteteCommande(['libelle' => '', 'num_facture_proforma' => '', 'montant' => '']))
            ->assertRedirect(route('commandes.create'))
            ->assertSessionHasErrors([
                'libelle' => 'Le libellé de la commande est obligatoire.',
                'num_facture_proforma' => 'Le numéro de la facture proforma est obligatoire.',
                'montant' => 'Le montant global de la commande est obligatoire.',
            ]);
        $this->assertSame(0, Commande::count());

        // Champs absents de la requête : même refus.
        $entete = $this->enteteCommande();
        unset($entete['libelle'], $entete['num_facture_proforma'], $entete['montant']);
        $this->actingAs($this->gestionnaire)->from(route('commandes.create'))->post(route('commandes.store'), $entete)
            ->assertSessionHasErrors(['libelle', 'num_facture_proforma', 'montant']);
        $this->assertSame(0, Commande::count());

        // Navigateur : les mêmes champs sont obligatoires, avec la marque commune.
        $html = $this->actingAs($this->gestionnaire)->get(route('commandes.create'))->assertOk()->getContent();
        foreach (['libelle', 'num_facture_proforma', 'montant', 'numero_bon_commande', 'date_commande', 'fournisseur_id'] as $id) {
            $this->assertMatchesRegularExpression('#<(input|select)[^>]*id="'.$id.'"[^>]*\brequired\b#s', $html, $id);
            $this->assertMatchesRegularExpression('#<label for="'.$id.'" class="form-label">[^<]*<span class="marque-requis"#s', $html, $id);
        }
    }

    public function test_commande_montant_global_reste_le_plafond_saisi(): void
    {
        $a = $this->article(100);
        $entete = $this->enteteCommande(['montant' => '800']);
        $this->actingAs($this->gestionnaire)->post(route('commandes.store'), $entete + ['lignes' => [
            ['article_id' => $a->id, 'quantite' => 3, 'prix_unitaire' => '100'],
        ]])->assertSessionHasNoErrors();

        $commande = Commande::where('numero_bon_commande', $entete['numero_bon_commande'])->sole();
        $this->assertSame(800.0, (float) $commande->montant, 'Montant global saisi, jamais le total des lignes (300).');
        $this->assertSame([$entete['libelle'], $entete['num_facture_proforma']], [$commande->libelle, $commande->num_facture_proforma]);
    }

    // ================= 2. Rattachement des utilisateurs =================

    public function test_agence_obligatoire_a_la_creation_et_rattachement_coherent(): void
    {
        $d1 = Departement::factory()->create(['agence_id' => $this->agence->id]);
        $autreAgence = Agence::factory()->create();
        $dAutre = Departement::factory()->create(['agence_id' => $autreAgence->id]);
        $s1 = Service::factory()->create(['departement_id' => $d1->id]);
        $sAutre = Service::factory()->create(['departement_id' => $dAutre->id]);
        $avant = User::count();

        $this->actingAs($this->admin)->from(route('users.create'))->post(route('users.store'), $this->formulaireUtilisateur())
            ->assertRedirect(route('users.create'))
            ->assertSessionHasErrors(['agence_id' => RattachementCompte::MESSAGE_AGENCE_OBLIGATOIRE]);
        $this->actingAs($this->admin)->from(route('users.create'))->post(route('users.store'), $this->formulaireUtilisateur(['agence_id' => '', 'departement_id' => $d1->id]))
            ->assertSessionHasErrors('agence_id');
        $this->actingAs($this->admin)->from(route('users.create'))->post(route('users.store'), $this->formulaireUtilisateur(['agence_id' => $this->agence->id, 'departement_id' => $dAutre->id]))
            ->assertSessionHasErrors(['departement_id' => 'Le département sélectionné n’appartient pas à l’agence sélectionnée.']);
        $this->actingAs($this->admin)->from(route('users.create'))->post(route('users.store'), $this->formulaireUtilisateur(['agence_id' => $this->agence->id, 'departement_id' => $d1->id, 'service_id' => $sAutre->id]))
            ->assertSessionHasErrors(['service_id' => 'Le service sélectionné n’appartient pas au département sélectionné.']);
        $this->assertSame($avant, User::count(), 'Aucun compte créé.');

        $this->actingAs($this->admin)->post(route('users.store'), $this->formulaireUtilisateur(['email' => 'coherent@ex.test', 'agence_id' => $this->agence->id, 'departement_id' => $d1->id, 'service_id' => $s1->id]))
            ->assertSessionHasNoErrors()->assertRedirect(route('users.index'));
        $u = User::where('email', 'coherent@ex.test')->sole();
        $this->assertSame([$this->agence->id, $d1->id, $s1->id], [(int) $u->agence_id, (int) $u->departement_id, (int) $u->service_id]);

        // Écran : agence marquée obligatoire.
        $html = $this->actingAs($this->admin)->get(route('users.create'))->getContent();
        $this->assertMatchesRegularExpression('#<label for="agence_id" class="form-label">\s*Agence\s*<span class="marque-requis"#', $html);
    }

    public function test_agence_obligatoire_en_modification_sans_rattachement_incoherent(): void
    {
        $cible = $this->compte(['Demandeur']);
        $base = ['name' => $cible->name, 'prenom' => $cible->prenom, 'email' => $cible->email];

        $this->actingAs($this->admin)->from('/x')->put(route('users.update', $cible), $base + ['agence_id' => '', 'departement_id' => '', 'service_id' => ''])
            ->assertSessionHasErrors(['agence_id' => RattachementCompte::MESSAGE_AGENCE_OBLIGATOIRE]);
        $this->assertSame($this->agence->id, (int) $cible->fresh()->agence_id, 'Agence conservée.');

        $dAutre = Departement::factory()->create(['agence_id' => Agence::factory()->create()->id]);
        $this->actingAs($this->admin)->from('/x')->put(route('users.update', $cible), $base + ['agence_id' => $this->agence->id, 'departement_id' => $dAutre->id, 'service_id' => ''])
            ->assertSessionHasErrors('departement_id');
        $this->assertNull($cible->fresh()->departement_id);

        // Compte ancien sans agence : l'agence doit être renseignée pour enregistrer la fiche.
        $ancien = $this->compte(['Demandeur'], ['agence_id' => null]);
        $this->actingAs($this->admin)->from('/x')->put(route('users.update', $ancien), ['name' => 'Ancien', 'prenom' => $ancien->prenom, 'email' => $ancien->email])
            ->assertSessionHasErrors('agence_id');
        $this->assertNotSame('Ancien', $ancien->fresh()->name);
        $this->actingAs($this->admin)->put(route('users.update', $ancien), ['name' => 'Ancien', 'prenom' => $ancien->prenom, 'email' => $ancien->email, 'agence_id' => $this->agence->id])
            ->assertSessionHasNoErrors();
        $this->assertSame(['Ancien', $this->agence->id], [$ancien->fresh()->name, (int) $ancien->fresh()->agence_id]);

        // Écran de modification : agence obligatoire (navigateur et marque).
        $html = $this->actingAs($this->admin)->get(route('users.edit', $cible))->getContent();
        $this->assertMatchesRegularExpression('#<select id="agence_id"[^>]*\brequired\b#s', $html);
    }

    public function test_exceptions_existantes_comptes_techniques_et_d_installation(): void
    {
        config(['gestok.comptes_techniques' => ['robot@ex.test']]);

        $this->actingAs($this->admin)->post(route('users.store'), $this->formulaireUtilisateur(['email' => 'robot@ex.test']))
            ->assertSessionHasNoErrors()->assertRedirect(route('users.index'));
        $robot = User::where('email', 'robot@ex.test')->sole();
        $this->assertNull($robot->agence_id);

        // Modification d'un compte d'installation sans agence : permise, sans marque obligatoire.
        $installation = $this->compte(['Demandeur'], ['email' => 'admin@test.com', 'agence_id' => null]);
        $this->actingAs($this->admin)->put(route('users.update', $installation), ['name' => 'Installation', 'prenom' => 'X', 'email' => 'admin@test.com', 'agence_id' => ''])
            ->assertSessionHasNoErrors();
        $this->assertSame('Installation', $installation->fresh()->name);
        $html = $this->actingAs($this->admin)->get(route('users.edit', $installation))->getContent();
        $this->assertDoesNotMatchRegularExpression('#<select id="agence_id"[^>]*\brequired\b#s', $html);
        $this->assertStringContainsString('le rattachement est facultatif', $html);
    }

    public function test_import_agence_obligatoire_et_rattachement_coherent(): void
    {
        config(['gestok.mot_de_passe_initial' => 'Initial#Arbitrage2026', 'gestok.comptes_techniques' => ['tech@ex.test']]);
        $d1 = Departement::factory()->create(['agence_id' => $this->agence->id]);
        $dAutre = Departement::factory()->create(['agence_id' => Agence::factory()->create()->id]);
        $entete = "name,prenom,email,agence_id,departement_id,service_id,superieur,roles\n";
        $fichier = fn (string $lignes) => ['file' => UploadedFile::fake()->createWithContent('u.csv', $entete.$lignes)];
        $avant = User::count();

        $this->actingAs($this->admin)->from('/users-import')->post(route('users.import'), $fichier("A,A,a@ex.test,,,,0,\n"))
            ->assertSessionHasErrors(['import' => 'Ligne 2 : la cellule « agence_id » est obligatoire.']);
        $this->actingAs($this->admin)->from('/users-import')->post(route('users.import'), $fichier("B,B,b@ex.test,{$this->agence->id},{$dAutre->id},,0,\n"))
            ->assertSessionHasErrors(['import' => 'Ligne 2 : Le département sélectionné n’appartient pas à l’agence sélectionnée.']);
        $this->assertSame($avant, User::count(), 'Import tout ou rien : aucun compte créé.');

        $this->actingAs($this->admin)->post(route('users.import'), $fichier("C,C,c@ex.test,{$this->agence->id},{$d1->id},,0,\nT,T,tech@ex.test,,,,0,\n"))
            ->assertRedirect(route('users.index'));
        $this->assertSame([$this->agence->id, $d1->id], [(int) User::where('email', 'c@ex.test')->value('agence_id'), (int) User::where('email', 'c@ex.test')->value('departement_id')]);
        $this->assertNull(User::where('email', 'tech@ex.test')->value('agence_id'), 'Compte technique déclaré : exception conservée.');
    }

    // ================= 3. Articles des commandes =================

    public function test_article_archive_refuse_dans_une_nouvelle_ligne(): void
    {
        $archive = $this->article(100, ['archiver' => 1]);

        // Page unique de création.
        $this->actingAs($this->gestionnaire)->from(route('commandes.create'))->post(route('commandes.store'), $this->enteteCommande() + ['lignes' => [
            ['article_id' => $archive->id, 'quantite' => 1, 'prix_unitaire' => '100'],
        ]])->assertSessionHasErrors(['lignes.0.article_id' => LignesCommande::MESSAGE_ARTICLE_ARCHIVE]);
        $this->assertSame(0, Commande::count());

        // Ajout ligne par ligne depuis le détail.
        $c = Commande::forceCreate($this->enteteCommande() + ['statut' => Commande::STATUT_PREPARATION, 'validation' => 0, 'livraison' => 0, 'archiver' => 0]);
        $this->actingAs($this->gestionnaire)->from(route('commandes.show', $c))->post(route('article_commande.store'), [
            'commande_id' => $c->ulid, 'article_id' => $archive->id, 'quantite' => 1, 'prix_unitaire' => 10,
        ])->assertSessionHas('error', LignesCommande::MESSAGE_ARTICLE_ARCHIVE);
        $this->assertSame(0, ArticleCommande::count());

        // Les listes de l'écran ne proposent pas l'article archivé.
        $this->assertStringNotContainsString('value="'.$archive->id.'" data-prix', $this->actingAs($this->gestionnaire)->get(route('commandes.create'))->getContent());
        $this->assertStringNotContainsString('<option value="'.$archive->id.'" data-prix', $this->actingAs($this->gestionnaire)->get(route('commandes.show', $c))->getContent());
    }

    public function test_ligne_existante_dont_l_article_a_ete_archive_reste_modifiable(): void
    {
        $a = $this->article(100);
        $c = Commande::forceCreate($this->enteteCommande() + ['statut' => Commande::STATUT_PREPARATION, 'validation' => 0, 'livraison' => 0, 'archiver' => 0]);
        ArticleCommande::create(['commande_id' => $c->id, 'article_id' => $a->id, 'quantite' => 2, 'prix_unitaire' => 100, 'quantite_livree' => 0, 'quantite_restante' => 2]);
        $a->forceFill(['archiver' => 1])->saveQuietly();

        $this->actingAs($this->gestionnaire)->put(route('commandes.update', $c), $this->enteteCommande(['numero_bon_commande' => $c->numero_bon_commande]) + [
            'avec_lignes' => 1, 'lignes' => [['article_id' => $a->id, 'quantite' => 3, 'prix_unitaire' => '90']],
        ])->assertSessionHasNoErrors();
        $this->assertSame([3, 90.0], [(int) $c->articles()->first()->quantite, (float) $c->articles()->first()->prix_unitaire]);
    }

    public function test_article_sans_prix_enregistre_prix_saisi_obligatoire_et_modifiable(): void
    {
        $sansPrix = $this->article(null);
        $avecPrix = $this->article(250);
        $this->assertNull($sansPrix->prix_unitaire);

        // Proposé dans les listes (création et détail), sans prix pré-rempli.
        $html = $this->actingAs($this->gestionnaire)->get(route('commandes.create'))->getContent();
        $this->assertStringContainsString('<option value="'.$sansPrix->id.'" data-prix=""', $html);
        $this->assertStringContainsString('data-aide-prix', $html);

        // Sans prix fourni : refus.
        $this->actingAs($this->gestionnaire)->from(route('commandes.create'))->post(route('commandes.store'), $this->enteteCommande() + ['lignes' => [
            ['article_id' => $sansPrix->id, 'quantite' => 2, 'prix_unitaire' => ''],
        ]])->assertSessionHasErrors(['lignes.0.prix_unitaire' => 'Le prix unitaire est obligatoire.']);
        $this->actingAs($this->gestionnaire)->from(route('commandes.create'))->post(route('commandes.store'), $this->enteteCommande() + ['lignes' => [
            ['article_id' => $sansPrix->id, 'quantite' => 2, 'prix_unitaire' => 'abc'],
        ]])->assertSessionHasErrors(['lignes.0.prix_unitaire' => 'Le prix unitaire doit être un nombre.']);
        $this->assertSame(0, Commande::count());

        // Prix saisi : accepté ; le prix d'un article qui en a un reste modifiable.
        $entete = $this->enteteCommande(['montant' => '1000']);
        $this->actingAs($this->gestionnaire)->post(route('commandes.store'), $entete + ['lignes' => [
            ['article_id' => $sansPrix->id, 'quantite' => 2, 'prix_unitaire' => '75.50'],
            ['article_id' => $avecPrix->id, 'quantite' => 1, 'prix_unitaire' => '200'],
        ]])->assertSessionHasNoErrors();
        $commande = Commande::where('numero_bon_commande', $entete['numero_bon_commande'])->sole();
        $prix = ArticleCommande::where('commande_id', $commande->id)->pluck('prix_unitaire', 'article_id')->map(fn ($p) => (float) $p)->all();
        $this->assertSame([$sansPrix->id => 75.5, $avecPrix->id => 200.0], $prix);
        $this->assertNull($sansPrix->fresh()->prix_unitaire, 'Le prix de l’article n’est pas modifié par la commande.');

        // Ajout ligne par ligne : article sans prix accepté avec un prix saisi, refusé sans prix.
        $c = Commande::forceCreate($this->enteteCommande() + ['statut' => Commande::STATUT_PREPARATION, 'validation' => 0, 'livraison' => 0, 'archiver' => 0]);
        $this->assertStringContainsString('<option value="'.$sansPrix->id.'" data-prix=""', $this->actingAs($this->gestionnaire)->get(route('commandes.show', $c))->getContent());
        $this->actingAs($this->gestionnaire)->from(route('commandes.show', $c))->post(route('article_commande.store'), [
            'commande_id' => $c->ulid, 'article_id' => $sansPrix->id, 'quantite' => 1,
        ])->assertSessionHasErrors('prix_unitaire');
        $this->actingAs($this->gestionnaire)->from(route('commandes.show', $c))->post(route('article_commande.store'), [
            'commande_id' => $c->ulid, 'article_id' => $sansPrix->id, 'quantite' => 1, 'prix_unitaire' => 40,
        ])->assertSessionHas('success');
        $this->assertSame(40.0, (float) ArticleCommande::where('commande_id', $c->id)->value('prix_unitaire'));
        $this->assertSame(0, MouvementStock::where('article_id', $sansPrix->id)->count(), 'Aucun mouvement de stock.');
    }

    // ================= 4. Journal de l'en-tête d'une demande soumise =================

    private function demande(string $statut, array $attr = []): Demande
    {
        $d = Demande::factory()->create(array_merge(['user_id' => $this->demandeur->id, 'superieur_id' => $this->superieur->id,
            'statut' => $statut, 'objet' => 'Objet initial', 'description' => 'Description initiale'], $attr));
        ArticleDemande::factory()->create(['demande_id' => $d->id, 'article_id' => $this->article()->id, 'quantite' => 2]);

        return $d->fresh();
    }

    public function test_modification_de_l_en_tete_d_une_demande_soumise_journalisee(): void
    {
        $d = $this->demande('En attente supérieur');
        $this->travelTo(now()->setTime(10, 15));

        $this->actingAs($this->demandeur)->put(route('demandes.update', $d), ['objet' => 'Objet corrigé', 'description' => 'Description initiale'])
            ->assertSessionHasNoErrors();

        $evenement = HistoriqueDemande::where('demande_id', $d->id)->where('action', JournalDemandes::MODIFICATION_ENTETE)->sole();
        $this->assertSame((int) $this->demandeur->id, (int) $evenement->effectue_par, 'Identité de l’auteur.');
        $this->assertSame(trim($this->demandeur->prenom.' '.$this->demandeur->name), $evenement->auteur);
        $this->assertSame(now()->format('Y-m-d H:i'), $evenement->created_at->format('Y-m-d H:i'), 'Date et heure.');
        // assertEquals : MySQL 8 réordonne les clés d'un objet JSON (contenu identique).
        $this->assertEquals([['champ' => 'objet', 'libelle' => 'Objet', 'avant' => 'Objet initial', 'apres' => 'Objet corrigé']], $evenement->donnees['champs']);
        $this->assertSame(['En attente supérieur', 'En attente supérieur'], [$evenement->statut_avant, $evenement->statut_apres], 'Circuit inchangé.');
        $this->assertSame('demandeur', $evenement->etape);

        // Deux champs modifiés : un événement, deux champs.
        $this->actingAs($this->demandeur)->put(route('demandes.update', $d), ['objet' => 'Objet final', 'description' => ''])->assertSessionHasNoErrors();
        $dernier = HistoriqueDemande::where('demande_id', $d->id)->where('action', JournalDemandes::MODIFICATION_ENTETE)->orderByDesc('id')->first();
        $this->assertSame(['objet', 'description'], array_column($dernier->donnees['champs'], 'champ'));
        $this->assertSame([null, 'Description initiale'], [$dernier->donnees['champs'][1]['apres'], $dernier->donnees['champs'][1]['avant']]);

        // Aucun changement : aucun événement.
        $this->actingAs($this->demandeur)->put(route('demandes.update', $d), ['objet' => 'Objet final', 'description' => ''])->assertSessionHasNoErrors();
        $this->assertSame(2, HistoriqueDemande::where('demande_id', $d->id)->where('action', JournalDemandes::MODIFICATION_ENTETE)->count());

        // Visible dans l'historique de la demande.
        $html = $this->actingAs($this->demandeur)->get(route('demandes.show', $d))->getContent();
        $this->assertStringContainsString('Modification de l’en-tête après soumission', $html);
        $this->assertMatchesRegularExpression('#Objet :\s*« Objet corrigé »\s*→ « Objet final »#u', $html);
    }

    public function test_en_preparation_rien_n_est_journalise_et_droits_inchanges(): void
    {
        $brouillon = $this->demande('En préparation');
        $this->actingAs($this->demandeur)->put(route('demandes.update', $brouillon), ['objet' => 'Brouillon modifié'])->assertSessionHasNoErrors();
        $this->assertSame(0, HistoriqueDemande::where('demande_id', $brouillon->id)->where('action', JournalDemandes::MODIFICATION_ENTETE)->count());

        // Droits inchangés : ni un tiers (même SuperAdmin), ni après la validation du supérieur.
        $soumise = $this->demande('En attente supérieur');
        $superAdmin = $this->compte(['Demandeur', 'SuperAdmin']);
        $this->actingAs($superAdmin)->put(route('demandes.update', $soumise), ['objet' => 'Intrus'])->assertForbidden();
        $validee = $this->demande('En attente gestionnaire', ['validation_superieur' => 1]);
        $this->actingAs($this->demandeur)->put(route('demandes.update', $validee), ['objet' => 'Trop tard'])->assertForbidden();
        $this->assertSame(0, HistoriqueDemande::where('action', JournalDemandes::MODIFICATION_ENTETE)->count());
        $this->assertSame('Objet initial', $soumise->fresh()->objet);
    }

    public function test_journal_d_en_tete_annule_avec_la_modification(): void
    {
        $d = $this->demande('En attente supérieur');
        HistoriqueDemande::creating(function (HistoriqueDemande $h) {
            if ($h->action === JournalDemandes::MODIFICATION_ENTETE) {
                throw new \RuntimeException('Échec simulé du journal');
            }
        });

        $this->withoutExceptionHandling();
        try {
            $this->actingAs($this->demandeur)->put(route('demandes.update', $d), ['objet' => 'Jamais enregistré']);
            $this->fail('Exception attendue');
        } catch (\RuntimeException) {
        }
        $this->assertSame('Objet initial', $d->fresh()->objet, 'Modification et journal dans la même transaction.');
    }

    // ================= 5. Demandes sans article =================

    public function test_demande_enregistrable_sans_article_mais_soumission_exige_un_article(): void
    {
        $this->actingAs($this->demandeur)->post(route('demandes.store'), ['objet' => 'Sans article'])
            ->assertSessionHasNoErrors()->assertRedirect(route('mes.demandes'));
        $d = Demande::where('objet', 'Sans article')->sole();
        $this->assertSame('En préparation', $d->statut);

        $this->actingAs($this->demandeur)->from(route('demandes.show', $d))->put(route('demandes.soumettre', $d))
            ->assertSessionHas('error', 'Veuillez ajouter au moins un article avant de soumettre la demande.');
        $this->assertSame('En préparation', $d->fresh()->statut);
        $this->assertSame(0, HistoriqueDemande::where('demande_id', $d->id)->where('action', JournalDemandes::SOUMISSION)->count());

        ArticleDemande::factory()->create(['demande_id' => $d->id, 'article_id' => $this->article()->id, 'quantite' => 1]);
        $this->actingAs($this->demandeur)->from(route('demandes.show', $d))->put(route('demandes.soumettre', $d))->assertSessionHas('success');
        $this->assertSame('En attente supérieur', $d->fresh()->statut);
    }
}
