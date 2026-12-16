<?php

namespace Tests\Feature\Etats;

use App\Etats\Classement;
use App\Etats\EtatsDemandes;
use App\Etats\EtatsStock;
use App\Etats\FormatEtat;
use App\Etats\Valorisation;
use App\Models\Demande;
use App\Models\HistoriqueDemande;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * Corrections issues de la revue finale des états (R-01, R-02, R-04, R-05,
 * R-06, R-11 à R-14).
 */
class CorrectionsRevueEtatsTest extends TestCase
{
    use OutilsEtats;
    use RefreshDatabase;

    private const PERIODE = ['date_debut' => '2026-01-01', 'date_fin' => '2026-12-31'];

    protected function setUp(): void
    {
        parent::setUp();
        $this->preparerEtats();
    }

    public function test_r01_extension_intl_declaree_et_controlee(): void
    {
        $composer = json_decode(file_get_contents(base_path('composer.json')), true);
        $this->assertArrayHasKey('ext-intl', $composer['require']);
        $this->assertTrue(Classement::disponible());
        $this->artisan('gestok:verifier-prerequis')->expectsOutputToContain('Tous les prérequis')->assertSuccessful();
    }

    public function test_r02_nombre_accorde_non_renseigne_cellule_vide_en_pdf_comme_en_excel(): void
    {
        $this->assertSame('', FormatEtat::quantite(null));
        $this->assertSame('0', FormatEtat::quantite(0));
        $a = $this->article('Ramette', 2500, 50);
        $this->demandeLivree($this->demandeur('Siège'), '2026-03-20', [[$a, 4, null]]);

        $texte = $this->textePdf('etats.demandes.par_agence.pdf', self::PERIODE);
        // NB DEMANDÉ 4, NB ACCORDÉ vide, CMUP 2 500,00, VALEUR 10 000 (quantité livrée = demandée).
        $this->assertMatchesRegularExpression('/Ramette.*\s4\s+2 500,00\s+10 000/u', $texte);
        $this->assertDoesNotMatchRegularExpression('/Ramette.*\s4\s+0\s+2 500,00/u', $texte);
        $ligne = collect($this->lignesFeuille($this->feuille('etats.demandes.par_agence.excel', self::PERIODE)))->first(fn ($l) => $l[2] === 'Ramette');
        $this->assertNull($ligne[5]);
    }

    public function test_r04_note_des_limites_construite_sur_les_lignes_affichees(): void
    {
        // Agrafe : entrée sans prix en 2025, stock revenu à zéro, puis entrée avec prix : tout est déterminable en 2026.
        $agrafe = $this->article('Agrafe', 100);
        $this->entree($agrafe, 5, null, '2025-03-01');
        $this->sortie($agrafe, 5, '2025-04-01');
        $this->entree($agrafe, 10, 200, '2026-02-01');
        $toner = $this->article('Toner', 1000);
        $this->entree($toner, 4, 1000, '2026-02-01');
        $this->sortie($toner, 1, '2026-02-10');
        $balai = $this->article('Balai', null, 3, 'Entretien');

        $e = new EtatsStock('2026-01-01', '2026-06-30');
        $lacunes = $e->lacunes($e->final());
        $this->assertSame([Valorisation::STOCK_INITIAL_SANS_PRIX => [$balai->id => 'Balai']], $lacunes, 'Seule la ligne non déterminable est citée.');

        $sorties = $this->textePdf('etats.sorties_stock.pdf', ['date_debut' => '2026-01-01', 'date_fin' => '2026-06-30', 'article_id' => $toner->id]);
        $this->assertStringNotContainsString('Limites des données', $sorties);
        $this->assertStringNotContainsString('Agrafe', $sorties);
        $this->assertStringNotContainsString('Balai', $sorties);
    }

    public function test_r05_excel_sans_fusion_dans_les_donnees_et_filtre_automatique(): void
    {
        $this->article('Balai', null, 5, 'Entretien');
        $t = $this->article('Toner', 1000, 0, 'Consommables');
        $this->entree($t, 10, 1000, '2026-01-10');
        $this->demandeLivree($this->demandeur('Siège'), '2026-03-05', [[$t, 2, 2]]);

        // C-B (décision du 16-12-2026) : colonnes « Ajustements + / − » ajoutées aux états en
        // quantité (E → G) et valorisé (I → M) ; nouvel état des ajustements d'inventaire (J).
        foreach ([['etats.stock_final.excel', 6, 'E'], ['etats.stocks_valorises.excel', 6, 'M'], ['etats.entrees_stock.excel', 6, 'D'],
            ['etats.sorties_stock.excel', 6, 'D'], ['etats.stocks.excel', 5, 'G'], ['etats.demandes.par_agence.excel', 5, 'H'],
            ['etats.demandes.par_departement.excel', 5, 'H'], ['etats.demandes.validees.excel', 5, 'E'],
            ['etats.demandes.par_service.excel', 5, 'F'], ['etats.articles.stock_par_article.excel', 5, 'F']] as [$route, $entete, $derniere]) {
            $f = $this->feuille($route, str_contains($route, 'validees') || str_contains($route, 'service') || str_contains($route, 'article') ? [] : self::PERIODE);
            foreach ($f->getMergeCells() as $plage) {
                [$debut] = explode(':', $plage);
                $this->assertLessThanOrEqual($entete, (int) preg_replace('/\D/', '', $debut), "$route : fusion $plage dans les données");
            }
            $filtre = $f->getAutoFilter()->getRange();
            $this->assertMatchesRegularExpression('/^A'.$entete.':'.$derniere.'\d+$/', $filtre, $route);
        }
    }

    public function test_r06_valorise_equilibre_exactement_au_franc(): void
    {
        $a = $this->article('Vis', 1);
        $this->entree($a, 1, 1, '2026-01-05');
        $this->entree($a, 2, 2, '2026-01-06');
        $this->sortie($a, 1, '2026-01-10');
        $this->sortie($a, 1, '2026-01-11');
        $l = (new EtatsStock('2026-01-01', '2026-01-31'))->valorise()[0];
        $this->assertSame($l['stock_fin_valeur'], $l['stock_debut_valeur'] + $l['entree_valeur'] - $l['sortie_valeur']);
        $this->assertSame([0.0, 5.0, 3.0, 2.0], [$l['stock_debut_valeur'], $l['entree_valeur'], $l['sortie_valeur'], $l['stock_fin_valeur']]);
        // Cohérence avec l'état des sorties et le stock final.
        $e = new EtatsStock('2026-01-01', '2026-01-31');
        $this->assertSame(3.0, array_sum(array_column($e->sorties(), 'valeur')));
        $this->assertSame(2.0, $e->final()[0]['valeur']);
    }

    public function test_r12_demande_sans_ligne_meme_reponse_en_pdf_et_excel(): void
    {
        Demande::factory()->create(['user_id' => $this->demandeur('Siège')->id, 'date' => '2026-03-01', 'statut' => 'Livrée - Demande clôturée', 'livraison' => 1]);

        $this->actingAs($this->gestionnaire)->get(route('etats.demandes.par_agence.pdf', self::PERIODE))->assertRedirect();
        $this->actingAs($this->gestionnaire)->get(route('etats.demandes.par_agence.excel', self::PERIODE))->assertRedirect();
    }

    public function test_r13_livraison_ancienne_cmup_a_l_instant_journalise_sinon_signalee(): void
    {
        $a = $this->article('Toner', 1000);
        $this->entree($a, 10, 1000, '2026-03-01');
        // Livraison ancienne (sans sortie rattachée) le 20/03 à 10 h ; une entrée à 2 000 est saisie le même jour, après.
        $d = $this->demandeLivree($this->demandeur('Siège'), '2026-03-20', [[$a, 4, 4]], false);
        $this->travelTo(now()->setDate(2026, 3, 20)->setTime(15, 0));
        $this->entree($a, 10, 2000, '2026-03-20');
        $this->travelBack();

        // Sans horodatage : CMUP de fin de journée (1 500), limite signalée.
        $etat = EtatsDemandes::etat('agence', self::PERIODE);
        $ligne = $etat['groupes'][0]['categories']['Fournitures']['lignes'][0];
        $this->assertSame([1500.0, 6000.0], [$ligne['cmp'], $ligne['valeur']]);
        $this->assertArrayHasKey(Valorisation::LIVRAISON_MEME_JOUR, $etat['lacunes']);

        // Instant de livraison journalisé (10 h) : l'entrée de 15 h n'est pas prise en compte.
        HistoriqueDemande::create(['demande_id' => $d->id, 'action' => 'livraison', 'etape' => 'livraison', 'created_at' => '2026-03-20 10:00:00']);
        $etat = EtatsDemandes::etat('agence', self::PERIODE);
        $ligne = $etat['groupes'][0]['categories']['Fournitures']['lignes'][0];
        $this->assertSame([1000.0, 4000.0], [$ligne['cmp'], $ligne['valeur']]);
        $this->assertSame([], $etat['lacunes']);
    }

    public function test_r11_r14_intitules_longs_lisibles_et_libelles_de_total(): void
    {
        $long = 'Cartouche d’encre noire haute capacité compatible imprimante laser';
        $this->article($long, 100, 3, 'Consommables informatiques et fournitures de bureau');

        $f = $this->feuille('etats.stock_final.excel', self::PERIODE);
        $this->assertTrue($f->getStyle('B8')->getAlignment()->getWrapText(), 'Intitulé long renvoyé à la ligne');
        $this->assertFalse($f->getStyle('A7')->getAlignment()->getWrapText(), 'Libellé de catégorie non coupé');

        $html = view('etats.stocks.etat_valorise', ['data' => (new EtatsStock('2026-01-01', '2026-12-31'))->valorise(),
            'lacunes' => [], 'dateDebut' => '2026-01-01', 'dateFin' => '2026-12-31'])->render();
        $this->assertMatchesRegularExpression('/<td class="libelle" colspan="2">TOTAL GÉNÉRAL<\/td>/u', $html);
    }
}
