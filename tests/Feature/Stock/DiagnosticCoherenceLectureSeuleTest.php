<?php

namespace Tests\Feature\Stock;

use App\Models\Article;
use Illuminate\Foundation\Testing\DatabaseMigrations;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;
use Tests\Support\EtatStockHistorique;

/**
 * H2a : hors transaction (exécution réelle de la commande), la lecture a lieu
 * dans une transaction déclarée READ ONLY, annulée à la fin. DatabaseMigrations :
 * aucune transaction de test ne l'enveloppe.
 */
class DiagnosticCoherenceLectureSeuleTest extends TestCase
{
    use DatabaseMigrations;

    public function test_transaction_en_lecture_seule_hors_tests_transactionnels(): void
    {
        $a = EtatStockHistorique::fabrique(['stock_initial' => 3, 'stock_disponible' => 5]);
        $requetes = [];
        DB::listen(function ($q) use (&$requetes) {
            $requetes[] = $q->sql;
        });

        $this->assertSame(0, DB::transactionLevel());
        $this->artisan('gestok:stock:diagnostic-coherence')->expectsOutputToContain('Articles en anomalie')->assertExitCode(0);

        $this->assertContains('SET TRANSACTION READ ONLY', $requetes);
        $this->assertSame(0, DB::transactionLevel(), 'Transaction annulée à la fin');
        $this->assertSame([3, 5], [(int) $a->fresh()->stock_initial, (int) $a->fresh()->stock_disponible]);
    }
}
