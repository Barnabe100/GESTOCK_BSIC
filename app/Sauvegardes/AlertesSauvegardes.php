<?php

namespace App\Sauvegardes;

use App\Notifications\Notificateur;
use Throwable;

/**
 * Alertes du module : notification interne aux exploitants des sauvegardes
 * (rôle ExploitantSauvegarde et capacité consulter-sauvegardes), une fois
 * par jour et par type d'alerte, et inscription au journal. Une alerte ne
 * fait jamais échouer l'opération qui la déclenche.
 */
final class AlertesSauvegardes
{
    public function __construct(private readonly JournalSauvegardes $journal)
    {
    }

    public function signaler(string $type, string $titre, string $message): void
    {
        try {
            $this->journal->consigner('alerte', null, $titre, 'alerte', ['type' => $type, 'message' => $message], null);
            $notificateur = app(Notificateur::class);
            $notificateur->relance(
                $notificateur->parCapacite('consulter-sauvegardes', 'ExploitantSauvegarde'),
                'sauvegarde',
                $titre,
                $message,
                route('sauvegardes.tableau-de-bord'),
                'sauvegarde:'.$type
            );
        } catch (Throwable $e) {
            report($e);
        }
    }
}
