<?php

namespace Tests\Feature\LotsAD;

use App\Exports\DemandesExport;
use App\Http\Controllers\DemandeController;
use App\Models\Agence;
use App\Models\Article;
use App\Models\Demande;
use App\Models\User;
use App\Support\FormatDate;
use Database\Seeders\RolesAndPermissionsSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Maatwebsite\Excel\Facades\Excel;
use PhpOffice\PhpSpreadsheet\IOFactory;
use Tests\TestCase;
use Tests\Support\EtatStockHistorique;

/**
 * E1 : lot A (A1 message après création, A2 dates jj-mm-aaaa, A3 décisions
 * depuis le détail, A4 colonne « Dernière action », A5 réceptions des
 * collègues). Parcours HTTP réels sur gestok_test, données fictives.
 */
class LotAErgonomieTest extends TestCase
{
    use RefreshDatabase;

    private Agence $agence;

    private User $demandeur;

    private User $collegue;

    private User $superieur;

    private User $gestionnaire;

    private User $validateur;

    private Article $article;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed(RolesAndPermissionsSeeder::class);
        Carbon::setTestNow('2026-03-05 09:30:00');
        $this->agence = Agence::factory()->create();
        $this->demandeur = $this->compte('Demandeur', ['prenom' => 'Awa', 'name' => 'DEMANDEUSE']);
        $this->collegue = $this->compte('Demandeur', ['prenom' => 'Paul', 'name' => 'COLLEGUE']);
        $this->superieur = $this->compte(['Demandeur', 'Superieur'], ['superieur' => 1]);
        $this->gestionnaire = $this->compte(['Demandeur', 'Gestionnaire']);
        $this->validateur = $this->compte(['Demandeur', 'ValidateurDemande']);
        $this->article = EtatStockHistorique::fabrique(['stock_disponible' => 50, 'libelle' => 'Ramette']);
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        parent::tearDown();
    }

    private function compte(string|array $roles, array $attr = [], ?Agence $agence = null): User
    {
        $u = User::factory()->create(array_merge(['agence_id' => ($agence ?? $this->agence)->id, 'departement_id' => null], $attr));
        $u->assignRole($roles);

        return $u;
    }

    private function demandeSoumise(?User $auteur = null): Demande
    {
        $auteur ??= $this->demandeur;
        $this->actingAs($auteur)->post(route('demandes.store'), ['objet' => 'Fournitures', 'description' => 'x']);
        $d = Demande::latest('id')->first();
        $this->actingAs($auteur)->from('/x')->post(route('article_demande.store'),
            ['demande_id' => $d->id, 'article_id' => $this->article->id, 'quantite' => 10])->assertSessionHas('success');
        $this->actingAs($auteur)->put(route('demandes.soumettre', $d));

        return $d->fresh();
    }

    private function jusquA(Demande $d, string $etape): Demande
    {
        $this->actingAs($this->superieur)->from('/x')->put(route('demandes.valider.superieur', $d))->assertSessionHas('success');
        if ($etape === 'gestionnaire') {
            return $d->fresh();
        }
        $this->actingAs($this->gestionnaire)->from('/x')->put(route('demandes.valider', $d), ['quantite_accordee' => [$this->article->id => 8]])->assertSessionHas('success');
        if ($etape === 'finale') {
            return $d->fresh();
        }
        $this->actingAs($this->validateur)->from('/x')->put(route('demandes.validation.finale', $d))->assertSessionHas('success');
        $this->actingAs($this->gestionnaire)->from('/x')->post(route('demandes.livrer', $d))->assertSessionHas('success');

        return $d->fresh();
    }

    private function detail(User $u, Demande $d): string
    {
        return $this->actingAs($u)->get(route('demandes.show', $d))->assertOk()->getContent();
    }

    // ---------------- A1 ----------------

    public function test_a1_message_d_accompagnement_apres_la_creation_seulement(): void
    {
        $this->actingAs($this->demandeur)->post(route('demandes.store'), ['objet' => 'Fournitures', 'description' => 'x'])
            ->assertRedirect(route('mes.demandes'))
            ->assertSessionHas('accompagnement', DemandeController::MESSAGE_APRES_CREATION);

        // Affiché une fois, sous la confirmation, puis plus jamais.
        $page = $this->actingAs($this->demandeur)->get(route('mes.demandes'))->assertOk()->getContent();
        $this->assertStringContainsString(e(DemandeController::MESSAGE_APRES_CREATION), $page);
        $this->assertLessThan(strpos($page, e(DemandeController::MESSAGE_APRES_CREATION)), strpos($page, 'Demande créée'));
        $this->actingAs($this->demandeur)->get(route('mes.demandes'))->assertDontSee(DemandeController::MESSAGE_APRES_CREATION);

        // Aucune autre action ne pose ce message (soumission, ajout d'article).
        $d = Demande::latest('id')->first();
        $this->actingAs($this->demandeur)->from('/x')->post(route('article_demande.store'),
            ['demande_id' => $d->id, 'article_id' => $this->article->id, 'quantite' => 2])->assertSessionMissing('accompagnement');
        $this->actingAs($this->demandeur)->put(route('demandes.soumettre', $d))->assertSessionMissing('accompagnement');
    }

    // ---------------- A2 ----------------

    public function test_a2_methode_centrale_de_formatage(): void
    {
        $this->assertSame('05-03-2026', FormatDate::jour('2026-03-05'));
        $this->assertSame('05-03-2026', FormatDate::jour(Carbon::parse('2026-03-05 18:45:00')));
        $this->assertSame('05-03-2026 18:45', FormatDate::jourHeure('2026-03-05 18:45:12'));
        $this->assertSame('—', FormatDate::jour(null));
        $this->assertSame('', FormatDate::jour('', ''));
        $this->assertSame('—', FormatDate::jourHeure('pas une date'));
        $this->assertSame('dd-mm-yyyy', FormatDate::EXCEL);
    }

    public function test_a2_dates_affichees_en_jj_mm_aaaa_dans_les_ecrans(): void
    {
        $d = $this->demandeSoumise();

        $liste = $this->actingAs($this->demandeur)->get(route('mes.demandes'))->assertOk()->getContent();
        $this->assertStringContainsString('05-03-2026', $liste);
        $this->assertStringNotContainsString('05/03/2026', $liste);
        // Le tri du tableau reste chronologique (valeur brute AAAA-MM-JJ).
        $this->assertStringContainsString('data-order="2026-03-05"', $liste);

        $detail = $this->detail($this->demandeur, $d);
        $this->assertStringContainsString('05-03-2026', $detail);
        $this->assertStringNotContainsString('05/03/2026', $detail);
        $this->assertMatchesRegularExpression('/05-03-2026 09:30/', $detail, 'Historique : date et heure.');

        // Les champs de saisie de type date gardent le format AAAA-MM-JJ.
        $edition = $this->actingAs($this->demandeur)->get(route('demandes.edit', $d))->getContent();
        $this->assertStringContainsString('value="2026-03-05"', $edition);
    }

    public function test_a2_export_excel_en_vraies_dates_jj_mm_aaaa(): void
    {
        $this->demandeSoumise();
        $chemin = 'tests-lot-a/demandes.xlsx';
        Excel::store(new DemandesExport(), $chemin, 'local');
        $fichier = storage_path('app/'.$chemin);
        try {
            $cellule = IOFactory::load($fichier)->getActiveSheet()->getCell('C2');
            $this->assertIsFloat($cellule->getValue(), 'Vraie date Excel (nombre de série).');
            $this->assertSame('dd-mm-yyyy', $cellule->getStyle()->getNumberFormat()->getFormatCode());
            $this->assertSame('05-03-2026', $cellule->getFormattedValue());
        } finally {
            @unlink($fichier);
            @rmdir(dirname($fichier));
        }
    }

    // ---------------- A3 ----------------

    public function test_a3_superieur_decide_depuis_le_detail(): void
    {
        $d = $this->demandeSoumise();

        $html = $this->detail($this->superieur, $d);
        $this->assertStringContainsString(route('demandes.valider.superieur', $d), $html);
        $this->assertStringContainsString(route('demandes.rejeter.superieur', $d), $html);
        // Aucun bouton de décision pour le demandeur ni pour un acteur d'une autre étape.
        // (Lot E1.3 : le propriétaire peut voir « Modifier » ; jamais une décision.)
        $html = $this->detail($this->demandeur, $d);
        $this->assertStringNotContainsString(route('demandes.valider.superieur', $d), $html);
        $this->assertStringNotContainsString(route('demandes.rejeter.superieur', $d), $html);
        $this->assertStringNotContainsString(route('demandes.validation.finale', $d), $this->detail($this->validateur, $d));

        // Rejet sans motif refusé côté serveur, puis rejet motivé depuis la fiche.
        $this->actingAs($this->superieur)->from(route('demandes.show', $d))->put(route('demandes.rejeter.superieur', $d), [])
            ->assertRedirect(route('demandes.show', $d))->assertSessionHas('error');
        $this->assertSame('En attente supérieur', $d->fresh()->statut);
        $this->actingAs($this->superieur)->from(route('demandes.show', $d))->put(route('demandes.valider.superieur', $d))
            ->assertRedirect(route('demandes.show', $d))->assertSessionHas('success');
        $this->assertSame('En attente gestionnaire', $d->fresh()->statut);
        // Étape franchie : plus de bouton pour le supérieur.
        $this->assertStringNotContainsString(route('demandes.valider.superieur', $d), $this->detail($this->superieur, $d));
    }

    public function test_a3_gestionnaire_puis_valideur_final_decident_depuis_le_detail(): void
    {
        $d = $this->jusquA($this->demandeSoumise(), 'gestionnaire');

        $html = $this->detail($this->gestionnaire, $d);
        $this->assertStringContainsString('id="decisionGestionnaireModal"', $html);
        $this->assertStringContainsString(route('demandes.rejeter.gestionnaire', $d), $html);
        $this->assertStringContainsString('name="quantite_accordee['.$this->article->id.']"', $html);

        $this->actingAs($this->gestionnaire)->from(route('demandes.show', $d))
            ->put(route('demandes.valider', $d), ['quantite_accordee' => [$this->article->id => 7]])
            ->assertRedirect(route('demandes.show', $d))->assertSessionHas('success');
        $this->assertSame('En attente validation finale', $d->fresh()->statut);

        $html = $this->detail($this->validateur, $d);
        $this->assertStringContainsString(route('demandes.validation.finale', $d), $html);
        $this->assertStringContainsString(route('demandes.rejet.finale', $d), $html);
        $this->assertStringContainsString('name="motif_rejet"', $html);
        $this->assertStringNotContainsString('id="decisionGestionnaireModal"', $this->detail($this->gestionnaire, $d));

        $this->actingAs($this->validateur)->from(route('demandes.show', $d))->put(route('demandes.validation.finale', $d))
            ->assertSessionHas('success');
        $this->assertSame('En attente livraison', $d->fresh()->statut);
        $this->assertStringNotContainsString('id="actions-demande"', $this->detail($this->validateur, $d));
    }

    public function test_a3_jamais_de_bouton_de_decision_sur_sa_propre_demande(): void
    {
        $chef = $this->compte(['Demandeur', 'Superieur', 'Gestionnaire', 'ValidateurDemande', 'SuperAdmin'], ['superieur' => 1]);
        $d = $this->demandeSoumise($chef);
        // (Lot E1.3 : « Modifier » reste proposé au propriétaire ; aucune décision.)
        $html = $this->detail($chef, $d);
        foreach (['demandes.valider.superieur', 'demandes.rejeter.superieur', 'demandes.valider', 'demandes.rejeter.gestionnaire', 'demandes.validation.finale', 'demandes.rejet.finale'] as $route) {
            $this->assertStringNotContainsString(route($route, $d), $html, $route);
        }
        $this->assertStringNotContainsString('data-action="valider"', $html);
        $this->assertStringNotContainsString('data-action="rejeter"', $html);
        $this->actingAs($chef)->from('/x')->put(route('demandes.valider.superieur', $d))->assertForbidden();
    }

    // ---------------- A4 ----------------

    public function test_a4_derniere_action_sur_deux_lignes_sans_troncature(): void
    {
        $this->demandeSoumise();
        $html = $this->actingAs($this->demandeur)->get(route('dashboard'))->assertOk()->getContent();
        $this->assertMatchesRegularExpression('#<td data-label="Dernière action" class="derniere-action">\s*.*?<span class="d-block text-nowrap small text-muted">05-03-2026</span>\s*<span class="d-block libelle-action">#s', $html);
        $this->assertStringContainsString('.tdb .derniere-action', $html);
        // Règle validée des tableaux de bord : aucune zone de défilement interne.
        $this->assertStringNotContainsString('table-responsive', substr($html, strpos($html, 'container-fluid mt-4 tdb'), 20000));
    }

    // ---------------- A5 ----------------

    public function test_a5_detail_pour_les_collegues_et_confirmation_sur_la_fiche(): void
    {
        $d = $this->jusquA($this->demandeSoumise(), 'livree');
        $this->assertSame('En attente réception demandeur', $d->statut);

        $tdb = $this->actingAs($this->collegue)->get(route('dashboard'))->assertOk()->getContent();
        $this->assertMatchesRegularExpression('#id="receptions-collegues".*?'.preg_quote($d->numero, '#').'.*?>Détail</a>#s', $tdb);
        $zone = substr($tdb, strpos($tdb, 'id="receptions-collegues"'), 2000);
        $this->assertStringNotContainsString('Confirmer…', $zone);

        // Fiche : bouton de confirmation pour le collègue de la même agence.
        $html = $this->detail($this->collegue, $d);
        $this->assertStringContainsString(route('demandes.confirmer.reception', $d), $html);
        $this->assertStringContainsString('Confirmer la réception pour Awa DEMANDEUSE', $html);

        // Règle inchangée : pas de confirmation pour un compte d'une autre agence et d'un autre département.
        $autre = $this->compte(['Demandeur', 'Gestionnaire'], [], Agence::factory()->create());
        $this->assertStringNotContainsString(route('demandes.confirmer.reception', $d), $this->detail($autre, $d));
        $this->actingAs($autre)->put(route('demandes.confirmer.reception', $d), ['commentaire' => 'Reçu'])->assertForbidden();

        // Commentaire obligatoire, puis confirmation réelle depuis la fiche.
        $this->actingAs($this->collegue)->from(route('demandes.show', $d))->put(route('demandes.confirmer.reception', $d), [])
            ->assertSessionHasErrors('commentaire');
        $this->actingAs($this->collegue)->from(route('demandes.show', $d))->put(route('demandes.confirmer.reception', $d), ['commentaire' => 'Reçu conforme'])
            ->assertRedirect(route('demandes.show', $d))->assertSessionHas('success');
        $d->refresh();
        $this->assertSame('Livrée - Demande clôturée', $d->statut);
        $this->assertSame($this->collegue->id, (int) $d->reception_par);
    }
}
