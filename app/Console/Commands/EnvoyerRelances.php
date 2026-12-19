<?php

namespace App\Console\Commands;

use App\Demandes\JournalDemandes;
use App\Models\Demande;
use App\Models\HistoriqueDemande;
use App\Notifications\Notificateur;
use App\TableauxDeBord\DelaisDemandes;
use App\TableauxDeBord\JoursOuvres;
use Illuminate\Console\Command;
use Illuminate\Support\Carbon;

/**
 * Lot L2 (M-06, A-30) : relances quotidiennes des dossiers en retard, au-delà
 * des seuils en jours ouvrés (config tableaux_de_bord). Une relance n'est
 * envoyée qu'une fois par jour et par dossier ; AUCUNE relance ne clôture ni
 * ne modifie un dossier (lecture et notifications seulement).
 *
 * Planifiée chaque jour ouvré (App\Console\Kernel) ; la tâche planifiée du
 * serveur (cron « schedule:run ») est à installer par l'équipe habilitée.
 */
class EnvoyerRelances extends Command
{
    protected $signature = 'gestok:relances {--simulation : affiche les relances sans les envoyer}';

    protected $description = 'Relances des demandes en retard (aucune clôture automatique)';

    public function handle(Notificateur $notificateur): int
    {
        $envois = 0;
        $simulation = (bool) $this->option('simulation');

        foreach (['superieur' => null, 'gestionnaire' => ['traiter-demandes', 'Gestionnaire'], 'validation_finale' => ['valider-finale-demandes', 'ValidateurDemande']] as $etape => $cible) {
            $demandes = Demande::where('archiver', 0)->where('statut', DelaisDemandes::ETAPES[$etape]['statut'])->get();
            foreach (DelaisDemandes::evaluer($etape, $demandes)->where('en_retard', true) as $l) {
                $d = $l['demande'];
                $destinataires = $cible === null ? $notificateur->comptes([$d->superieur_id]) : $notificateur->parCapacite($cible[0], $cible[1], [$d->user_id]);
                $envois += $this->relancer($notificateur, $simulation, $destinataires, "Relance : demande {$d->numero} en attente depuis {$l['jours']} jour(s) ouvré(s)",
                    "La demande {$d->numero} attend une décision à l’étape « ".JournalDemandes::LIBELLES_ETAPES[$etape === 'validation_finale' ? 'validation_finale' : $etape].' ».', $d, "relance:{$etape}:{$d->id}");
            }
        }

        $seuilReception = (int) config('gestok.notifications.relance_reception_jours_ouvres', 5);
        $aRecevoir = Demande::where('archiver', 0)->where('statut', 'En attente réception demandeur')->get();
        $livraisons = HistoriqueDemande::whereIn('demande_id', $aRecevoir->pluck('id'))->where('action', JournalDemandes::LIVRAISON)
            ->selectRaw('demande_id, MAX(created_at) as livree_le')->groupBy('demande_id')->pluck('livree_le', 'demande_id');
        foreach ($aRecevoir as $d) {
            $livreeLe = $livraisons[$d->id] ?? null;
            if ($livreeLe && JoursOuvres::ecoules(Carbon::parse($livreeLe), now()) > $seuilReception) {
                $envois += $this->relancer($notificateur, $simulation, $notificateur->comptes([$d->user_id]), "Relance : réception de la demande {$d->numero} à confirmer",
                    "La demande {$d->numero} a été livrée ; merci de confirmer sa réception.", $d, "relance:reception:{$d->id}");
            }
        }

        $this->info(($simulation ? 'Simulation : ' : '')."{$envois} relance(s).");

        return self::SUCCESS;
    }

    private function relancer(Notificateur $n, bool $simulation, $destinataires, string $titre, string $message, Demande $d, string $cle): int
    {
        if ($simulation) {
            $this->line("- {$titre} → ".$destinataires->map(fn ($u) => trim($u->prenom.' '.$u->name))->implode(', '));

            return $destinataires->count();
        }

        return $n->relance($destinataires, 'relance', $titre, $message, route('demandes.show', $d), $cle);
    }
}
