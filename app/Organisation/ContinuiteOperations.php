<?php

namespace App\Organisation;

use App\Autorisation\Capacites;
use App\Inventaires\Perimetre;
use App\Models\Commande;
use App\Models\Demande;
use App\Models\Inventaire;
use App\Models\User;
use Illuminate\Support\Collection;
use RuntimeException;

/**
 * Lot K (E-04, A-24 à A-26) : continuité des opérations.
 *
 * - Détection, en lecture seule, des rôles de décision sans titulaire actif
 *   ou à titulaire unique, et des dossiers bloqués (la seule personne
 *   habilitée est aussi l'auteur du dossier : elle ne peut pas décider) ;
 * - alerte si un inventaire à valider n'a aucun ValidateurInventaire actif
 *   distinct des personnes qui y ont participé (non-auto-validation) ;
 * - garde du dernier titulaire (A-24) : retrait de rôle, désactivation ou
 *   blocage refusés s'ils laisseraient un rôle de décision sans titulaire.
 *
 * Aucune suppléance automatique (A-26) ; les intérims de validation des
 * supérieurs restent gérés par GestionInterims. Les tableaux de bord
 * existants ne sont pas modifiés : les alertes sont restituées par une page
 * dédiée et par la commande gestok:continuite.
 */
class ContinuiteOperations
{
    /** Rôles de décision suivis, et capacité qui fait réellement décider. */
    public const ROLES_DECISION = [
        'Gestionnaire' => 'traiter-demandes',
        'ValidateurDemande' => 'valider-finale-demandes',
        'ValidateurCommande' => 'valider-commandes',
        'ValidateurInventaire' => 'decider-inventaires',
        'Admin' => 'gerer-utilisateurs',
        'SuperAdmin' => 'gerer-utilisateurs',
    ];

    /** Comptes actifs (ni désactivés ni bloqués) titulaires d'un rôle, avec sa capacité de décision. */
    public function titulairesActifs(string $role): Collection
    {
        $capacite = self::ROLES_DECISION[$role] ?? null;

        return User::role($role)->whereNull('desactive_le')->where(fn ($q) => $q->whereNull('bloque')->orWhere('bloque', false))
            ->orderBy('name')->get()
            ->filter(fn (User $u) => $capacite === null || Capacites::autorise($u, $capacite))
            ->values();
    }

    /**
     * Garde du dernier titulaire (A-24). Lève RefusContinuite si l'opération
     * retirerait à $cible un rôle de décision dont elle est le dernier
     * titulaire actif. Aucune modification n'est faite par cette méthode.
     *
     * @param  list<string>  $rolesPerdus  rôles que l'opération retire (tous les rôles pour une désactivation ou un blocage)
     */
    public function exigerPasDernierTitulaire(User $cible, array $rolesPerdus, string $operation): void
    {
        foreach (array_intersect($rolesPerdus, array_keys(self::ROLES_DECISION)) as $role) {
            $titulaires = $this->titulairesActifs($role);
            if ($titulaires->contains('id', $cible->id) && $titulaires->count() === 1) {
                throw new RefusContinuite("{$operation} refusé(e) : {$cible->prenom} {$cible->name} est le dernier titulaire actif du rôle {$role}. "
                    .'Désignez d’abord un autre titulaire, pour qu’aucun circuit ne soit bloqué.');
            }
        }
    }

    /**
     * Alertes de continuité, par gravité décroissante.
     *
     * @return list<array{niveau: string, code: string, message: string}>
     */
    public function alertes(): array
    {
        $alertes = [];
        $titulaires = [];

        foreach (array_keys(self::ROLES_DECISION) as $role) {
            $titulaires[$role] = $this->titulairesActifs($role);
            $n = $titulaires[$role]->count();
            if ($n === 0) {
                $alertes[] = ['niveau' => 'critique', 'code' => 'role_sans_titulaire', 'message' => "Aucun titulaire actif du rôle {$role}."];
            } elseif ($n === 1) {
                $u = $titulaires[$role]->first();
                $alertes[] = ['niveau' => 'attention', 'code' => 'titulaire_unique', 'message' => "Titulaire unique du rôle {$role} : {$u->prenom} {$u->name}. Ses propres dossiers ne peuvent être traités par personne d’autre ; deux titulaires sont recommandés."];
            }
        }

        // Dossiers bloqués : seule personne habilitée = auteur du dossier.
        foreach ([['En attente gestionnaire', 'Gestionnaire'], ['En attente validation finale', 'ValidateurDemande']] as [$statut, $role]) {
            $ids = $titulaires[$role]->pluck('id');
            Demande::where('archiver', 0)->where('statut', $statut)->get(['id', 'numero', 'user_id'])
                ->filter(fn (Demande $d) => $ids->reject(fn ($id) => (int) $id === (int) $d->user_id)->isEmpty())
                ->each(function (Demande $d) use (&$alertes, $statut, $role) {
                    $alertes[] = ['niveau' => 'critique', 'code' => 'demande_bloquee', 'message' => "Demande {$d->numero} bloquée « {$statut} » : aucun {$role} actif autre que le demandeur."];
                });
        }

        $validateurs = $titulaires['ValidateurCommande']->pluck('id');
        Commande::where('archiver', 0)->where('statut', Commande::STATUT_PRETE)->where('validation', 0)->get(['id', 'numero_bon_commande', 'soumise_par'])
            ->filter(fn (Commande $c) => $validateurs->reject(fn ($id) => (int) $id === (int) $c->soumise_par)->isEmpty())
            ->each(function (Commande $c) use (&$alertes) {
                $alertes[] = ['niveau' => 'critique', 'code' => 'commande_bloquee', 'message' => "Commande {$c->numero_bon_commande} bloquée à la validation : aucun ValidateurCommande actif autre que la personne qui l’a soumise."];
            });

        $decideurs = $titulaires['ValidateurInventaire'];
        Inventaire::where('statut', Inventaire::A_VALIDER)->get()
            ->filter(fn (Inventaire $i) => $decideurs->reject(fn (User $u) => Perimetre::aParticipe($u, $i))->isEmpty())
            ->each(function (Inventaire $i) use (&$alertes) {
                $alertes[] = ['niveau' => 'critique', 'code' => 'inventaire_sans_validateur', 'message' => "Inventaire {$i->reference} à valider : aucun ValidateurInventaire actif distinct des personnes qui y ont participé."];
            });

        usort($alertes, fn ($a, $b) => ($a['niveau'] === 'critique' ? 0 : 1) <=> ($b['niveau'] === 'critique' ? 0 : 1));

        return $alertes;
    }
}
