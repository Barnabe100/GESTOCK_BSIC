<?php

namespace Tests\Feature\Finalisation2026;

use App\Exceptions\Handler;
use App\Http\Controllers\DemandeController;
use App\Http\Controllers\MouvementStockController;
use App\Models\Agence;
use App\Models\ArticleDemande;
use App\Models\Categorie;
use App\Models\Demande;
use App\Models\User;
use Database\Seeders\RolesAndPermissionsSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Route;
use Tests\Support\EtatStockHistorique;
use Tests\TestCase;

/**
 * Mission de finalisation (décembre 2026), lots E1 et E2.
 *
 * E1 : pagination et filtres du journal des mouvements (F-04), refus d'une
 * suppression par clé étrangère sans page d'erreur (R17), page « Mon compte »
 * et changement volontaire du mot de passe (R20), interface en français
 * (R18), bouton « Modifier » des catégories (R21).
 *
 * E2 : validation serveur des demandes (E-05), journalisation des lignes
 * modifiées après la soumission (M-01, N01 tracée), archivage motivé et
 * journalisé, interdit après livraison (M-03), règle du Lot 2 inchangée.
 */
class E1E2SocleEtDemandesTest extends TestCase
{
    use RefreshDatabase;

    private Agence $agence;

    private User $demandeur;

    private User $superieur;

    private User $gestionnaire;

    private User $superAdmin;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed(RolesAndPermissionsSeeder::class);
        $this->agence = Agence::factory()->create();
        $this->demandeur = $this->compte('Demandeur');
        $this->superieur = $this->compte(['Demandeur', 'Superieur'], ['superieur' => 1]);
        $this->gestionnaire = $this->compte(['Demandeur', 'Gestionnaire']);
        $this->superAdmin = $this->compte(['Demandeur', 'SuperAdmin']);
    }

    private function compte(string|array $roles, array $attr = []): User
    {
        $u = User::factory()->create(array_merge(['agence_id' => $this->agence->id], $attr));
        $u->assignRole($roles);

        return $u;
    }

    private function article(int $stock = 50)
    {
        return EtatStockHistorique::fabrique(['stock_disponible' => $stock, 'stock_initial' => $stock, 'parametre_le' => now()]);
    }

    private function demande(string $statut, array $attr = []): Demande
    {
        $d = Demande::factory()->create(array_merge(['user_id' => $this->demandeur->id, 'superieur_id' => $this->superieur->id, 'statut' => $statut], $attr));
        ArticleDemande::factory()->create(['demande_id' => $d->id, 'article_id' => $this->article()->id, 'quantite' => 4, 'quantite_accordee' => 3]);

        return $d->fresh();
    }

    // ================= E1 =================

    public function test_e1_journal_des_mouvements_pagine_et_filtre(): void
    {
        $a = $this->article(500);
        $b = $this->article(500);
        foreach (range(1, 55) as $i) {
            EtatStockHistorique::mouvement(['article_id' => $a->id, 'type' => 'ENTREE', 'quantite' => 1, 'motif' => "Réception {$i}", 'date_mouvement' => now()->subDays($i)->toDateString()]);
        }
        EtatStockHistorique::mouvement(['article_id' => $b->id, 'type' => 'SORTIE', 'quantite' => 2, 'motif' => 'Livraison', 'date_mouvement' => now()->toDateString()]);

        $page = $this->actingAs($this->gestionnaire)->get(route('mouvements.index'))->assertOk();
        $mouvements = $page->viewData('mouvements');
        $this->assertSame(56, $mouvements->total());
        $this->assertCount(MouvementStockController::PAR_PAGE, $mouvements->items());
        $page->assertSee('56 mouvement(s)')->assertSee('page=2', false);

        $deuxieme = $this->actingAs($this->gestionnaire)->get(route('mouvements.index', ['page' => 2]))->assertOk()->viewData('mouvements');
        $this->assertCount(6, $deuxieme->items());

        $sorties = $this->actingAs($this->gestionnaire)->get(route('mouvements.index', ['type' => 'SORTIE']))->viewData('mouvements');
        $this->assertSame(1, $sorties->total());
        $parArticle = $this->actingAs($this->gestionnaire)->get(route('mouvements.index', ['article_id' => $b->id]))->viewData('mouvements');
        $this->assertSame([$b->id], collect($parArticle->items())->pluck('article_id')->unique()->values()->all());
        $periode = $this->actingAs($this->gestionnaire)->get(route('mouvements.index', ['du' => now()->subDays(5)->toDateString(), 'au' => now()->toDateString()]))->viewData('mouvements');
        $this->assertSame(6, $periode->total());

        $this->actingAs($this->gestionnaire)->get(route('mouvements.index', ['type' => 'INVENTE']))->assertSessionHasErrors('type');
    }

    public function test_e1_refus_par_cle_etrangere_sans_page_d_erreur(): void
    {
        $categorie = Categorie::factory()->create();
        $this->article()->forceFill(['categorie_id' => $categorie->id])->saveQuietly();
        Route::middleware('web')->delete('/_essai-1451', fn () => DB::table('categories')->where('id', $categorie->id)->delete());

        $this->actingAs($this->superAdmin)->from('/categories')->delete('/_essai-1451')
            ->assertRedirect('/categories')->assertSessionHas('error', Handler::MESSAGE_REFERENCE_UTILISEE);
        $this->assertTrue(Categorie::whereKey($categorie->id)->exists());
    }

    public function test_e1_page_mon_compte_et_changement_volontaire_du_mot_de_passe(): void
    {
        $this->actingAs($this->demandeur)->get(route('dashboard'))->assertOk()->assertSee(route('profile.edit'), false);
        $this->actingAs($this->demandeur)->get(route('profile.edit'))->assertOk()
            ->assertSee('Changer mon mot de passe')->assertSee('name="current_password"', false)
            ->assertSee(\App\Comptes\PolitiqueMotDePasse::description())
            ->assertDontSee('userDeletion');

        $this->actingAs($this->demandeur)->from(route('profile.edit'))->put(route('password.update'), [
            'current_password' => 'password', 'password' => 'Nouveau#Secret2026', 'password_confirmation' => 'Nouveau#Secret2026',
        ])->assertSessionHasNoErrors()->assertSessionHas('status', 'password-updated');
        $this->assertTrue(\Illuminate\Support\Facades\Hash::check('Nouveau#Secret2026', $this->demandeur->fresh()->password));

        $this->actingAs($this->demandeur)->from(route('profile.edit'))->put(route('password.update'), [
            'current_password' => 'Nouveau#Secret2026', 'password' => 'court', 'password_confirmation' => 'court',
        ])->assertSessionHasErrorsIn('updatePassword', 'password');
    }

    public function test_e1_interface_et_messages_de_validation_en_francais(): void
    {
        $this->assertSame('fr', app()->getLocale());
        $this->assertSame('Le champ adresse e-mail est obligatoire.', trans('validation.required', ['attribute' => trans('validation.attributes.email')]));
        $this->assertSame('Ces identifiants ne correspondent à aucun compte.', trans('auth.failed'));
    }

    public function test_e1_bouton_modifier_des_categories_selon_la_capacite_reelle(): void
    {
        $categorie = Categorie::factory()->create();
        $this->actingAs($this->gestionnaire)->get(route('categories.show', $categorie))->assertOk()->assertSee(route('categories.edit', $categorie), false);
    }

    // ================= E2 =================

    public function test_e2_creation_et_modification_validees_cote_serveur(): void
    {
        $avant = Demande::count();
        $this->actingAs($this->demandeur)->from(route('demandes.create'))->post(route('demandes.store'), ['objet' => ''])
            ->assertSessionHasErrors(['objet' => 'L’objet de la demande est obligatoire.']);
        $this->actingAs($this->demandeur)->from(route('demandes.create'))->post(route('demandes.store'), ['objet' => str_repeat('x', 256)])
            ->assertSessionHasErrors(['objet' => 'L’objet de la demande ne peut pas dépasser 255 caractères.']);
        $this->actingAs($this->demandeur)->from(route('demandes.create'))->post(route('demandes.store'), ['objet' => ['tableau']])
            ->assertSessionHasErrors('objet');
        $this->assertSame($avant, Demande::count());

        $this->actingAs($this->demandeur)->post(route('demandes.store'), ['objet' => 'Fournitures', 'description' => 'Pour le service'])->assertRedirect(route('mes.demandes'));
        $d = Demande::latest('id')->firstOrFail();
        $this->assertSame(['Fournitures', 'Pour le service'], [$d->objet, $d->description]);

        $this->actingAs($this->demandeur)->from('/x')->put(route('demandes.update', $d), ['objet' => ''])->assertSessionHasErrors('objet');
        $this->assertSame('Fournitures', $d->fresh()->objet);
    }

    public function test_e2_lignes_modifiees_apres_soumission_journalisees_et_brouillon_non_journalise(): void
    {
        $brouillon = $this->demande('En préparation');
        $a = $this->article();
        $this->actingAs($this->demandeur)->post(route('article_demande.store'), ['demande_id' => $brouillon->ulid, 'article_id' => $a->id, 'quantite' => 2])->assertSessionHas('success');
        $this->assertSame(0, $brouillon->historique()->where('action', 'modification_lignes')->count());

        $soumise = $this->demande('En attente supérieur');
        $this->actingAs($this->demandeur)->post(route('article_demande.store'), ['demande_id' => $soumise->ulid, 'article_id' => $a->id, 'quantite' => 5])->assertSessionHas('success');
        $ligne = ArticleDemande::where('demande_id', $soumise->id)->where('article_id', $a->id)->firstOrFail();
        $this->actingAs($this->demandeur)->put(route('article-demandes.update', $ligne->ulid), ['article_id' => $a->id, 'quantite' => 7])->assertSessionHas('success');
        $this->actingAs($this->demandeur)->delete(route('article_demande.destroy', $ligne->ulid))->assertSessionHas('success');

        $journal = $soumise->historique()->where('action', 'modification_lignes')->orderBy('id')->get();
        $this->assertSame(['ajout', 'modification', 'retrait'], $journal->pluck('donnees.operation')->all());
        $this->assertSame(5, $journal[1]->donnees['avant']['quantite']);
        $this->assertSame(7, $journal[1]->donnees['apres']['quantite']);
        $this->assertSame(7, $journal[2]->donnees['avant']['quantite']);
        $this->assertSame((int) $this->demandeur->id, (int) $journal[0]->effectue_par);
        $this->assertSame('Modification des articles après soumission', $journal[0]->libelleAction());

        $this->actingAs($this->superieur)->get(route('demandes.show', $soumise))->assertOk()->assertSee('Retrait : ');
    }

    public function test_e2_archivage_motive_journalise_et_interdit_apres_livraison(): void
    {
        $d = $this->demande('En attente gestionnaire', ['validation_superieur' => 1]);

        $this->actingAs($this->gestionnaire)->delete(route('demandes.destroy', $d), ['motif_archivage' => 'X'])->assertForbidden();
        $this->actingAs($this->superAdmin)->from('/demandes')->delete(route('demandes.destroy', $d), ['motif_archivage' => '   '])
            ->assertSessionHas('error', 'Le motif de l’archivage est obligatoire.');
        $this->assertSame(0, (int) $d->fresh()->archiver);

        $this->actingAs($this->superAdmin)->delete(route('demandes.destroy', $d), ['motif_archivage' => 'Doublon'])->assertRedirect(route('demandes.index'));
        $this->assertSame(1, (int) $d->fresh()->archiver);
        $trace = $d->historique()->where('action', 'archivage')->sole();
        $this->assertSame(['Doublon', (int) $this->superAdmin->id, 'administration'], [$trace->motif, (int) $trace->effectue_par, $trace->etape]);

        foreach (Demande::STATUTS_APRES_LIVRAISON as $statut) {
            $livree = $this->demande($statut);
            $this->actingAs($this->superAdmin)->from('/demandes')->delete(route('demandes.destroy', $livree), ['motif_archivage' => 'Essai'])
                ->assertSessionHas('error', DemandeController::MESSAGE_ARCHIVAGE_APRES_LIVRAISON);
            $this->assertSame(0, (int) $livree->fresh()->archiver, $statut);
            $this->assertFalse(\App\Interface\ActionsDemande::pour($this->superAdmin, $livree->fresh())['archiver'], "{$statut} : bouton d’archivage masqué");
        }
    }

    public function test_e2_lot2_quantites_accordees_conservees_apres_rejet_final(): void
    {
        $d = $this->demande('En attente validation finale', ['validation_superieur' => 1, 'validation_gestionnaire' => 1]);
        $validateur = $this->compte(['Demandeur', 'ValidateurDemande']);
        $avant = ArticleDemande::where('demande_id', $d->id)->pluck('quantite_accordee', 'id')->all();

        $this->actingAs($validateur)->from('/x')->put(route('demandes.rejet.finale', $d), ['motif_rejet' => 'Quantités à revoir'])->assertSessionHasNoErrors()->assertSessionMissing('error');

        $this->assertNotSame('En attente validation finale', $d->fresh()->statut);
        $this->assertSame($avant, ArticleDemande::where('demande_id', $d->id)->pluck('quantite_accordee', 'id')->all(), 'Lot 2 : jamais de remise à zéro automatique.');
    }
}
