<?php

namespace Tests\Feature\Etats;

use App\Etats\Classement;
use App\Etats\EtatsDemandes;
use App\Etats\EtatsStock;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * Classement des états : catégorie puis article, ordre alphabétique français
 * insensible à la casse, accents gérés, désignations proches départagées de
 * façon stable ; « Sans catégorie » en dernier ; même ordre en PDF et Excel.
 */
class ClassementEtatsTest extends TestCase
{
    use OutilsEtats;
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->preparerEtats();
    }

    public function test_ordre_alphabetique_francais_casse_accents_et_designations_proches(): void
    {
        $melange = ['Zèbre', 'écran', 'Ecran 22 pouces', 'agrafeuse', 'Écran 24 pouces', 'Ecran', 'Article 10', 'éclairage', 'Article 9', 'Eclairage'];

        $this->assertSame(
            ['agrafeuse', 'Article 9', 'Article 10', 'Eclairage', 'éclairage', 'Ecran', 'écran', 'Ecran 22 pouces', 'Écran 24 pouces', 'Zèbre'],
            Classement::trierTextes($melange)
        );
        // À libellé égal hors accents, la forme sans accent précède (ordre des dictionnaires).
        // Stable et déterministe : même résultat quel que soit l'ordre de départ.
        $this->assertSame(Classement::trierTextes($melange), Classement::trierTextes(array_reverse($melange)));
        $this->assertSame('SIÈGE', Classement::majuscules('Siège'));

        // Catégorie absente (règle de présentation) : « Sans catégorie », toujours en dernier.
        $lignes = Classement::trierLignes([
            ['categorie' => null, 'article' => 'Gomme'],
            ['categorie' => 'Zinc', 'article' => 'Clou'],
            ['categorie' => 'éclairage', 'article' => 'Ampoule'],
        ]);
        $this->assertSame(['Ampoule', 'Clou', 'Gomme'], array_column($lignes, 'article'));
    }

    public function test_etats_de_stock_tries_par_categorie_puis_article(): void
    {
        $this->article('Stylo bleu', 150, 10, 'Fournitures de bureau');
        $this->article('agrafeuse', 4000, 2, 'Fournitures de bureau');
        $this->article('Écran 24 pouces', 90000, 1, 'consommables informatiques');
        $this->article('souris', 3500, 3, 'consommables informatiques');
        $this->article('Ampoule', 1320, 4, 'Éclairage');

        $attendu = [
            ['consommables informatiques', 'Écran 24 pouces'], ['consommables informatiques', 'souris'],
            ['Éclairage', 'Ampoule'],
            ['Fournitures de bureau', 'agrafeuse'], ['Fournitures de bureau', 'Stylo bleu'],
        ];
        $etats = new EtatsStock('2026-01-01', '2026-06-30');
        foreach (['quantite', 'valorise', 'final'] as $etat) {
            $this->assertSame($attendu, array_map(fn ($l) => [$l['categorie'], $l['article']], $etats->$etat()), $etat);
        }

        // PDF et Excel : même ordre des catégories et des articles.
        $periode = ['date_debut' => '2026-01-01', 'date_fin' => '2026-06-30'];
        $texte = $this->textePdf('etats.stocks.pdf', $periode);
        $ordre = ['CATÉGORIE : CONSOMMABLES INFORMATIQUES', 'Écran 24 pouces', 'souris', 'CATÉGORIE : ÉCLAIRAGE', 'Ampoule',
            'CATÉGORIE : FOURNITURES DE BUREAU', 'agrafeuse', 'Stylo bleu'];
        $positions = array_map(fn ($t) => mb_strpos($texte, $t), $ordre);
        $this->assertNotContains(false, $positions);
        $this->assertSame($positions, collect($positions)->sort()->values()->all(), 'Ordre du PDF');

        $excel = collect($this->lignesFeuille($this->feuille('etats.stocks.excel', $periode)))->pluck(0)->filter()->values()->all();
        $this->assertSame(array_merge(['INTITULÉ'], $ordre), $excel, 'Même ordre dans l’Excel');
    }

    public function test_demandes_entites_et_categories_triees_sans_perte_ni_doublon(): void
    {
        $a = $this->article('Stylo bleu', 150, 100, 'fournitures');
        $b = $this->article('agrafeuse', 4000, 10, 'Consommables');
        $c = $this->article('Écran', 90000, 5, 'Consommables');
        $siege = $this->demandeur('Siège');
        $bobo = $this->demandeur('agence de Bobo');
        $this->demandeLivree($siege, '2026-03-01', [[$a, 2, 2], [$b, 1, 1]]);
        $this->demandeLivree($bobo, '2026-02-01', [[$c, 1, 1], [$a, 3, 3]]);
        $this->demandeLivree($siege, '2026-01-15', [[$a, 1, 1]]);

        $etat = EtatsDemandes::etat('agence', ['date_debut' => '2026-01-01', 'date_fin' => '2026-12-31']);
        $this->assertSame(['agence de Bobo', 'Siège'], array_column($etat['groupes'], 'nom'));
        // « fournitures » (minuscule) après « Consommables » : tri insensible à la casse.
        $this->assertSame(['Consommables', 'fournitures'], array_keys($etat['groupes'][0]['categories']));
        // Siège : catégorie « Consommables » (agrafeuse) puis « fournitures » (Stylo bleu, deux demandes triées par date).
        $siegeLignes = collect($etat['groupes'][1]['categories'])->map(fn ($c) => array_map(fn ($l) => $l['article'].' '.$l['date'], $c['lignes']))->all();
        $this->assertSame(['Consommables' => ['agrafeuse 2026-03-01'], 'fournitures' => ['Stylo bleu 2026-01-15', 'Stylo bleu 2026-03-01']], $siegeLignes);

        // Aucune ligne perdue ni dupliquée : 5 lignes de demande, 5 lignes d'état.
        $total = collect($etat['groupes'])->flatMap(fn ($g) => collect($g['categories'])->flatMap(fn ($c) => $c['lignes']))->count();
        $this->assertSame(5, $total);

        $texte = $this->textePdf('etats.demandes.par_agence.pdf', ['date_debut' => '2026-01-01', 'date_fin' => '2026-12-31']);
        $this->assertLessThan(mb_strpos($texte, 'AGENCE : SIÈGE'), mb_strpos($texte, 'AGENCE : AGENCE DE BOBO'));
    }
}
