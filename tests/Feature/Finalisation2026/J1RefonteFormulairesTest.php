<?php

namespace Tests\Feature\Finalisation2026;

use App\Commandes\LignesCommande;
use App\Demandes\JournalDemandes;
use App\Demandes\LignesDemande;
use App\Http\Controllers\ArticleDemandeController;
use App\Http\Controllers\CommandeController;
use App\Http\Controllers\DemandeController;
use App\Models\Agence;
use App\Models\Article;
use App\Models\ArticleCommande;
use App\Models\ArticleDemande;
use App\Models\Commande;
use App\Models\Demande;
use App\Models\Departement;
use App\Models\Fournisseur;
use App\Models\HistoriqueDemande;
use App\Models\MouvementStock;
use App\Models\User;
use Database\Seeders\RolesAndPermissionsSeeder;
use DOMDocument;
use DOMXPath;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Str;
use RuntimeException;
use Tests\Support\EtatStockHistorique;
use Tests\TestCase;

/**
 * Refonte globale des formulaires de création et de modification.
 *
 * - Demandes et commandes sur une seule page (en-tête, lignes, récapitulatif),
 *   enregistrées en une seule transaction, avec les règles métier existantes
 *   (catalogue, doublons, quantités, plafond saisi, statuts, droits, journal,
 *   aucun mouvement de stock).
 * - Erreurs visibles sous les champs, valeurs conservées après un échec.
 * - Unicité propre du n° de bon de commande, des codes d'agence et de
 *   département ; contrôles de format (montant numérique, e-mail).
 * - Libellés reliés à leurs champs sur tous les formulaires.
 */
class J1RefonteFormulairesTest extends TestCase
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

    private function article(int $stock = 50, ?float $prix = 100, array $attr = []): Article
    {
        return EtatStockHistorique::fabrique(array_merge(['stock_disponible' => $stock, 'stock_initial' => $stock, 'prix_unitaire' => $prix, 'parametre_le' => now()], $attr));
    }

    private function commande(array $attr = []): Commande
    {
        return Commande::forceCreate(array_merge([
            'numero_bon_commande' => 'BC-'.Str::random(6), 'num_facture_proforma' => 'PF-1', 'libelle' => 'Fournitures',
            'date' => '2026-11-01', 'montant' => 1000, 'fournisseur_id' => Fournisseur::factory()->create()->id,
            'statut' => Commande::STATUT_PREPARATION, 'validation' => 0, 'livraison' => 0, 'archiver' => 0,
        ], $attr));
    }

    private function enteteCommande(array $attr = []): array
    {
        return array_merge([
            'numero_bon_commande' => 'BC-'.Str::random(8), 'num_facture_proforma' => 'PF-2026-01', 'date' => now()->toDateString(),
            'libelle' => 'Fournitures de bureau', 'montant' => '1000', 'fournisseur_id' => Fournisseur::factory()->create()->id,
        ], $attr);
    }

    private function dom(string $html): DOMXPath
    {
        $d = new DOMDocument();
        libxml_use_internal_errors(true);
        $d->loadHTML('<?xml encoding="utf-8"?>'.$html);
        libxml_clear_errors();

        return new DOMXPath($d);
    }

    // ================= Demandes =================

    public function test_demande_creee_avec_ses_lignes_en_une_seule_fois_sans_mouvement_de_stock(): void
    {
        $a = $this->article();
        $b = $this->article();
        $mouvements = MouvementStock::count();
        $stockA = (int) $a->stock_disponible;

        $reponse = $this->actingAs($this->demandeur)->post(route('demandes.store'), [
            'objet' => 'Fournitures',
            'description' => 'Pour le service',
            'date' => '2020-01-01', // ignorée : date imposée par le système
            'lignes' => [
                0 => ['article_id' => $a->id, 'quantite' => '3'],
                1 => ['article_id' => '', 'quantite' => ''], // ligne vide ignorée
                5 => ['article_id' => $b->id, 'quantite' => '2'],
            ],
        ]);

        $demande = Demande::latest('id')->firstOrFail();
        $reponse->assertRedirect(route('demandes.show', $demande))
            ->assertSessionHas('success', 'Demande créée avec 2 articles.')
            ->assertSessionHas('info', DemandeController::MESSAGE_SOUMISSION_A_FAIRE);

        $this->assertSame('En préparation', $demande->statut);
        $this->assertSame(now()->toDateString(), \Illuminate\Support\Carbon::parse($demande->date)->toDateString());
        $this->assertSame((int) $this->demandeur->id, (int) $demande->user_id);
        $lignes = ArticleDemande::where('demande_id', $demande->id)->orderBy('id')->get();
        $this->assertSame([[$a->id, 3], [$b->id, 2]], $lignes->map(fn ($l) => [(int) $l->article_id, (int) $l->quantite])->all());
        $this->assertTrue($lignes->every(fn ($l) => $l->quantite_accordee === null), 'Quantités accordées laissées au gestionnaire.');
        $this->assertSame($mouvements, MouvementStock::count(), 'Aucun mouvement de stock à la création.');
        $this->assertSame($stockA, (int) $a->fresh()->stock_disponible);
        // Journal : seule la création (brouillon : lignes non journalisées).
        $this->assertSame([JournalDemandes::CREATION], HistoriqueDemande::where('demande_id', $demande->id)->pluck('action')->all());
    }

    public function test_demande_sans_ligne_reste_possible_avec_le_message_d_accompagnement(): void
    {
        $this->actingAs($this->demandeur)->post(route('demandes.store'), ['objet' => 'Sans article', 'lignes' => [['article_id' => '', 'quantite' => '']]])
            ->assertRedirect(route('mes.demandes'))
            ->assertSessionHas('accompagnement', DemandeController::MESSAGE_APRES_CREATION);
        $this->assertSame(0, ArticleDemande::count());
    }

    public function test_demande_lignes_invalides_refusees_ensemble_sans_aucune_ecriture(): void
    {
        [$ok, $q0, $qDecimal] = [$this->article(), $this->article(), $this->article()];
        $archive = $this->article(10, 100, ['archiver' => 1]);
        $nonParametre = $this->article(10, 100);
        $nonParametre->forceFill(['parametre_le' => null])->saveQuietly();
        $avant = [Demande::count(), ArticleDemande::count(), HistoriqueDemande::count()];

        $this->actingAs($this->demandeur)->from(route('demandes.create'))->post(route('demandes.store'), [
            'objet' => '',
            'lignes' => [
                0 => ['article_id' => '', 'quantite' => '2'],
                1 => ['article_id' => $q0->id, 'quantite' => '0'],
                2 => ['article_id' => $qDecimal->id, 'quantite' => '1.5'],
                3 => ['article_id' => $archive->id, 'quantite' => '1'],
                4 => ['article_id' => $nonParametre->id, 'quantite' => '1'],
                5 => ['article_id' => 999999, 'quantite' => '1'],
                6 => ['article_id' => $ok->id, 'quantite' => '4'],
                7 => ['article_id' => $ok->id, 'quantite' => '4'],
            ],
        ])->assertRedirect(route('demandes.create'))->assertSessionHasErrors([
            'objet' => 'L’objet de la demande est obligatoire.',
            'lignes.0.article_id' => 'Veuillez sélectionner un article.',
            'lignes.1.quantite' => 'La quantité doit être au moins égale à 1.',
            'lignes.2.quantite' => 'La quantité doit être un nombre entier.',
            'lignes.3.article_id' => ArticleDemandeController::MESSAGE_HORS_CATALOGUE,
            'lignes.4.article_id' => ArticleDemandeController::MESSAGE_HORS_CATALOGUE,
            'lignes.5.article_id' => LignesDemande::MESSAGE_INTROUVABLE,
            'lignes.7.article_id' => LignesDemande::MESSAGE_DOUBLON,
        ])->assertSessionDoesntHaveErrors(['lignes.6.article_id']);

        $this->assertSame($avant, [Demande::count(), ArticleDemande::count(), HistoriqueDemande::count()]);
    }

    public function test_demande_erreurs_affichees_sous_les_champs_et_lignes_conservees(): void
    {
        $a = $this->article();
        $b = $this->article();

        $html = $this->actingAs($this->demandeur)->from(route('demandes.create'))->followingRedirects()->post(route('demandes.store'), [
            'objet' => '',
            'description' => 'Texte conservé',
            'lignes' => [
                0 => ['article_id' => $a->id, 'quantite' => '7'],
                3 => ['article_id' => $b->id, 'quantite' => '0'],
            ],
        ])->assertOk()->getContent();

        $this->assertStringContainsString('data-recap-erreurs', $html, 'Récapitulatif des erreurs.');
        $this->assertMatchesRegularExpression('#id="objet_erreur" class="invalid-feedback d-block"[^>]*>L’objet de la demande est obligatoire\.#u', $html);
        $this->assertMatchesRegularExpression('#id="lignes_3_quantite_erreur" class="invalid-feedback d-block"[^>]*>La quantité doit être au moins égale à 1\.#u', $html);
        $this->assertStringContainsString('Texte conservé', $html);
        // Les deux lignes dynamiques sont réaffichées avec leurs valeurs et leurs clés.
        $this->assertMatchesRegularExpression('#name="lignes\[0\]\[quantite\]"[^>]*value="7"#s', $html);
        $this->assertMatchesRegularExpression('#<option value="'.$a->id.'" selected>#', $html);
        $this->assertMatchesRegularExpression('#name="lignes\[3\]\[quantite\]"[^>]*value="0"#s', $html);
        $this->assertStringContainsString('data-prochain-index="4"', $html);
    }

    public function test_demande_avertissement_de_stock_non_bloquant_sans_valeur_de_stock(): void
    {
        $rare = $this->article(2);
        $this->actingAs($this->demandeur)->post(route('demandes.store'), [
            'objet' => 'Urgent', 'lignes' => [['article_id' => $rare->id, 'quantite' => '9']],
        ])->assertSessionHas('warning', fn ($m) => str_starts_with($m, ArticleDemandeController::AVERTISSEMENT_STOCK) && str_contains($m, $rare->libelle) && ! str_contains($m, ' 2 '));
        $this->assertSame(9, (int) ArticleDemande::firstOrFail()->quantite);
    }

    public function test_demande_creation_annulee_entierement_si_une_ligne_echoue(): void
    {
        $a = $this->article();
        $b = $this->article();
        $avant = [Demande::count(), ArticleDemande::count(), HistoriqueDemande::count()];
        $n = 0;
        ArticleDemande::creating(function () use (&$n) {
            if (++$n === 2) {
                throw new RuntimeException('Échec simulé de la deuxième ligne');
            }
        });

        $this->withoutExceptionHandling();
        try {
            $this->actingAs($this->demandeur)->post(route('demandes.store'), [
                'objet' => 'Atomique', 'lignes' => [['article_id' => $a->id, 'quantite' => 1], ['article_id' => $b->id, 'quantite' => 1]],
            ]);
            $this->fail('Exception attendue');
        } catch (RuntimeException $e) {
            $this->assertSame('Échec simulé de la deuxième ligne', $e->getMessage());
        }

        $this->assertSame($avant, [Demande::count(), ArticleDemande::count(), HistoriqueDemande::count()], 'Ni en-tête, ni ligne, ni journal.');
    }

    private function demandeAvecLignes(string $statut = 'En préparation', array $attr = []): array
    {
        $a = $this->article();
        $b = $this->article();
        $d = Demande::factory()->create(array_merge(['user_id' => $this->demandeur->id, 'superieur_id' => $this->superieur->id, 'statut' => $statut, 'objet' => 'Initial'], $attr));
        $la = ArticleDemande::factory()->create(['demande_id' => $d->id, 'article_id' => $a->id, 'quantite' => 4, 'quantite_accordee' => 3]);
        $lb = ArticleDemande::factory()->create(['demande_id' => $d->id, 'article_id' => $b->id, 'quantite' => 2]);

        return [$d->fresh(), $a, $b, $la, $lb];
    }

    public function test_demande_modifiee_sur_la_meme_page_en_tete_et_lignes(): void
    {
        [$d, $a, $b, $la, $lb] = $this->demandeAvecLignes();
        $c = $this->article();
        $mouvements = MouvementStock::count();

        $html = $this->actingAs($this->demandeur)->get(route('demandes.edit', $d))->assertOk()->getContent();
        $this->assertStringContainsString('name="avec_lignes" value="1"', $html);
        $this->assertMatchesRegularExpression('#name="lignes\[0\]\[quantite\]"[^>]*value="4"#s', $html);
        $this->assertMatchesRegularExpression('#name="lignes\[1\]\[quantite\]"[^>]*value="2"#s', $html);

        $this->actingAs($this->demandeur)->put(route('demandes.update', $d), [
            'objet' => 'Objet corrigé', 'avec_lignes' => 1,
            'lignes' => [
                0 => ['article_id' => $a->id, 'quantite' => '6'], // modifiée
                // $b retiré
                2 => ['article_id' => $c->id, 'quantite' => '1'], // ajoutée
            ],
        ])->assertRedirect(route('mes.demandes'))->assertSessionHas('success', 'Demande mise à jour');

        $this->assertSame('Objet corrigé', $d->fresh()->objet);
        $this->assertSame('En préparation', $d->fresh()->statut, 'Statut inchangé.');
        $ligneA = $la->fresh();
        $this->assertSame(6, (int) $ligneA->quantite);
        $this->assertSame(3, (int) $ligneA->quantite_accordee, 'Ligne conservée sur place : quantité accordée jamais remise à zéro.');
        $this->assertNull($lb->fresh(), 'Ligne retirée.');
        $this->assertSame(1, ArticleDemande::where('demande_id', $d->id)->where('article_id', $c->id)->count());
        $this->assertSame($mouvements, MouvementStock::count());
        $this->assertSame(0, HistoriqueDemande::where('demande_id', $d->id)->where('action', JournalDemandes::MODIFICATION_LIGNES)->count(), 'Brouillon : non journalisé.');
    }

    public function test_demande_soumise_chaque_modification_de_ligne_est_journalisee(): void
    {
        [$d, $a, $b] = $this->demandeAvecLignes('En attente supérieur');
        $c = $this->article();

        $this->actingAs($this->demandeur)->put(route('demandes.update', $d), [
            'objet' => 'Initial', 'avec_lignes' => 1,
            'lignes' => [['article_id' => $a->id, 'quantite' => 5], ['article_id' => $c->id, 'quantite' => 1]],
        ])->assertSessionHasNoErrors();

        $journal = HistoriqueDemande::where('demande_id', $d->id)->where('action', JournalDemandes::MODIFICATION_LIGNES)->get();
        $operations = $journal->map(fn ($h) => (is_array($h->donnees) ? $h->donnees : json_decode((string) $h->donnees, true))['operation'])->sort()->values()->all();
        $this->assertSame(['ajout', 'modification', 'retrait'], $operations);
        $this->assertSame('En attente supérieur', $d->fresh()->statut);
    }

    public function test_demande_lignes_figees_apres_validation_du_superieur_et_pour_un_tiers(): void
    {
        [$d] = $this->demandeAvecLignes('En attente gestionnaire', ['validation_superieur' => 1]);
        $this->actingAs($this->demandeur)->get(route('demandes.edit', $d))->assertForbidden();
        $this->actingAs($this->demandeur)->put(route('demandes.update', $d), ['objet' => 'X', 'avec_lignes' => 1, 'lignes' => []])->assertForbidden();
        $this->assertSame(2, ArticleDemande::where('demande_id', $d->id)->count());

        [$d2] = $this->demandeAvecLignes();
        $this->actingAs($this->superAdmin)->put(route('demandes.update', $d2), ['objet' => 'X', 'avec_lignes' => 1, 'lignes' => []])->assertForbidden();
        $this->assertSame(2, ArticleDemande::where('demande_id', $d2->id)->count());
    }

    public function test_demande_modification_sans_le_marqueur_ne_touche_pas_aux_lignes(): void
    {
        [$d] = $this->demandeAvecLignes();
        $this->actingAs($this->demandeur)->put(route('demandes.update', $d), ['objet' => 'En-tête seul'])->assertSessionHasNoErrors();
        $this->assertSame(2, ArticleDemande::where('demande_id', $d->id)->count());
    }

    public function test_demande_article_archive_deja_present_reste_accepte_en_modification(): void
    {
        [$d, $a] = $this->demandeAvecLignes();
        $a->forceFill(['archiver' => 1])->saveQuietly();
        $this->actingAs($this->demandeur)->put(route('demandes.update', $d), [
            'objet' => 'Initial', 'avec_lignes' => 1, 'lignes' => [['article_id' => $a->id, 'quantite' => 8]],
        ])->assertSessionHasNoErrors();
        $this->assertSame([8], ArticleDemande::where('demande_id', $d->id)->pluck('quantite')->map(fn ($q) => (int) $q)->all());
    }

    // ================= Commandes =================

    public function test_commande_creee_avec_ses_lignes_montant_plafond_saisi_jamais_recalcule(): void
    {
        $a = $this->article(0, 100);
        $b = $this->article(0, 30);
        $mouvements = MouvementStock::count();
        $entete = $this->enteteCommande(['montant' => '1000']);

        $reponse = $this->actingAs($this->gestionnaire)->post(route('commandes.store'), $entete + ['lignes' => [
            0 => ['article_id' => $a->id, 'quantite' => '2', 'prix_unitaire' => '80'], // prix modifié (article à 100)
            1 => ['article_id' => '', 'quantite' => '', 'prix_unitaire' => ''],
            2 => ['article_id' => $b->id, 'quantite' => '4', 'prix_unitaire' => '30'],
        ]]);

        $commande = Commande::where('numero_bon_commande', $entete['numero_bon_commande'])->firstOrFail();
        $reponse->assertRedirect(route('commandes.show', $commande))->assertSessionHas('info', CommandeController::MESSAGE_ENREGISTREE_EN_PREPARATION);
        $this->assertSame(1000.0, (float) $commande->montant, 'Montant global = plafond saisi, jamais le total des lignes (280).');
        $this->assertSame(Commande::STATUT_PREPARATION, $commande->statut);
        $this->assertSame(0, (int) $commande->validation);
        $lignes = ArticleCommande::where('commande_id', $commande->id)->orderBy('id')->get();
        $this->assertSame([[$a->id, 2, 80.0, 0, 2], [$b->id, 4, 30.0, 0, 4]], $lignes->map(fn ($l) => [(int) $l->article_id, (int) $l->quantite, (float) $l->prix_unitaire, (int) $l->quantite_livree, (int) $l->quantite_restante])->all());
        $this->assertSame($mouvements, MouvementStock::count(), 'Aucun mouvement de stock.');
    }

    public function test_commande_total_des_lignes_au_dela_du_plafond_refuse_sans_ecriture(): void
    {
        $a = $this->article(0, 100);
        $avant = [Commande::count(), ArticleCommande::count()];

        $this->actingAs($this->gestionnaire)->from(route('commandes.create'))->post(route('commandes.store'), $this->enteteCommande(['montant' => '150']) + ['lignes' => [
            ['article_id' => $a->id, 'quantite' => '2', 'prix_unitaire' => '100'],
        ]])->assertRedirect(route('commandes.create'))->assertSessionHasErrors(['lignes' => 'Montant dépassé : le total des lignes (200,00) dépasse le montant global de la commande (150,00). Reste disponible : -50,00.']);

        $this->assertSame($avant, [Commande::count(), ArticleCommande::count()]);
    }

    public function test_commande_controles_des_lignes_et_du_montant(): void
    {
        $a = $this->article(0, 100);
        $this->actingAs($this->gestionnaire)->from(route('commandes.create'))->post(route('commandes.store'), $this->enteteCommande(['montant' => 'mille']) + ['lignes' => [
            0 => ['article_id' => '', 'quantite' => '1', 'prix_unitaire' => '10'],
            1 => ['article_id' => $a->id, 'quantite' => '0', 'prix_unitaire' => '-1'],
            2 => ['article_id' => 999999, 'quantite' => '1', 'prix_unitaire' => '1'],
            3 => ['article_id' => $a->id, 'quantite' => '1', 'prix_unitaire' => 'abc'],
            4 => ['article_id' => $a->id, 'quantite' => '1', 'prix_unitaire' => '1'],
        ]])->assertSessionHasErrors([
            'montant' => 'Le montant global de la commande doit être un nombre.',
            'lignes.0.article_id' => 'Veuillez sélectionner un article.',
            'lignes.1.quantite' => 'La quantité doit être au moins égale à 1.',
            'lignes.1.prix_unitaire' => 'Le prix unitaire ne peut pas être négatif.',
            'lignes.2.article_id' => LignesCommande::MESSAGE_INTROUVABLE,
            'lignes.3.prix_unitaire' => 'Le prix unitaire doit être un nombre.',
            'lignes.4.article_id' => LignesCommande::MESSAGE_DOUBLON,
        ]);
        $this->assertSame(0, Commande::count());

        $this->actingAs($this->gestionnaire)->from(route('commandes.create'))->post(route('commandes.store'), $this->enteteCommande(['montant' => '-5']))
            ->assertSessionHasErrors(['montant' => 'Le montant global de la commande ne peut pas être négatif.']);
    }

    public function test_commande_creation_annulee_entierement_si_une_ligne_echoue(): void
    {
        $a = $this->article(0, 10);
        $b = $this->article(0, 10);
        $n = 0;
        ArticleCommande::creating(function () use (&$n) {
            if (++$n === 2) {
                throw new RuntimeException('Échec simulé');
            }
        });

        $this->withoutExceptionHandling();
        try {
            $this->actingAs($this->gestionnaire)->post(route('commandes.store'), $this->enteteCommande() + ['lignes' => [
                ['article_id' => $a->id, 'quantite' => 1, 'prix_unitaire' => 10], ['article_id' => $b->id, 'quantite' => 1, 'prix_unitaire' => 10],
            ]]);
            $this->fail('Exception attendue');
        } catch (RuntimeException) {
        }

        $this->assertSame([0, 0], [Commande::count(), ArticleCommande::count()]);
    }

    public function test_commande_numero_de_bon_unique_message_clair_en_creation_et_en_modification(): void
    {
        $existante = $this->commande(['numero_bon_commande' => 'BC-UNIQUE']);
        $cible = $this->commande(['numero_bon_commande' => 'BC-CIBLE']);

        $this->actingAs($this->gestionnaire)->from(route('commandes.create'))->post(route('commandes.store'), $this->enteteCommande(['numero_bon_commande' => 'BC-UNIQUE']))
            ->assertSessionHasErrors(['numero_bon_commande' => CommandeController::MESSAGE_NUMERO_BON_UTILISE]);

        // Modification : doublon refusé proprement (plus d'erreur technique 1062).
        $this->actingAs($this->gestionnaire)->from(route('commandes.edit', $cible))->put(route('commandes.update', $cible), $this->enteteCommande(['numero_bon_commande' => 'BC-UNIQUE']))
            ->assertRedirect(route('commandes.edit', $cible))
            ->assertSessionHasErrors(['numero_bon_commande' => CommandeController::MESSAGE_NUMERO_BON_UTILISE]);
        $this->assertSame('BC-CIBLE', $cible->fresh()->numero_bon_commande);

        // Son propre numéro reste accepté.
        $this->actingAs($this->gestionnaire)->put(route('commandes.update', $cible), $this->enteteCommande(['numero_bon_commande' => 'BC-CIBLE', 'montant' => '500']))
            ->assertSessionHasNoErrors()->assertRedirect(route('commandes.index'));
        $this->assertSame(500.0, (float) $cible->fresh()->montant);
        $this->assertNotNull($existante->fresh());
    }

    public function test_commande_modifiee_sur_la_meme_page_lignes_et_plafond(): void
    {
        $c = $this->commande(['montant' => 1000]);
        $a = $this->article(0, 100);
        $b = $this->article(0, 50);
        $n = $this->article(0, 20);
        $la = ArticleCommande::create(['commande_id' => $c->id, 'article_id' => $a->id, 'quantite' => 2, 'prix_unitaire' => 100, 'quantite_livree' => 0, 'quantite_restante' => 2]);
        $lb = ArticleCommande::create(['commande_id' => $c->id, 'article_id' => $b->id, 'quantite' => 1, 'prix_unitaire' => 50, 'quantite_livree' => 0, 'quantite_restante' => 1]);

        $html = $this->actingAs($this->gestionnaire)->get(route('commandes.edit', $c))->assertOk()->getContent();
        $this->assertStringContainsString('name="avec_lignes" value="1"', $html);
        $this->assertMatchesRegularExpression('#name="lignes\[0\]\[prix_unitaire\]"[^>]*value="100(\.00)?"#s', $html);
        $this->assertStringContainsString('data-prix="100', $html, 'Prix de l’article proposé pour pré-remplissage.');

        // Total 3×90 + 5×20 = 370 ≤ 400 : accepté ; le montant reste celui saisi.
        $this->actingAs($this->gestionnaire)->put(route('commandes.update', $c), $this->enteteCommande(['numero_bon_commande' => $c->numero_bon_commande, 'montant' => '400']) + [
            'avec_lignes' => 1,
            'lignes' => [['article_id' => $a->id, 'quantite' => 3, 'prix_unitaire' => '90'], ['article_id' => $n->id, 'quantite' => 5, 'prix_unitaire' => '20']],
        ])->assertSessionHasNoErrors();

        $this->assertSame(400.0, (float) $c->fresh()->montant);
        $this->assertSame([3, 90.0, 3], [(int) $la->fresh()->quantite, (float) $la->fresh()->prix_unitaire, (int) $la->fresh()->quantite_restante]);
        $this->assertNull($lb->fresh());
        $this->assertSame(1, ArticleCommande::where('commande_id', $c->id)->where('article_id', $n->id)->count());

        // Plafond abaissé sous le total des lignes : tout est refusé (en-tête compris).
        $this->actingAs($this->gestionnaire)->from(route('commandes.edit', $c))->put(route('commandes.update', $c), $this->enteteCommande(['numero_bon_commande' => $c->numero_bon_commande, 'montant' => '100', 'libelle' => 'Nouveau libellé']) + [
            'avec_lignes' => 1,
            'lignes' => [['article_id' => $a->id, 'quantite' => 3, 'prix_unitaire' => '90']],
        ])->assertSessionHasErrors('lignes');
        $this->assertSame(400.0, (float) $c->fresh()->montant);
        $this->assertSame('Fournitures de bureau', $c->fresh()->libelle);
    }

    public function test_commande_conditions_de_modification_et_droits_inchanges(): void
    {
        $prete = $this->commande(['statut' => Commande::STATUT_PRETE]);
        $this->actingAs($this->gestionnaire)->get(route('commandes.edit', $prete))->assertRedirect(route('commandes.show', $prete));
        $this->actingAs($this->gestionnaire)->from(route('commandes.show', $prete))->put(route('commandes.update', $prete), $this->enteteCommande(['numero_bon_commande' => $prete->numero_bon_commande]) + ['avec_lignes' => 1, 'lignes' => []])
            ->assertSessionHas('error', CommandeController::MESSAGE_NON_MODIFIABLE);

        $validee = $this->commande(['validation' => 1, 'statut' => 'Validée']);
        $this->actingAs($this->gestionnaire)->from('/x')->put(route('commandes.update', $validee), $this->enteteCommande(['numero_bon_commande' => $validee->numero_bon_commande]))
            ->assertSessionHas('error', 'Commande déjà validée');

        // Préparation réservée aux rôles existants (le demandeur n'y accède pas).
        $this->actingAs($this->demandeur)->get(route('commandes.create'))->assertForbidden();
        $this->actingAs($this->demandeur)->post(route('commandes.store'), $this->enteteCommande())->assertForbidden();
    }

    public function test_commande_erreurs_affichees_sous_les_champs_et_lignes_conservees(): void
    {
        $a = $this->article(0, 100);
        $html = $this->actingAs($this->gestionnaire)->from(route('commandes.create'))->followingRedirects()->post(route('commandes.store'), $this->enteteCommande(['numero_bon_commande' => '', 'libelle' => 'Libellé conservé']) + ['lignes' => [
            4 => ['article_id' => $a->id, 'quantite' => '3', 'prix_unitaire' => '-2'],
        ]])->assertOk()->getContent();

        $this->assertMatchesRegularExpression('#id="numero_bon_commande_erreur" class="invalid-feedback d-block"[^>]*>Le numéro du bon de commande est obligatoire\.#u', $html);
        $this->assertMatchesRegularExpression('#id="lignes_4_prix_unitaire_erreur" class="invalid-feedback d-block"[^>]*>Le prix unitaire ne peut pas être négatif\.#u', $html);
        $this->assertStringContainsString('value="Libellé conservé"', $html);
        $this->assertMatchesRegularExpression('#name="lignes\[4\]\[quantite\]"[^>]*value="3"#s', $html);
        $this->assertStringContainsString('data-recap="plafond"', $html, 'Rappel du plafond dans le récapitulatif.');
    }

    // ================= Autres formulaires =================

    public function test_codes_agence_et_departement_en_double_refuses_proprement(): void
    {
        $a1 = Agence::factory()->create(['code' => 'AG-1']);
        $a2 = Agence::factory()->create(['code' => 'AG-2']);
        $this->actingAs($this->superAdmin)->from(route('agences.create'))->post(route('agences.store'), ['code' => 'AG-1', 'nom' => 'Doublon'])
            ->assertSessionHasErrors(['code' => 'Ce code est déjà utilisé par une autre entité.']);
        $this->actingAs($this->superAdmin)->from(route('agences.edit', $a2->id))->put(route('agences.update', $a2->id), ['code' => 'AG-1', 'nom' => 'X'])
            ->assertSessionHasErrors(['code' => 'Ce code est déjà utilisé par une autre entité.']);
        // Nom vide en modification : message, plus d'erreur technique.
        $this->actingAs($this->superAdmin)->from(route('agences.edit', $a2->id))->put(route('agences.update', $a2->id), ['code' => 'AG-2', 'nom' => ''])
            ->assertSessionHasErrors(['nom' => 'Le nom est obligatoire.']);
        $this->actingAs($this->superAdmin)->put(route('agences.update', $a2->id), ['code' => 'AG-2', 'nom' => 'Renommée'])->assertSessionHasNoErrors();
        $this->assertSame('Renommée', $a2->fresh()->nom);
        $this->assertSame('AG-1', $a1->fresh()->code);

        $d1 = Departement::factory()->create(['code' => 'DEP-1', 'agence_id' => $a1->id]);
        $d2 = Departement::factory()->create(['code' => 'DEP-2', 'agence_id' => $a1->id]);
        $this->actingAs($this->superAdmin)->from(route('departements.edit', $d2->id))->put(route('departements.update', $d2->id), ['code' => 'DEP-1', 'nom' => 'X', 'agence_id' => $a1->id])
            ->assertSessionHasErrors(['code' => 'Ce code est déjà utilisé par un autre département.']);
        $this->actingAs($this->superAdmin)->put(route('departements.update', $d2->id), ['code' => 'DEP-2', 'nom' => 'Y', 'agence_id' => $a1->id])->assertSessionHasNoErrors();
        $this->assertSame('DEP-1', $d1->fresh()->code);
    }

    public function test_fournisseur_e_mail_controle_mais_facultatif(): void
    {
        $this->actingAs($this->superAdmin)->from(route('fournisseurs.create'))->post(route('fournisseurs.store'), ['nom' => 'F', 'email' => 'pas-un-email'])
            ->assertSessionHasErrors(['email' => 'L’adresse e-mail n’est pas valide.']);
        $this->actingAs($this->superAdmin)->post(route('fournisseurs.store'), ['nom' => 'F sans e-mail'])->assertSessionHasNoErrors();
        $this->assertSame(1, Fournisseur::where('nom', 'F sans e-mail')->count());
    }

    public function test_erreurs_affichees_sous_les_champs_agences_services_inventaires(): void
    {
        $html = $this->actingAs($this->superAdmin)->from(route('agences.create'))->followingRedirects()->post(route('agences.store'), ['code' => '', 'nom' => 'Conservé'])->getContent();
        $this->assertMatchesRegularExpression('#id="code_erreur" class="invalid-feedback d-block"[^>]*>Le code est obligatoire\.#u', $html);
        $this->assertStringContainsString('value="Conservé"', $html);

        $html = $this->actingAs($this->superAdmin)->from(route('services.create'))->followingRedirects()->post(route('services.store'), ['nom' => '', 'localisation' => 'Bât. C'])->getContent();
        $this->assertMatchesRegularExpression('#id="nom_erreur" class="invalid-feedback d-block"#', $html);
        $this->assertMatchesRegularExpression('#id="departement_id_erreur" class="invalid-feedback d-block"#', $html);
        $this->assertStringContainsString('value="Bât. C"', $html);

        $controleur = $this->compte(['ControleurStock']);
        $html = $this->actingAs($controleur)->from(route('inventaires.create'))->followingRedirects()
            ->post(route('inventaires.store'), ['type' => 'PARTIEL', 'date_debut' => '2026-12-10', 'date_fin' => '2026-12-01', 'libelle' => 'Inventaire conservé'])
            ->assertOk()->getContent();
        $this->assertMatchesRegularExpression('#id="date_fin_erreur" class="invalid-feedback d-block"[^>]*>La date de fin doit être postérieure ou égale à la date de début\.#u', $html);
        $this->assertStringContainsString('value="Inventaire conservé"', $html);
    }

    public function test_libelles_relies_aux_champs_sur_tous_les_formulaires(): void
    {
        $agence = $this->agence;
        $dep = Departement::factory()->create(['agence_id' => $agence->id]);
        $srv = \App\Models\Service::factory()->create(['departement_id' => $dep->id]);
        $cat = \App\Models\Categorie::factory()->create();
        $type = \App\Models\TypeArticle::factory()->create();
        $four = Fournisseur::factory()->create();
        $article = $this->article();
        $commande = $this->commande();
        [$demande] = $this->demandeAvecLignes();

        $pages = [
            [$this->superAdmin, route('users.create')], [$this->superAdmin, route('users.edit', $this->gestionnaire)],
            [$this->superAdmin, route('articles.create')], [$this->superAdmin, route('articles.edit', $article->id)],
            [$this->demandeur, route('demandes.create')], [$this->demandeur, route('demandes.edit', $demande)],
            [$this->gestionnaire, route('commandes.create')], [$this->gestionnaire, route('commandes.edit', $commande)],
            [$this->superAdmin, route('categories.create')], [$this->superAdmin, route('categories.edit', $cat->id)],
            [$this->superAdmin, route('type-articles.create')], [$this->superAdmin, route('type-articles.edit', $type->id)],
            [$this->superAdmin, route('fournisseurs.create')], [$this->superAdmin, route('fournisseurs.edit', $four->id)],
            [$this->superAdmin, route('agences.create')], [$this->superAdmin, route('agences.edit', $agence->id)],
            [$this->superAdmin, route('departements.create')], [$this->superAdmin, route('departements.edit', $dep->id)],
            [$this->superAdmin, route('services.create')], [$this->superAdmin, route('services.edit', $srv->id)],
        ];

        foreach ($pages as [$acteur, $url]) {
            $html = $this->actingAs($acteur)->get($url)->assertOk()->getContent();
            $x = $this->dom($html);
            $this->assertStringContainsString('class="mention-requis"', $html, "$url : rappel des champs obligatoires");
            $form = $x->query('//form[.//button[@type="submit"]][.//*[contains(concat(" ", normalize-space(@class), " "), " zone-actions ")]]')->item(0);
            $this->assertNotNull($form, "$url : formulaire principal");
            $champs = $x->query('.//input[not(@type="hidden") and not(@type="checkbox") and not(@type="radio") and not(@type="search")] | .//select | .//textarea', $form);
            foreach ($champs as $champ) {
                if ($x->query('ancestor::template', $champ)->length > 0) {
                    continue;
                }
                $id = $champ->getAttribute('id');
                $nom = $champ->getAttribute('name') ?: $id;
                if ($champ->getAttribute('name') === '' && $champ->getAttribute('aria-label') !== '') {
                    continue; // affichage seul (lecture), nommé par aria-label
                }
                $this->assertNotSame('', $id, "$url : le champ « $nom » n’a pas d’identifiant");
                $this->assertGreaterThan(0, $x->query('//label[@for="'.$id.'"]')->length, "$url : aucun libellé relié au champ « $nom »");
            }
            // Chaque champ marqué obligatoire (required) affiche la marque commune.
            foreach ($x->query('.//*[@required]', $form) as $requis) {
                if ($x->query('ancestor::template', $requis)->length > 0 || in_array($requis->getAttribute('type'), ['checkbox', 'radio'], true)) {
                    continue;
                }
                $label = $x->query('//label[@for="'.$requis->getAttribute('id').'"]')->item(0);
                $this->assertNotNull($label, "$url : libellé du champ obligatoire « {$requis->getAttribute('name')} »");
                $this->assertGreaterThan(0, $x->query('.//*[contains(@class, "marque-requis")]', $label)->length, "$url : marque obligatoire absente pour « {$requis->getAttribute('name')} »");
            }
        }
    }
}
