<?php

namespace Tests\Feature\TableauxDeBord;

use App\Demandes\JournalDemandes as J;
use App\Models\Article;
use App\Models\ArticleDemande;
use App\Models\InterimValidation;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * Indicateurs et périmètres des tableaux de bord Demandeur (A1 à A7, A-P1),
 * Supérieur (B1 à B8) et ValidateurDemande (G1 à G6), sur des demandes
 * archivées, rejetées, en attente et clôturées.
 */
class IndicateursDemandesTest extends TestCase
{
    use DonneesTableauxDeBord;
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->preparerDonnees();
    }

    public function test_demandeur_ses_demandes_seulement_et_indicateurs(): void
    {
        $dem = $this->compte('Demandeur');
        $autre = $this->compte('Demandeur');
        $sup = $this->superieurDe($this->agence);

        $rejetee = $this->demande($dem, 'En préparation', ['objet' => 'Rejetée']);
        $this->evenement($rejetee, J::SOUMISSION, '2026-11-20 09:00:00', $dem);
        $this->evenement($rejetee, J::REJET_SUPERIEUR, '2026-11-21 09:00:00', $sup, 'Préciser le besoin');
        $corrigee = $this->demande($dem, 'En attente supérieur', ['objet' => 'Corrigée']);      // rejet inactif (re-soumise)
        $this->evenement($corrigee, J::REJET_SUPERIEUR, '2026-11-21 09:00:00', $sup, 'Ancien motif');
        $this->evenement($corrigee, J::NOUVELLE_SOUMISSION, '2026-11-23 09:00:00', $dem);
        $this->demande($dem, 'En attente gestionnaire');
        $this->demande($dem, 'En attente validation finale');
        $this->demande($dem, 'En attente réception demandeur');
        $this->demande($dem, 'Livrée - Demande clôturée', ['date_reception' => '2026-03-10 10:00:00']);
        $this->demande($dem, 'Livrée - Demande clôturée', ['date_reception' => '2025-12-20 10:00:00']);  // année précédente
        $this->demande($dem, 'En attente supérieur', ['archiver' => 1]);                                   // archivée
        $this->demande($autre, 'En attente supérieur', ['objet' => 'Demande d’un autre']);

        $d = $this->donnees($dem);
        $this->assertSame(['preparation' => 1, 'rejetees' => 1, 'validation' => 3, 'a_receptionner' => 1, 'cloturees' => 1],
            array_intersect_key($d['indicateurs'], array_flip(['preparation', 'rejetees', 'validation', 'a_receptionner', 'cloturees'])));
        $this->assertSame(['supérieur' => 1, 'gestionnaire' => 1, 'validation finale' => 1], $d['indicateurs']['validation_detail']);
        $this->assertCount(1, $d['rejets']);
        $this->assertSame('Préciser le besoin', $d['rejets'][0]['motif']);
        $this->assertNotContains('Demande d’un autre', array_column($d['en_cours'], 'objet'));
        // Présentation compacte : trois lignes affichées, total réel conservé (« Voir tout »).
        $this->assertCount(3, $d['en_cours']);
        $this->assertSame(5, $d['totaux']['en_cours'], 'non clôturées, non archivées');

        // Aucune donnée de stock, de montant ni globale.
        $this->assertSame(['rejets', 'indicateurs', 'en_cours', 'collegues', 'activites', 'cloturees', 'totaux'], array_keys($d));
        $this->tableau($dem)->assertSee('data-alerte="rejet"', false)->assertDontSee('Ancien motif');
    }

    public function test_demandeur_receptions_des_collegues_trois_champs_seulement(): void
    {
        $dem = $this->compte('Demandeur');
        $collegue = $this->compte('Demandeur', ['name' => 'KABORE', 'prenom' => 'Mariam']);
        $etranger = $this->compte('Demandeur', [], $this->autreAgence);

        $this->demande($collegue, 'En attente réception demandeur', ['objet' => 'Objet confidentiel du collègue', 'date_livraison' => '2026-11-27 10:00:00']);
        $this->demande($collegue, 'En attente livraison', ['objet' => 'Pas encore livrée']);
        $this->demande($collegue, 'En attente réception demandeur', ['archiver' => 1]);
        $this->demande($etranger, 'En attente réception demandeur', ['objet' => 'Autre agence']);

        $d = $this->donnees($dem);
        $this->assertCount(1, $d['collegues']);
        $this->assertSame(['ulid', 'numero', 'collegue', 'livree_le'], array_keys($d['collegues'][0]));
        $this->assertSame('M. KABORE', $d['collegues'][0]['collegue']);
        $this->assertSame('27/11/2026', $d['collegues'][0]['livree_le']->format('d/m/Y'));

        $this->tableau($dem)->assertDontSee('Objet confidentiel du collègue')->assertDontSee('Autre agence');
    }

    public function test_demandeur_dernieres_activites_limitees_a_ses_demandes(): void
    {
        $dem = $this->compte('Demandeur');
        $autre = $this->compte('Demandeur');
        $this->evenement($this->demande($dem, 'En attente supérieur'), J::SOUMISSION, '2026-11-27 09:00:00', $dem);
        $this->evenement($this->demande($autre, 'En attente supérieur'), J::SOUMISSION, '2026-11-28 09:00:00', $autre);

        $activites = $this->donnees($dem)['activites'];
        $this->assertCount(1, $activites);
        $this->assertSame('Soumission', $activites[0]['libelle']);
    }

    public function test_superieur_perimetre_habilitations_et_remplacements_en_vigueur(): void
    {
        $sup = $this->superieurDe($this->agence);
        $troisieme = Agence3::creer();
        $dans = $this->compte('Demandeur');
        $enInterim = $this->compte('Demandeur', [], $this->autreAgence);
        $horsPerimetre = $this->compte('Demandeur', [], $troisieme);

        InterimValidation::forceCreate(['entite_type' => 'agence', 'entite_id' => $this->autreAgence->id, 'user_id' => $sup->id,
            'debut_le' => '2026-11-20', 'fin_le' => '2026-12-10']);
        // Remplacements expiré et révoqué : jamais pris en compte.
        InterimValidation::forceCreate(['entite_type' => 'agence', 'entite_id' => $troisieme->id, 'user_id' => $sup->id, 'debut_le' => '2026-11-01', 'fin_le' => '2026-11-15']);
        InterimValidation::forceCreate(['entite_type' => 'agence', 'entite_id' => $troisieme->id, 'user_id' => $sup->id, 'debut_le' => '2026-11-20',
            'fin_le' => '2026-12-31', 'revoque_le' => '2026-11-25 10:00:00']);

        $this->demande($dans, 'En attente supérieur', ['objet' => 'Son entité']);
        $this->demande($enInterim, 'En attente supérieur', ['objet' => 'Remplacement']);
        $this->demande($horsPerimetre, 'En attente supérieur', ['objet' => 'Hors périmètre']);
        $this->demande($sup, 'En attente supérieur', ['objet' => 'Sa propre demande']);
        $this->demande($dans, 'En attente supérieur', ['objet' => 'Archivée', 'archiver' => 1]);
        $rejet = $this->demande($dans, 'En préparation');
        $this->evenement($rejet, J::REJET_SUPERIEUR, '2026-11-25 09:00:00', $sup, 'x');
        $validee = $this->demande($dans, 'En attente gestionnaire');
        $this->evenement($validee, J::SOUMISSION, '2026-11-23 09:00:00', $dans);
        $this->evenement($validee, J::VALIDATION_SUPERIEUR, '2026-11-25 09:00:00', $sup);
        $ancienne = $this->demande($dans, 'En attente gestionnaire');
        $this->evenement($ancienne, J::VALIDATION_SUPERIEUR, '2026-10-25 09:00:00', $sup);          // mois précédent

        $d = $this->donnees($sup);
        // Décision A (01/12/2026) : l'intérim sur une AUTRE agence est sans effet.
        $this->assertSame(['Son entité'], array_column($d['file'], 'objet'));
        $this->assertSame(1, $d['indicateurs']['en_attente']);
        $this->assertSame(1, $d['indicateurs']['rejets']);
        $this->assertSame(1, $d['indicateurs']['validees_mois']);
        $this->assertSame(2.0, $d['indicateurs']['delai_moyen'], 'soumission lundi 23, décision mercredi 25');
        $this->assertCount(0, $d['perimetre']['remplacements'], 'aucun remplacement inter-entités effectif');
        // Circuit : son entité et ses propres demandes non archivées, jamais une autre entité.
        $this->assertSame(2, $d['circuit']['superieur']['total']);
        // Ordre chronologique inverse (même instant : dernier enregistré d'abord).
        $this->assertSame(['Validée', 'Rejeté', 'Validée'], array_map(fn ($x) => $x['rejet'] ? 'Rejeté' : 'Validée', $d['decisions']));

        // Case cliquable : liste limitée au périmètre.
        $liste = $this->donnees($sup, ['espace' => 'superieur', 'etape' => 'superieur'])['etape_choisie'];
        $this->assertNotContains('Hors périmètre', array_column($liste['lignes'], 'objet'));
        $this->assertNull($this->donnees($sup, ['etape' => 'inconnue'])['etape_choisie']);

        $page = $this->tableau($sup)->getContent();
        $this->assertStringNotContainsString('Hors périmètre', $page);
        $this->assertStringNotContainsString('Valider</button>', $page);
    }

    public function test_validateur_demande_file_signal_et_rejets_finaux(): void
    {
        $vd = $this->compte(['ValidateurDemande', 'Demandeur']);
        $dem = $this->compte('Demandeur');

        $modifiee = $this->demande($dem, 'En attente validation finale', ['objet' => 'Modifiée']);
        $this->evenement($modifiee, J::VALIDATION_GESTIONNAIRE, '2026-11-26 09:00:00');
        $this->evenement($modifiee, J::MODIFICATION_QUANTITES, '2026-11-27 09:00:00', null, 'Budget');
        // Modification d'un passage précédent (avant la dernière validation du gestionnaire) : pas de signal.
        $ancienne = $this->demande($dem, 'En attente validation finale', ['objet' => 'Ancienne modification']);
        $this->evenement($ancienne, J::MODIFICATION_QUANTITES, '2026-11-10 09:00:00', null, 'x');
        $this->evenement($ancienne, J::REJET_FINAL, '2026-11-11 09:00:00', $vd, 'x');
        $this->evenement($ancienne, J::VALIDATION_GESTIONNAIRE, '2026-11-27 09:00:00');
        ArticleDemande::factory()->create(['demande_id' => $ancienne->id, 'article_id' => Article::factory()->create()->id, 'quantite' => 3, 'quantite_accordee' => 0]);
        ArticleDemande::factory()->create(['demande_id' => $ancienne->id, 'article_id' => Article::factory()->create()->id, 'quantite' => 3, 'quantite_accordee' => 2]);
        $this->demande($vd, 'En attente validation finale', ['objet' => 'Sa propre demande']);
        $rejet = $this->demande($dem, 'En préparation');
        $this->evenement($rejet, J::REJET_FINAL, '2026-11-25 09:00:00', $vd, 'Quantités à revoir');
        $finale = $this->demande($dem, 'En attente livraison');
        $this->evenement($finale, J::VALIDATION_GESTIONNAIRE, '2026-11-23 09:00:00');
        $this->evenement($finale, J::VALIDATION_FINALE, '2026-11-24 09:00:00', $vd);

        $d = $this->donnees($vd);
        $file = collect($d['file'])->keyBy('objet');
        $this->assertSame(['Modifiée', 'Ancienne modification'], $file->keys()->all());
        $this->assertTrue($file['Modifiée']['quantites_modifiees']);
        $this->assertFalse($file['Ancienne modification']['quantites_modifiees']);
        $this->assertSame([2, 1], [$file['Ancienne modification']['lignes'], $file['Ancienne modification']['lignes_accordees']]);
        $this->assertSame(['en_attente' => 2, 'rejets' => 1, 'validees_mois' => 1],
            array_intersect_key($d['indicateurs'], array_flip(['en_attente', 'rejets', 'validees_mois'])));
        $this->assertSame(1.0, $d['indicateurs']['delai_moyen']);

        $this->tableau($vd)->assertSee('Quantités modifiées')->assertDontSee('Sa propre demande');
    }
}

/** Troisième agence (hors périmètre). */
final class Agence3
{
    public static function creer(): \App\Models\Agence
    {
        return \App\Models\Agence::factory()->create(['nom' => 'Agence Banfora']);
    }
}
