<?php

namespace Tests\Feature\TableauxDeBord;

use App\Models\Article;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;
use Tests\Support\EtatStockHistorique;

/**
 * E10 étendu : une donnée non autorisée n'est ni calculée ni transmise au
 * navigateur (données de la vue et HTML produit), pour chaque espace
 * accessible de chaque profil. Le tableau de bord ne propose aucune action
 * du circuit (validation, rejet, livraison, réception, soumission).
 */
class NonExpositionTest extends TestCase
{
    use DonneesTableauxDeBord;
    use RefreshDatabase;

    private const MONTANT_TEMOIN = 98765432;

    private const MONTANT_AFFICHE = '98 765 432';

    private const ARTICLE_TEMOIN = 'Article critique témoin';

    protected function setUp(): void
    {
        parent::setUp();
        $this->preparerDonnees();
        $this->commande(['validation' => 1, 'validee_le' => '2026-11-10', 'montant' => self::MONTANT_TEMOIN, 'statut' => 'Prête pour validation']);
        EtatStockHistorique::fabrique(['libelle' => self::ARTICLE_TEMOIN, 'stock_disponible' => 1, 'stock_securite' => 5]);
        $this->demande($this->compte('Demandeur'), 'En attente supérieur');
    }

    /** Pages de tous les espaces accessibles au profil. */
    private function pages(User $u): array
    {
        $pages = [];
        foreach (\App\TableauxDeBord\Espaces::accessibles($u) as $espace) {
            $reponse = $this->tableau($u, ['espace' => $espace])->assertOk();
            $pages[$espace] = [$reponse->original->getData(), $reponse->getContent()];
        }

        return $pages;
    }

    private function profil(array $roles): User
    {
        $u = $this->compte($roles, in_array('Superieur', $roles, true) ? ['superieur' => 1] : []);
        if (in_array('ValidateurCommande', $roles, true)) {
            $u->givePermissionTo('valider-commande');
        }

        return $u;
    }

    public function test_montants_jamais_transmis_aux_profils_non_autorises(): void
    {
        foreach ([['Demandeur'], ['Superieur', 'Demandeur'], ['Consultant', 'Demandeur'], ['Admin', 'Demandeur'], ['ValidateurDemande', 'Demandeur'],
            ['Superieur', 'ValidateurDemande', 'Consultant']] as $roles) {
            foreach ($this->pages($this->profil($roles)) as $espace => [$vue, $html]) {
                $this->assertArrayNotHasKey('finances', $vue['d'], implode('+', $roles)." / $espace");
                $this->assertStringNotContainsString(self::MONTANT_AFFICHE, $html, implode('+', $roles)." / $espace");
                $this->assertStringNotContainsString('FCFA', $html, implode('+', $roles)." / $espace");
                $this->assertStringNotContainsString((string) self::MONTANT_TEMOIN, $html);
            }
        }
    }

    public function test_montants_visibles_pour_superadmin_gestionnaire_et_validateur_commande(): void
    {
        foreach ([[['SuperAdmin'], 'superadmin'], [['Gestionnaire'], 'gestionnaire'], [['ValidateurCommande'], 'validateur-commande']] as [$roles, $espace]) {
            $pages = $this->pages($this->profil($roles));
            $this->assertSame((float) self::MONTANT_TEMOIN, $pages[$espace][0]['d']['finances']['total'], $roles[0]);
            $this->assertStringContainsString(self::MONTANT_AFFICHE, $pages[$espace][1], $roles[0]);
        }
    }

    public function test_nombre_global_d_utilisateurs_reserve_a_l_administration(): void
    {
        foreach ([['Demandeur'], ['Superieur'], ['Gestionnaire'], ['Consultant'], ['ValidateurDemande'], ['ValidateurCommande']] as $roles) {
            foreach ($this->pages($this->profil($roles)) as $espace => [$vue, $html]) {
                $this->assertArrayNotHasKey('comptes', $vue['d'], "$roles[0] / $espace");
                $this->assertStringNotContainsString('Comptes actifs', $html, "$roles[0] / $espace");
            }
        }

        foreach ([['Admin'], ['SuperAdmin']] as $roles) {
            $pages = $this->pages($this->profil($roles));
            $this->assertArrayHasKey('comptes', reset($pages)[0]['d']);
        }
    }

    public function test_stock_absent_des_profils_sans_droit_sur_le_stock(): void
    {
        foreach ([['Demandeur'], ['Superieur'], ['ValidateurDemande'], ['ValidateurCommande'], ['Admin']] as $roles) {
            foreach ($this->pages($this->profil($roles)) as $espace => [$vue, $html]) {
                $this->assertStringNotContainsString(self::ARTICLE_TEMOIN, $html, "$roles[0] / $espace");
                $this->assertStringNotContainsString('stock critique', mb_strtolower($html), "$roles[0] / $espace");
                foreach (['alertes_stock', 'a_parametrer', 'derniers_mouvements', 'graphique'] as $cle) {
                    $this->assertArrayNotHasKey($cle, $vue['d'], "$roles[0] / $espace / $cle");
                }
            }
        }
    }

    public function test_protections_en_base_reservees_au_superadmin(): void
    {
        foreach ([['Admin'], ['Gestionnaire'], ['Consultant'], ['Superieur'], ['ValidateurDemande'], ['ValidateurCommande'], ['Demandeur']] as $roles) {
            foreach ($this->pages($this->profil($roles)) as $espace => [$vue, $html]) {
                $this->assertArrayNotHasKey('protections', $vue['d']);
                $this->assertStringNotContainsString('Protections en base', $html, "$roles[0] / $espace");
            }
        }
    }

    public function test_aucune_action_du_circuit_depuis_le_tableau_de_bord(): void
    {
        $motif = '#(demandes|commandes)/[^"\']+/(valider|valider-superieur|validation-finale|rejeter-superieur|rejeter-gestionnaire|rejet-finale|livrer|confirmer-reception|soumettre|valider-demandeur)#';

        // Le motif reconnaît bien les URL d'action réelles.
        foreach (['demandes.valider.superieur', 'demandes.rejeter.superieur', 'demandes.validation.finale', 'demandes.livrer', 'commandes.valider', 'commandes.livrer'] as $route) {
            $this->assertSame(1, preg_match($motif, route($route, 'X01')), $route);
        }

        foreach ([['SuperAdmin'], ['Admin'], ['Gestionnaire'], ['ValidateurCommande'], ['ValidateurDemande'], ['Superieur'], ['Consultant'], ['Demandeur']] as $roles) {
            foreach ($this->pages($this->profil($roles)) as $espace => [, $html]) {
                $this->assertSame(0, preg_match($motif, $html), "$roles[0] / $espace : aucune action du circuit");
            }
        }
    }
}
