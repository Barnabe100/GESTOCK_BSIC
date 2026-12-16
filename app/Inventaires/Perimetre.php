<?php

namespace App\Inventaires;

use App\Autorisation\Capacites;
use App\Models\HistoriqueInventaire;
use App\Models\Inventaire;
use App\Models\User;
use Illuminate\Database\Eloquent\Builder;

/**
 * Périmètres de consultation et d'action des inventaires.
 *
 * - ControleurStock (C-C) : TOUS les inventaires non clos (Brouillon, En
 *   comptage, À valider, Rejeté), sur lesquels il peut intervenir ; les
 *   inventaires clos restent visibles selon la règle existante (créés,
 *   renseignés ou soumis par lui).
 * - ValidateurInventaire : inventaires soumis, rejetés et validés.
 * - Gestionnaire et Consultant : inventaires validés, en lecture seule.
 * - Non-auto-validation : quiconque a participé à l'inventaire comme
 *   contrôleur (toute action de JournalInventaires::ACTIONS_PARTICIPATION,
 *   ou créateur) ne peut ni le valider ni le rejeter.
 */
class Perimetre
{
    public const CONTROLER = 'controler-inventaires';
    public const DECIDER = 'decider-inventaires';
    public const CONSULTER_VALIDES = 'consulter-inventaires-valides';

    /** Statuts visibles du validateur. */
    public const STATUTS_VALIDATEUR = [Inventaire::A_VALIDER, Inventaire::REJETE, Inventaire::VALIDE];

    public static function estControleur(?User $u): bool
    {
        return Capacites::autorise($u, self::CONTROLER);
    }

    public static function estValidateur(?User $u): bool
    {
        return Capacites::autorise($u, self::DECIDER);
    }

    public static function consulteLesValides(?User $u): bool
    {
        return Capacites::autorise($u, self::CONSULTER_VALIDES);
    }

    public static function accedeAuModule(?User $u): bool
    {
        return self::estControleur($u) || self::estValidateur($u) || self::consulteLesValides($u);
    }

    /**
     * L'inventaire relève-t-il du périmètre de ce contrôleur ? C-C : tout
     * inventaire non clos ; un inventaire clos s'il l'a créé, renseigné ou soumis.
     */
    public static function estDansLePerimetreDuControleur(User $u, Inventaire $i): bool
    {
        return $i->estOuvert() || self::aContribueAuComptage($u, $i);
    }

    /** Règle de visibilité existante des inventaires clos : créé, renseigné ou soumis. */
    public static function aContribueAuComptage(User $u, Inventaire $i): bool
    {
        return (int) $i->cree_par === (int) $u->id
            || HistoriqueInventaire::where('inventaire_id', $i->id)->where('effectue_par', $u->id)
                ->whereIn('action', JournalInventaires::ACTIONS_PERIMETRE)->exists();
    }

    /** A-t-il participé à l'inventaire comme contrôleur (interdit de décider) ? */
    public static function aParticipe(User $u, Inventaire $i): bool
    {
        return (int) $i->cree_par === (int) $u->id
            || (int) $i->soumis_par === (int) $u->id
            || HistoriqueInventaire::where('inventaire_id', $i->id)->where('effectue_par', $u->id)
                ->whereIn('action', JournalInventaires::ACTIONS_PARTICIPATION)->exists()
            || $i->lignes()->getQuery()->where('compte_par', $u->id)->exists();
    }

    /**
     * Utilisateurs ayant participé à l'inventaire comme contrôleurs (journal et
     * auteurs des comptages), pour l'affichage des intervenants.
     *
     * @return \Illuminate\Support\Collection<int, string> noms
     */
    public static function intervenants(Inventaire $i): \Illuminate\Support\Collection
    {
        $ids = HistoriqueInventaire::where('inventaire_id', $i->id)
            ->whereIn('action', JournalInventaires::ACTIONS_PARTICIPATION)->whereNotNull('effectue_par')
            ->distinct()->pluck('effectue_par')
            // La relation lignes() trie par libellé d'article (affichage) ; ce tri est
            // retiré ici : MySQL refuse un DISTINCT trié sur une colonne non
            // sélectionnée (erreur 3065). Tri compatible : la colonne sélectionnée.
            ->merge($i->lignes()->reorder()->whereNotNull('compte_par')->distinct()->orderBy('compte_par')->pluck('compte_par'))
            ->push($i->cree_par)->filter()->unique();

        return User::whereIn('id', $ids)->orderBy('name')->get()
            ->map(fn ($u) => trim(($u->prenom ?? '').' '.($u->name ?? '')) ?: (string) $u->email);
    }

    public static function peutConsulter(User $u, Inventaire $i): bool
    {
        if (self::estControleur($u) && self::estDansLePerimetreDuControleur($u, $i)) {
            return true;
        }
        if (self::estValidateur($u) && in_array($i->statut, self::STATUTS_VALIDATEUR, true)) {
            return true;
        }

        return $i->statut === Inventaire::VALIDE && self::consulteLesValides($u);
    }

    /** Requête des inventaires visibles par l'utilisateur (union des périmètres). */
    public static function visibles(User $u): Builder
    {
        $controleur = self::estControleur($u);
        $validateur = self::estValidateur($u);
        $lecteur = self::consulteLesValides($u);

        return Inventaire::query()->where(function (Builder $q) use ($u, $controleur, $validateur, $lecteur) {
            $q->whereRaw('1 = 0');
            if ($controleur) {
                $q->orWhereIn('statut', Inventaire::STATUTS_OUVERTS)
                    ->orWhere('cree_par', $u->id)
                    ->orWhereIn('id', HistoriqueInventaire::select('inventaire_id')->where('effectue_par', $u->id)
                        ->whereIn('action', JournalInventaires::ACTIONS_PERIMETRE));
            }
            if ($validateur) {
                $q->orWhereIn('statut', self::STATUTS_VALIDATEUR);
            }
            if ($lecteur) {
                $q->orWhere('statut', Inventaire::VALIDE);
            }
        });
    }
}
