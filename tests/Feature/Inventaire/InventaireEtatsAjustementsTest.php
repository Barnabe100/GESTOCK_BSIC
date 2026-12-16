<?php

namespace Tests\Feature\Inventaire;

use App\Etats\EtatsStock;
use App\Etats\Valorisation;
use App\Models\Inventaire;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use PhpOffice\PhpSpreadsheet\IOFactory;
use PhpOffice\PhpSpreadsheet\Worksheet\Worksheet;
use Tests\TestCase;

/** C-B : ajustements d'inventaire présentés distinctement dans les états PDF et Excel. */
class InventaireEtatsAjustementsTest extends TestCase
{
    use OutilsInventaire;
    use RefreshDatabase;

    private array $periode;

    protected function setUp(): void
    {
        parent::setUp();
        $this->preparerInventaire();
        $this->periode = ['date_debut' => now()->subDays(10)->toDateString(), 'date_fin' => now()->toDateString()];
    }

    private function textePdf(string $route): string
    {
        if (! trim((string) shell_exec('command -v pdftotext'))) {
            $this->markTestSkipped('pdftotext indisponible.');
        }
        $r = $this->actingAs($this->gestionnaire)->get(route($route, $this->periode));
        $r->assertOk();
        $this->assertSame('application/pdf', $r->headers->get('content-type'));
        $fichier = tempnam(sys_get_temp_dir(), 'etat');
        file_put_contents($fichier, $r->getContent());
        $texte = (string) shell_exec('pdftotext -layout '.escapeshellarg($fichier).' - 2>/dev/null');
        unlink($fichier);

        return $texte;
    }

    private function feuille(string $route): Worksheet
    {
        $r = $this->actingAs($this->gestionnaire)->post(route($route), $this->periode);
        $r->assertOk();

        return IOFactory::load($r->baseResponse->getFile()->getPathname())->getActiveSheet();
    }

    private function ligneExcel(Worksheet $f, string $premiere): array
    {
        foreach ($f->getRowIterator(5) as $row) {
            $valeurs = [];
            foreach ($row->getCellIterator() as $c) {
                $valeurs[] = $c->getValue();
            }
            if ($valeurs[0] === $premiere) {
                return $valeurs;
            }
        }
        $this->fail("Ligne « $premiere » absente.");
    }

    /** Scénario : CMUP 150 (10 à 100 puis 10 à 200), réception, livraison, manque 4, surplus 3 sur un autre article. */
    private function scenario(): array
    {
        $a = $this->article('Agrafes', 0, 100);
        $this->entree($a, 10, 100, now()->subDays(8)->toDateString());
        $this->entree($a, 10, 200, now()->subDays(6)->toDateString());
        $this->sortie($a, 4, now()->subDays(4)->toDateString());
        $b = $this->article('Bloc-notes', 0, 50);
        $this->entree($b, 6, 50, now()->subDays(8)->toDateString());
        $i = $this->creer(Inventaire::TYPE_PARTIEL, [$a, $b]);
        $this->demarrer($i);
        $this->compter($i, [
            $a->id => ['quantite' => '12', 'motif_ecart' => 'Quatre boîtes abîmées'],
            $b->id => ['quantite' => '9', 'motif_ecart' => 'Retour non enregistré'],
        ]);
        $this->soumettre($i)->assertSessionHas('success');
        $this->valider($i)->assertSessionHas('success');

        return [$a, $b, $i->fresh()];
    }

    public function test_equation_exacte_et_absence_de_double_comptage(): void
    {
        [$a, $b] = $this->scenario();
        $etats = new EtatsStock($this->periode['date_debut'], $this->periode['date_fin']);

        foreach ($etats->quantite() as $l) {
            $this->assertSame($l['stock_fin'], $l['stock_debut'] + $l['entrees'] + $l['ajust_plus'] - $l['sorties'] - $l['ajust_moins'], $l['article']);
        }
        $qa = collect($etats->quantite())->firstWhere('article_id', $a->id);
        $this->assertSame([20, 4, 0, 4, 12], [$qa['entrees'], $qa['sorties'], $qa['ajust_plus'], $qa['ajust_moins'], $qa['stock_fin']]);
        $qb = collect($etats->quantite())->firstWhere('article_id', $b->id);
        $this->assertSame([6, 0, 3, 0, 9], [$qb['entrees'], $qb['sorties'], $qb['ajust_plus'], $qb['ajust_moins'], $qb['stock_fin']]);

        foreach ($etats->valorise() as $l) {
            $this->assertEquals($l['stock_fin_valeur'], $l['stock_debut_valeur'] + $l['entree_valeur'] + $l['ajust_plus_valeur'] - $l['sortie_valeur'] - $l['ajust_moins_valeur'], $l['article']);
            $this->assertSame($l['stock_fin_qte'], $l['stock_debut_qte'] + $l['entree_qte'] + $l['ajust_plus_qte'] - $l['sortie_qte'] - $l['ajust_moins_qte']);
        }
        $va = collect($etats->valorise())->firstWhere('article_id', $a->id);
        // CMUP 150 : manque 4 × 150 = 600 ; sortie 4 × 150 = 600 ; entrées 1 000 + 2 000.
        $this->assertEquals([3000.0, 600.0, 0.0, 600.0, 1800.0], [$va['entree_valeur'], $va['sortie_valeur'], $va['ajust_plus_valeur'], $va['ajust_moins_valeur'], $va['stock_fin_valeur']]);

        // Pas de double comptage : chaque mouvement figure dans un seul état de détail.
        $this->assertSame(3, count($etats->entrees()));
        $this->assertSame(1, count($etats->sorties()));
        $this->assertSame(2, count($etats->ajustements()));
        $this->assertSame(
            DB::table('mouvement_stocks')->count(),
            count($etats->entrees()) + count($etats->sorties()) + count($etats->ajustements())
        );
    }

    public function test_etat_des_ajustements_contenu_et_totaux_separes(): void
    {
        [$a, $b, $i] = $this->scenario();
        $lignes = collect((new EtatsStock($this->periode['date_debut'], $this->periode['date_fin']))->ajustements());

        $la = $lignes->firstWhere('article_id', $a->id);
        $this->assertSame([now()->toDateString(), $i->reference, '-', 4, 0, 4, 150.0, 600.0, 0.0, 600.0, 'Quatre boîtes abîmées'],
            [$la['date'], $la['reference'], $la['sens'], $la['quantite'], $la['qte_surplus'], $la['qte_manque'], $la['cmp'], $la['valeur'], $la['valeur_surplus'], $la['valeur_manque'], $la['motif']]);
        $lb = $lignes->firstWhere('article_id', $b->id);
        $this->assertSame(['+', 3, 3, 0, 50.0, 150.0, 150.0, 0.0, 'Retour non enregistré'],
            [$lb['sens'], $lb['quantite'], $lb['qte_surplus'], $lb['qte_manque'], $lb['cmp'], $lb['valeur'], $lb['valeur_surplus'], $lb['valeur_manque'], $lb['motif']]);
    }

    public function test_concordance_pdf_et_excel_des_etats(): void
    {
        [$a, $b, $i] = $this->scenario();

        // État des ajustements : PDF.
        $pdf = $this->textePdf('etats.ajustements_inventaire.pdf');
        $this->assertStringContainsString('ÉTAT DES AJUSTEMENTS D’INVENTAIRE', $pdf);
        $this->assertStringContainsString($i->reference, $pdf);
        $this->assertStringContainsString('Quatre boîtes abîmées', $pdf);
        $this->assertMatchesRegularExpression('/TOTAL GÉNÉRAL\s+3\s+4\s+150\s+600/u', $pdf);
        // Excel : mêmes colonnes et mêmes totaux.
        $x = $this->feuille('etats.ajustements_inventaire.excel');
        $this->assertSame(['DATE', 'INVENTAIRE', 'INTITULÉ', 'SENS', 'QUANTITÉ', null, 'CMUP APPLIQUÉ', 'VALEUR', null, 'MOTIF DE L’ÉCART'],
            array_map(fn ($c) => $x->getCell($c.'5')->getValue(), range('A', 'J')));
        $this->assertSame(['SURPLUS (+)', 'MANQUE (−)', 'SURPLUS (+)', 'MANQUE (−)'], array_map(fn ($c) => $x->getCell($c.'6')->getValue(), ['E', 'F', 'H', 'I']));
        $total = $this->ligneExcel($x, 'TOTAL GÉNÉRAL');
        $this->assertEquals([3, 4, 150, 600], [$total[4], $total[5], $total[7], $total[8]]);

        // État en quantité : colonnes d'ajustements en PDF et en Excel.
        $q = $this->textePdf('etats.stocks.pdf');
        // En-tête réparti sur deux lignes par la mise en page du PDF.
        $this->assertStringContainsString('AJUSTEMENTS', $q);
        $this->assertStringContainsString('+ (SURPLUS)', $q);
        $this->assertStringContainsString('− (MANQUES)', $q);
        $this->assertMatchesRegularExpression('/Agrafes\s+0\s+20\s+4\s+0\s+4\s+12/u', $q);
        $this->assertEquals(['Agrafes', 0, 20, 4, 0, 4, 12], array_slice($this->ligneExcel($this->feuille('etats.stocks.excel'), 'Agrafes'), 0, 7));

        // État valorisé : mêmes valeurs en PDF et en Excel.
        $v = $this->textePdf('etats.stocks_valorises.pdf');
        $this->assertMatchesRegularExpression('/Agrafes\s+0\s+0\s+20\s+3 000\s+4\s+600\s+0\s+0\s+4\s+600\s+12\s+1 800/u', $v);
        $this->assertEquals(['Agrafes', 0, 0, 20, 3000, 4, 600, 0, 0, 4, 600, 12, 1800], $this->ligneExcel($this->feuille('etats.stocks_valorises.excel'), 'Agrafes'));
    }

    public function test_periode_sans_ajustement_inchangee_hormis_les_colonnes_nulles(): void
    {
        $a = $this->article('Agrafes', 0, 100);
        $this->entree($a, 10, 100, now()->subDays(8)->toDateString());
        $this->sortie($a, 3, now()->subDays(2)->toDateString());
        $etats = new EtatsStock($this->periode['date_debut'], $this->periode['date_fin']);

        $q = collect($etats->quantite())->firstWhere('article_id', $a->id);
        $this->assertSame([0, 10, 3, 0, 0, 7], [$q['stock_debut'], $q['entrees'], $q['sorties'], $q['ajust_plus'], $q['ajust_moins'], $q['stock_fin']]);
        $v = collect($etats->valorise())->firstWhere('article_id', $a->id);
        $this->assertEquals([1000.0, 300.0, 0, 0.0, 0, 0.0, 700.0], [$v['entree_valeur'], $v['sortie_valeur'], $v['ajust_plus_qte'], $v['ajust_plus_valeur'], $v['ajust_moins_qte'], $v['ajust_moins_valeur'], $v['stock_fin_valeur']]);
        $this->assertSame([], $etats->ajustements());
        $this->assertSame([], $v['causes']);
        // Aucune note d'ajustement sur une période sans ajustement.
        $this->assertStringNotContainsString('Ajustements d’inventaire', implode(' ', Valorisation::messagesLacunes($etats->lacunes([['article_id' => $a->id, 'article' => 'Agrafes']]))));
        // État des ajustements vide : refus « aucune donnée » comme les autres états.
        $this->actingAs($this->gestionnaire)->get(route('etats.ajustements_inventaire.pdf', $this->periode))->assertRedirect();
    }

    public function test_anciens_ajustements_sans_sens_toujours_ignores_et_signales(): void
    {
        $a = $this->article('Agrafes', 10, 100);
        DB::table('mouvement_stocks')->insert(['article_id' => $a->id, 'type' => 'AJUSTEMENT', 'quantite' => 99,
            'date_mouvement' => now()->subDay()->toDateString(), 'created_at' => now(), 'updated_at' => now()]);
        $etats = new EtatsStock($this->periode['date_debut'], $this->periode['date_fin']);
        $q = collect($etats->quantite())->firstWhere('article_id', $a->id);
        $this->assertSame([10, 0, 0, 0, 0, 10], [$q['stock_debut'], $q['entrees'], $q['sorties'], $q['ajust_plus'], $q['ajust_moins'], $q['stock_fin']]);
        $this->assertSame([], $etats->ajustements());
        $this->assertStringContainsString('Mouvement d’ajustement non pris en compte',
            implode(' ', Valorisation::messagesLacunes($etats->lacunes([['article_id' => $a->id, 'article' => 'Agrafes']]))));
    }

    public function test_periode_avec_seulement_des_ajustements_qui_se_compensent_n_est_pas_vide(): void
    {
        $a = $this->article('Agrafes', 0, 100);
        $i = $this->inventaireSoumis([[$a, 3]]);
        $this->valider($i)->assertSessionHas('success');
        // Manque de 3 le même jour : stock de début 0, +3, −3, fin 0.
        $j = $this->inventaireSoumis([[$a, 0]]);
        $this->valider($j)->assertSessionHas('success');
        $this->actingAs($this->gestionnaire)->get(route('etats.stocks.pdf', $this->periode))->assertOk();
        $this->actingAs($this->gestionnaire)->post(route('etats.stocks_valorises.excel'), $this->periode)->assertOk();
    }

    public function test_acces_a_l_etat_des_ajustements_comme_les_autres_etats(): void
    {
        $this->scenario();
        $this->actingAs($this->consultant)->get(route('etats.ajustements_inventaire.pdf', $this->periode))->assertOk();
        $this->actingAs($this->controleur)->get(route('etats.ajustements_inventaire.pdf', $this->periode))->assertForbidden();
        $this->actingAs($this->validateur)->post(route('etats.ajustements_inventaire.excel'), $this->periode)->assertForbidden();
        $this->actingAs($this->gestionnaire)->get(route('etats.index'))->assertOk()->assertSee('Etat des ajustements d\'inventaire', false);
    }
}
