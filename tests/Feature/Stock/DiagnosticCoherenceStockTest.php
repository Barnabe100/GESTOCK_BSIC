<?php

namespace Tests\Feature\Stock;

use App\Inventaires\LectureStock;
use App\Models\Article;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

/** H2a : commande gestok:stock:diagnostic-coherence (lecture seule). */
class DiagnosticCoherenceStockTest extends TestCase
{
    use RefreshDatabase;

    private array $a = [];

    private string $dossier;

    protected function setUp(): void
    {
        parent::setUp();
        $this->dossier = sys_get_temp_dir().'/gestok_h2a_'.uniqid();
        mkdir($this->dossier);
        // H2e : les mouvements ne se suppriment plus (déclencheur) ; la base
        // vide se prépare en n'insérant pas le jeu connu.
        if ($this->name() !== 'test_base_sans_article') {
            $this->jeuConnu();
        }
    }

    protected function tearDown(): void
    {
        array_map('unlink', glob($this->dossier.'/*') ?: []);
        @rmdir($this->dossier);
        parent::tearDown();
    }

    private function article(string $libelle, int $initial, int $disponible): Article
    {
        $a = Article::factory()->create(['libelle' => $libelle, 'prix_unitaire' => 100]);
        DB::table('articles')->where('id', $a->id)->update(['stock_initial' => $initial, 'stock_disponible' => $disponible]);

        return $a;
    }

    private function mouvement(Article $a, string $type, int $q, ?string $date, ?string $sens = null): void
    {
        DB::table('mouvement_stocks')->insert(['article_id' => $a->id, 'type' => $type, 'sens' => $sens, 'quantite' => $q,
            'prix_unitaire' => $type === 'ENTREE' ? 100 : null, 'motif' => 'Jeu connu', 'date_mouvement' => $date,
            'created_at' => now(), 'updated_at' => now()]);
    }

    private function jour(int $decalage): string
    {
        return now()->addDays($decalage)->toDateString();
    }

    /** Jeu de données aux résultats connus (voir chaque commentaire). */
    private function jeuConnu(): void
    {
        // Cohérent : 10 + 5 − 2 = 13 = disponible.
        $this->a['coherent'] = $x = $this->article('Cohérent', 10, 13);
        $this->mouvement($x, 'ENTREE', 5, $this->jour(-5));
        $this->mouvement($x, 'SORTIE', 2, $this->jour(-3));
        // Paramétrage écrasé, sans mouvement : disponible 14, registre 10, écart +4.
        $this->a['ecrase'] = $this->article('Paramétrage écrasé', 10, 14);
        // Stock initial négatif compensé : −4 + 10 = 6 = disponible.
        $this->a['initial_negatif'] = $x = $this->article('Initial négatif', -4, 6);
        $this->mouvement($x, 'ENTREE', 10, $this->jour(-5));
        // Registre négatif : 0 + 2 − 5 = −3 ; disponible 0, écart +3 ; négatif depuis J−4.
        $this->a['registre_negatif'] = $x = $this->article('Registre négatif', 0, 0);
        $this->mouvement($x, 'ENTREE', 2, $this->jour(-5));
        $this->mouvement($x, 'SORTIE', 5, $this->jour(-4));
        // Disponible négatif sans mouvement : −2 contre registre 0.
        $this->a['projection_negative'] = $this->article('Disponible négatif', 0, -2);
        // Ajustements signés : 10 + 3 − 2 = 11 = disponible.
        $this->a['ajustements'] = $x = $this->article('Ajustements', 10, 11);
        $this->mouvement($x, 'AJUSTEMENT', 3, $this->jour(-2), '+');
        $this->mouvement($x, 'AJUSTEMENT', 2, $this->jour(-1), '-');
        // Mouvement sans date : registre 8 = disponible ; registre des états 5.
        $this->a['sans_date'] = $x = $this->article('Sans date', 5, 8);
        $this->mouvement($x, 'ENTREE', 3, null);
        // Mouvement futur : registre 9 = disponible ; registre des états 5.
        $this->a['futur'] = $x = $this->article('Futur', 5, 9);
        $this->mouvement($x, 'ENTREE', 4, $this->jour(10));
        // Ancien ajustement sans sens : ignoré, registre 5 = disponible.
        $this->a['sans_sens'] = $x = $this->article('Sans sens', 5, 5);
        $this->mouvement($x, 'AJUSTEMENT', 7, $this->jour(-1));
    }

    private function lireCsv(string $fichier): array
    {
        $contenu = file_get_contents($fichier);
        $this->assertStringStartsWith("\xEF\xBB\xBF", $contenu, 'BOM UTF-8 pour Excel');
        $lignes = array_map(fn ($l) => str_getcsv($l, ';'), array_filter(explode("\n", substr($contenu, 3))));
        $entetes = array_shift($lignes);

        return collect($lignes)->map(fn ($l) => array_combine($entetes, $l))->keyBy('article_id')->all();
    }

    private function instantane(): string
    {
        return json_encode([
            DB::table('articles')->orderBy('id')->get(),
            DB::table('mouvement_stocks')->orderBy('id')->get(),
            DB::table('inventaires')->count(), DB::table('inventaire_lignes')->count(), DB::table('historique_inventaires')->count(),
        ]);
    }

    public function test_calculs_sur_un_jeu_connu_et_export_csv(): void
    {
        $csv = $this->dossier.'/articles.csv';
        $this->artisan('gestok:stock:diagnostic-coherence', ['--csv' => $csv])
            ->expectsOutputToContain('lecture seule')
            ->expectsOutputToContain('Rien n’a été modifié')
            ->assertExitCode(0);

        $r = $this->lireCsv($csv);
        $this->assertCount(9, $r);
        $l = fn (string $cle) => $r[(string) $this->a[$cle]->id];

        $this->assertSame(['10', '13', '13', '0', '13', '2', ''], [$l('coherent')['stock_initial'], $l('coherent')['stock_disponible'], $l('coherent')['stock_registre'], $l('coherent')['ecart'], $l('coherent')['stock_registre_etats'], $l('coherent')['nb_mouvements'], $l('coherent')['anomalies']]);
        $this->assertSame(['14', '10', '4', '0', 'ECART'], [$l('ecrase')['stock_disponible'], $l('ecrase')['stock_registre'], $l('ecrase')['ecart'], $l('ecrase')['nb_mouvements'], $l('ecrase')['anomalies']]);
        $this->assertSame(['6', '0', '-4', 'ouverture', 'STOCK_INITIAL_NEGATIF|REGISTRE_NEGATIF_DANS_LE_TEMPS'],
            [$l('initial_negatif')['stock_registre'], $l('initial_negatif')['ecart'], $l('initial_negatif')['registre_minimum'], $l('initial_negatif')['date_premier_registre_negatif'], $l('initial_negatif')['anomalies']]);
        $this->assertSame(['-3', '3', '-3', $this->jour(-4), 'ECART|REGISTRE_NEGATIF|REGISTRE_NEGATIF_DANS_LE_TEMPS'],
            [$l('registre_negatif')['stock_registre'], $l('registre_negatif')['ecart'], $l('registre_negatif')['registre_minimum'], $l('registre_negatif')['date_premier_registre_negatif'], $l('registre_negatif')['anomalies']]);
        $this->assertSame(['-2', '0', '-2', 'ECART|PROJECTION_NEGATIVE'], [$l('projection_negative')['stock_disponible'], $l('projection_negative')['stock_registre'], $l('projection_negative')['ecart'], $l('projection_negative')['anomalies']]);
        $this->assertSame(['11', '0', '1', '3', '1', '2', '0', ''],
            [$l('ajustements')['stock_registre'], $l('ajustements')['ecart'], $l('ajustements')['ajustements_plus'], $l('ajustements')['quantite_ajustements_plus'], $l('ajustements')['ajustements_moins'], $l('ajustements')['quantite_ajustements_moins'], $l('ajustements')['ajustements_sans_sens'], $l('ajustements')['anomalies']]);
        $this->assertSame(['8', '5', '1', '3', 'MOUVEMENT_SANS_DATE'], [$l('sans_date')['stock_registre'], $l('sans_date')['stock_registre_etats'], $l('sans_date')['mouvements_sans_date'], $l('sans_date')['variation_sans_date'], $l('sans_date')['anomalies']]);
        $this->assertSame(['9', '5', '1', '4', 'MOUVEMENT_FUTUR'], [$l('futur')['stock_registre'], $l('futur')['stock_registre_etats'], $l('futur')['mouvements_futurs'], $l('futur')['variation_futurs'], $l('futur')['anomalies']]);
        $this->assertSame(['5', '0', '1', 'AJUSTEMENT_SANS_SENS'], [$l('sans_sens')['stock_registre'], $l('sans_sens')['ecart'], $l('sans_sens')['ajustements_sans_sens'], $l('sans_sens')['anomalies']]);

        // Tri : écart décroissant en valeur absolue.
        $this->assertSame((int) $this->a['ecrase']->id, (int) array_key_first($r));
        // Même règle que le module Inventaires (LectureStock) pour chaque article.
        foreach ($this->a as $article) {
            $this->assertSame(app(LectureStock::class)->etat($article->fresh())['registre'], (int) $r[(string) $article->id]['stock_registre'], $article->libelle);
        }
    }

    public function test_synthese_dans_la_console(): void
    {
        $this->artisan('gestok:stock:diagnostic-coherence')
            ->expectsTable(['Indicateur', 'Valeur'], [
                ['Articles examinés', 9],
                ['Articles sans mouvement', 2],
                ['Articles en écart (disponible ≠ registre)', 3],
                ['  dont disponible > registre', 2],
                ['  dont disponible < registre', 1],
                ['Somme des écarts en valeur absolue', 9],
                ['Stocks disponibles négatifs', 1],
                ['Registres négatifs', 1],
                ['Stocks initiaux négatifs', 1],
                ['Registres devenus négatifs à un moment', 2],
                ['Mouvements sans date (articles)', '1 (1)'],
                ['Mouvements futurs (articles)', '1 (1)'],
                ['Ajustements + (quantité)', '1 (3)'],
                ['Ajustements − (quantité)', '1 (2)'],
                ['Anciens ajustements sans sens', 1],
                ['Articles présentant au moins une anomalie', 7],
            ])
            ->assertExitCode(0);
    }

    public function test_aucune_donnee_modifiee_et_aucune_requete_d_ecriture(): void
    {
        $avant = $this->instantane();
        $requetes = [];
        DB::listen(function ($q) use (&$requetes) {
            $requetes[] = $q->sql;
        });

        $this->artisan('gestok:stock:diagnostic-coherence', ['--csv' => $this->dossier.'/a.csv', '--mouvements-csv' => $this->dossier.'/m.csv'])->assertExitCode(0);

        $this->assertSame($avant, $this->instantane());
        $ecritures = array_filter($requetes, fn ($sql) => preg_match('/^\s*(insert|update|delete|replace|alter|create|drop|truncate)\b/i', $sql));
        $this->assertSame([], array_values($ecritures));
    }

    public function test_options_filtre_anomalies_date_et_mouvements(): void
    {
        // Anomalies seulement.
        $csv = $this->dossier.'/anomalies.csv';
        $this->artisan('gestok:stock:diagnostic-coherence', ['--csv' => $csv, '--anomalies-seulement' => true])->assertExitCode(0);
        $r = $this->lireCsv($csv);
        $this->assertCount(7, $r);
        $this->assertArrayNotHasKey((string) $this->a['coherent']->id, $r);

        // Filtre par article.
        $csv2 = $this->dossier.'/filtre.csv';
        $this->artisan('gestok:stock:diagnostic-coherence', ['--csv' => $csv2, '--article' => [$this->a['futur']->id, $this->a['ecrase']->id]])->assertExitCode(0);
        $this->assertEqualsCanonicalizing([(string) $this->a['futur']->id, (string) $this->a['ecrase']->id], array_keys($this->lireCsv($csv2)));

        // Date de référence postérieure : le mouvement n'est plus futur.
        $csv3 = $this->dossier.'/date.csv';
        $this->artisan('gestok:stock:diagnostic-coherence', ['--csv' => $csv3, '--date' => $this->jour(30)])->assertExitCode(0);
        $futur = $this->lireCsv($csv3)[(string) $this->a['futur']->id];
        $this->assertSame(['0', '9', ''], [$futur['mouvements_futurs'], $futur['stock_registre_etats'], $futur['anomalies']]);

        // Liste des mouvements sans date ou futurs.
        $m = $this->dossier.'/mouvements.csv';
        $this->artisan('gestok:stock:diagnostic-coherence', ['--mouvements-csv' => $m])->assertExitCode(0);
        $lignes = array_values(array_filter(explode("\n", substr(file_get_contents($m), 3))));
        $this->assertCount(3, $lignes); // en-tête + 2 mouvements
        $this->assertStringContainsString('MOUVEMENT_SANS_DATE', $lignes[1].$lignes[2]);
        $this->assertStringContainsString('MOUVEMENT_FUTUR', $lignes[1].$lignes[2]);
    }

    public function test_fichier_existant_protege_et_compte_avec_droits_d_ecriture(): void
    {
        $csv = $this->dossier.'/existant.csv';
        file_put_contents($csv, 'contenu');
        $this->artisan('gestok:stock:diagnostic-coherence', ['--csv' => $csv])
            ->expectsOutputToContain('existe déjà')->assertExitCode(1);
        $this->assertSame('contenu', file_get_contents($csv));
        $this->artisan('gestok:stock:diagnostic-coherence', ['--csv' => $csv, '--ecraser' => true])->assertExitCode(0);

        // Le compte de test (droits complets) est signalé ; --exiger-lecture-seule refuse.
        $this->artisan('gestok:stock:diagnostic-coherence')->expectsOutputToContain('droits d’écriture')->assertExitCode(0);
        $this->artisan('gestok:stock:diagnostic-coherence', ['--exiger-lecture-seule' => true])
            ->expectsOutputToContain('Exécution refusée')->assertExitCode(1);
    }

    public function test_base_sans_article(): void
    {
        $this->assertSame([0, 0], [DB::table('articles')->count(), DB::table('mouvement_stocks')->count()], 'Base sans article ni mouvement.');
        $this->artisan('gestok:stock:diagnostic-coherence')->expectsOutputToContain('Aucune anomalie détectée.')->assertExitCode(0);
    }
}
