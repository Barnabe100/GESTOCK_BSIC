<?php

namespace Tests\Feature\LotE;

use App\Articles\CodificationArticle;
use App\Models\Article;
use App\Models\ArticleDemande;
use App\Models\Categorie;
use App\Models\Demande;
use App\Models\MouvementStock;
use App\Models\TypeArticle;
use App\Models\User;
use Database\Seeders\RolesAndPermissionsSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * E6.4 : codification des articles (code du type + « _ » + suffixe),
 * contrôlée côté serveur à la création et à la modification ; anciens codes
 * conservés tant qu'ils ne sont pas explicitement modifiés.
 */
class LotECodificationArticlesTest extends TestCase
{
    use RefreshDatabase;

    private User $gestionnaire;

    private TypeArticle $artimp;

    private TypeArticle $matinf;

    private Categorie $categorie;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed(RolesAndPermissionsSeeder::class);
        $this->gestionnaire = User::factory()->create();
        $this->gestionnaire->assignRole(['Demandeur', 'Gestionnaire']);
        $this->artimp = TypeArticle::factory()->create(['code' => 'ARTIMP', 'libelle' => 'Articles d’impression', 'archiver' => 0]);
        $this->matinf = TypeArticle::factory()->create(['code' => 'MATINF', 'libelle' => 'Matériel informatique', 'archiver' => 0]);
        $this->categorie = Categorie::factory()->create();
    }

    private function creer(array $donnees)
    {
        return $this->actingAs($this->gestionnaire)->from(route('articles.create'))->post(route('articles.store'),
            array_merge(['libelle' => 'Article', 'categorie_id' => $this->categorie->id, 'type_article_id' => $this->artimp->id], $donnees));
    }

    private function modifier(Article $a, array $donnees)
    {
        return $this->actingAs($this->gestionnaire)->from(route('articles.edit', $a->id))->put(route('articles.update', $a->id),
            array_merge(['libelle' => $a->libelle, 'categorie_id' => $a->categorie_id, 'type_article_id' => $a->type_article_id], $donnees));
    }

    // 1, 2 et normalisation
    public function test_1_2_creation_acceptee_avec_le_prefixe_du_type(): void
    {
        $this->creer(['code_suffixe' => '001'])->assertRedirect(route('articles.index'))->assertSessionHas('success');
        $this->creer(['code_suffixe' => 'PAPIER'])->assertSessionHas('success');
        // Espaces retirés et majuscules à la saisie, tirets intérieurs admis.
        $this->creer(['code_suffixe' => '  cartouche-xl '])->assertSessionHas('success');
        $this->assertSame(['ARTIMP_001', 'ARTIMP_CARTOUCHE-XL', 'ARTIMP_PAPIER'], Article::orderBy('code')->pluck('code')->all());
        $this->assertSame([$this->artimp->id], Article::distinct()->pluck('type_article_id')->all());
    }

    // 3, 4, 5, 9 et codes refusés de la spécification
    public function test_3_4_5_9_codes_refuses_cote_serveur(): void
    {
        Article::factory()->create(['code' => 'ARTIMP_001', 'type_article_id' => $this->artimp->id]);

        $this->creer(['code_suffixe' => ''])->assertSessionHasErrors(['code_suffixe' => 'Le code spécifique de l’article est obligatoire après « ARTIMP_ ».']);
        $this->creer(['code_suffixe' => '   '])->assertSessionHasErrors('code_suffixe');
        $this->creer(['code_suffixe' => '001'])->assertSessionHasErrors(['code_suffixe' => 'Le code « ARTIMP_001 » est déjà utilisé par un autre article.']);
        foreach (['PA PIER', 'PAPIER_A4', '-001', '001-', 'ÉTÉ', '<script>'] as $mauvais) {
            $this->creer(['code_suffixe' => $mauvais])->assertSessionHasErrors('code_suffixe');
        }
        // 9 : requête directe contournant le formulaire avec un code complet.
        foreach (['001', 'ARTICLE_001', 'MATINF_001', 'ARTIMP_', 'ARTIMP'] as $code) {
            $this->creer(['code' => $code])->assertSessionHasErrors('code_suffixe');
        }
        // Le préfixe saisi dans le suffixe n'est pas « deviné » : refusé.
        $this->creer(['code_suffixe' => 'MATINF_001'])->assertSessionHasErrors('code_suffixe');
        // Type inexistant ou archivé.
        $this->creer(['code_suffixe' => '009', 'type_article_id' => 999999])->assertSessionHasErrors('type_article_id');
        $archive = TypeArticle::factory()->create(['code' => 'OLD', 'archiver' => 1]);
        $this->creer(['code_suffixe' => '009', 'type_article_id' => $archive->id])->assertSessionHasErrors('type_article_id');

        $this->assertSame(['ARTIMP_001'], Article::pluck('code')->all(), 'Rien n’a été créé.');
        // Code complet cohérent transmis directement : accepté (même règle).
        $this->creer(['code' => 'ARTIMP_ENCRE'])->assertSessionHas('success');
        $this->assertTrue(Article::where('code', 'ARTIMP_ENCRE')->exists());
    }

    // 6 : préfixe affiché et actualisé selon le type
    public function test_6_formulaire_prefixe_selon_le_type(): void
    {
        $html = $this->actingAs($this->gestionnaire)->get(route('articles.create'))->assertOk()->getContent();
        $this->assertStringContainsString('data-code="ARTIMP"', $html);
        $this->assertStringContainsString('data-code="MATINF"', $html);
        $this->assertStringContainsString('id="prefixe-code"', $html);
        $this->assertStringContainsString('name="code_suffixe"', $html);
        $this->assertStringNotContainsString('name="code"', $html, 'Le préfixe n’est jamais ressaisi.');
        $this->assertStringContainsString("\$type.on('change'", $html, 'Préfixe actualisé au changement de type.');

        // Après une erreur, le type choisi donne le préfixe affiché.
        $this->creer(['code_suffixe' => '', 'type_article_id' => $this->matinf->id]);
        $html = $this->actingAs($this->gestionnaire)->withSession(['_old_input' => ['type_article_id' => $this->matinf->id]])->get(route('articles.create'))->getContent();
        $this->assertMatchesRegularExpression('#id="prefixe-code"[^>]*>MATINF_</span>#', $html);
    }

    // 7 et 8 : modification
    public function test_7_8_modification_du_suffixe_et_du_type(): void
    {
        $a = Article::factory()->create(['code' => 'ARTIMP_001', 'type_article_id' => $this->artimp->id, 'categorie_id' => $this->categorie->id]);
        Article::factory()->create(['code' => 'ARTIMP_002', 'type_article_id' => $this->artimp->id]);
        Article::factory()->create(['code' => 'MATINF_005', 'type_article_id' => $this->matinf->id]);

        $html = $this->actingAs($this->gestionnaire)->get(route('articles.edit', $a->id))->assertOk()->getContent();
        $this->assertMatchesRegularExpression('#id="prefixe-code"[^>]*>ARTIMP_</span>#', $html);
        $this->assertMatchesRegularExpression('#name="code_suffixe"[^>]*value="001"#s', $html);

        // 7 : suffixe modifié, valide et unique ; doublon refusé ; resaisie identique acceptée.
        $this->modifier($a, ['code_suffixe' => '002'])->assertSessionHasErrors('code_suffixe');
        $this->modifier($a, ['code_suffixe' => '001', 'libelle' => 'Renommé'])->assertSessionHas('success');
        $this->modifier($a, ['code_suffixe' => 'PAPIER'])->assertSessionHas('success');
        $this->assertSame('ARTIMP_PAPIER', $a->fresh()->code);

        // 8 : changement de type -> le code doit porter le nouveau préfixe.
        $this->modifier($a, ['type_article_id' => $this->matinf->id])->assertSessionHasErrors('code_suffixe');
        $this->modifier($a, ['type_article_id' => $this->matinf->id, 'code' => 'ARTIMP_PAPIER'])->assertSessionHasErrors('code_suffixe');
        $this->modifier($a, ['type_article_id' => $this->matinf->id, 'code_suffixe' => '005'])->assertSessionHasErrors('code_suffixe');
        $this->assertSame([$this->artimp->id, 'ARTIMP_PAPIER'], [$a->fresh()->type_article_id, $a->fresh()->code]);
        $this->modifier($a, ['type_article_id' => $this->matinf->id, 'code_suffixe' => 'ORDINATEUR'])->assertSessionHas('success');
        $this->assertSame([$this->matinf->id, 'MATINF_ORDINATEUR'], [$a->fresh()->type_article_id, $a->fresh()->code]);
    }

    // 10 : anciens codes conservés, relations intactes
    public function test_10_anciens_codes_conserves_et_relations_intactes(): void
    {
        $ancien = Article::factory()->create(['code' => 'ART-00042', 'libelle' => 'Agrafes', 'type_article_id' => $this->artimp->id, 'categorie_id' => $this->categorie->id]);
        $demande = Demande::factory()->create();
        ArticleDemande::factory()->create(['demande_id' => $demande->id, 'article_id' => $ancien->id, 'quantite' => 2]);

        // Formulaire : code actuel affiché tel quel, mise en conformité facultative.
        $html = $this->actingAs($this->gestionnaire)->get(route('articles.edit', $ancien->id))->assertOk()->getContent();
        $this->assertStringContainsString('value="ART-00042" readonly', $html);
        $this->assertStringContainsString('id="recodifier"', $html);

        // Modification sans toucher au code : code conservé.
        $this->modifier($ancien, ['libelle' => 'Agrafes 24/6'])->assertSessionHas('success');
        $this->assertSame(['ART-00042', 'Agrafes 24/6'], [$ancien->fresh()->code, $ancien->fresh()->libelle]);
        // Le paramétrage du stock (fenêtre de la liste) ne touche jamais au code.
        $this->actingAs($this->gestionnaire)->put(route('articles.update', $ancien->id), ['prix_unitaire' => 100, 'stock_initial' => 0, 'stock_disponible' => 0, 'stock_securite' => 1])
            ->assertSessionHas('success');
        $this->assertSame('ART-00042', $ancien->fresh()->code);
        $this->assertSame(1, Article::where('code', 'ART-00042')->count());

        // Mise en conformité explicite : nouveau code, mêmes relations (clés par identifiant).
        $this->modifier($ancien, ['recodifier' => 1, 'code_suffixe' => 'AGRAFES'])->assertSessionHas('success');
        $this->assertSame('ARTIMP_AGRAFES', $ancien->fresh()->code);
        $this->assertSame($ancien->id, ArticleDemande::where('demande_id', $demande->id)->value('article_id'));

        // Les autres anciens codes ne sont jamais réécrits.
        $autre = Article::factory()->create(['code' => 'ANCIEN-7', 'type_article_id' => $this->matinf->id]);
        $this->assertSame('ANCIEN-7', $autre->fresh()->code);
        $this->assertFalse(CodificationArticle::estConforme('ANCIEN-7', $this->matinf));
        $this->assertTrue(CodificationArticle::estConforme('MATINF_001', $this->matinf));
        $this->assertSame(0, MouvementStock::count());
    }
}
