<?php

namespace App\Commandes;

use App\Formulaires\LignesSaisies;
use App\Http\Controllers\ArticleDemandeController;
use App\Models\Article;
use App\Models\ArticleCommande;
use App\Models\Commande;
use Illuminate\Support\Collection;
use Illuminate\Validation\Validator;

/**
 * Refonte des formulaires : lignes d'une commande saisies sur la page de
 * création ou de modification (plusieurs lignes en une fois).
 *
 * Mêmes règles que l'ajout et la modification ligne par ligne
 * (ArticleCommandeController, inchangé) :
 * - article existant, choisi explicitement ; aucun doublon dans la commande ;
 * - quantité entière au moins égale à 1 ; prix unitaire numérique, positif ou
 *   nul (pré-rempli depuis l'article à l'écran, toujours modifiable) ;
 * - montant d'une ligne = quantité × prix unitaire ;
 * - le total des lignes ne dépasse jamais le montant global de la commande,
 *   ENVELOPPE PLAFOND SAISIE PAR L'UTILISATEUR : ce montant n'est jamais
 *   calculé à partir des lignes ;
 * - lignes modifiables seulement « En préparation » et avant validation ;
 * - aucun mouvement de stock (la réception reste au gestionnaire, par le
 *   registre des stocks).
 */
final class LignesCommande
{
    public const MESSAGE_DOUBLON = 'Cet article est déjà présent dans cette commande.';

    public const MESSAGE_INTROUVABLE = 'L’article sélectionné est introuvable.';

    public const MESSAGE_LIGNES_INVALIDES = 'Les lignes de la commande sont invalides.';

    /** Arbitrage métier : un article archivé n'entre jamais dans une nouvelle ligne. */
    public const MESSAGE_ARTICLE_ARCHIVE = 'Cet article est archivé : il ne peut pas être ajouté à une commande.';

    public const MESSAGE_LIGNE_RECUE = 'La ligne « %s » a déjà fait l’objet d’une réception : elle ne peut être ni retirée ni ramenée sous la quantité reçue.';

    /** Règles de forme des lignes (fusionnées avec celles de l'en-tête). */
    public static function regles(): array
    {
        return [
            'lignes' => ['array', 'max:'.LignesSaisies::LIGNES_MAX],
            'lignes.*' => ['array'],
            'lignes.*.article_id' => ['required', 'integer'],
            'lignes.*.quantite' => ['required', 'integer', 'min:1', 'max:'.LignesSaisies::QUANTITE_MAX],
            'lignes.*.prix_unitaire' => ['required', 'numeric', 'min:0', 'max:'.LignesSaisies::MONTANT_MAX],
        ];
    }

    public static function messages(): array
    {
        return [
            'lignes.array' => self::MESSAGE_LIGNES_INVALIDES,
            'lignes.max' => 'Une commande ne peut pas comporter plus de '.LignesSaisies::LIGNES_MAX.' lignes.',
            'lignes.*.array' => self::MESSAGE_LIGNES_INVALIDES,
            'lignes.*.article_id.required' => ArticleDemandeController::MESSAGES_LIGNE['article_id.required'],
            'lignes.*.article_id.integer' => ArticleDemandeController::MESSAGES_LIGNE['article_id.integer'],
            'lignes.*.quantite.required' => 'La quantité est obligatoire.',
            'lignes.*.quantite.integer' => 'La quantité doit être un nombre entier.',
            'lignes.*.quantite.min' => 'La quantité doit être au moins égale à 1.',
            'lignes.*.quantite.max' => 'La quantité saisie est trop élevée.',
            'lignes.*.prix_unitaire.required' => 'Le prix unitaire est obligatoire.',
            'lignes.*.prix_unitaire.numeric' => 'Le prix unitaire doit être un nombre.',
            'lignes.*.prix_unitaire.min' => 'Le prix unitaire ne peut pas être négatif.',
            'lignes.*.prix_unitaire.max' => 'Le prix unitaire saisi est trop élevé.',
        ];
    }

    /**
     * Contrôles métier ajoutés au validateur (après les règles de forme) :
     * article existant, doublons, puis respect de l'enveloppe plafond.
     *
     * Arbitrage métier : un article archivé est refusé dans une NOUVELLE ligne ;
     * une ligne existante dont l'article a été archivé depuis reste acceptée
     * telle quelle (modification de sa quantité ou de son prix). Un article
     * sans prix enregistré est accepté : le prix unitaire saisi dans la ligne
     * est alors obligatoire (règle de forme des lignes).
     *
     * @param  array<string|int, mixed>  $lignes
     * @param  list<int>  $articlesDejaPresents  articles déjà dans la commande (modification)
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

                if (! $articles->has($id)) {
                    $v->errors()->add("lignes.$cle.article_id", self::MESSAGE_INTROUVABLE);

                    continue;
                }

                if ($articles->get($id)->archiver && ! in_array($id, $articlesDejaPresents, true)) {
                    $v->errors()->add("lignes.$cle.article_id", self::MESSAGE_ARTICLE_ARCHIVE);

                    continue;
                }

                if (isset($vus[$id])) {
                    $v->errors()->add("lignes.$cle.article_id", self::MESSAGE_DOUBLON);

                    continue;
                }

                $vus[$id] = true;
            }

            // Enveloppe plafond : contrôlée seulement quand le montant global et
            // toutes les lignes sont valides (sinon les erreurs ci-dessus suffisent).
            if ($v->errors()->isNotEmpty() || $lignes === []) {
                return;
            }

            $plafond = (float) ($v->getData()['montant'] ?? 0);
            $total = self::total($lignes);

            if ($total > $plafond + 0.000001) {
                $v->errors()->add('lignes', sprintf(
                    'Montant dépassé : le total des lignes (%s) dépasse le montant global de la commande (%s). Reste disponible : %s.',
                    self::format($total),
                    self::format($plafond),
                    self::format($plafond - $total)
                ));
            }
        });
    }

    /** Total des lignes (quantité × prix unitaire), sans arrondi intermédiaire. */
    public static function total(array $lignes): float
    {
        $total = 0.0;
        foreach ($lignes as $ligne) {
            $total += (int) $ligne['quantite'] * (float) $ligne['prix_unitaire'];
        }

        return $total;
    }

    public static function format(float $montant): string
    {
        return number_format($montant, 2, ',', ' ');
    }

    /**
     * Création : lignes d'une commande nouvellement créée (même transaction).
     *
     * @param  array<string|int, array{article_id: mixed, quantite: mixed, prix_unitaire: mixed}>  $lignes  lignes validées
     */
    public function creer(Commande $commande, array $lignes): void
    {
        foreach ($lignes as $ligne) {
            ArticleCommande::create([
                'commande_id' => $commande->id,
                'article_id' => (int) $ligne['article_id'],
                'quantite' => (int) $ligne['quantite'],
                'prix_unitaire' => $ligne['prix_unitaire'],
                'quantite_livree' => 0,
                'quantite_restante' => (int) $ligne['quantite'],
            ]);
        }
    }

    /**
     * Modification : aligne les lignes de la commande (verrouillée par
     * l'appelant) sur les lignes saisies. Une ligne dont l'article est conservé
     * est mise à jour sur place (quantité, prix, quantité restante calculée
     * comme aujourd'hui) ; un article nouveau crée une ligne ; une ligne
     * retirée est supprimée. Retourne null, ou un message de refus (rien n'est
     * alors écrit par cette méthode ; l'appelant annule la transaction).
     *
     * @param  array<string|int, array{article_id: mixed, quantite: mixed, prix_unitaire: mixed}>  $lignes  lignes validées
     */
    public function synchroniser(Commande $commande, array $lignes): ?string
    {
        $existantes = ArticleCommande::with('article')
            ->where('commande_id', $commande->id)
            ->orderBy('id')
            ->lockForUpdate()
            ->get();

        $parArticle = [];
        foreach ($existantes as $existante) {
            $parArticle[(int) $existante->article_id] ??= $existante;
        }

        $saisies = [];
        foreach ($lignes as $ligne) {
            $saisies[(int) $ligne['article_id']] = $ligne;
        }

        // Garde défensive : une ligne déjà (partiellement) reçue n'est jamais
        // retirée ni ramenée sous la quantité reçue (en préparation, aucune
        // réception n'est possible ; ce cas ne devrait pas se présenter).
        foreach ($existantes as $existante) {
            $saisie = ($parArticle[(int) $existante->article_id]->id === $existante->id)
                ? ($saisies[(int) $existante->article_id] ?? null)
                : null;
            if ((int) $existante->quantite_livree > 0 && ($saisie === null || (int) $saisie['quantite'] < (int) $existante->quantite_livree)) {
                return sprintf(self::MESSAGE_LIGNE_RECUE, optional($existante->article)->libelle ?? '#'.$existante->article_id);
            }
        }

        $conservees = [];

        foreach ($saisies as $articleId => $ligne) {
            $existante = $parArticle[$articleId] ?? null;
            $quantite = (int) $ligne['quantite'];

            if ($existante !== null) {
                $conservees[$existante->id] = true;

                if ((int) $existante->quantite !== $quantite || (float) $existante->prix_unitaire !== round((float) $ligne['prix_unitaire'], 2)) {
                    $existante->update([
                        'quantite' => $quantite,
                        'prix_unitaire' => $ligne['prix_unitaire'],
                        'quantite_restante' => $quantite - (int) $existante->quantite_livree,
                    ]);
                }

                continue;
            }

            ArticleCommande::create([
                'commande_id' => $commande->id,
                'article_id' => $articleId,
                'quantite' => $quantite,
                'prix_unitaire' => $ligne['prix_unitaire'],
                'quantite_livree' => 0,
                'quantite_restante' => $quantite,
            ]);
        }

        foreach ($existantes as $existante) {
            if (! isset($conservees[$existante->id])) {
                $existante->delete();
            }
        }

        return null;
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

        return $ids === [] ? collect() : Article::whereIn('id', array_unique($ids))->get(['id', 'libelle', 'archiver'])->keyBy('id');
    }
}
