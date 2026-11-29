<?php

namespace App\Pdf;

use Barryvdh\DomPDF\PDF;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * Réponses PDF communes à tous les modules de GESTOK.
 *
 * Un générateur PDF construit son document (DomPDF) puis le renvoie par
 * ReponsePdf::document(). La même route sert :
 *   - la visionneuse intégrée (resources/views/partials/visionneuse-pdf.blade.php),
 *     qui charge le document par la route sécurisée de l'application, avec la
 *     session de l'utilisateur ;
 *   - le téléchargement direct (?telecharger=1) ;
 *   - l'ouverture classique sans JavaScript.
 *
 * Les autorisations restent celles de la route et du contrôleur (middleware
 * auth, capacités, politiques) : rien n'est contourné. Les documents ne sont
 * jamais mis en cache (navigateur ou intermédiaire).
 */
final class ReponsePdf
{
    /** En-tête envoyé par la visionneuse : les refus sont alors rendus en JSON. */
    public const EN_TETE_VISIONNEUSE = 'X-Visionneuse-Pdf';

    /** Document PDF : affichage intégré, ou pièce jointe si ?telecharger=1. */
    public static function document(PDF $pdf, string $nomFichier, Request $request): Response
    {
        $reponse = $request->boolean('telecharger') ? $pdf->download($nomFichier) : $pdf->stream($nomFichier);

        return self::sansCache($reponse);
    }

    /** Interdit toute mise en cache : un document ne doit jamais être servi à un autre utilisateur. */
    public static function sansCache(Response $reponse): Response
    {
        $reponse->headers->set('Cache-Control', 'no-store, no-cache, must-revalidate, private, max-age=0');
        $reponse->headers->set('Pragma', 'no-cache');
        $reponse->headers->set('Expires', '0');
        $reponse->headers->set('X-Content-Type-Options', 'nosniff');

        return $reponse;
    }

    /** Demande émise par la visionneuse intégrée (chargement en arrière-plan). */
    public static function demandeParVisionneuse(Request $request): bool
    {
        return $request->headers->get(self::EN_TETE_VISIONNEUSE) === '1';
    }

    /**
     * Refus rendu à la visionneuse : aucun document, un message à afficher sur
     * la page d'origine (aucune donnée, critères invalides, erreur technique).
     */
    public static function refus(string $statut, string $message, array $erreurs = [], int $code = 422): JsonResponse
    {
        return self::sansCache(response()->json(array_filter([
            'statut' => $statut,
            'message' => $message,
            'erreurs' => $erreurs,
        ], fn ($v) => $v !== []), $code));
    }
}
