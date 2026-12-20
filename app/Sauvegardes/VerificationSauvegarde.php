<?php

namespace App\Sauvegardes;

use App\Models\Sauvegarde;
use App\Models\SauvegardeVerification;
use App\Models\User;
use App\Support\ProtectionsBase;
use Throwable;

/**
 * Vérification des sauvegardes.
 *
 * - Standard : fichiers présents, manifeste authentique et cohérent avec le
 *   catalogue, taille et empreinte SHA-256 de l'archive, en-tête (format,
 *   clé).
 * - Complète : standard, puis déchiffrement authentifié et décompression de
 *   TOUT le flux (en mémoire, rien n'est écrit), contrôle de la fin du dump,
 *   du nombre de tables et de la présence des déclencheurs obligatoires.
 *
 * Seule une vérification complète réussie rend une sauvegarde « vérifiée »
 * (exploitable). Une atteinte à l'intégrité la rend « corrompue » ; une
 * erreur de configuration (clé absente, stockage) n'est pas une corruption.
 */
final class VerificationSauvegarde
{
    public function __construct(
        private readonly JournalSauvegardes $journal,
        private readonly AlertesSauvegardes $alertes,
    ) {
    }

    /** Vérification demandée depuis l'interface : exécutée par le processus technique. */
    public function demander(Sauvegarde $s, string $niveau, User $auteur): SauvegardeVerification
    {
        $v = SauvegardeVerification::create(['sauvegarde_id' => $s->id, 'niveau' => $niveau, 'statut' => SauvegardeVerification::DEMANDEE, 'demandee_par' => $auteur->id]);
        $this->journal->consigner('sauvegarde', $s->id, $s->ulid, 'verification_demandee', ['niveau' => $niveau], $auteur);

        return $v;
    }

    public function verifier(Sauvegarde $s, string $niveau, ?User $auteur = null, ?SauvegardeVerification $v = null): SauvegardeVerification
    {
        $v ??= SauvegardeVerification::create(['sauvegarde_id' => $s->id, 'niveau' => $niveau, 'statut' => SauvegardeVerification::EN_COURS, 'demandee_par' => $auteur?->id]);
        $v->forceFill(['statut' => SauvegardeVerification::EN_COURS, 'demarree_le' => now()])->save();
        $debut = hrtime(true);
        $controles = [];

        try {
            if (in_array($s->statut, [Sauvegarde::EN_ATTENTE, Sauvegarde::EN_COURS, Sauvegarde::ECHEC, Sauvegarde::SUPPRIMEE], true)) {
                throw new SauvegardeException('Cette sauvegarde n’a pas d’archive à vérifier (statut : '.$s->libelleStatut().').');
            }
            $stockage = new StockageSauvegardes();
            $manifeste = $this->standard($s, $stockage, $controles);
            if ($niveau === SauvegardeVerification::COMPLETE) {
                $this->complete($stockage->cheminArchive($s->ulid), $manifeste, $controles);
            }

            $v->forceFill(['statut' => SauvegardeVerification::REUSSIE, 'details' => ['controles' => $controles]])->save();
            $maj = $niveau === SauvegardeVerification::COMPLETE
                ? ['verifiee_standard_le' => now(), 'verifiee_complete_le' => now(), 'statut' => Sauvegarde::VERIFIEE]
                : ['verifiee_standard_le' => now()];
            if ($niveau === SauvegardeVerification::STANDARD && in_array($s->statut, [Sauvegarde::CORROMPUE], true)) {
                $maj['statut'] = Sauvegarde::TERMINEE; // intégrité retrouvée : la vérification complète reste à refaire
            }
            $s->forceFill($maj)->save();
            $this->journal->consigner('sauvegarde', $s->id, $s->ulid, 'verification_reussie', ['niveau' => $niveau], $auteur);
        } catch (Throwable $e) {
            $integrite = $e instanceof IntegriteException;
            $message = $e instanceof SauvegardeException ? $e->getMessage() : 'Erreur inattendue : '.ProcessusExterne::nettoyer($e->getMessage());
            $controles[] = ['controle' => 'Résultat', 'conforme' => false, 'detail' => $message];
            $v->forceFill(['statut' => SauvegardeVerification::ECHEC, 'details' => ['controles' => $controles, 'integrite' => $integrite]])->save();
            if ($integrite) {
                $s->forceFill(['statut' => Sauvegarde::CORROMPUE, 'erreur' => $message])->save();
            }
            $this->journal->consigner('sauvegarde', $s->id, $s->ulid, 'verification_echec', ['niveau' => $niveau, 'erreur' => $message], $auteur);
            $this->alertes->signaler('echec_verification', 'Échec de vérification de sauvegarde', "Vérification {$niveau} de {$s->ulid} : {$message}");
        } finally {
            $v->forceFill(['terminee_le' => now(), 'duree_ms' => (int) ((hrtime(true) - $debut) / 1_000_000)])->save();
        }

        return $v->fresh();
    }

    /** @return array manifeste authentique */
    private function standard(Sauvegarde $s, StockageSauvegardes $stockage, array &$controles): array
    {
        $archive = $stockage->cheminArchive($s->ulid);
        $cheminManifeste = $stockage->cheminManifeste($s->ulid);
        clearstatcache();
        if (! is_file($archive) || ! is_file($cheminManifeste)) {
            throw new IntegriteException('Archive ou manifeste absent du stockage.');
        }
        $controles[] = ['controle' => 'Présence de l’archive et du manifeste', 'conforme' => true];

        $manifeste = ManifesteSauvegarde::lire($cheminManifeste);
        if (! ManifesteSauvegarde::authentique($manifeste)) {
            throw new IntegriteException('Manifeste altéré : son authentification ne correspond pas.');
        }
        $controles[] = ['controle' => 'Authentification du manifeste', 'conforme' => true];

        if (($manifeste['identifiant'] ?? null) !== $s->ulid
            || ($s->sha256 !== null && ($manifeste['archive']['sha256'] ?? null) !== $s->sha256)
            || ($s->taille !== null && (int) ($manifeste['archive']['taille'] ?? -1) !== (int) $s->taille)) {
            throw new IntegriteException('Manifeste incohérent avec le catalogue (identifiant, taille ou empreinte).');
        }
        $controles[] = ['controle' => 'Cohérence manifeste / catalogue', 'conforme' => true];

        $taille = filesize($archive);
        if ($taille !== (int) ($manifeste['archive']['taille'] ?? -1)) {
            throw new IntegriteException("Taille de l'archive incorrecte ({$taille} octets au lieu de {$manifeste['archive']['taille']}).");
        }
        $controles[] = ['controle' => 'Taille de l’archive', 'conforme' => true, 'detail' => StockageSauvegardes::lisible($taille)];

        $sha = hash_file('sha256', $archive);
        if (! hash_equals((string) ($manifeste['archive']['sha256'] ?? ''), (string) $sha)) {
            throw new IntegriteException('Empreinte SHA-256 incorrecte : l’archive a été modifiée ou est incomplète.');
        }
        $controles[] = ['controle' => 'Empreinte SHA-256', 'conforme' => true, 'detail' => $sha];

        $entete = ArchiveChiffree::lireEntete($archive);
        if ($entete['cle_id'] !== ($manifeste['cle_id'] ?? null)) {
            throw new IntegriteException('En-tête de l’archive incohérent avec le manifeste (clé).');
        }
        $controles[] = ['controle' => 'En-tête de l’archive', 'conforme' => true, 'detail' => 'format '.$entete['version'].', clé '.$entete['cle_id']];

        return $manifeste;
    }

    private function complete(string $archive, array $manifeste, array &$controles): void
    {
        $octets = 0;
        $fin = '';
        $reste = '';
        $tables = 0;
        $declencheurs = [];
        foreach (ArchiveChiffree::lire($archive) as $bloc) {
            $octets += strlen($bloc);
            $fin = substr($fin.$bloc, -512);
            $lignes = explode("\n", $reste.$bloc);
            $reste = array_pop($lignes);
            foreach ($lignes as $ligne) {
                self::analyserLigne($ligne, $tables, $declencheurs);
            }
        }
        self::analyserLigne($reste, $tables, $declencheurs);
        $controles[] = ['controle' => 'Déchiffrement authentifié et décompression', 'conforme' => true, 'detail' => StockageSauvegardes::lisible($octets).' de SQL'];

        if (! str_contains($fin, '-- Dump completed')) {
            throw new IntegriteException('Le dump déchiffré est incomplet (fin absente).');
        }
        $controles[] = ['controle' => 'Fin du dump', 'conforme' => true];

        $attendues = count((array) ($manifeste['inventaire']['tables'] ?? []));
        if ($tables !== $attendues) {
            throw new IntegriteException("Nombre de tables incohérent : {$tables} dans le dump, {$attendues} dans le manifeste.");
        }
        $controles[] = ['controle' => 'Tables', 'conforme' => true, 'detail' => "{$tables} tables"];

        $requis = array_values(array_intersect(array_keys(ProtectionsBase::DEFINITIONS), array_column((array) ($manifeste['inventaire']['declencheurs'] ?? []), 'nom')));
        $manquants = array_values(array_diff($requis, $declencheurs));
        if ($manquants !== []) {
            throw new IntegriteException('Déclencheurs absents du dump : '.implode(', ', $manquants).'.');
        }
        $controles[] = ['controle' => 'Déclencheurs', 'conforme' => true, 'detail' => count($declencheurs).' présents'];
    }

    private static function analyserLigne(string $ligne, int &$tables, array &$declencheurs): void
    {
        if (str_starts_with($ligne, 'CREATE TABLE `')) {
            $tables++;
        } elseif (str_contains($ligne, 'TRIGGER') && preg_match('/\bTRIGGER\s+`?([A-Za-z0-9_]+)`?\s+(BEFORE|AFTER)\b/i', $ligne, $m)) {
            $declencheurs[] = $m[1];
        }
    }
}
