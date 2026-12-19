<?php

namespace App\Http\Middleware;

use Illuminate\Foundation\Http\Middleware\PreventRequestForgery as Middleware;

/**
 * Protection contre la falsification de requêtes (CSRF).
 *
 * Laravel 13 : hérite de PreventRequestForgery, qui vérifie le jeton CSRF ET
 * l'origine de la requête (en-tête Sec-Fetch-Site). Le nom de la classe est
 * conservé (groupe « web » du noyau, tests de sécurité).
 */
class VerifyCsrfToken extends Middleware
{
    /**
     * The URIs that should be excluded from CSRF verification.
     *
     * @var array<int, string>
     */
    protected $except = [
        //
    ];
}
