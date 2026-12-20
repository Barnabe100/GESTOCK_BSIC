<?php

namespace App\Sauvegardes;

use App\Models\Sauvegarde;
use App\Models\SauvegardeParametres;
use App\Models\SauvegardePolitique;
use App\Models\SauvegardeVerification;
use App\Models\User;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Throwable;

/**
 * Création des sauvegardes complètes de la base de l'application.
 *
 * Chaîne, entièrement en flux : outil de dump → compression → chiffrement →
 * fichier temporaire chiffré (.tmp) → fsync → renommage atomique →
 * manifeste authentifié → vérifications standard puis complète. La
 * sauvegarde n'est déclarée « vérifiée » qu'après la vérification complète.
 * Aucun dump SQL en clair n'est écrit sur le disque.
 */
final class GestionnaireSauvegardes
{
    public const CONNEXION_LECTURE = 'gestok_sauvegarde_lecture';

    public function __construct(
        private readonly JournalSauvegardes $journal,
        private readonly VerificationSauvegarde $verification,
        private readonly AlertesSauvegardes $alertes,
    ) {
    }

    /** Sauvegarde manuelle demandée depuis l'interface : exécutée par le processus technique. */
    public function demander(User $auteur, ?string $motif, bool $protegee): Sauvegarde
    {
        return DB::transaction(function () use ($auteur, $motif, $protegee) {
            $s = Sauvegarde::create([
                'type' => Sauvegarde::MANUELLE,
                'motif' => $motif,
                'statut' => Sauvegarde::EN_ATTENTE,
                'protegee' => $protegee,
                'protection_motif' => $protegee ? ($motif ?: 'Sauvegarde manuelle protégée') : null,
                'protegee_par' => $protegee ? $auteur->id : null,
                'protegee_le' => $protegee ? now() : null,
                'demandee_par' => $auteur->id,
            ]);
            $this->journal->consigner('sauvegarde', $s->id, $s->ulid, 'sauvegarde_demandee', array_filter(['motif' => $motif, 'protegee' => $protegee ? 'oui' : null]), $auteur);

            return $s;
        });
    }

    /**
     * Crée une sauvegarde (ou exécute une demande en attente). Ne lève pas
     * d'exception pour un échec de sauvegarde : il est enregistré (statut,
     * erreur, journal, alerte) et la sauvegarde est retournée. Seul un verrou
     * occupé est levé (l'opération pourra être retentée).
     */
    public function creer(string $type, ?SauvegardePolitique $politique = null, ?string $motif = null, bool $protegee = false, ?User $auteur = null, ?Sauvegarde $demande = null): Sauvegarde
    {
        try {
            $stockage = new StockageSauvegardes();
            $verrou = $stockage->verrouiller();
        } catch (VerrouOccupeException $e) {
            throw $e;
        } catch (SauvegardeException $e) {
            // Configuration ou stockage inutilisable : l'échec est enregistré
            // (une sauvegarde planifiée ne doit jamais échouer en silence).
            $s = $demande ?? Sauvegarde::create(['type' => $type, 'politique_id' => $politique?->id, 'motif' => $motif, 'statut' => Sauvegarde::EN_COURS, 'demandee_par' => $auteur?->id]);
            $s->forceFill(['statut' => Sauvegarde::ECHEC, 'demarree_le' => now(), 'terminee_le' => now(), 'erreur' => $e->getMessage()])->save();
            $this->journal->consigner('sauvegarde', $s->id, $s->ulid, 'sauvegarde_echec', ['erreur' => $e->getMessage()], $auteur);
            $this->alertes->signaler('echec_sauvegarde', 'Échec de sauvegarde', "La sauvegarde {$s->ulid} a échoué : {$e->getMessage()}");

            return $s->fresh();
        }

        $s = $demande ?? Sauvegarde::create([
            'type' => $type,
            'politique_id' => $politique?->id,
            'motif' => $motif,
            'statut' => Sauvegarde::EN_COURS,
            'protegee' => $protegee,
            'protection_motif' => $protegee ? ($motif ?: 'Sauvegarde manuelle protégée') : null,
            'protegee_par' => $protegee ? $auteur?->id : null,
            'protegee_le' => $protegee ? now() : null,
            'demandee_par' => $auteur?->id,
        ]);
        $s->forceFill(['statut' => Sauvegarde::EN_COURS, 'demarree_le' => now()])->save();
        $debut = hrtime(true);
        $temporaire = null;
        $identifiants = null;

        try {
            $cle = CleSauvegarde::active();
            $connexion = DB::connection();
            $base = (string) $connexion->getDatabaseName();
            MoteurBase::exigerNomBase($base);
            $serveur = MoteurBase::detecter($connexion);
            $outil = MoteurBase::outil('dump', $serveur['famille']);
            $versionOutil = MoteurBase::versionOutil($outil);
            MoteurBase::exigerCompatible($versionOutil, $serveur, 'de sauvegarde');

            $inventaire = $this->inventaireSource($base);
            if ($inventaire['tables_non_innodb'] !== []) {
                throw new SauvegardeException('Sauvegarde cohérente impossible : tables hors InnoDB ('.implode(', ', $inventaire['tables_non_innodb']).').');
            }
            $stockage->exigerEspace($inventaire['taille_estimee'], SauvegardeParametres::courants());

            $identifiants = MoteurBase::fichierIdentifiants($stockage->temporaire(), MoteurBase::compteApplication());
            $temporaire = $stockage->temporaire().'/'.$s->ulid.'.gsk.tmp';
            $ancien = umask(0077);
            $fichier = @fopen($temporaire, 'xb');
            umask($ancien);
            if ($fichier === false) {
                throw new SauvegardeException('Création du fichier temporaire impossible dans le stockage.');
            }

            $archive = new ArchiveChiffree($fichier, $cle);
            $fin = '';
            $commande = array_merge(
                [$outil, '--defaults-extra-file='.$identifiants],
                MoteurBase::optionsDump($serveur['famille'], $inventaire['routines'] > 0, $inventaire['evenements'] > 0),
                [$base]
            );
            try {
                $resultat = ProcessusExterne::executer($commande, null, function (string $bloc) use ($archive, &$fin) {
                    $archive->ecrire($bloc);
                    $fin = substr($fin.$bloc, -512);
                }, (int) config('sauvegardes.delai_processus', 21600));
            } finally {
                @unlink($identifiants);
                $identifiants = null;
            }

            if ($resultat['code'] !== 0) {
                throw new SauvegardeException('L’outil de sauvegarde a échoué (code '.$resultat['code'].') : '.($resultat['erreur'] ?: 'aucun message'));
            }
            if (! str_contains($fin, '-- Dump completed')) {
                throw new SauvegardeException('Dump incomplet : la ligne finale « Dump completed » est absente.');
            }

            $empreinte = $archive->terminer();
            if (! fflush($fichier) || ! fsync($fichier)) {
                throw new SauvegardeException('Écriture sur le disque non confirmée (fsync).');
            }
            fclose($fichier);
            $destination = $stockage->cheminArchive($s->ulid);
            if (! @rename($temporaire, $destination)) {
                throw new SauvegardeException('Finalisation de l’archive impossible (renommage).');
            }
            $temporaire = null;
            @chmod($destination, 0600);

            $duree = (int) ((hrtime(true) - $debut) / 1_000_000);
            $manifeste = ManifesteSauvegarde::signer([
                'identifiant' => $s->ulid,
                'cree_le' => now()->toIso8601String(),
                'type' => $s->type,
                'politique' => $politique?->nom,
                'motif' => $s->motif,
                'application' => ['version' => config('gestok.version'), 'commit' => self::commit()],
                'base' => ['nom' => $base, 'moteur' => $serveur['famille'], 'version' => $serveur['version'], 'texte' => $serveur['texte']],
                'outil' => ['chemin' => basename($outil), 'version' => $versionOutil['version'], 'famille' => $versionOutil['famille']],
                'archive' => [
                    'fichier' => basename($destination),
                    'taille' => $empreinte['taille'],
                    'sha256' => $empreinte['sha256'],
                    'compression' => 'gzip',
                    'chiffrement' => 'xchacha20poly1305-secretstream',
                    'format' => ArchiveChiffree::VERSION,
                ],
                'duree_ms' => $duree,
                'inventaire' => [
                    'taille_donnees' => $inventaire['taille_estimee'],
                    'tables' => $inventaire['tables'],
                    'declencheurs' => $inventaire['declencheurs'],
                    'routines' => $inventaire['routines'],
                    'evenements' => $inventaire['evenements'],
                ],
            ], $cle);
            ManifesteSauvegarde::ecrire($stockage->cheminManifeste($s->ulid), $manifeste);

            $s->forceFill([
                'statut' => Sauvegarde::TERMINEE,
                'fichier' => basename($destination),
                'taille' => $empreinte['taille'],
                'sha256' => $empreinte['sha256'],
                'cle_id' => $cle->identifiant,
                'moteur' => $serveur['famille'],
                'version_serveur' => mb_substr($serveur['texte'], 0, 100),
                'outil' => mb_substr(basename($outil).' '.$versionOutil['version'], 0, 255),
                'base_source' => $base,
                'version_application' => config('gestok.version'),
                'commit' => self::commit(),
                'terminee_le' => now(),
                'duree_ms' => $duree,
                'erreur' => null,
            ])->save();
            $this->journal->consigner('sauvegarde', $s->id, $s->ulid, 'sauvegarde_creee', [
                'type' => $s->type, 'taille' => StockageSauvegardes::lisible($empreinte['taille']), 'sha256' => $empreinte['sha256'],
            ], $auteur);
        } catch (Throwable $e) {
            if (isset($fichier) && is_resource($fichier)) {
                fclose($fichier);
            }
            $message = $e instanceof SauvegardeException ? $e->getMessage() : 'Erreur inattendue : '.ProcessusExterne::nettoyer($e->getMessage());
            $s->forceFill(['statut' => Sauvegarde::ECHEC, 'terminee_le' => now(), 'duree_ms' => (int) ((hrtime(true) - $debut) / 1_000_000), 'erreur' => $message])->save();
            $this->journal->consigner('sauvegarde', $s->id, $s->ulid, 'sauvegarde_echec', ['erreur' => $message], $auteur);
            Log::error('GESTOCK sauvegarde : échec', ['sauvegarde' => $s->ulid, 'erreur' => $message]);
            $this->alertes->signaler('echec_sauvegarde', 'Échec de sauvegarde', "La sauvegarde {$s->ulid} a échoué : {$message}");

            return $s->fresh();
        } finally {
            if ($identifiants !== null) {
                @unlink($identifiants);
            }
            if ($temporaire !== null && is_file($temporaire)) {
                @unlink($temporaire);
            }
            $verrou->liberer();
        }

        // Une sauvegarde n'est fiable qu'après vérification : standard puis complète.
        $this->verification->verifier($s, SauvegardeVerification::STANDARD, $auteur);
        if ($s->fresh()->statut === Sauvegarde::TERMINEE) {
            $this->verification->verifier($s, SauvegardeVerification::COMPLETE, $auteur);
        }

        return $s->fresh();
    }

    /**
     * Inventaire de la base source, dans un instantané cohérent et sur une
     * connexion séparée (ne voit que les données validées, comme le dump).
     */
    private function inventaireSource(string $base): array
    {
        config(['database.connections.'.self::CONNEXION_LECTURE => config('database.connections.'.config('database.default'))]);
        DB::purge(self::CONNEXION_LECTURE);
        $c = DB::connection(self::CONNEXION_LECTURE);
        try {
            $c->unprepared('SET SESSION TRANSACTION ISOLATION LEVEL REPEATABLE READ');
            $c->unprepared('START TRANSACTION WITH CONSISTENT SNAPSHOT');
            $tables = $c->select('SELECT TABLE_NAME AS nom, ENGINE AS moteur, COALESCE(DATA_LENGTH,0) + COALESCE(INDEX_LENGTH,0) AS taille FROM information_schema.TABLES WHERE TABLE_SCHEMA = ? AND TABLE_TYPE = ? ORDER BY TABLE_NAME', [$base, 'BASE TABLE']);
            $comptes = [];
            $nonInnodb = [];
            $taille = 0;
            foreach ($tables as $t) {
                $comptes[$t->nom] = (int) $c->selectOne('SELECT COUNT(*) AS n FROM `'.str_replace('`', '``', $t->nom).'`')->n;
                if (strcasecmp((string) $t->moteur, 'InnoDB') !== 0) {
                    $nonInnodb[] = $t->nom;
                }
                $taille += (int) $t->taille;
            }
            $declencheurs = array_map(fn ($d) => ['nom' => $d->nom, 'table' => $d->table_, 'proprietaire' => $d->definer],
                $c->select('SELECT TRIGGER_NAME AS nom, EVENT_OBJECT_TABLE AS table_, DEFINER AS definer FROM information_schema.TRIGGERS WHERE TRIGGER_SCHEMA = ? ORDER BY TRIGGER_NAME', [$base]));
            $routines = (int) $c->selectOne('SELECT COUNT(*) AS n FROM information_schema.ROUTINES WHERE ROUTINE_SCHEMA = ?', [$base])->n;
            $evenements = (int) $c->selectOne('SELECT COUNT(*) AS n FROM information_schema.EVENTS WHERE EVENT_SCHEMA = ?', [$base])->n;
            $c->unprepared('COMMIT');
        } finally {
            DB::purge(self::CONNEXION_LECTURE);
        }

        return [
            'tables' => $comptes,
            'tables_non_innodb' => $nonInnodb,
            'declencheurs' => $declencheurs,
            'routines' => $routines,
            'evenements' => $evenements,
            // Majorant : l'archive compressée est plus petite que les données.
            'taille_estimee' => $taille,
        ];
    }

    /** Commit déployé : GESTOK_COMMIT, sinon lecture de .git (si présent), sinon inconnu. */
    public static function commit(): ?string
    {
        $configure = (string) config('sauvegardes.commit', '');
        if ($configure !== '') {
            return mb_substr($configure, 0, 64);
        }
        $tete = base_path('.git/HEAD');
        if (! is_file($tete)) {
            return null;
        }
        $contenu = trim((string) @file_get_contents($tete));
        if (preg_match('/^[0-9a-f]{40}$/', $contenu)) {
            return $contenu;
        }
        if (preg_match('#^ref: (refs/[A-Za-z0-9._/-]+)$#', $contenu, $m)) {
            $ref = base_path('.git/'.$m[1]);
            if (is_file($ref)) {
                $sha = trim((string) @file_get_contents($ref));

                return preg_match('/^[0-9a-f]{40}$/', $sha) ? $sha : null;
            }
            $empaquetees = base_path('.git/packed-refs');
            if (is_file($empaquetees) && preg_match('/^([0-9a-f]{40}) '.preg_quote($m[1], '/').'$/m', (string) @file_get_contents($empaquetees), $p)) {
                return $p[1];
            }
        }

        return null;
    }
}
