<?php

namespace App\TableauxDeBord\Espaces;

use App\Demandes\JournalDemandes;
use App\Models\Demande;
use App\Models\HistoriqueDemande;
use App\Models\User;
use App\TableauxDeBord\Indicateurs;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;

/**
 * Tableau de bord du Demandeur (A1 à A7, A-P1).
 *
 * Données : SES demandes uniquement ; pour les collègues, seules les demandes
 * qu'il est autorisé à réceptionner (règle existante peutConfirmerReception),
 * réduites à trois champs (numéro, collègue, date de livraison) et à
 * l'identifiant public du lien. Aucun stock, montant ni indicateur global.
 */
final class Demandeur implements Espace
{
    /** Avancement en cinq étapes (A3) : index de l'étape en cours. */
    private const ETAPE_DU_STATUT = [
        'En préparation' => 0,
        'En attente supérieur' => 1,
        'En attente gestionnaire' => 2,
        'En attente validation finale' => 3,
        'En attente accord demandeur' => 3,
        'En attente livraison' => 4,
        'En attente réception demandeur' => 4,
    ];

    private const LIBELLE_ETAPE = [
        'En préparation' => ['En préparation', 'secondary'],
        'En attente supérieur' => ['Supérieur', 'warning'],
        'En attente gestionnaire' => ['Gestionnaire', 'info'],
        'En attente validation finale' => ['Validation finale', 'dark'],
        'En attente accord demandeur' => ['Accord demandeur', 'dark'],
        'En attente livraison' => ['Livraison', 'primary'],
        'En attente réception demandeur' => ['À réceptionner', 'success'],
    ];

    public function donnees(User $u, Request $requete): array
    {
        $miennes = fn () => Demande::where('user_id', $u->id)->where('archiver', 0);

        $enCours = $miennes()->with('historique')->where('statut', '!=', Indicateurs::CLOTUREE)->orderByDesc('id')->get();
        $journal = app(JournalDemandes::class);

        // D2 : seuls les rejets à corriger par le demandeur (le rejet final revient au gestionnaire).
        $rejets = $enCours->filter(fn (Demande $d) => $journal->rejetACorrigerParLeDemandeur($d) !== null)->values();
        $idsRejetes = $rejets->pluck('id')->all();

        $parStatut = $enCours->countBy('statut');

        $donnees = [
            'rejets' => $rejets->map(function (Demande $d) use ($journal) {
                $motif = $journal->rejetACorrigerParLeDemandeur($d);

                return ['ulid' => $d->ulid, 'numero' => $d->numero, 'objet' => $d->objet, 'motif' => $motif->motif,
                    'etape' => $motif->libelleEtape(), 'date' => Carbon::parse($motif->created_at)];
            })->all(),
            'indicateurs' => [
                'preparation' => (int) ($parStatut['En préparation'] ?? 0),
                'rejetees' => count($idsRejetes),
                'validation' => (int) collect(Indicateurs::EN_VALIDATION)->sum(fn ($s) => $parStatut[$s] ?? 0),
                'validation_detail' => [
                    'supérieur' => (int) ($parStatut['En attente supérieur'] ?? 0),
                    'gestionnaire' => (int) ($parStatut['En attente gestionnaire'] ?? 0),
                    'validation finale' => (int) ($parStatut['En attente validation finale'] ?? 0) + (int) ($parStatut['En attente accord demandeur'] ?? 0),
                ],
                'a_receptionner' => (int) ($parStatut['En attente réception demandeur'] ?? 0),
                'livraison' => (int) ($parStatut['En attente livraison'] ?? 0),
                'cloturees' => Indicateurs::clotureesAnnee($miennes(), now()->year),
                'annee' => now()->year,
            ],
            'en_cours' => $enCours->map(function (Demande $d) use ($idsRejetes) {
                $dernier = $d->historique->sortByDesc('id')->first();
                $rejet = in_array($d->id, $idsRejetes, true);

                return [
                    'ulid' => $d->ulid,
                    'numero' => $d->numero,
                    'objet' => $d->objet,
                    'etape' => $rejet ? ['À corriger', 'danger'] : (self::LIBELLE_ETAPE[$d->statut] ?? [$d->statut, 'secondary']),
                    'avancement' => self::ETAPE_DU_STATUT[$d->statut] ?? 0,
                    'rejet' => $rejet,
                    'a_receptionner' => $d->statut === 'En attente réception demandeur',
                    'derniere_action' => $dernier ? ['date' => Carbon::parse($dernier->created_at), 'libelle' => $dernier->libelleAction()] : null,
                ];
            })->all(),
            'collegues' => $this->receptionsCollegues($u),
            'activites' => HistoriqueDemande::with('demande')
                ->whereIn('demande_id', $miennes()->select('id'))
                ->orderByDesc('id')->take(Indicateurs::APERCU)->get()
                ->map(fn (HistoriqueDemande $h) => [
                    'date' => Carbon::parse($h->created_at),
                    'numero' => $h->demande?->numero,
                    'libelle' => $h->libelleAction(),
                    'auteur' => $h->auteur,
                    'rejet' => $h->estUnRejet(),
                ])->all(),
            'cloturees' => $miennes()->where('statut', Indicateurs::CLOTUREE)->orderByDesc('date_reception')->orderByDesc('id')->take(Indicateurs::APERCU)->get()
                ->map(fn (Demande $d) => ['ulid' => $d->ulid, 'numero' => $d->numero, 'objet' => $d->objet, 'date' => $d->date_reception ? Carbon::parse($d->date_reception) : null])->all(),
        ];

        // Présentation compacte : au plus trois lignes par liste ; le total
        // réel permet le lien « Voir tout » vers la liste existante.
        $donnees['totaux'] = [
            'rejets' => count($donnees['rejets']),
            'en_cours' => count($donnees['en_cours']),
            'collegues' => count($donnees['collegues']),
            'activites' => HistoriqueDemande::whereIn('demande_id', $miennes()->select('id'))->count(),
            'cloturees' => $miennes()->where('statut', Indicateurs::CLOTUREE)->count(),
        ];
        foreach (['rejets', 'en_cours', 'collegues'] as $liste) {
            $donnees[$liste] = array_slice($donnees[$liste], 0, Indicateurs::APERCU);
        }

        return $donnees;
    }

    /**
     * A1 et A-P1 : demandes de collègues à réceptionner (règle existante :
     * même agence OU même département, statut « En attente réception
     * demandeur »), réduites au numéro, au collègue et à la date de livraison.
     */
    private function receptionsCollegues(User $u): array
    {
        if ($u->agence_id === null && $u->departement_id === null) {
            return [];
        }

        return Demande::with('user')
            ->where('archiver', 0)
            ->where('statut', 'En attente réception demandeur')
            ->where('user_id', '!=', $u->id)
            ->whereHas('user', fn ($q) => $q->where(function ($s) use ($u) {
                if ($u->agence_id !== null) {
                    $s->orWhere('agence_id', $u->agence_id);
                }
                if ($u->departement_id !== null) {
                    $s->orWhere('departement_id', $u->departement_id);
                }
            }))
            ->orderBy('date_livraison')->orderBy('id')->get()
            // Garde : même règle que la confirmation (aucune divergence possible).
            ->filter(fn (Demande $d) => $u->peutConfirmerReception($d))
            ->map(fn (Demande $d) => [
                'ulid' => $d->ulid,
                'numero' => $d->numero,
                'collegue' => Indicateurs::nomCourt($d->user),
                'livree_le' => $d->date_livraison ? Carbon::parse($d->date_livraison) : null,
            ])->values()->all();
    }

    /** Compteur : rejets actifs à corriger et demandes à réceptionner. */
    public function compteur(User $u): ?int
    {
        $m = Indicateurs::mesDemandes($u);

        return ($m['rejets'] + $m['reception']) ?: null;
    }
}
