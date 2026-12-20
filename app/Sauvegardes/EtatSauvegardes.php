<?php

namespace App\Sauvegardes;

use App\Models\RestaurationDemande;
use App\Models\Sauvegarde;
use App\Models\SauvegardeParametres;
use App\Models\SauvegardePolitique;
use Illuminate\Support\Facades\DB;
use Throwable;

/**
 * État de santé du module de sauvegarde (tableau de bord, alertes).
 *
 * Lecture seule : aucun export, aucune écriture, aucune connexion autre que
 * celle de l'application (lecture de la version du moteur seulement).
 */
final class EtatSauvegardes
{
    public const DANGER = 'danger';
    public const ATTENTION = 'warning';
    public const INFO = 'info';

    /** @return array{alertes: list<array{niveau: string, titre: string, message: string}>, indicateurs: array} */
    public function evaluer(): array
    {
        $alertes = [];
        $ajouter = function (string $niveau, string $titre, string $message) use (&$alertes) {
            $alertes[] = compact('niveau', 'titre', 'message');
        };
        $parametres = SauvegardeParametres::courants();
        $indicateurs = ['espace' => null, 'stockage' => null, 'moteur' => null, 'outil' => null];

        // Configuration technique.
        try {
            $indicateurs['stockage'] = StockageSauvegardes::valider(config('sauvegardes.chemin'));
            $espace = (new StockageSauvegardes())->espace();
            $indicateurs['espace'] = $espace + ['pourcent' => $espace['total'] > 0 ? round(100 * $espace['libre'] / $espace['total'], 1) : 0.0];
            if ($espace['libre'] < $parametres->seuil_alerte_mo * 1048576 || $indicateurs['espace']['pourcent'] < $parametres->seuil_alerte_pourcent) {
                $ajouter(self::DANGER, 'Espace disque insuffisant', StockageSauvegardes::lisible($espace['libre']).' libres ('.number_format($indicateurs['espace']['pourcent'], 1, ',', ' ').' %), sous les seuils d’alerte.');
            }
        } catch (Throwable $e) {
            $ajouter(self::DANGER, 'Stockage des sauvegardes', $this->message($e));
        }
        try {
            CleSauvegarde::active();
        } catch (Throwable $e) {
            $ajouter(self::DANGER, 'Clé de chiffrement', $this->message($e));
        }
        try {
            $moteur = MoteurBase::detecter(DB::connection());
            $indicateurs['moteur'] = $moteur['texte'];
            $chemin = MoteurBase::outil('dump', $moteur['famille']);
            $outil = MoteurBase::versionOutil($chemin);
            MoteurBase::exigerCompatible($outil, $moteur, 'd’export');
            $indicateurs['outil'] = basename($chemin).' '.$outil['version'];
        } catch (Throwable $e) {
            $ajouter(self::DANGER, 'Outil d’export', $this->message($e));
        }
        try {
            MoteurBase::compteRestauration();
        } catch (Throwable $e) {
            $ajouter(self::ATTENTION, 'Compte technique de restauration', $this->message($e).' Les restaurations sont impossibles tant qu’il n’est pas configuré.');
        }

        // Planificateur (cron de Laravel).
        $passage = $parametres->dernier_passage_planificateur_le;
        $minutes = (int) config('sauvegardes.alerte_planificateur_minutes', 10);
        $indicateurs['planificateur'] = $passage;
        if ($passage === null || $passage->lt(now()->subMinutes($minutes))) {
            $ajouter(self::DANGER, 'Planificateur inactif', $passage === null
                ? 'Le planificateur n’a jamais tourné : la tâche cron « php artisan schedule:run » doit être installée. Aucune sauvegarde automatique ni demande de l’interface n’est exécutée.'
                : 'Dernier passage le '.$passage->format('d-m-Y H:i').' : vérifier la tâche cron « php artisan schedule:run ».');
        }

        // Sauvegardes.
        $derniere = Sauvegarde::where('statut', Sauvegarde::VERIFIEE)->latest('terminee_le')->first();
        $indicateurs['derniere'] = $derniere;
        if ($derniere === null) {
            $ajouter(self::DANGER, 'Aucune sauvegarde vérifiée', 'Aucune sauvegarde exploitable n’existe.');
        }
        $echec = Sauvegarde::where('statut', Sauvegarde::ECHEC)->latest('id')->first();
        if ($echec !== null && ($derniere === null || $echec->demarree_le?->gt($derniere->terminee_le))) {
            $ajouter(self::DANGER, 'Dernière sauvegarde en échec', 'Sauvegarde du '.$echec->demarree_le?->format('d-m-Y H:i').' : '.$echec->erreur);
        }
        $corrompues = Sauvegarde::where('statut', Sauvegarde::CORROMPUE)->count();
        if ($corrompues > 0) {
            $ajouter(self::DANGER, 'Sauvegardes corrompues', "{$corrompues} sauvegarde(s) ont échoué au contrôle d’intégrité.");
        }
        $absentes = Sauvegarde::where('statut', Sauvegarde::ABSENTE)->count();
        if ($absentes > 0) {
            $ajouter(self::ATTENTION, 'Archives absentes', "{$absentes} sauvegarde(s) du catalogue n’ont plus d’archive dans le stockage.");
        }
        $exploitables = Sauvegarde::where('statut', Sauvegarde::VERIFIEE)->count();
        $indicateurs['exploitables'] = $exploitables;
        if ($exploitables < $parametres->minimum_verifiees) {
            $ajouter(self::ATTENTION, 'Nombre minimal non atteint', "{$exploitables} sauvegarde(s) vérifiée(s) pour un minimum de {$parametres->minimum_verifiees}.");
        }
        foreach (SauvegardePolitique::where('active', true)->get() as $p) {
            if ($p->prochaine_execution_le !== null && $p->prochaine_execution_le->lt(now()->subHour())) {
                $ajouter(self::ATTENTION, 'Politique en retard', "« {$p->nom} » : échéance du ".$p->prochaine_execution_le->format('d-m-Y H:i').' non exécutée.');
            }
        }
        if (SauvegardePolitique::where('active', true)->doesntExist()) {
            $ajouter(self::ATTENTION, 'Aucune politique active', 'Aucune sauvegarde automatique n’est planifiée.');
        }
        $enAttente = RestaurationDemande::where('statut', RestaurationDemande::EN_ATTENTE)->count();
        if ($enAttente > 0) {
            $ajouter(self::INFO, 'Restaurations à décider', "{$enAttente} demande(s) de restauration en attente d’approbation.");
        }
        $indicateurs['en_cours'] = Sauvegarde::whereIn('statut', [Sauvegarde::EN_ATTENTE, Sauvegarde::EN_COURS])->count();

        return ['alertes' => $alertes, 'indicateurs' => $indicateurs];
    }

    private function message(Throwable $e): string
    {
        return $e instanceof SauvegardeException ? $e->getMessage() : ProcessusExterne::nettoyer($e->getMessage());
    }
}
