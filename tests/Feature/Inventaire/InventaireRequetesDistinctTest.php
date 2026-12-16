<?php

namespace Tests\Feature\Inventaire;

use App\Inventaires\Perimetre;
use App\Models\Inventaire;
use App\Models\InventaireLigne;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

/**
 * Correctif de l'erreur MySQL 3065 (« Expression #1 of ORDER BY clause is not
 * in SELECT list … incompatible with DISTINCT ») après la création d'un
 * inventaire. MariaDB (base de test) accepte ces requêtes : la règle de MySQL
 * est donc vérifiée sur le SQL réellement exécuté.
 */
class InventaireRequetesDistinctTest extends TestCase
{
    use OutilsInventaire;
    use RefreshDatabase;

    private array $requetes = [];

    protected function setUp(): void
    {
        parent::setUp();
        $this->preparerInventaire();
        DB::listen(fn ($q) => $this->requetes[] = $q->sql);
    }

    /** Règle MySQL : avec SELECT DISTINCT, chaque colonne triée doit figurer dans la liste sélectionnée. */
    private function assertDistinctCompatiblesMysql(): void
    {
        $verifiees = 0;
        foreach ($this->requetes as $sql) {
            if (! preg_match('/^select distinct (.+?) from .+? order by (.+)$/is', $sql, $m)) {
                continue;
            }
            $verifiees++;
            $selection = $m[1];
            preg_match_all('/`?([a-z_]+)`?\s+(?:asc|desc)/i', $m[2], $tris);
            foreach ($tris[1] as $colonne) {
                $this->assertTrue(
                    $selection === '*' || str_contains($selection, $colonne),
                    "Requête incompatible avec MySQL (erreur 3065) : {$sql}"
                );
            }
        }
        $this->assertGreaterThan(0, $verifiees, 'La requête DISTINCT triée des intervenants doit avoir été exécutée.');
    }

    public function test_creation_d_un_inventaire_general_puis_affichage_sans_erreur_3065(): void
    {
        $a = $this->article('Agrafes', 10);
        $b = $this->article('Bloc-notes', 4);

        $this->actingAs($this->controleur)->followingRedirects()->post(route('inventaires.store'), [
            'type' => Inventaire::TYPE_GENERAL, 'date_debut' => now()->toDateString(), 'date_fin' => now()->toDateString(),
        ])->assertOk()->assertSee('Intervenants GESTOK');

        $i = Inventaire::sole();
        $this->assertSame([$a->id, $b->id], InventaireLigne::where('inventaire_id', $i->id)->orderBy('article_id')->pluck('article_id')->map(fn ($v) => (int) $v)->all());
        $this->assertDistinctCompatiblesMysql();
    }

    public function test_creation_d_un_inventaire_partiel_puis_affichage_sans_erreur_3065(): void
    {
        $a = $this->article('Agrafes', 10);
        $this->article('Bloc-notes', 4);

        $this->actingAs($this->controleur)->followingRedirects()->post(route('inventaires.store'), [
            'type' => Inventaire::TYPE_PARTIEL, 'date_debut' => now()->toDateString(), 'date_fin' => now()->toDateString(), 'articles' => [$a->id],
        ])->assertOk()->assertSee('Inventaire '.Inventaire::sole()->reference);

        $this->assertSame([$a->id], InventaireLigne::pluck('article_id')->map(fn ($v) => (int) $v)->all());
        $this->assertDistinctCompatiblesMysql();
    }

    public function test_recuperation_des_personnes_ayant_compte(): void
    {
        $a = $this->article('Agrafes', 10);
        $b = $this->article('Bloc-notes', 4);
        $c = $this->article('Crayons', 6);
        $i = $this->creer(Inventaire::TYPE_PARTIEL, [$a, $b, $c]);
        $this->demarrer($i);
        $collegue = $this->compte(['ControleurStock']);
        $this->compter($i, [$a->id => '10', $b->id => '4']);
        $this->compter($i, [$c->id => '6'], $collegue);

        // Deux auteurs de comptage, chacun une seule fois, plus le créateur.
        $noms = Perimetre::intervenants($i->fresh());
        $this->assertCount(2, $noms);
        $this->assertContains(trim($collegue->prenom.' '.$collegue->name), $noms->all());
        $this->assertContains(trim($this->controleur->prenom.' '.$this->controleur->name), $noms->all());

        $this->requetes = [];
        $this->actingAs($this->validateur)->get(route('inventaires.show', $i))->assertForbidden(); // brouillon/en comptage : hors périmètre validateur
        $this->actingAs($collegue)->get(route('inventaires.show', $i))->assertOk();
        $this->actingAs($collegue)->get(route('inventaires.comptage', $i))->assertOk();
        $this->soumettre($i);
        $this->actingAs($this->validateur)->get(route('inventaires.validation', $i))->assertOk();
        $this->assertDistinctCompatiblesMysql();

        // Le tri d'affichage des lignes est conservé (libellé d'article).
        $this->assertSame(['Agrafes', 'Bloc-notes', 'Crayons'], $i->fresh()->lignes->pluck('article_libelle')->all());
    }

    public function test_nouvelle_tentative_de_creation_sans_doublon_de_lignes(): void
    {
        $a = $this->article('Agrafes', 10);
        $donnees = ['type' => Inventaire::TYPE_PARTIEL, 'date_debut' => now()->toDateString(), 'date_fin' => now()->toDateString(), 'articles' => [$a->id]];

        $this->actingAs($this->controleur)->from('/inventaires/creer')->post(route('inventaires.store'), $donnees)->assertSessionHas('success');
        // Nouvelle tentative (double clic, ou après l'erreur d'affichage) : refusée, rien n'est dupliqué.
        $this->actingAs($this->controleur)->from('/inventaires/creer')->post(route('inventaires.store'), $donnees)->assertSessionHas('error');
        $this->actingAs($this->controleur)->from('/inventaires/creer')->post(route('inventaires.store'), ['type' => Inventaire::TYPE_GENERAL] + $donnees)->assertSessionHas('error');

        $this->assertSame(1, Inventaire::count());
        $this->assertSame(1, InventaireLigne::where('article_id', $a->id)->count());
    }
}
