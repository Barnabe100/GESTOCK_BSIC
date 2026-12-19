<?php

namespace App\Organisation;

use RuntimeException;

/** Lot K (A-24) : opération refusée car elle laisserait un rôle de décision sans titulaire actif. */
class RefusContinuite extends RuntimeException
{
}
