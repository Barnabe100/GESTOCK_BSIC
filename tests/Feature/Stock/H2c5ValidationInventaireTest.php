<?php

namespace Tests\Feature\Stock;

use App\Etats\Valorisation;
use App\Inventaires\JournalInventaires;
use App\Models\HistoriqueInventaire;
use App\Models\Inventaire;
use App\Models\MouvementStock;
use App\Stock\OrigineMouvement;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\Feature\Inventaire\OutilsInventaire;
use Tests\TestCase;
use Tests\Support\EtatStockHistorique;

/**
 * H2c-5 : validation des inventaires (GestionInventaires::valider) migrée vers
 * RegistreStock. Caractérisation écrite et exécutée AVANT la migration
 * (comportement d'origine), rejouée APRÈS. Les règles fonctionnelles sont
 * couvertes par tests/Feature/Inventaire (17 tests de validation, circuit,
 * corrections finales, sécurité) ; ce fichier fige en un seul scénario les
 * écritures exactes (mouvements, projection, journal, CMUP).
 */
class H2c5ValidationInventaireTest extends TestCase
{
    use OutilsInventaire;
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->preparerInventaire();
    }

    public function test_ecritures_exactes_surplus_manque_ecart_nul_realignement_journal_et_cmup(): void
    {
        $surplus = $this->article('Surplus', 10, 100);
        $manque = $this->article('Manque', 10, 100);
        $this->entree($manque, 10, 160, now()->subDays(3)->toDateString());     // CMUP 130, registre 20
        $nul = $this->article('Nul', 5, 100);
        $realigne = $this->article('Réaligné', 10, 100);
        EtatStockHistorique::ecrire($realigne->id, ['stock_disponible' => 14]);   // écart historique +4

        $i = $this->creer(Inventaire::TYPE_PARTIEL, [$surplus, $manque, $nul, $realigne]);
        $this->demarrer($i);
        $this->compter($i, [$surplus->id => 12, $manque->id => 17, $nul->id => 5,
            $realigne->id => ['quantite' => '9', 'regularisation_presente' => '1', 'regularisation' => '1', 'motif_regularisation' => 'Écart historique constaté']])->assertSessionHas('success');
        $this->soumettre($i)->assertSessionHas('success');
        $jour = now()->toDateString();

        $this->valider($i)->assertRedirect(route('inventaires.show', $i))
            ->assertSessionHas('success', 'Inventaire validé : 3 mouvement(s) d’ajustement, 1 régularisation(s) de projection, 0 ligne(s) non comptée(s) sans mouvement.');

        // Mouvements AJUSTEMENT, champ par champ.
        $lu = fn ($a) => MouvementStock::where('article_id', $a->id)->where('type', 'AJUSTEMENT')->sole();
        foreach ([[$surplus, '+', 2, 'surplus'], [$manque, '-', 3, 'manque'], [$realigne, '-', 1, 'manque']] as [$a, $sens, $q, $libelle]) {
            $m = $lu($a);
            $this->assertSame([$this->validateur->id, $sens, $q, 'Ajustement d’inventaire '.$i->reference.' ('.$libelle.')', OrigineMouvement::INVENTAIRE,
                (int) $i->id, $i->reference, (int) $this->ligne($i, $a)->id, $jour, null],
                [(int) $m->user_id, $m->sens, (int) $m->quantite, $m->motif, $m->source_type, (int) $m->source_id, $m->reference_source,
                    (int) $m->inventaire_ligne_id, substr((string) $m->date_mouvement, 0, 10), $m->prix_unitaire]);
            $this->assertSame($m->id, (int) $this->ligne($i, $a)->mouvement_id);
        }
        $this->assertSame(0, MouvementStock::where('article_id', $nul->id)->count(), 'Écart nul : aucun mouvement.');

        // Projection : même variation (écart historique conservé), sauf réalignement demandé.
        $this->assertSame([12, 12], [(int) $surplus->fresh()->stock_disponible, $this->registre($surplus)]);
        $this->assertSame([17, 17], [(int) $manque->fresh()->stock_disponible, $this->registre($manque)]);
        $this->assertSame([5, 5], [(int) $nul->fresh()->stock_disponible, $this->registre($nul)]);
        $this->assertSame([9, 9], [(int) $realigne->fresh()->stock_disponible, $this->registre($realigne)], 'Réalignement : projection = registre après ajustement.');
        $lr = $this->ligne($i, $realigne);
        $this->assertSame([-1, 14, 9], [(int) $lr->ajustement, (int) $lr->projection_avant_regularisation, (int) $lr->projection_apres_regularisation]);

        // Journal : un AJUSTEMENT par mouvement, une RÉGULARISATION, une VALIDATION ; statut.
        $actions = HistoriqueInventaire::where('inventaire_id', $i->id)->pluck('action')->countBy()->all();
        $this->assertSame([3, 1, 1], [$actions[JournalInventaires::AJUSTEMENT] ?? 0, $actions[JournalInventaires::REGULARISATION_PROJECTION] ?? 0, $actions[JournalInventaires::VALIDATION] ?? 0]);
        $this->assertSame([Inventaire::VALIDE, $this->validateur->id], [$i->fresh()->statut, (int) $i->fresh()->valide_par]);

        // CMUP : manque sorti au CMUP courant (130), CMUP inchangé.
        $v = Valorisation::pour([$manque->fresh()]);
        $this->assertEqualsWithDelta(130.0, $v->cmupA($manque->id, $jour), 0.001);
        $this->assertEqualsWithDelta(390.0, $v->valeurMouvement($lu($manque)->id), 0.001);
    }

    /** Après migration : écritures uniquement par le registre, contrôles sur le registre relu sous verrou. */
    public function test_la_validation_ecrit_et_controle_par_le_registre(): void
    {
        $methode = new \ReflectionMethod(\App\Inventaires\GestionInventaires::class, 'valider');
        $lignes = file($methode->getFileName());
        $corps = implode('', array_slice($lignes, $methode->getStartLine() - 1, $methode->getEndLine() - $methode->getStartLine() + 1));

        foreach (['new RegistreStock()', '->verrouiller(', '->ajusterParInventaire(', '->realignerProjectionParInventaire(', '->controler($comptees, $articles, $registre)'] as $attendu) {
            $this->assertStringContainsString($attendu, $corps);
        }
        // (« stock_disponible » reste présent comme clé des données du journal, qui ne sont pas des écritures de stock.)
        foreach (['MouvementStock::', "update(['stock_disponible'", "where('stock_disponible'", 'increment(', 'decrement(', 'Article::whereIn', 'Article::whereKey', 'lockForUpdate()->get()->keyBy'] as $interdit) {
            $this->assertStringNotContainsString($interdit, $corps, "Encore présent : {$interdit}");
        }
    }
}
