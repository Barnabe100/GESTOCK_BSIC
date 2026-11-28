<?php

namespace App\Http\Controllers\Etats;

use App\Http\Controllers\Controller;
use App\Models\Article;
use App\Models\Commande;
use App\Models\Demande;
use App\Models\Departement;
use App\Models\Agence;
use Barryvdh\DomPDF\Facade\Pdf;
use Illuminate\Http\Request;
use Maatwebsite\Excel\Facades\Excel;
use App\Exports\Etats\DemandesParAgenceExport;
use App\Exports\Etats\DemandesValideesExport;
use App\Exports\Etats\DemandesParServiceExport;
use App\Exports\Etats\DemandesParDepartementExport;
use Carbon\Carbon;

class EtatDemandeController extends Controller
{
    use GenereEtats;

    // 🔥 PAGE PRINCIPALE
    public function index()
    {


        $departements = Departement::orderBy('nom')->get();
        $articles = Article::whereHas(

            'mouvementsStock',

            function ($query) {

                $query->whereIn(
                    'type',
                    [
                        'SORTIE',
                        'REBUT'
                    ]
                );
            }

        )
            ->whereNotNull(
                'prix_unitaire'
            )
            ->where(
                'stock_disponible',
                '>',
                0
            )
            ->orderBy(
                'libelle'
            )
            ->get();

        $agences = Agence::whereHas(
            'users.demandes',

            function ($query) {

                $query->where(
                    'statut',
                    'Livrée - Demande clôturée'
                );
            }

        )
            ->orderBy('nom')
            ->get();
        $agences = Agence::where(
            'archiver',
            0
        )->orderBy('nom')->get();

        // Retour d'une génération sans données ou refusée : état à rouvrir et critères à reprendre.
        $retourEtat = null;
        $etat = request()->query('etat');
        if (is_string($etat) && isset(MessagesEtats::ETATS[$etat])) {
            [$modale, $champDebut, $champFin, $filtre] = MessagesEtats::ETATS[$etat];
            $valeur = fn ($cle) => is_scalar(request()->query($cle)) ? (string) request()->query($cle) : '';
            $retourEtat = [
                'modale' => $modale,
                'champs' => array_filter([
                    $champDebut => $valeur('date_debut'),
                    $champFin => $valeur('date_fin'),
                ] + ($filtre ? [$filtre[1] => $valeur($filtre[0])] : []), fn ($v) => $v !== ''),
            ];
        }

        return view(
            'etats.index',
            compact('agences', 'articles', 'departements', 'retourEtat')
        );
    }

    // 🔥 EXCEL
    public function demandesParAgenceExcel(
        Request $request
    ) {
        $c = $this->criteresEtat($request, 'demandes_agence', ['agence_id' => 'nullable|integer|exists:agences,id']);

        return $this->produireEtat($request, 'demandes_agence',
            fn () => $this->requeteDemandesParAgence($c)->exists(),
            fn () => Excel::download(
                new DemandesParAgenceExport(
                    $c['date_debut'],
                    $c['date_fin'],
                    $c['agence_id'] ?? null
                ),
                'demandes_par_agence_' . Carbon::now()->format('Ymd_His') . '.xlsx'
            ),
            fn ($existe) => ! $existe
        );
    }

    // 🔥 PDF
    public function demandesParAgencePdf(
        Request $request
    ) {
        $c = $this->criteresEtat($request, 'demandes_agence', ['agence_id' => 'nullable|integer|exists:agences,id']);

        return $this->produireEtat($request, 'demandes_agence',
            fn () => $this->requeteDemandesParAgence($c)
                ->get()
                ->sortBy(function ($demande) {
                    return
                        $demande->user->agence->nom
                        ?? '';
                }),
            fn ($demandes) => $this->pdfEtat('etats.demandes.demandes_par_agence', [
                'demandes' => $demandes,
                'dateDebut' => $c['date_debut'],
                'dateFin' => $c['date_fin'],
            ], 'demandes_par_agence')
        );
    }

    /** Demandes livrées et clôturées de la période, filtre agence optionnel (mêmes critères que l'export Excel). */
    private function requeteDemandesParAgence(array $c)
    {
        $query = Demande::with([
            'user.agence',
            'articles.article',
            'articles.article.categorie'
        ])
            ->where('archiver', 0)
            ->where('statut', 'Livrée - Demande clôturée')
            ->whereBetween(
                'date',
                [
                    $c['date_debut'],
                    $c['date_fin']
                ]
            );

        // filtre agence optionnel
        if (
            !empty($c['agence_id'])
        ) {

            $query->whereHas(
                'user',
                function ($q)
                use ($c) {

                    $q->where(
                        'agence_id',
                        $c['agence_id']
                    );
                }
            );
        }

        return $query;
    }
    /*
      |--------------------------------------------------------------------------
      | DEMANDES VALIDÉES
      |--------------------------------------------------------------------------
      */

    // 🔥 EXCEL
    public function demandesValideesExcel()
    {
        return Excel::download(
            new DemandesValideesExport,
            'demandes_validees_' . Carbon::now()->format('Ymd_His') . '.xlsx'
        );
    }

    // 🔥 PDF
    public function demandesValideesPdf()
    {
        $demandes = Demande::with('user')
            ->where('validation', 1)
            ->where('archiver', 0)
            ->get();

        $pdf = Pdf::loadView(
            'etats.demandes.demandes_validees',
            compact('demandes')
        );

        $canvas = $pdf->getDomPDF()->getCanvas();

        $canvas->page_text(
            25,
            820,
            "Généré le : " . now()->format('d/m/Y à H:i:s'),
            null,
            9,
            [0, 0, 0]
        );

        $canvas->page_text(
            500,
            820,
            "Page {PAGE_NUM}/{PAGE_COUNT}",
            null,
            9,
            [0, 0, 0]
        );

        return $pdf->stream(
            'demandes_validees_' . Carbon::now()->format('Ymd_His') . '.pdf'
        );
    }


    public function demandesParServiceExcel()
    {
        return Excel::download(
            new DemandesParServiceExport,
            'demandes_par_service_' . Carbon::now()->format('Ymd_His') . '.xlsx'
        );
    }

    public function demandesParServicePdf()
    {
        $demandes = Demande::with([
            'user.service'
        ])
            ->where('archiver', 0)
            ->get();

        $pdf = Pdf::loadView(
            'etats.demandes.demandes_par_service',
            compact('demandes')
        );

        $canvas = $pdf->getDomPDF()->getCanvas();

        $canvas->page_text(
            25,
            820,
            "Généré le : " . now()->format('d/m/Y à H:i:s'),
            null,
            9,
            [0, 0, 0]
        );

        $canvas->page_text(
            500,
            820,
            "Page {PAGE_NUM}/{PAGE_COUNT}",
            null,
            9,
            [0, 0, 0]
        );

        return $pdf->stream(
            'demandes_par_service_' . Carbon::now()->format('Ymd_His') . '.pdf'
        );
    }

    /*
    |--------------------------------------------------------------------------
    | DEMANDES PAR DEPARTEMENT
    |--------------------------------------------------------------------------
    */

    public function demandesParDepartementExcel(
        Request $request
    ) {
        $c = $this->criteresEtat($request, 'demandes_departement', ['departement_id' => 'nullable|integer|exists:departements,id']);

        return $this->produireEtat($request, 'demandes_departement',
            fn () => $this->requeteDemandesParDepartement($c)->exists(),
            fn () => Excel::download(
                new DemandesParDepartementExport(
                    $c['date_debut'],
                    $c['date_fin'],
                    $c['departement_id'] ?? null
                ),
                'demandes_par_departement_' . Carbon::now()->format('Ymd_His') . '.xlsx'
            ),
            fn ($existe) => ! $existe
        );
    }

    public function demandesParDepartementPdf(
        Request $request
    ) {
        $c = $this->criteresEtat($request, 'demandes_departement', ['departement_id' => 'nullable|integer|exists:departements,id']);

        return $this->produireEtat($request, 'demandes_departement',
            fn () => $this->requeteDemandesParDepartement($c)
                ->get()
                ->sortBy(
                    function ($demande) {
                        return
                            $demande
                            ->user
                            ->departement
                            ->nom
                            ?? '';
                    }
                ),
            fn ($demandes) => $this->pdfEtat('etats.demandes.demandes_par_departement', [
                'demandes' => $demandes,
                'dateDebut' => $c['date_debut'],
                'dateFin' => $c['date_fin'],
            ], 'demandes_par_departement')
        );
    }

    /** Demandes livrées et clôturées de la période, filtre département optionnel (mêmes critères que l'export Excel). */
    private function requeteDemandesParDepartement(array $c)
    {
        $query = Demande::with([
            'user.departement',
            'articles.article.categorie'
        ])
            ->where('archiver', 0)
            ->where('statut', 'Livrée - Demande clôturée')
            ->whereBetween(
                'date',
                [
                    $c['date_debut'],
                    $c['date_fin']
                ]
            );

        /*
        Filtre département optionnel
        */
        if (
            !empty($c['departement_id'])
        ) {

            $query->whereHas(
                'user',
                function ($q)
                use ($c) {

                    $q->where(
                        'departement_id',
                        $c['departement_id']
                    );
                }
            );
        }

        return $query;
    }
}
