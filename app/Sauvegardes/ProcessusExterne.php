<?php

namespace App\Sauvegardes;

/**
 * Exécution contrôlée d'un outil système (dump, client SQL, PHP) :
 * - arguments passés sous forme de TABLEAU (proc_open sans shell) : aucune
 *   interprétation ni injection possible par un argument ;
 * - entrée et sortie traitées EN FLUX (rien n'est écrit sur le disque) ;
 * - sortie d'erreur capturée (taille bornée) pour le diagnostic ;
 * - délai maximal : le processus est interrompu au-delà.
 */
final class ProcessusExterne
{
    private const LIMITE_ERREUR = 65536;

    /**
     * @param  list<string>  $commande
     * @param  iterable<string>|null  $entree  blocs écrits sur l'entrée standard
     * @param  callable(string): void|null  $sortie  reçoit la sortie standard, bloc par bloc
     * @param  array<string, string>|null  $environnement
     * @return array{code: int, erreur: string}
     */
    public static function executer(array $commande, ?iterable $entree, ?callable $sortie, int $delai, ?array $environnement = null): array
    {
        if (! function_exists('proc_open')) {
            throw new SauvegardeException('La fonction PHP proc_open est désactivée : le module ne peut pas lancer les outils de base de données.');
        }
        $programme = $commande[0] ?? '';
        if ($programme === '' || ! is_file($programme) || ! is_executable($programme)) {
            throw new SauvegardeException('Outil système introuvable ou non exécutable : '.($programme === '' ? '(non configuré)' : $programme));
        }

        $descripteurs = [0 => ['pipe', 'r'], 1 => ['pipe', 'w'], 2 => ['pipe', 'w']];
        $processus = @proc_open($commande, $descripteurs, $tubes, null, $environnement);
        if (! is_resource($processus)) {
            throw new SauvegardeException('Impossible de lancer l’outil : '.basename($programme));
        }

        stream_set_blocking($tubes[1], false);
        stream_set_blocking($tubes[2], false);
        $iterateur = null;
        if ($entree === null) {
            fclose($tubes[0]);
            $tubes[0] = null;
        } else {
            stream_set_blocking($tubes[0], false);
            $iterateur = (function () use ($entree) {
                yield from $entree;
            })();
        }

        $erreur = '';
        $aEcrire = '';
        $ouverts = [1 => true, 2 => true];
        $debut = time();
        $code = null;
        $exceptionEntree = null;

        try {
            while ($ouverts[1] || $ouverts[2] || $tubes[0] !== null) {
                if (time() - $debut > $delai) {
                    proc_terminate($processus, 9);
                    throw new SauvegardeException('Délai dépassé : l’outil '.basename($programme).' a été interrompu.');
                }

                // Alimente l'entrée standard.
                if ($tubes[0] !== null && $aEcrire === '') {
                    try {
                        if ($iterateur->valid()) {
                            $aEcrire = (string) $iterateur->current();
                            $iterateur->next();
                        } else {
                            fclose($tubes[0]);
                            $tubes[0] = null;
                        }
                    } catch (\Throwable $e) {
                        // Source illisible (archive altérée...) : on coupe l'entrée.
                        $exceptionEntree = $e;
                        fclose($tubes[0]);
                        $tubes[0] = null;
                        proc_terminate($processus);
                    }
                }

                $lecture = [];
                foreach ([1, 2] as $i) {
                    if ($ouverts[$i]) {
                        $lecture[] = $tubes[$i];
                    }
                }
                $ecriture = ($tubes[0] !== null && $aEcrire !== '') ? [$tubes[0]] : [];
                $rien = null;
                if ($lecture === [] && $ecriture === []) {
                    break;
                }
                $prets = @stream_select($lecture, $ecriture, $rien, 1, 0);
                if ($prets === false) {
                    break;
                }

                foreach ($ecriture as $t) {
                    $n = @fwrite($t, $aEcrire);
                    if ($n === false) {
                        // Le processus a fermé son entrée (erreur côté outil) : on arrête d'écrire.
                        fclose($tubes[0]);
                        $tubes[0] = null;
                        $aEcrire = '';
                    } else {
                        $aEcrire = substr($aEcrire, $n);
                    }
                }

                foreach ($lecture as $t) {
                    $i = $t === $tubes[1] ? 1 : 2;
                    $bloc = fread($t, 1048576);
                    if ($bloc === false || ($bloc === '' && feof($t))) {
                        $ouverts[$i] = false;

                        continue;
                    }
                    if ($i === 1 && $sortie !== null && $bloc !== '') {
                        $sortie($bloc);
                    } elseif ($i === 2 && strlen($erreur) < self::LIMITE_ERREUR) {
                        $erreur .= $bloc;
                    }
                }

                $etat = proc_get_status($processus);
                if (! $etat['running'] && $code === null) {
                    $code = $etat['exitcode'];
                }
            }
        } finally {
            foreach ($tubes as $t) {
                if (is_resource($t)) {
                    fclose($t);
                }
            }
            $fin = proc_close($processus);
        }

        if ($exceptionEntree !== null) {
            throw $exceptionEntree;
        }

        return ['code' => (int) ($code ?? $fin), 'erreur' => self::nettoyer($erreur)];
    }

    /** Sortie d'erreur sans secret éventuel et de taille raisonnable. */
    public static function nettoyer(string $texte): string
    {
        $texte = preg_replace('/(password|passwd|pwd)\s*[=:]\s*\S+/i', '$1=***', $texte) ?? '';

        return mb_strimwidth(trim($texte), 0, 2000, '…');
    }
}
