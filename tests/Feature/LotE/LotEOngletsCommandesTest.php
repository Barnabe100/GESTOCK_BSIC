<?php

namespace Tests\Feature\LotE;

use App\Commandes\JournalCommandes;
use App\Models\Article;
use App\Models\ArticleCommande;
use App\Models\Commande;
use App\Models\Fournisseur;
use App\Models\HistoriqueCommande;
use App\Models\User;
use Database\Seeders\RolesAndPermissionsSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * E6.3 : onglets « À traiter », « Validées », « Rejetées » de la liste des
 * commandes, d'après la dernière décision du Validateur commande (journal
 * historique_commandes), pour le Gestionnaire et le Validateur commande.
 */
class LotEOngletsCommandesTest extends TestCase
{
    use RefreshDatabase;

    private User $gestionnaire;

    private User $validateur;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed(RolesAndPermissionsSeeder::class);
        $this->gestionnaire = $this->compte(['Demandeur', 'Gestionnaire']);
        $this->validateur = $this->compte(['Demandeur', 'ValidateurCommande']);
    }

    private function compte(array $roles): User
    {
        $u = User::factory()->create();
        $u->assignRole($roles);

        return $u;
    }

    private function commande(string $numero): Commande
    {
        $c = Commande::forceCreate(['numero_bon_commande' => $numero, 'date' => '2026-11-20', 'montant' => 200,
            'fournisseur_id' => Fournisseur::factory()->create()->id, 'statut' => 'En préparation', 'validation' => 0, 'livraison' => 0, 'archiver' => 0]);
        ArticleCommande::create(['commande_id' => $c->id, 'article_id' => Article::factory()->create()->id, 'quantite' => 2, 'prix_unitaire' => 100,
            'quantite_livree' => 0, 'quantite_restante' => 2]);

        return $c;
    }

    private function soumettre(Commande $c): void
    {
        $this->actingAs($this->gestionnaire)->put(route('commandes.soumettre', $c))->assertSessionHas('success');
    }

    /** @return array<string, list<string>> onglet => numéros */
    private function onglets(User $u): array
    {
        $vue = $this->actingAs($u)->get(route('commandes.index'))->assertOk();
        $this->assertTrue($vue->viewData('avecOnglets'));

        return collect($vue->viewData('onglets'))->map(fn ($l) => $l->pluck('numero_bon_commande')->sort()->values()->all())->all();
    }

    /** Jeu complet : brouillon, soumise, validée, rejetée, rejetée puis resoumise. */
    private function jeu(): array
    {
        $brouillon = $this->commande('BC-BROUILLON');
        $soumise = $this->commande('BC-SOUMISE');
        $this->soumettre($soumise);
        $validee = $this->commande('BC-VALIDEE');
        $this->soumettre($validee);
        $this->actingAs($this->validateur)->post(route('commandes.valider', $validee))->assertSessionHas('success');
        $rejetee = $this->commande('BC-REJETEE');
        $this->soumettre($rejetee);
        $this->actingAs($this->validateur)->put(route('commandes.rejeter', $rejetee), ['motif_rejet' => 'Devis manquant'])->assertSessionHas('success');
        $resoumise = $this->commande('BC-RESOUMISE');
        $this->soumettre($resoumise);
        $this->actingAs($this->validateur)->put(route('commandes.rejeter', $resoumise), ['motif_rejet' => 'Prix à revoir'])->assertSessionHas('success');
        $this->soumettre($resoumise);

        return compact('brouillon', 'soumise', 'validee', 'rejetee', 'resoumise');
    }

    public function test_onglets_du_gestionnaire_une_commande_par_onglet(): void
    {
        $this->jeu();
        $o = $this->onglets($this->gestionnaire);

        $this->assertSame(['BC-RESOUMISE', 'BC-SOUMISE'], $o['a_traiter'], 'Sans décision, dont la commande resoumise.');
        $this->assertSame(['BC-VALIDEE'], $o['validees']);
        $this->assertSame(['BC-REJETEE'], $o['rejetees']);
        $this->assertSame(['BC-BROUILLON'], $o['preparation'], 'Brouillon jamais soumis : préparateurs seulement.');

        // Partition stricte : aucune commande dans deux onglets, aucune perdue.
        $tous = array_merge(...array_values($o));
        $this->assertSame(count($tous), count(array_unique($tous)));
        $this->assertCount(5, $tous);

        // Compteurs réels et rejet visible dans la ligne.
        $html = $this->actingAs($this->gestionnaire)->get(route('commandes.index'))->getContent();
        foreach (['a_traiter' => 2, 'validees' => 1, 'rejetees' => 1, 'preparation' => 1] as $cle => $n) {
            $this->assertMatchesRegularExpression('#data-compteur="'.$cle.'">'.$n.'</span>#', $html, $cle);
        }
    }

    public function test_onglets_du_validateur_dans_son_perimetre(): void
    {
        ['rejetee' => $rejetee] = $this->jeu();
        $vue = $this->actingAs($this->validateur)->get(route('commandes.index'))->assertOk();
        $o = collect($vue->viewData('onglets'))->map(fn ($l) => $l->pluck('numero_bon_commande')->sort()->values()->all())->all();

        $this->assertSame(['BC-RESOUMISE', 'BC-SOUMISE'], $o['a_traiter']);
        $this->assertSame(['BC-VALIDEE'], $o['validees']);
        // C1 : aucune commande en préparation dans ses données de liste...
        $this->assertSame([], $o['rejetees']);
        $this->assertSame([], $o['preparation']);
        // ... mais l'onglet « Rejetées » présente la décision sous forme de résumé.
        $resume = $vue->viewData('rejeteesResume');
        $this->assertSame(['BC-REJETEE'], $resume->pluck('numero_bon_commande')->all());
        $this->assertSame('Devis manquant', $resume->first()->dernierRejet->motif);

        $html = $vue->getContent();
        $this->assertStringNotContainsString('id="preparation-tab"', $html);
        $this->assertStringNotContainsString('BC-BROUILLON', $html);
        $this->assertMatchesRegularExpression('#data-compteur="rejetees">1</span>#', $html);
        $this->assertStringContainsString('Devis manquant', $html);
        // Aucun lien vers le contenu de la commande en correction, accès direct toujours refusé.
        $this->assertStringNotContainsString(route('commandes.show', $rejetee), $html);
        $this->actingAs($this->validateur)->get(route('commandes.show', $rejetee))->assertForbidden();
    }

    public function test_rejet_puis_resoumission_retour_a_traiter_et_historique_conserve(): void
    {
        $c = $this->commande('BC-CYCLE');
        $this->soumettre($c);
        $this->assertContains('BC-CYCLE', $this->onglets($this->validateur)['a_traiter']);

        $this->actingAs($this->validateur)->put(route('commandes.rejeter', $c), ['motif_rejet' => 'Quantités erronées']);
        $this->assertContains('BC-CYCLE', $this->onglets($this->gestionnaire)['rejetees']);
        $this->assertNotContains('BC-CYCLE', $this->onglets($this->validateur)['a_traiter']);

        $this->soumettre($c);
        $this->assertContains('BC-CYCLE', $this->onglets($this->validateur)['a_traiter'], 'La resoumission n’est pas une décision.');
        $this->assertNotContains('BC-CYCLE', $this->onglets($this->gestionnaire)['rejetees']);

        $this->actingAs($this->validateur)->post(route('commandes.valider', $c))->assertSessionHas('success');
        $this->assertContains('BC-CYCLE', $this->onglets($this->validateur)['validees']);

        // Historique jamais supprimé ni écrasé.
        $this->assertSame(
            [JournalCommandes::SOUMISSION, JournalCommandes::REJET, JournalCommandes::NOUVELLE_SOUMISSION, JournalCommandes::VALIDATION],
            HistoriqueCommande::where('commande_id', $c->id)->orderBy('id')->pluck('action')->all()
        );
        $this->assertSame('Quantités erronées', HistoriqueCommande::where('commande_id', $c->id)->where('action', JournalCommandes::REJET)->value('motif'));
    }

    public function test_classement_sans_sous_requete_et_permissions(): void
    {
        ['rejetee' => $rejetee, 'validee' => $validee] = $this->jeu();
        // Classement identique hors liste (lecture directe du journal).
        $this->assertSame(Commande::ONGLET_REJETEES, $rejetee->fresh()->ongletSuivi());
        $this->assertSame(Commande::ONGLET_VALIDEES, $validee->fresh()->ongletSuivi());
        $this->assertSame(1, Commande::rejeteeActuellement()->count());

        // Consultant : liste unique des seules commandes réceptionnées, sans onglets.
        $consultant = $this->compte(['Consultant']);
        $vue = $this->actingAs($consultant)->get(route('commandes.index'))->assertOk();
        $this->assertFalse($vue->viewData('avecOnglets'));
        $this->assertSame([], $vue->viewData('commandes')->pluck('numero_bon_commande')->all());
        $this->assertStringNotContainsString('id="onglets-commandes"', $vue->getContent());
        // Simple demandeur : aucun accès au module.
        $this->actingAs($this->compte(['Demandeur']))->get(route('commandes.index'))->assertForbidden();
    }
}
