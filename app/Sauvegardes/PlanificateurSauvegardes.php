<?php

namespace App\Sauvegardes;

use App\Models\Restauration;
use App\Models\RestaurationDemande;
use App\Models\Sauvegarde;
use App\Models\SauvegardeParametres;
use App\Models\SauvegardePolitique;
use App\Models\SauvegardeVerification;
use Throwable;

/**
 * Passage du planificateur (gestok:sauvegarde:planificateur, chaque minute
 * via le Scheduler de Laravel ; le cron « schedule:run » doit être installé
 * sur le serveur). À chaque passage :
 * 1. enregistre son passage (détection d'un planificateur inactif) et
 *    clôt les opérations interrompues (processus arrêté) ;
 * 2. exécute les sauvegardes manuelles demandées depuis l'interface ;
 * 3. exécute les politiques arrivées à échéance (une seule fois en cas de retard) ;
 * 4. exécute les vérifications demandées ;
 * 5. exécute les restaurations approuvées ;
 * 6. applique la rétention après une sauvegarde automatique réussie ;
 * 7. contrôle l'espace disque.
 * Une opération en cours (verrou) reporte le reste au passage suivant.
 */
final class PlanificateurSauvegardes
{
    public function __construct(
        private readonly GestionnaireSauvegardes $gestionnaire,
        private readonly VerificationSauvegarde $verification,
        private readonly RestaurationBase $restauration,
        private readonly RetentionSauvegardes $retention,
        private readonly AlertesSauvegardes $alertes,
        private readonly JournalSauvegardes $journal,
    ) {
    }

    /** @return list<string> journal lisible du passage */
    public function passer(): array
    {
        $journal = [];
        $parametres = SauvegardeParametres::courants();
        $parametres->forceFill(['dernier_passage_planificateur_le' => now()])->save();

        try {
            $this->reprendreInterrompues($journal);

            foreach (Sauvegarde::where('statut', Sauvegarde::EN_ATTENTE)->orderBy('id')->get() as $s) {
                $s = $this->gestionnaire->creer($s->type, null, $s->motif, $s->protegee, $s->demandeur, $s);
                $journal[] = "Sauvegarde manuelle {$s->ulid} : {$s->libelleStatut()}";
            }

            foreach (SauvegardePolitique::where('active', true)->get() as $p) {
                if ($p->prochaine_execution_le === null) {
                    $p->forceFill(['prochaine_execution_le' => PlanificationSauvegardes::prochaine($p, now())])->save();

                    continue;
                }
                if ($p->prochaine_execution_le->gt(now())) {
                    continue;
                }
                $s = $this->gestionnaire->creer(Sauvegarde::AUTOMATIQUE, $p);
                $p->forceFill(['derniere_execution_le' => now(), 'prochaine_execution_le' => PlanificationSauvegardes::prochaine($p, now())])->save();
                $journal[] = "Politique « {$p->nom} » : sauvegarde {$s->ulid} {$s->libelleStatut()}";
                if ($s->statut === Sauvegarde::VERIFIEE) {
                    foreach ($this->retention->purger(true) as $c) {
                        $journal[] = "Purge : {$c['sauvegarde']->ulid} ({$c['raison']})";
                    }
                }
            }

            foreach (SauvegardeVerification::where('statut', SauvegardeVerification::DEMANDEE)->orderBy('id')->get() as $v) {
                $v = $this->verification->verifier($v->sauvegarde, $v->niveau, null, $v);
                $journal[] = "Vérification {$v->niveau} de {$v->sauvegarde->ulid} : {$v->statut}";
            }

            foreach (RestaurationDemande::where('statut', RestaurationDemande::APPROUVEE)->orderBy('id')->get() as $d) {
                $r = $this->restauration->executerDemande($d);
                $journal[] = "Restauration {$d->base_cible} : {$r->libelleStatut()}";
            }
        } catch (VerrouOccupeException $e) {
            $journal[] = 'Opération en cours : la suite est reportée au passage suivant.';
        }

        $this->controlerEspace($parametres, $journal);

        return $journal;
    }

    /**
     * Opérations restées « en cours » après l'arrêt brutal de leur processus :
     * uniquement si le verrou est libre (aucune opération réellement en cours)
     * et après un délai de garde. Passées en échec, journalisées, signalées.
     * Aucune base n'est supprimée ici (une base cible créée reste à examiner).
     */
    private function reprendreInterrompues(array &$journal): void
    {
        try {
            $stockage = new StockageSauvegardes();
            $verrou = $stockage->verrouiller();
        } catch (VerrouOccupeException $e) {
            throw $e;
        } catch (SauvegardeException) {
            return; // Configuration invalide : signalée par le contrôle de l'espace.
        }
        try {
            $nettoyes = $stockage->nettoyerTemporaires();
            if ($nettoyes > 0) {
                $journal[] = "Fichiers temporaires abandonnés supprimés : {$nettoyes}.";
            }
            $limite = now()->subMinutes(5);
            $motif = 'Opération interrompue (arrêt du processus) : clôturée par le planificateur.';
            foreach (Sauvegarde::where('statut', Sauvegarde::EN_COURS)->where('updated_at', '<', $limite)->get() as $s) {
                $s->forceFill(['statut' => Sauvegarde::ECHEC, 'terminee_le' => now(), 'erreur' => $motif])->save();
                $this->journal->consigner('sauvegarde', $s->id, $s->ulid, 'sauvegarde_echec', ['erreur' => $motif]);
                $this->alertes->signaler('echec_sauvegarde', 'Sauvegarde interrompue', "La sauvegarde {$s->ulid} a été interrompue.");
                $journal[] = "Sauvegarde {$s->ulid} interrompue : passée en échec.";
            }
            foreach (Restauration::where('statut', Restauration::EN_COURS)->where('updated_at', '<', $limite)->get() as $r) {
                $erreur = $motif.($r->base_creee ? " La base {$r->base_cible} a été créée : à examiner, puis à supprimer par l’administrateur." : '');
                $r->forceFill(['statut' => Restauration::ECHEC, 'terminee_le' => now(), 'erreur' => $erreur])->save();
                $this->journal->consigner('restauration', $r->id, $r->base_cible, 'restauration_echec', ['erreur' => $erreur]);
                $this->alertes->signaler('echec_restauration', 'Restauration interrompue', "Restauration vers {$r->base_cible} interrompue.");
                $journal[] = "Restauration {$r->base_cible} interrompue : passée en échec.";
            }
            RestaurationDemande::where('statut', RestaurationDemande::EN_COURS)->where('updated_at', '<', $limite)
                ->whereDoesntHave('restaurations', fn ($q) => $q->where('statut', Restauration::EN_COURS))
                ->get()->each(fn ($d) => $d->forceFill(['statut' => RestaurationDemande::ECHEC])->save());
            // Vérification : sans verrou (lecture seule) ; délai de garde égal à la durée maximale d'un traitement.
            $limiteVerification = now()->subSeconds((int) config('sauvegardes.delai_processus', 21600));
            SauvegardeVerification::where('statut', SauvegardeVerification::EN_COURS)->where('updated_at', '<', $limiteVerification)
                ->get()->each(fn ($v) => $v->forceFill(['statut' => SauvegardeVerification::ECHEC, 'terminee_le' => now(),
                    'details' => ['controles' => [['controle' => 'Résultat', 'conforme' => false, 'detail' => $motif]]]])->save());
        } finally {
            $verrou->liberer();
        }
    }

    private function controlerEspace(SauvegardeParametres $p, array &$journal): void
    {
        try {
            $espace = (new StockageSauvegardes())->espace();
        } catch (Throwable $e) {
            $this->alertes->signaler('configuration', 'Configuration des sauvegardes', $e->getMessage());
            $journal[] = 'Configuration : '.$e->getMessage();

            return;
        }
        $pourcent = $espace['total'] > 0 ? 100 * $espace['libre'] / $espace['total'] : 0;
        if ($espace['libre'] < $p->seuil_alerte_mo * 1048576 || $pourcent < $p->seuil_alerte_pourcent) {
            $message = 'Espace disque faible : '.StockageSauvegardes::lisible($espace['libre']).' libres ('.number_format($pourcent, 1, ',', ' ').' %).';
            $this->alertes->signaler('espace_disque', 'Espace disque insuffisant', $message);
            $journal[] = $message;
        }
    }
}
