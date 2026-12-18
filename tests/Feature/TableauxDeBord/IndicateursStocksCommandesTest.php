<?php

namespace Tests\Feature\TableauxDeBord;

use App\Models\Article;
use App\Models\ArticleDemande;
use App\Models\Categorie;
use App\Models\InterimValidation;
use App\Models\MouvementStock;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;
use Tests\Support\EtatStockHistorique;

/**
 * Indicateurs des tableaux de bord Gestionnaire (C1 à C9, C-Q1), Consultant
 * (D1 à D9, D-P1), Admin (E1 à E8, P-ADM), SuperAdmin (F1 à F9, F-P1) et
 * ValidateurCommande (H1 à H7), avec Q2, Q3 et Q5.
 */
class IndicateursStocksCommandesTest extends TestCase
{
    use DonneesTableauxDeBord;
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->preparerDonnees();
    }

    private function mouvement(Article $a, string $type, int $quantite, string $date): void
    {
        EtatStockHistorique::mouvement(['article_id' => $a->id, 'user_id' => null, 'type' => $type, 'quantite' => $quantite, 'motif' => 'test', 'date_mouvement' => $date]);
    }

    /** Q3 : critique (paramétré), rupture, correct, jamais paramétré, archivé. */
    private function articlesDeReference(): array
    {
        return [
            'critique' => EtatStockHistorique::fabrique(['libelle' => 'Critique', 'stock_disponible' => 2, 'stock_securite' => 5]),
            'rupture' => EtatStockHistorique::fabrique(['libelle' => 'Rupture', 'stock_disponible' => 0, 'stock_securite' => 5]),
            'correct' => EtatStockHistorique::fabrique(['libelle' => 'Correct', 'stock_disponible' => 50, 'stock_securite' => 5]),
            'non_parametre' => EtatStockHistorique::fabrique(['libelle' => 'Jamais paramétré', 'prix_unitaire' => null, 'stock_disponible' => 0, 'stock_securite' => 0]),
            'archive' => EtatStockHistorique::fabrique(['libelle' => 'Archivé', 'stock_disponible' => 0, 'stock_securite' => 5, 'archiver' => 1]),
        ];
    }

    public function test_gestionnaire_six_indicateurs_files_et_zone_financiere(): void
    {
        $gest = $this->compte(['Gestionnaire', 'Demandeur']);
        $dem = $this->compte('Demandeur');
        $a = $this->articlesDeReference();
        $this->assertNull($a['non_parametre']->fresh()->parametre_le);

        $this->demande($dem, 'En attente gestionnaire');
        $this->demande($dem, 'En attente gestionnaire', ['archiver' => 1]);
        $bloquee = $this->demande($dem, 'En attente livraison');
        ArticleDemande::factory()->create(['demande_id' => $bloquee->id, 'article_id' => $a['critique']->id, 'quantite' => 5, 'quantite_accordee' => 4]);
        $livrable = $this->demande($dem, 'En attente livraison');
        ArticleDemande::factory()->create(['demande_id' => $livrable->id, 'article_id' => $a['correct']->id, 'quantite' => 5, 'quantite_accordee' => 4]);
        $this->demande($dem, 'En attente réception demandeur');

        $this->commande(['statut' => 'En préparation', 'montant' => 300], [3, 100, 3]);   // prête à soumettre
        $this->commande(['statut' => 'En préparation', 'montant' => 500], [1, 100, 1]);   // montant non réparti
        $this->commande(['statut' => 'En préparation', 'archiver' => 1]);
        // Q5 : validées non archivées, année civile de validee_le ; part livrée.
        $this->commande(['validation' => 1, 'validee_le' => '2026-02-10', 'montant' => 1000, 'livraison' => 0], [10, 100, 4]);  // 600 livrés
        $this->commande(['validation' => 1, 'validee_le' => '2026-05-10', 'montant' => 2000, 'livraison' => 1], [20, 100, 0]);  // 2000 livrés
        $this->commande(['validation' => 1, 'validee_le' => '2025-12-30', 'date' => '2026-01-02', 'montant' => 99999]);          // validée en 2025 (à réceptionner)
        $this->commande(['validation' => 1, 'validee_le' => '2026-03-01', 'montant' => 88888, 'archiver' => 1]);                 // archivée
        $this->commande(['validation' => 0, 'montant' => 77777]);                                                                // non validée

        $d = $this->donnees($gest);
        $this->assertSame(['a_attribuer' => 1, 'a_livrer' => 2, 'bloquees' => 1, 'receptions' => 1, 'commandes_preparation' => 2,
            'commandes_pretes' => 1, 'commandes_a_receptionner' => 2, 'critiques' => 2, 'ruptures' => 1], $d['indicateurs']);
        $this->assertSame(['annee' => 2026, 'total' => 3000.0, 'livre' => 2600.0], $d['finances']);
        $this->assertSame(1, $d['a_parametrer']);
        $this->assertSame(['Rupture', 'Critique'], array_column($d['alertes_stock'], 'libelle'));
        $this->assertSame(4, collect($d['alertes_stock'])->firstWhere('libelle', 'Critique')['accorde_non_livre']);

        // Priorité : bloquée d'abord.
        $this->assertSame('Bloquée', $d['file_demandes'][0]['priorite']);
        $this->assertSame($bloquee->numero, $d['file_demandes'][0]['numero']);

        // C2 et C-Q1 : exactement six indicateurs opérationnels ; montant dans une zone distincte.
        $page = $this->tableau($gest)->getContent();
        preg_match('/<div class="row" id="indicateurs-operationnels">(.*?)<\/div>\s*\n\s*\n/s', $page, $bloc);
        $this->assertSame(6, substr_count($bloc[1] ?? '', 'data-indicateur='));
        $this->assertStringNotContainsString('FCFA', $bloc[1] ?? '');
        $this->assertStringContainsString('id="zone-financiere"', $page);
        $this->assertStringContainsString('3 000 FCFA', $page);
        $this->assertStringContainsString('Articles à paramétrer : 1', $page);
    }

    public function test_consultant_periode_des_filtres_et_etat_actuel_du_stock(): void
    {
        $consultant = $this->compte(['Consultant', 'Demandeur']);
        $collegue = $this->compte('Demandeur');
        $etranger = $this->compte('Demandeur', [], $this->autreAgence);
        $a = $this->articlesDeReference();
        $autreCategorie = EtatStockHistorique::fabrique(['categorie_id' => Categorie::factory()->create()->id, 'stock_disponible' => 50]);

        $this->mouvement($a['correct'], 'ENTREE', 100, '2026-11-10');
        $this->mouvement($a['correct'], 'SORTIE', 30, '2026-11-12');
        $this->mouvement($a['correct'], 'REBUT', 5, '2026-11-13');
        $this->mouvement($a['correct'], 'ENTREE', 40, '2026-03-10');
        $this->mouvement($autreCategorie, 'ENTREE', 7, '2026-11-10');
        $this->mouvement($a['correct'], 'ENTREE', 1000, '2025-06-10');                          // hors 12 mois glissants

        $this->commande(['validation' => 1, 'livraison' => 1, 'date_livraison' => '2026-11-05', 'montant' => 98765432]);
        $this->commande(['validation' => 1, 'livraison' => 1, 'date_livraison' => '2026-02-05']);
        $this->commande(['validation' => 1, 'livraison' => 1, 'date_livraison' => '2026-11-06', 'archiver' => 1]);

        $c1 = $this->demande($collegue, 'Livrée - Demande clôturée', ['date_reception' => '2026-11-20 10:00:00', 'date' => '2026-11-15']);
        ArticleDemande::factory()->create(['demande_id' => $c1->id, 'article_id' => $a['correct']->id, 'quantite' => 9]);
        $this->demande($collegue, 'Livrée - Demande clôturée', ['date_reception' => '2026-02-20 10:00:00']);
        $c3 = $this->demande($etranger, 'Livrée - Demande clôturée', ['date_reception' => '2026-11-20 10:00:00', 'date' => '2026-11-15']);
        ArticleDemande::factory()->create(['demande_id' => $c3->id, 'article_id' => $a['critique']->id, 'quantite' => 500]);

        // Période initiale : 12 mois glissants.
        $d = $this->donnees($consultant);
        $this->assertTrue($d['filtres']['initiale']);
        $this->assertSame('2025-12-01', $d['filtres']['debut']->toDateString());
        $this->assertSame(['entrees' => 147, 'sorties' => 35, 'critiques' => 2, 'ruptures' => 1, 'commandes_receptionnees' => 2, 'cloturees_entite' => 2], $d['indicateurs']);
        $this->assertSame([['libelle' => $a['correct']->libelle, 'quantite' => 9, 'demandes' => 1]], $d['top_articles'], 'son entité seulement (N01)');
        $this->assertCount(12, $d['graphique']['mois']);

        // Période choisie : novembre ; les flux suivent, les articles critiques non.
        $nov = $this->donnees($consultant, ['espace' => 'consultant', 'date_debut' => '2026-11-01', 'date_fin' => '2026-11-30']);
        $this->assertSame(['entrees' => 107, 'sorties' => 35, 'critiques' => 2, 'ruptures' => 1, 'commandes_receptionnees' => 1, 'cloturees_entite' => 1], $nov['indicateurs']);

        // Filtres de catégorie et d'article.
        $cat = $this->donnees($consultant, ['date_debut' => '2026-11-01', 'date_fin' => '2026-11-30', 'categorie' => $autreCategorie->categorie_id]);
        $this->assertSame(7, $cat['indicateurs']['entrees']);
        $art = $this->donnees($consultant, ['date_debut' => '2026-11-01', 'date_fin' => '2026-11-30', 'article' => $a['correct']->id]);
        $this->assertSame([100, 35], [$art['indicateurs']['entrees'], $art['indicateurs']['sorties']]);

        // Saisie invalide : période initiale et message.
        $inv = $this->donnees($consultant, ['date_debut' => '2026-12-01', 'date_fin' => '2026-11-01']);
        $this->assertNotNull($inv['erreur_filtres']);
        $this->assertTrue($inv['filtres']['initiale']);
        $this->assertTrue($this->donnees($consultant, ['date_debut' => '2026-02-31', 'categorie' => 'x', 'article' => '999999'])['filtres']['initiale']);

        // Ni montant, ni nombre d'utilisateurs, ni compteur « à paramétrer ».
        foreach (['finances', 'comptes', 'a_parametrer'] as $cle) {
            $this->assertArrayNotHasKey($cle, $d);
        }
        $this->tableau($consultant)->assertDontSee('98 765 432')->assertDontSee('FCFA')->assertDontSee('Articles à paramétrer');
    }

    public function test_admin_comptes_remplacements_et_aucune_donnee_metier(): void
    {
        $admin = $this->compte('Admin');
        $this->compte('Demandeur', ['bloque' => 1]);
        $this->compte('Demandeur', ['desactive_le' => '2026-11-26 10:00:00', 'desactive_par' => $admin->id]);
        $this->compte('Demandeur', ['desactive_le' => '2026-11-20 10:00:00', 'bloque' => 1]);   // désactivé (et bloqué) : compté une fois
        // Remplacements de la MÊME entité (titulaire et remplaçant de l'agence) ;
        // un remplacement inter-entités serait sans effet (décision A).
        $remplacement = function (string $debut, string $fin, array $autres = []) use ($admin) {
            $agence = \App\Models\Agence::factory()->create();

            return InterimValidation::forceCreate(array_merge(['entite_type' => 'agence', 'entite_id' => $agence->id,
                'user_id' => $this->compte('Demandeur', [], $agence)->id, 'remplace_id' => $this->superieurDe($agence)->id,
                'debut_le' => $debut, 'fin_le' => $fin, 'designe_par' => $admin->id], $autres));
        };
        $remplacement('2026-11-20', '2026-12-05');                                              // expire dans 5 jours
        $remplacement('2026-11-20', '2026-12-07');                                              // expire dans 7 jours : signalé
        $remplacement('2026-11-20', '2026-12-08');                                              // 8 jours : non signalé
        $remplacement('2026-11-01', '2026-11-29');                                              // expiré
        $remplacement('2026-11-20', '2026-12-02', ['revoque_le' => '2026-11-28 10:00:00']);      // révoqué
        $remplacement('2026-12-01', '2026-12-03');                                              // pas encore en vigueur

        $d = $this->donnees($admin);
        $actifs = User::count() - 3;
        $this->assertSame(['actifs' => $actifs, 'bloques' => 1, 'desactives' => 2], $d['comptes']);
        $this->assertSame(3, $d['remplacements']['en_vigueur']);
        $this->assertSame(['2026-12-05', '2026-12-07'], array_map(fn ($r) => $r['fin']->toDateString(), $d['remplacements']['expirant']));
        $this->assertSame(['comptes', 'remplacements', 'structure', 'actions', 'totaux'], array_keys($d));
        $this->assertContains('Compte désactivé', array_column(\App\TableauxDeBord\Administration::dernieresActions(20), 'action'));
        // Présentation compacte : trois actions affichées, total réel pour « Voir tout ».
        $this->assertCount(3, $d['actions']);
        $this->assertSame(\App\TableauxDeBord\Administration::nombreActions(), $d['totaux']['actions']);

        $page = $this->tableau($admin)->assertSee('data-alerte="remplacement"', false)->getContent();
        foreach (['<svg', 'FCFA', 'Protections en base', 'Demandes en cours', 'zone-financiere', 'Commandes livrées', route('commandes.index'), route('etats.index')] as $absent) {
            $this->assertStringNotContainsString($absent, $page, "Admin : « $absent » absent");
        }
    }

    public function test_superadmin_supervision_protections_et_periodes(): void
    {
        $sa = $this->compte('SuperAdmin');
        $dem = $this->compte('Demandeur');
        $this->articlesDeReference();
        $this->demande($dem, 'Livrée - Demande clôturée', ['date_reception' => '2026-01-15 10:00:00']);
        $this->demande($dem, 'Livrée - Demande clôturée', ['date_reception' => '2025-12-31 10:00:00']);   // année précédente
        $this->demande($dem, 'Livrée - Demande clôturée', ['date_reception' => '2026-06-15 10:00:00', 'archiver' => 1]);
        $this->demande($dem, 'En attente supérieur', ['date' => '2026-11-03']);
        $this->demande($dem, 'En préparation', ['date' => '2025-12-03']);
        $this->demande($dem, 'En préparation', ['date' => '2025-11-03']);                                 // hors 12 mois
        $this->commande(['validation' => 1, 'validee_le' => '2026-11-10', 'montant' => 500]);

        $d = $this->donnees($sa);
        $this->assertSame(1, $d['indicateurs']['cloturees'], 'F-P1 : année civile en cours');
        $this->assertSame(1, $d['indicateurs']['a_parametrer']);
        $this->assertSame(['annee' => 2026, 'total' => 500.0, 'livre' => 0.0], $d['finances']);
        $this->assertSame('2025-12', $d['tendances']['mois'][0]);
        $this->assertSame('2026-11', $d['tendances']['mois'][11]);
        // Novembre 2026 : deux clôturées (datées du jour) et une en attente ; l'archivée est exclue.
        $this->assertSame([1, 3], [$d['tendances']['demandes'][0], $d['tendances']['demandes'][11]]);
        $this->assertSame(1, $d['tendances']['commandes'][11]);
        $this->assertIsArray($d['protections']['etat']);
        $this->assertSame(\App\Support\ProtectionsBase::etat(), $d['protections']['etat'], 'même source que la commande de vérification');
        $this->tableau($sa)->assertSee('id="protections-base"', false);
    }

    public function test_validateur_commande_a_valider_selon_validation_zero(): void
    {
        $vc = $this->compte(['ValidateurCommande', 'Demandeur']);
        $vc->givePermissionTo('valider-commande');
        $gest = $this->compte('Gestionnaire');

        $aValider = $this->commande(['soumise_par' => $gest->id, 'soumise_le' => '2026-11-25 10:00:00', 'montant' => 1250000]);
        $this->commande(['soumise_par' => $vc->id, 'soumise_le' => '2026-11-26 10:00:00']);                 // soumise par lui-même
        $this->commande(['validation' => 1, 'validee_par' => $vc->id, 'validee_le' => '2026-11-27 10:00:00']); // validée : statut inchangé, exclue
        $this->commande(['archiver' => 1]);
        $this->commande(['statut' => 'En préparation']);
        $this->commande(['validation' => 1, 'validee_le' => '2026-10-27 10:00:00', 'livraison' => 1]);

        $d = $this->donnees($vc);
        $this->assertSame(2, $d['indicateurs']['a_valider']);
        $this->assertSame(1, $d['indicateurs']['validees_mois']);
        $this->assertSame(1, $d['indicateurs']['en_attente_reception']);
        $this->assertSame($aValider->numero_bon_commande, $d['a_valider'][0]['numero'], 'ancienneté de soumission');
        $this->assertSame([false, true], array_column($d['a_valider'], 'soumise_par_moi'));
        $this->assertNotNull($d['finances']);

        // Aucun rejet, aucune réception, aucun stock.
        $page = $this->tableau($vc)->getContent();
        $this->assertStringNotContainsString('Rejeter', $page);
        $this->assertStringNotContainsString('/livrer', $page);
        $this->assertStringNotContainsString('Alertes de stock', $page);
        $this->actingAs($vc)->put(route('commandes.livrer', $aValider->ulid), [])->assertForbidden();
    }
}
