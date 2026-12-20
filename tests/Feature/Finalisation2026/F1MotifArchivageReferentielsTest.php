<?php

namespace Tests\Feature\Finalisation2026;

use App\Models\Agence;
use App\Models\Categorie;
use App\Models\Departement;
use App\Models\HistoriqueReferentiel;
use App\Models\Service;
use App\Models\TypeArticle;
use App\Models\User;
use App\Parametrage\ArchivageReferentiels;
use App\Parametrage\RefusArchivage;
use Database\Seeders\RolesAndPermissionsSeeder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Foundation\Testing\RefreshDatabase;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\Support\EtatStockHistorique;
use Tests\TestCase;

/**
 * Mission complémentaire, point 1 : tout archivage d'un référentiel (article,
 * catégorie, type d'article, département, service) exige un motif,
 * contrôlé côté serveur, et le consigne au journal des référentiels avec
 * l'auteur, la date, le référentiel, l'enregistrement et l'action. Un refus
 * ne laisse aucune modification ; la réactivation reste tracée, sans motif
 * obligatoire.
 */
class F1MotifArchivageReferentielsTest extends TestCase
{
    use RefreshDatabase;

    private User $admin;

    private User $gestionnaire;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed(RolesAndPermissionsSeeder::class);
        $this->admin = User::factory()->create(['prenom' => 'Awa', 'name' => 'Admin']);
        $this->admin->assignRole('SuperAdmin');
        $this->gestionnaire = User::factory()->create(['prenom' => 'Paul', 'name' => 'Gestion']);
        $this->gestionnaire->assignRole('Gestionnaire');
    }

    /** @return array<string, array{string, string, string, string}> type journal, préfixe de route, acteur, libellé */
    public static function referentiels(): array
    {
        return [
            'article' => ['article', 'articles', 'gestionnaire', 'Agrafeuse de bureau'],
            'categorie' => ['categorie', 'categories', 'gestionnaire', 'Fournitures'],
            'type d’article' => ['type_article', 'type-articles', 'gestionnaire', 'Consommable'],
            'departement' => ['departement', 'departements', 'admin', 'Comptabilité'],
            'service' => ['service', 'services', 'admin', 'Paie'],
        ];
    }

    private function creer(string $type, string $libelle): Model
    {
        return match ($type) {
            'article' => EtatStockHistorique::fabrique(['libelle' => $libelle, 'stock_disponible' => 0, 'stock_initial' => 0]),
            'categorie' => Categorie::factory()->create(['libelle' => $libelle]),
            'type_article' => TypeArticle::factory()->create(['libelle' => $libelle]),
            'departement' => Departement::factory()->create(['nom' => $libelle, 'agence_id' => Agence::factory()->create()->id]),
            'service' => Service::factory()->create(['nom' => $libelle]),
        };
    }

    #[DataProvider('referentiels')]
    public function test_motif_absent_vide_ou_trop_long_refuse_sans_aucune_modification(string $type, string $route, string $acteur, string $libelle): void
    {
        $objet = $this->creer($type, $libelle);
        $avant = HistoriqueReferentiel::count();

        foreach ([[], ['motif_archivage' => ''], ['motif_archivage' => "   \t  "], ['motif_archivage' => null]] as $donnees) {
            $this->actingAs($this->{$acteur})->from(route("{$route}.index"))->delete(route("{$route}.destroy", $objet->id), $donnees)
                ->assertRedirect(route("{$route}.index"))->assertSessionHas('error', ArchivageReferentiels::MESSAGE_MOTIF_OBLIGATOIRE);
        }
        $this->actingAs($this->{$acteur})->from(route("{$route}.index"))->delete(route("{$route}.destroy", $objet->id), ['motif_archivage' => str_repeat('x', 1001)])
            ->assertSessionHas('error', 'Le motif de l’archivage ne doit pas dépasser 1 000 caractères.');

        $this->assertSame(0, (int) $objet->fresh()->archiver, 'Aucune modification après un refus.');
        $this->assertSame($avant, HistoriqueReferentiel::count(), 'Aucune trace après un refus.');
    }

    #[DataProvider('referentiels')]
    public function test_archivage_avec_motif_journalise_auteur_date_referentiel_enregistrement_et_action(string $type, string $route, string $acteur, string $libelle): void
    {
        $this->travelTo(now()->setTime(10, 15, 0));
        $objet = $this->creer($type, $libelle);
        $auteur = $this->{$acteur};

        $this->actingAs($auteur)->delete(route("{$route}.destroy", $objet->id), ['motif_archivage' => '  Référentiel remplacé par un nouveau  '])
            ->assertRedirect(route("{$route}.index"))->assertSessionHas('success');

        $this->assertSame(1, (int) $objet->fresh()->archiver);
        $trace = HistoriqueReferentiel::sole();
        $this->assertSame($type, $trace->objet_type);
        $this->assertSame((int) $objet->id, (int) $trace->objet_id);
        $this->assertSame($libelle, $trace->objet_libelle);
        $this->assertSame('archivage', $trace->action);
        $this->assertSame('Référentiel remplacé par un nouveau', $trace->motif, 'Motif enregistré, espaces de bord retirés.');
        $this->assertSame((int) $auteur->id, (int) $trace->effectue_par);
        $this->assertSame(trim($auteur->prenom.' '.$auteur->name), $trace->auteur);
        $this->assertSame(now()->format('Y-m-d H:i'), $trace->created_at->format('Y-m-d H:i'));
        $this->assertSame(['archiver' => 0], $trace->avant);
        $this->assertSame(1, $trace->apres['archiver']);

        $auditeur = User::factory()->create();
        $auditeur->assignRole('JournalAudit');
        $this->actingAs($auditeur)->get(route('journal-audit.index'))->assertOk()->assertSee('Référentiel remplacé par un nouveau');
    }

    #[DataProvider('referentiels')]
    public function test_interface_demande_et_transmet_le_motif(string $type, string $route, string $acteur, string $libelle): void
    {
        $this->creer($type, $libelle);

        $this->actingAs($this->{$acteur})->get(route("{$route}.index"))->assertOk()
            ->assertSee('name="motif_archivage"', false)
            ->assertSee('confirmArchivage(', false);
    }

    public function test_refus_metier_avec_motif_valide_ne_laisse_aucune_trace(): void
    {
        $categorie = Categorie::factory()->create();
        EtatStockHistorique::fabrique(['stock_disponible' => 0, 'categorie_id' => $categorie->id]);

        $this->actingAs($this->gestionnaire)->from(route('categories.index'))
            ->delete(route('categories.destroy', $categorie->id), ['motif_archivage' => 'Catégorie obsolète'])
            ->assertSessionHas('error', fn ($m) => str_contains($m, '1 article(s) actif(s)'));

        $this->assertSame(0, (int) $categorie->fresh()->archiver);
        $this->assertSame(0, HistoriqueReferentiel::count());
    }

    public function test_reactivation_tracee_sans_motif_obligatoire(): void
    {
        $departement = Departement::factory()->create();
        $service = Service::factory()->create(['departement_id' => $departement->id]);
        $this->actingAs($this->admin)->delete(route('services.destroy', $service->id), ['motif_archivage' => 'Service fermé']);
        $this->actingAs($this->admin)->delete(route('departements.destroy', $departement->id), ['motif_archivage' => 'Département fermé']);

        $this->actingAs($this->admin)->patch(route('departements.reactiver', $departement->id))->assertSessionHas('success');
        $this->actingAs($this->admin)->patch(route('services.reactiver', $service->id))->assertSessionHas('success');

        $reactivations = HistoriqueReferentiel::where('action', 'reactivation')->orderBy('id')->get();
        $this->assertSame(['departement', 'service'], $reactivations->pluck('objet_type')->all());
        $this->assertSame([null, null], $reactivations->pluck('motif')->all());
        $this->assertSame([(int) $this->admin->id, (int) $this->admin->id], $reactivations->pluck('effectue_par')->map(fn ($v) => (int) $v)->all());
    }

    public function test_le_service_refuse_un_appel_sans_motif(): void
    {
        $type = TypeArticle::factory()->create();

        $this->expectException(RefusArchivage::class);
        $this->expectExceptionMessage(ArchivageReferentiels::MESSAGE_MOTIF_OBLIGATOIRE);
        try {
            app(ArchivageReferentiels::class)->archiverTypeArticle($type, null, $this->gestionnaire);
        } finally {
            $this->assertSame(0, (int) $type->fresh()->archiver);
        }
    }

    public function test_le_consultant_ne_peut_archiver_aucun_referentiel(): void
    {
        $consultant = User::factory()->create();
        $consultant->assignRole('Consultant');
        $categorie = Categorie::factory()->create();

        $this->actingAs($consultant)->delete(route('categories.destroy', $categorie->id), ['motif_archivage' => 'Essai'])->assertForbidden();
        $this->assertSame(0, (int) $categorie->fresh()->archiver);
    }
}
