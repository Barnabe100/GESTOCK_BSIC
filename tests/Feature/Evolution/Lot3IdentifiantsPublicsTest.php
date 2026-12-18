<?php

namespace Tests\Feature\Evolution;

use App\Demandes\NumerotationDemandes;
use App\Models\Agence;
use App\Models\Article;
use App\Models\ArticleDemande;
use App\Models\ArticleCommande;
use App\Models\Commande;
use App\Models\Demande;
use App\Models\Fournisseur;
use App\Models\InterimValidation;
use App\Models\User;
use Database\Seeders\RolesAndPermissionsSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Tests\TestCase;
use Tests\Support\EtatStockHistorique;

/**
 * Évolution du module Demandes, lot 3 (D11 à D16) : identifiants publics ULID,
 * dans l'ordre imposé : remplacements temporaires, demandes, commandes,
 * utilisateurs. Les clés primaires numériques restent les clés internes.
 */
class Lot3IdentifiantsPublicsTest extends TestCase
{
    use RefreshDatabase;

    protected Agence $agence;

    protected User $admin;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed(RolesAndPermissionsSeeder::class);
        $this->agence = Agence::factory()->create();
        $this->admin = $this->compte(['Admin', 'Demandeur']);
    }

    protected function compte(string|array $roles, array $attr = [], ?Agence $agence = null): User
    {
        $u = User::factory()->create(array_merge(['agence_id' => ($agence ?? $this->agence)->id], $attr));
        $u->assignRole($roles);

        return $u;
    }

    protected function assertUlid(?string $valeur): void
    {
        $this->assertNotNull($valeur);
        $this->assertTrue(Str::isUlid($valeur), "ULID attendu : {$valeur}");
        $this->assertSame(strtolower($valeur), $valeur, 'ULID en minuscules.');
    }

    // ================= Module 1 : remplacements temporaires =================

    private function interim(): InterimValidation
    {
        $remplacant = $this->compte(['Demandeur', 'Superieur'], ['superieur' => 1], Agence::factory()->create());

        return InterimValidation::create(['entite_type' => 'agence', 'entite_id' => $this->agence->id, 'user_id' => $remplacant->id,
            'debut_le' => now()->subDay(), 'fin_le' => now()->addMonth(), 'motif' => 'Congé', 'designe_par' => $this->admin->id]);
    }

    public function test_31_32_interims_ulid_unique_stable_et_cle_interne_inchangee(): void
    {
        $a = $this->interim();
        $b = $this->interim();
        $this->assertUlid($a->ulid);
        $this->assertNotSame($a->ulid, $b->ulid);
        $this->assertIsInt($a->getKey());
        $this->assertTrue($a->getIncrementing(), 'La clé primaire numérique reste auto-incrémentée.');

        $ulid = $a->ulid;
        $a->update(['motif' => 'Mission']);
        $this->assertSame($ulid, $a->fresh()->ulid, 'L’ULID ne change jamais.');
        $this->assertSame((int) $a->remplacant->id, (int) $a->user_id, 'Relations internes inchangées.');
    }

    public function test_35_interims_nouvelles_url_et_refus(): void
    {
        $i = $this->interim();
        $url = route('interims.revoquer', $i);
        $this->assertStringEndsWith("/interims-validation/{$i->ulid}/revoquer", $url);

        $page = $this->actingAs($this->admin)->get(route('interims.index'))->assertOk()->getContent();
        $this->assertStringContainsString($url, $page);
        $this->assertStringNotContainsString("/interims-validation/{$i->id}/revoquer", $page);

        // Ancien identifiant numérique sur une action : 404, rien n'est révoqué.
        $this->actingAs($this->admin)->patch("/interims-validation/{$i->id}/revoquer")->assertNotFound();
        $this->assertNull($i->fresh()->revoque_le);

        // ULID valide mais compte non autorisé : 403 (le ULID n'autorise rien).
        $this->actingAs($this->compte('Demandeur'))->patch($url)->assertForbidden();
        $this->assertNull($i->fresh()->revoque_le);

        // ULID inexistant : 404.
        $this->actingAs($this->admin)->patch(route('interims.revoquer', strtolower((string) Str::ulid())))->assertNotFound();

        $this->actingAs($this->admin)->patch($url)->assertRedirect(route('interims.index'));
        $this->assertNotNull($i->fresh()->revoque_le);
    }

    public function test_45_ulid_obligatoire_en_base(): void
    {
        // Ligne insérée sans passer par le modèle (comme une donnée antérieure à
        // la migration) : la contrainte NOT NULL l'interdit désormais.
        $this->expectException(\Illuminate\Database\QueryException::class);
        DB::table('interims_validation')->insert(['entite_type' => 'agence', 'entite_id' => 1, 'user_id' => $this->admin->id,
            'debut_le' => now(), 'fin_le' => now()]);
    }

    // ================= Module 2 : demandes =================

    private function demandeDe(User $proprietaire, array $attr = []): Demande
    {
        $d = Demande::factory()->create(array_merge(['user_id' => $proprietaire->id, 'statut' => 'En préparation'], $attr));
        ArticleDemande::factory()->create(['demande_id' => $d->id, 'article_id' => EtatStockHistorique::fabrique(['stock_disponible' => 50])->id, 'quantite' => 2]);

        return $d->fresh();
    }

    public function test_31_32_33_demandes_ulid_et_numero_metier(): void
    {
        $demandeur = $this->compte('Demandeur');
        $a = $this->demandeDe($demandeur);
        $b = $this->demandeDe($demandeur);

        $this->assertUlid($a->ulid);
        $this->assertUlid($a->articles()->first()->ulid);
        $this->assertNotSame($a->ulid, $b->ulid);
        $this->assertMatchesRegularExpression('/^DEM-'.now()->format('Y').'-\d{6}$/', $a->numero);
        $this->assertTrue(NumerotationDemandes::estValide($b->numero));
        $this->assertSame((int) substr($a->numero, -6) + 1, (int) substr($b->numero, -6), 'Séquence annuelle.');
        $this->assertNotSame($a->numero, $a->ulid);

        // Stabilité : ni l'ULID ni le numéro ne changent au fil du circuit.
        [$ulid, $numero] = [$a->ulid, $a->numero];
        $a->update(['statut' => 'En attente supérieur', 'objet' => 'Modifié']);
        $this->assertSame([$ulid, $numero], [$a->fresh()->ulid, $a->fresh()->numero]);

        // Le numéro est immuable et unique en base.
        $a->update(['numero' => 'DEM-2026-999999']);
        $this->assertSame($numero, $a->fresh()->numero, 'Le numéro n’est pas assignable en masse.');
        try {
            $a->forceFill(['numero' => 'DEM-2026-999999'])->save();
            $this->fail('Le numéro aurait dû être refusé.');
        } catch (\LogicException $e) {
            $this->assertSame($numero, $a->fresh()->numero);
        }
        $this->expectException(\Illuminate\Database\QueryException::class);
        DB::table('demandes')->where('id', $b->id)->update(['numero' => $numero]);
    }

    public function test_33_numero_de_l_annee_de_creation_avec_compteur_annuel(): void
    {
        $demandeur = $this->compte('Demandeur');
        \Illuminate\Support\Carbon::setTestNow('2027-01-02 10:00:00');
        $d = $this->demandeDe($demandeur);
        \Illuminate\Support\Carbon::setTestNow();
        $this->assertSame('DEM-2027-000001', $d->numero);
    }

    public function test_36_41_45_nouvelles_url_des_demandes_et_acces_directs(): void
    {
        $demandeur = $this->compte('Demandeur');
        $d = $this->demandeDe($demandeur);
        $ligne = $d->articles()->first();

        $this->assertStringEndsWith("/demandes/{$d->ulid}", route('demandes.show', $d));
        $page = $this->actingAs($demandeur)->get(route('demandes.show', $d))->assertOk()->getContent();
        $this->assertStringContainsString($d->numero, $page, 'Numéro métier affiché sur la fiche.');
        $this->assertStringContainsString(route('article-demandes.update', $ligne), $page);
        $this->assertStringContainsString(route('demandes.soumettre', $d), $page);
        $this->assertStringContainsString('name="demande_id" value="'.$d->ulid.'"', $page);
        $this->assertDoesNotMatchRegularExpression('#/demandes/'.$d->id.'(["/?]|$)#', $page, 'Aucune URL numérique de la demande.');
        $this->assertDoesNotMatchRegularExpression('#/article-demandes?/'.$ligne->id.'["/]#', $page);

        $liste = $this->actingAs($demandeur)->get(route('mes.demandes'))->getContent();
        $this->assertStringContainsString(route('demandes.show', $d), $liste);

        // Accès direct par ULID hors périmètre : 403, sans fuite.
        $etranger = $this->compte('Demandeur', [], Agence::factory()->create());
        $r = $this->actingAs($etranger)->get(route('demandes.show', $d));
        $r->assertForbidden();
        $this->assertStringNotContainsString($d->numero, $r->getContent());
        $this->actingAs($etranger)->put(route('demandes.soumettre', $d))->assertForbidden();
        $this->actingAs($etranger)->delete(route('article_demande.destroy', $ligne))->assertForbidden();

        // ULID inconnu ou mal formé : 404.
        $this->actingAs($demandeur)->get('/demandes/'.strtolower((string) Str::ulid()))->assertNotFound();
        $this->actingAs($demandeur)->get('/demandes/abc')->assertNotFound();

        // Formulaire d'ajout avec l'ULID : la ligne est rattachée par clé interne.
        $this->actingAs($demandeur)->from('/x')->post(route('article_demande.store'),
            ['demande_id' => $d->ulid, 'article_id' => Article::factory()->create()->id, 'quantite' => 1])->assertSessionHas('success');
        $this->assertSame(2, ArticleDemande::where('demande_id', $d->id)->count(), '45 : clés étrangères internes cohérentes.');
        $this->assertSame([$d->id], ArticleDemande::where('demande_id', $d->id)->pluck('demande_id')->unique()->values()->all());
    }

    public function test_39_40_44_anciennes_url_numeriques_des_demandes(): void
    {
        $demandeur = $this->compte('Demandeur');
        $d = $this->demandeDe($demandeur);

        // Consultation autorisée : 302 vers l'URL canonique, qui répond sans boucle.
        $this->actingAs($demandeur)->get("/demandes/{$d->id}")->assertStatus(302)->assertRedirect(route('demandes.show', $d));
        $this->actingAs($demandeur)->get("/demandes/{$d->id}/edit")->assertStatus(302)->assertRedirect(route('demandes.edit', $d));
        $this->actingAs($demandeur)->get(route('demandes.show', $d))->assertOk();
        $this->actingAs($demandeur)->get('/demandes/'.strtoupper($d->ulid))->assertRedirect(route('demandes.show', $d));
        $this->actingAs($demandeur)->get("/demandes/{$d->id}?onglet=lignes")->assertRedirect(route('demandes.show', [$d, 'onglet' => 'lignes']));

        // Non autorisé : 403, aucune redirection, l'ULID n'est pas révélé.
        $etranger = $this->compte('Demandeur', [], Agence::factory()->create());
        $r = $this->actingAs($etranger)->get("/demandes/{$d->id}");
        $r->assertForbidden();
        $this->assertNull($r->headers->get('Location'));
        $this->assertStringNotContainsString($d->ulid, $r->getContent());

        // Inexistant : 404 ; action par identifiant numérique : 404, sans effet.
        $this->actingAs($demandeur)->get('/demandes/999999')->assertNotFound();
        $this->actingAs($demandeur)->put("/demandes/{$d->id}/soumettre")->assertNotFound();
        $this->assertSame('En préparation', $d->fresh()->statut);

        // Invité : redirection existante vers la connexion, sans ULID.
        auth()->logout();
        $this->get("/demandes/{$d->id}")->assertRedirect(route('login'));
    }

    public function test_43_exports_des_demandes_avec_numero_metier(): void
    {
        $gestionnaire = $this->compte(['Demandeur', 'Gestionnaire']);
        $d = $this->demandeDe($this->compte('Demandeur'));
        $lignes = (new \App\Exports\DemandesExport)->collection();
        $this->assertSame($d->numero, $lignes->first()['numero']);
        $this->assertSame($d->numero, (new \App\Exports\ArticleDemandesExport)->collection()->first()['numero']);
        $this->actingAs($gestionnaire)->get(route('demandes.export.csv'))->assertOk();
    }

    // ================= Module 3 : commandes =================

    private function commande(array $attr = []): Commande
    {
        return Commande::forceCreate(array_merge(['numero_bon_commande' => 'BC-'.uniqid(), 'date' => now()->toDateString(), 'montant' => 100,
            'fournisseur_id' => Fournisseur::factory()->create()->id, 'validation' => 0, 'livraison' => 0, 'statut' => 'En préparation', 'archiver' => 0], $attr));
    }

    public function test_31_37_commandes_ulid_et_nouvelles_url(): void
    {
        $gest = $this->compte(['Demandeur', 'Gestionnaire']);
        $c = $this->commande(['montant' => 20]); // montant = lignes : bouton « Soumettre » affiché
        $ligne = ArticleCommande::forceCreate(['commande_id' => $c->id, 'article_id' => Article::factory()->create()->id, 'quantite' => 2, 'prix_unitaire' => 10, 'archiver' => 0]);
        $this->assertUlid($c->ulid);
        $this->assertUlid($ligne->ulid);

        $page = $this->actingAs($gest)->get(route('commandes.show', $c))->assertOk()->getContent();
        $this->assertStringContainsString(route('article-commandes.update', $ligne), $page);
        $this->assertStringContainsString(route('commandes.soumettre', $c), $page);
        $this->assertStringContainsString('name="commande_id" value="'.$c->ulid.'"', $page);
        $this->assertDoesNotMatchRegularExpression('#/commandes/'.$c->id.'(["/?]|$)#', $page);

        $liste = $this->actingAs($gest)->get(route('commandes.index'))->getContent();
        $this->assertStringContainsString(route('commandes.show', $c), $liste);
        $this->assertStringNotContainsString('/commandes/'.$c->id.'"', $liste);

        // Formulaire d'ajout de ligne avec l'ULID de la commande : clé interne conservée
        // (autre commande, dont le montant laisse de la place : règle existante).
        $c2 = $this->commande(['montant' => 100]);
        $this->actingAs($gest)->from('/x')->post(route('article_commande.store'),
            ['commande_id' => $c2->ulid, 'article_id' => Article::factory()->create(['prix_unitaire' => 5])->id, 'quantite' => 1, 'prix_unitaire' => 5])
            ->assertSessionHasNoErrors()->assertSessionMissing('error');
        $this->assertSame(1, ArticleCommande::where('commande_id', $c2->id)->count());

        // Modification de l'en-tête : retour à la liste sans identifiant dans l'URL.
        $this->actingAs($this->compte('SuperAdmin'))->put(route('commandes.update', $c), ['numero_bon_commande' => $c->numero_bon_commande,
            'num_facture_proforma' => 'PF', 'date' => now()->toDateString(), 'libelle' => 'L', 'montant' => 1, 'fournisseur_id' => $c->fournisseur_id])
            ->assertRedirect(route('commandes.index'));
    }

    public function test_39_40_44_anciennes_url_numeriques_des_commandes(): void
    {
        $gest = $this->compte(['Demandeur', 'Gestionnaire']);
        $consultant = $this->compte(['Demandeur', 'Consultant']);
        $nonRecue = $this->commande();
        $recue = $this->commande(['validation' => 1, 'livraison' => 1, 'statut' => 'Livrée']);

        $this->actingAs($gest)->get("/commandes/{$nonRecue->id}")->assertStatus(302)->assertRedirect(route('commandes.show', $nonRecue));
        $this->actingAs($gest)->get(route('commandes.show', $nonRecue))->assertOk();

        // Consultant : commande non réceptionnée refusée (A1), sans redirection ni ULID.
        $r = $this->actingAs($consultant)->get("/commandes/{$nonRecue->id}");
        $r->assertForbidden();
        $this->assertNull($r->headers->get('Location'));
        $this->assertStringNotContainsString($nonRecue->ulid, $r->getContent());
        $this->actingAs($consultant)->get(route('commandes.show', $nonRecue))->assertForbidden();
        $this->actingAs($consultant)->get("/commandes/{$recue->id}")->assertRedirect(route('commandes.show', $recue));

        // Demandeur sans droit sur les commandes : 403 (middleware existant).
        $this->actingAs($this->compte('Demandeur'))->get("/commandes/{$recue->id}")->assertForbidden();

        // Actions par identifiant numérique : 404 sans effet ; inexistant : 404.
        $this->actingAs($this->compte('SuperAdmin'))->delete("/commandes/{$nonRecue->id}")->assertNotFound();
        $this->assertSame(0, (int) $nonRecue->fresh()->archiver);
        $this->actingAs($gest)->get('/commandes/999999')->assertNotFound();
    }

    // ================= Module 4 : utilisateurs =================

    public function test_31_38_utilisateurs_ulid_et_nouvelles_url(): void
    {
        $cible = $this->compte('Demandeur');
        $this->assertUlid($cible->ulid);
        $this->assertNotSame($this->admin->ulid, $cible->ulid);
        $this->assertIsInt($cible->getKey());
        $this->assertSame($cible->id, (int) auth()->guard()->getProvider()->retrieveById($cible->id)->id, 'Authentification par clé interne inchangée.');

        $liste = $this->actingAs($this->admin)->get(route('users.index'))->assertOk()->getContent();
        foreach (['users.show', 'users.edit', 'users.bloquer'] as $route) {
            $this->assertStringContainsString(route($route, $cible), $liste, $route);
        }
        $this->assertDoesNotMatchRegularExpression('#/users/'.$cible->id.'(["/?]|$)#', $liste);
        $this->assertStringContainsString(route('users.update', $cible),
            $this->actingAs($this->admin)->get(route('users.edit', $cible))->assertOk()->getContent());

        // Actions par ULID, avec les politiques existantes.
        $this->actingAs($this->admin)->from('/x')->patch(route('users.bloquer', $cible))->assertSessionHas('success', 'Utilisateur bloqué');
        $this->assertSame(1, (int) $cible->fresh()->bloque);
        $this->actingAs($this->compte('Demandeur'))->patch(route('users.debloquer', $cible))->assertForbidden();
        $this->assertSame(1, (int) $cible->fresh()->bloque);
    }

    public function test_39_40_44_anciennes_url_numeriques_des_utilisateurs(): void
    {
        $cible = $this->compte('Demandeur');

        $this->actingAs($this->admin)->get("/users/{$cible->id}")->assertStatus(302)->assertRedirect(route('users.show', $cible));
        $this->actingAs($this->admin)->get("/users/{$cible->id}/edit")->assertRedirect(route('users.edit', $cible));
        $this->actingAs($this->admin)->get(route('users.show', $cible))->assertOk();

        // Son propre compte : autorisé (politique existante).
        $this->actingAs($cible)->get("/users/{$cible->id}")->assertRedirect(route('users.show', $cible));

        // Autre compte sans droit de gestion : 403, ni redirection ni ULID.
        $autre = $this->compte('Demandeur');
        $r = $this->actingAs($autre)->get("/users/{$cible->id}");
        $r->assertForbidden();
        $this->assertNull($r->headers->get('Location'));
        $this->assertStringNotContainsString($cible->ulid, $r->getContent());
        $this->actingAs($autre)->get(route('users.show', $cible))->assertForbidden();

        // Actions par identifiant numérique : 404 sans effet ; inexistant : 404.
        $this->actingAs($this->admin)->patch("/users/{$cible->id}/bloquer")->assertNotFound();
        $this->assertSame(0, (int) $cible->fresh()->bloque);
        $this->actingAs($this->admin)->get('/users/999999')->assertNotFound();
    }

    public function test_42_appels_ajax_et_formulaires_inchanges(): void
    {
        // Les routes AJAX d'organisation (hors périmètre du lot) restent protégées
        // par l'authentification et répondent toujours.
        // (La route /departements/{id}/services, elle, renvoie une erreur 500 dès le
        // commit de départ : méthode inexistante, anomalie historique signalée.)
        $dep = \App\Models\Departement::factory()->create(['agence_id' => $this->agence->id]);
        $this->actingAs($this->admin)->get('/departements/par-agence/'.$this->agence->id)->assertOk()->assertJsonFragment(['id' => $dep->id]);
        $this->actingAs($this->admin)->get('/services/par-departement/'.$dep->id)->assertOk();
        auth()->logout();
        $this->get('/services/par-departement/'.$dep->id)->assertRedirect(route('login'));
    }
}
