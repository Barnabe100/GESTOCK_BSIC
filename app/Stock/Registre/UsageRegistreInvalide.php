<?php

namespace App\Stock\Registre;

use LogicException;

/**
 * Erreur de programmation de l'appelant (et non refus métier) : écriture hors
 * transaction, article non verrouillé ou verrou périmé, ordre de verrouillage
 * non croissant, quantité ou origine incohérente. Aucune écriture.
 */
final class UsageRegistreInvalide extends LogicException
{
}
