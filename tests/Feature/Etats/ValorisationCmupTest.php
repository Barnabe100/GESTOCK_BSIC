<?php

namespace Tests\Feature\Etats;

use App\Etats\EtatsDemandes;
use App\Etats\EtatsStock;
use App\Etats\Valorisation;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * CMUP (coût moyen unitaire pondéré permanent) et valeurs des états :
 * calcul daté, stock initial, sorties au CMUP applicable, articles sans coût
 * (jamais de valeur inventée), demandes valorisées sans zéro injustifié.
 */
class ValorisationCmupTest extends TestCase
{
    use OutilsEtats;
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->preparerEtats();
    }

    public function test_10_a_1000_puis_10_a_2000_donne_un_cmup_de_1500_et_3_unites_valent_4500(): void
    {
        $a = $this->article('Toner', 1000);
        $this->entree($a, 10, 1000, '2026-01-10');
        $this->entree($a, 10, 2000, '2026-02-10');

        $v = Valorisation::pour([$a]);
        $this->assertSame(1500.0, $v->cmupA($a->id, '2026-03-01'));
        $this->assertSame(4500.0, Valorisation::valeur(3, $v->cmupA($a->id, '2026-03-01')));

        // Dans l'état de stock final : 17 unités sorties, 3 restantes à 1 500.
        $this->sortie($a, 17, '2026-03-05');
        $final = collect((new EtatsStock('2026-01-01', '2026-03-31'))->final())->keyBy('article');
        $this->assertSame([3, 1500.0, 4500.0], [$final['Toner']['quantite'], $final['Toner']['cmp'], $final['Toner']['valeur']]);
    }

    public function test_cmup_permanent_recalcule_apres_chaque_entree_et_sortie_au_cmup_applicable(): void
    {
        $a = $this->article('Toner', 1000);
        $this->entree($a, 10, 1000, '2026-01-10');
        $s1 = $this->sortie($a, 5, '2026-01-20');
        $this->entree($a, 10, 2000, '2026-02-10');
        $s2 = $this->sortie($a, 3, '2026-02-20');

        $v = Valorisation::pour([$a]);
        // (5 × 1 000 + 10 × 2 000) / 15 = 1 666,67 ; une sortie ne change pas le CMUP.
        $this->assertSame(1666.67, Valorisation::cmupPresente($v->cmupA($a->id, '2026-02-15')));
        $this->assertSame(1000.0, $v->cmupAvant($s1->id));
        $this->assertSame(1666.67, Valorisation::cmupPresente($v->cmupAvant($s2->id)));

        $sorties = (new EtatsStock('2026-01-01', '2026-02-28'))->sorties();
        $this->assertSame([5000.0, 5000.0], array_column($sorties, 'valeur'));
        // Stock final : 12 × 1 666,67 = 20 000 (valeur sur le CMUP non arrondi).
        $final = (new EtatsStock('2026-01-01', '2026-02-28'))->final()[0];
        $this->assertSame([12, 1666.67, 20000.0], [$final['quantite'], $final['cmp'], $final['valeur']]);
    }

    public function test_cmup_date_sur_plusieurs_periodes(): void
    {
        $a = $this->article('Toner', 1000);
        $this->entree($a, 10, 1000, '2026-01-10');
        $this->entree($a, 10, 2000, '2026-02-10');

        $janvier = (new EtatsStock('2026-01-01', '2026-01-31'))->final()[0];
        $fevrier = (new EtatsStock('2026-02-01', '2026-02-28'))->final()[0];
        $this->assertSame([10, 1000.0, 10000.0], [$janvier['quantite'], $janvier['cmp'], $janvier['valeur']]);
        $this->assertSame([20, 1500.0, 30000.0], [$fevrier['quantite'], $fevrier['cmp'], $fevrier['valeur']]);

        // Valorisé de février : début au CMUP du 31/01, fin au CMUP du 28/02, et début + entrées - sorties = fin.
        $val = (new EtatsStock('2026-02-01', '2026-02-28'))->valorise()[0];
        $this->assertSame([10, 10000.0, 10, 20000.0, 20, 30000.0], [$val['stock_debut_qte'], $val['stock_debut_valeur'],
            $val['entree_qte'], $val['entree_valeur'], $val['stock_fin_qte'], $val['stock_fin_valeur']]);
    }

    public function test_stock_initial_valorise_au_prix_de_la_fiche_sans_zero(): void
    {
        // Cause des zéros : l'ancien calcul ignorait le stock initial (aucune entrée).
        $a = $this->article('Stylo bleu', 150, 100);

        $final = (new EtatsStock('2026-01-01', '2026-06-30'))->final()[0];
        $this->assertSame([100, 150.0, 15000.0], [$final['quantite'], $final['cmp'], $final['valeur']]);
        $this->assertSame(150.0, $a->fresh()->cmp, 'Fiche article : même CMUP que les états.');

        // Stock initial puis entrée : (20 × 2 500 + 30 × 3 000) / 50 = 2 800.
        $r = $this->article('Ramette', 2500, 20);
        $this->entree($r, 30, 3000, '2026-04-20');
        // Article relu : le premier mouvement a figé le coût du stock initial (R-03).
        $this->assertSame(2800.0, Valorisation::pour([$r->fresh()])->cmupA($r->id, '2026-04-30'));
    }

    public function test_article_sans_historique_de_cout_non_determinable_jamais_invente(): void
    {
        $a = $this->article('Balai', null, 5, 'Entretien');
        $this->article('Stylo', 100, 10);

        $etats = new EtatsStock('2026-01-01', '2026-06-30');
        $final = collect($etats->final())->keyBy('article');
        $this->assertSame(5, $final['Balai']['quantite']);
        $this->assertNull($final['Balai']['cmp']);
        $this->assertNull($final['Balai']['valeur']);
        $this->assertSame(['Balai'], array_values($etats->lacunes($etats->final())['stock_initial_sans_prix']));
        $this->assertNull($a->fresh()->cmp);

        // PDF : « — », total partiel signalé, limite expliquée ; Excel : idem.
        $texte = $this->textePdf('etats.stock_final.pdf', ['date_debut' => '2026-01-01', 'date_fin' => '2026-06-30']);
        $this->assertMatchesRegularExpression('/Balai\s+5\s+—\s+—/u', $texte);
        $this->assertMatchesRegularExpression('/TOTAL GÉNÉRAL\s+1 000 \*/u', $texte);
        $this->assertStringContainsString('Stock initial sans coût unitaire', $texte);

        $f = $this->feuille('etats.stock_final.excel', ['date_debut' => '2026-01-01', 'date_fin' => '2026-06-30']);
        $lignes = collect($this->lignesFeuille($f))->filter(fn ($l) => $l[1] === 'Balai')->first();
        $this->assertSame(['—', '—'], [$lignes[3], $lignes[4]]);
    }

    public function test_stock_nul_puis_nouvelle_entree_et_entree_sans_prix(): void
    {
        $a = $this->article('Souris', 3000);
        $this->entree($a, 4, 3000, '2026-01-10');
        $this->sortie($a, 4, '2026-01-20');
        $final = (new EtatsStock('2026-01-01', '2026-01-31'))->final()[0];
        $this->assertSame([0, 0.0], [$final['quantite'], $final['valeur']], 'Stock nul : valeur nulle.');

        $this->entree($a, 2, 3500, '2026-02-10');
        $this->assertSame(3500.0, Valorisation::pour([$a])->cmupA($a->id, '2026-02-28'), 'Après un stock nul, le CMUP repart du prix d’entrée.');

        // Entrée sans prix : CMUP non déterminable tant que le stock n'est pas revenu à zéro.
        $this->entree($a, 1, null, '2026-03-10');
        $v = Valorisation::pour([$a->fresh()]);
        $this->assertSame(['cmup' => null, 'cause' => Valorisation::ENTREE_SANS_PRIX], $v->etatA($a->id, '2026-03-15'));

        // L'état des entrées conserve l'entrée sans prix (quantité exacte, valeur « — »).
        $entrees = (new EtatsStock('2026-03-01', '2026-03-31'))->entrees();
        $this->assertCount(1, $entrees);
        $this->assertSame([1, null], [$entrees[0]['quantite'], $entrees[0]['valeur']]);
    }

    public function test_demandes_par_agence_valeur_non_nulle_quand_la_quantite_accordee_est_positive(): void
    {
        $stylo = $this->article('Stylo bleu', 150, 100);
        $toner = $this->article('Toner', 1000, 0, 'Consommables');
        $this->entree($toner, 10, 1000, '2026-01-10');
        $u = $this->demandeur('Siège');
        $d1 = $this->demandeLivree($u, '2026-03-20', [[$stylo, 20, 20], [$toner, 6, 5]]);
        $this->entree($toner, 10, 2000, '2026-04-10');
        $d2 = $this->demandeLivree($u, '2026-06-15', [[$toner, 3, 3]]);

        $etat = EtatsDemandes::etat('agence', ['date_debut' => '2026-01-01', 'date_fin' => '2026-12-31']);
        $lignes = collect($etat['groupes'][0]['categories'])->flatMap(fn ($c) => $c['lignes'])->keyBy(fn ($l) => $l['numero'].' '.$l['article']);

        $this->assertSame([150.0, 3000.0], [$lignes[$d1->numero.' Stylo bleu']['cmp'], $lignes[$d1->numero.' Stylo bleu']['valeur']]);
        $this->assertSame([1000.0, 5000.0], [$lignes[$d1->numero.' Toner']['cmp'], $lignes[$d1->numero.' Toner']['valeur']]);
        // CMUP au moment de la 2e livraison : (5 × 1 000 + 10 × 2 000) / 15.
        $this->assertSame([1666.67, 5000.0], [$lignes[$d2->numero.' Toner']['cmp'], $lignes[$d2->numero.' Toner']['valeur']]);
        $this->assertSame(13000.0, $etat['totaux']['valeur']['valeur']);
        $this->assertFalse($etat['totaux']['valeur']['partiel']);

        // Mêmes valeurs dans le PDF et l'Excel.
        $periode = ['date_debut' => '2026-01-01', 'date_fin' => '2026-12-31'];
        $texte = $this->textePdf('etats.demandes.par_agence.pdf', $periode);
        $this->assertMatchesRegularExpression('/Stylo bleu.*20\s+20\s+150,00\s+3 000/u', $texte);
        $this->assertMatchesRegularExpression('/TOTAL GÉNÉRAL\s+13 000/u', $texte);
        $excel = collect($this->lignesFeuille($this->feuille('etats.demandes.par_agence.excel', $periode)));
        $stylo = $excel->first(fn ($l) => $l[2] === 'Stylo bleu');
        $this->assertEquals([$d1->numero, 20, 20, 150, 3000], [$stylo[1], $stylo[4], $stylo[5], $stylo[6], $stylo[7]]);
        $this->assertEquals(13000, $excel->first(fn ($l) => $l[0] === 'TOTAL GÉNÉRAL')[7]);
    }

    public function test_demandes_meme_article_sur_deux_lignes_sans_double_comptage(): void
    {
        $a = $this->article('Ramette', 2500, 50);
        $d = $this->demandeLivree($this->demandeur('Siège'), '2026-03-20', [[$a, 2, 2], [$a, 3, 3]]);

        $etat = EtatsDemandes::etat('departement', ['date_debut' => '2026-01-01', 'date_fin' => '2026-12-31']);
        $lignes = collect($etat['groupes'][0]['categories'])->flatMap(fn ($c) => $c['lignes']);
        $this->assertEqualsCanonicalizing([5000.0, 7500.0], $lignes->pluck('valeur')->all());
        $this->assertSame(12500.0, $etat['totaux']['valeur']['valeur']);
        $this->assertSame($d->numero, $lignes->first()['numero']);
    }

    public function test_livraison_anterieure_a_la_tracabilite_valorisee_au_cmup_de_la_date_de_livraison(): void
    {
        $a = $this->article('Toner', 1000);
        $this->entree($a, 10, 1000, '2026-01-10');
        $this->entree($a, 10, 2000, '2026-05-10');
        // Livraison sans sortie d'origine DEMANDE (données anciennes) : quantité accordée, CMUP du 20/03.
        $this->demandeLivree($this->demandeur('Siège'), '2026-03-20', [[$a, 4, 4]], false);

        $etat = EtatsDemandes::etat('agence', ['date_debut' => '2026-01-01', 'date_fin' => '2026-12-31']);
        $ligne = collect($etat['groupes'][0]['categories'])->flatMap(fn ($c) => $c['lignes'])->first();
        $this->assertSame([4, 1000.0, 4000.0], [$ligne['livre'], $ligne['cmp'], $ligne['valeur']]);
    }
}
