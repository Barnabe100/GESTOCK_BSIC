<?php

namespace Tests\Feature\LotF;

use App\Models\ArticleCommande;
use App\Models\Commande;
use App\Models\Demande;
use App\Models\Fournisseur;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Str;
use Tests\Feature\Etats\OutilsEtats;
use Tests\TestCase;

/**
 * Lot F, axe 1 : cohérence des états Excel avec les PDF (colonnes, dates,
 * valeurs nulles, libellés CMUP, formats) et exactitude des exports de listes.
 */
class LotFExportsExcelTest extends TestCase
{
    use OutilsEtats;
    use RefreshDatabase;

    private const PERIODE = ['date_debut' => '2026-01-01', 'date_fin' => '2026-06-30'];

    private const ETATS_PERIODE = ['etats.stocks.excel', 'etats.stocks_valorises.excel', 'etats.entrees_stock.excel', 'etats.sorties_stock.excel',
        'etats.stock_final.excel', 'etats.demandes.par_agence.excel', 'etats.demandes.par_departement.excel'];

    private const ETATS_SANS_PERIODE = ['etats.demandes.validees.excel', 'etats.demandes.par_service.excel', 'etats.articles.stock_par_article.excel'];

    protected function setUp(): void
    {
        parent::setUp();
        $this->preparerEtats();
        $toner = $this->article('Toner', 1000, 0, 'Consommables');
        $this->entree($toner, 10, 1000, '2026-01-10');
        $ramette = $this->article('Ramette', 2500, 20, 'Fournitures');
        $this->demandeLivree($this->demandeur('Siège'), '2026-03-05', [[$toner, 4, 4], [$ramette, 5, 5]]);
        $this->demandeLivree($this->demandeur('Agence Bobo', 'Département B'), '2026-04-07', [[$ramette, 2, 2]]);
    }

    /** Valeurs d'une ligne (à partir de la colonne A). */
    private function ligne($feuille, int $n): array
    {
        return $feuille->rangeToArray('A'.$n.':'.$feuille->getHighestColumn().$n, null, false, false)[0];
    }

    public function test_demandes_validees_et_par_service_memes_colonnes_et_lignes_que_le_pdf(): void
    {
        foreach ([
            ['etats.demandes.validees', 'etats.demandes.demandes_validees', ['N° demande', 'Objet', 'Date', 'Utilisateur', 'Validation']],
            ['etats.demandes.par_service', 'etats.demandes.demandes_par_service', ['N° demande', 'Objet', 'Date', 'Utilisateur', 'Service', 'Validation']],
        ] as [$route, $vue, $entetes]) {
            $f = $this->feuille($route.'.excel');
            $this->assertSame($entetes, $this->ligne($f, 5), $route);

            // Mêmes demandes, dans le même ordre, que le PDF.
            $pdf = $this->donneesVue($route.'.pdf', $vue)['demandes']->pluck('numero')->all();
            $excel = [];
            for ($l = 6; $l <= $f->getHighestRow(); $l++) {
                $excel[] = $f->getCell('A'.$l)->getValue();
            }
            $this->assertSame($pdf, $excel, $route);
            $this->assertSame(Demande::orderBy('id')->pluck('numero')->all(), $excel);

            // Date : vraie date Excel affichée jj-mm-aaaa.
            $c = $f->getCell('C6');
            $this->assertIsFloat($c->getValue(), $route);
            $this->assertSame('05-03-2026', $c->getFormattedValue(), $route);
            // Texte du PDF : la référence de la demande y figure aussi.
            $this->assertStringContainsString($excel[0], $this->textePdf($route.'.pdf'));
        }
    }

    public function test_stock_a_zero_ecrit_zero_et_non_une_cellule_vide(): void
    {
        $f = $this->feuille('etats.articles.stock_par_article.excel');
        $toner = null;
        for ($l = 6; $l <= $f->getHighestRow(); $l++) {
            if ($f->getCell('B'.$l)->getValue() === 'Toner') {
                $toner = $l;
            }
        }
        $this->assertNotNull($toner);
        $this->assertSame(0, $f->getCell('D'.$toner)->getValue(), 'Stock disponible nul : 0, comme dans le PDF.');
        $this->assertSame('#,##0', $f->getCell('D'.$toner)->getStyle()->getNumberFormat()->getFormatCode());
        $this->assertMatchesRegularExpression('/Toner\s+Consommables\s+0\s+/', $this->textePdf('etats.articles.stock_par_article.pdf'));

        // Export de la liste des articles : même correction.
        $liste = $this->feuille('articles.export.excel');
        for ($l = 2; $l <= $liste->getHighestRow(); $l++) {
            if ($liste->getCell('B'.$l)->getValue() === 'Toner') {
                $this->assertSame(0, $liste->getCell('D'.$l)->getValue());
            }
        }
    }

    public function test_aucun_libelle_cmp_et_cmup_present_ou_attendu(): void
    {
        foreach (array_merge(self::ETATS_PERIODE, self::ETATS_SANS_PERIODE) as $route) {
            $f = $this->feuille($route, in_array($route, self::ETATS_PERIODE, true) ? self::PERIODE : []);
            $textes = [];
            foreach ($f->getRowIterator() as $r) {
                foreach ($r->getCellIterator() as $c) {
                    if (is_string($c->getValue())) {
                        $textes[] = $c->getValue();
                    }
                }
            }
            $tout = implode(' | ', $textes);
            $this->assertDoesNotMatchRegularExpression('/\bCMP\b/u', $tout, $route);
            if (in_array($route, ['etats.stock_final.excel', 'etats.demandes.par_agence.excel', 'etats.demandes.par_departement.excel'], true)) {
                $this->assertStringContainsString('CMUP', $tout, $route);
            }
        }
    }

    public function test_dates_de_tous_les_etats_en_vraies_dates_jj_mm_aaaa(): void
    {
        foreach (['etats.entrees_stock.excel' => 'A', 'etats.sorties_stock.excel' => 'A', 'etats.stock_final.excel' => 'A',
            'etats.demandes.par_agence.excel' => 'A', 'etats.demandes.par_departement.excel' => 'A'] as $route => $col) {
            $f = $this->feuille($route, self::PERIODE);
            $vues = 0;
            for ($l = 6; $l <= $f->getHighestRow(); $l++) {
                $c = $f->getCell($col.$l);
                if (is_float($c->getValue())) {
                    $vues++;
                    $this->assertSame('dd-mm-yyyy', $c->getStyle()->getNumberFormat()->getFormatCode(), "$route $col$l");
                    $this->assertMatchesRegularExpression('/^\d{2}-\d{2}-\d{4}$/', $c->getFormattedValue());
                }
            }
            $this->assertGreaterThan(0, $vues, $route);
        }
    }

    public function test_export_des_lignes_de_commande_prix_unitaire_et_total_reels(): void
    {
        $c = Commande::forceCreate(['numero_bon_commande' => 'BC-F1', 'date' => '2026-05-02', 'montant' => 1250.5,
            'fournisseur_id' => Fournisseur::factory()->create()->id, 'statut' => 'En préparation', 'validation' => 0, 'livraison' => 0, 'archiver' => 0]);
        ArticleCommande::create(['commande_id' => $c->id, 'article_id' => $this->article('Stylo', 100)->id, 'quantite' => 4, 'prix_unitaire' => 150.25,
            'quantite_livree' => 0, 'quantite_restante' => 4]);

        $f = $this->feuille('articles-commandes.export.excel');
        $this->assertSame(['Numéro BC', 'Fournisseur', 'Article', 'Quantité', 'Prix unitaire', 'Total', 'Date commande'], $this->ligne($f, 1));
        $this->assertSame('BC-F1', $f->getCell('A2')->getValue());
        $this->assertEquals(150.25, $f->getCell('E2')->getValue(), 'Prix unitaire réel (il était vide).');
        $this->assertEquals(601, $f->getCell('F2')->getValue(), 'Total = quantité × prix unitaire (il valait 0).');
        $this->assertSame(['#,##0', '#,##0.00', '#,##0', 'dd-mm-yyyy'], array_map(fn ($col) => $f->getStyle($col.'2')->getNumberFormat()->getFormatCode(), ['D', 'E', 'F', 'G']));
        $this->assertSame('02-05-2026', $f->getCell('G2')->getFormattedValue());

        $liste = $this->feuille('commandes.export.excel');
        $this->assertEquals(1250.5, $liste->getCell('E2')->getValue());
        $this->assertSame('#,##0', $liste->getStyle('E2')->getNumberFormat()->getFormatCode());
    }

    public function test_valeurs_manquantes_conservees_et_quantites_nulles_ecrites(): void
    {
        // Une demande dont la quantité accordée n'est pas encore saisie : cellule vide (valeur absente),
        // jamais 0 inventé ; une quantité de 0 reste 0.
        $d = Demande::factory()->create(['statut' => 'En préparation']);
        \App\Models\ArticleDemande::factory()->create(['demande_id' => $d->id, 'article_id' => $this->article('Gomme', 10)->id, 'quantite' => 0]);
        $f = $this->feuille('articles-demandes.export.excel');
        $trouve = false;
        for ($l = 2; $l <= $f->getHighestRow(); $l++) {
            if ($f->getCell('A'.$l)->getValue() === $d->numero) {
                $trouve = true;
                $this->assertSame(0, $f->getCell('E'.$l)->getValue());
            }
        }
        $this->assertTrue($trouve);
        // Description absente d'une demande : cellule vide, pas de texte inventé.
        $liste = $this->feuille('demandes.export.excel');
        $this->assertContains($liste->getCell('F2')->getValue(), [null, '']);
    }

    public function test_droits_d_acces_aux_exports_inchanges(): void
    {
        $demandeur = $this->demandeur('Siège');
        foreach (['etats.demandes.validees.excel', 'etats.articles.stock_par_article.excel', 'articles-commandes.export.excel', 'commandes.export.excel'] as $route) {
            $this->actingAs($demandeur)->get(route($route))->assertForbidden();
        }
        $this->actingAs($this->gestionnaire)->get(route('etats.demandes.validees.excel'))->assertOk();
    }
}
