<?php

namespace App\Console\Commands;

use App\Models\Article;
use App\Models\MouvementStock;
use App\Models\User;
use App\Stock\RegularisationStockInitial;
use Illuminate\Console\Command;

/**
 * Décision d'audit : stocks initiaux négatifs.
 *
 * Sans option : état EN LECTURE SEULE des articles dont le stock initial est
 * négatif (donnée antérieure à l'interdiction). Rien n'est modifié.
 *
 * Régularisation explicite, justifiée et tracée d'un article :
 *   --article=ID --stock=QUANTITE(>=0) --motif="…" --par=courriel --confirmer
 * Le compte désigné doit détenir la permission corriger-cout-stock-initial.
 */
class StocksInitiauxNegatifs extends Command
{
    protected $signature = 'gestok:stock:stocks-initiaux-negatifs
        {--csv= : Écrire aussi l\'état dans ce fichier CSV (séparateur ;)}
        {--article= : Identifiant de l\'article à régulariser}
        {--stock= : Nouveau stock initial justifié (positif ou nul)}
        {--motif= : Motif obligatoire de la régularisation}
        {--par= : Courriel du compte autorisé qui effectue la régularisation}
        {--confirmer : Confirmer l\'écriture (sans cette option, rien n\'est écrit)}';

    protected $description = 'État des stocks initiaux négatifs et régularisation tracée';

    public function handle(): int
    {
        return $this->option('article') !== null ? $this->regulariser() : $this->etat();
    }

    private function etat(): int
    {
        $lignes = [];
        foreach (RegularisationStockInitial::articlesNegatifs()->get() as $a) {
            $lignes[] = [
                'id' => $a->id,
                'code' => $a->code,
                'article' => $a->libelle,
                'stock_initial' => (int) $a->stock_initial,
                'stock_disponible' => (int) $a->stock_disponible,
                'mouvements' => MouvementStock::where('article_id', $a->id)->count(),
            ];
        }
        $entetes = ['ID', 'Code', 'Article', 'Stock initial', 'Stock disponible', 'Mouvements'];
        $this->table($entetes, $lignes);
        $this->info(count($lignes).' article(s) à stock initial négatif. Lecture seule : aucune donnée modifiée.');

        if ($fichier = $this->option('csv')) {
            $f = fopen($fichier, 'w');
            fwrite($f, "\xEF\xBB\xBF");
            fputcsv($f, $entetes, ';');
            foreach ($lignes as $l) {
                fputcsv($f, array_values($l), ';');
            }
            fclose($f);
            $this->info("État écrit dans $fichier.");
        }

        return self::SUCCESS;
    }

    private function regulariser(): int
    {
        $article = Article::find($this->option('article'));
        $par = User::where('email', (string) $this->option('par'))->first();
        $stock = $this->option('stock');

        if ($article === null || $par === null) {
            $this->error('Article ou compte introuvable (--article, --par).');

            return self::FAILURE;
        }
        if ($stock === null || ! preg_match('/^\d+$/', (string) $stock)) {
            $this->error('Indiquer --stock=QUANTITE (entier positif ou nul).');

            return self::FAILURE;
        }

        $this->line("Article : {$article->libelle} ; stock initial actuel {$article->stock_initial} ; nouveau : {$stock} ; par : {$par->email}");
        if (! $this->option('confirmer')) {
            $this->warn('Simulation : ajouter --confirmer pour enregistrer la régularisation.');

            return self::SUCCESS;
        }

        try {
            RegularisationStockInitial::regulariser($article, (int) $stock, (string) $this->option('motif'), $par, 'commande');
        } catch (\Illuminate\Auth\Access\AuthorizationException $e) {
            $this->error('Compte non autorisé : permission corriger-cout-stock-initial requise.');

            return self::FAILURE;
        } catch (\Illuminate\Validation\ValidationException $e) {
            $this->error(collect($e->errors())->flatten()->implode(' '));

            return self::FAILURE;
        }

        $this->info('Régularisation enregistrée et journalisée.');

        return self::SUCCESS;
    }
}
