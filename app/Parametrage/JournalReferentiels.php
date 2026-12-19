<?php

namespace App\Parametrage;

use App\Models\HistoriqueReferentiel;
use App\Models\User;
use Illuminate\Database\Eloquent\Model;

/**
 * Lot J et L1 (M-05, A-28) : point d'écriture unique du journal des
 * référentiels. Chaque archivage, réactivation ou modification sensible
 * (prix, seuils, libellés) laisse une trace : objet, avant, après, motif
 * éventuel, auteur et date.
 */
class JournalReferentiels
{
    public function consigner(Model $objet, string $type, string $action, ?array $avant = null, ?array $apres = null, ?string $motif = null, ?User $par = null): HistoriqueReferentiel
    {
        $par ??= auth()->user();

        return HistoriqueReferentiel::create([
            'objet_type' => $type,
            'objet_id' => $objet->getKey(),
            'objet_libelle' => $objet->libelle ?? $objet->nom ?? $objet->raison_sociale ?? null,
            'action' => $action,
            'avant' => $avant,
            'apres' => $apres,
            'motif' => $motif,
            'effectue_par' => $par?->id,
            'auteur' => $par ? trim(($par->prenom ?? '').' '.$par->name) : null,
            'created_at' => now(),
        ]);
    }

    /**
     * Modification sensible : ne retient que les champs suivis réellement
     * modifiés ; aucune trace si rien n'a changé.
     *
     * @param  array<string, mixed>  $avant  valeurs avant modification
     * @param  list<string>  $suivis  champs suivis (prix, seuils, libellés…)
     */
    public function consignerModification(Model $objet, string $type, array $avant, array $suivis, ?User $par = null): ?HistoriqueReferentiel
    {
        $a = [];
        $b = [];
        foreach ($suivis as $champ) {
            $ancien = $avant[$champ] ?? null;
            $nouveau = $objet->getAttribute($champ);
            if ((string) $ancien !== (string) $nouveau) {
                $a[$champ] = $ancien;
                $b[$champ] = $nouveau;
            }
        }

        return $a === [] ? null : $this->consigner($objet, $type, 'modification', $a, $b, null, $par);
    }
}
