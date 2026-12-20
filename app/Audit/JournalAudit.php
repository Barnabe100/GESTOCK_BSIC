<?php

namespace App\Audit;

use App\Autorisation\Capacites;
use App\Commandes\JournalCommandes;
use App\Demandes\JournalDemandes;
use App\Models\HistoriqueCompte;
use App\Models\HistoriqueReferentiel;
use App\Models\User;
use Illuminate\Pagination\LengthAwarePaginator;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

/**
 * Lot L1 (A-29) : vue d'audit unifiée, en lecture seule, qui regroupe les
 * journaux par domaine sans les dupliquer. Cloisonnement par rôle :
 * - SuperAdmin : tous les domaines ;
 * - Admin : comptes, organisation, jours fériés ;
 * - Gestionnaire : demandes, commandes, inventaires, référentiels.
 * Aucun autre rôle n'y accède (capacité consulter-journal-audit).
 */
final class JournalAudit
{
    public const PAR_PAGE = 50;

    /** Nombre maximal d'événements lus par domaine et par consultation. */
    public const LIMITE_DOMAINE = 2000;

    public const DOMAINES = [
        'demandes' => 'Demandes',
        'commandes' => 'Commandes',
        'inventaires' => 'Inventaires',
        'referentiels' => 'Référentiels',
        'comptes' => 'Comptes et rôles',
        'organisation' => 'Organisation',
        'jours_feries' => 'Jours fériés',
    ];

    private const PAR_ROLE = [
        'SuperAdmin' => ['demandes', 'commandes', 'inventaires', 'referentiels', 'comptes', 'organisation', 'jours_feries'],
        'Admin' => ['comptes', 'organisation', 'jours_feries'],
        'Gestionnaire' => ['demandes', 'commandes', 'inventaires', 'referentiels'],
        // Rôles qui n'ont pas la permission par défaut : périmètre appliqué
        // si un administrateur leur accorde l'accès à titre individuel.
        'ValidateurDemande' => ['demandes'],
        'ValidateurCommande' => ['commandes'],
        'ControleurStock' => ['inventaires'],
        'ValidateurInventaire' => ['inventaires'],
    ];

    /**
     * Accès individuel d'un utilisateur dont aucun rôle n'a de périmètre
     * d'audit (Demandeur, Supérieur, Consultant…) : domaines métier
     * seulement. Les comptes, l'organisation et les jours fériés restent
     * réservés aux rôles d'administration.
     */
    public const PERIMETRE_PAR_DEFAUT = ['demandes', 'commandes', 'inventaires', 'referentiels'];

    /** @return list<string> domaines consultables par l'utilisateur */
    public static function domainesAutorises(User $u): array
    {
        if (! Capacites::autorise($u, 'consulter-journal-audit')) {
            return [];
        }
        $domaines = [];
        foreach (self::PAR_ROLE as $role => $liste) {
            if ($u->hasRole($role)) {
                $domaines = array_merge($domaines, $liste);
            }
        }
        if ($domaines === []) {
            $domaines = self::PERIMETRE_PAR_DEFAUT;
        }

        return array_values(array_intersect(array_keys(self::DOMAINES), array_unique($domaines)));
    }

    public function evenements(User $u, ?string $domaine, Carbon $du, Carbon $au, int $page = 1): LengthAwarePaginator
    {
        $autorises = self::domainesAutorises($u);
        $domaines = $domaine !== null ? array_values(array_intersect([$domaine], $autorises)) : $autorises;
        $debut = $du->copy()->startOfDay();
        $fin = $au->copy()->endOfDay();

        $tous = collect();
        foreach ($domaines as $d) {
            $tous = $tous->concat($this->{'lire'.str_replace('_', '', ucwords($d, '_'))}($debut, $fin));
        }
        $tous = $tous->sortByDesc(fn ($e) => $e['date']->getTimestamp().'.'.str_pad((string) $e['ordre'], 12, '0', STR_PAD_LEFT))->values();

        return new LengthAwarePaginator($tous->forPage($page, self::PAR_PAGE)->values(), $tous->count(), self::PAR_PAGE, $page,
            ['path' => LengthAwarePaginator::resolveCurrentPath(), 'pageName' => 'page']);
    }

    private static function evenement(string $domaine, $date, int $ordre, string $objet, string $action, ?string $auteur, ?string $detail): array
    {
        return ['domaine' => self::DOMAINES[$domaine], 'date' => Carbon::parse($date), 'ordre' => $ordre, 'objet' => $objet,
            'action' => $action, 'auteur' => $auteur ?: '—', 'detail' => $detail];
    }

    private function lireDemandes(Carbon $du, Carbon $au): Collection
    {
        return DB::table('historique_demandes as h')->leftJoin('demandes as d', 'd.id', '=', 'h.demande_id')
            ->whereBetween('h.created_at', [$du, $au])->orderByDesc('h.id')->limit(self::LIMITE_DOMAINE)
            ->get(['h.id', 'h.created_at', 'h.action', 'h.motif', 'h.auteur', 'd.numero'])
            ->map(fn ($r) => self::evenement('demandes', $r->created_at, $r->id, 'Demande '.($r->numero ?? '?'), JournalDemandes::LIBELLES_ACTIONS[$r->action] ?? $r->action, $r->auteur, $r->motif));
    }

    private function lireCommandes(Carbon $du, Carbon $au): Collection
    {
        return DB::table('historique_commandes as h')->leftJoin('commandes as c', 'c.id', '=', 'h.commande_id')
            ->whereBetween('h.created_at', [$du, $au])->orderByDesc('h.id')->limit(self::LIMITE_DOMAINE)
            ->get(['h.id', 'h.created_at', 'h.action', 'h.motif', 'h.auteur', 'c.numero_bon_commande'])
            ->map(fn ($r) => self::evenement('commandes', $r->created_at, $r->id, 'Commande '.($r->numero_bon_commande ?? '?'), JournalCommandes::LIBELLES_ACTIONS[$r->action] ?? $r->action, $r->auteur, $r->motif));
    }

    private function lireInventaires(Carbon $du, Carbon $au): Collection
    {
        return DB::table('historique_inventaires')->whereBetween('created_at', [$du, $au])->orderByDesc('id')->limit(self::LIMITE_DOMAINE)
            ->get(['id', 'created_at', 'reference', 'action', 'article', 'motif', 'auteur'])
            ->map(fn ($r) => self::evenement('inventaires', $r->created_at, $r->id, 'Inventaire '.$r->reference.($r->article ? ' · '.$r->article : ''),
                \App\Inventaires\JournalInventaires::LIBELLES[$r->action] ?? $r->action, $r->auteur, $r->motif));
    }

    private function lireReferentiels(Carbon $du, Carbon $au, array $types = ['article', 'categorie', 'type_article', 'fournisseur'], string $domaine = 'referentiels'): Collection
    {
        return HistoriqueReferentiel::whereIn('objet_type', $types)->whereBetween('created_at', [$du, $au])->orderByDesc('id')->limit(self::LIMITE_DOMAINE)->get()
            ->map(fn (HistoriqueReferentiel $h) => self::evenement($domaine, $h->created_at, $h->id, $h->libelleObjet().' '.($h->objet_libelle ?? '#'.$h->objet_id),
                $h->libelleAction(), $h->auteur, self::resumer($h->avant, $h->apres, $h->motif)));
    }

    private function lireComptes(Carbon $du, Carbon $au): Collection
    {
        $comptes = HistoriqueCompte::whereBetween('created_at', [$du, $au])->orderByDesc('id')->limit(self::LIMITE_DOMAINE)->get()
            ->map(fn (HistoriqueCompte $h) => self::evenement('comptes', $h->created_at, $h->id, 'Compte '.$h->compte_libelle, $h->libelleAction(), $h->auteur,
                $h->action === 'modification' ? self::resumer($h->donnees['avant'] ?? null, $h->donnees['apres'] ?? null, $h->motif) : $h->motif));

        $roles = DB::table('historique_roles as h')->leftJoin('users as u', 'u.id', '=', 'h.effectue_par')
            ->whereBetween('h.created_at', [$du, $au])->orderByDesc('h.id')->limit(self::LIMITE_DOMAINE)
            ->get(['h.id', 'h.created_at', 'h.utilisateur', 'h.role', 'h.action', 'h.origine', 'u.prenom', 'u.name'])
            ->map(fn ($r) => self::evenement('comptes', $r->created_at, $r->id, 'Compte '.$r->utilisateur, ucfirst((string) $r->action).' du rôle '.$r->role,
                trim(($r->prenom ?? '').' '.($r->name ?? '')), $r->origine));

        return $comptes->concat($roles);
    }

    private function lireOrganisation(Carbon $du, Carbon $au): Collection
    {
        $entites = DB::table('historique_entites as h')->leftJoin('agences as a', 'a.id', '=', 'h.agence_id')->leftJoin('users as u', 'u.id', '=', 'h.effectue_par')
            ->whereBetween('h.created_at', [$du, $au])->orderByDesc('h.id')->limit(self::LIMITE_DOMAINE)
            ->get(['h.id', 'h.created_at', 'h.action', 'h.ancien_type', 'h.nouveau_type', 'a.nom', 'u.prenom', 'u.name'])
            ->map(fn ($r) => self::evenement('organisation', $r->created_at, $r->id, 'Entité '.($r->nom ?? '?'), str_replace('_', ' ', ucfirst((string) $r->action)),
                trim(($r->prenom ?? '').' '.($r->name ?? '')), $r->ancien_type !== $r->nouveau_type ? "{$r->ancien_type} → {$r->nouveau_type}" : null));

        return $entites->concat($this->lireReferentiels($du, $au, ['departement', 'service'], 'organisation'));
    }

    private function lireJoursFeries(Carbon $du, Carbon $au): Collection
    {
        return DB::table('historique_jours_feries as h')->leftJoin('users as u', 'u.id', '=', 'h.effectue_par')
            ->whereBetween('h.created_at', [$du, $au])->orderByDesc('h.id')->limit(self::LIMITE_DOMAINE)
            ->get(['h.id', 'h.created_at', 'h.annee', 'h.action', 'h.motif', 'u.prenom', 'u.name'])
            ->map(fn ($r) => self::evenement('jours_feries', $r->created_at, $r->id, 'Jours fériés '.($r->annee ?? ''), str_replace('_', ' ', ucfirst((string) $r->action)),
                trim(($r->prenom ?? '').' '.($r->name ?? '')), $r->motif));
    }

    /** Résumé lisible « champ : avant → après ». */
    private static function resumer(?array $avant, ?array $apres, ?string $motif): ?string
    {
        $parties = [];
        foreach (array_unique(array_merge(array_keys($avant ?? []), array_keys($apres ?? []))) as $champ) {
            $parties[] = $champ.' : '.self::valeur($avant[$champ] ?? null).' → '.self::valeur($apres[$champ] ?? null);
        }
        if ($motif) {
            $parties[] = 'motif : '.$motif;
        }

        return $parties === [] ? null : implode(' ; ', $parties);
    }

    private static function valeur($v): string
    {
        return $v === null || $v === '' ? '∅' : (is_scalar($v) ? (string) $v : json_encode($v, JSON_UNESCAPED_UNICODE));
    }
}
