<?php

namespace Tests\Feature\Finalisation2026;

use Illuminate\Session\ArraySessionHandler;
use Illuminate\Session\Store;
use Illuminate\Support\Str;
use Tests\TestCase;

/**
 * Mission complémentaire, point 6 : sessions enregistrées en JSON (Laravel
 * 13). Une session ouverte avant la mise à jour (format PHP sérialisé) est
 * simplement ignorée : aucune erreur, l'utilisateur est déconnecté et doit
 * se reconnecter ; aucune donnée métier n'est stockée en session.
 */
class F6SessionsJsonTest extends TestCase
{
    public function test_serialisation_json_par_defaut(): void
    {
        $this->assertSame('json', config('session.serialization'));
    }

    public function test_une_ancienne_session_php_est_ignoree_sans_erreur(): void
    {
        $handler = new ArraySessionHandler(120);
        $id = Str::random(40);
        $cleConnexion = 'login_web_'.sha1(\Illuminate\Auth\SessionGuard::class);
        // Session écrite par la version précédente (sérialisation PHP).
        $handler->write($id, serialize(['_token' => 'ancien', $cleConnexion => 42, 'url' => ['intended' => '/dashboard']]));

        $session = new Store('gestok_session', $handler, $id, 'json');
        $session->start();

        $this->assertNull($session->get($cleConnexion), 'L’ancienne connexion n’est pas reprise : reconnexion nécessaire.');
        $this->assertNull($session->get('url'));
        $this->assertNotSame('ancien', $session->token(), 'Un nouveau jeton CSRF est émis.');
    }

    public function test_apres_reconnexion_la_session_json_fonctionne(): void
    {
        $handler = new ArraySessionHandler(120);
        $id = Str::random(40);
        $session = new Store('gestok_session', $handler, $id, 'json');
        $session->start();
        $session->put('login_web_x', 7);
        $session->save();

        $this->assertIsArray(json_decode($handler->read($id), true), 'Session enregistrée en JSON.');
        $relue = new Store('gestok_session', $handler, $id, 'json');
        $relue->start();
        $this->assertSame(7, $relue->get('login_web_x'));
    }

    public function test_un_visiteur_deconnecte_est_redirige_vers_la_connexion(): void
    {
        $this->get('/dashboard')->assertRedirect('/login');
        $this->assertGuest();
    }
}
