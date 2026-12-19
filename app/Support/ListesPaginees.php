<?php

namespace App\Support;

use Illuminate\Contracts\Pagination\LengthAwarePaginator;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\Request;

/**
 * Mission complémentaire, point 3 : pagination et filtres CÔTÉ SERVEUR des
 * listes historiques des demandes, dont le volume croît sans limite
 * (toutes les demandes, demandes de l'entité, onglets « Réceptionnées » et
 * « Validées »). Les périmètres de consultation restent ceux de la requête
 * fournie : ce support n'ajoute que des filtres restrictifs.
 *
 * Les onglets de travail en cours (demandes à traiter, à livrer…) restent
 * complets : leur volume est borné par le circuit lui-même.
 */
class ListesPaginees
{
    public const PAR_PAGE = 50;

    /** Règles de validation des filtres (valeurs invalides ignorées). */
    public const REGLES_FILTRES = [
        'q' => ['nullable', 'string', 'max:100'],
        'statut' => ['nullable', 'string', 'max:100'],
        'du' => ['nullable', 'date_format:Y-m-d'],
        'au' => ['nullable', 'date_format:Y-m-d'],
    ];

    /** Filtres valides de la requête (les autres sont ignorés, jamais exécutés). */
    public static function filtres(Request $request): array
    {
        $validateur = validator($request->only(array_keys(self::REGLES_FILTRES)), self::REGLES_FILTRES);
        $valides = array_diff_key($validateur->getData(), $validateur->errors()->toArray());

        return array_filter(array_map(fn ($v) => is_string($v) ? trim($v) : $v, $valides), fn ($v) => $v !== null && $v !== '');
    }

    /**
     * Filtres des demandes : recherche (numéro ou objet), statut exact,
     * période sur la date de la demande.
     */
    public static function filtrerDemandes(Builder $requete, array $filtres): Builder
    {
        if (isset($filtres['q'])) {
            $motif = '%'.addcslashes($filtres['q'], '%_\\').'%';
            $requete->where(fn (Builder $q) => $q->where('demandes.numero', 'like', $motif)->orWhere('demandes.objet', 'like', $motif));
        }
        if (isset($filtres['statut'])) {
            $requete->where('demandes.statut', $filtres['statut']);
        }
        if (isset($filtres['du'])) {
            $requete->whereDate('demandes.date', '>=', $filtres['du']);
        }
        if (isset($filtres['au'])) {
            $requete->whereDate('demandes.date', '<=', $filtres['au']);
        }

        return $requete;
    }

    /**
     * Page de résultats ; $nomPage distingue les onglets d'une même page,
     * $ancre rouvre l'onglet concerné après un changement de page.
     */
    public static function paginer(Builder $requete, string $nomPage = 'page', ?string $ancre = null): LengthAwarePaginator
    {
        $page = $requete->paginate(self::PAR_PAGE, ['*'], $nomPage)->withQueryString();

        return $ancre ? $page->fragment($ancre) : $page;
    }
}
