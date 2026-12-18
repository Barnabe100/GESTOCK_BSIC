<?php

namespace App\Inventaires;

use App\Models\Inventaire;
use App\Support\FormatDate;
use Carbon\Carbon;
use Illuminate\Database\Connection;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * Module Inventaire : aucun mouvement antidaté avant le comptage d'un article.
 *
 * Plancher d'un article = date du dernier comptage de cet article dans un
 * inventaire non abandonné (en cours, soumis, rejeté ou validé). Une
 * réception ou une mise au rebut datée d'un jour antérieur est refusée :
 * elle réécrirait la situation constatée par le comptage. La date du
 * comptage elle-même reste autorisée.
 *
 * À appeler dans la transaction de l'opération, après le verrouillage des
 * articles (la saisie d'un comptage verrouille aussi l'article).
 */
class PlancherComptage
{
    /**
     * Lecture SANS verrou (H3, correctif R1 : un verrou partagé pris ici après
     * celui de l'article inverserait l'ordre inventaire → lignes → articles
     * des opérations d'inventaire). Elle n'est à jour que sur une connexion
     * hors transaction, après le verrou de l'article : c'est ainsi que
     * RegistreStock l'utilise (App\Stock\Registre\LectureChronologie).
     *
     * @return array<int, string> article_id => date du dernier comptage (AAAA-MM-JJ)
     */
    public function planchers(iterable $articleIds, ?Connection $connexion = null): array
    {
        $ids = collect($articleIds)->map(fn ($id) => (int) $id)->unique()->values();
        if ($ids->isEmpty()) {
            return [];
        }

        return ($connexion ?? DB::connection())->table('inventaire_lignes')->useWritePdo()
            ->join('inventaires', 'inventaires.id', '=', 'inventaire_lignes.inventaire_id')
            ->whereIn('inventaire_lignes.article_id', $ids)
            ->whereNotNull('inventaire_lignes.compte_le')
            ->where('inventaires.statut', '<>', Inventaire::ABANDONNE)
            ->groupBy('inventaire_lignes.article_id')
            ->selectRaw('inventaire_lignes.article_id, MAX(inventaire_lignes.compte_le) AS dernier')
            ->pluck('dernier', 'article_id')
            ->map(fn ($d) => Carbon::parse($d)->toDateString())
            ->all();
    }

    /**
     * Message de refus si la date précède le comptage d'un des articles, sinon null.
     *
     * @param  array<int, string>  $libelles  article_id => libellé (message)
     */
    public function refus(iterable $articleIds, string $date, array $libelles = []): ?string
    {
        $jour = Carbon::parse($date)->toDateString();
        foreach ($this->planchers($articleIds) as $articleId => $plancher) {
            if ($jour < $plancher) {
                return sprintf(
                    'La date %s est antérieure au comptage d’inventaire du %s%s : aucun mouvement ne peut être daté avant ce comptage.',
                    FormatDate::jour($jour),
                    FormatDate::jour($plancher),
                    isset($libelles[$articleId]) ? ' de l’article « '.$libelles[$articleId].' »' : ''
                );
            }
        }

        return null;
    }

    /** @throws ValidationException */
    public function verifier(iterable $articleIds, string $date, array $libelles = [], string $champ = 'date'): void
    {
        if ($message = $this->refus($articleIds, $date, $libelles)) {
            throw ValidationException::withMessages([$champ => $message]);
        }
    }
}
