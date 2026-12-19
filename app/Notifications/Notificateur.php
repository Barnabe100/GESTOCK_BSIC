<?php

namespace App\Notifications;

use App\Autorisation\Capacites;
use App\Commandes\JournalCommandes;
use App\Demandes\JournalDemandes;
use App\Inventaires\JournalInventaires;
use App\Inventaires\Perimetre;
use App\Models\Commande;
use App\Models\Demande;
use App\Models\HistoriqueCommande;
use App\Models\HistoriqueDemande;
use App\Models\HistoriqueInventaire;
use App\Models\Inventaire;
use App\Models\User;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Notification;
use Throwable;

/**
 * Lot L2 (A-30) : notifications internes déclenchées par les transitions
 * déjà journalisées (un seul point d'intégration par domaine : le journal),
 * après la validation de la transaction.
 *
 * Destinataires limités au périmètre : comptes actifs (ni désactivés ni
 * bloqués) qui détiennent la capacité de l'étape suivante, jamais l'auteur
 * de l'action ; le Consultant n'est jamais destinataire en tant que tel
 * (aucune étape ne lui revient). Une notification ne donne aucun droit : la
 * page cible applique ses contrôles.
 *
 * Une erreur d'envoi (messagerie indisponible) n'interrompt jamais
 * l'opération métier : elle est journalisée.
 */
class Notificateur
{
    public function demande(HistoriqueDemande $h): void
    {
        $d = Demande::find($h->demande_id);
        if (! $d) {
            return;
        }
        $url = route('demandes.show', $d);
        $ref = 'Demande '.$d->numero;

        [$destinataires, $titre] = match ($h->action) {
            JournalDemandes::SOUMISSION, JournalDemandes::NOUVELLE_SOUMISSION => [$this->comptes([$d->superieur_id]), "{$ref} à valider"],
            JournalDemandes::VALIDATION_SUPERIEUR => [$this->parCapacite('traiter-demandes', 'Gestionnaire', [$d->user_id]), "{$ref} : quantités à attribuer"],
            JournalDemandes::VALIDATION_GESTIONNAIRE, JournalDemandes::MODIFICATION_QUANTITES, JournalDemandes::NOUVELLE_SOUMISSION_FINALE
                => [$this->parCapacite('valider-finale-demandes', 'ValidateurDemande', [$d->user_id]), "{$ref} : validation finale attendue"],
            JournalDemandes::VALIDATION_FINALE => [$this->parCapacite('traiter-demandes', 'Gestionnaire', [$d->user_id]), "{$ref} : livraison à effectuer"],
            JournalDemandes::REJET_SUPERIEUR, JournalDemandes::REJET_GESTIONNAIRE => [$this->comptes([$d->user_id]), "{$ref} rejetée : correction attendue"],
            JournalDemandes::REJET_FINAL => [$this->parCapacite('traiter-demandes', 'Gestionnaire', [$d->user_id]), "{$ref} rejetée à la validation finale"],
            JournalDemandes::LIVRAISON => [$this->comptes([$d->user_id]), "{$ref} livrée : réception à confirmer"],
            default => [collect(), null],
        };

        $this->envoyer($destinataires, $h->effectue_par, 'demande', $titre, $this->texte($h->auteur, $h->motif), $url);
    }

    public function commande(HistoriqueCommande $h): void
    {
        $c = Commande::find($h->commande_id);
        if (! $c) {
            return;
        }
        $url = route('commandes.show', $c);
        $ref = 'Commande '.$c->numero_bon_commande;

        [$destinataires, $titre] = match ($h->action) {
            JournalCommandes::SOUMISSION, JournalCommandes::NOUVELLE_SOUMISSION
                => [$this->parCapacite('valider-commandes', 'ValidateurCommande', [$c->soumise_par]), "{$ref} à valider"],
            JournalCommandes::REJET => [$this->comptes([$c->soumise_par]), "{$ref} rejetée : correction attendue"],
            // A1 : la réception revient au seul Gestionnaire.
            JournalCommandes::VALIDATION => [$this->parCapacite('receptionner-commandes', 'Gestionnaire'), "{$ref} validée : réception à enregistrer"],
            JournalCommandes::SOLDE, JournalCommandes::ANNULATION => [$this->parCapacite('receptionner-commandes', 'Gestionnaire'), "{$ref} close ({$c->statut})"],
            default => [collect(), null],
        };

        $this->envoyer($destinataires, $h->effectue_par, 'commande', $titre, $this->texte($h->auteur, $h->motif), $url);
    }

    public function inventaire(HistoriqueInventaire $h): void
    {
        if ($h->inventaire_ligne_id !== null) {
            return;
        }
        $i = Inventaire::find($h->inventaire_id);
        if (! $i) {
            return;
        }
        $url = route('inventaires.show', $i->ulid);
        $ref = 'Inventaire '.$i->reference;

        [$destinataires, $titre] = match ($h->action) {
            // Non-auto-validation : jamais un validateur qui a participé.
            JournalInventaires::SOUMISSION, JournalInventaires::RESOUMISSION => [
                $this->parCapacite('decider-inventaires', 'ValidateurInventaire')->reject(fn (User $u) => Perimetre::aParticipe($u, $i))->values(),
                "{$ref} à examiner",
            ],
            JournalInventaires::REJET => [$this->comptes([$i->cree_par, $i->soumis_par]), "{$ref} rejeté : comptage à reprendre"],
            JournalInventaires::VALIDATION => [$this->comptes([$i->cree_par, $i->soumis_par]), "{$ref} validé"],
            default => [collect(), null],
        };

        $this->envoyer($destinataires, $h->effectue_par, 'inventaire', $titre, $this->texte($h->auteur, $h->motif), $url);
    }

    /** Relance (gestok:relances) : jamais de clôture automatique. */
    public function relance(Collection $destinataires, string $categorie, string $titre, string $message, string $url, string $cle): int
    {
        $aEnvoyer = $destinataires->reject(fn (User $u) => $u->notifications()->where('created_at', '>=', now()->startOfDay())
            ->where('data->cle', $cle)->exists());

        return $this->envoyer($aEnvoyer, null, $categorie, $titre, $message, $url, $cle);
    }

    /** Comptes actifs, dans l'ordre donné, sans doublon. */
    public function comptes(array $ids): Collection
    {
        $ids = array_values(array_unique(array_filter($ids)));

        return $ids === [] ? collect() : User::whereIn('id', $ids)->get()->filter(fn (User $u) => $this->actif($u))->values();
    }

    /** Comptes actifs ayant le rôle ET la capacité de l'étape, hors exclusions. */
    public function parCapacite(string $capacite, string $role, array $exclus = []): Collection
    {
        return User::role($role)->get()
            ->filter(fn (User $u) => $this->actif($u) && Capacites::autorise($u, $capacite) && ! in_array((int) $u->id, array_map('intval', array_filter($exclus)), true))
            ->values();
    }

    private function actif(User $u): bool
    {
        return $u->desactive_le === null && ! $u->bloque;
    }

    private function texte(?string $auteur, ?string $motif): string
    {
        return trim(($auteur ? "Action de {$auteur}." : '').($motif ? ' Motif : '.$motif : '')) ?: 'Nouvel événement.';
    }

    private function envoyer(Collection $destinataires, $auteurId, string $categorie, ?string $titre, string $message, string $url, ?string $cle = null): int
    {
        if ($titre === null) {
            return 0;
        }
        $destinataires = $destinataires->reject(fn (User $u) => $auteurId !== null && (int) $u->id === (int) $auteurId)->values();
        if ($destinataires->isEmpty()) {
            return 0;
        }

        try {
            Notification::send($destinataires, new EvenementGestok($categorie, $titre, $message, $url, $cle));
        } catch (Throwable $e) {
            report($e);
        }

        return $destinataires->count();
    }
}
