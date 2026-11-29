<?php

namespace App\Http\Controllers\Etats;

use App\Pdf\ReponsePdf;
use Barryvdh\DomPDF\Facade\Pdf;
use Carbon\Carbon;
use Illuminate\Http\Exceptions\HttpResponseException;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Validator;
use Throwable;

/**
 * Génération des états (PDF et Excel) : contrôle des critères, absence de
 * données et erreur technique, décidés côté serveur.
 *
 * - critères invalides : retour à l'écran des états, erreurs affichées,
 *   critères conservés ;
 * - aucune donnée : aucun fichier n'est produit ; retour à l'écran des états
 *   avec un message explicite et les critères conservés ;
 * - erreur technique : journalisée, retour à l'écran des états avec un
 *   message distinct ;
 * - données présentes : génération inchangée.
 *
 * Demande émise par la visionneuse PDF intégrée (ReponsePdf::demandeParVisionneuse) :
 * les trois refus sont rendus en JSON (aucun document, message affiché sur la
 * page d'origine), avec les mêmes messages ; le contrôle et la génération
 * restent une seule requête (aucune double requête).
 */
trait GenereEtats
{
    /** Critères transmis en retour à l'écran des états (préremplissage). */
    private static array $criteresConserves = ['date_debut', 'date_fin', 'agence_id', 'departement_id', 'article_id'];

    /**
     * Valide la période (et les filtres éventuels) d'un état. En cas d'erreur,
     * renvoie à l'écran des états au lieu de la page précédente : le PDF
     * s'ouvrant dans un nouvel onglet, la page précédente n'y affichait rien.
     */
    protected function criteresEtat(Request $request, string $etat, array $reglesFiltres = []): array
    {
        $validateur = Validator::make($request->all(), array_merge([
            'date_debut' => 'required|date',
            'date_fin' => 'required|date|after_or_equal:date_debut',
        ], $reglesFiltres), [
            'date_debut.required' => 'La date de début est obligatoire.',
            'date_debut.date' => 'La date de début est invalide.',
            'date_fin.required' => 'La date de fin est obligatoire.',
            'date_fin.date' => 'La date de fin est invalide.',
            'date_fin.after_or_equal' => 'La date de fin doit être égale ou postérieure à la date de début.',
            '*.exists' => 'Le critère sélectionné est introuvable.',
            '*.integer' => 'Le critère sélectionné est invalide.',
        ]);

        if ($validateur->fails()) {
            throw new HttpResponseException(ReponsePdf::demandeParVisionneuse($request)
                ? ReponsePdf::refus('criteres_invalides', MessagesEtats::CRITERES_INVALIDES, $validateur->errors()->toArray())
                : redirect()->to($this->urlRetourEtat($request, $etat))->withErrors($validateur));
        }

        return $validateur->validated();
    }

    /**
     * Produit un état : $donnees calcule les données une seule fois,
     * $estVide décide de l'absence de données (par défaut : aucune ligne),
     * $generer construit la réponse (PDF ou Excel) à partir des données.
     */
    protected function produireEtat(Request $request, string $etat, callable $donnees, callable $generer, ?callable $estVide = null)
    {
        try {
            $resultat = $donnees();
            $vide = $estVide ? $estVide($resultat) : count($resultat) === 0;

            if ($vide) {
                return ReponsePdf::demandeParVisionneuse($request)
                    ? ReponsePdf::refus('aucune_donnee', MessagesEtats::AUCUNE_DONNEE)
                    : redirect()->to($this->urlRetourEtat($request, $etat))->with('etat_vide', MessagesEtats::AUCUNE_DONNEE);
            }

            return $generer($resultat);
        } catch (HttpResponseException $e) {
            throw $e;
        } catch (Throwable $e) {
            report($e);

            return ReponsePdf::demandeParVisionneuse($request)
                ? ReponsePdf::refus('erreur_technique', MessagesEtats::ERREUR_TECHNIQUE, [], 500)
                : redirect()->to($this->urlRetourEtat($request, $etat))->with('error', MessagesEtats::ERREUR_TECHNIQUE);
        }
    }

    /**
     * Stock initial pertinent à une date de référence (fin de la période).
     *
     * Le stock initial est saisi sur la fiche de l'article, sans date propre ;
     * il ne peut pas exister avant la création de l'article. Pour une date de
     * référence antérieure à cette création, il n'est donc pas compté. Article
     * sans date de création connue : stock initial compté, comme auparavant.
     */
    protected function stockInitialPertinent($article, $dateReference)
    {
        if ($article->created_at !== null
            && $article->created_at->toDateString() > Carbon::parse($dateReference)->toDateString()) {
            return 0;
        }

        return $article->stock_initial;
    }

    /**
     * PDF d'un état, avec le pied de page habituel (date de génération,
     * pagination), servi par la réponse PDF commune (visionneuse, téléchargement,
     * aucun cache).
     */
    protected function pdfEtat(string $vue, array $variables, string $prefixe)
    {
        $pdf = Pdf::loadView($vue, $variables);

        $canvas = $pdf->getDomPDF()->getCanvas();
        $canvas->page_text(25, 820, 'Généré le : '.now()->format('d/m/Y à H:i:s'), null, 9, [0, 0, 0]);
        $canvas->page_text(500, 820, 'Page {PAGE_NUM}/{PAGE_COUNT}', null, 9, [0, 0, 0]);

        return ReponsePdf::document($pdf, $prefixe.'_'.Carbon::now()->format('Ymd_His').'.pdf', request());
    }

    /** Écran des états, rouvert sur l'état demandé avec ses critères. */
    protected function urlRetourEtat(Request $request, string $etat): string
    {
        $criteres = array_filter(
            array_map(fn ($v) => is_scalar($v) ? (string) $v : null, $request->only(self::$criteresConserves)),
            fn ($v) => $v !== null && $v !== ''
        );

        return route('etats.index', ($etat !== '' ? ['etat' => $etat] : []) + $criteres);
    }
}
