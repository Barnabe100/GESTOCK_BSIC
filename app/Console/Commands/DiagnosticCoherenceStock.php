<?php

namespace App\Console\Commands;

use App\Models\MouvementStock;
use Carbon\Carbon;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;

/**
 * H2a : diagnostic de cohérence du stock, STRICTEMENT EN LECTURE SEULE.
 *
 * Pour chaque article :
 * - registre = stock initial + variation signée de tous les mouvements
 *   (ENTREE +, SORTIE et REBUT −, AJUSTEMENT + ou − selon le sens ; anciens
 *   ajustements sans sens : 0, comme dans les états et la valorisation) ;
 * - projection = articles.stock_disponible ; écart = projection − registre ;
 * - registre « des états » à la date de référence (mouvements datés jusqu'à
 *   cette date) ; mouvements sans date ; mouvements futurs ;
 * - stocks négatifs (projection, registre, stock initial, registre devenu
 *   négatif à un moment dans l'ordre de la valorisation : date puis identifiant).
 *
 * Aucune écriture, aucune correction, aucun réalignement. Hors d'une
 * transaction existante (tests), la lecture a lieu dans une transaction
 * MySQL/MariaDB déclarée READ ONLY, annulée à la fin. La règle de signe est
 * celle de MouvementStock::variation() (source unique).
 */
class DiagnosticCoherenceStock extends Command
{
    protected $signature = 'gestok:stock:diagnostic-coherence
        {--csv= : Écrire le détail par article dans ce fichier CSV (séparateur « ; », UTF-8)}
        {--mouvements-csv= : Écrire la liste des mouvements sans date ou futurs dans ce fichier CSV}
        {--date= : Date de référence AAAA-MM-JJ pour les mouvements futurs et le registre des états (défaut : aujourd’hui)}
        {--article=* : Limiter le diagnostic à ces identifiants d’article}
        {--anomalies-seulement : N’exporter et n’afficher que les articles présentant une anomalie}
        {--limite=30 : Nombre maximal d’articles affichés dans le tableau de la console}
        {--ecraser : Autoriser le remplacement d’un fichier CSV existant}
        {--exiger-lecture-seule : Refuser de s’exécuter si le compte SQL dispose de droits d’écriture}';

    protected $description = 'H2a : écarts registre / stock disponible, stocks négatifs, mouvements sans date ou futurs (lecture seule)';

    /** Codes d'anomalie (colonne « anomalies » du CSV). */
    public const ANOMALIES = [
        'ECART' => 'Écart entre le stock disponible et le registre',
        'PROJECTION_NEGATIVE' => 'Stock disponible négatif',
        'REGISTRE_NEGATIF' => 'Registre négatif',
        'STOCK_INITIAL_NEGATIF' => 'Stock initial négatif',
        'REGISTRE_NEGATIF_DANS_LE_TEMPS' => 'Registre devenu négatif à un moment (ordre date, identifiant)',
        'MOUVEMENT_SANS_DATE' => 'Mouvement sans date (ignoré par les états)',
        'MOUVEMENT_FUTUR' => 'Mouvement daté après la date de référence',
        'AJUSTEMENT_SANS_SENS' => 'Ancien ajustement sans sens (ignoré)',
    ];

    public const COLONNES = [
        'article_id', 'code', 'libelle', 'categorie', 'archive', 'stock_initial', 'stock_disponible', 'stock_registre', 'ecart',
        'stock_registre_etats', 'nb_mouvements', 'mouvements_sans_date', 'variation_sans_date', 'mouvements_futurs', 'variation_futurs',
        'ajustements_plus', 'quantite_ajustements_plus', 'ajustements_moins', 'quantite_ajustements_moins', 'ajustements_sans_sens',
        'registre_minimum', 'date_premier_registre_negatif', 'dernier_mouvement', 'anomalies',
    ];

    public function handle(): int
    {
        $date = $this->option('date') ? Carbon::parse($this->option('date'))->toDateString() : now()->toDateString();
        foreach (['csv', 'mouvements-csv'] as $option) {
            $fichier = $this->option($option);
            if ($fichier && file_exists($fichier) && ! $this->option('ecraser')) {
                $this->error("Le fichier {$fichier} existe déjà : utilisez --ecraser pour le remplacer.");

                return self::FAILURE;
            }
        }

        [$compte, $ecriture] = $this->compteSql();
        $this->info('GESTOK — Diagnostic de cohérence du stock (lecture seule, aucune écriture)');
        $this->line(sprintf('Base : %s ; compte : %s ; date de référence : %s', DB::connection()->getDatabaseName(), $compte ?? 'indéterminé', Carbon::parse($date)->format('d-m-Y')));
        if ($ecriture === true) {
            $this->warn('Le compte SQL dispose de droits d’écriture : utilisez de préférence un compte en lecture seule sur une copie (décision P-D1).');
            if ($this->option('exiger-lecture-seule')) {
                $this->error('Exécution refusée (--exiger-lecture-seule).');

                return self::FAILURE;
            }
        }

        $transaction = $this->ouvrirLectureSeule();
        try {
            [$lignes, $mouvementsSignales] = $this->analyser($date);
        } finally {
            if ($transaction) {
                DB::rollBack();
            }
        }

        $exportees = $this->option('anomalies-seulement') ? array_values(array_filter($lignes, fn ($l) => $l['anomalies'] !== '')) : $lignes;
        $this->afficher($lignes, $exportees, $mouvementsSignales);

        if ($fichier = $this->option('csv')) {
            self::ecrireCsv($fichier, self::COLONNES, $exportees);
            $this->info(count($exportees)." article(s) exporté(s) dans {$fichier}.");
        }
        if ($fichier = $this->option('mouvements-csv')) {
            self::ecrireCsv($fichier, ['mouvement_id', 'article_id', 'type', 'sens', 'quantite', 'date_mouvement', 'created_at', 'source_type', 'reference_source', 'anomalie'], $mouvementsSignales);
            $this->info(count($mouvementsSignales)." mouvement(s) exporté(s) dans {$fichier}.");
        }

        return self::SUCCESS;
    }

    /**
     * Calcul par article, en une lecture ordonnée des mouvements (date, puis
     * identifiant ; sans date en dernier). Aucune fonction de fenêtre : portable
     * MySQL 5.7, MySQL 8, MariaDB.
     *
     * @return array{0: list<array>, 1: list<array>}
     */
    private function analyser(string $date): array
    {
        $ids = array_map('intval', (array) $this->option('article'));

        $articles = DB::table('articles')->leftJoin('categories', 'categories.id', '=', 'articles.categorie_id')
            ->when($ids, fn ($q) => $q->whereIn('articles.id', $ids))
            ->orderBy('articles.id')
            ->get(['articles.id', 'articles.code', 'articles.libelle', 'articles.archiver', 'articles.stock_initial', 'articles.stock_disponible', 'categories.libelle as categorie']);

        $etat = [];
        foreach ($articles as $a) {
            $initial = (int) $a->stock_initial;
            $etat[$a->id] = [
                'article' => $a, 'variation' => 0, 'variation_etats' => 0, 'nb' => 0,
                'sans_date' => 0, 'variation_sans_date' => 0, 'futurs' => 0, 'variation_futurs' => 0,
                'plus' => 0, 'qte_plus' => 0, 'moins' => 0, 'qte_moins' => 0, 'sans_sens' => 0,
                // Un stock initial négatif est un registre négatif dès l'ouverture.
                'cumul' => $initial, 'minimum' => $initial, 'premier_negatif' => $initial < 0 ? 'ouverture' : null, 'dernier' => null,
            ];
        }

        $signales = [];
        $mouvements = DB::table('mouvement_stocks')
            ->when($ids, fn ($q) => $q->whereIn('article_id', $ids))
            ->orderBy('article_id')->orderByRaw('date_mouvement IS NULL')->orderBy('date_mouvement')->orderBy('id')
            ->select(['id', 'article_id', 'type', 'sens', 'quantite', 'date_mouvement', 'created_at', 'source_type', 'reference_source'])
            ->cursor();

        foreach ($mouvements as $m) {
            if (! isset($etat[$m->article_id])) {
                continue; // article absent (mouvement orphelin) : hors périmètre
            }
            $e = &$etat[$m->article_id];
            $v = MouvementStock::variation((string) $m->type, $m->sens, (int) $m->quantite);
            $e['nb']++;
            $e['variation'] += $v;

            if ($m->type === 'AJUSTEMENT') {
                match ($m->sens) {
                    '+' => [$e['plus']++, $e['qte_plus'] += (int) $m->quantite],
                    '-' => [$e['moins']++, $e['qte_moins'] += (int) $m->quantite],
                    default => $e['sans_sens']++,
                };
            }

            if ($m->date_mouvement === null) {
                $e['sans_date']++;
                $e['variation_sans_date'] += $v;
                $signales[] = self::mouvementSignale($m, 'MOUVEMENT_SANS_DATE');
            } else {
                $jour = Carbon::parse($m->date_mouvement)->toDateString();
                $e['dernier'] = $jour;
                // Registre dans le temps (ordre de la valorisation).
                $e['cumul'] += $v;
                if ($e['cumul'] < $e['minimum']) {
                    $e['minimum'] = $e['cumul'];
                }
                if ($e['cumul'] < 0 && $e['premier_negatif'] === null) {
                    $e['premier_negatif'] = $jour;
                }
                if ($jour > $date) {
                    $e['futurs']++;
                    $e['variation_futurs'] += $v;
                    $signales[] = self::mouvementSignale($m, 'MOUVEMENT_FUTUR');
                } else {
                    $e['variation_etats'] += $v;
                }
            }
            unset($e);
        }

        $lignes = [];
        foreach ($etat as $e) {
            $a = $e['article'];
            $initial = (int) $a->stock_initial;
            $projection = (int) $a->stock_disponible;
            $registre = $initial + $e['variation'];
            $anomalies = array_keys(array_filter([
                'ECART' => $projection !== $registre,
                'PROJECTION_NEGATIVE' => $projection < 0,
                'REGISTRE_NEGATIF' => $registre < 0,
                'STOCK_INITIAL_NEGATIF' => $initial < 0,
                'REGISTRE_NEGATIF_DANS_LE_TEMPS' => $e['premier_negatif'] !== null,
                'MOUVEMENT_SANS_DATE' => $e['sans_date'] > 0,
                'MOUVEMENT_FUTUR' => $e['futurs'] > 0,
                'AJUSTEMENT_SANS_SENS' => $e['sans_sens'] > 0,
            ]));

            $lignes[] = [
                'article_id' => (int) $a->id,
                'code' => $a->code,
                'libelle' => $a->libelle,
                'categorie' => $a->categorie,
                'archive' => (int) $a->archiver ? 'oui' : 'non',
                'stock_initial' => $initial,
                'stock_disponible' => $projection,
                'stock_registre' => $registre,
                'ecart' => $projection - $registre,
                'stock_registre_etats' => $initial + $e['variation_etats'],
                'nb_mouvements' => $e['nb'],
                'mouvements_sans_date' => $e['sans_date'],
                'variation_sans_date' => $e['variation_sans_date'],
                'mouvements_futurs' => $e['futurs'],
                'variation_futurs' => $e['variation_futurs'],
                'ajustements_plus' => $e['plus'],
                'quantite_ajustements_plus' => $e['qte_plus'],
                'ajustements_moins' => $e['moins'],
                'quantite_ajustements_moins' => $e['qte_moins'],
                'ajustements_sans_sens' => $e['sans_sens'],
                'registre_minimum' => $e['minimum'],
                'date_premier_registre_negatif' => $e['premier_negatif'],
                'dernier_mouvement' => $e['dernier'],
                'anomalies' => implode('|', $anomalies),
            ];
        }

        usort($lignes, fn ($x, $y) => [abs($y['ecart']), $x['article_id']] <=> [abs($x['ecart']), $y['article_id']]);

        return [$lignes, $signales];
    }

    private static function mouvementSignale(object $m, string $anomalie): array
    {
        return [
            'mouvement_id' => (int) $m->id, 'article_id' => (int) $m->article_id, 'type' => $m->type, 'sens' => $m->sens,
            'quantite' => (int) $m->quantite, 'date_mouvement' => $m->date_mouvement, 'created_at' => $m->created_at,
            'source_type' => $m->source_type, 'reference_source' => $m->reference_source, 'anomalie' => $anomalie,
        ];
    }

    /** Synthèse puis détail des anomalies dans la console. */
    private function afficher(array $lignes, array $exportees, array $mouvementsSignales): void
    {
        $compter = fn (string $code) => count(array_filter($lignes, fn ($l) => in_array($code, explode('|', $l['anomalies']), true)));
        $somme = fn (string $cle) => array_sum(array_column($lignes, $cle));

        $this->newLine();
        $this->line('<options=bold>Synthèse</>');
        $this->table(['Indicateur', 'Valeur'], [
            ['Articles examinés', count($lignes)],
            ['Articles sans mouvement', count(array_filter($lignes, fn ($l) => $l['nb_mouvements'] === 0))],
            ['Articles en écart (disponible ≠ registre)', $compter('ECART')],
            ['  dont disponible > registre', count(array_filter($lignes, fn ($l) => $l['ecart'] > 0))],
            ['  dont disponible < registre', count(array_filter($lignes, fn ($l) => $l['ecart'] < 0))],
            ['Somme des écarts en valeur absolue', array_sum(array_map(fn ($l) => abs($l['ecart']), $lignes))],
            ['Stocks disponibles négatifs', $compter('PROJECTION_NEGATIVE')],
            ['Registres négatifs', $compter('REGISTRE_NEGATIF')],
            ['Stocks initiaux négatifs', $compter('STOCK_INITIAL_NEGATIF')],
            ['Registres devenus négatifs à un moment', $compter('REGISTRE_NEGATIF_DANS_LE_TEMPS')],
            ['Mouvements sans date (articles)', $somme('mouvements_sans_date').' ('.$compter('MOUVEMENT_SANS_DATE').')'],
            ['Mouvements futurs (articles)', $somme('mouvements_futurs').' ('.$compter('MOUVEMENT_FUTUR').')'],
            ['Ajustements + (quantité)', $somme('ajustements_plus').' ('.$somme('quantite_ajustements_plus').')'],
            ['Ajustements − (quantité)', $somme('ajustements_moins').' ('.$somme('quantite_ajustements_moins').')'],
            ['Anciens ajustements sans sens', $somme('ajustements_sans_sens')],
            ['Articles présentant au moins une anomalie', count(array_filter($lignes, fn ($l) => $l['anomalies'] !== ''))],
        ]);

        $anomalies = array_values(array_filter($exportees, fn ($l) => $l['anomalies'] !== ''));
        if ($anomalies) {
            $limite = max(1, (int) $this->option('limite'));
            $this->line('<options=bold>Articles en anomalie</> (tri par écart décroissant ; '.min($limite, count($anomalies)).' sur '.count($anomalies).')');
            $this->table(['Article', 'Libellé', 'Initial', 'Disponible', 'Registre', 'Écart', 'Anomalies'],
                array_map(fn ($l) => [$l['article_id'], mb_strimwidth((string) $l['libelle'], 0, 40, '…'), $l['stock_initial'], $l['stock_disponible'], $l['stock_registre'], $l['ecart'], str_replace('|', ', ', $l['anomalies'])],
                    array_slice($anomalies, 0, $limite)));
        } else {
            $this->info('Aucune anomalie détectée.');
        }
        if ($mouvementsSignales) {
            $this->line(count($mouvementsSignales).' mouvement(s) sans date ou futur(s) : détail avec --mouvements-csv.');
        }
        $this->line('Rien n’a été modifié : aucune correction ni aucun réalignement n’est effectué par cette commande.');
    }

    /** CSV UTF-8 avec BOM (ouverture directe dans Excel), séparateur « ; ». */
    public static function ecrireCsv(string $fichier, array $colonnes, array $lignes): void
    {
        $f = fopen($fichier, 'w');
        fwrite($f, "\xEF\xBB\xBF");
        fputcsv($f, $colonnes, ';');
        foreach ($lignes as $l) {
            fputcsv($f, array_map(fn ($c) => $l[$c] ?? '', $colonnes), ';');
        }
        fclose($f);
    }

    /**
     * Transaction en lecture seule (MySQL, MariaDB) quand aucune transaction
     * n'est ouverte : toute écriture accidentelle y serait refusée par le serveur.
     */
    private function ouvrirLectureSeule(): bool
    {
        if (DB::transactionLevel() > 0 || ! in_array(DB::getDriverName(), ['mysql', 'mariadb'], true)) {
            return false;
        }
        DB::statement('SET TRANSACTION READ ONLY');
        DB::beginTransaction();

        return true;
    }

    /**
     * Compte SQL courant et présence de droits d'écriture (information, P-D1).
     *
     * @return array{0: ?string, 1: ?bool}
     */
    private function compteSql(): array
    {
        if (! in_array(DB::getDriverName(), ['mysql', 'mariadb'], true)) {
            return [null, null];
        }
        try {
            $compte = (string) DB::selectOne('SELECT CURRENT_USER() AS compte')->compte;
            $droits = collect(DB::select('SHOW GRANTS FOR CURRENT_USER()'))->map(fn ($r) => (string) array_values((array) $r)[0]);
            $ecriture = $droits->contains(fn ($g) => preg_match('/\b(ALL PRIVILEGES|INSERT|UPDATE|DELETE|DROP|ALTER|CREATE|TRIGGER)\b/i', $g) === 1
                && preg_match('/\bGRANT USAGE\b/i', $g) !== 1);

            return [$compte, $ecriture];
        } catch (\Throwable $e) {
            return [null, null];
        }
    }
}
