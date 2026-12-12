<?php

namespace App\Console\Commands;

use App\Models\Article;
use App\Models\MouvementStock;
use App\Models\User;
use App\Stock\CoutStockInitial;
use Illuminate\Console\Command;

/**
 * R-03 : état des coûts de stock initial et régularisation.
 *
 * Sans option : état EN LECTURE SEULE des articles dont le coût du stock
 * initial est à régulariser (mouvements antérieurs au gel du coût : coût
 * historique non déterminable). Le prix actuel de la fiche est montré comme
 * valeur candidate À VÉRIFIER ; il n'est jamais appliqué automatiquement.
 *
 * Régularisation d'un article (correction exceptionnelle tracée) :
 *   --article=ID --cout=MONTANT (ou --inconnu) --motif="…" --par=courriel --confirmer
 * Le compte désigné doit détenir la permission corriger-cout-stock-initial.
 */
class CoutsStockInitial extends Command
{
    protected $signature = 'gestok:stock:couts-initiaux
        {--tous : Lister tous les articles avec un stock initial (et pas seulement ceux à régulariser)}
        {--csv= : Écrire aussi l\'état dans ce fichier CSV (séparateur ;)}
        {--article= : Identifiant de l\'article à régulariser}
        {--cout= : Coût unitaire justifié du stock initial}
        {--inconnu : Confirmer que le coût est inconnu (reste non déterminable, mais traité)}
        {--motif= : Motif obligatoire de la régularisation}
        {--par= : Courriel du compte autorisé qui effectue la régularisation}
        {--confirmer : Confirmer l\'écriture (sans cette option, rien n\'est écrit)}';

    protected $description = 'R-03 : état des coûts de stock initial à régulariser et régularisation tracée';

    public function handle(): int
    {
        return $this->option('article') !== null ? $this->regulariser() : $this->etat();
    }

    private function etat(): int
    {
        $avecMouvements = MouvementStock::query()->select('article_id')->distinct()->pluck('article_id')->flip();
        $premiers = MouvementStock::query()->selectRaw('article_id, MIN(date_mouvement) as premier, COUNT(*) as nombre')
            ->groupBy('article_id')->get()->keyBy('article_id');

        $lignes = [];
        foreach (Article::where('stock_initial', '>', 0)->orderBy('id')->get() as $a) {
            $statut = CoutStockInitial::statut($a, isset($avecMouvements[$a->id]));
            if (! $this->option('tous') && $statut !== CoutStockInitial::A_REGULARISER) {
                continue;
            }
            $lignes[] = [
                'id' => $a->id,
                'code' => $a->code,
                'article' => $a->libelle,
                'stock_initial' => (int) $a->stock_initial,
                'statut' => CoutStockInitial::libelle($statut),
                'cout_fige' => $a->cout_stock_initial === null ? '' : (string) $a->cout_stock_initial,
                'prix_actuel_a_verifier' => $a->prix_unitaire === null ? '' : (string) $a->prix_unitaire,
                'premier_mouvement' => (string) ($premiers[$a->id]->premier ?? ''),
                'mouvements' => (int) ($premiers[$a->id]->nombre ?? 0),
            ];
        }

        $entetes = ['ID', 'Code', 'Article', 'Stock initial', 'Statut', 'Coût figé', 'Prix actuel (à vérifier)', 'Premier mouvement', 'Mouvements'];
        $this->table($entetes, $lignes);
        $this->info(count($lignes).' article(s) listé(s). Lecture seule : aucune donnée modifiée.');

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
        $inconnu = (bool) $this->option('inconnu');
        $cout = $this->option('cout');

        if ($article === null || $par === null) {
            $this->error('Article ou compte introuvable (--article, --par).');

            return self::FAILURE;
        }
        if ($inconnu === ($cout !== null)) {
            $this->error('Indiquer soit --cout=MONTANT, soit --inconnu.');

            return self::FAILURE;
        }
        if ($cout !== null && ! is_numeric($cout)) {
            $this->error('Coût invalide.');

            return self::FAILURE;
        }

        $this->line("Article : {$article->libelle} (stock initial {$article->stock_initial}) ; statut : ".CoutStockInitial::libelle(CoutStockInitial::statut($article)));
        $this->line('Nouveau coût : '.($inconnu ? 'inconnu (non déterminable)' : $cout).' ; par : '.$par->email);
        if (! $this->option('confirmer')) {
            $this->warn('Simulation : ajouter --confirmer pour enregistrer la régularisation.');

            return self::SUCCESS;
        }

        try {
            CoutStockInitial::corriger($article, $inconnu ? null : (float) $cout, (string) $this->option('motif'), $par, 'commande');
        } catch (\Illuminate\Auth\Access\AuthorizationException $e) {
            $this->error('Compte non autorisé : permission '.CoutStockInitial::PERMISSION.' requise.');

            return self::FAILURE;
        } catch (\Illuminate\Validation\ValidationException $e) {
            $this->error(collect($e->errors())->flatten()->implode(' '));

            return self::FAILURE;
        }

        $this->info('Régularisation enregistrée et journalisée.');

        return self::SUCCESS;
    }
}
