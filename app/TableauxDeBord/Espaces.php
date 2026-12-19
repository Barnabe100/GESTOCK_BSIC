<?php

namespace App\TableauxDeBord;

use App\Autorisation\Capacites;
use App\Models\User;

/**
 * Q1 et Q1-P1 (décisions validées) : espaces de tableau de bord.
 *
 * - Un espace métier n'est accessible que si l'utilisateur possède le RÔLE
 *   correspondant ET toutes les CAPACITÉS nécessaires à cet espace. Les
 *   capacités étendues d'un SuperAdmin ne lui donnent donc pas les espaces
 *   Gestionnaire ou ValidateurCommande.
 * - L'ordre de priorité sert EXCLUSIVEMENT à choisir l'espace principal ; il
 *   ne modifie jamais les permissions.
 * - Un onglet ne confère aucun droit : chaque espace est recalculé côté
 *   serveur à chaque requête, après ce contrôle.
 */
final class Espaces
{
    /** Ordre de priorité validé : rôle => définition de l'espace. */
    public const DEFINITIONS = [
        'superadmin' => ['role' => 'SuperAdmin', 'capacites' => ['gerer-utilisateurs', 'consulter-toutes-demandes'], 'libelle' => 'SuperAdmin', 'classe' => Espaces\SuperAdmin::class],
        'admin' => ['role' => 'Admin', 'capacites' => ['gerer-utilisateurs'], 'libelle' => 'Admin', 'classe' => Espaces\Admin::class],
        'gestionnaire' => ['role' => 'Gestionnaire', 'capacites' => ['traiter-demandes', 'lister-demandes-gestionnaire'], 'libelle' => 'Gestionnaire', 'classe' => Espaces\Gestionnaire::class],
        'validateur-commande' => ['role' => 'ValidateurCommande', 'capacites' => ['voir-commandes'], 'libelle' => 'ValidateurCommande', 'classe' => Espaces\ValidateurCommande::class],
        'validateur-demande' => ['role' => 'ValidateurDemande', 'capacites' => ['valider-finale-demandes', 'consulter-toutes-demandes'], 'libelle' => 'ValidateurDemande', 'classe' => Espaces\ValidateurDemande::class],
        // Décision B (01/12/2026) : exception temporaire pour le remplaçant
        // officiel en vigueur, sans rôle permanent Superieur.
        'superieur' => ['role' => 'Superieur', 'capacites' => ['lister-demandes-superieur'], 'libelle' => 'Supérieur', 'classe' => Espaces\Superieur::class, 'remplacement_temporaire' => true],
        'consultant' => ['role' => 'Consultant', 'capacites' => ['voir-tableau-de-bord-consultation'], 'libelle' => 'Consultant', 'classe' => Espaces\Consultant::class],
        // D-01d : nouveaux espaces de l'inventaire, indépendants des espaces existants (R-4 inchangés).
        'controleur-stock' => ['role' => 'ControleurStock', 'capacites' => ['controler-inventaires'], 'libelle' => 'Inventaires', 'classe' => Espaces\ControleurStock::class],
        'validateur-inventaire' => ['role' => 'ValidateurInventaire', 'capacites' => ['decider-inventaires'], 'libelle' => 'Validation inventaires', 'classe' => Espaces\ValidateurInventaire::class],
        'demandeur' => ['role' => 'Demandeur', 'capacites' => [], 'libelle' => 'Mes demandes', 'classe' => Espaces\Demandeur::class],
    ];

    public static function existe(string $espace): bool
    {
        return isset(self::DEFINITIONS[$espace]);
    }

    public static function autorise(User $utilisateur, string $espace): bool
    {
        if (! self::existe($espace)) {
            return false;
        }

        $definition = self::DEFINITIONS[$espace];

        // Règle générale : rôle métier ET capacités. Exception (décision B) :
        // un remplacement officiel EFFECTIF à la date de la requête (même
        // entité, compte actif et non bloqué, ni révoqué ni expiré) tient lieu
        // de rôle, pour la seule durée du remplacement.
        $parRemplacement = ($definition['remplacement_temporaire'] ?? false) === true
            && \App\Services\GestionInterims::estRemplacantEnVigueur($utilisateur);

        if (! $utilisateur->hasRole($definition['role']) && ! $parRemplacement) {
            return false;
        }

        foreach ($definition['capacites'] as $capacite) {
            if (! Capacites::autorise($utilisateur, $capacite)) {
                return false;
            }
        }

        return true;
    }

    /**
     * Espaces accessibles, dans l'ordre de priorité ; le premier est l'espace
     * principal.
     *
     * @return list<string>
     */
    public static function accessibles(User $utilisateur): array
    {
        return array_values(array_filter(array_keys(self::DEFINITIONS), fn ($e) => self::autorise($utilisateur, $e)));
    }

    public static function principal(User $utilisateur): ?string
    {
        return self::accessibles($utilisateur)[0] ?? null;
    }

    public static function libelle(string $espace): string
    {
        return self::DEFINITIONS[$espace]['libelle'];
    }

    public static function instance(string $espace): Espaces\Espace
    {
        return app(self::DEFINITIONS[$espace]['classe']);
    }
}
