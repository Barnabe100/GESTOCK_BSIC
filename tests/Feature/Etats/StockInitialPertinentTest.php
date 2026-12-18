<?php

namespace Tests\Feature\Etats;

use App\Http\Controllers\Etats\MessagesEtats;
use App\Models\Article;
use App\Models\MouvementStock;
use App\Models\User;
use Database\Seeders\RolesAndPermissionsSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\View;
use Tests\TestCase;
use Tests\Support\EtatStockHistorique;

/**
 * États de stock : le stock initial n'est compté que s'il existait à la date
 * de référence (il ne peut pas précéder la création de l'article) ; un stock
 * initial pertinent ou des mouvements suffisent à produire l'état ; les
 * lignes entièrement à zéro restent affichées comme auparavant.
 */
class StockInitialPertinentTest extends TestCase
{
    use RefreshDatabase;

    /** État => [route PDF, vue PDF]. */
    private const ETATS_STOCK = [
        'stock_quantite' => ['etats.stocks.pdf', 'etats.stocks.etat_periode'],
        'stock_valorise' => ['etats.stocks_valorises.pdf', 'etats.stocks.etat_valorise'],
        'stock_final' => ['etats.stock_final.pdf', 'etats.stocks.stock_final'],
    ];

    private User $gestionnaire;

    private Article $avecStockInitial;

    private Article $avecMouvements;

    private Article $aZero;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed(RolesAndPermissionsSeeder::class);
        $this->gestionnaire = User::factory()->create();
        $this->gestionnaire->assignRole('Gestionnaire');

        // Stock initial de 7, sans mouvement, article créé le 01/03/2026.
        $this->avecStockInitial = $this->article('Ramette', 7, '2026-03-01 09:00:00');
        // Sans stock initial, avec une entrée le 10/05/2026, article créé le 01/05/2026.
        $this->avecMouvements = $this->article('Toner', 0, '2026-05-01 09:00:00');
        EtatStockHistorique::mouvement(['article_id' => $this->avecMouvements->id, 'type' => 'ENTREE', 'quantite' => 4, 'prix_unitaire' => 50,
            'motif' => 'Réception', 'date_mouvement' => '2026-05-10']);
        // Ni stock initial ni mouvement : ligne entièrement à zéro.
        $this->aZero = $this->article('Gomme', 0, '2026-01-15 09:00:00');
    }

    private function article(string $libelle, int $stockInitial, string $creeLe): Article
    {
        $a = EtatStockHistorique::fabrique(['libelle' => $libelle, 'stock_initial' => $stockInitial, 'stock_disponible' => $stockInitial, 'prix_unitaire' => 100]);
        $a->forceFill(['created_at' => $creeLe, 'updated_at' => $creeLe])->saveQuietly();

        return $a;
    }

    /** Génère le PDF d'un état et renvoie les lignes transmises à la vue (null si aucun PDF). */
    private function lignes(string $etat, string $debut, string $fin): ?array
    {
        [$route, $vue] = self::ETATS_STOCK[$etat];
        $donnees = null;
        View::composer($vue, function ($v) use (&$donnees) {
            $donnees = $v->getData()['data'];
        });

        $reponse = $this->actingAs($this->gestionnaire)->get(route($route, ['date_debut' => $debut, 'date_fin' => $fin]));
        if ($reponse->headers->get('content-type') !== 'application/pdf') {
            $reponse->assertSessionHas('etat_vide', MessagesEtats::AUCUNE_DONNEE);

            return null;
        }

        return collect($donnees)->keyBy('article')->all();
    }

    public function test_stock_initial_sans_mouvement_produit_l_etat(): void
    {
        // Avril 2026 : la ramette existe (stock initial 7), aucun mouvement nulle part.
        $q = $this->lignes('stock_quantite', '2026-04-01', '2026-04-30');
        $this->assertSame([7, 0, 0, 7], [$q['Ramette']['stock_debut'], (int) $q['Ramette']['entrees'], (int) $q['Ramette']['sorties'], $q['Ramette']['stock_fin']]);
        $this->assertSame(7, $this->lignes('stock_valorise', '2026-04-01', '2026-04-30')['Ramette']['stock_debut_qte']);
        $this->assertSame(7, $this->lignes('stock_final', '2026-04-01', '2026-04-30')['Ramette']['quantite']);

        // Les états de mouvements restent sans données sur cette période.
        foreach (['etats.entrees_stock.pdf', 'etats.sorties_stock.pdf'] as $route) {
            $this->actingAs($this->gestionnaire)->get(route($route, ['date_debut' => '2026-04-01', 'date_fin' => '2026-04-30']))
                ->assertSessionHas('etat_vide', MessagesEtats::AUCUNE_DONNEE);
        }
    }

    public function test_mouvements_produisent_l_etat(): void
    {
        $q = $this->lignes('stock_quantite', '2026-05-01', '2026-05-31');
        $this->assertSame([0, 4, 4], [$q['Toner']['stock_debut'], (int) $q['Toner']['entrees'], $q['Toner']['stock_fin']]);
        $this->assertSame(4, $this->lignes('stock_final', '2026-05-01', '2026-05-31')['Toner']['quantite']);
    }

    public function test_periode_sans_stock_initial_ni_mouvement_affiche_le_message(): void
    {
        // Février 2026 : seule la gomme existe, sans stock initial ni mouvement.
        foreach (array_keys(self::ETATS_STOCK) as $etat) {
            $this->assertNull($this->lignes($etat, '2026-02-01', '2026-02-28'), "$etat : message attendu");
        }
    }

    public function test_periode_anterieure_a_la_constitution_du_stock_initial(): void
    {
        // Décembre 2025 : aucun article n'existait ; avant la correction, l'état affichait le stock initial de 7.
        foreach (array_keys(self::ETATS_STOCK) as $etat) {
            $this->assertNull($this->lignes($etat, '2025-12-01', '2025-12-31'), "$etat : le stock initial n'existait pas encore");
        }

        // Février 2026, avec un mouvement : la ramette (créée le 01/03) figure, mais sans son stock initial.
        EtatStockHistorique::mouvement(['article_id' => $this->aZero->id, 'type' => 'ENTREE', 'quantite' => 1, 'prix_unitaire' => 10,
            'motif' => 'Réception', 'date_mouvement' => '2026-02-10']);
        $q = $this->lignes('stock_quantite', '2026-02-01', '2026-02-28');
        $this->assertSame([0, 0], [$q['Ramette']['stock_debut'], $q['Ramette']['stock_fin']]);
        $this->assertSame(0, $this->lignes('stock_final', '2026-02-01', '2026-02-28')['Ramette']['quantite']);
        $this->assertSame(0, $this->lignes('stock_valorise', '2026-02-01', '2026-02-28')['Ramette']['stock_debut_qte']);
    }

    public function test_date_de_reference_le_jour_meme_de_la_creation(): void
    {
        $this->assertSame(7, $this->lignes('stock_final', '2026-03-01', '2026-03-01')['Ramette']['quantite']);
        $this->assertNull($this->lignes('stock_final', '2026-02-28', '2026-02-28'));
    }

    public function test_lignes_entierement_a_zero_conservees(): void
    {
        // Comportement existant inchangé : tous les articles figurent, y compris ceux entièrement à zéro.
        foreach (['stock_quantite', 'stock_valorise'] as $etat) {
            $lignes = $this->lignes($etat, '2026-05-01', '2026-05-31');
            $this->assertEqualsCanonicalizing(['Ramette', 'Toner', 'Gomme'], array_keys($lignes), $etat);
        }
        $gomme = $this->lignes('stock_quantite', '2026-05-01', '2026-05-31')['Gomme'];
        $this->assertSame([0, 0, 0, 0], [$gomme['stock_debut'], (int) $gomme['entrees'], (int) $gomme['sorties'], $gomme['stock_fin']]);
    }

    public function test_excel_suit_la_meme_regle(): void
    {
        $this->actingAs($this->gestionnaire)->post(route('etats.stocks.excel'), ['date_debut' => '2025-12-01', 'date_fin' => '2025-12-31'])
            ->assertSessionHas('etat_vide', MessagesEtats::AUCUNE_DONNEE);
        $this->actingAs($this->gestionnaire)->post(route('etats.stock_final.excel'), ['date_debut' => '2026-04-01', 'date_fin' => '2026-04-30'])
            ->assertOk()->assertHeader('content-disposition');
    }
}
