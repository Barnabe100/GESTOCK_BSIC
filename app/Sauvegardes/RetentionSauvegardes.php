<?php

namespace App\Sauvegardes;

use App\Models\Sauvegarde;
use App\Models\SauvegardeParametres;
use App\Models\SauvegardePolitique;
use App\Models\User;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

/**
 * Rétention et suppression des sauvegardes.
 *
 * Purge (simulation par défaut) :
 * - sauvegardes automatiques d'une politique : on conserve les plus récentes
 *   de chaque jour (N quotidiennes), de chaque semaine ISO (N hebdomadaires)
 *   et de chaque mois (N mensuelles) ; au-delà de la durée maximale
 *   éventuelle, elles sont candidates même si elles figurent dans ces
 *   ensembles ;
 * - sauvegardes manuelles non protégées : candidates au-delà de la durée de
 *   conservation des sauvegardes manuelles ;
 * - JAMAIS supprimées : sauvegardes protégées, en usage (restauration en
 *   attente, approuvée ou en cours), non vérifiées (statut autre que
 *   « vérifiée »), et toute sauvegarde dont la suppression ferait passer le
 *   nombre de sauvegardes exploitables sous le minimum.
 *
 * Toute suppression (purge ou manuelle) est tracée.
 */
final class RetentionSauvegardes
{
    public function __construct(private readonly JournalSauvegardes $journal)
    {
    }

    /** @return list<array{sauvegarde: Sauvegarde, raison: string}> */
    public function candidats(): array
    {
        $parametres = SauvegardeParametres::courants();
        $candidats = [];

        foreach (SauvegardePolitique::all() as $politique) {
            $liste = Sauvegarde::where('politique_id', $politique->id)->where('statut', Sauvegarde::VERIFIEE)->orderByDesc('terminee_le')->orderByDesc('id')->get();
            $conservees = $this->conserveesParPolitique($liste, $politique);
            foreach ($liste as $s) {
                $tropAncienne = $politique->duree_max_jours !== null && $s->terminee_le !== null && $s->terminee_le->lt(now()->subDays($politique->duree_max_jours));
                if (! isset($conservees[$s->id]) || $tropAncienne) {
                    $candidats[] = ['sauvegarde' => $s, 'raison' => $tropAncienne
                        ? "au-delà de la durée maximale ({$politique->duree_max_jours} jours) de la politique « {$politique->nom} »"
                        : "hors des sauvegardes conservées par la politique « {$politique->nom} »"];
                }
            }
        }

        // Sauvegardes manuelles non protégées (et automatiques orphelines d'une politique supprimée).
        $limite = now()->subDays(max(1, $parametres->conservation_manuelles_jours));
        Sauvegarde::where('statut', Sauvegarde::VERIFIEE)->whereNull('politique_id')->where('terminee_le', '<', $limite)
            ->orderBy('terminee_le')->get()
            ->each(function (Sauvegarde $s) use (&$candidats, $parametres) {
                $candidats[] = ['sauvegarde' => $s, 'raison' => "sauvegarde manuelle de plus de {$parametres->conservation_manuelles_jours} jours"];
            });

        // Exclusions absolues, puis respect du minimum (les plus anciennes partent en premier).
        $candidats = array_values(array_filter($candidats, fn ($c) => ! $c['sauvegarde']->protegee && ! $c['sauvegarde']->estEnUsage()));
        usort($candidats, fn ($a, $b) => $a['sauvegarde']->terminee_le <=> $b['sauvegarde']->terminee_le);
        $exploitables = $this->exploitables();
        $retenus = [];
        foreach ($candidats as $c) {
            if (isset($retenus[$c['sauvegarde']->id])) {
                continue;
            }
            if ($exploitables - 1 < $parametres->minimum_verifiees) {
                break;
            }
            $retenus[$c['sauvegarde']->id] = $c;
            $exploitables--;
        }

        return array_values($retenus);
    }

    /** @return list<array{sauvegarde: Sauvegarde, raison: string}> purge effective (ou simulation) */
    public function purger(bool $appliquer, ?User $auteur = null): array
    {
        if (! $appliquer) {
            return $this->candidats();
        }
        $stockage = new StockageSauvegardes();
        $verrou = $stockage->verrouiller();
        try {
            $supprimes = [];
            foreach ($this->candidats() as $c) {
                $this->effacer($stockage, $c['sauvegarde'], 'Purge : '.$c['raison'], 'purge', $auteur);
                $supprimes[] = $c;
            }

            return $supprimes;
        } finally {
            $verrou->liberer();
        }
    }

    /** Suppression manuelle (motif obligatoire), soumise aux mêmes protections. */
    public function supprimer(Sauvegarde $s, string $motif, User $auteur): void
    {
        $motif = trim($motif);
        if ($motif === '') {
            throw new SauvegardeException('Le motif de la suppression est obligatoire.');
        }
        if ($s->statut === Sauvegarde::SUPPRIMEE) {
            throw new SauvegardeException('Cette sauvegarde est déjà supprimée.');
        }
        if ($s->protegee) {
            throw new SauvegardeException('Sauvegarde protégée : retirer d’abord sa protection (motif obligatoire).');
        }
        if ($s->estEnUsage()) {
            throw new SauvegardeException('Sauvegarde utilisée par une restauration en attente, approuvée ou en cours.');
        }
        if ($s->statut === Sauvegarde::VERIFIEE && $this->exploitables() - 1 < SauvegardeParametres::courants()->minimum_verifiees) {
            throw new SauvegardeException('Suppression refusée : le nombre minimal de sauvegardes exploitables ne serait plus respecté.');
        }
        $stockage = new StockageSauvegardes();
        $verrou = $stockage->verrouiller();
        try {
            $this->effacer($stockage, $s, $motif, 'suppression', $auteur);
        } finally {
            $verrou->liberer();
        }
    }

    public function proteger(Sauvegarde $s, bool $proteger, string $motif, User $auteur): void
    {
        $motif = trim($motif);
        if ($motif === '') {
            throw new SauvegardeException('Le motif est obligatoire.');
        }
        DB::transaction(function () use ($s, $proteger, $motif, $auteur) {
            $s->forceFill($proteger
                ? ['protegee' => true, 'protection_motif' => $motif, 'protegee_par' => $auteur->id, 'protegee_le' => now()]
                : ['protegee' => false, 'protection_motif' => null, 'protegee_par' => null, 'protegee_le' => null])->save();
            $this->journal->consigner('sauvegarde', $s->id, $s->ulid, $proteger ? 'protection' : 'deprotection', ['motif' => $motif], $auteur);
        });
    }

    /** Sauvegardes exploitables : vérifiées et présentes dans le stockage. */
    public function exploitables(): int
    {
        return Sauvegarde::where('statut', Sauvegarde::VERIFIEE)->count();
    }

    private function effacer(StockageSauvegardes $stockage, Sauvegarde $s, string $motif, string $action, ?User $auteur): void
    {
        foreach ([$stockage->cheminArchive($s->ulid), $stockage->cheminManifeste($s->ulid)] as $f) {
            if (is_file($f) && ! @unlink($f)) {
                throw new SauvegardeException('Suppression du fichier impossible : '.basename($f));
            }
        }
        $s->forceFill(['statut' => Sauvegarde::SUPPRIMEE, 'supprimee_le' => now(), 'suppression_motif' => $motif, 'supprimee_par' => $auteur?->id])->save();
        $this->journal->consigner('sauvegarde', $s->id, $s->ulid, $action, ['motif' => $motif, 'taille' => StockageSauvegardes::lisible((int) $s->taille)], $auteur);
    }

    /** @return array<int, true> identifiants conservés par les règles jour / semaine / mois */
    private function conserveesParPolitique(Collection $liste, SauvegardePolitique $p): array
    {
        $conservees = [];
        foreach ([
            [$p->conserver_quotidiennes, 'Y-m-d'],
            [$p->conserver_hebdomadaires, 'o-W'],
            [$p->conserver_mensuelles, 'Y-m'],
        ] as [$nombre, $format]) {
            $periodes = [];
            foreach ($liste as $s) {
                if (count($periodes) >= $nombre) {
                    break;
                }
                $cle = ($s->terminee_le ?? $s->created_at)->format($format);
                if (! isset($periodes[$cle])) {
                    $periodes[$cle] = true;
                    $conservees[$s->id] = true;
                }
            }
        }

        return $conservees;
    }
}
