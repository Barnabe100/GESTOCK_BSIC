<?php

namespace Tests\Feature\LotsAD;

use App\Commandes\JournalCommandes;
use App\Exports\ArticleCommandesExport;
use App\Exports\CommandesExport;
use App\Models\Article;
use App\Models\ArticleCommande;
use App\Models\Commande;
use App\Models\Fournisseur;
use App\Models\HistoriqueCommande;
use App\Models\User;
use Database\Seeders\RolesAndPermissionsSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use LogicException;
use Tests\TestCase;

/**
 * E4 : lot C (C1 visibilité des commandes en préparation, C2 rejet motivé
 * par le Validateur commande, C3 correction et nouvelle soumission, Q2
 * modification seulement « En préparation », A3 décisions depuis le détail).
 */
class LotCCircuitCommandesTest extends TestCase
{
    use RefreshDatabase;

    private User $gestionnaire;

    private User $validateur;

    private User $superAdmin;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed(RolesAndPermissionsSeeder::class);
        $this->gestionnaire = $this->compte(['Demandeur', 'Gestionnaire'], ['prenom' => 'Gaston', 'name' => 'STOCK']);
        $this->validateur = $this->compte(['Demandeur', 'ValidateurCommande'], ['prenom' => 'Vera', 'name' => 'ACHATS']);
        $this->superAdmin = $this->compte(['SuperAdmin']);
    }

    private function compte(array $roles, array $attr = []): User
    {
        $u = User::factory()->create($attr);
        $u->assignRole($roles);

        return $u;
    }

    private function commande(int $quantite = 2, array $attr = []): Commande
    {
        $c = Commande::forceCreate(array_merge(['numero_bon_commande' => 'BC-'.Str::random(6), 'date' => '2026-11-20', 'montant' => $quantite * 100,
            'fournisseur_id' => Fournisseur::factory()->create()->id, 'statut' => 'En préparation', 'validation' => 0, 'livraison' => 0, 'archiver' => 0], $attr));
        ArticleCommande::create(['commande_id' => $c->id, 'article_id' => Article::factory()->create()->id, 'quantite' => $quantite, 'prix_unitaire' => 100,
            'quantite_livree' => 0, 'quantite_restante' => $quantite]);

        return $c->fresh();
    }

    private function soumettre(Commande $c)
    {
        return $this->actingAs($this->gestionnaire)->put(route('commandes.soumettre', $c));
    }

    private function rejeter(Commande $c, ?string $motif, ?User $par = null)
    {
        return $this->actingAs($par ?? $this->validateur)->from(route('commandes.show', $c))
            ->put(route('commandes.rejeter', $c), $motif === null ? [] : ['motif_rejet' => $motif]);
    }

    private function actions(Commande $c): array
    {
        return HistoriqueCommande::where('commande_id', $c->id)->orderBy('id')->pluck('action')->all();
    }

    // ---------------- C1 ----------------

    public function test_c1_commande_en_preparation_invisible_et_inaccessible_au_validateur(): void
    {
        $brouillon = $this->commande(2, ['numero_bon_commande' => 'BC-BROUILLON']);
        $soumise = $this->commande(3, ['numero_bon_commande' => 'BC-SOUMISE']);
        $this->soumettre($soumise)->assertRedirect(route('commandes.index'));

        // Liste.
        $this->actingAs($this->validateur)->get(route('commandes.index'))->assertOk()
            ->assertDontSee('BC-BROUILLON')->assertSee('BC-SOUMISE');
        // Détail et URL directes (ULID et ancienne URL numérique).
        $this->actingAs($this->validateur)->get(route('commandes.show', $brouillon))->assertForbidden();
        $this->actingAs($this->validateur)->get('/commandes/'.$brouillon->id)->assertForbidden();
        $this->actingAs($this->validateur)->get(route('commandes.show', $soumise))->assertOk();
        // Modification : réservée aux préparateurs (inchangé).
        $this->actingAs($this->validateur)->get(route('commandes.edit', $brouillon))->assertForbidden();

        // Exports (serveur) : jamais la commande en préparation ni ses lignes.
        $numeros = (new CommandesExport(utilisateur: $this->validateur))->collection()->pluck('numero_bc')->all();
        $this->assertSame(['BC-SOUMISE'], $numeros);
        $lignes = (new ArticleCommandesExport(utilisateur: $this->validateur))->collection()->pluck('numero_bc')->all();
        $this->assertSame(['BC-SOUMISE'], $lignes);
        $this->actingAs($this->validateur)->get(route('commandes.export.excel'))->assertOk();

        // Le gestionnaire et le SuperAdmin voient toujours tout.
        foreach ([$this->gestionnaire, $this->superAdmin] as $u) {
            $this->actingAs($u)->get(route('commandes.index'))->assertSee('BC-BROUILLON')->assertSee('BC-SOUMISE');
            $this->actingAs($u)->get(route('commandes.show', $brouillon))->assertOk();
            $this->assertCount(2, (new CommandesExport(utilisateur: $u))->collection());
        }

        // Compteurs du tableau de bord du Validateur commande : aucune commande en préparation.
        $html = $this->actingAs($this->validateur)->get(route('dashboard'))->assertOk()->getContent();
        $this->assertStringNotContainsString('BC-BROUILLON', $html);
    }

    // ---------------- C2 ----------------

    public function test_c2_rejet_motive_par_le_validateur(): void
    {
        $c = $this->commande();
        $this->soumettre($c);

        // Bouton visible dans le détail pour le validateur.
        $html = $this->actingAs($this->validateur)->get(route('commandes.show', $c))->assertOk()->getContent();
        $this->assertStringContainsString(route('commandes.rejeter', $c), $html);
        $this->assertStringContainsString(route('commandes.valider', $c), $html);
        $this->assertStringContainsString('name="motif_rejet"', $html);

        // Motif obligatoire (serveur), y compris uniquement des espaces.
        $this->rejeter($c, null)->assertSessionHas('error', 'Le motif du rejet est obligatoire.');
        $this->rejeter($c, "   \n ")->assertSessionHas('error');
        $this->rejeter($c, str_repeat('x', 1001))->assertSessionHas('error');
        $this->assertSame('Prête pour validation', $c->fresh()->statut);
        $this->assertSame([JournalCommandes::SOUMISSION], $this->actions($c));

        $this->rejeter($c, 'Prix unitaire erroné')->assertRedirect(route('commandes.index'))->assertSessionHas('success');
        $c->refresh();
        $this->assertSame('En préparation', $c->statut);
        $this->assertFalse((bool) $c->validation);
        $this->assertSame(1, $c->articles()->count(), 'Lignes conservées.');

        $rejet = HistoriqueCommande::where('commande_id', $c->id)->where('action', JournalCommandes::REJET)->sole();
        $this->assertSame('Prix unitaire erroné', $rejet->motif);
        $this->assertSame($this->validateur->id, (int) $rejet->effectue_par);
        $this->assertSame('Vera ACHATS', $rejet->auteur);
        $this->assertNotNull($rejet->created_at);
        $this->assertSame(['Prête pour validation', 'En préparation'], [$rejet->statut_avant, $rejet->statut_apres]);

        // Retour au gestionnaire : invisible pour le validateur, motif affiché au gestionnaire.
        $this->actingAs($this->validateur)->get(route('commandes.show', $c))->assertForbidden();
        $html = $this->actingAs($this->gestionnaire)->get(route('commandes.show', $c))->assertOk()->getContent();
        $this->assertStringContainsString('Prix unitaire erroné', $html);
        $this->assertStringContainsString('Rejetée : à corriger', $html);
        $this->assertStringContainsString('Soumettre à nouveau la commande corrigée', $html);
        $this->actingAs($this->gestionnaire)->get(route('commandes.index'))->assertSee('Rejetée');
    }

    public function test_c2_rejet_interdit_hors_etape_au_soumetteur_et_sans_droit(): void
    {
        $c = $this->commande();
        // Pas encore soumise.
        $this->rejeter($c, 'Motif')->assertForbidden();
        $this->soumettre($c);
        // Sans la capacité valider-commandes.
        $this->rejeter($c, 'Motif', $this->gestionnaire)->assertForbidden();
        $this->rejeter($c, 'Motif', $this->compte(['Demandeur']))->assertForbidden();
        // Le soumetteur, même s'il est aussi validateur (décision 3.6).
        $double = $this->compte(['Gestionnaire', 'ValidateurCommande']);
        $d = $this->commande();
        $this->actingAs($double)->put(route('commandes.soumettre', $d));
        $this->rejeter($d, 'Motif', $double)->assertForbidden();
        $this->assertStringNotContainsString(route('commandes.rejeter', $d), $this->actingAs($double)->get(route('commandes.show', $d))->getContent());
        // Après validation : plus de rejet.
        $this->actingAs($this->validateur)->post(route('commandes.valider', $c))->assertSessionHas('success');
        $this->rejeter($c, 'Motif')->assertForbidden();
        $this->assertSame([JournalCommandes::SOUMISSION, JournalCommandes::VALIDATION], $this->actions($c));
    }

    // ---------------- C3 et Q2 ----------------

    public function test_c3_correction_puis_nouvelle_soumission_sans_perte_ni_doublon(): void
    {
        $c = $this->commande(2);
        $this->soumettre($c);

        // Q2 : pendant « Prête pour validation », ni l'en-tête ni les lignes ne changent.
        $ligne = $c->articles()->first();
        $this->actingAs($this->gestionnaire)->get(route('commandes.edit', $c))->assertRedirect(route('commandes.show', $c));
        $this->actingAs($this->gestionnaire)->from('/x')->put(route('commandes.update', $c), ['numero_bon_commande' => 'X', 'num_facture_proforma' => 'P',
            'date' => '2026-11-21', 'libelle' => 'L', 'montant' => 999, 'fournisseur_id' => $c->fournisseur_id])->assertSessionHas('error');
        $this->actingAs($this->gestionnaire)->from('/x')->put(route('article-commandes.update', $ligne), ['quantite' => 5, 'prix_unitaire' => 100])->assertSessionHas('error');
        $this->actingAs($this->gestionnaire)->from('/x')->delete(route('article_commande.destroy', $ligne))->assertSessionHas('error');
        $this->actingAs($this->gestionnaire)->from('/x')->post(route('article_commande.store'), ['commande_id' => $c->id,
            'article_id' => Article::factory()->create()->id, 'quantite' => 1, 'prix_unitaire' => 10])->assertSessionHas('error');
        $this->assertSame(200.0, (float) $c->fresh()->montant);
        $this->assertSame(1, $c->articles()->count());

        // Rejet, puis correction (en-tête et ligne) « En préparation ».
        $this->rejeter($c, 'Quantité à revoir');
        $this->actingAs($this->gestionnaire)->get(route('commandes.edit', $c))->assertOk();
        $this->actingAs($this->gestionnaire)->from('/x')->put(route('commandes.update', $c), ['numero_bon_commande' => $c->numero_bon_commande,
            'num_facture_proforma' => 'PF-2', 'date' => '2026-11-21', 'libelle' => 'Corrigée', 'montant' => 300, 'fournisseur_id' => $c->fournisseur_id])
            ->assertSessionHas('success');
        $this->actingAs($this->gestionnaire)->from('/x')->put(route('article-commandes.update', $ligne), ['quantite' => 3, 'prix_unitaire' => 100])
            ->assertSessionHas('success');

        $this->soumettre($c)->assertSessionHas('success', 'Commande corrigée et soumise à nouveau.');
        $c->refresh();
        $this->assertSame('Prête pour validation', $c->statut);
        $this->assertSame(1, $c->articles()->count(), 'Aucune ligne perdue ni dupliquée.');
        $this->assertSame(3, (int) $c->articles()->first()->quantite);
        $this->assertSame([JournalCommandes::SOUMISSION, JournalCommandes::REJET, JournalCommandes::NOUVELLE_SOUMISSION], $this->actions($c));

        // Visible à nouveau du validateur, l'ancien rejet reste dans l'historique (motif plus « actif »).
        $html = $this->actingAs($this->validateur)->get(route('commandes.show', $c))->assertOk()->getContent();
        $this->assertStringContainsString('id="historique-commande"', $html);
        $this->assertStringContainsString('Quantité à revoir', $html);
        $this->assertStringNotContainsString('id="rejet-commande"', $html);
        $this->actingAs($this->validateur)->post(route('commandes.valider', $c))->assertSessionHas('success');
        $this->assertTrue((bool) $c->fresh()->validation);
    }

    public function test_journal_en_ajout_seul(): void
    {
        // (RefreshDatabase ouvre déjà une transaction : le refus hors transaction
        // est vérifié par la garde de consigner(), comme pour le journal des demandes.)
        $c = $this->commande();
        $e = DB::transaction(fn () => app(JournalCommandes::class)->consigner($c, JournalCommandes::SOUMISSION, 'En préparation', null, null, $this->gestionnaire));
        foreach ([fn () => $e->update(['motif' => 'modifié']), fn () => $e->delete()] as $operation) {
            try {
                $operation();
                $this->fail('Opération acceptée sur le journal.');
            } catch (LogicException) {
            }
        }
        $this->assertSame(1, HistoriqueCommande::count());
        $this->expectException(LogicException::class);
        DB::transaction(fn () => app(JournalCommandes::class)->consigner($c, 'action_inconnue', null));
    }
}
