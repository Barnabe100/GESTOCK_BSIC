<?php

namespace Tests\Feature\Evolution;

use App\Demandes\JournalDemandes;
use App\Http\Controllers\ArticleDemandeController;
use App\Models\Agence;
use App\Models\Article;
use App\Models\ArticleDemande;
use App\Models\Demande;
use App\Models\Departement;
use App\Models\MouvementStock;
use App\Models\Service;
use App\Models\User;
use App\Stock\OrigineMouvement;
use App\Support\ProtectionsBase;
use Database\Seeders\RolesAndPermissionsSeeder;
use Illuminate\Database\QueryException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;
use Tests\Support\EtatStockHistorique;

/**
 * Anomalies finales A à D : éligibilité persistante des articles, endpoint des
 * services par département, onglets « Rejetées », protections en base.
 */
class AnomaliesFinalesTest extends TestCase
{
    use RefreshDatabase;

    private Agence $agence;

    private User $demandeur;

    private User $superieur;

    private User $gestionnaire;

    private User $validateur;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed(RolesAndPermissionsSeeder::class);
        $this->agence = Agence::factory()->create();
        $this->demandeur = $this->compte('Demandeur');
        $this->superieur = $this->compte(['Demandeur', 'Superieur'], ['superieur' => 1]);
        $this->gestionnaire = $this->compte(['Demandeur', 'Gestionnaire']);
        $this->validateur = $this->compte(['Demandeur', 'ValidateurDemande']);
    }

    private function compte(string|array $roles, array $attr = [], ?Agence $agence = null): User
    {
        $u = User::factory()->create(array_merge(['agence_id' => ($agence ?? $this->agence)->id], $attr));
        $u->assignRole($roles);

        return $u;
    }

    private function demandeEnPreparation(): Demande
    {
        return Demande::factory()->create(['user_id' => $this->demandeur->id, 'statut' => 'En préparation',
            'validation_superieur' => 0, 'validation_gestionnaire' => 0, 'validation_finale' => 0, 'livraison' => 0]);
    }

    private function catalogue(Demande $d): array
    {
        return $this->actingAs($this->demandeur)->get(route('demandes.show', $d))->assertOk()
            ->viewData('articles')->pluck('libelle')->all();
    }

    // ======================= A : éligibilité persistante =======================

    public function test_a_1_a_5_eligibilite_persistante_au_catalogue(): void
    {
        $d = $this->demandeEnPreparation();
        $positif = EtatStockHistorique::fabrique(['libelle' => 'A1 parametre stock positif', 'stock_disponible' => 10]);
        $epuise = EtatStockHistorique::fabrique(['libelle' => 'A2 parametre puis stock nul', 'stock_disponible' => 4]);
        $sansPrix = EtatStockHistorique::fabrique(['libelle' => 'A3 parametre puis prix supprime', 'stock_disponible' => 4]);
        $jamais = Article::factory()->create(['libelle' => 'A4 jamais parametre', 'prix_unitaire' => null]);
        $archive = Article::factory()->create(['libelle' => 'A5 archive']);
        $this->assertNotNull($positif->parametre_le, 'Premier paramétrage mémorisé.');
        $this->assertNull($jamais->parametre_le);

        // Évolutions ultérieures : stock à zéro ; prix effacé par la vraie fenêtre « Stock » ; archivage.
        EtatStockHistorique::poser($epuise, ['stock_disponible' => 0]);
        $date = $sansPrix->parametre_le;
        // H2b : l'écran renvoie le stock initial enregistré (0) et ne transmet plus le stock disponible.
        $this->actingAs($this->gestionnaire)->put(route('articles.update', $sansPrix->id), [
            'prix_unitaire' => null, 'stock_initial' => 0, 'stock_securite' => 1,
        ])->assertRedirect(route('articles.index'));
        $sansPrix->refresh();
        $this->assertNull($sansPrix->prix_unitaire);
        $this->assertEquals($date, $sansPrix->parametre_le, 'La date du premier paramétrage n’est jamais effacée.');
        $archive->update(['archiver' => 1]);

        $catalogue = $this->catalogue($d);
        $this->assertContains('A1 parametre stock positif', $catalogue);
        $this->assertContains('A2 parametre puis stock nul', $catalogue);
        $this->assertContains('A3 parametre puis prix supprime', $catalogue);
        $this->assertNotContains('A4 jamais parametre', $catalogue);
        $this->assertNotContains('A5 archive', $catalogue);

        // Contrôles serveur : éligibles acceptés, non éligibles refusés par requête directe.
        foreach ([[$epuise, 'success'], [$sansPrix, 'success'], [$jamais, 'error'], [$archive, 'error']] as [$article, $attendu]) {
            $r = $this->actingAs($this->demandeur)->from('/x')->post(route('article_demande.store'),
                ['demande_id' => $d->ulid, 'article_id' => $article->id, 'quantite' => 1]);
            $attendu === 'error'
                ? $r->assertSessionHas('error', ArticleDemandeController::MESSAGE_HORS_CATALOGUE)
                : $r->assertSessionHas('success');
        }
        $this->assertSame(2, ArticleDemande::where('demande_id', $d->id)->count());

        // La date ne peut pas être remise à zéro par une écriture applicative.
        $positif->forceFill(['parametre_le' => null])->save();
        $this->assertNotNull($positif->fresh()->parametre_le);
    }

    // ======================= B : services par département =======================

    public function test_b_endpoint_des_services_par_departement(): void
    {
        $dep = Departement::factory()->create(['agence_id' => $this->agence->id]);
        Service::factory()->create(['departement_id' => $dep->id, 'nom' => 'Support']);
        Service::factory()->create(['departement_id' => $dep->id, 'nom' => 'Achats']);
        Service::factory()->create(['departement_id' => Departement::factory()->create(['agence_id' => $this->agence->id])->id, 'nom' => 'Autre']);
        $vide = Departement::factory()->create(['agence_id' => $this->agence->id]);

        // Plusieurs services : liste triée, seulement id et nom.
        $r = $this->actingAs($this->demandeur)->getJson('/departements/'.$dep->id.'/services')->assertOk();
        $this->assertSame(['Achats', 'Support'], array_column($r->json(), 'nom'));
        $this->assertSame(['id', 'nom'], array_keys($r->json()[0]));

        // Sans service : liste vide ; inexistant : 404 ; invité : connexion.
        $this->actingAs($this->demandeur)->getJson('/departements/'.$vide->id.'/services')->assertOk()->assertExactJson([]);
        $this->actingAs($this->demandeur)->getJson('/departements/999999/services')->assertNotFound();
        auth()->logout();
        $this->get('/departements/'.$dep->id.'/services')->assertRedirect(route('login'));
    }

    // ======================= C : onglets « Rejetées » =======================

    private function rejeter(string $niveau, Demande $d, string $motif): void
    {
        [$acteur, $route, $champ] = match ($niveau) {
            'sup' => [$this->superieur, 'demandes.rejeter.superieur', 'commentaire'],
            'gest' => [$this->gestionnaire, 'demandes.rejeter.gestionnaire', 'commentaire'],
            'fin' => [$this->validateur, 'demandes.rejet.finale', 'motif_rejet'],
        };
        $this->actingAs($acteur)->from('/x')->put(route($route, $d), [$champ => $motif])->assertSessionHas('success');
    }

    private function circuitJusqua(string $etape, Demande $d): void
    {
        $this->actingAs($this->demandeur)->put(route('demandes.soumettre', $d));
        if ($etape === 'sup') {
            return;
        }
        $this->actingAs($this->superieur)->from('/x')->put(route('demandes.valider.superieur', $d));
        if ($etape === 'gest') {
            return;
        }
        $this->actingAs($this->gestionnaire)->from('/x')->put(route('demandes.valider', $d),
            ['quantite_accordee' => [$d->articles()->first()->article_id => 1], 'motif_modification' => 'ajustement']);
    }

    private function nouvelleDemande(): Demande
    {
        $d = $this->demandeEnPreparation();
        ArticleDemande::factory()->create(['demande_id' => $d->id, 'article_id' => EtatStockHistorique::fabrique(['stock_disponible' => 50])->id, 'quantite' => 2]);

        return $d->fresh();
    }

    /** Objets des demandes de l'onglet « Rejetées » d'une liste. */
    private function ongletRejetees(User $qui, string $route): array
    {
        return $this->actingAs($qui)->get(route($route))->assertOk()->viewData('rejetees')->pluck('objet')->all();
    }

    public function test_c_onglets_rejetees_selon_le_workflow_reel(): void
    {
        $listes = ['sup' => [$this->superieur, 'demandes.superieur'], 'gest' => [$this->gestionnaire, 'demandes.gestionnaire'],
            'fin' => [$this->validateur, 'demandes.validation.finale.index']];

        foreach ($listes as $niveau => [$qui, $route]) {
            $d = $this->nouvelleDemande();
            $d->forceFill(['objet' => "REJET-$niveau"])->save();
            $this->circuitJusqua($niveau, $d);
            $this->rejeter($niveau, $d, "Motif $niveau");

            // Rejet actuel : présent dans l'onglet de SON niveau, absent des autres.
            foreach ($listes as $autre => [$quiAutre, $routeAutre]) {
                $present = in_array("REJET-$niveau", $this->ongletRejetees($quiAutre, $routeAutre), true);
                $this->assertSame($autre === $niveau, $present, "rejet $niveau dans l'onglet $autre");
            }

            // Corrigée et soumise à nouveau : quitte l'onglet ; la décision reste dans l'historique.
            // Lot D (D2, D3) : après un rejet final, c'est le gestionnaire qui transmet à nouveau.
            if ($niveau === 'fin') {
                $this->assertSame('En attente gestionnaire', $d->fresh()->statut);
                $this->actingAs($this->gestionnaire)->from('/x')->put(route('demandes.valider', $d),
                    ['quantite_accordee' => [$d->articles()->first()->article_id => (int) $d->articles()->first()->quantite_accordee]])
                    ->assertSessionHas('success');
            } else {
                $this->actingAs($this->demandeur)->put(route('demandes.soumettre', $d));
            }
            $this->assertNotContains("REJET-$niveau", $this->ongletRejetees($qui, $route));
            $this->assertSame(1, $d->historique()->where('action', 'like', 'rejet_%')->count());
            $this->assertNull($d->fresh()->motifRejetActif());
        }
    }

    public function test_c_rejet_d_un_autre_niveau_et_perimetre_du_superieur(): void
    {
        // Rejet du supérieur, nouvelle soumission, puis rejet du gestionnaire : seul l'onglet du gestionnaire la montre.
        $d = $this->nouvelleDemande();
        $d->forceFill(['objet' => 'DEUX-REJETS'])->save();
        $this->circuitJusqua('sup', $d);
        $this->rejeter('sup', $d, 'Premier');
        $this->circuitJusqua('gest', $d);
        $this->rejeter('gest', $d, 'Second');
        $this->assertNotContains('DEUX-REJETS', $this->ongletRejetees($this->superieur, 'demandes.superieur'));
        $this->assertContains('DEUX-REJETS', $this->ongletRejetees($this->gestionnaire, 'demandes.gestionnaire'));
        $this->assertSame('Second', $d->fresh()->motifRejetActif()->motif, 'Motif actif = dernier rejet.');

        // Périmètre : un supérieur d'une autre entité ne voit pas le rejet.
        $e = $this->nouvelleDemande();
        $e->forceFill(['objet' => 'PERIMETRE'])->save();
        $this->circuitJusqua('sup', $e);
        $this->rejeter('sup', $e, 'Hors périmètre ?');
        $autreSup = $this->compte(['Demandeur', 'Superieur'], ['superieur' => 1], Agence::factory()->create());
        $this->assertContains('PERIMETRE', $this->ongletRejetees($this->superieur, 'demandes.superieur'));
        $this->assertNotContains('PERIMETRE', $this->ongletRejetees($autreSup, 'demandes.superieur'));
    }

    // ======================= D : protections en base =======================

    private function livree(): Demande
    {
        $a = EtatStockHistorique::fabrique(['stock_disponible' => 10]);
        $d = Demande::factory()->create(['user_id' => $this->demandeur->id, 'statut' => 'En attente livraison',
            'validation_superieur' => 1, 'validation_gestionnaire' => 1, 'validation_finale' => 1, 'livraison' => 0]);
        ArticleDemande::factory()->create(['demande_id' => $d->id, 'article_id' => $a->id, 'quantite' => 2, 'quantite_accordee' => 2]);
        $this->actingAs($this->gestionnaire)->from('/x')->post(route('demandes.livrer', $d))->assertSessionHas('success', 'Demande livrée');

        return $d->fresh();
    }

    public function test_d_declencheurs_presents_et_suppression_sql_directe_refusee(): void
    {
        $this->assertSame(array_fill_keys(array_keys(ProtectionsBase::DECLENCHEURS), true), ProtectionsBase::etat(),
            'Les déclencheurs doivent être réellement présents dans gestok_test.');
        $d = $this->livree();
        $m = MouvementStock::sole();
        $this->assertSame('Livraison demande '.$d->numero, $m->motif);

        // Suppression SQL directe (hors application) : refusée par la base.
        try {
            DB::table('demandes')->where('id', $d->id)->delete();
            $this->fail('La base aurait dû refuser la suppression.');
        } catch (QueryException $e) {
            $this->assertStringContainsString('suppression interdite', $e->getMessage());
        }
        $this->assertNotNull(Demande::find($d->id));

        // Ancien format de motif (sortie sans origine) : également protégé.
        $ancienne = Demande::factory()->create(['user_id' => $this->demandeur->id]);
        DB::table('mouvement_stocks')->insert(['article_id' => $m->article_id, 'type' => 'SORTIE', 'quantite' => 1,
            'motif' => 'Livraison demande N° '.$ancienne->id, 'created_at' => now(), 'updated_at' => now()]);
        $this->expectException(QueryException::class);
        DB::table('demandes')->where('id', $ancienne->id)->delete();
    }

    public function test_d_demande_sans_mouvement_supprimable_et_origine_immuable_en_base(): void
    {
        $sans = Demande::factory()->create(['user_id' => $this->demandeur->id]);
        $this->assertSame(1, DB::table('demandes')->where('id', $sans->id)->delete());

        $d = $this->livree();
        $m = MouvementStock::sole();
        foreach ([['reference_source' => 'DEM-2026-999999'], ['source_id' => $d->id + 1000], ['source_type' => OrigineMouvement::COMMANDE],
            ['source_type' => null, 'source_id' => null, 'reference_source' => null]] as $modification) {
            try {
                DB::table('mouvement_stocks')->where('id', $m->id)->update($modification);
                $this->fail('Origine modifiée en base : '.json_encode($modification));
            } catch (QueryException $e) {
                $this->assertStringContainsString('immuable', $e->getMessage());
            }
        }
        $this->assertSame([OrigineMouvement::DEMANDE, $d->id, $d->numero],
            [$m->fresh()->source_type, (int) $m->fresh()->source_id, $m->fresh()->reference_source]);

        // H2e (M-1, option A) : plus aucune colonne n'est modifiable, et une
        // origine absente ne peut plus être renseignée après coup. L'insertion
        // reste possible.
        $avant = (array) DB::table('mouvement_stocks')->where('id', $m->id)->first();
        $sansOrigine = DB::table('mouvement_stocks')->insertGetId(['article_id' => $m->article_id, 'type' => 'ENTREE', 'quantite' => 1,
            'motif' => 'Libre', 'created_at' => now(), 'updated_at' => now()]);
        foreach ([[$m->id, ['updated_at' => now()->addDay()]], [$sansOrigine, ['source_type' => OrigineMouvement::AJUSTEMENT]]] as [$id, $modification]) {
            try {
                DB::table('mouvement_stocks')->where('id', $id)->update($modification);
                $this->fail('Mouvement modifié en base : '.json_encode($modification));
            } catch (QueryException $e) {
                $this->assertStringContainsString('immuable', $e->getMessage());
            }
        }
        $this->assertSame($avant, (array) DB::table('mouvement_stocks')->where('id', $m->id)->first());
        $this->assertNull(DB::table('mouvement_stocks')->where('id', $sansOrigine)->value('source_type'));

        // Anti-double livraison toujours actif.
        $d->forceFill(['livraison' => 0, 'statut' => 'En attente livraison'])->save();
        $this->actingAs($this->gestionnaire)->from('/x')->post(route('demandes.livrer', $d))->assertSessionHas('error', 'Demande déjà livrée');
    }

    public function test_d_compte_porteur_de_demandes_jamais_supprime_physiquement(): void
    {
        // Les suppressions en cascade (users -> demandes) n'exécutent pas les
        // déclencheurs : la règle applicative Q9 couvre ce chemin.
        $this->livree();
        $admin = $this->compte('SuperAdmin');
        $this->actingAs($admin)->from('/users')->delete(route('users.destroy', $this->demandeur));
        $this->assertNotNull(User::find($this->demandeur->id), 'Compte désactivé, jamais supprimé.');
        $this->assertSame(1, Demande::where('user_id', $this->demandeur->id)->count());
        $this->assertSame(1, MouvementStock::count());
    }

    public function test_d_commande_de_verification_des_protections(): void
    {
        $this->artisan('gestok:verifier-protections-base')->expectsOutputToContain('présent')->assertExitCode(0);
    }
}
