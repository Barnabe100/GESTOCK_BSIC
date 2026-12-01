<?php

namespace App\Models;

use App\Models\Concerns\AIdentifiantPublic;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;

/**
 * Remplacement temporaire de validation supérieure.
 *
 * - Remplacement d'un titulaire (décision du 01/12/2026) : remplace_id
 *   renseigné ; le remplaçant, de la MÊME entité, occupe la place du
 *   titulaire pendant la période.
 * - Intérim antérieur (Q3 § 4.3) : remplace_id vide ; remplaçant d'une autre
 *   entité. Plus aucun n'est créé ; ceux déjà enregistrés restent valables
 *   jusqu'à leur fin ou leur révocation, et leur historique est conservé.
 */
class InterimValidation extends Model
{
    use AIdentifiantPublic;

    protected $table = 'interims_validation';

    protected $fillable = ['entite_type', 'entite_id', 'user_id', 'remplace_id', 'debut_le', 'fin_le', 'motif', 'designe_par', 'revoque_le', 'revoque_par', 'motif_revocation'];

    protected $casts = [
        'debut_le' => 'date',
        'fin_le' => 'date',
        'revoque_le' => 'datetime',
    ];

    public function remplacant()
    {
        return $this->belongsTo(User::class, 'user_id');
    }

    /** Titulaire remplacé (vide pour un intérim antérieur). */
    public function remplace()
    {
        return $this->belongsTo(User::class, 'remplace_id');
    }

    public function estUnRemplacementDeTitulaire(): bool
    {
        return $this->remplace_id !== null;
    }

    /**
     * Décision A (01/12/2026) : remplacement INTER-ENTITÉS, d'après les
     * rattachements réels : le remplaçant n'appartient pas à l'entité du
     * remplacement (ou à celle du titulaire remplacé). Un tel remplacement ne
     * donne aucun droit et doit être révoqué.
     */
    public function estInterEntites(): bool
    {
        $entiteRemplacant = $this->remplacant?->entiteDeValidation();
        $entiteTitulaire = $this->remplace ? $this->remplace->entiteDeValidation() : $this->entite();

        return $entiteRemplacant === null || $entiteRemplacant !== $this->entite() || $entiteRemplacant !== $entiteTitulaire;
    }

    /** Ni révoqué ni terminé (en vigueur ou à venir). */
    public function estActifOuAVenir(): bool
    {
        return $this->revoque_le === null && $this->fin_le->gte(now()->startOfDay());
    }

    /** Remplacements non révoqués dont la période chevauche [$debut, $fin]. */
    public function scopeChevauchant(Builder $requete, string $debut, string $fin): Builder
    {
        return $requete->whereNull('revoque_le')
            ->whereDate('debut_le', '<=', $fin)
            ->whereDate('fin_le', '>=', $debut);
    }

    public function auteur()
    {
        return $this->belongsTo(User::class, 'designe_par');
    }

    /** Intérims en vigueur aujourd'hui (non révoqués, dans leur période). */
    public function scopeEnVigueur(Builder $requete): Builder
    {
        $aujourdhui = now()->toDateString();

        return $requete->whereNull('revoque_le')
            ->whereDate('debut_le', '<=', $aujourdhui)
            ->whereDate('fin_le', '>=', $aujourdhui);
    }

    public function scopePourEntite(Builder $requete, array $entite): Builder
    {
        return $requete->where('entite_type', $entite[0])->where('entite_id', $entite[1]);
    }

    public function estEnVigueur(): bool
    {
        return $this->revoque_le === null
            && $this->debut_le->lte(now()->startOfDay())
            && $this->fin_le->gte(now()->startOfDay());
    }

    public function entite(): array
    {
        return [$this->entite_type, (int) $this->entite_id];
    }

    public function libelleEntite(): string
    {
        return self::libelle($this->entite());
    }

    /** Libellé d'une entité de validation : « Département X (siège) » ou le nom de l'agence. */
    public static function libelle(array $entite): string
    {
        [$type, $id] = $entite;

        return $type === 'departement'
            ? (Departement::find($id)->nom ?? 'Département n° '.$id).' (siège)'
            : (Agence::find($id)->nom ?? 'Agence n° '.$id);
    }
}
