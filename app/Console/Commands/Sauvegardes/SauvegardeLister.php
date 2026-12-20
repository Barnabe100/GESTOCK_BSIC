<?php

namespace App\Console\Commands\Sauvegardes;

use App\Models\Sauvegarde;
use App\Sauvegardes\StockageSauvegardes;
use Illuminate\Console\Command;

class SauvegardeLister extends Command
{
    protected $signature = 'gestok:sauvegarde:lister {--toutes : Inclure les sauvegardes supprimées} {--limite=30 : Nombre de lignes}';

    protected $description = 'Liste les sauvegardes du catalogue';

    public function handle(): int
    {
        $requete = Sauvegarde::query()->orderByDesc('id')->limit(max(1, (int) $this->option('limite')));
        if (! $this->option('toutes')) {
            $requete->where('statut', '!=', Sauvegarde::SUPPRIMEE);
        }
        $this->table(['Identifiant', 'Date', 'Type', 'Statut', 'Taille', 'Protégée', 'Motif'], $requete->get()->map(fn (Sauvegarde $s) => [
            $s->ulid,
            optional($s->terminee_le ?? $s->created_at)->format('d-m-Y H:i'),
            $s->type,
            $s->libelleStatut(),
            $s->taille ? StockageSauvegardes::lisible((int) $s->taille) : '—',
            $s->protegee ? 'oui' : 'non',
            mb_strimwidth((string) $s->motif, 0, 40, '…'),
        ])->all());

        return self::SUCCESS;
    }
}
