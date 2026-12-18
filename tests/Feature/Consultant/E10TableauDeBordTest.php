<?php

namespace Tests\Feature\Consultant;

use App\Http\Controllers\DashboardController;
use App\Models\Agence;
use App\Models\Article;
use App\Models\ArticleDemande;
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
 * LC6 : E10, tableau de bord selon les droits, contrôlé côté serveur.
 *
 * Mis à jour avec les tableaux de bord par profil (dossier de validation,
 * version 4) : l'ancien tableau « global » est remplacé par un espace dédié
 * à chaque rôle ; Q6 retire le Supérieur et le ValidateurDemande de toute
 * vue globale ; Q5 réserve les montants au SuperAdmin, au Gestionnaire et
 * au ValidateurCommande. Les garanties d'E10 sont conservées : compte sans
 * rôle sans tableau métier, données non autorisées ni calculées ni
 * transmises.
 */
class E10TableauDeBordTest extends TestCase
{
    use RefreshDatabase;

    private Agence $agence;

    private Agence $autreAgence;

    protected function setUp(): void
    {
        parent::setUp();
        $this->travelTo('2026-11-30 10:00:00');
        $this->seed(RolesAndPermissionsSeeder::class);
        $this->agence = Agence::factory()->create();
        $this->autreAgence = Agence::factory()->create();

        // Données de deux entités et commandes de tous états.
        foreach ([$this->agence, $this->autreAgence] as $i => $agence) {
            $u = User::factory()->create(['agence_id' => $agence->id]);
            $d = Demande::factory()->create(['user_id' => $u->id, 'statut' => 'Livrée - Demande clôturée', 'objet' => 'Demande entité '.$i,
                'date' => '2026-03-10', 'date_reception' => '2026-03-12 10:00:00']);
            ArticleDemande::factory()->create(['demande_id' => $d->id, 'article_id' => EtatStockHistorique::fabrique(['libelle' => 'Article entité '.$i, 'stock_disponible' => 50])->id, 'quantite' => 5]);
        }
        $f = Fournisseur::factory()->create();
        foreach ([[1, 1000], [0, 2000]] as [$livraison, $montant]) {
            Commande::forceCreate(['numero_bon_commande' => 'BC-'.Str::random(5), 'date' => '2026-04-01', 'montant' => $montant, 'fournisseur_id' => $f->id,
                'statut' => 'Prête pour validation', 'validation' => 1, 'validee_le' => '2026-04-02 10:00:00', 'livraison' => $livraison,
                'date_livraison' => $livraison ? '2026-04-10' : null, 'archiver' => 0]);
        }
    }

    private function compte(array $roles): User
    {
        $u = User::factory()->create(['agence_id' => $this->agence->id]);
        $u->assignRole($roles);

        return $u;
    }

    public function test_compte_sans_role_sans_tableau_de_bord_metier(): void
    {
        $sansRole = User::factory()->create(['agence_id' => $this->agence->id]);

        $reponse = $this->actingAs($sansRole)->get(route('dashboard'));
        $reponse->assertRedirect(route('mon.profil'))->assertSessionHas('error', DashboardController::MESSAGE_SANS_ROLE);
        $this->assertNull($reponse->original, 'Aucune vue de tableau de bord ne doit être produite');

        // Il garde l'accès à la gestion de son compte.
        $this->actingAs($sansRole)->get(route('mon.profil'))->assertOk();
        $this->actingAs($sansRole)->get(route('profile.edit'))->assertOk();
    }

    public function test_consultant_tableau_de_consultation_sans_donnees_sensibles(): void
    {
        foreach ([['Consultant'], ['Demandeur', 'Consultant']] as $roles) {
            $reponse = $this->actingAs($this->compte($roles))->get(route('dashboard'))->assertOk()->assertViewIs('dashboard');
            $vue = $reponse->original->getData();
            $this->assertSame('consultant', $vue['espace']);
            $d = $vue['d'];

            // Données non transmises (et non seulement masquées).
            $this->assertArrayNotHasKey('finances', $d);
            $this->assertArrayNotHasKey('comptes', $d);
            $reponse->assertDontSee('FCFA')->assertDontSee('Comptes actifs');

            // Demandes : son entité seulement.
            $this->assertSame(1, $d['indicateurs']['cloturees_entite']);
            $this->assertSame(['Article entité 0'], array_column($d['top_articles'], 'libelle'));

            // Commandes : réceptionnées seulement (toute l'organisation), nombre seulement.
            $this->assertSame(1, $d['indicateurs']['commandes_receptionnees']);
        }
    }

    public function test_chaque_role_a_son_tableau_de_bord_dedie(): void
    {
        $attendus = [
            [['Gestionnaire'], 'gestionnaire', true], [['SuperAdmin'], 'superadmin', true], [['Admin'], 'admin', false],
            [['ValidateurCommande'], 'validateur-commande', true], [['Superieur'], 'superieur', false],
            [['ValidateurDemande'], 'validateur-demande', false], [['Gestionnaire', 'Consultant'], 'gestionnaire', true],
            [['Demandeur'], 'demandeur', false],
        ];

        foreach ($attendus as [$roles, $espace, $montant]) {
            $reponse = $this->actingAs($this->compte($roles))->get(route('dashboard'))->assertOk()->assertViewIs('dashboard');
            $vue = $reponse->original->getData();
            $this->assertSame($espace, $vue['espace'], implode('+', $roles));
            // Q5 : montant des commandes validées en 2026 (3 000) seulement pour les trois profils autorisés.
            $this->assertSame($montant, isset($vue['d']['finances']), implode('+', $roles));
            if ($montant) {
                $this->assertEquals(3000, $vue['d']['finances']['total'], implode('+', $roles));
            } else {
                $reponse->assertDontSee('3 000 FCFA');
            }
            // Le nombre global d'utilisateurs n'est transmis qu'à l'administration.
            $this->assertSame(in_array($espace, ['admin', 'superadmin'], true), isset($vue['d']['comptes']), implode('+', $roles));
        }
    }
}
