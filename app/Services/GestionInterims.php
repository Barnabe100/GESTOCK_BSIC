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
 * Décision A (01/12/2026) : tout remplacement INTER-ENTITÉS (dont les
 * intérims antérieurs de la règle Q3 § 4.3) ne donne plus AUCUN droit et est
 * révoqué par la mise en conformité (commande gestok:remplacements-inter-entites),
 * avec date, auteur et motif ; l'historique est conservé.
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

    public const MOTIF_CONFORMITE = 'Mise en conformité avec la règle d\'appartenance à la même entité.';

    public const MOTIF_TITULAIRE = 'Le titulaire remplacé n\'exerce plus la fonction dans cette entité.';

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

    public function revoquer(InterimValidation $interim, User $par, ?string $motif = null): void
    {
        DB::transaction(function () use ($interim, $par, $motif) {
            $interim = InterimValidation::whereKey($interim->id)->lockForUpdate()->firstOrFail();

            if ($interim->revoque_le === null) {
                $interim->update(['revoque_le' => now(), 'revoque_par' => $par->id, 'motif_revocation' => $motif]);
            }
        });
    }

    /**
     * Décision A : remplacements INTER-ENTITÉS encore actifs (ni révoqués ni
     * terminés), d'après les rattachements réels des comptes.
     *
     * @return Collection<int, InterimValidation>
     */
    public static function remplacementsInterEntitesActifs(): Collection
    {
        return InterimValidation::with(['remplacant.agence', 'remplace.agence'])
            ->whereNull('revoque_le')
            ->whereDate('fin_le', '>=', now()->toDateString())
            ->orderBy('id')
            ->get()
            ->filter(fn (InterimValidation $i) => $i->estInterEntites())
            ->values();
    }

    /**
     * Décision A : mise en conformité. Révoque (date, auteur, motif) chaque
     * remplacement inter-entités encore actif, sous verrou et après une
     * nouvelle vérification. Idempotente : une seconde exécution ne trouve
     * plus rien et ne modifie aucun historique. Rien n'est supprimé ; aucune
     * affectation permanente n'est modifiée.
     *
     * @return list<int> identifiants révoqués
     */
    public function mettreEnConformite(User $par): array
    {
        return DB::transaction(function () use ($par) {
            $revoques = [];

            foreach (self::remplacementsInterEntitesActifs() as $candidat) {
                $i = InterimValidation::with(['remplacant', 'remplace'])->whereKey($candidat->id)->lockForUpdate()->firstOrFail();

                if ($i->estActifOuAVenir() && $i->estInterEntites()) {
                    $i->update(['revoque_le' => now(), 'revoque_par' => $par->id, 'motif_revocation' => self::MOTIF_CONFORMITE]);
                    $revoques[] = $i->id;
                }
            }

            return $revoques;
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
            ->each(fn (InterimValidation $i) => $i->update(['revoque_le' => now(), 'revoque_par' => $par->id, 'motif_revocation' => self::MOTIF_TITULAIRE]));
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

    /** L'utilisateur exerce-t-il aujourd'hui un remplacement effectif (même entité) ? */
    public static function estRemplacantEnVigueur(User $user): bool
    {
        return self::entitesEnInterim($user) !== [];
    }

    /**
     * Remplaçant effectif pour une entité (premier remplaçant d'un titulaire),
     * hors $saufId. Décision A : un intérim inter-entités n'est jamais retenu.
     */
    public static function remplacantEnVigueur(array $entite, ?int $saufId = null): ?User
    {
        return self::remplacementsEffectifs($entite)->pluck('remplacant')
            ->first(fn (User $u) => (int) $u->id !== (int) $saufId);
    }

    /**
     * Entités dont $user assure aujourd'hui un remplacement effectif. Décision
     * A : uniquement l'entité du titulaire remplacé, qui est aussi la sienne.
     */
    public static function entitesEnInterim(User $user): array
    {
        $entites = self::remplacementsEffectifs(null, $user->id)->map(fn (InterimValidation $i) => $i->entite())->all();

        return array_values(array_unique($entites, SORT_REGULAR));
    }

    /**
     * Validateurs possibles d'une entité aujourd'hui : titulaires non remplacés
     * et remplaçants effectifs (même entité). Jamais plus de deux.
     *
     * @return Collection<int, User>
     */
    public static function validateursPossibles(array $entite): Collection
    {
        $remplacements = self::remplacementsEffectifs($entite);
        $suspendus = $remplacements->pluck('remplace_id')->map(fn ($id) => (int) $id)->all();

        return DesignationSuperieur::titulaires($entite)
            ->reject(fn (User $u) => in_array((int) $u->id, $suspendus, true))
            ->concat($remplacements->pluck('remplacant'))
            ->unique('id')->values();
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
