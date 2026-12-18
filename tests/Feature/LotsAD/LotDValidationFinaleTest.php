<?php

namespace Tests\Feature\LotsAD;

use App\Demandes\JournalDemandes;
use App\Models\Agence;
use App\Models\Article;
use App\Models\ArticleDemande;
use App\Models\Demande;
use App\Models\HistoriqueDemande;
use App\Models\User;
use Database\Seeders\RolesAndPermissionsSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;
use Tests\Support\EtatStockHistorique;

/**
 * E5 : lot D (D1 stock disponible pour le valideur final, D2 et D3 rejet
 * final renvoyé au gestionnaire, D4 quantités et historique conservés, D5
 * jamais sur sa propre demande, étapes et accès directs protégés).
 */
class LotDValidationFinaleTest extends TestCase
{
    use RefreshDatabase;

    private const STOCK = 4321;

    private Agence $agence;

    private User $demandeur;

    private User $superieur;

    private User $gestionnaire;

    private User $validateur;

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
        $this->article = EtatStockHistorique::fabrique(['stock_disponible' => self::STOCK, 'libelle' => 'Toner']);
    }

    private function compte(string|array $roles, array $attr = []): User
    {
        $u = User::factory()->create(array_merge(['agence_id' => $this->agence->id], $attr));
        $u->assignRole($roles);

        return $u;
    }

    /** Demande soumise, validée par le supérieur et le gestionnaire (8 accordés sur 10). */
    private function enValidationFinale(?User $auteur = null, string $objet = 'Toners'): Demande
    {
        $auteur ??= $this->demandeur;
        $this->actingAs($auteur)->post(route('demandes.store'), ['objet' => $objet, 'description' => 'x']);
        $d = Demande::latest('id')->first();
        $this->actingAs($auteur)->from('/x')->post(route('article_demande.store'), ['demande_id' => $d->id, 'article_id' => $this->article->id, 'quantite' => 10]);
        $this->actingAs($auteur)->put(route('demandes.soumettre', $d));
        $this->actingAs($this->superieur)->from('/x')->put(route('demandes.valider.superieur', $d));
        $this->actingAs($this->gestionnaire)->from('/x')->put(route('demandes.valider', $d), ['quantite_accordee' => [$this->article->id => 8]]);

        return $d->fresh();
    }

    private function rejeterFinale(Demande $d, string $motif = 'Quantité trop élevée')
    {
        return $this->actingAs($this->validateur)->from('/x')->put(route('demandes.rejet.finale', $d), ['motif_rejet' => $motif]);
    }

    // ---------------- D1 ----------------

    public function test_d1_colonne_stock_disponible_apres_quantite_accordee_pour_le_valideur_final(): void
    {
        $d = $this->enValidationFinale();
        $this->assertSame('En attente validation finale', $d->statut);

        $html = $this->actingAs($this->validateur)->get(route('demandes.show', $d))->assertOk()->getContent();
        $this->assertMatchesRegularExpression('#<th>Quantité accordée</th>\s*<th>Stock disponible</th>#', $html);
        $this->assertStringContainsString('>'.self::STOCK.'</span>', $html);

        // Jamais pour le demandeur, ni une fois l'étape franchie.
        $this->assertStringNotContainsString((string) self::STOCK, $this->actingAs($this->demandeur)->get(route('demandes.show', $d))->getContent());
        $this->actingAs($this->validateur)->from('/x')->put(route('demandes.validation.finale', $d))->assertSessionHas('success');
        $this->assertStringNotContainsString('<th>Stock disponible</th>', $this->actingAs($this->validateur)->get(route('demandes.show', $d))->getContent());

        // Jamais sur sa propre demande (valideur final demandeur).
        $propre = $this->enValidationFinale($this->validateur, 'Propre');
        $html = $this->actingAs($this->validateur)->get(route('demandes.show', $propre))->getContent();
        $this->assertStringNotContainsString('<th>Stock disponible</th>', $html);
        $this->assertStringNotContainsString('id="actions-demande"', $html);
    }

    // ---------------- D2, D3, D4 ----------------

    public function test_d2_d4_rejet_final_vers_le_gestionnaire_quantites_et_listes(): void
    {
        $d = $this->enValidationFinale();
        $this->rejeterFinale($d)->assertSessionHas('success', 'Demande rejetée.');
        $d->refresh();

        $this->assertSame('En attente gestionnaire', $d->statut);
        $this->assertSame(1, (int) $d->validation_superieur, 'Validation du supérieur conservée.');
        $this->assertSame(8, (int) $d->articles()->first()->quantite_accordee, 'D4 : jamais remise à zéro.');
        $this->assertSame(10, (int) $d->articles()->first()->quantite);
        $dernier = HistoriqueDemande::where('demande_id', $d->id)->latest('id')->first();
        $this->assertSame([JournalDemandes::REJET_FINAL, 'Quantité trop élevée', 'En attente validation finale', 'En attente gestionnaire', $this->validateur->id],
            [$dernier->action, $dernier->motif, $dernier->statut_avant, $dernier->statut_apres, (int) $dernier->effectue_par]);
        $this->assertSame($dernier->id, $d->motifRejetActif()?->id, 'Motif actif identifiable.');

        // Listes du valideur final : plus « en attente », bien « rejetée ».
        $vue = $this->actingAs($this->validateur)->get(route('demandes.validation.finale.index'))->assertOk();
        $this->assertNotContains($d->id, $vue->viewData('enAttente')->pluck('id')->all());
        $this->assertContains($d->id, $vue->viewData('rejetees')->pluck('id')->all());
        // Listes du gestionnaire : « en attente » avec le repère du rejet final, pas « traitée ».
        $vue = $this->actingAs($this->gestionnaire)->get(route('demandes.gestionnaire'))->assertOk();
        $this->assertContains($d->id, $vue->viewData('enAttente')->pluck('id')->all());
        $this->assertNotContains($d->id, $vue->viewData('traitees')->pluck('id')->all());
        $this->assertNotContains($d->id, $vue->viewData('rejetees')->pluck('id')->all());
        $this->assertStringContainsString('Rejet final : à corriger', $vue->getContent());

        // Détail : le gestionnaire voit ses actions et le stock.
        $html = $this->actingAs($this->gestionnaire)->get(route('demandes.show', $d))->getContent();
        $this->assertStringContainsString('id="decisionGestionnaireModal"', $html);
        $this->assertStringContainsString(route('demandes.rejeter.gestionnaire', $d), $html);
        $this->assertStringContainsString('name="motif_modification"', $html);
        $this->assertStringContainsString('<th>Stock disponible</th>', $html);

        // Indicateur du valideur final : un rejet final en cours.
        $donnees = app(\App\TableauxDeBord\Espaces\ValidateurDemande::class)->donnees($this->validateur, request());
        $this->assertSame(1, $donnees['indicateurs']['rejets']);
    }

    public function test_d3_le_gestionnaire_rejette_vers_le_demandeur_apres_un_rejet_final(): void
    {
        $d = $this->enValidationFinale();
        $this->rejeterFinale($d);
        $this->actingAs($this->gestionnaire)->from('/x')->put(route('demandes.rejeter.gestionnaire', $d), ['commentaire' => 'Besoin à préciser'])
            ->assertSessionHas('success');
        $d->refresh();
        $this->assertSame('En préparation', $d->statut);
        $this->assertSame('Besoin à préciser', $d->motifRejetActif()->motif);
        $this->assertSame(
            [JournalDemandes::REJET_FINAL, JournalDemandes::REJET_GESTIONNAIRE],
            HistoriqueDemande::where('demande_id', $d->id)->orderBy('id')->pluck('action')->slice(-2)->values()->all()
        );
        // Le demandeur corrige et soumet à nouveau : circuit complet depuis le supérieur.
        $this->actingAs($this->demandeur)->put(route('demandes.soumettre', $d))->assertRedirect(route('mes.demandes'));
        $this->assertSame('En attente supérieur', $d->fresh()->statut);
    }

    // ---------------- D5 ----------------

    public function test_d5_jamais_sur_sa_propre_demande_etapes_et_acces_directs(): void
    {
        $toutPuissant = $this->compte(['Demandeur', 'Superieur', 'Gestionnaire', 'ValidateurDemande', 'SuperAdmin'], ['superieur' => 1]);
        $propre = Demande::factory()->create(['user_id' => $toutPuissant->id, 'statut' => 'En attente validation finale',
            'validation_superieur' => 1, 'validation_gestionnaire' => 1]);
        ArticleDemande::factory()->create(['demande_id' => $propre->id, 'article_id' => $this->article->id, 'quantite' => 2, 'quantite_accordee' => 2]);
        $this->actingAs($toutPuissant)->put(route('demandes.validation.finale', $propre))->assertForbidden();
        $this->actingAs($toutPuissant)->put(route('demandes.rejet.finale', $propre), ['motif_rejet' => 'x'])->assertForbidden();
        $this->actingAs($toutPuissant)->put(route('demandes.valider', $propre), ['quantite_accordee' => [$this->article->id => 1], 'motif_modification' => 'x'])->assertForbidden();

        // Étape non respectée par accès direct : saisie du gestionnaire hors de ses étapes.
        $hors = Demande::factory()->create(['user_id' => $this->demandeur->id, 'statut' => 'En préparation', 'validation_superieur' => 1]);
        ArticleDemande::factory()->create(['demande_id' => $hors->id, 'article_id' => $this->article->id, 'quantite' => 2]);
        $this->actingAs($this->gestionnaire)->put(route('demandes.valider', $hors), ['quantite_accordee' => [$this->article->id => 1]])->assertForbidden();
        $this->assertNull($hors->articles()->first()->quantite_accordee);

        // Rejet final hors de l'étape : refusé, aucun événement.
        $d = $this->enValidationFinale();
        $this->rejeterFinale($d);
        $nb = HistoriqueDemande::where('demande_id', $d->id)->count();
        $this->rejeterFinale($d)->assertForbidden();
        $this->actingAs($this->validateur)->put(route('demandes.validation.finale', $d))->assertSessionHas('error');
        $this->assertSame($nb, HistoriqueDemande::where('demande_id', $d->id)->count());
    }

    // ---------------- Compatibilité ----------------

    public function test_rejet_final_anterieur_au_lot_d_reste_a_corriger_par_le_demandeur(): void
    {
        // Ancienne règle : rejet final enregistré avec remise « En préparation ».
        $ancien = Demande::factory()->create(['user_id' => $this->demandeur->id, 'statut' => 'En préparation']);
        HistoriqueDemande::create(['demande_id' => $ancien->id, 'action' => JournalDemandes::REJET_FINAL, 'etape' => 'validation_finale',
            'statut_avant' => 'En attente validation finale', 'statut_apres' => 'En préparation', 'motif' => 'ANCIEN REJET', 'effectue_par' => $this->validateur->id]);

        $this->assertSame('ANCIEN REJET', $ancien->motifRejetActif()?->motif);
        $rejets = app(\App\TableauxDeBord\Espaces\Demandeur::class)->donnees($this->demandeur, request())['rejets'];
        $this->assertSame(['ANCIEN REJET'], array_column($rejets, 'motif'));
        $this->assertSame(1, Demande::rejeteeActuellementPar(JournalDemandes::REJET_FINAL)->count());
    }
}
