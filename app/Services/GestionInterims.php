<?php

namespace App\Services;

use App\Models\Agence;
use App\Models\Departement;
use App\Models\InterimValidation;
use App\Models\User;
use App\Organisation\RefusOrganisation;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

/**
 * Remplacements temporaires de validation supérieure.
 *
 * Règles (décision du 01/12/2026) :
 * - au plus DEUX validateurs possibles par entité de validation (agence, ou
 *   département au siège) ;
 * - un remplacement vise UN validateur titulaire en fonction ; le remplaçant
 *   appartient à la MÊME entité, est actif, non bloqué, et n'est pas déjà
 *   titulaire ; il occupe la place du titulaire pendant la période : le
 *   nombre de validateurs possibles ne change pas ;
 * - date de début et date de fin obligatoires ; aucun chevauchement pour un
 *   même titulaire ni pour un même remplaçant ;
 * - pendant la période, le titulaire remplacé ne valide pas ; à la fin (ou à
 *   la révocation), il retrouve sa place AUTOMATIQUEMENT et le remplaçant
 *   perd les droits temporaires : rien n'est modifié dans les affectations ;
 * - historique conservé : rien n'est jamais supprimé ;
 * - le remplaçant ne valide jamais sa propre demande (DemandePolicy).
 *
 * Intérims antérieurs (Q3 § 4.3, remplaçant d'une autre entité, sans
 * titulaire remplacé) : plus aucun n'est créé ; ceux déjà enregistrés restent
 * valables jusqu'à leur fin ou leur révocation.
 */
class GestionInterims
{
    public const MESSAGE_AUTRE_ENTITE = 'Le remplaçant doit appartenir à la même entité (agence, ou département au siège) que le validateur remplacé.';

    public const MESSAGE_TITULAIRE = 'Le validateur remplacé doit être un validateur titulaire en fonction de son entité.';

    public const MESSAGE_INELIGIBLE = 'Le remplaçant doit avoir un compte actif et non bloqué.';

    public const MESSAGE_DEJA_TITULAIRE = 'Le remplaçant est déjà validateur titulaire de cette entité : un remplacement créerait un troisième validateur ou une place vide.';

    public const MESSAGE_CHEVAUCHEMENT_TITULAIRE = 'Ce validateur a déjà un remplacement prévu ou en vigueur sur cette période.';

    public const MESSAGE_CHEVAUCHEMENT_REMPLACANT = 'Ce remplaçant assure déjà un remplacement sur cette période.';

    public const MESSAGE_DATES = 'La date de fin doit suivre la date de début.';

    public function designer(User $remplace, User $remplacant, string $debut, string $fin, ?string $motif, User $par): InterimValidation
    {
        return DB::transaction(function () use ($remplace, $remplacant, $debut, $fin, $motif, $par) {
            $remplace = User::whereKey($remplace->id)->lockForUpdate()->firstOrFail();
            $entite = $remplace->entiteDeValidation();

            if ($entite === null) {
                throw new RefusOrganisation(self::MESSAGE_TITULAIRE);
            }

            $this->verrouillerEntite($entite);
            $titulaires = DesignationSuperieur::titulaires($entite);

            if (! $titulaires->contains('id', $remplace->id) || ! $remplace->hasRole('Superieur')) {
                throw new RefusOrganisation(self::MESSAGE_TITULAIRE);
            }

            $remplacant = User::whereKey($remplacant->id)->lockForUpdate()->firstOrFail();

            if ((int) $remplacant->id === (int) $remplace->id || $remplacant->entiteDeValidation() !== $entite) {
                throw new RefusOrganisation(self::MESSAGE_AUTRE_ENTITE);
            }

            if ($remplacant->estDesactive() || $remplacant->bloque) {
                throw new RefusOrganisation(self::MESSAGE_INELIGIBLE);
            }

            if ($titulaires->contains('id', $remplacant->id)) {
                throw new RefusOrganisation(self::MESSAGE_DEJA_TITULAIRE);
            }

            if ($fin < $debut) {
                throw new RefusOrganisation(self::MESSAGE_DATES);
            }

            if (InterimValidation::where('remplace_id', $remplace->id)->chevauchant($debut, $fin)->exists()) {
                throw new RefusOrganisation(self::MESSAGE_CHEVAUCHEMENT_TITULAIRE);
            }

            if (InterimValidation::where('user_id', $remplacant->id)->chevauchant($debut, $fin)->exists()) {
                throw new RefusOrganisation(self::MESSAGE_CHEVAUCHEMENT_REMPLACANT);
            }

            return InterimValidation::create([
                'entite_type' => $entite[0],
                'entite_id' => $entite[1],
                'user_id' => $remplacant->id,
                'remplace_id' => $remplace->id,
                'debut_le' => $debut,
                'fin_le' => $fin,
                'motif' => $motif,
                'designe_par' => $par->id,
            ]);
        });
    }

    public function revoquer(InterimValidation $interim, User $par): void
    {
        DB::transaction(function () use ($interim, $par) {
            $interim = InterimValidation::whereKey($interim->id)->lockForUpdate()->firstOrFail();

            if ($interim->revoque_le === null) {
                $interim->update(['revoque_le' => now(), 'revoque_par' => $par->id]);
            }
        });
    }

    /**
     * Révoque les remplacements prévus ou en vigueur d'un titulaire qui perd
     * sa fonction (retrait, désactivation, remplacement définitif) ou change
     * d'entité : sa place n'existe plus, son remplaçant ne la garde pas.
     */
    public static function revoquerPourTitulaire(User $titulaire, User $par, ?array $saufEntite = null): void
    {
        InterimValidation::where('remplace_id', $titulaire->id)
            ->whereNull('revoque_le')
            ->whereDate('fin_le', '>=', now()->toDateString())
            ->get()
            ->reject(fn (InterimValidation $i) => $saufEntite !== null && $i->entite() === $saufEntite)
            ->each(fn (InterimValidation $i) => $i->update(['revoque_le' => now(), 'revoque_par' => $par->id]));
    }

    /**
     * Remplacements de titulaire EFFECTIFS aujourd'hui : en vigueur, titulaire
     * toujours en fonction dans l'entité, remplaçant toujours membre de
     * l'entité, actif et non bloqué.
     *
     * @return Collection<int, InterimValidation>
     */
    public static function remplacementsEffectifs(?array $entite = null, ?int $remplacantId = null, ?int $remplaceId = null): Collection
    {
        return InterimValidation::with(['remplacant', 'remplace'])
            ->whereNotNull('remplace_id')
            ->enVigueur()
            ->when($entite, fn ($q) => $q->pourEntite($entite))
            ->when($remplacantId, fn ($q) => $q->where('user_id', $remplacantId))
            ->when($remplaceId, fn ($q) => $q->where('remplace_id', $remplaceId))
            ->orderBy('id')
            ->get()
            ->filter(function (InterimValidation $i) {
                $r = $i->remplacant;
                $t = $i->remplace;

                return $r && $t
                    && ! $r->estDesactive() && ! $r->bloque && $r->entiteDeValidation() === $i->entite()
                    && $t->superieur && ! $t->estDesactive() && $t->entiteDeValidation() === $i->entite();
            })
            ->values();
    }

    /** Le titulaire est-il remplacé aujourd'hui (il ne valide pas pendant la période) ? */
    public static function estSuspendu(User $titulaire): bool
    {
        return self::remplacementsEffectifs(null, null, $titulaire->id)->isNotEmpty();
    }

    /** L'utilisateur exerce-t-il aujourd'hui un remplacement (titulaire ou intérim antérieur) ? */
    public static function estRemplacantEnVigueur(User $user): bool
    {
        return self::entitesEnInterim($user) !== [];
    }

    /**
     * Remplaçant en vigueur pour une entité (premier remplaçant effectif d'un
     * titulaire, sinon intérim antérieur en vigueur), hors $saufId.
     */
    public static function remplacantEnVigueur(array $entite, ?int $saufId = null): ?User
    {
        $remplacant = self::remplacementsEffectifs($entite)->pluck('remplacant')
            ->first(fn (User $u) => (int) $u->id !== (int) $saufId);

        if ($remplacant) {
            return $remplacant;
        }

        $interim = InterimValidation::with('remplacant')->whereNull('remplace_id')->pourEntite($entite)->enVigueur()->latest('id')->first();
        $u = $interim?->remplacant;

        return $u && (int) $u->id !== (int) $saufId && $u->superieur && $u->hasRole('Superieur') && ! $u->estDesactive() && ! $u->bloque ? $u : null;
    }

    /** Entités dont $user assure aujourd'hui un remplacement. */
    public static function entitesEnInterim(User $user): array
    {
        $entites = self::remplacementsEffectifs(null, $user->id)->map(fn (InterimValidation $i) => $i->entite())->all();

        // Intérims antérieurs : remplaçant titulaire d'une autre entité.
        if ($user->superieur && $user->hasRole('Superieur') && ! $user->estDesactive()) {
            $entites = array_merge($entites, InterimValidation::where('user_id', $user->id)->whereNull('remplace_id')->enVigueur()->get()
                ->map(fn (InterimValidation $i) => $i->entite())->all());
        }

        return array_values(array_unique($entites, SORT_REGULAR));
    }

    /**
     * Validateurs possibles d'une entité aujourd'hui : titulaires non remplacés,
     * remplaçants effectifs, intérim antérieur en vigueur. Jamais plus de deux.
     *
     * @return Collection<int, User>
     */
    public static function validateursPossibles(array $entite): Collection
    {
        $remplacements = self::remplacementsEffectifs($entite);
        $suspendus = $remplacements->pluck('remplace_id')->map(fn ($id) => (int) $id)->all();

        $possibles = DesignationSuperieur::titulaires($entite)
            ->reject(fn (User $u) => in_array((int) $u->id, $suspendus, true))
            ->concat($remplacements->pluck('remplacant'));

        $interim = InterimValidation::with('remplacant')->whereNull('remplace_id')->pourEntite($entite)->enVigueur()->latest('id')->first();
        if ($interim?->remplacant) {
            $possibles->push($interim->remplacant);
        }

        return $possibles->unique('id')->values();
    }

    /** Intérim antérieur (autre entité) prévu ou en vigueur : il occupe une place. */
    public static function interimAnterieurOccupeUnePlace(array $entite): bool
    {
        return InterimValidation::whereNull('remplace_id')->pourEntite($entite)
            ->whereNull('revoque_le')->whereDate('fin_le', '>=', now()->toDateString())->exists();
    }

    /** Remplacement de titulaire prévu ou en vigueur assuré par $user. */
    public static function aUnRemplacementPrevuOuEnVigueur(User $user): bool
    {
        return InterimValidation::where('user_id', $user->id)->whereNull('revoque_le')
            ->whereDate('fin_le', '>=', now()->toDateString())->exists();
    }

    /** Entités de validation qui comptent exactement un titulaire actif (à signaler). */
    public static function entitesAvecUnSeulValidateur(): Collection
    {
        return User::with('agence')->where('superieur', 1)->whereNull('desactive_le')->get()
            ->filter(fn (User $u) => $u->entiteDeValidation() !== null)
            ->groupBy(fn (User $u) => implode(':', $u->entiteDeValidation()))
            ->filter(fn ($groupe) => $groupe->count() === 1)
            ->map(fn ($groupe, $cle) => [
                'entite' => [explode(':', $cle)[0], (int) explode(':', $cle)[1]],
                'libelle' => InterimValidation::libelle([explode(':', $cle)[0], (int) explode(':', $cle)[1]]),
                'titulaire' => $groupe->first(),
                'interim' => self::remplacantEnVigueur([explode(':', $cle)[0], (int) explode(':', $cle)[1]]),
            ])->values();
    }

    /** Entités de validation qualifiées (pour le choix du périmètre). */
    public static function entitesDisponibles(): array
    {
        $entites = [];

        foreach (Departement::whereHas('agence', fn ($q) => $q->where('type', Agence::TYPE_SIEGE))->orderBy('nom')->get() as $d) {
            $entites['departement:'.$d->id] = $d->nom.' (siège)';
        }

        foreach (Agence::where('type', Agence::TYPE_AGENCE)->where('archiver', 0)->orderBy('nom')->get() as $a) {
            $entites['agence:'.$a->id] = $a->nom;
        }

        return $entites;
    }

    private function verrouillerEntite(array $entite): void
    {
        [$type, $id] = $entite;
        $ligne = ($type === 'agence' ? Agence::query() : Departement::query())->whereKey($id)->lockForUpdate()->first();

        if (! $ligne) {
            throw new RefusOrganisation('Entité inconnue.');
        }
    }
}
