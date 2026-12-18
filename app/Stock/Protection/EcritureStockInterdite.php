<?php

namespace App\Stock\Protection;

use LogicException;

/**
 * H2d : écriture applicative (Eloquent) refusée parce qu'elle contourne le
 * propriétaire de la donnée de stock : RegistreStock pour les quantités
 * (stock initial, stock disponible) et les mouvements, CoutStockInitial pour
 * le coût du stock initial. Erreur de programmation, jamais un refus métier :
 * aucun chemin légitime de GESTOK ne la lève.
 */
final class EcritureStockInterdite extends LogicException
{
}
