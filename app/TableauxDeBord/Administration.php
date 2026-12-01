<?php

namespace App\TableauxDeBord;

use App\Models\Agence;
use App\Models\Departement;
use App\Models\HistoriqueRole;
use App\Models\InterimValidation;
use App\Models\Service;
use App\Models\User;
use Illuminate\Support\Carbon;

/**
 * Données d'administration communes à l'Admin et au SuperAdmin (E1 à E8,
 * F3, F7, Q2, P-ADM). Appelées uniquement par ces deux espaces, après le
 * contrôle du rôle et de la capacité gerer-utilisateurs.
 */
final class Administration
{
    /** Q2 : actifs = non désactivés ET non bloqués ; bloqués et désactivés distincts. */
    public static function comptes(): array
    {
        return [
            'actifs' => User::whereNull('desactive_le')->where(fn ($q) => $q->where('bloque', 0)->orWhereNull('bloque'))->count(),
            'bloques' => User::whereNull('desactive_le')->where('bloque', 1)->count(),
            'desactives' => User::whereNotNull('desactive_le')->count(),
        ];
    }

    /**
     * P-ADM : remplacements temporaires OFFICIELS (désignés, non révoqués),
     * EN VIGUEUR aujourd'hui, dont la date de fin réelle tombe dans les N
     * prochains jours. Un remplacement expiré ou révoqué n'est jamais
     * présenté comme actif. Périmètre : la gestion des remplacements relève
     * de gerer-utilisateurs (route interims.index), détenue par ces profils.
     */
    public static function remplacements(): array
    {
        $jours = (int) config('tableaux_de_bord.alerte_remplacements_jours', 7);
        // Remplacements EFFECTIFS seulement (même entité, comptes éligibles) :
        // un remplacement inter-entités ne donne aucun droit (décision A).
        $enVigueur = \App\Services\GestionInterims::remplacementsEffectifs()->sortBy(fn (InterimValidation $i) => $i->fin_le->timestamp)->values();
        $limite = now()->startOfDay()->addDays($jours);

        return [
            'en_vigueur' => $enVigueur->count(),
            'jours_alerte' => $jours,
            'expirant' => $enVigueur->filter(fn (InterimValidation $i) => $i->fin_le->lte($limite))
                ->map(fn (InterimValidation $i) => [
                    'entite' => $i->libelleEntite(),
                    'remplacant' => Indicateurs::nomCourt($i->remplacant),
                    'fin' => $i->fin_le,
                    'jours_restants' => (int) now()->startOfDay()->diffInDays($i->fin_le, false),
                ])->values()->all(),
        ];
    }

    public static function structure(): array
    {
        return [
            'agences' => Agence::where('archiver', 0)->count(),
            'departements' => Departement::where('archiver', 0)->count(),
            'services' => Service::where('archiver', 0)->count(),
        ];
    }

    /**
     * Dernières actions d'administration, limitées aux données TRACÉES :
     * historique des rôles, remplacements (désignation, révocation),
     * désactivations (date et auteur). Les blocages ne sont pas tracés : ils
     * ne sont pas affichés (E4).
     */
    /** Nombre total d'actions tracées (pour « Voir tout »). */
    public static function nombreActions(): int
    {
        return HistoriqueRole::count() + InterimValidation::count() + InterimValidation::whereNotNull('revoque_le')->count()
            + User::whereNotNull('desactive_le')->count();
    }

    /** Remplacements à signaler, limités à l'aperçu, avec leur nombre total. */
    public static function remplacementsApercu(): array
    {
        $r = self::remplacements();
        $r['expirant_total'] = count($r['expirant']);
        $r['expirant'] = array_slice($r['expirant'], 0, Indicateurs::APERCU);

        return $r;
    }

    public static function dernieresActions(int $limite = Indicateurs::APERCU): array
    {
        $noms = fn (array $ids) => User::whereIn('id', array_filter($ids))->get()->keyBy('id');

        $roles = HistoriqueRole::orderByDesc('id')->take($limite)->get();
        $interims = InterimValidation::orderByDesc('id')->take($limite)->get();
        $revocations = InterimValidation::whereNotNull('revoque_le')->orderByDesc('revoque_le')->take($limite)->get();
        $desactivations = User::whereNotNull('desactive_le')->orderByDesc('desactive_le')->take($limite)->get();

        $auteurs = $noms(array_merge(
            $roles->pluck('effectue_par')->all(),
            $interims->pluck('designe_par')->all(), $interims->pluck('user_id')->all(),
            $revocations->pluck('revoque_par')->all(),
            $desactivations->pluck('desactive_par')->all(),
        ));
        $par = fn ($id) => $id && isset($auteurs[$id]) ? Indicateurs::nomCourt($auteurs[$id]) : '—';

        return collect()
            ->concat($roles->map(fn (HistoriqueRole $h) => ['date' => Carbon::parse($h->created_at),
                'action' => 'Rôle « '.$h->role.' » '.($h->action === 'retire' ? 'retiré' : 'attribué'), 'cible' => $h->utilisateur, 'par' => $par($h->effectue_par)]))
            ->concat($interims->map(fn (InterimValidation $i) => ['date' => Carbon::parse($i->created_at),
                'action' => 'Remplacement temporaire désigné', 'cible' => $i->libelleEntite().' → '.$par($i->user_id), 'par' => $par($i->designe_par)]))
            ->concat($revocations->map(fn (InterimValidation $i) => ['date' => Carbon::parse($i->revoque_le),
                'action' => 'Remplacement temporaire révoqué', 'cible' => $i->libelleEntite(), 'par' => $par($i->revoque_par)]))
            ->concat($desactivations->map(fn (User $u) => ['date' => Carbon::parse($u->desactive_le),
                'action' => 'Compte désactivé', 'cible' => Indicateurs::nomCourt($u), 'par' => $par($u->desactive_par)]))
            ->sortByDesc(fn ($a) => $a['date']->timestamp)->take($limite)->values()->all();
    }
}
