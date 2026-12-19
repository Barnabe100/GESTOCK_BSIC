<?php

namespace Tests\Feature\Evolution;

use App\Demandes\JournalDemandes;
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
use App\Models\Service;
use App\Models\User;
use App\Stock\OrigineMouvement;
use Database\Seeders\RolesAndPermissionsSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Str;
use Tests\TestCase;
use Tests\Support\EtatStockHistorique;

/**
 * Mission corrective finale : cinq décisions définitives (D1 à D5).
 * Scénarios 1 à 38 du cahier de tests ; les scénarios 17 (données existantes)
 * et 22 (concurrence réelle) sont dans CorrectifsFinauxTransactionsTest.
 */
class CorrectifsFinauxTest extends TestCase
{
    use RefreshDatabase;

    private Agence $agence;

    private User $demandeur;

    private User $superieur;

    private User $gestionnaire;

    private User $validateur;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed(RolesAndPermissionsSeeder::class);
        $this->agence = Agence::factory()->create();
        $dep = Departement::factory()->create(['agence_id' => $this->agence->id]);
        $srv = Service::factory()->create(['departement_id' => $dep->id]);
        $attr = ['agence_id' => $this->agence->id, 'departement_id' => $dep->id, 'service_id' => $srv->id];
        $this->demandeur = $this->compte('Demandeur', $attr);
        $this->superieur = $this->compte(['Demandeur', 'Superieur'], ['superieur' => 1]);
        $this->gestionnaire = $this->compte(['Demandeur', 'Gestionnaire']);
        $this->validateur = $this->compte(['Demandeur', 'ValidateurDemande']);
    }

    private function compte(string|array $roles, array $attr = [], ?Agence $agence = null): User
    {
        $u = User::factory()->create(array_merge(['agence_id' => ($agence ?? $this->agence)->id], $attr));
        $u->assignRole($roles);

        return $u;
    }

    private function article(int $stock, string $libelle = null): Article
    {
        return EtatStockHistorique::fabrique(['stock_disponible' => $stock, 'stock_initial' => $stock, 'libelle' => $libelle ?? 'Article '.Str::random(4)]);
    }

    /** Demande à l'étape voulue, avec ses lignes [article, quantité demandée, quantité accordée]. */
    private function demande(string $etape, array $lignes): Demande
    {
        $etats = [
            'gest' => ['statut' => 'En attente gestionnaire', 'validation_superieur' => 1],
            'finale' => ['statut' => 'En attente validation finale', 'validation_superieur' => 1, 'validation_gestionnaire' => 1],
            'livraison' => ['statut' => 'En attente livraison', 'validation_superieur' => 1, 'validation_gestionnaire' => 1, 'validation_finale' => 1],
            'sup' => ['statut' => 'En attente supérieur'],
        ];
        $d = Demande::factory()->create(array_merge(['user_id' => $this->demandeur->id, 'superieur_id' => $this->superieur->id,
            'date' => '2026-11-20', 'validation_superieur' => 0, 'validation_gestionnaire' => 0, 'validation_finale' => 0, 'livraison' => 0], $etats[$etape]));
        foreach ($lignes as [$article, $q, $acc]) {
            ArticleDemande::factory()->create(['demande_id' => $d->id, 'article_id' => $article->id, 'quantite' => $q, 'quantite_accordee' => $acc]);
        }

        return $d->fresh();
    }

    private function saisir(Demande $d, array $quantites, ?string $motif = null)
    {
        return $this->actingAs($this->gestionnaire)->from('/x')->put(route('demandes.valider', $d),
            array_filter(['quantite_accordee' => $quantites, 'motif_modification' => $motif], fn ($v) => $v !== null));
    }

    private function livrer(Demande $d)
    {
        return $this->actingAs($this->gestionnaire)->from('/x')->post(route('demandes.livrer', $d));
    }

    // ======================= D1 : URL =======================

    public function test_d1_1_2_7_8_9_consultation_anciennes_et_nouvelles_url(): void
    {
        $d = $this->demande('sup', [[$this->article(10), 2, null]]);

        // 1 : ancienne URL de consultation, utilisateur autorisé -> 302 vers l'ULID.
        $this->actingAs($this->demandeur)->get("/demandes/{$d->id}")->assertStatus(302)->assertRedirect(route('demandes.show', $d));
        // 7 : nouvelle URL ULID -> fonctionnement normal (9 : aucune redirection).
        $this->actingAs($this->demandeur)->get(route('demandes.show', $d))->assertOk();
        $this->actingAs($this->superieur)->get(route('demandes.show', $d))->assertOk();

        // 2 : sans autorisation -> 403, ni redirection ni ULID.
        $etranger = $this->compte('Demandeur', [], Agence::factory()->create());
        $r = $this->actingAs($etranger)->get("/demandes/{$d->id}");
        $r->assertForbidden();
        $this->assertNull($r->headers->get('Location'));
        $this->assertStringNotContainsString($d->ulid, $r->getContent());

        // 8 : ULID inconnu -> 404.
        $this->actingAs($this->demandeur)->get('/demandes/'.strtolower((string) Str::ulid()))->assertNotFound();

        // 9 : pas de boucle : une seule redirection, puis 200.
        $this->followingRedirects()->actingAs($this->demandeur)->get("/demandes/{$d->id}")->assertOk();
    }

    public function test_d1_3_4_5_6_actions_par_ancien_identifiant_numerique_refusees_en_404(): void
    {
        $a = $this->article(10);
        $sup = $this->demande('sup', [[$a, 2, null]]);
        $gest = $this->demande('gest', [[$a, 2, null]]);
        $livr = $this->demande('livraison', [[$a, 2, 2]]);

        // 3 : validation, 4 : rejet, 5 : modification, 6 : livraison.
        $this->actingAs($this->superieur)->put("/demandes/{$sup->id}/valider-superieur")->assertNotFound();
        $this->actingAs($this->gestionnaire)->put("/demandes/{$gest->id}/valider", ['quantite_accordee' => [$a->id => 1]])->assertNotFound();
        $this->actingAs($this->superieur)->put("/demandes/{$sup->id}/rejeter-superieur", ['commentaire' => 'x'])->assertNotFound();
        $this->actingAs($this->gestionnaire)->put("/demandes/{$gest->id}/rejeter-gestionnaire", ['commentaire' => 'x'])->assertNotFound();
        $this->actingAs($this->demandeur)->put("/demandes/{$sup->id}", ['objet' => 'Modifié'])->assertNotFound();
        $this->actingAs($this->gestionnaire)->post("/demandes/{$livr->id}/livrer")->assertNotFound();

        // Aucune action exécutée.
        $this->assertSame('En attente supérieur', $sup->fresh()->statut);
        $this->assertSame([0, null], [(int) $gest->fresh()->validation_gestionnaire, $gest->articles()->first()->quantite_accordee]);
        $this->assertNotSame('Modifié', $sup->fresh()->objet);
        $this->assertSame([0, 0], [(int) $livr->fresh()->livraison, MouvementStock::count()]);
        $this->assertSame(0, HistoriqueDemande::count());
    }

    // ======================= D2 : mouvements de stock =======================

    public function test_d2_10_11_15_livraison_origine_reference_et_anti_double_livraison(): void
    {
        $a = $this->article(10, 'Ramette');
        $d = $this->demande('livraison', [[$a, 3, 3]]);

        $this->livrer($d)->assertSessionHas('success', 'Demande livrée');
        $m = MouvementStock::sole();
        $this->assertSame(
            ['SORTIE', OrigineMouvement::DEMANDE, $d->id, $d->numero, 'Livraison demande '.$d->numero],
            [$m->type, $m->source_type, (int) $m->source_id, $m->reference_source, $m->motif]
        );
        $this->assertStringNotContainsString('N° '.$d->id, $m->motif, 'Plus d’identifiant interne dans le motif.');
        $this->assertTrue($m->source()->is($d));

        // 15 : anti-double livraison toujours opérationnel (indicateur remis à zéro).
        $d->forceFill(['livraison' => 0, 'statut' => 'En attente livraison'])->save();
        $this->livrer($d)->assertSessionHas('error', 'Demande déjà livrée');
        $this->assertSame([1, 7], [MouvementStock::count(), (int) $a->fresh()->stock_disponible]);

        // Ancien format (sortie antérieure au correctif, sans origine) toujours reconnu.
        $ancienne = $this->demande('livraison', [[$a, 1, 1]]);
        EtatStockHistorique::mouvement(['article_id' => $a->id, 'type' => 'SORTIE', 'quantite' => 1,
            'motif' => 'Livraison demande N° '.$ancienne->id, 'date_mouvement' => now()]);
        $this->livrer($ancienne)->assertSessionHas('error', 'Demande déjà livrée');
    }

    public function test_d2_12_13_14_archivage_conserve_le_mouvement_et_suppression_physique_interdite(): void
    {
        $a = $this->article(10);
        $d = $this->demande('livraison', [[$a, 2, 2]]);
        $this->livrer($d);
        $numero = $d->numero;

        // 12 et 14 : E2 (M-03, règle de la mission de finalisation) : une demande
        // LIVRÉE ne peut plus être archivée, même avec un motif ; elle reste
        // consultable avec son mouvement (auparavant, l'archivage était permis).
        $this->actingAs($this->compte('SuperAdmin'))->from('/demandes')
            ->delete(route('demandes.destroy', $d), ['motif_archivage' => 'Essai'])
            ->assertSessionHas('error', \App\Http\Controllers\DemandeController::MESSAGE_ARCHIVAGE_APRES_LIVRAISON);
        $this->assertSame(0, (int) $d->fresh()->archiver);
        $m = MouvementStock::sole();
        $this->assertSame([$numero, $d->id], [$m->reference_source, (int) $m->source_id]);
        $page = $this->actingAs($this->gestionnaire)->get(route('mouvements.index'))->assertOk()->getContent();
        $this->assertStringContainsString('Livraison demande '.$numero, $page);

        // 13 : suppression physique refusée ; la demande et le mouvement restent.
        try {
            $d->fresh()->delete();
            $this->fail('La suppression aurait dû être refusée.');
        } catch (\LogicException $e) {
            $this->assertStringContainsString('mouvements de stock', $e->getMessage());
        }
        $this->assertNotNull(Demande::find($d->id));
        $this->assertSame(1, MouvementStock::count());

        // Une demande sans mouvement reste supprimable par le code (aucun chemin applicatif ne le fait).
        $sans = $this->demande('sup', [[$a, 1, null]]);
        $sans->delete();
        $this->assertNull(Demande::find($sans->id));
    }

    public function test_d2_16_autres_origines_et_controles_d_integrite(): void
    {
        // Réception de commande : origine COMMANDE et numéro de bon.
        $a = $this->article(0);
        $c = Commande::forceCreate(['numero_bon_commande' => 'BC-2026-077', 'date' => '2026-11-20', 'montant' => 500,
            'fournisseur_id' => Fournisseur::factory()->create()->id, 'statut' => 'Validée', 'validation' => 1, 'livraison' => 0, 'archiver' => 0]);
        $ligne = ArticleCommande::create(['commande_id' => $c->id, 'article_id' => $a->id, 'quantite' => 5, 'prix_unitaire' => 100,
            'quantite_livree' => 0, 'quantite_restante' => 5]);
        $this->actingAs($this->gestionnaire)->from('/commandes')->put(route('commandes.livrer', $c),
            ['date_livraison' => now()->toDateString(), 'quantites' => [$ligne->id => 5], 'jeton_reception' => (string) Str::uuid()])->assertSessionHasNoErrors();
        $entree = MouvementStock::where('type', 'ENTREE')->sole();
        $this->assertSame([OrigineMouvement::COMMANDE, $c->id, 'BC-2026-077'], [$entree->source_type, (int) $entree->source_id, $entree->reference_source]);

        // Mise au rebut : type d'origine sans entité source.
        $this->actingAs($this->gestionnaire)->from('/x')->put(route('articles.rebut', $a->id), ['quantite' => 1, 'motif' => 'Cassé', 'date_rebut' => '2026-11-26']);
        $rebut = MouvementStock::where('type', 'REBUT')->sole();
        $this->assertSame([OrigineMouvement::MISE_AU_REBUT, null, null, 'Cassé'], [$rebut->source_type, $rebut->source_id, $rebut->reference_source, $rebut->motif]);

        // Contrôles d'intégrité de la relation polymorphique applicative.
        $base = ['article_id' => $a->id, 'type' => 'SORTIE', 'quantite' => 1, 'date_mouvement' => now()];
        foreach ([
            ['source_type' => 'INCONNU'],
            ['source_type' => OrigineMouvement::DEMANDE, 'source_id' => 999999, 'reference_source' => 'DEM-2026-999999'],
            ['source_type' => OrigineMouvement::DEMANDE, 'source_id' => Demande::factory()->create(['user_id' => $this->demandeur->id])->id],
            ['source_id' => 1],
            ['source_type' => OrigineMouvement::MISE_AU_REBUT, 'source_id' => 1],
        ] as $cas) {
            try {
                MouvementStock::create($base + $cas);
                $this->fail('Origine invalide acceptée : '.json_encode($cas));
            } catch (\LogicException $e) {
                // H2d : refus par les contrôles d'intégrité (saving), AVANT la garde d'écriture hors registre.
                $this->assertNotInstanceOf(\App\Stock\Protection\EcritureStockInterdite::class, $e, json_encode($cas));
            }
        }
        // Origine non modifiable une fois enregistrée (garde d'origine, avant l'immutabilité H2d).
        $this->expectException(\LogicException::class);
        $this->expectExceptionMessage('L’origine d’un mouvement de stock ne peut pas être modifiée.');
        $entree->update(['reference_source' => 'BC-FAUX']);
    }

    // ======================= D3 : quantité accordée bornée au stock =======================

    public function test_d3_18_19_20_21_borne_du_stock_au_moment_de_l_attribution(): void
    {
        $a = $this->article(7, 'Classeur');
        $d = $this->demande('gest', [[$a, 10, null]]);

        // Formulaire : la saisie est bornée à 7 (stock) et non à 10 (demandée).
        $page = $this->actingAs($this->gestionnaire)->get(route('demandes.gestionnaire'))->getContent();
        $this->assertMatchesRegularExpression('#name="quantite_accordee\['.$a->id.'\]"[^>]*max="7"#s', $page);

        // 20 et 21 : 8 > 7 refusé (requête HTTP directe), sans aucune écriture.
        $this->saisir($d, [$a->id => 8])->assertSessionHas('error', 'La quantité accordée pour « Classeur » (8) dépasse le stock disponible (7).');
        $this->assertSame([null, 0], [$d->articles()->first()->quantite_accordee, (int) $d->fresh()->validation_gestionnaire]);
        $this->saisir($d, [$a->id => 10])->assertSessionHas('error');

        // 19 : égal au stock accepté ; 18 : inférieur accepté (modification motivée).
        $this->saisir($d, [$a->id => 7])->assertSessionHas('success', 'Quantités accordées enregistrées');
        $this->saisir($d, [$a->id => 5], 'Partage entre services')->assertSessionHas('success', 'Quantités accordées modifiées');
        $this->assertSame(5, (int) $d->articles()->first()->quantite_accordee);
        $this->assertSame(10, (int) $d->articles()->first()->quantite, 'Quantité demandée intacte.');
    }

    public function test_d3_23_24_quantites_conservees_au_dela_du_stock_et_controle_reel_a_la_livraison(): void
    {
        $a = $this->article(7, 'Agrafeuse');
        $d = $this->demande('finale', [[$a, 10, 7]]);

        // Rejet final, puis le stock baisse à 3, puis nouvelle soumission et validation du supérieur.
        $this->actingAs($this->validateur)->from('/x')->put(route('demandes.rejet.finale', $d), ['motif_rejet' => 'Revoir'])->assertSessionHas('success');
        EtatStockHistorique::poser($a, ['stock_disponible' => 3]);
        $this->actingAs($this->demandeur)->put(route('demandes.soumettre', $d));
        $this->actingAs($this->superieur)->from('/x')->put(route('demandes.valider.superieur', $d));
        $this->assertSame(7, (int) $d->articles()->first()->quantite_accordee, '23 : conservée malgré la baisse du stock.');

        // Le formulaire affiche la valeur conservée et l'autorise.
        $page = $this->actingAs($this->gestionnaire)->get(route('demandes.gestionnaire'))->getContent();
        $this->assertMatchesRegularExpression('#name="quantite_accordee\['.$a->id.'\]"[^>]*max="7"[^>]*value="7"#s', $page);

        // Valeur conservée et non modifiée : acceptée sans motif ni nouveau contrôle.
        $this->saisir($d, [$a->id => 7])->assertSessionHas('success');
        // Modification volontaire : contrôle du stock du moment (3).
        $this->saisir($d, [$a->id => 5], 'Ajustement')->assertSessionHas('error', 'La quantité accordée pour « Agrafeuse » (5) dépasse le stock disponible (3).');
        $this->assertSame(7, (int) $d->articles()->first()->quantite_accordee);

        // 24 : la livraison garde son contrôle réel, tout ou rien.
        $this->actingAs($this->validateur)->from('/x')->put(route('demandes.validation.finale', $d))->assertSessionHas('success');
        $this->livrer($d)->assertSessionHas('error', 'Stock insuffisant pour Agrafeuse');
        $this->assertSame([3, 0], [(int) $a->fresh()->stock_disponible, MouvementStock::count()]);
        EtatStockHistorique::poser($a, ['stock_disponible' => 7]);
        $this->livrer($d)->assertSessionHas('success', 'Demande livrée');
        $this->assertSame(0, (int) $a->fresh()->stock_disponible);
    }

    // ======================= D4 : conservation et modification des quantités =======================

    public function test_d4_25_a_32_conservation_puis_modification_individuelle_motivee(): void
    {
        $x = $this->article(50, 'Stylo');
        $y = $this->article(50, 'Gomme');
        $d = $this->demande('finale', [[$x, 10, 8], [$y, 6, 6]]);

        // 32 et 25 : le rejet ne modifie pas les quantités.
        $this->actingAs($this->validateur)->from('/x')->put(route('demandes.rejet.finale', $d), ['motif_rejet' => 'Revoir']);
        $this->assertSame([8, 6], $d->articles()->orderBy('id')->pluck('quantite_accordee')->map(fn ($v) => (int) $v)->all());
        // 26 : conservées au retour chez le gestionnaire (lot D, D2 : le rejet
        // final ne repasse plus par le demandeur ni par le supérieur).
        $this->assertSame('En attente gestionnaire', $d->fresh()->statut);
        $this->assertSame([8, 6], $d->articles()->orderBy('id')->pluck('quantite_accordee')->map(fn ($v) => (int) $v)->all());
        $nbAvant = HistoriqueDemande::where('demande_id', $d->id)->count();

        // 29 : modification sans motif refusée côté serveur, rien n'est écrit.
        $this->saisir($d, [$x->id => 4, $y->id => 6])->assertSessionHas('error', 'Le motif de la modification des quantités accordées est obligatoire.');
        $this->saisir($d, [$x->id => 4, $y->id => 6], '   ')->assertSessionHas('error');
        $this->assertSame(8, (int) $d->articles()->where('article_id', $x->id)->value('quantite_accordee'));
        $this->assertSame($nbAvant, HistoriqueDemande::where('demande_id', $d->id)->count());

        // 27 et 28 : une seule ligne modifiée, l'autre ramenée à zéro par une seconde décision.
        $this->saisir($d, [$x->id => 4, $y->id => 6], 'Budget réduit')->assertSessionHas('success');
        $this->saisir($d, [$x->id => 4, $y->id => 0], 'Article plus nécessaire')->assertSessionHas('success');
        $this->assertSame([4, 0], $d->articles()->orderBy('id')->pluck('quantite_accordee')->map(fn ($v) => (int) $v)->all());
        $this->assertSame([10, 6], $d->articles()->orderBy('id')->pluck('quantite')->map(fn ($v) => (int) $v)->all(), 'Quantités demandées intactes.');

        // 30 et 31 : historisées avec demande, article, avant, après, auteur, date et motif.
        $evts = HistoriqueDemande::where('demande_id', $d->id)->orderBy('id')->get()->slice(-2)->values();
        // Lot D (D3) : la première décision après le rejet final est une nouvelle soumission au valideur final.
        $this->assertSame([JournalDemandes::NOUVELLE_SOUMISSION_FINALE, JournalDemandes::MODIFICATION_QUANTITES], $evts->pluck('action')->all());
        $this->assertSame(['Budget réduit', 'Article plus nécessaire'], $evts->pluck('motif')->all());
        foreach ($evts as $e) {
            $this->assertSame([$d->id, $this->gestionnaire->id], [(int) $e->demande_id, (int) $e->effectue_par]);
            $this->assertNotNull($e->created_at);
        }
        $lignes = collect($evts[0]->donnees['lignes'])->keyBy('article_id');
        $this->assertEquals(['article' => 'Stylo', 'avant' => 8, 'apres' => 4], collect($lignes[$x->id])->only(['article', 'avant', 'apres'])->all());
        $this->assertEquals(['article' => 'Gomme', 'avant' => 6, 'apres' => 6], collect($lignes[$y->id])->only(['article', 'avant', 'apres'])->all());
        $lignes = collect($evts[1]->donnees['lignes'])->keyBy('article_id');
        $this->assertEquals(['avant' => 6, 'apres' => 0], collect($lignes[$y->id])->only(['avant', 'apres'])->all());
    }

    // ======================= D5 : numéro métier dans les PDF =======================

    private function textePdf(string $route, array $parametres = [], ?User $par = null): string
    {
        $reponse = $this->actingAs($par ?? $this->gestionnaire)->get(route($route, $parametres));
        $reponse->assertOk();
        $this->assertSame('application/pdf', $reponse->headers->get('content-type'));
        $fichier = tempnam(sys_get_temp_dir(), 'etat');
        file_put_contents($fichier, $reponse->getContent());
        $texte = (string) shell_exec('pdftotext -layout '.escapeshellarg($fichier).' - 2>/dev/null');
        $pages = (int) trim((string) shell_exec('pdfinfo '.escapeshellarg($fichier)." 2>/dev/null | awk '/^Pages:/{print $2}'"));
        unlink($fichier);
        $this->assertGreaterThan(0, $pages, 'PDF lisible.');

        return $texte;
    }

    public function test_d5_33_34_35_36_numero_metier_dans_chaque_etat_pdf(): void
    {
        if (! trim((string) shell_exec('command -v pdftotext'))) {
            $this->markTestSkipped('pdftotext indisponible.');
        }
        $a = $this->article(50, 'Papier');
        $d1 = $this->demande('livraison', [[$a, 3, 3]]);
        $d1->forceFill(['statut' => 'Livrée - Demande clôturée', 'livraison' => 1])->save();
        $d2 = $this->demande('livraison', [[$a, 2, 2]]);
        $periode = ['date_debut' => '2026-11-01', 'date_fin' => '2026-11-30'];

        // [paramètres, demandes attendues] : les états par agence et par
        // département ne retiennent que les demandes clôturées (règle existante).
        $etats = [
            'etats.demandes.par_agence.pdf' => [$periode + ['agence_id' => $this->agence->id], [$d1]],
            'etats.demandes.par_departement.pdf' => [$periode + ['departement_id' => $this->demandeur->departement_id], [$d1]],
            'etats.demandes.validees.pdf' => [[], [$d1, $d2]],
            'etats.demandes.par_service.pdf' => [[], [$d1, $d2]],
        ];
        foreach ($etats as $route => [$parametres, $attendues]) {
            $texte = $this->textePdf($route, $parametres);
            foreach ($attendues as $d) {
                // 33 et 34 : le numéro de chaque demande, sur la ligne de cette demande.
                $this->assertStringContainsString($d->numero, $texte, "$route : {$d->numero}");
            }
            $this->assertMatchesRegularExpression('/N° (DEMANDE|demande)/', $texte, $route);
            // 35 : aucune référence « N° {identifiant interne} ».
            $this->assertDoesNotMatchRegularExpression('/N° '.$d1->id.'\b|N° '.$d2->id.'\b/', $texte, $route);
        }
    }

    public function test_d5_37_tableau_large_sans_debordement(): void
    {
        if (! trim((string) shell_exec('command -v pdftotext'))) {
            $this->markTestSkipped('pdftotext indisponible.');
        }
        // Libellés et noms longs, nombreuses lignes : chaque ligne garde toutes ses colonnes.
        $long = $this->article(500, 'Cartouche d’encre noire haute capacité compatible imprimante laser');
        $this->demandeur->update(['prenom' => 'Marie-Bernadette', 'name' => 'OUEDRAOGO-KABORE']);
        $demandes = collect(range(1, 25))->map(function () use ($long) {
            $d = $this->demande('livraison', [[$long, 120, 115]]);
            $d->forceFill(['statut' => 'Livrée - Demande clôturée', 'livraison' => 1])->save();

            return $d;
        });
        $texte = $this->textePdf('etats.demandes.par_agence.pdf', ['date_debut' => '2026-11-01', 'date_fin' => '2026-11-30', 'agence_id' => $this->agence->id]);
        foreach ($demandes as $d) {
            $this->assertStringContainsString($d->numero, $texte);
        }
        // Le numéro ne se coupe jamais (white-space: nowrap).
        $this->assertSame(25, preg_match_all('/DEM-2026-\d{6}/', $texte));
    }

    public function test_d5_38_acces_aux_pdf_inchanges(): void
    {
        $periode = ['date_debut' => '2026-11-01', 'date_fin' => '2026-11-30'];
        foreach (['etats.demandes.par_agence.pdf' => $periode, 'etats.demandes.validees.pdf' => [], 'etats.demandes.par_service.pdf' => [],
            'etats.demandes.par_departement.pdf' => $periode] as $route => $p) {
            $this->actingAs($this->demandeur)->get(route($route, $p))->assertForbidden();
        }
        auth()->logout();
        $this->get(route('etats.demandes.validees.pdf'))->assertRedirect(route('login'));
    }
}
