<?php

namespace App\Sauvegardes;

use App\Models\Sauvegarde;
use App\Models\User;
use Throwable;

/**
 * Inventaire du stockage : rapproche le catalogue des manifestes présents
 * sur le disque (les manifestes authentifiés font foi).
 *
 * - archive présente mais inconnue du catalogue (catalogue perdu ou restauré
 *   à un état antérieur, archive remise en place par l'administrateur) :
 *   ajoutée au catalogue, PROTÉGÉE par prudence (protection à confirmer) et
 *   à vérifier de nouveau ;
 * - sauvegarde du catalogue dont l'archive a disparu : marquée « absente »
 *   (elle a pu être déplacée manuellement vers un autre support) ;
 * - sauvegarde « absente » dont l'archive est revenue : à vérifier de nouveau ;
 * - manifeste non authentique : ignoré et signalé.
 *
 * Simulation par défaut : rien n'est écrit sans --appliquer.
 */
final class InventaireSauvegardes
{
    public function __construct(private readonly JournalSauvegardes $journal)
    {
    }

    /** @return array{ajouts: list<array>, absentes: list<Sauvegarde>, retrouvees: list<Sauvegarde>, ignores: list<array>} */
    public function analyser(): array
    {
        $stockage = new StockageSauvegardes();
        $resultat = ['ajouts' => [], 'absentes' => [], 'retrouvees' => [], 'ignores' => []];
        $presents = [];

        foreach (glob($stockage->archives().'/*.manifeste.json') ?: [] as $chemin) {
            $ulid = substr(basename($chemin), 0, -strlen('.manifeste.json'));
            try {
                $stockage->exigerUlid($ulid);
                $manifeste = ManifesteSauvegarde::lire($chemin);
                if (! ManifesteSauvegarde::authentique($manifeste) || ($manifeste['identifiant'] ?? null) !== $ulid) {
                    throw new IntegriteException('manifeste non authentique');
                }
                if (! is_file($stockage->cheminArchive($ulid))) {
                    throw new IntegriteException('archive absente pour ce manifeste');
                }
            } catch (Throwable $e) {
                $resultat['ignores'][] = ['fichier' => basename($chemin), 'raison' => $e->getMessage()];

                continue;
            }
            $presents[$ulid] = true;
            $existante = Sauvegarde::where('ulid', $ulid)->first();
            if ($existante === null) {
                $resultat['ajouts'][] = $manifeste;
            } elseif ($existante->statut === Sauvegarde::ABSENTE) {
                $resultat['retrouvees'][] = $existante;
            }
        }

        foreach (Sauvegarde::whereIn('statut', [Sauvegarde::TERMINEE, Sauvegarde::VERIFIEE, Sauvegarde::CORROMPUE])->get() as $s) {
            if (! isset($presents[$s->ulid]) && ! is_file($stockage->cheminArchive($s->ulid))) {
                $resultat['absentes'][] = $s;
            }
        }

        return $resultat;
    }

    public function appliquer(?User $auteur = null): array
    {
        $r = $this->analyser();
        foreach ($r['ajouts'] as $m) {
            $s = new Sauvegarde();
            $s->forceFill([
                'ulid' => $m['identifiant'],
                'type' => in_array($m['type'] ?? null, [Sauvegarde::MANUELLE, Sauvegarde::AUTOMATIQUE], true) ? $m['type'] : Sauvegarde::MANUELLE,
                'motif' => $m['motif'] ?? null,
                'statut' => Sauvegarde::TERMINEE,
                'protegee' => true,
                'protection_motif' => 'Reconstituée par l’inventaire : protection à confirmer',
                'protegee_le' => now(),
                'fichier' => $m['archive']['fichier'] ?? null,
                'taille' => $m['archive']['taille'] ?? null,
                'sha256' => $m['archive']['sha256'] ?? null,
                'cle_id' => $m['cle_id'] ?? null,
                'moteur' => $m['base']['moteur'] ?? null,
                'version_serveur' => mb_substr((string) ($m['base']['texte'] ?? ''), 0, 100),
                'outil' => mb_substr(trim(($m['outil']['chemin'] ?? '').' '.($m['outil']['version'] ?? '')), 0, 255),
                'base_source' => $m['base']['nom'] ?? null,
                'version_application' => $m['application']['version'] ?? null,
                'commit' => $m['application']['commit'] ?? null,
                'terminee_le' => isset($m['cree_le']) ? \Illuminate\Support\Carbon::parse($m['cree_le']) : now(),
                'duree_ms' => $m['duree_ms'] ?? null,
            ])->save();
            $this->journal->consigner('sauvegarde', $s->id, $s->ulid, 'inventaire', ['operation' => 'ajout au catalogue (à vérifier, protégée)'], $auteur);
        }
        foreach ($r['absentes'] as $s) {
            $s->forceFill(['statut' => Sauvegarde::ABSENTE])->save();
            $this->journal->consigner('sauvegarde', $s->id, $s->ulid, 'inventaire', ['operation' => 'archive absente du stockage'], $auteur);
        }
        foreach ($r['retrouvees'] as $s) {
            $s->forceFill(['statut' => Sauvegarde::TERMINEE, 'verifiee_complete_le' => null])->save();
            $this->journal->consigner('sauvegarde', $s->id, $s->ulid, 'inventaire', ['operation' => 'archive retrouvée (à vérifier)'], $auteur);
        }

        return $r;
    }
}
