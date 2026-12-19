<?php

namespace Tests\Feature\Visionneuse;

use App\Http\Controllers\Etats\MessagesEtats;
use App\Models\Agence;
use App\Models\Article;
use App\Models\ArticleDemande;
use App\Models\Demande;
use App\Models\Departement;
use App\Models\MouvementStock;
use App\Models\Service;
use App\Models\User;
use App\Pdf\ReponsePdf;
use Barryvdh\DomPDF\Facade\Pdf;
use Database\Seeders\RolesAndPermissionsSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Log;
use RuntimeException;
use Tests\TestCase;
use Tests\Support\EtatStockHistorique;

/**
 * Visionneuse PDF centralisée : route sécurisée commune, refus rendus à la
 * visionneuse (aucune donnée, critères invalides, erreur technique, session
 * expirée, accès refusé), aucune mise en cache, autorisations inchangées.
 */
class VisionneusePdfTest extends TestCase
{
    use RefreshDatabase;

    private const PERIODE = ['date_debut' => '2026-01-01', 'date_fin' => '2026-12-31'];

    /** Les 10 générateurs PDF recensés : route => accessible depuis l'écran des états. */
    private const GENERATEURS = [
        'etats.stocks.pdf' => true,
        'etats.stocks_valorises.pdf' => true,
        'etats.entrees_stock.pdf' => true,
        'etats.sorties_stock.pdf' => true,
        'etats.stock_final.pdf' => true,
        // C-B (16-12-2026) : état des ajustements d'inventaire, même visionneuse et mêmes droits.
        'etats.ajustements_inventaire.pdf' => true,
        'etats.demandes.par_agence.pdf' => true,
        'etats.demandes.par_departement.pdf' => true,
        'etats.demandes.par_service.pdf' => false,
        'etats.articles.stock_par_article.pdf' => false,
        'etats.demandes.validees.pdf' => false,
    ];

    private User $gestionnaire;

    private Agence $agence;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed(RolesAndPermissionsSeeder::class);
        $this->agence = Agence::factory()->create();
        $dep = Departement::factory()->create(['agence_id' => $this->agence->id]);
        $srv = Service::factory()->create(['departement_id' => $dep->id]);
        $this->gestionnaire = $this->compte(['Gestionnaire'], ['departement_id' => $dep->id, 'service_id' => $srv->id]);

        $article = EtatStockHistorique::fabrique(['stock_initial' => 0, 'prix_unitaire' => 100]);
        $article->forceFill(['created_at' => '2026-01-01 08:00:00'])->saveQuietly();
        EtatStockHistorique::mouvement(['article_id' => $article->id, 'type' => 'ENTREE', 'quantite' => 10, 'prix_unitaire' => 100, 'motif' => 'Réception', 'date_mouvement' => '2026-05-10']);
        $demande = Demande::factory()->create(['user_id' => $this->gestionnaire->id, 'statut' => 'Livrée - Demande clôturée', 'date' => '2026-06-01']);
        ArticleDemande::factory()->create(['demande_id' => $demande->id, 'article_id' => $article->id, 'quantite' => 2, 'quantite_accordee' => 2]);
        EtatStockHistorique::mouvement(['article_id' => $article->id, 'type' => 'SORTIE', 'quantite' => 2, 'motif' => 'Livraison', 'date_mouvement' => '2026-06-02']);
        // C-B : un ajustement d'inventaire signé, pour que l'état des ajustements ait des données.
        EtatStockHistorique::mouvement(['article_id' => $article->id, 'type' => 'AJUSTEMENT', 'sens' => '+', 'quantite' => 1, 'motif' => 'Ajustement d’inventaire', 'date_mouvement' => '2026-06-10']);
    }

    private function compte(array $roles, array $attr = []): User
    {
        $u = User::factory()->create(array_merge(['agence_id' => $this->agence->id], $attr));
        $u->assignRole($roles);

        return $u;
    }

    /** Requête émise par la visionneuse (mêmes en-têtes que le composant JavaScript). */
    private function parVisionneuse(?User $u, string $route, array $criteres = self::PERIODE)
    {
        $requete = $u ? $this->actingAs($u) : $this;

        return $requete->withHeaders(['Accept' => 'application/json, application/pdf', 'X-Requested-With' => 'XMLHttpRequest',
            ReponsePdf::EN_TETE_VISIONNEUSE => '1'])->get(route($route, $criteres));
    }

    private function assertSansCache($reponse): void
    {
        $cache = (string) $reponse->headers->get('Cache-Control');
        foreach (['no-store', 'no-cache', 'private'] as $directive) {
            $this->assertStringContainsString($directive, $cache);
        }
        $this->assertSame('no-cache', $reponse->headers->get('Pragma'));
        $this->assertSame('nosniff', $reponse->headers->get('X-Content-Type-Options'));
    }

    // ---------------- Cas A : document disponible ----------------

    public function test_les_generateurs_servent_le_pdf_a_la_visionneuse_sans_cache(): void
    {
        foreach (self::GENERATEURS as $route => $menu) {
            if ($route === 'etats.demandes.validees.pdf') {
                continue; // sans demande définitivement validée dans ce jeu : voir le test dédié
            }
            $reponse = $this->parVisionneuse($this->gestionnaire, $route);
            $reponse->assertOk();
            $this->assertSame('application/pdf', $reponse->headers->get('content-type'), $route);
            $this->assertStringStartsWith('%PDF', $reponse->getContent());
            $this->assertStringStartsWith('inline;', (string) $reponse->headers->get('content-disposition'), $route);
            $this->assertSansCache($reponse);
        }
    }

    public function test_telechargement_direct_en_piece_jointe(): void
    {
        $reponse = $this->actingAs($this->gestionnaire)->get(route('etats.entrees_stock.pdf', self::PERIODE + ['telecharger' => 1]));
        $reponse->assertOk();
        $this->assertMatchesRegularExpression('/^attachment; filename=etat_entrees_stock_\d{8}_\d{6}\.pdf$/', (string) $reponse->headers->get('content-disposition'));
        $this->assertSansCache($reponse);
    }

    // ---------------- Cas B, C, D ----------------

    public function test_aucune_donnee_aucun_document_et_message(): void
    {
        foreach (array_keys(array_filter(self::GENERATEURS)) as $route) {
            $reponse = $this->parVisionneuse($this->gestionnaire, $route, ['date_debut' => '2020-01-01', 'date_fin' => '2020-01-31']);
            $reponse->assertStatus(422)->assertExactJson(['statut' => 'aucune_donnee', 'message' => MessagesEtats::AUCUNE_DONNEE]);
            $this->assertSansCache($reponse);
        }
    }

    public function test_criteres_invalides_erreurs_rendues_a_la_visionneuse(): void
    {
        $this->parVisionneuse($this->gestionnaire, 'etats.entrees_stock.pdf', ['date_debut' => '2026-06-30', 'date_fin' => '2026-06-01'])
            ->assertStatus(422)->assertJsonPath('statut', 'criteres_invalides')->assertJsonPath('message', MessagesEtats::CRITERES_INVALIDES)
            ->assertJsonPath('erreurs.date_fin.0', 'La date de fin doit être égale ou postérieure à la date de début.');
        $this->parVisionneuse($this->gestionnaire, 'etats.stocks.pdf', [])
            ->assertStatus(422)->assertJsonStructure(['statut', 'message', 'erreurs' => ['date_debut', 'date_fin']]);
        $this->parVisionneuse($this->gestionnaire, 'etats.demandes.par_agence.pdf', self::PERIODE + ['agence_id' => 999999])
            ->assertStatus(422)->assertJsonStructure(['erreurs' => ['agence_id']]);
    }

    public function test_erreur_technique_message_sans_detail_et_journalisee(): void
    {
        Log::spy();
        Pdf::shouldReceive('loadView')->andThrow(new RuntimeException('détail interne confidentiel'));

        $reponse = $this->parVisionneuse($this->gestionnaire, 'etats.stocks.pdf');
        $reponse->assertStatus(500)->assertExactJson(['statut' => 'erreur_technique', 'message' => MessagesEtats::ERREUR_TECHNIQUE]);
        $this->assertStringNotContainsString('confidentiel', $reponse->getContent());
        Log::shouldHaveReceived('error')->withArgs(fn ($m) => str_contains($m, 'détail interne confidentiel'))->once();
    }

    public function test_demandes_validees_n06_corrigee_dans_la_visionneuse(): void
    {
        // N-06 corrigée (décision : validation_finale = 1). Aucune demande définitivement validée : absence de données.
        $this->parVisionneuse($this->gestionnaire, 'etats.demandes.validees.pdf')
            ->assertStatus(422)->assertExactJson(['statut' => 'aucune_donnee', 'message' => MessagesEtats::AUCUNE_DONNEE]);

        Demande::query()->update(['validation_finale' => 1]);
        $reponse = $this->parVisionneuse($this->gestionnaire, 'etats.demandes.validees.pdf');
        $reponse->assertOk();
        $this->assertSame('application/pdf', $reponse->headers->get('content-type'));
        $this->assertSansCache($reponse);
    }

    // ---------------- Sécurité ----------------

    public function test_session_expiree_refus_401_sans_document(): void
    {
        foreach (array_keys(self::GENERATEURS) as $route) {
            $reponse = $this->parVisionneuse(null, $route);
            $reponse->assertStatus(401);
            $this->assertStringNotContainsString('%PDF', $reponse->getContent());
        }
        // Sans la visionneuse : redirection habituelle vers la connexion.
        $this->flushHeaders();
        $this->get(route('etats.stocks.pdf', self::PERIODE))->assertRedirect(route('login'));
    }

    public function test_roles_sans_droit_refuses_sur_les_dix_generateurs(): void
    {
        foreach ([['Demandeur'], ['Admin'], ['ValidateurCommande'], ['Superieur']] as $roles) {
            $u = $this->compte($roles);
            foreach (array_keys(self::GENERATEURS) as $route) {
                $reponse = $this->parVisionneuse($u, $route);
                $reponse->assertStatus(403);
                $this->assertStringNotContainsString('%PDF', $reponse->getContent(), implode('+', $roles)." : $route");
            }
        }
    }

    public function test_droits_inchanges_pour_le_consultant(): void
    {
        $consultant = $this->compte(['Consultant']);
        $this->parVisionneuse($consultant, 'etats.stocks.pdf')->assertOk();
        $this->parVisionneuse($consultant, 'etats.demandes.par_departement.pdf')->assertOk();
    }

    public function test_aucune_route_pdf_publique_ou_sans_controle_de_droit(): void
    {
        $routesPdf = collect(app('router')->getRoutes())->filter(fn ($r) => str_contains($r->uri(), 'pdf'));
        $this->assertCount(12, $routesPdf); // C-B : + état des ajustements d'inventaire ; D-01d : + état d'un inventaire
        foreach ($routesPdf as $r) {
            $middlewares = $r->gatherMiddleware();
            $this->assertContains('auth', $middlewares, $r->uri());
            if ($r->getName() === 'inventaires.etat.pdf') {
                // D-01d : document d'UN inventaire, soumis au périmètre du module
                // (accès au module + InventairePolicy::view dans le contrôleur ;
                // refus d'un Demandeur vérifié par E6InventairesD01dTest).
                $this->assertContains('can:viewAny,'.\App\Models\Inventaire::class, $middlewares, $r->uri());

                continue;
            }
            $this->assertContains('can:voir-etats', $middlewares, $r->uri());
            $this->assertArrayHasKey($r->getName(), self::GENERATEURS);
        }
        // Aucun PDF stocké dans les fichiers publics (seule la bibliothèque PDF.js y est).
        $this->assertSame([], glob(public_path('*.pdf')) ?: []);
        $this->assertSame([], glob(public_path('**/*.pdf')) ?: []);
    }

    public function test_critere_falsifie_ne_donne_pas_acces_a_d_autres_donnees(): void
    {
        // Les états n'ont pas d'identifiant de document : seuls des critères, validés côté serveur.
        $this->parVisionneuse($this->gestionnaire, 'etats.demandes.par_departement.pdf', self::PERIODE + ['departement_id' => '1 OR 1=1'])
            ->assertStatus(422)->assertJsonStructure(['erreurs' => ['departement_id']]);
        $this->parVisionneuse($this->gestionnaire, 'etats.sorties_stock.pdf', self::PERIODE + ['article_id' => -1])
            ->assertStatus(422)->assertJsonStructure(['erreurs' => ['article_id']]);
    }

    // ---------------- Intégration dans l'interface ----------------

    public function test_visionneuse_presente_dans_le_gabarit_et_branchee_sur_les_sept_etats(): void
    {
        $page = str_replace('\\/', '/', $this->actingAs($this->gestionnaire)->get(route('etats.index'))->assertOk()->getContent());

        $this->assertSame(1, substr_count($page, 'id="visionneusePdf"'));
        $this->assertStringContainsString('assets/pdfjs/pdf.min.js', $page);
        $this->assertStringContainsString('assets/pdfjs/pdf.worker.min.js', $page);
        $this->assertSame(6, substr_count($page, 'data-visionneuse-pdf'."\n"), 'Six formulaires d\'états de stock (C-B : + ajustements d\'inventaire)');
        $this->assertSame(2, substr_count($page, 'GestokPdf.ouvrir(url'), 'Deux états de demandes');
        foreach (['data-vp="precedente"', 'data-vp="suivante"', 'data-vp="page"', 'data-vp="total"', 'data-vp="zoom-plus"', 'data-vp="zoom-moins"',
            'value="largeur"', 'value="page"', 'data-vp="imprimer"', 'data-vp="telecharger"', 'data-vp="plein-ecran"', 'data-bs-dismiss="modal"'] as $commande) {
            $this->assertStringContainsString($commande, $page, $commande);
        }

        // Toutes les pages authentifiées disposent du composant, pas la page de connexion.
        $this->actingAs($this->gestionnaire)->get(route('mes.demandes'))->assertSee('id="visionneusePdf"', false);
        auth()->logout();
        $this->get(route('login'))->assertDontSee('id="visionneusePdf"', false);
    }

    public function test_protection_contre_les_doubles_chargements(): void
    {
        $page = $this->actingAs($this->gestionnaire)->get(route('etats.index'))->assertOk()->getContent();

        // Verrou unique de la visionneuse : une seconde demande pendant un chargement est ignorée,
        // et le verrou est levé à la fin de chaque requête (succès, refus ou erreur).
        $this->assertStringContainsString('if (chargementEnCours) {', $page);
        $this->assertSame(1, substr_count($page, 'chargementEnCours = true;'));
        $this->assertStringContainsString("chargementEnCours = false;\n                    attenteEnCours.fin();", $page);

        // Fenêtres des demandes : le bouton PDF (hors du formulaire) est désigné pour être désactivé.
        foreach (['etatDemandesAgenceModal' => 'formDemandesAgence', 'etatDemandesDepartementModal' => 'formDemandesDepartement'] as $modale => $form) {
            $this->assertStringContainsString("declencheur: document.getElementById('$form'),", $page);
            $this->assertStringContainsString("bouton: document.querySelector('#$modale .modal-footer .btn-danger')", $page);
        }
        // Le bouton PDF de ces fenêtres est bien le seul .btn-danger de leur pied de fenêtre.
        foreach (['etatDemandesAgenceModal', 'etatDemandesDepartementModal'] as $modale) {
            preg_match('#id="'.$modale.'".*?<div class="modal-footer[^"]*">(.*?)</div>#s', $page, $m);
            $this->assertSame(1, substr_count($m[1] ?? '', 'btn-danger'), $modale);
        }
    }

    public function test_bibliotheque_pdfjs_presente_une_seule_fois(): void
    {
        $this->assertFileExists(public_path('assets/pdfjs/pdf.min.js'));
        $this->assertFileExists(public_path('assets/pdfjs/pdf.worker.min.js'));
        $this->assertFileExists(public_path('assets/pdfjs/LICENSE'));
        $this->assertStringContainsString('"4.10.38"', file_get_contents(public_path('assets/pdfjs/pdf.min.js')) ?: '');
        $this->assertSame('1011b38553532d7078c59f26b15a471f8dae00f101b60e2add9b8511737a1ce0',
            preg_match('/`([0-9a-f]{64})`/', file_get_contents(public_path('assets/pdfjs/LISEZMOI-GESTOK.md')), $m) ? $m[1] : null);
        $autres = array_filter(array_merge(glob(public_path('assets/js/*pdf*')) ?: [], glob(public_path('js/*pdf*')) ?: []));
        $this->assertSame([], $autres, 'Aucune autre bibliothèque PDF');
    }
}
