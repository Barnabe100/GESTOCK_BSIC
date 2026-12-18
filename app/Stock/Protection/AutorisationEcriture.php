<?php

namespace App\Stock\Protection;

/**
 * H2d : autorisation d'écriture explicite, à usage unique.
 *
 * Elle est ouverte par le propriétaire d'une donnée de stock pour UNE requête
 * qu'il exécute aussitôt : une connexion, une table, une opération, UN article
 * et les seules colonnes sensibles nommées. La garde du constructeur de
 * requêtes la consomme au moment de l'écriture (une seconde écriture est
 * refusée) et le propriétaire la referme dans tous les cas (finally).
 */
final class AutorisationEcriture
{
    public const MISE_A_JOUR = 'update';

    public const INSERTION = 'insert';

    private bool $consommee = false;

    /**
     * @param  list<string>|null  $colonnes  colonnes sensibles autorisées (null : toutes, pour l'insertion d'une ligne)
     * @param  string|null  $nature  nature propre au propriétaire (ex. CoutStockInitial : gel ou correction), exigée par les gardes qui la nomment
     */
    public function __construct(
        public readonly string $connexion,
        public readonly string $table,
        public readonly string $operation,
        public readonly int $articleId,
        public readonly ?array $colonnes,
        public readonly ?string $nature = null,
    ) {
    }

    /**
     * L'écriture décrite est-elle exactement celle autorisée ?
     *
     * @param  list<string>  $colonnes  colonnes sensibles de l'écriture
     * @param  string|null  $nature  nature exigée (null : toute nature du propriétaire)
     */
    public function permet(string $connexion, string $table, string $operation, ?int $articleId, array $colonnes, ?string $nature = null): bool
    {
        return ! $this->consommee
            && $connexion === $this->connexion
            && $table === $this->table
            && $operation === $this->operation
            && $articleId === $this->articleId
            && ($this->colonnes === null || array_diff($colonnes, $this->colonnes) === [])
            && ($nature === null || $nature === $this->nature);
    }

    public function consommer(): void
    {
        $this->consommee = true;
    }
}
