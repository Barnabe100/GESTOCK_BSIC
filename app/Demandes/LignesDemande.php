<?php

namespace App\Demandes;

use App\Formulaires\LignesSaisies;
use App\Http\Controllers\ArticleDemandeController;
use App\Models\Article;
use App\Models\ArticleDemande;
use App\Models\Demande;
use Illuminate\Support\Collection;
use Illuminate\Validation\Validator;

/**
 * Refonte des formulaires : lignes d'une demande saisies sur la page de
 * création ou de modification (plusieurs lignes en une fois).
 *
 * Mêmes règles que l'ajout et la modification ligne par ligne
 * (ArticleDemandeController, inchangé) :
 * - article choisi explicitement et appartenant au catalogue (paramétré, non
 *   archivé, D2) ; un article déjà présent dans la demande reste accepté tel
 *   quel ;
 * - quantité entière, au moins égale à 1 ;
 * - aucun doublon dans la demande ;
 * - aucun mouvement de stock ; le stock insuffisant n'est qu'un avertissement
 *   (D1, D3 : sa valeur n'est jamais communiquée au demandeur) ;
 * - quantités accordées laissées au gestionnaire (jamais écrites ni remises à
 *   zéro ici) ;
 * - après la soumission et avant la validation du supérieur, chaque ajout,
 *   modification ou retrait est journalisé (E2, M-01) ; en préparation, rien
 *   n'est journalisé (brouillon).
 */
final class LignesDemande
{
    public const MESSAGE_DOUBLON = 'Cet article est déjà présent dans cette demande.';

    public const MESSAGE_INTROUVABLE = 'L’article sélectionné est introuvable.';

    public const MESSAGE_LIGNES_INVALIDES = 'Les lignes de la demande sont invalides.';

    public function __construct(private readonly JournalDemandes $journal)
    {
    }

    /** Règles de forme des lignes (fusionnées avec celles de l'en-tête). */
    public static function regles(): array
    {
        return [
            'lignes' => ['array', 'max:'.LignesSaisies::LIGNES_MAX],
            'lignes.*' => ['array'],
            'lignes.*.article_id' => ['required', 'integer'],
            'lignes.*.quantite' => ['required', 'integer', 'min:1', 'max:'.LignesSaisies::QUANTITE_MAX],
        ];
    }

    public static function messages(): array
    {
        return [
            'lignes.array' => self::MESSAGE_LIGNES_INVALIDES,
            'lignes.max' => 'Une demande ne peut pas comporter plus de '.LignesSaisies::LIGNES_MAX.' lignes.',
            'lignes.*.array' => self::MESSAGE_LIGNES_INVALIDES,
            'lignes.*.article_id.required' => ArticleDemandeController::MESSAGES_LIGNE['article_id.required'],
            'lignes.*.article_id.integer' => ArticleDemandeController::MESSAGES_LIGNE['article_id.integer'],
            'lignes.*.quantite.required' => 'La quantité est obligatoire.',
            'lignes.*.quantite.integer' => 'La quantité doit être un nombre entier.',
            'lignes.*.quantite.min' => 'La quantité doit être au moins égale à 1.',
            'lignes.*.quantite.max' => 'La quantité saisie est trop élevée.',
        ];
    }

    /**
     * Contrôles métier des lignes, ajoutés au validateur (exécutés après les
     * règles de forme) : article existant, catalogue, doublons.
     *
     * @param  array<string|int, mixed>  $lignes
     * @param  list<int>  $articlesDejaPresents  articles déjà dans la demande (modification)
     */
    public function controler(Validator $validateur, array $lignes, array $articlesDejaPresents = []): void
    {
        $validateur->after(function (Validator $v) use ($lignes, $articlesDejaPresents) {
            $articles = $this->articlesDes($lignes);
            $vus = [];

            foreach ($lignes as $cle => $ligne) {
                if (! is_array($ligne) || $v->errors()->has("lignes.$cle.article_id")) {
                    continue;
                }

                $id = (int) $ligne['article_id'];
                $article = $articles->get($id);

                if ($article === null) {
                    $v->errors()->add("lignes.$cle.article_id", self::MESSAGE_INTROUVABLE);

                    continue;
                }

                if (! in_array($id, $articlesDejaPresents, true) && ! $article->estEligibleCatalogue()) {
                    $v->errors()->add("lignes.$cle.article_id", ArticleDemandeController::MESSAGE_HORS_CATALOGUE);

                    continue;
                }

                if (isset($vus[$id])) {
                    $v->errors()->add("lignes.$cle.article_id", self::MESSAGE_DOUBLON);

                    continue;
                }

                $vus[$id] = true;
            }
        });
    }

    /**
     * Création : enregistre les lignes d'une demande nouvellement créée (dans
     * la transaction de la création). Retourne les libellés des articles dont
     * le stock est insuffisant (avertissement).
     *
     * @param  array<string|int, array{article_id: mixed, quantite: mixed}>  $lignes  lignes validées
     * @return list<string>
     */
    public function creer(Demande $demande, array $lignes): array
    {
        $articles = $this->articlesDes($lignes);
        $alertes = [];

        foreach ($lignes as $ligne) {
            $article = $articles->get((int) $ligne['article_id']);
            $quantite = (int) $ligne['quantite'];

            ArticleDemande::create([
                'demande_id' => $demande->id,
                'article_id' => $article->id,
                'quantite' => $quantite,
                'archiver' => 0,
            ]);

            $this->tracerSiSoumise($demande, 'ajout', $article, null, $quantite);

            if ($quantite > (int) $article->stock_disponible) {
                $alertes[] = $article->libelle;
            }
        }

        return $alertes;
    }

    /**
     * Modification : aligne les lignes de la demande (verrouillée par
     * l'appelant) sur les lignes saisies. Une ligne existante dont l'article
     * est conservé est mise à jour sur place (seule sa quantité change ; ses
     * autres données, dont une quantité accordée, sont conservées) ; un
     * article nouveau crée une ligne ; une ligne retirée est supprimée.
     * Chaque changement suit la règle de journalisation des lignes.
     *
     * @param  array<string|int, array{article_id: mixed, quantite: mixed}>  $lignes  lignes validées
     * @return list<string> libellés des articles au stock insuffisant
     */
    public function synchroniser(Demande $demande, array $lignes): array
    {
        $existantes = ArticleDemande::with('article')
            ->where('demande_id', $demande->id)
            ->orderBy('id')
            ->lockForUpdate()
            ->get();

        $parArticle = [];
        foreach ($existantes as $existante) {
            $parArticle[(int) $existante->article_id] ??= $existante;
        }

        $articles = $this->articlesDes($lignes);
        $conservees = [];
        $alertes = [];

        foreach ($lignes as $ligne) {
            $article = $articles->get((int) $ligne['article_id']);
            $quantite = (int) $ligne['quantite'];
            $existante = $parArticle[(int) $article->id] ?? null;

            if ($existante !== null) {
                $conservees[$existante->id] = true;

                if ((int) $existante->quantite !== $quantite) {
                    $avant = $this->etat($existante);
                    $existante->update(['quantite' => $quantite]);
                    $this->tracerSiSoumise($demande, 'modification', $article, $avant, $quantite);

                    if ($quantite > (int) $article->stock_disponible) {
                        $alertes[] = $article->libelle;
                    }
                }

                continue;
            }

            ArticleDemande::create([
                'demande_id' => $demande->id,
                'article_id' => $article->id,
                'quantite' => $quantite,
                'archiver' => 0,
            ]);
            $this->tracerSiSoumise($demande, 'ajout', $article, null, $quantite);

            if ($quantite > (int) $article->stock_disponible) {
                $alertes[] = $article->libelle;
            }
        }

        foreach ($existantes as $existante) {
            if (isset($conservees[$existante->id])) {
                continue;
            }

            $avant = $this->etat($existante);
            $existante->delete();
            $this->tracerSiSoumise($demande, 'retrait', null, $avant, null);
        }

        return $alertes;
    }

    /** Message d'avertissement de stock (jamais bloquant, sans valeur de stock). */
    public static function avertissement(array $libelles): ?string
    {
        if ($libelles === []) {
            return null;
        }

        return ArticleDemandeController::AVERTISSEMENT_STOCK
            .' Article'.(count($libelles) > 1 ? 's' : '').' concerné'.(count($libelles) > 1 ? 's' : '').' : '
            .implode(', ', array_unique($libelles)).'.';
    }

    /**
     * E2 (M-01, A-31) : même règle que l'ajout ligne par ligne. Après la
     * soumission et tant que le supérieur n'a pas validé, chaque ajout,
     * modification ou retrait est journalisé (ancienne et nouvelle valeur).
     */
    public function tracerSiSoumise(Demande $demande, string $operation, ?Article $article, ?array $avant, ?int $quantite): void
    {
        if ($demande->statut === 'En préparation') {
            return;
        }

        $this->journal->consigner($demande, JournalDemandes::MODIFICATION_LIGNES, $demande->statut, null, [
            'operation' => $operation,
            'avant' => $avant,
            'apres' => $article === null ? null : ['article' => $article->libelle, 'article_id' => (int) $article->id, 'quantite' => $quantite],
        ]);
    }

    private function etat(ArticleDemande $ligne): array
    {
        return ['article' => optional($ligne->article)->libelle, 'article_id' => (int) $ligne->article_id, 'quantite' => (int) $ligne->quantite];
    }

    /** @return Collection<int, Article> */
    private function articlesDes(array $lignes): Collection
    {
        $ids = [];
        foreach ($lignes as $ligne) {
            if (is_array($ligne) && isset($ligne['article_id']) && filter_var($ligne['article_id'], FILTER_VALIDATE_INT) !== false) {
                $ids[] = (int) $ligne['article_id'];
            }
        }

        return $ids === [] ? collect() : Article::whereIn('id', array_unique($ids))->get()->keyBy('id');
    }
}
