<?php

namespace App\Inventaires;

use App\Models\ArticleCommande;
use App\Models\Commande;
use App\Models\Inventaire;
use App\Models\InventaireLigne;

/**
 * D-01d : état d'un inventaire (PDF et Excel) et reliquats de commandes
 * affichés à l'examen.
 *
 * L'état reprend les instantanés figés à la saisie (stock théorique, quantité
 * physique, écart) et l'ajustement enregistré à la validation : aucune
 * valeur n'est recalculée et aucun coût n'est inventé (la valorisation des
 * ajustements reste celle de l'état des ajustements d'inventaire, au CMUP
 * applicable, H4).
 */
final class EtatInventaire
{
    /** @return array{entete: array<string, mixed>, lignes: list<array<string, mixed>>, totaux: array<string, int>} */
    public static function donnees(Inventaire $inventaire): array
    {
        $inventaire->loadMissing(['lignes.compteur', 'createur', 'soumetteur', 'validateur']);
        $nom = fn ($u) => $u ? trim($u->prenom.' '.$u->name) : '—';
        $lignes = $inventaire->lignes->sortBy('article_libelle', SORT_NATURAL | SORT_FLAG_CASE)->values();

        return [
            'entete' => [
                'reference' => $inventaire->reference,
                'type' => $inventaire->libelleType(),
                'libelle' => $inventaire->libelle,
                'date_debut' => $inventaire->date_debut,
                'date_fin' => $inventaire->date_fin,
                'statut' => $inventaire->libelleStatut(),
                'cree_par' => $nom($inventaire->createur),
                'soumis_par' => $nom($inventaire->soumetteur),
                'soumis_le' => $inventaire->soumis_le,
                'valide_par' => $nom($inventaire->validateur),
                'valide_le' => $inventaire->valide_le,
            ],
            'lignes' => $lignes->map(fn (InventaireLigne $l) => [
                'code' => $l->article_code,
                'libelle' => $l->article_libelle,
                'statut' => $l->libelleStatutComptage(),
                'theorique' => $l->stock_theorique,
                'physique' => $l->quantite_physique,
                'ecart' => $l->ecart,
                'ajustement' => $l->ajustement,
                'motif' => $l->motif_ecart,
                'compte_par' => $l->compteur ? trim($l->compteur->prenom.' '.$l->compteur->name) : null,
                'compte_le' => $l->compte_le,
            ])->all(),
            'totaux' => [
                'articles' => $lignes->count(),
                'comptes' => $lignes->filter->estComptee()->count(),
                'non_comptes' => $lignes->reject->estComptee()->count(),
                'surplus' => (int) $lignes->filter(fn ($l) => (int) $l->ecart > 0)->sum('ecart'),
                'manques' => (int) -$lignes->filter(fn ($l) => (int) $l->ecart < 0)->sum('ecart'),
            ],
        ];
    }

    /**
     * Reliquats de commandes ouvertes (validées, ni entièrement reçues, ni
     * closes, ni archivées), par article. Une réception non saisie se traite
     * par une réception, jamais par une régularisation d'inventaire.
     *
     * @param  list<int>  $articleIds
     * @return array<int, int> article_id => quantité restant à recevoir
     */
    public static function reliquats(array $articleIds): array
    {
        if ($articleIds === []) {
            return [];
        }

        return ArticleCommande::query()
            ->join('commandes', 'commandes.id', '=', 'article_commande.commande_id')
            ->whereIn('article_commande.article_id', $articleIds)
            ->where('commandes.validation', 1)->where('commandes.livraison', 0)->where('commandes.archiver', 0)
            ->whereNotIn('commandes.statut', Commande::STATUTS_CLOTURES)
            ->where('article_commande.quantite_restante', '>', 0)
            ->groupBy('article_commande.article_id')
            ->selectRaw('article_commande.article_id, SUM(article_commande.quantite_restante) AS reliquat')
            ->pluck('reliquat', 'article_commande.article_id')
            ->map(fn ($v) => (int) $v)
            ->all();
    }
}
