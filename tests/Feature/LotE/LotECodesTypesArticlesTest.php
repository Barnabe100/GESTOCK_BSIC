<?php

namespace Tests\Feature\LotE;

use App\Articles\CodificationArticle;
use App\Models\Article;
use App\Models\Categorie;
use App\Models\TypeArticle;
use App\Models\User;
use Database\Seeders\RolesAndPermissionsSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Log;
use Tests\TestCase;

/**
 * Complément E5 : cohérence des codes de types d'articles (format, unicité,
 * anciens codes conservés, régularisation explicite) et cohérence de la
 * codification des articles avec cette règle.
 */
class LotECodesTypesArticlesTest extends TestCase
{
    use RefreshDatabase;

    private User $gestionnaire;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed(RolesAndPermissionsSeeder::class);
        $this->gestionnaire = User::factory()->create();
        $this->gestionnaire->assignRole(['Demandeur', 'Gestionnaire']);
    }

    private function creerType(array $donnees)
    {
        return $this->actingAs($this->gestionnaire)->from(route('type-articles.create'))
            ->post(route('type-articles.store'), array_merge(['libelle' => 'Type'], $donnees));
    }

    private function modifierType(TypeArticle $t, array $donnees)
    {
        return $this->actingAs($this->gestionnaire)->from(route('type-articles.edit', $t->id))
            ->put(route('type-articles.update', $t->id), array_merge(['libelle' => $t->libelle, 'code' => $t->code], $donnees));
    }

    /** Ancien code enregistré avant la règle (écriture directe, comme une donnée historique). */
    private function typeAncien(string $code): TypeArticle
    {
        return TypeArticle::factory()->create(['code' => $code, 'libelle' => 'Ancien '.$code, 'archiver' => 0]);
    }

    public function test_creation_codes_conformes_et_normalisation_de_la_saisie(): void
    {
        $this->creerType(['code' => 'ARTIMP'])->assertRedirect(route('type-articles.index'))->assertSessionHas('success');
        $this->creerType(['code' => 'MAT-INF2'])->assertSessionHas('success');
        $this->creerType(['code' => '  papeterie '])->assertSessionHas('success');
        $this->assertSame(['ARTIMP', 'MAT-INF2', 'PAPETERIE'], TypeArticle::orderBy('code')->pluck('code')->all());
    }

    public function test_creation_codes_refuses_cote_serveur(): void
    {
        TypeArticle::factory()->create(['code' => 'ARTIMP']);
        TypeArticle::factory()->create(['code' => 'ARCHIVE', 'archiver' => 1]);

        foreach (['', '   ', 'ART IMP', 'ART_IMP', '-ART', 'ART-', 'ÉTÉ', 'A/B', 'ART.IMP', str_repeat('A', 51)] as $mauvais) {
            $this->creerType(['code' => $mauvais])->assertSessionHasErrors('code');
        }
        // Unicité, types archivés compris et à la casse près (saisie mise en majuscules).
        $this->creerType(['code' => 'ARTIMP'])->assertSessionHasErrors(['code' => 'Le code « ARTIMP » est déjà utilisé par un autre type d’article.']);
        $this->creerType(['code' => 'artimp'])->assertSessionHasErrors('code');
        $this->creerType(['code' => 'ARCHIVE'])->assertSessionHasErrors('code');
        $this->creerType([])->assertSessionHasErrors('code');
        $this->assertSame(2, TypeArticle::count(), 'Rien n’a été créé.');
    }

    public function test_modification_unicite_et_ancien_code_conserve(): void
    {
        $a = TypeArticle::factory()->create(['code' => 'ARTIMP', 'libelle' => 'Impression']);
        $b = TypeArticle::factory()->create(['code' => 'MATINF']);

        // Doublon refusé à la modification (il provoquait auparavant une erreur technique).
        $this->modifierType($b, ['code' => 'ARTIMP'])->assertSessionHasErrors('code');
        $this->modifierType($b, ['code' => 'MAT INF'])->assertSessionHasErrors('code');
        $this->assertSame('MATINF', $b->fresh()->code);
        // Modification du libellé seule : accepté, code inchangé.
        $this->modifierType($a, ['libelle' => 'Articles d’impression'])->assertSessionHas('success');
        $this->assertSame(['ARTIMP', 'Articles d’impression'], [$a->fresh()->code, $a->fresh()->libelle]);

        // Ancien code non conforme : jamais transformé sans saisie explicite.
        $ancien = $this->typeAncien('art imp');
        $this->modifierType($ancien, ['libelle' => 'Renommé'])->assertSessionHas('success');
        $this->assertSame('art imp', $ancien->fresh()->code);
        $this->assertFalse(CodificationArticle::codeTypeConforme($ancien->fresh()->code));
    }

    public function test_regularisation_explicite_et_journalisee_d_un_ancien_code(): void
    {
        Log::spy();
        $ancien = $this->typeAncien('art_imp');
        $legacy = Article::factory()->create(['code' => 'art_imp_7', 'type_article_id' => $ancien->id]);

        $html = $this->actingAs($this->gestionnaire)->get(route('type-articles.edit', $ancien->id))->assertOk()->getContent();
        $this->assertStringContainsString('id="code-type-non-conforme"', $html);
        $this->assertStringContainsString('underscore', $html);

        // La régularisation vers un code conforme mais déjà pris est refusée.
        TypeArticle::factory()->create(['code' => 'ARTIMP']);
        $this->modifierType($ancien, ['code' => 'ARTIMP'])->assertSessionHasErrors('code');

        $this->modifierType($ancien, ['code' => 'ARTIMP2'])->assertSessionHas('success')
            ->assertSessionHas('warning', '1 article(s) gardent leur code actuel (préfixe « art_imp_ ») : à mettre en conformité explicitement depuis leur fiche.');
        $this->assertSame('ARTIMP2', $ancien->fresh()->code);
        $this->assertSame('art_imp_7', $legacy->fresh()->code, 'Les codes des articles ne sont jamais réécrits.');
        Log::shouldHaveReceived('notice')->once()->withArgs(fn ($message, $contexte) => str_contains($message, 'régularisation du code')
            && $contexte['ancien_code'] === 'art_imp' && $contexte['nouveau_code'] === 'ARTIMP2' && $contexte['par'] === $this->gestionnaire->id);
    }

    public function test_code_verrouille_des_que_des_articles_portent_son_prefixe(): void
    {
        $type = TypeArticle::factory()->create(['code' => 'ARTIMP']);
        Article::factory()->create(['code' => 'ART-00001', 'type_article_id' => $type->id]);
        // Seulement des articles à ancien code : le code du type reste modifiable.
        $this->modifierType($type, ['code' => 'ARTIMP2'])->assertSessionHas('success');
        $type->refresh();

        Article::factory()->create(['code' => 'ARTIMP2_001', 'type_article_id' => $type->id]);
        $html = $this->actingAs($this->gestionnaire)->get(route('type-articles.edit', $type->id))->getContent();
        $this->assertStringContainsString('id="code-type-verrouille"', $html);
        $this->assertMatchesRegularExpression('#name="code"[^>]*readonly#s', $html);

        // Requête directe : refusée côté serveur, code et article intacts.
        $this->modifierType($type, ['code' => 'ARTIMP3'])
            ->assertSessionHasErrors(['code' => 'Le code « ARTIMP2 » ne peut plus être modifié : 1 article(s) sont codifiés avec le préfixe « ARTIMP2_ ».']);
        $this->assertSame('ARTIMP2', $type->fresh()->code);
        $this->assertTrue(Article::where('code', 'ARTIMP2_001')->exists());
        // Renvoyer le même code reste possible (modification du libellé).
        $this->modifierType($type, ['libelle' => 'Nouveau libellé'])->assertSessionHas('success');
    }

    public function test_codification_des_articles_coherente_avec_la_regle_des_types(): void
    {
        $categorie = Categorie::factory()->create();
        $ancien = $this->typeAncien('art imp');
        $creer = fn (array $d) => $this->actingAs($this->gestionnaire)->from(route('articles.create'))->post(route('articles.store'),
            array_merge(['libelle' => 'Article', 'categorie_id' => $categorie->id, 'type_article_id' => $ancien->id], $d));

        // Type au code non conforme : aucun article ne peut être codifié avec lui.
        $creer(['code_suffixe' => '001'])->assertSessionHasErrors('type_article_id');
        $creer(['code' => 'art imp_001'])->assertSessionHasErrors('type_article_id');
        $this->assertSame(0, Article::count());

        // Après régularisation explicite : codification avec le nouveau préfixe.
        $this->modifierType($ancien, ['code' => 'ARTIMP'])->assertSessionHas('success');
        $creer(['code_suffixe' => '001'])->assertSessionHas('success');
        $this->assertSame(['ARTIMP_001'], Article::pluck('code')->all());

        // Tous les codes produits sont formés de deux segments conformes.
        foreach (Article::with('typeArticle')->get() as $a) {
            $this->assertTrue(CodificationArticle::codeTypeConforme($a->typeArticle->code));
            $this->assertTrue(CodificationArticle::estConforme($a->code, $a->typeArticle));
        }
    }

    public function test_etat_des_codes_non_conformes_en_lecture_seule(): void
    {
        TypeArticle::factory()->create(['code' => 'ARTIMP']);
        $t1 = $this->typeAncien('art imp');
        $this->typeAncien('MAT_INF');
        Article::factory()->create(['code' => 'X-1', 'type_article_id' => $t1->id]);
        $avant = TypeArticle::orderBy('id')->pluck('code')->all();

        $fichier = tempnam(sys_get_temp_dir(), 'types');
        $this->artisan('gestok:types-articles:codes-non-conformes', ['--csv' => $fichier])
            ->expectsOutputToContain('2 type(s) d\'article sur 3 avec un code non conforme. Lecture seule')
            ->assertSuccessful();
        $csv = file_get_contents($fichier);
        @unlink($fichier);
        $this->assertStringContainsString('"art imp";', $csv, 'Valeur contenant un espace : entre guillemets (CSV).');
        $this->assertStringContainsString('MAT_INF;', $csv);
        $this->assertStringContainsString('"espace, minuscules"', $csv);
        $this->assertStringNotContainsString('ARTIMP;', $csv);
        $this->assertSame($avant, TypeArticle::orderBy('id')->pluck('code')->all(), 'Aucune donnée modifiée.');
    }
}
