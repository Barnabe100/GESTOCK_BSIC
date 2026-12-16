<?php

namespace Tests\Feature\Etats;

use App\Etats\EtatsStock;
use Illuminate\Foundation\Testing\RefreshDatabase;
use PhpOffice\PhpSpreadsheet\Shared\Date;
use Tests\TestCase;

/**
 * Présentation des états : dates jj-mm-aaaa (PDF) et vraies dates Excel
 * (dd-mm-yyyy, triables et filtrables), titres uniformes sur une ligne (deux
 * au maximum), nombreuses catégories, cohérence des totaux PDF / Excel,
 * colonnes de l'état de stock final et de l'état en quantité.
 */
class PresentationEtatsTest extends TestCase
{
    use OutilsEtats;
    use RefreshDatabase;

    private const PERIODE = ['date_debut' => '2026-01-01', 'date_fin' => '2026-06-30'];

    /** Route PDF => [route Excel, titre attendu, période affichée]. */
    private const ETATS = [
        'etats.stocks.pdf' => ['etats.stocks.excel', 'ÉTAT DES STOCKS EN QUANTITÉ', true],
        'etats.stocks_valorises.pdf' => ['etats.stocks_valorises.excel', 'ÉTAT VALORISÉ DES STOCKS', true],
        'etats.entrees_stock.pdf' => ['etats.entrees_stock.excel', 'ÉTAT DES ENTRÉES DE STOCK', true],
        'etats.sorties_stock.pdf' => ['etats.sorties_stock.excel', 'ÉTAT DES SORTIES DE STOCK', true],
        'etats.stock_final.pdf' => ['etats.stock_final.excel', 'ÉTAT DE STOCK FINAL', true],
        'etats.demandes.par_agence.pdf' => ['etats.demandes.par_agence.excel', 'ÉTAT DES DEMANDES PAR AGENCE', true],
        'etats.demandes.par_departement.pdf' => ['etats.demandes.par_departement.excel', 'ÉTAT DES DEMANDES PAR DÉPARTEMENT', true],
        'etats.demandes.validees.pdf' => ['etats.demandes.validees.excel', 'ÉTAT DES DEMANDES VALIDÉES', false],
        'etats.demandes.par_service.pdf' => ['etats.demandes.par_service.excel', 'ÉTAT DES DEMANDES PAR SERVICE', false],
        'etats.articles.stock_par_article.pdf' => ['etats.articles.stock_par_article.excel', 'ÉTAT DU STOCK PAR ARTICLE', false],
    ];

    protected function setUp(): void
    {
        parent::setUp();
        $this->preparerEtats();
        $toner = $this->article('Toner', 1000, 0, 'Consommables');
        $this->entree($toner, 10, 1000, '2026-01-10');
        $this->entree($toner, 10, 2000, '2026-02-10');
        $ramette = $this->article('Ramette', 2500, 20, 'Fournitures');
        $this->demandeLivree($this->demandeur('Siège'), '2026-03-05', [[$toner, 4, 4], [$ramette, 5, 5]]);
    }

    public function test_titres_uniformes_identiques_en_pdf_et_excel_sur_deux_lignes_au_plus(): void
    {
        foreach (self::ETATS as $pdf => [$excel, $titre, $avecPeriode]) {
            $parametres = $avecPeriode ? self::PERIODE : [];
            $lignes = array_values(array_filter(array_map('trim', explode("\n", $this->textePdf($pdf, $parametres)))));

            // Titre en tête, sur une ligne (deux au maximum), puis la période.
            $titreLignes = $avecPeriode
                ? array_slice($lignes, 0, array_search('DU 01-01-2026 AU 30-06-2026', $lignes, true))
                : [$lignes[0]];
            $this->assertNotEmpty($titreLignes, $pdf);
            $this->assertLessThanOrEqual(2, count($titreLignes), $pdf);
            $this->assertSame($titre, implode(' ', $titreLignes), $pdf);

            // Excel : même titre en A3 (même police, taille, graisse, alignement), période en A4.
            $f = $this->feuille($excel, $parametres);
            $this->assertSame($titre, $f->getCell('A3')->getValue(), $excel);
            $police = $f->getStyle('A3')->getFont();
            $this->assertSame([true, 14.0, 'Calibri', '000000'], [$police->getBold(), (float) $police->getSize(), $police->getName(), $police->getColor()->getRGB()], $excel);
            $this->assertSame('center', $f->getStyle('A3')->getAlignment()->getHorizontal(), $excel);
            $this->assertSame($avecPeriode ? 'DU 01-01-2026 AU 30-06-2026' : null, $f->getCell('A4')->getValue(), $excel);
        }
    }

    public function test_dates_pdf_au_format_jj_mm_aaaa_sans_date_iso(): void
    {
        foreach (self::ETATS as $pdf => [, , $avecPeriode]) {
            $texte = $this->textePdf($pdf, $avecPeriode ? self::PERIODE : []);
            $this->assertDoesNotMatchRegularExpression('/\b\d{4}-\d{2}-\d{2}\b/', $texte, $pdf);
        }
        $this->assertStringContainsString('30-06-2026', $this->textePdf('etats.stock_final.pdf', self::PERIODE));
        $this->assertMatchesRegularExpression('/10-01-2026\s+Toner/', $this->textePdf('etats.entrees_stock.pdf', self::PERIODE));
        $this->assertMatchesRegularExpression('/05-03-2026\s+DEM-/', $this->textePdf('etats.demandes.par_agence.pdf', self::PERIODE));
    }

    public function test_dates_excel_vraies_dates_triables_et_filtrables(): void
    {
        // [route Excel, colonne des dates, dates attendues dans l'ordre].
        $cas = [
            ['etats.entrees_stock.excel', 'A', ['10-01-2026', '10-02-2026']],
            ['etats.sorties_stock.excel', 'A', ['05-03-2026', '05-03-2026']],
            ['etats.stock_final.excel', 'A', ['30-06-2026', '30-06-2026']],
            ['etats.demandes.par_agence.excel', 'A', ['05-03-2026', '05-03-2026']],
            ['etats.demandes.par_departement.excel', 'A', ['05-03-2026', '05-03-2026']],
            ['etats.demandes.validees.excel', 'C', ['05-03-2026']],
            ['etats.demandes.par_service.excel', 'C', ['05-03-2026']],
        ];
        foreach ($cas as [$route, $colonne, $attendues]) {
            $f = $this->feuille($route, str_contains($route, 'validees') || str_contains($route, 'service') ? [] : self::PERIODE);
            $dates = [];
            for ($l = 6; $l <= $f->getHighestRow(); $l++) {
                $c = $f->getCell($colonne.$l);
                if (is_numeric($c->getValue())) {
                    $this->assertTrue(Date::isDateTime($c), "$route $colonne$l");
                    $this->assertSame('dd-mm-yyyy', $c->getStyle()->getNumberFormat()->getFormatCode(), "$route $colonne$l");
                    $dates[] = $c->getFormattedValue();
                } else {
                    $this->assertDoesNotMatchRegularExpression('/^\d{4}-\d{2}-\d{2}/', (string) $c->getValue(), "$route : aucune date en texte");
                }
            }
            $this->assertSame($attendues, $dates, $route);
        }
    }

    public function test_stock_final_colonnes_et_totaux_coherents_entre_pdf_et_excel(): void
    {
        $texte = $this->textePdf('etats.stock_final.pdf', self::PERIODE);
        foreach (['DATE', 'INTITULÉ', 'QUANTITÉ', 'CMUP', 'VALEUR', 'CATÉGORIE : CONSOMMABLES', 'CATÉGORIE : FOURNITURES', 'TOTAL GÉNÉRAL'] as $libelle) {
            $this->assertStringContainsString($libelle, $texte);
        }
        // Toner : 16 × 1 500 = 24 000 ; Ramette : 15 × 2 500 = 37 500 ; total 61 500.
        $this->assertMatchesRegularExpression('/30-06-2026\s+Toner\s+16\s+1 500,00\s+24 000/u', $texte);
        $this->assertMatchesRegularExpression('/30-06-2026\s+Ramette\s+15\s+2 500,00\s+37 500/u', $texte);
        $this->assertMatchesRegularExpression('/TOTAL GÉNÉRAL\s+61 500/u', $texte);

        $f = $this->feuille('etats.stock_final.excel', self::PERIODE);
        $this->assertSame(['DATE', 'INTITULÉ', 'STOCK EN FIN DE PÉRIODE'], [$f->getCell('A5')->getValue(), $f->getCell('B5')->getValue(), $f->getCell('C5')->getValue()]);
        $this->assertSame(['QUANTITÉ', 'CMUP', 'VALEUR'], [$f->getCell('C6')->getValue(), $f->getCell('D6')->getValue(), $f->getCell('E6')->getValue()]);
        $lignes = collect($this->lignesFeuille($f));
        $this->assertEquals(61500, $lignes->first(fn ($l) => $l[0] === 'TOTAL GÉNÉRAL')[4]);
        $this->assertEquals([16, 1500, 24000], array_slice($lignes->first(fn ($l) => $l[1] === 'Toner'), 2, 3));
        $this->assertSame('#,##0.00', $f->getStyle('D8')->getNumberFormat()->getFormatCode(), 'CMUP à deux décimales');
    }

    public function test_etat_en_quantite_intitule_sans_colonne_de_valorisation(): void
    {
        $texte = $this->textePdf('etats.stocks.pdf', self::PERIODE);
        $this->assertStringContainsString('INTITULÉ', $texte);
        $this->assertStringNotContainsString('INTITULÉ ARTICLE', $texte);
        $this->assertStringNotContainsString('CMUP', $texte);
        $this->assertStringNotContainsString('VALEUR', $texte);

        $f = $this->feuille('etats.stocks.excel', self::PERIODE);
        // C-B : deux colonnes d'ajustements d'inventaire avant le stock de fin.
        $this->assertSame(['INTITULÉ', 'STOCK EN DÉBUT DE PÉRIODE', 'ENTRÉE DE LA PÉRIODE', 'SORTIE DE LA PÉRIODE', 'AJUSTEMENTS + (SURPLUS)', 'AJUSTEMENTS − (MANQUES)', 'STOCK EN FIN DE PÉRIODE'],
            array_map(fn ($c) => $f->getCell($c.'5')->getValue(), ['A', 'B', 'C', 'D', 'E', 'F', 'G']));
        $this->assertSame('G', $f->getHighestColumn());
    }

    public function test_totaux_valorises_identiques_en_pdf_et_excel_et_equilibres(): void
    {
        $val = (new EtatsStock(self::PERIODE['date_debut'], self::PERIODE['date_fin']))->valorise();
        $somme = fn ($cle) => array_sum(array_column($val, $cle));
        // Début + entrées - sorties = fin (Ramette 50 000 + 30 000 - 12 500 - 6 000 = 61 500).
        $this->assertEquals($somme('stock_fin_valeur'), $somme('stock_debut_valeur') + $somme('entree_valeur') - $somme('sortie_valeur'));
        $this->assertEquals(61500, $somme('stock_fin_valeur'));

        $texte = $this->textePdf('etats.stocks_valorises.pdf', self::PERIODE);
        // C-B : colonnes d'ajustements (nulles ici) entre les sorties et le stock de fin ; autres totaux inchangés.
        $this->assertMatchesRegularExpression('/TOTAL GÉNÉRAL\s+50 000\s+30 000\s+18 500\s+0\s+0\s+61 500/u', $texte);
        $excel = collect($this->lignesFeuille($this->feuille('etats.stocks_valorises.excel', self::PERIODE)))->first(fn ($l) => $l[0] === 'TOTAL GÉNÉRAL');
        $this->assertEquals([50000, 30000, 18500, 0, 0, 61500], [$excel[2], $excel[4], $excel[6], $excel[8], $excel[10], $excel[12]]);
    }

    public function test_nombreuses_categories_aux_libelles_longs_sans_chevauchement_du_titre(): void
    {
        foreach (range(1, 40) as $i) {
            $this->article(sprintf('Article %02d', $i), 100, $i, sprintf('Catégorie de fournitures et consommables n° %02d pour les services', $i));
        }
        $texte = $this->textePdf('etats.stock_final.pdf', self::PERIODE);
        $lignes = array_values(array_filter(array_map('trim', explode("\n", $texte))));
        $this->assertSame(['ÉTAT DE STOCK FINAL', 'DU 01-01-2026 AU 30-06-2026'], array_slice($lignes, 0, 2), 'Titre puis période, sans chevauchement');
        foreach (range(1, 40) as $i) {
            $this->assertSame(1, substr_count($texte, sprintf('Article %02d', $i)), "Article $i : ni perdu ni dupliqué");
        }
        $this->assertSame(1, substr_count($texte, 'TOTAL GÉNÉRAL'));
        $this->assertSame(1, substr_count($texte, 'ÉTAT DE STOCK FINAL'), 'Titre sur la première page seulement');
    }
}
