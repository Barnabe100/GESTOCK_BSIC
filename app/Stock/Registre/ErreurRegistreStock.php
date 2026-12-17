<?php

namespace App\Stock\Registre;

use RuntimeException;

/**
 * Refus métier levé par App\Stock\RegistreStock. Il n'est jamais absorbé par
 * le registre : il remonte à l'appelant, dont la transaction est annulée
 * (aucune écriture partielle). L'appelant produit le message destiné à
 * l'utilisateur, à l'identique des messages existants.
 */
abstract class ErreurRegistreStock extends RuntimeException
{
}
