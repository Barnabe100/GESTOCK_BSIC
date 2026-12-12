<?php

namespace App\Console\Commands;

use App\Articles\CodificationArticle;
use App\Models\Article;
use App\Models\TypeArticle;
use Illuminate\Console\Command;

/**
 * Complément E5 : état EN LECTURE SEULE des codes de types d'articles non
 * conformes à la règle (majuscules, chiffres, tirets intérieurs ; ni espace
 * ni underscore ; 50 caractères au plus). Rien n'est modifié : chaque code se
 * régularise explicitement depuis la fiche du type (journalisé).
 */
class CodesTypesArticlesNonConformes extends Command
{
    protected $signature = 'gestok:types-articles:codes-non-conformes
        {--csv= : Écrire aussi l\'état dans ce fichier CSV (séparateur ;)}';

    protected $description = 'État des codes de types d\'articles non conformes (lecture seule)';

    public function handle(): int
    {
        $lignes = [];
        $total = TypeArticle::count();

        foreach (TypeArticle::orderBy('id')->get() as $t) {
            if (CodificationArticle::codeTypeConforme($t->code)) {
                continue;
            }
            $lignes[] = [
                'id' => $t->id,
                'code' => (string) $t->code,
                'libelle' => $t->libelle,
                'archive' => $t->archiver ? 'oui' : 'non',
                'raison' => CodificationArticle::raisonNonConformiteType($t->code),
                'articles' => Article::where('type_article_id', $t->id)->count(),
                'articles_avec_prefixe' => CodificationArticle::articlesCodifies($t),
            ];
        }

        // Doublons à la casse près (l'unicité en base dépend de la collation).
        $doublons = TypeArticle::pluck('code')
            ->filter()
            ->groupBy(fn ($c) => mb_strtoupper(trim($c)))
            ->filter(fn ($g) => $g->count() > 1)
            ->keys();

        $entetes = ['ID', 'Code', 'Libellé', 'Archivé', 'Raison', 'Articles', 'Articles avec ce préfixe'];
        $this->table($entetes, $lignes);
        $this->info(sprintf('%d type(s) d\'article sur %d avec un code non conforme. Lecture seule : aucune donnée modifiée.', count($lignes), $total));
        if ($doublons->isNotEmpty()) {
            $this->warn('Codes identiques à la casse ou aux espaces près : '.$doublons->implode(', '));
        }

        if ($fichier = $this->option('csv')) {
            $f = fopen($fichier, 'w');
            fwrite($f, "\xEF\xBB\xBF");
            fputcsv($f, $entetes, ';');
            foreach ($lignes as $l) {
                fputcsv($f, array_values($l), ';');
            }
            fclose($f);
            $this->info("État écrit dans {$fichier}.");
        }

        return self::SUCCESS;
    }
}
