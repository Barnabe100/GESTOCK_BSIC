<?php

namespace Tests\Feature\Etats;

use App\Http\Controllers\Etats\MessagesEtats;
use App\Models\Agence;
use App\Models\Article;
use App\Models\ArticleDemande;
use App\Models\Demande;
use App\Models\Departement;
use App\Models\MouvementStock;
use App\Models\Service;
use App\Models\User;
use Barryvdh\DomPDF\Facade\Pdf;
use Database\Seeders\RolesAndPermissionsSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Log;
use Maatwebsite\Excel\Facades\Excel;
use RuntimeException;
use Tests\TestCase;
use Tests\Support\EtatStockHistorique;

/**
 * États sans données : aucun fichier n'est produit, l'utilisateur revient à
 * l'écran des états avec un message explicite et ses critères ; une
 * véritable erreur technique est distinguée ; les états avec données sont
 * inchangés.
 */
class EtatsSansDonneesTest extends TestCase
{
    use RefreshDatabase;

    /** État => [route PDF, route Excel, méthode Excel, filtre éventuel]. */
    private const ETATS = [
        'stock_quantite' => ['etats.stocks.pdf', 'etats.stocks.excel', 'post'],
        'stock_valorise' => ['etats.stocks_valorises.pdf', 'etats.stocks_valorises.excel', 'post'],
        'entrees' => ['etats.entrees_stock.pdf', 'etats.entrees_stock.excel', 'post'],
        'sorties' => ['etats.sorties_stock.pdf', 'etats.sorties_stock.excel', 'post'],
        'stock_final' => ['etats.stock_final.pdf', 'etats.stock_final.excel', 'post'],
        'demandes_agence' => ['etats.demandes.par_agence.pdf', 'etats.demandes.par_agence.excel', 'get'],
        'demandes_departement' => ['etats.demandes.par_departement.pdf', 'etats.demandes.par_departement.excel', 'get'],
    ];

    private User $gestionnaire;

    private Agence $agence;

    private Departement $departement;

    private Article $article;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed(RolesAndPermissionsSeeder::class);
        $this->agence = Agence::factory()->create();
        $this->departement = Departement::factory()->create(['agence_id' => $this->agence->id]);
        $service = Service::factory()->create(['departement_id' => $this->departement->id]);
        $this->gestionnaire = User::factory()->create(['agence_id' => $this->agence->id, 'departement_id' => $this->departement->id, 'service_id' => $service->id]);
        $this->gestionnaire->assignRole(['Gestionnaire']);

        // Données de 2026 seulement : entrée en mai, demande livrée et sortie en juin.
        $this->article = EtatStockHistorique::fabrique(['stock_initial' => 0, 'stock_disponible' => 8, 'prix_unitaire' => 100]);
        EtatStockHistorique::mouvement(['article_id' => $this->article->id, 'type' => 'ENTREE', 'quantite' => 10, 'prix_unitaire' => 100, 'motif' => 'Réception', 'date_mouvement' => '2026-05-10']);
        $demande = Demande::factory()->create(['user_id' => $this->gestionnaire->id, 'statut' => 'Livrée - Demande clôturée', 'date' => '2026-06-01',
            'validation_superieur' => 1, 'validation_gestionnaire' => 1, 'validation_finale' => 1, 'livraison' => 1]);
        ArticleDemande::factory()->create(['demande_id' => $demande->id, 'article_id' => $this->article->id, 'quantite' => 2, 'quantite_accordee' => 2]);
        EtatStockHistorique::mouvement(['article_id' => $this->article->id, 'type' => 'SORTIE', 'quantite' => 2, 'motif' => 'Livraison demande', 'date_mouvement' => '2026-06-02']);
    }

    private function generer(string $etat, string $format, array $criteres, ?User $par = null)
    {
        [$pdf, $excel, $methodeExcel] = self::ETATS[$etat];
        $u = $par ?? $this->gestionnaire;

        if ($format === 'pdf') {
            return $this->actingAs($u)->get(route($pdf, $criteres));
        }

        return $methodeExcel === 'post'
            ? $this->actingAs($u)->post(route($excel), $criteres)
            : $this->actingAs($u)->get(route($excel, $criteres));
    }

    private function assertRetourEcranEtats($reponse, string $etat, array $criteres): void
    {
        $reponse->assertRedirect(route('etats.index', ['etat' => $etat] + array_filter($criteres, fn ($v) => $v !== null && $v !== '')));
        $this->assertStringNotContainsString('application/pdf', (string) $reponse->headers->get('content-type'));
        $this->assertNull($reponse->headers->get('content-disposition'), "$etat : aucun fichier ne doit être produit");
    }

    // ---------------- Période avec données ----------------

    public function test_periode_avec_donnees_genere_les_pdf_et_excel_comme_avant(): void
    {
        $criteres = ['date_debut' => '2026-01-01', 'date_fin' => '2026-12-31'];

        foreach (array_keys(self::ETATS) as $etat) {
            $pdf = $this->generer($etat, 'pdf', $criteres);
            $pdf->assertOk();
            $this->assertSame('application/pdf', $pdf->headers->get('content-type'), "$etat : PDF");
            $this->assertStringStartsWith('%PDF', $pdf->getContent());

            $excel = $this->generer($etat, 'excel', $criteres);
            $excel->assertOk();
            $this->assertStringContainsString('attachment', (string) $excel->headers->get('content-disposition'), "$etat : Excel téléchargé");
            $this->assertStringContainsString('.xlsx', (string) $excel->headers->get('content-disposition'));
        }
    }

    public function test_filtres_agence_et_departement_avec_donnees(): void
    {
        $this->generer('demandes_agence', 'pdf', ['date_debut' => '2026-01-01', 'date_fin' => '2026-12-31', 'agence_id' => $this->agence->id])->assertOk();
        $this->generer('demandes_departement', 'excel', ['date_debut' => '2026-01-01', 'date_fin' => '2026-12-31', 'departement_id' => $this->departement->id])->assertOk();
    }

    // ---------------- Période sans données ----------------

    public function test_periode_sans_donnees_aucun_fichier_et_message_explicite(): void
    {
        $criteres = ['date_debut' => '2020-01-01', 'date_fin' => '2020-01-31'];

        foreach (array_keys(self::ETATS) as $etat) {
            foreach (['pdf', 'excel'] as $format) {
                $reponse = $this->generer($etat, $format, $criteres);
                $this->assertRetourEcranEtats($reponse, $etat, $criteres);
                $reponse->assertSessionHas('etat_vide', MessagesEtats::AUCUNE_DONNEE);
            }
        }
    }

    public function test_filtre_sans_donnees_critere_conserve(): void
    {
        $autreAgence = Agence::factory()->create();
        $criteres = ['date_debut' => '2026-01-01', 'date_fin' => '2026-12-31', 'agence_id' => $autreAgence->id];

        foreach (['pdf', 'excel'] as $format) {
            $reponse = $this->generer('demandes_agence', $format, $criteres);
            $this->assertRetourEcranEtats($reponse, 'demandes_agence', $criteres);
            $reponse->assertSessionHas('etat_vide', MessagesEtats::AUCUNE_DONNEE);
        }
    }

    // ---------------- Période avec seulement certaines données ----------------

    public function test_periode_partielle_seuls_les_etats_concernes_sont_generes(): void
    {
        // Mai 2026 : une entrée de stock, ni sortie ni demande livrée.
        $criteres = ['date_debut' => '2026-05-01', 'date_fin' => '2026-05-31'];

        foreach (['entrees', 'stock_quantite', 'stock_valorise', 'stock_final'] as $etat) {
            $this->assertSame('application/pdf', $this->generer($etat, 'pdf', $criteres)->headers->get('content-type'), "$etat : données présentes");
        }

        foreach (['sorties', 'demandes_agence', 'demandes_departement'] as $etat) {
            $this->generer($etat, 'pdf', $criteres)->assertSessionHas('etat_vide', MessagesEtats::AUCUNE_DONNEE);
        }
    }

    public function test_etat_de_stock_avec_stock_existant_reste_genere_sans_mouvement_dans_la_periode(): void
    {
        // Juillet 2026 : aucun mouvement, mais un stock existe (8) : l'état de stock est un rapport valide.
        $criteres = ['date_debut' => '2026-07-01', 'date_fin' => '2026-07-31'];

        foreach (['stock_quantite', 'stock_valorise', 'stock_final'] as $etat) {
            $this->assertSame('application/pdf', $this->generer($etat, 'pdf', $criteres)->headers->get('content-type'), $etat);
        }
        foreach (['entrees', 'sorties'] as $etat) {
            $this->generer($etat, 'pdf', $criteres)->assertSessionHas('etat_vide', MessagesEtats::AUCUNE_DONNEE);
        }
    }

    // ---------------- Critères invalides ----------------

    public function test_criteres_invalides_retour_a_l_ecran_avec_erreurs(): void
    {
        $cas = [
            'dates absentes' => [[], ['date_debut', 'date_fin']],
            'date de fin avant le début' => [['date_debut' => '2026-06-30', 'date_fin' => '2026-06-01'], ['date_fin']],
            'date invalide' => [['date_debut' => 'pas-une-date', 'date_fin' => '2026-06-01'], ['date_debut']],
        ];

        foreach ($cas as $libelle => [$criteres, $champs]) {
            foreach (['entrees', 'demandes_agence', 'stock_quantite'] as $etat) {
                foreach (['pdf', 'excel'] as $format) {
                    $reponse = $this->generer($etat, $format, $criteres);
                    $this->assertRetourEcranEtats($reponse, $etat, $criteres);
                    $reponse->assertSessionHasErrors($champs);
                    $reponse->assertSessionMissing('etat_vide');
                }
            }
        }

        $this->generer('demandes_agence', 'pdf', ['date_debut' => '2026-01-01', 'date_fin' => '2026-12-31', 'agence_id' => 999999])
            ->assertSessionHasErrors('agence_id');
        $this->generer('demandes_departement', 'excel', ['date_debut' => '2026-01-01', 'date_fin' => '2026-12-31', 'departement_id' => 'x'])
            ->assertSessionHasErrors('departement_id');
        $this->generer('sorties', 'pdf', ['date_debut' => '2026-01-01', 'date_fin' => '2026-12-31', 'article_id' => 999999])
            ->assertSessionHasErrors('article_id');
    }

    // ---------------- Erreur technique ----------------

    public function test_erreur_technique_distinguee_et_journalisee(): void
    {
        Log::spy();
        Pdf::shouldReceive('loadView')->andThrow(new RuntimeException('panne simulée du moteur PDF'));
        Excel::shouldReceive('download')->andThrow(new RuntimeException('panne simulée du moteur Excel'));
        $criteres = ['date_debut' => '2026-01-01', 'date_fin' => '2026-12-31'];

        foreach (['entrees', 'demandes_departement'] as $etat) {
            foreach (['pdf', 'excel'] as $format) {
                $reponse = $this->generer($etat, $format, $criteres);
                $this->assertRetourEcranEtats($reponse, $etat, $criteres);
                $reponse->assertSessionHas('error', MessagesEtats::ERREUR_TECHNIQUE);
                $reponse->assertSessionMissing('etat_vide');
            }
        }

        Log::shouldHaveReceived('error')->withArgs(fn ($message) => str_contains($message, 'panne simulée'))->atLeast()->times(4);
    }

    // ---------------- Écran des états ----------------

    public function test_ecran_des_etats_affiche_le_message_et_rouvre_l_etat_avec_les_criteres(): void
    {
        $this->actingAs($this->gestionnaire)->withSession(['etat_vide' => MessagesEtats::AUCUNE_DONNEE])
            ->get(route('etats.index', ['etat' => 'demandes_agence', 'date_debut' => '2020-01-01', 'date_fin' => '2020-01-31', 'agence_id' => $this->agence->id]))
            ->assertOk()
            ->assertSee(MessagesEtats::AUCUNE_DONNEE)
            ->assertSee('alert alert-warning', false)
            ->assertSee('"modale":"#etatDemandesAgenceModal"', false)
            ->assertSee('"#formDemandesAgence [name=date_debut]":"2020-01-01"', false)
            ->assertSee('"#demande_agence":"'.$this->agence->id.'"', false);

        // Sans retour : page inchangée, aucun script de réouverture.
        $this->flushSession();
        $this->actingAs($this->gestionnaire)->get(route('etats.index'))->assertOk()
            ->assertDontSee(MessagesEtats::AUCUNE_DONNEE)->assertDontSee('"modale":', false);
    }

    public function test_ecran_des_etats_ignore_un_etat_inconnu_et_echappe_les_criteres(): void
    {
        $this->actingAs($this->gestionnaire)->get(route('etats.index', ['etat' => '<script>alert(1)</script>']))
            ->assertOk()->assertDontSee('"modale":', false)->assertDontSee('<script>alert(1)</script>', false);

        $page = $this->actingAs($this->gestionnaire)
            ->get(route('etats.index', ['etat' => 'entrees', 'date_debut' => '</script><script>alert(1)</script>']))->assertOk()->getContent();
        $this->assertStringNotContainsString('</script><script>alert(1)', $page);
        $this->assertStringContainsString('\\u003C\\/script\\u003E', $page);
    }

    // ---------------- Accès inchangés ----------------

    public function test_message_identique_pour_le_consultant_et_refus_inchange_pour_le_demandeur(): void
    {
        $consultant = User::factory()->create(['agence_id' => $this->agence->id]);
        $consultant->assignRole('Consultant');
        $demandeur = User::factory()->create(['agence_id' => $this->agence->id]);
        $demandeur->assignRole('Demandeur');
        $criteres = ['date_debut' => '2020-01-01', 'date_fin' => '2020-01-31'];

        $this->generer('entrees', 'pdf', $criteres, $consultant)->assertSessionHas('etat_vide', MessagesEtats::AUCUNE_DONNEE);
        $this->generer('entrees', 'pdf', $criteres, $demandeur)->assertForbidden();
        $this->generer('entrees', 'excel', $criteres, $demandeur)->assertForbidden();
    }
}
