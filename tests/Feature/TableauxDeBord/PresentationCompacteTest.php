<?php

namespace Tests\Feature\TableauxDeBord;

use App\Demandes\JournalDemandes as J;
use App\Models\Article;
use App\Models\ArticleDemande;
use App\Models\HistoriqueRole;
use App\Models\InterimValidation;
use App\Models\MouvementStock;
use App\Models\User;
use App\TableauxDeBord\Espaces;
use DOMDocument;
use DOMXPath;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;
use Tests\Support\EtatStockHistorique;

/**
 * Présentation compacte des huit tableaux de bord (décision du 01/12/2026) :
 * au plus trois lignes par tableau ou liste, lien « Voir tout » vers la liste
 * existante, aucune zone de défilement interne, rangées à hauteur égale,
 * aucun indicateur ni droit supprimé. (Le rendu visuel à 1366 px et 390 px
 * est contrôlé en navigateur, voir le rapport.)
 */
class PresentationCompacteTest extends TestCase
{
    use DonneesTableauxDeBord;
    use RefreshDatabase;

    private const PROFILS = [
        'demandeur' => ['Demandeur'],
        'superieur' => ['Superieur', 'Demandeur'],
        'gestionnaire' => ['Gestionnaire', 'Demandeur'],
        'consultant' => ['Consultant', 'Demandeur'],
        'admin' => ['Admin', 'Demandeur'],
        'superadmin' => ['SuperAdmin'],
        'validateur-demande' => ['ValidateurDemande', 'Demandeur'],
        'validateur-commande' => ['ValidateurCommande', 'Demandeur'],
    ];

    /** Listes de chaque espace et liste complète existante attendue derrière « Voir tout ». */
    private function voirToutAttendus(): array
    {
        return [
            'demandeur' => [route('mes.demandes'), route('demandes.organisation')],
            'superieur' => [route('demandes.superieur')],
            'gestionnaire' => [route('demandes.gestionnaire'), route('commandes.index'), route('articles.index')],
            'consultant' => [route('mouvements.index'), route('etats.index')],
            'admin' => [route('users.index'), route('interims.index')],
            'superadmin' => [route('users.index'), route('interims.index')],
            'validateur-demande' => [route('demandes.validation.finale.index')],
            'validateur-commande' => [route('commandes.index')],
        ];
    }

    private array $comptes = [];

    protected function setUp(): void
    {
        parent::setUp();
        $this->preparerDonnees();

        foreach (self::PROFILS as $espace => $roles) {
            $this->comptes[$espace] = $this->compte($roles, $espace === 'superieur' ? ['superieur' => 1] : []);
        }
        $this->comptes['validateur-commande']->givePermissionTo('valider-commande');
        $moi = $this->comptes['demandeur'];
        $sup = $this->comptes['superieur'];

        // Cinq éléments dans chaque liste (plus de trois).
        for ($i = 1; $i <= 5; $i++) {
            $collegue = $this->compte('Demandeur');
            foreach (['En attente supérieur' => J::SOUMISSION, 'En attente gestionnaire' => J::VALIDATION_SUPERIEUR,
                'En attente validation finale' => J::VALIDATION_GESTIONNAIRE] as $statut => $action) {
                $d = $this->demande($collegue, $statut, ['objet' => "Objet $statut $i"]);
                $this->evenement($d, $action, '2026-11-2'.$i.' 09:00:00', $collegue);
            }
            $this->evenement($this->demande($collegue, 'En attente supérieur'), J::VALIDATION_SUPERIEUR, '2026-11-2'.$i.' 10:00:00', $sup);
            $this->evenement($this->demande($collegue, 'En attente supérieur'), J::VALIDATION_FINALE, '2026-11-2'.$i.' 10:00:00', $this->comptes['validateur-demande']);
            $this->demande($collegue, 'En attente réception demandeur', ['date_livraison' => '2026-11-2'.$i]);
            $this->evenement($this->demande($moi, 'En attente gestionnaire', ['objet' => "Ma demande $i"]), J::SOUMISSION, '2026-11-2'.$i.' 08:00:00', $moi);
            $this->demande($moi, 'Livrée - Demande clôturée', ['date_reception' => '2026-11-1'.$i.' 10:00:00']);

            $a = EtatStockHistorique::fabrique(['libelle' => "Article critique $i", 'stock_disponible' => 1, 'stock_securite' => 5]);
            EtatStockHistorique::mouvement(['article_id' => $a->id, 'type' => 'ENTREE', 'quantite' => 10, 'motif' => 'x', 'date_mouvement' => '2026-11-1'.$i]);
            ArticleDemande::factory()->create(['demande_id' => $this->demande($collegue, 'Livrée - Demande clôturée')->id, 'article_id' => $a->id, 'quantite' => $i]);

            $this->commande(['soumise_le' => '2026-11-2'.$i.' 10:00:00']);
            $this->commande(['statut' => 'En préparation']);
            $this->commande(['validation' => 1, 'validee_le' => '2026-11-2'.$i.' 10:00:00']);

            HistoriqueRole::forceCreate(['user_id' => $collegue->id, 'utilisateur' => 'X', 'role' => 'Demandeur', 'action' => 'attribue', 'origine' => 'test', 'created_at' => now()]);
            // Remplacement de la même entité, expirant sous sept jours.
            $entite = \App\Models\Agence::factory()->create();
            InterimValidation::forceCreate(['entite_type' => 'agence', 'entite_id' => $entite->id, 'user_id' => $this->compte('Demandeur', [], $entite)->id,
                'remplace_id' => $this->superieurDe($entite)->id, 'debut_le' => '2026-11-20', 'fin_le' => '2026-12-0'.$i]);
        }
    }

    /** Contenu du tableau de bord (hors menu et gabarit). */
    private function contenu(User $u, string $espace): DOMXPath
    {
        $html = $this->tableau($u, ['espace' => $espace])->assertOk()->getContent();
        $dom = new DOMDocument();
        libxml_use_internal_errors(true);
        $dom->loadHTML('<?xml encoding="utf-8"?>'.$html);
        libxml_clear_errors();

        return new DOMXPath($dom);
    }

    public function test_au_plus_trois_lignes_et_voir_tout_pour_les_huit_profils(): void
    {
        foreach (self::PROFILS as $espace => $roles) {
            $x = $this->contenu($this->comptes[$espace], $espace);
            $racine = $x->query('//div[contains(@class,"tdb")]')->item(0);
            $this->assertNotNull($racine, $espace);

            foreach ($x->query('.//table', $racine) as $table) {
                $lignes = $x->query('.//tbody/tr', $table)->length;
                $this->assertLessThanOrEqual(3, $lignes, "$espace : tableau de $lignes lignes");
            }
            foreach ($x->query('.//ul[contains(@class,"list-unstyled")]', $racine) as $liste) {
                $this->assertLessThanOrEqual(3, $x->query('./li', $liste)->length, "$espace : liste trop longue");
            }
            $this->assertLessThanOrEqual(3, $x->query('.//*[@data-alerte="remplacement"]', $racine)->length, $espace);

            $liens = collect(iterator_to_array($x->query('.//*[@data-voir-tout]/a', $racine)))->map(fn ($a) => $a->getAttribute('href'))->all();
            foreach ($this->voirToutAttendus()[$espace] as $url) {
                $this->assertContains($url, $liens, "$espace : « Voir tout » vers $url");
            }
        }
    }

    public function test_les_listes_completes_restent_accessibles_avec_les_droits_existants(): void
    {
        foreach ($this->voirToutAttendus() as $espace => $urls) {
            foreach (array_unique($urls) as $url) {
                $this->actingAs($this->comptes[$espace])->get($url)->assertOk();
            }
        }
    }

    public function test_aucune_zone_de_defilement_interne_ni_hauteur_imposee(): void
    {
        foreach (self::PROFILS as $espace => $roles) {
            $html = $this->tableau($this->comptes[$espace], ['espace' => $espace])->getContent();
            $debut = strpos($html, 'container-fluid mt-4 tdb');
            // Contenu du tableau de bord seulement (les scripts et la visionneuse PDF communs suivent).
            $contenu = substr($html, $debut, strpos($html, '<script', $debut) - $debut);

            $this->assertStringNotContainsString('table-responsive', $contenu, $espace);
            $this->assertDoesNotMatchRegularExpression('/overflow(-y|-x)?\s*:\s*(auto|scroll)/i', $contenu, $espace);
            $this->assertDoesNotMatchRegularExpression('/style="[^"]*\bheight\s*:\s*\d{3,}px/i', $contenu, "$espace : hauteur fixe");
            $this->assertStringContainsString('class="row rangee"', $contenu, "$espace : rangées à hauteur égale");
        }
    }

    public function test_les_donnees_transmises_sont_limitees_et_les_totaux_reels(): void
    {
        // Supérieur : 15 demandes de son agence en attente ; 3 transmises, total et indicateur intacts.
        $d = $this->donnees($this->comptes['superieur']);
        $this->assertCount(3, $d['file']);
        $this->assertSame(15, $d['totaux']['file']);
        $this->assertSame(15, $d['indicateurs']['en_attente'], 'indicateur inchangé');

        // Gestionnaire : 3 alertes transmises, total égal à l'indicateur ; six indicateurs conservés.
        $g = $this->donnees($this->comptes['gestionnaire']);
        $this->assertCount(3, $g['alertes_stock']);
        $this->assertSame($g['indicateurs']['critiques'], $g['totaux']['alertes_stock']);
        $this->assertSame(['a_attribuer', 'a_livrer', 'bloquees', 'receptions', 'commandes_preparation', 'commandes_pretes',
            'commandes_a_receptionner', 'critiques', 'ruptures'], array_keys($g['indicateurs']));

        // Chaque profil garde son espace principal.
        foreach (self::PROFILS as $espace => $roles) {
            $this->assertSame($espace, Espaces::principal($this->comptes[$espace]), $espace);
        }
    }
}
