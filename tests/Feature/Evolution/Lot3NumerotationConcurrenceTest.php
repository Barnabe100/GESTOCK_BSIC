<?php

namespace Tests\Feature\Evolution;

use App\Models\Demande;
use App\Models\User;
use Illuminate\Foundation\Testing\DatabaseMigrations;
use Symfony\Component\Process\Process;
use Tests\Support\ExigeBaseDeTestIsolee;
use Tests\TestCase;

/**
 * Lot 3 (D12, scénario 34) : créations SIMULTANÉES de demandes par plusieurs
 * processus PHP, chacun avec sa propre connexion MySQL. Les numéros DEM doivent
 * être tous différents, sans erreur ni interblocage.
 *
 * DatabaseMigrations : les données doivent être validées pour être visibles
 * des autres connexions (base de test locale et jetable uniquement).
 */
class Lot3NumerotationConcurrenceTest extends TestCase
{
    use DatabaseMigrations;
    use ExigeBaseDeTestIsolee;

    public function test_34_numerotation_concurrente_sans_doublon(): void
    {
        $this->exigerBaseDeTestIsolee();
        $demandeur = User::factory()->create();
        $depart = microtime(true) + 2.0;
        $processus = 6;
        $parProcessus = 8;

        $script = <<<'PHP'
require getenv('APP_BASE').'/vendor/autoload.php';
$app = require getenv('APP_BASE').'/bootstrap/app.php';
$app->make(Illuminate\Contracts\Console\Kernel::class)->bootstrap();
// Départ synchronisé de tous les processus.
while (microtime(true) < (float) getenv('C_DEPART')) { usleep(1000); }
$numeros = [];
for ($i = 0; $i < (int) getenv('C_NOMBRE'); $i++) {
    $numeros[] = Illuminate\Support\Facades\DB::transaction(function () {
        $d = App\Models\Demande::create(['date' => now()->toDateString(), 'objet' => 'Concurrence', 'statut' => 'En préparation',
            'user_id' => (int) getenv('C_UTILISATEUR')]);
        usleep(random_int(0, 20000)); // la transaction reste ouverte un court instant
        return $d->numero;
    });
}
echo json_encode($numeros)."\n";
PHP;

        $lances = [];
        for ($p = 0; $p < $processus; $p++) {
            $proc = new Process([PHP_BINARY, '-r', $script], base_path(), [
                'APP_BASE' => base_path(), 'APP_ENV' => 'testing', 'DB_CONNECTION' => 'mysql',
                'DB_DATABASE' => config('database.connections.mysql.database'),
                'DB_PORT' => (string) config('database.connections.mysql.port'),
                'C_DEPART' => (string) $depart, 'C_NOMBRE' => (string) $parProcessus, 'C_UTILISATEUR' => (string) $demandeur->id,
            ], null, 120);
            $proc->start();
            $lances[] = $proc;
        }

        $numeros = [];
        foreach ($lances as $proc) {
            $proc->wait();
            $this->assertTrue($proc->isSuccessful(), $proc->getErrorOutput().$proc->getOutput());
            $numeros = array_merge($numeros, json_decode(trim($proc->getOutput()), true));
        }

        $total = $processus * $parProcessus;
        $this->assertCount($total, $numeros);
        $this->assertCount($total, array_unique($numeros), 'Aucun doublon de numéro.');
        $annee = now()->format('Y');
        $attendus = array_map(fn ($n) => sprintf('DEM-%s-%06d', $annee, $n), range(1, $total));
        sort($numeros);
        $this->assertSame($attendus, $numeros, 'Séquence continue, sans trou ni doublon, en l’absence d’annulation.');
        $this->assertSame($total, Demande::count());
        $this->assertSame($total, Demande::distinct()->count('numero'));
    }
}
