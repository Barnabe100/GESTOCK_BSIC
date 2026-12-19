<?php

namespace Tests\Feature;

use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * E1 (R19, R22) : la racine de l'application redirige vers le tableau de
 * bord ; un visiteur non connecté aboutit à la page de connexion. Remplace le
 * test Breeze d'origine, qui attendait une page d'accueil publique (200)
 * inexistante dans GESTOK (la route « / » renvoyait 404).
 */
class ExampleTest extends TestCase
{
    use RefreshDatabase;

    public function test_la_racine_redirige_vers_le_tableau_de_bord(): void
    {
        $this->get('/')->assertRedirect('/dashboard');
    }

    public function test_un_visiteur_non_connecte_aboutit_a_la_page_de_connexion(): void
    {
        $this->followingRedirects()->get('/')->assertOk()->assertSee('name="password"', false);
    }
}
