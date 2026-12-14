<?php

namespace Tests\Feature\Etats;

use App\Exports\DemandesExport;
use App\Exports\Etats\DemandesParServiceExport;
use App\Exports\Etats\DemandesValideesExport;
use App\Models\Agence;
use App\Models\Demande;
use App\Models\Departement;
use App\Models\Service;
use App\Models\User;
use App\Pdf\ReponsePdf;
use Database\Seeders\RolesAndPermissionsSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\View;
use Tests\TestCase;

/**
 * Décision métier : une demande est définitivement validée lorsque
 * validation_finale = 1. Quatre sorties concernées et cohérentes :
 * PDF et Excel « Demandes validées », PDF « Demandes par service »
 * (colonne Validation), export Excel/CSV de la liste des demandes.
 */
class DemandesValideesTest extends TestCase
{
    use RefreshDatabase;

    private User $demandeur;

    private User $gestionnaire;

    private User $validateur;

    /** Objet de la demande => définitivement validée attendue. */
    private array $attendu = [];

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed(RolesAndPermissionsSeeder::class);
        $agence = Agence::factory()->create();
        $dep = Departement::factory()->create(['agence_id' => $agence->id]);
        $srv = Service::factory()->create(['departement_id' => $dep->id]);
        $attr = ['agence_id' => $agence->id, 'departement_id' => $dep->id, 'service_id' => $srv->id];
        $this->demandeur = User::factory()->create($attr);
        $this->demandeur->assignRole('Demandeur');
        $this->gestionnaire = User::factory()->create($attr);
        $this->gestionnaire->assignRole(['Gestionnaire', 'Demandeur']);
        $this->validateur = User::factory()->create($attr);
        $this->validateur->assignRole('ValidateurDemande');

        // Une demande par étape du circuit (indicateurs tels que le circuit les pose).
        $this->demande('Brouillon', 'En préparation', [], false);
        $this->demande('Attente gestionnaire', 'En attente gestionnaire', ['validation_superieur' => 1], false);
        $this->demande('Attente validation finale', 'En attente validation finale', ['validation_superieur' => 1, 'validation_gestionnaire' => 1], false);
        $this->demande('A rejeter', 'En attente validation finale', ['validation_superieur' => 1, 'validation_gestionnaire' => 1], false);
        $this->demande('A valider', 'En attente validation finale', ['validation_superieur' => 1, 'validation_gestionnaire' => 1], true);
        $this->demande('Attente reception', 'En attente réception demandeur',
            ['validation_superieur' => 1, 'validation_gestionnaire' => 1, 'validation_finale' => 1, 'livraison' => 1], true);
        $this->demande('Livree cloturee', 'Livrée - Demande clôturée',
            ['validation_superieur' => 1, 'validation_gestionnaire' => 1, 'validation_finale' => 1, 'livraison' => 1, 'confirmation_reception' => 1], true);
        // Ancien statut texte « Validée » sans validation finale : jamais considéré comme validé.
        $this->demande('Statut texte ancien', 'Validée', [], false);
        // Archivée : exclue de toutes les sorties (filtre existant inchangé).
        Demande::factory()->create(['user_id' => $this->demandeur->id, 'objet' => 'Archivee validee', 'statut' => 'Livrée - Demande clôturée',
            'date' => '2026-06-01', 'archiver' => 1, 'validation_superieur' => 1, 'validation_gestionnaire' => 1, 'validation_finale' => 1, 'livraison' => 1]);

        // Circuit réel : rejet final (retour au gestionnaire, lot D), et validation finale.
        $this->actingAs($this->validateur)->put(route('demandes.rejet.finale', $this->id('A rejeter')), ['motif_rejet' => 'Quantités à revoir'])
            ->assertSessionHas('success', 'Demande rejetée.');
        $this->actingAs($this->validateur)->put(route('demandes.validation.finale', $this->id('A valider')))
            ->assertSessionHas('success', 'Validation finale effectuée');
    }

    private function demande(string $objet, string $statut, array $indicateurs, bool $validee): void
    {
        Demande::factory()->create(array_merge(['user_id' => $this->demandeur->id, 'objet' => $objet, 'statut' => $statut,
            'date' => '2026-06-01', 'archiver' => 0, 'validation_superieur' => 0, 'validation_gestionnaire' => 0,
            'validation_finale' => 0, 'livraison' => 0, 'confirmation_reception' => 0], $indicateurs));
        $this->attendu[$objet] = $validee;
    }

    /** Identifiant public (ULID) de la demande, utilisé dans les URL (lot 3). */
    private function id(string $objet): string
    {
        return Demande::where('objet', $objet)->value('ulid');
    }

    private function valideesAttendues(): array
    {
        return array_keys(array_filter($this->attendu));
    }

    /** Données réellement transmises à une vue PDF par la route. */
    private function donneesPdf(string $route, string $vue): array
    {
        $donnees = null;
        View::composer($vue, function ($v) use (&$donnees) {
            $donnees = $v->getData();
        });
        $reponse = $this->actingAs($this->gestionnaire)->get(route($route));
        $reponse->assertOk();
        $this->assertSame('application/pdf', $reponse->headers->get('content-type'));

        return $donnees;
    }

    public function test_circuit_reel_rejet_et_validation_finale(): void
    {
        $rejetee = Demande::where('objet', 'A rejeter')->first();
        // Lot D (D2, décision Q1) : le rejet final renvoie au gestionnaire.
        $this->assertSame('En attente gestionnaire', $rejetee->statut);
        $this->assertFalse($rejetee->estDefinitivementValidee(), 'Rejetée à la validation finale : jamais comptée comme validée');

        $validee = Demande::where('objet', 'A valider')->first();
        $this->assertSame('En attente livraison', $validee->statut);
        $this->assertTrue($validee->estDefinitivementValidee(), 'En attente de livraison avec validation finale');
    }

    public function test_definition_unique_sur_chaque_etape(): void
    {
        foreach ($this->attendu as $objet => $validee) {
            $this->assertSame($validee, Demande::where('objet', $objet)->first()->estDefinitivementValidee(), $objet);
        }
        $this->assertEqualsCanonicalizing(array_merge($this->valideesAttendues(), ['Archivee validee']),
            Demande::definitivementValidees()->pluck('objet')->all());
    }

    public function test_1_pdf_demandes_validees(): void
    {
        $demandes = $this->donneesPdf('etats.demandes.validees.pdf', 'etats.demandes.demandes_validees')['demandes'];

        $this->assertEqualsCanonicalizing($this->valideesAttendues(), $demandes->pluck('objet')->all());
    }

    public function test_2_excel_demandes_validees_meme_definition_que_le_pdf(): void
    {
        $lignes = (new DemandesValideesExport)->collection();

        $this->assertEqualsCanonicalizing($this->valideesAttendues(), $lignes->pluck('objet')->all());
        // Lot F : N° demande ajouté en première colonne, comme dans le PDF.
        $this->assertSame(['numero', 'objet', 'date', 'utilisateur', 'validation'], array_keys($lignes->first()));
        $this->assertSame(['Validée'], $lignes->pluck('validation')->unique()->values()->all());
        $this->assertSame(['N° demande', 'Objet', 'Date', 'Utilisateur', 'Validation'], (new DemandesValideesExport)->headings());

        $reponse = $this->actingAs($this->gestionnaire)->get(route('etats.demandes.validees.excel'));
        $reponse->assertOk();
        $this->assertMatchesRegularExpression('/^attachment; filename=demandes_validees_\d{8}_\d{6}\.xlsx$/', (string) $reponse->headers->get('content-disposition'));
    }

    public function test_3_pdf_demandes_par_service_colonne_validation(): void
    {
        $donnees = $this->donneesPdf('etats.demandes.par_service.pdf', 'etats.demandes.demandes_par_service');
        $html = view('etats.demandes.demandes_par_service', $donnees)->render();

        // Toutes les demandes non archivées restent listées (filtre inchangé) ; seule la colonne change.
        $this->assertEqualsCanonicalizing(array_keys($this->attendu), $donnees['demandes']->pluck('objet')->all());
        foreach ($this->attendu as $objet => $validee) {
            $this->assertMatchesRegularExpression('#'.preg_quote($objet, '#').'.*?<td>\s*'.($validee ? 'Validée' : 'Non validée').'\s*</td>#s', $html, $objet);
        }
        $this->assertSame(count($this->valideesAttendues()), preg_match_all('#<td>\s*Validée\s*</td>#', $html));
        $this->assertSame(count($this->attendu) - count($this->valideesAttendues()), preg_match_all('#<td>\s*Non validée\s*</td>#', $html));
    }

    public function test_4_export_liste_des_demandes_excel_et_csv(): void
    {
        $lignes = (new DemandesExport)->collection()->keyBy('objet');

        $this->assertEqualsCanonicalizing(array_keys($this->attendu), $lignes->keys()->all(), 'Filtre existant (non archivées) inchangé');
        foreach ($this->attendu as $objet => $validee) {
            $this->assertSame($validee ? 'Validée' : 'En attente', $lignes[$objet]['validation'], $objet);
        }
        $this->assertSame(['numero', 'objet', 'date', 'utilisateur', 'validation', 'description'], array_keys($lignes->first()));
        $this->assertSame(['Numéro', 'Objet', 'Date', 'Utilisateur', 'Validation', 'Description'], (new DemandesExport)->headings());

        // Les deux formats passent par la même classe ; routes et droits inchangés.
        $this->actingAs($this->gestionnaire)->get(route('demandes.export.excel'))->assertOk();
        $csv = $this->actingAs($this->gestionnaire)->get(route('demandes.export.csv'));
        $csv->assertOk();
        $this->assertStringContainsString('.csv', (string) $csv->headers->get('content-disposition'));
        $this->actingAs($this->demandeur)->get(route('demandes.export.csv'))->assertForbidden();
    }

    public function test_5_excel_demandes_par_service_coherent_avec_le_pdf(): void
    {
        $lignes = (new DemandesParServiceExport)->collection()->keyBy('objet');

        // Colonnes, en-têtes et filtre existant (non archivées) inchangés.
        $this->assertEqualsCanonicalizing(array_keys($this->attendu), $lignes->keys()->all());
        // Lot F : N° demande ajouté en première colonne, comme dans le PDF.
        $this->assertSame(['numero', 'objet', 'date', 'utilisateur', 'service', 'validation'], array_keys($lignes->first()));
        $this->assertSame(['N° demande', 'Objet', 'Date', 'Utilisateur', 'Service', 'Validation'], (new DemandesParServiceExport)->headings());

        // validation_finale = 0 ou 1, y compris rejet puis remise en préparation (vraie action) et validation finale (vraie action).
        foreach ($this->attendu as $objet => $validee) {
            $this->assertSame($validee ? 'Validée' : 'Non validée', $lignes[$objet]['validation'], $objet);
        }
        $this->assertSame('Non validée', $lignes['A rejeter']['validation'], 'Rejetée puis remise en préparation');
        $this->assertSame('Validée', $lignes['A valider']['validation'], 'Validation finale');

        // Cohérence ligne à ligne avec le PDF « par service » (même libellé pour chaque demande).
        $html = view('etats.demandes.demandes_par_service',
            $this->donneesPdf('etats.demandes.par_service.pdf', 'etats.demandes.demandes_par_service'))->render();
        foreach ($lignes as $objet => $ligne) {
            $this->assertMatchesRegularExpression('#'.preg_quote($objet, '#').'.*?<td>\s*'.preg_quote($ligne['validation'], '#').'\s*</td>#s', $html, "PDF et Excel : $objet");
        }

        // Téléchargement Excel inchangé (route hors menu, droits voir-etats).
        $reponse = $this->actingAs($this->gestionnaire)->get(route('etats.demandes.par_service.excel'));
        $reponse->assertOk();
        $this->assertMatchesRegularExpression('/^attachment; filename=demandes_par_service_\d{8}_\d{6}\.xlsx$/', (string) $reponse->headers->get('content-disposition'));
        $this->actingAs($this->demandeur)->get(route('etats.demandes.par_service.excel'))->assertForbidden();
    }

    public function test_coherence_des_quatre_sorties(): void
    {
        $pdfValidees = $this->donneesPdf('etats.demandes.validees.pdf', 'etats.demandes.demandes_validees')['demandes']->pluck('objet')->sort()->values()->all();
        $excelValidees = (new DemandesValideesExport)->collection()->pluck('objet')->sort()->values()->all();
        $parService = $this->donneesPdf('etats.demandes.par_service.pdf', 'etats.demandes.demandes_par_service')['demandes']
            ->filter(fn ($d) => $d->estDefinitivementValidee())->pluck('objet')->sort()->values()->all();
        $liste = (new DemandesExport)->collection()->where('validation', 'Validée')->pluck('objet')->sort()->values()->all();
        $parServiceExcel = (new DemandesParServiceExport)->collection()->where('validation', 'Validée')->pluck('objet')->sort()->values()->all();

        $attendu = collect($this->valideesAttendues())->sort()->values()->all();
        $this->assertSame($attendu, $pdfValidees, 'PDF « Demandes validées »');
        $this->assertSame($attendu, $excelValidees, 'Excel « Demandes validées »');
        $this->assertSame($attendu, $parService, 'PDF « par service », colonne Validation');
        $this->assertSame($attendu, $liste, 'Export Excel/CSV de la liste, colonne Validation');
        $this->assertSame($attendu, $parServiceExcel, 'Excel « par service », colonne Validation');
    }

    public function test_aucune_validee_message_d_absence_et_autorisations_inchangees(): void
    {
        Demande::query()->update(['validation_finale' => 0]);

        $this->actingAs($this->gestionnaire)->withHeaders([ReponsePdf::EN_TETE_VISIONNEUSE => '1', 'Accept' => 'application/json, application/pdf'])
            ->get(route('etats.demandes.validees.pdf'))->assertStatus(422)->assertJsonPath('statut', 'aucune_donnee');
        $this->flushHeaders();

        // Droits d'accès inchangés : réservés à voir-etats.
        $this->actingAs($this->demandeur)->get(route('etats.demandes.validees.pdf'))->assertForbidden();
        $this->actingAs($this->demandeur)->get(route('etats.demandes.validees.excel'))->assertForbidden();
        $this->actingAs($this->demandeur)->get(route('etats.demandes.par_service.pdf'))->assertForbidden();
    }
}
