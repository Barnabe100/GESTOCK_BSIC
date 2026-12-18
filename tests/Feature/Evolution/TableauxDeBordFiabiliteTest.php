<?php

namespace Tests\Feature\Evolution;

use App\Demandes\JournalDemandes;
use App\Models\Agence;
use App\Models\Article;
use App\Models\ArticleDemande;
use App\Models\Commande;
use App\Models\Demande;
use App\Models\Departement;
use App\Models\Fournisseur;
use App\Models\HistoriqueDemande;
use App\Models\User;
use Database\Seeders\RolesAndPermissionsSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;
use Tests\Support\EtatStockHistorique;

/**
 * Fiabilité des indicateurs des tableaux de bord, périmètres et
 * confidentialité. Mis à jour avec les tableaux de bord par profil (dossier
 * de validation, version 4) : les mêmes garanties (aucun doublon, archives
 * exclues, articles archivés exclus du stock critique, articles regroupés
 * par article, périodes bornées, confidentialité) sont vérifiées sur les
 * nouveaux indicateurs.
 */
class TableauxDeBordFiabiliteTest extends TestCase
{
    use RefreshDatabase;

    private const CLOTUREE = 'Livrée - Demande clôturée';

    private Agence $agence;

    private User $demandeur;

    private User $gestionnaire;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed(RolesAndPermissionsSeeder::class);
        $this->agence = Agence::factory()->create();
        $this->demandeur = $this->compte('Demandeur');
        $this->gestionnaire = $this->compte(['Demandeur', 'Gestionnaire']);
    }

    private function compte(string|array $roles, array $attr = [], ?Agence $agence = null): User
    {
        $u = User::factory()->create(array_merge(['agence_id' => ($agence ?? $this->agence)->id], $attr));
        $u->assignRole($roles);

        return $u;
    }

    private function demande(string $statut, array $attr = []): Demande
    {
        $valide = in_array($statut, [self::CLOTUREE, 'En attente livraison', 'En attente réception demandeur'], true) ? 1 : 0;

        return Demande::factory()->create(array_merge(['user_id' => $this->demandeur->id, 'statut' => $statut, 'date' => now()->toDateString(),
            'validation_superieur' => $valide, 'validation_gestionnaire' => $valide, 'validation_finale' => $valide, 'archiver' => 0,
            'date_reception' => $statut === self::CLOTUREE ? now() : null], $attr));
    }

    private function commande(array $attr = []): Commande
    {
        return Commande::forceCreate(array_merge(['numero_bon_commande' => 'BC-'.uniqid(), 'date' => now()->toDateString(), 'montant' => 100,
            'fournisseur_id' => Fournisseur::factory()->create()->id, 'statut' => 'Validée', 'validation' => 1, 'validee_le' => now(), 'livraison' => 0, 'archiver' => 0,
            'date_livraison' => ($attr['livraison'] ?? 0) ? now()->toDateString() : null], $attr));
    }

    private function donnees(User $qui): array
    {
        return $this->actingAs($qui)->get(route('dashboard'))->assertOk()->original->getData()['d'];
    }

    public function test_demandes_cloturees_et_commandes_livrees_sans_doublon_ni_archive(): void
    {
        $comptees = [$this->demande(self::CLOTUREE, ['objet' => 'C1']), $this->demande(self::CLOTUREE, ['objet' => 'C2'])];
        $this->demande(self::CLOTUREE, ['archiver' => 1]);                      // archivée
        $rejetee = $this->demande('En préparation', ['objet' => 'Rejetée']);    // rejetée (retour en préparation)
        HistoriqueDemande::forceCreate(['demande_id' => $rejetee->id, 'action' => JournalDemandes::REJET_SUPERIEUR, 'etape' => 'superieur',
            'statut_avant' => 'En attente supérieur', 'statut_apres' => 'En préparation', 'motif' => 'x', 'created_at' => now()]);
        $this->demande('En attente supérieur');                                  // en attente de validation
        $this->demande('En attente livraison');                                  // validée, non clôturée
        // Plusieurs lignes et événements sur une demande clôturée : aucun doublon.
        foreach (range(1, 3) as $i) {
            ArticleDemande::factory()->create(['demande_id' => $comptees[0]->id, 'article_id' => Article::factory()->create()->id, 'quantite' => 1]);
        }

        $livrees = [$this->commande(['livraison' => 1]), $this->commande(['livraison' => 1])];
        $this->commande(['livraison' => 0]);                                    // non livrée
        $this->commande(['livraison' => 0, 'statut' => 'Partiellement livrée']); // partielle
        $this->commande(['livraison' => 1, 'archiver' => 1]);                   // archivée

        // SuperAdmin (organisation) et Consultant (son entité ; commandes de l'organisation).
        $sa = $this->donnees($this->compte('SuperAdmin'));
        $this->assertSame(2, $sa['indicateurs']['cloturees'], 'Demandes clôturées non archivées');
        $this->assertSame(2, $sa['indicateurs']['commandes_livrees'], 'Commandes livrées non archivées');
        $this->assertSame(['preparation' => 1, 'superieur' => 1, 'livraison' => 1], [
            'preparation' => $sa['circuit']['preparation']['total'], 'superieur' => $sa['circuit']['superieur']['total'], 'livraison' => $sa['circuit']['livraison']['total']]);

        $c = $this->donnees($this->compte(['Demandeur', 'Consultant']));
        $this->assertSame(2, $c['indicateurs']['cloturees_entite'], 'Demandes clôturées non archivées');
        $this->assertSame(2, $c['indicateurs']['commandes_receptionnees'], 'Commandes livrées non archivées');
        $this->assertCount(2, $livrees);
    }

    public function test_montant_stock_critique_top_articles_et_graphiques(): void
    {
        $this->commande(['montant' => 1000]);
        $this->commande(['montant' => 500, 'archiver' => 1]);
        EtatStockHistorique::fabrique(['libelle' => 'Critique', 'stock_disponible' => 1, 'stock_securite' => 5]);
        EtatStockHistorique::fabrique(['libelle' => 'Critique archivé', 'stock_disponible' => 0, 'stock_securite' => 5, 'archiver' => 1]);
        EtatStockHistorique::fabrique(['libelle' => 'Correct', 'stock_disponible' => 50, 'stock_securite' => 5]);

        // Deux articles de même libellé ; une demande archivée ; une ligne archivée.
        [$x, $y] = [EtatStockHistorique::fabrique(['libelle' => 'Stylo', 'stock_disponible' => 50]), EtatStockHistorique::fabrique(['libelle' => 'Stylo', 'stock_disponible' => 50])];
        $d = $this->demande('En attente supérieur');
        ArticleDemande::factory()->create(['demande_id' => $d->id, 'article_id' => $x->id, 'quantite' => 7]);
        ArticleDemande::factory()->create(['demande_id' => $d->id, 'article_id' => $y->id, 'quantite' => 4]);
        ArticleDemande::factory()->create(['demande_id' => $this->demande('En attente supérieur', ['archiver' => 1])->id, 'article_id' => $y->id, 'quantite' => 100]);
        ArticleDemande::factory()->create(['demande_id' => $d->id, 'article_id' => EtatStockHistorique::fabrique(['libelle' => 'Ligne archivée', 'stock_disponible' => 50])->id, 'quantite' => 90, 'archiver' => 1]);

        // Année précédente : exclue des graphiques mensuels.
        $this->demande('En attente supérieur', ['date' => now()->subYear()->toDateString()]);
        $this->commande(['date' => now()->subYear()->toDateString(), 'validee_le' => now()->subYear(), 'montant' => 0]);

        $g = $this->donnees($this->gestionnaire);
        $this->assertEquals(1000, $g['finances']['total'], 'Commandes archivées exclues du montant.');
        $this->assertSame(1, $g['indicateurs']['critiques']);
        $this->assertSame(['Critique'], array_column($g['alertes_stock'], 'libelle'));

        // Articles les plus demandés (Consultant, son entité) : regroupés par ARTICLE.
        $c = $this->donnees($this->compte(['Demandeur', 'Consultant']));
        $this->assertSame([['Stylo', 7], ['Stylo', 4]], array_map(fn ($l) => [$l['libelle'], $l['quantite']], $c['top_articles']));

        // Tendances (SuperAdmin) : douze mois glissants, archives et année précédente exclues.
        $sa = $this->donnees($this->compte('SuperAdmin'));
        $this->assertSame(1, $sa['tendances']['demandes'][11]);
        $this->assertSame(1, array_sum($sa['tendances']['demandes']));
        $this->assertSame(1, array_sum($sa['tendances']['commandes']));
    }

    public function test_confidentialite_consultant_et_demandeur(): void
    {
        $this->commande(['montant' => 98765432, 'livraison' => 1]);
        EtatStockHistorique::fabrique(['stock_disponible' => 1, 'stock_securite' => 5, 'libelle' => 'Article critique témoin']);
        $consultant = $this->compte(['Demandeur', 'Consultant']);

        // Consultant : ni montant global ni nombre d'utilisateurs, ni calculés ni transmis.
        $reponse = $this->actingAs($consultant)->get(route('dashboard'))->assertOk();
        $this->assertArrayNotHasKey('finances', $reponse->original->getData()['d']);
        $this->assertArrayNotHasKey('comptes', $reponse->original->getData()['d']);
        $this->assertStringNotContainsString('98 765 432', $reponse->getContent());
        $this->assertStringNotContainsString('Comptes actifs', $reponse->getContent());

        // Demandeur seul : son tableau de bord, aucune donnée de stock ni globale.
        $page = $this->actingAs($this->demandeur)->get(route('dashboard'))->assertOk();
        $this->assertSame('demandeur', $page->original->getData()['espace']);
        $this->assertStringNotContainsString('Article critique témoin', $page->getContent());
        $this->assertStringNotContainsString('98 765 432', $page->getContent());
    }

    public function test_perimetres_collegues_reception_et_absence_d_actions_non_autorisees(): void
    {
        $dep = Departement::factory()->create(['agence_id' => $this->agence->id]);
        $proprietaire = $this->compte('Demandeur', ['departement_id' => $dep->id]);
        $collegue = $this->compte('Demandeur', ['departement_id' => $dep->id]);
        $etranger = $this->compte('Demandeur', [], Agence::factory()->create());
        $d = Demande::factory()->create(['user_id' => $proprietaire->id, 'statut' => 'En préparation', 'objet' => 'Avant']);
        ArticleDemande::factory()->create(['demande_id' => $d->id, 'article_id' => Article::factory()->create()->id, 'quantite' => 1]);

        // Consultation par un collègue (même en préparation), refus hors périmètre.
        $this->actingAs($collegue)->get(route('demandes.show', $d))->assertOk();
        $this->actingAs($etranger)->get(route('demandes.show', $d))->assertForbidden();

        // Aucune modification, soumission, validation ni rejet par le collègue.
        $this->actingAs($collegue)->put(route('demandes.update', $d), ['objet' => 'Modifié'])->assertForbidden();
        $this->actingAs($collegue)->put(route('demandes.soumettre', $d))->assertForbidden();
        $d->forceFill(['statut' => 'En attente supérieur'])->save();
        $this->actingAs($collegue)->put(route('demandes.valider.superieur', $d))->assertForbidden();
        $this->actingAs($collegue)->put(route('demandes.rejeter.superieur', $d), ['commentaire' => 'x'])->assertForbidden();
        $this->assertSame(['En attente supérieur', 'Avant'], [$d->fresh()->statut, $d->fresh()->objet]);

        // Confirmation de réception par un collègue, tracée (compte et journal).
        $d->forceFill(['statut' => 'En attente réception demandeur', 'validation_superieur' => 1, 'validation_gestionnaire' => 1,
            'validation_finale' => 1, 'livraison' => 1])->save();
        $this->actingAs($etranger)->put(route('demandes.confirmer.reception', $d), ['commentaire' => 'x'])->assertForbidden();
        $this->actingAs($collegue)->from('/x')->put(route('demandes.confirmer.reception', $d), ['commentaire' => 'Reçu au service'])
            ->assertSessionHas('success');
        $d->refresh();
        $this->assertSame([self::CLOTUREE, $collegue->id], [$d->statut, (int) $d->reception_par]);
        $evt = HistoriqueDemande::where('demande_id', $d->id)->where('action', JournalDemandes::RECEPTION)->sole();
        $this->assertSame([$collegue->id, 'Reçu au service'], [(int) $evt->effectue_par, $evt->motif]);
    }
}
