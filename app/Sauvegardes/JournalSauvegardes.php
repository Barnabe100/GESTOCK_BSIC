<?php

namespace App\Sauvegardes;

use App\Models\HistoriqueSauvegarde;
use App\Models\User;

/**
 * Journal immuable du module : toute opération sensible (sauvegarde,
 * vérification, protection, suppression, purge, politique, restauration)
 * y est consignée avec son auteur (utilisateur ou processus technique).
 * Les détails ne contiennent jamais de secret.
 */
final class JournalSauvegardes
{
    public const LIBELLES = [
        'sauvegarde_demandee' => 'Sauvegarde manuelle demandée',
        'sauvegarde_creee' => 'Sauvegarde créée',
        'sauvegarde_echec' => 'Échec de sauvegarde',
        'verification_demandee' => 'Vérification demandée',
        'verification_reussie' => 'Vérification réussie',
        'verification_echec' => 'Échec de vérification',
        'protection' => 'Protection contre la purge',
        'deprotection' => 'Retrait de la protection',
        'suppression' => 'Suppression manuelle',
        'purge' => 'Purge (rétention)',
        'inventaire' => 'Inventaire du stockage',
        'politique_creee' => 'Politique créée',
        'politique_modifiee' => 'Politique modifiée',
        'parametres_modifies' => 'Réglages modifiés',
        'restauration_demandee' => 'Restauration demandée',
        'restauration_approuvee' => 'Restauration approuvée',
        'restauration_refusee' => 'Restauration refusée',
        'restauration_annulee' => 'Restauration annulée',
        'restauration_demarree' => 'Restauration démarrée',
        'restauration_terminee' => 'Restauration terminée',
        'restauration_echec' => 'Échec de restauration',
        'declencheurs_reconstitues' => 'Déclencheurs reconstitués (propriétaire modifié)',
        'base_essai_supprimee' => 'Base d’essai supprimée',
        'alerte' => 'Alerte',
    ];

    public function consigner(string $objetType, ?int $objetId, ?string $libelle, string $action, array $details = [], ?User $auteur = null, ?string $processus = null): HistoriqueSauvegarde
    {
        $auteur ??= auth()->user();

        return HistoriqueSauvegarde::create([
            'objet_type' => $objetType,
            'objet_id' => $objetId,
            'objet_libelle' => $libelle,
            'action' => $action,
            'details' => $details === [] ? null : $details,
            'effectue_par' => $auteur?->id,
            'auteur' => $auteur ? trim($auteur->prenom.' '.$auteur->name) : ($processus ?? self::processus()),
            'created_at' => now(),
        ]);
    }

    /** Identité du processus technique (planificateur ou ligne de commande). */
    public static function processus(): string
    {
        if (app()->runningInConsole()) {
            $compte = function_exists('posix_geteuid') && function_exists('posix_getpwuid')
                ? (posix_getpwuid(posix_geteuid())['name'] ?? 'inconnu')
                : (get_current_user() ?: 'inconnu');

            return 'Processus technique ('.$compte.')';
        }

        return 'Processus technique';
    }

    /** Résumé lisible des détails (journal d'audit). */
    public static function resume(mixed $details): ?string
    {
        $tableau = is_array($details) ? $details : (is_string($details) ? json_decode($details, true) : null);
        if (! is_array($tableau) || $tableau === []) {
            return null;
        }
        $parties = [];
        foreach ($tableau as $cle => $valeur) {
            if (is_array($valeur)) {
                $valeur = json_encode($valeur, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
            }
            $parties[] = $cle.' : '.mb_strimwidth((string) $valeur, 0, 160, '…');
        }

        return implode(' ; ', $parties);
    }
}
