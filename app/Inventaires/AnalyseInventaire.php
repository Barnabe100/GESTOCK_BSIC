<?php

namespace App\Inventaires;

use App\Models\Article;
use App\Models\Inventaire;
use App\Models\InventaireLigne;
use App\Stock\RegistreStock;
use Illuminate\Support\Collection;

/**
 * Calculs du module Inventaire, partagés par les écrans et par la validation
 * (aucun calcul métier dans les vues, aucune duplication) :
 * - récapitulatif à partir des instantanés de comptage (jamais recalculés) ;
 * - contrôles de cohérence avant ajustement, sur l'état ACTUEL du stock.
 *
 * Contrôles d'une ligne comptée (bloquants : nouveau comptage requis) :
 * 1. registre actuel − théorique au comptage = variation des mouvements
 *    enregistrés depuis le comptage ; sinon le registre a changé hors
 *    mouvement (stock initial modifié, par exemple) ;
 * 2. même contrôle pour la projection (stock disponible écrasé hors
 *    mouvement, par exemple par le paramétrage) ;
 * 3. registre après ajustement ≥ 0 ;
 * 4. stock disponible après ajustement (ou après régularisation demandée) ≥ 0.
 */
class AnalyseInventaire
{
    /** C-A : longueur minimale d'un motif d'écart, espaces exclus. */
    public const MOTIF_ECART_MIN = 5;

    public function __construct(private LectureStock $stock)
    {
    }

    /**
     * @param  Collection<int, InventaireLigne>  $lignes
     * @return array<string, int>
     */
    public function recapitulatif(Collection $lignes): array
    {
        $comptees = $lignes->filter->estComptee();

        return [
            'total' => $lignes->count(),
            'comptees' => $comptees->count(),
            'non_comptees' => $lignes->count() - $comptees->count(),
            'ecarts_positifs' => $comptees->where('ecart', '>', 0)->count(),
            'ecarts_negatifs' => $comptees->where('ecart', '<', 0)->count(),
            'ecarts_nuls' => $comptees->where('ecart', 0)->count(),
            'quantite_excedentaire' => (int) $comptees->where('ecart', '>', 0)->sum('ecart'),
            'quantite_manquante' => (int) -$comptees->where('ecart', '<', 0)->sum('ecart'),
            'incoherences_projection' => $comptees->filter(fn ($l) => (int) $l->ecart_projection !== 0)->count(),
            'regularisations_demandees' => $comptees->where('regularisation_projection', true)->count(),
            'ecarts_sans_motif' => $this->motifsManquants($lignes)->count(),
        ];
    }

    /**
     * Contrôles avant ajustement des lignes comptées.
     *
     * H2c-5 : pendant la validation, $registre (articles déjà verrouillés)
     * fournit registre, projection et mouvements postérieurs au comptage par
     * des lectures À JOUR sous verrou ; sans $registre (écrans), lectures
     * ordinaires inchangées (LectureStock).
     *
     * @param  Collection<int, InventaireLigne>  $lignes
     * @param  Collection<int, Article>|null  $articles  articles (verrouillés pour la validation), par identifiant
     * @return array<int, array> ligne_id => contrôle
     */
    public function controler(Collection $lignes, ?Collection $articles = null, ?RegistreStock $registre = null): array
    {
        $comptees = $lignes->filter->estComptee();
        $articles ??= Article::whereIn('id', $comptees->pluck('article_id'))->get()->keyBy('id');

        $resultats = [];
        foreach ($comptees as $ligne) {
            if ($registre !== null) {
                $relu = $registre->etat((int) $ligne->article_id);
                $etat = ['registre' => $relu->registre, 'projection' => $relu->projection];
                $depuis = $registre->variationDepuis((int) $ligne->article_id, $ligne->dernier_mouvement_id);
                [$variation, $nbApres] = [$depuis['variation'], $depuis['nombre']];
            } else {
                $article = $articles->get($ligne->article_id);
                $etat = $this->stock->etat($article);
                $variation = $this->stock->variationApres($ligne->article_id, $ligne->dernier_mouvement_id);
                $nbApres = $this->stock->mouvementsApres($ligne->article_id, $ligne->dernier_mouvement_id);
            }
            $ecart = (int) $ligne->ecart;

            $registreApres = $etat['registre'] + $ecart;
            $projectionApres = $ligne->regularisation_projection ? $registreApres : $etat['projection'] + $ecart;

            $problemes = [];
            if ($etat['registre'] - (int) $ligne->stock_theorique !== $variation) {
                $problemes[] = 'Le registre a changé hors mouvement depuis le comptage (stock initial modifié ?) : nouveau comptage requis.';
            }
            if ($etat['projection'] - (int) $ligne->stock_operationnel !== $variation) {
                $problemes[] = 'Le stock disponible a été modifié hors mouvement depuis le comptage : nouveau comptage requis.';
            }
            if ($registreApres < 0) {
                $problemes[] = "Le registre deviendrait négatif ({$registreApres}) : nouveau comptage requis.";
            }
            if ($projectionApres < 0) {
                $problemes[] = "Le stock disponible deviendrait négatif ({$projectionApres}) : nouveau comptage requis"
                    .($ligne->regularisation_projection || $registreApres < 0 ? '.' : ', ou régularisation de la projection.');
            }

            // C-D : le réalignement n'a d'effet que si le stock disponible
            // diffère du registre au moment de la validation.
            $ecartProjection = $etat['projection'] - $etat['registre'];

            $resultats[$ligne->id] = [
                'regularisation_effective' => (bool) $ligne->regularisation_projection && $ecartProjection !== 0,
                'registre' => $etat['registre'],
                'projection' => $etat['projection'],
                'variation_apres' => $variation,
                'mouvements_apres' => $nbApres,
                'registre_apres' => $registreApres,
                'projection_apres' => $projectionApres,
                'ecart_projection_actuel' => $ecartProjection,
                'problemes' => $problemes,
                'bloquant' => $problemes !== [],
            ];
        }

        return $resultats;
    }

    /** C-A : un motif est-il valable (au moins MOTIF_ECART_MIN caractères hors espaces) ? */
    public static function motifValable(?string $motif): bool
    {
        return $motif !== null && mb_strlen(preg_replace('/\s+/u', '', $motif)) >= self::MOTIF_ECART_MIN;
    }

    /**
     * C-A : lignes comptées dont l'écart physique est non nul (surplus ou
     * manque) et dont le motif est absent ou trop court.
     *
     * @param  Collection<int, InventaireLigne>  $lignes
     * @return Collection<int, InventaireLigne>
     */
    public function motifsManquants(Collection $lignes): Collection
    {
        return $lignes->filter(fn ($l) => $l->estComptee() && (int) $l->ecart !== 0 && ! self::motifValable($l->motif_ecart))->values();
    }

    /** Messages « article : motif manquant » pour un refus. */
    public function messagesMotifsManquants(Collection $lignes): array
    {
        return $this->motifsManquants($lignes)->map(fn ($l) => sprintf(
            '%s : motif d’écart obligatoire pour un écart de %s%d (%d caractères au moins).',
            $l->article_libelle, (int) $l->ecart > 0 ? '+' : '', (int) $l->ecart, self::MOTIF_ECART_MIN
        ))->all();
    }

    /** Lignes bloquantes, sous forme de messages « article : problème ». */
    public static function messagesBloquants(Collection $lignes, array $controles): array
    {
        $messages = [];
        foreach ($lignes as $ligne) {
            foreach ($controles[$ligne->id]['problemes'] ?? [] as $p) {
                $messages[] = $ligne->article_libelle.' : '.$p;
            }
        }

        return $messages;
    }

    /** Peut-on encore ajouter des articles à cet inventaire ? (affichage) */
    public static function selectionOuverte(Inventaire $i): bool
    {
        return $i->selectionModifiable();
    }
}
