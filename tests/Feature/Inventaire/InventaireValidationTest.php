<?php

namespace Tests\Feature\Inventaire;

use App\Etats\EtatsStock;
use App\Etats\Valorisation;
use App\Inventaires\GestionInventaires;
use App\Inventaires\RefusInventaire;
use App\Models\Article;
use App\Models\HistoriqueInventaire;
use App\Models\Inventaire;
use App\Models\InventaireLigne;
use App\Models\MouvementStock;
use App\Stock\OrigineMouvement;
use Illuminate\Database\QueryException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;
use Tests\Support\EtatStockHistorique;

/** Module Inventaire : validation, ajustements, atomicité, idempotence, CMUP et états. */
class InventaireValidationTest extends TestCase
{
    use OutilsInventaire;
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->preparerInventaire();
    }

    public function test_ecart_nul_sans_mouvement(): void
    {
        $a = $this->article('Agrafes', 10);
        $i = $this->inventaireSoumis([[$a, 10]]);
        $this->valider($i)->assertSessionHas('success');

        $this->assertSame(Inventaire::VALIDE, $i->fresh()->statut);
        $this->assertSame(0, MouvementStock::count());
        $this->assertNull($this->ligne($i, $a)->mouvement_id);
        $this->assertSame(10, (int) $a->fresh()->stock_disponible);
    }

    public function test_ecart_positif_et_negatif_avec_ajustements_signes(): void
    {
        $plus = $this->article('Surplus', 10);
        $moins = $this->article('Manque', 10);
        $i = $this->inventaireSoumis([[$plus, 13], [$moins, 6]]);

        $this->valider($i)->assertSessionHas('success', 'Inventaire validé : 2 mouvement(s) d’ajustement, 0 régularisation(s) de projection, 0 ligne(s) non comptée(s) sans mouvement.');

        $mPlus = MouvementStock::where('article_id', $plus->id)->sole();
        $this->assertSame(['AJUSTEMENT', '+', 3, OrigineMouvement::INVENTAIRE, $i->id, $i->reference, now()->toDateString()],
            [$mPlus->type, $mPlus->sens, (int) $mPlus->quantite, $mPlus->source_type, (int) $mPlus->source_id, $mPlus->reference_source, (string) $mPlus->date_mouvement]);
        $this->assertSame($this->ligne($i, $plus)->id, (int) $mPlus->inventaire_ligne_id);
        $mMoins = MouvementStock::where('article_id', $moins->id)->sole();
        $this->assertSame(['-', 4], [$mMoins->sens, (int) $mMoins->quantite]);

        // Projection et registre suivent la même variation.
        $this->assertSame([13, 13], [(int) $plus->fresh()->stock_disponible, $this->registre($plus)]);
        $this->assertSame([6, 6], [(int) $moins->fresh()->stock_disponible, $this->registre($moins)]);
        $this->assertSame(3, $this->ligne($i, $plus)->ajustement);
        $this->assertSame($mMoins->id, (int) $this->ligne($i, $moins)->mouvement_id);
        $this->assertSame(2, HistoriqueInventaire::where('inventaire_id', $i->id)->where('action', 'ajustement_cree')->count());
        $this->assertSame($this->validateur->id, (int) $i->fresh()->valide_par);
    }

    public function test_lignes_non_comptees_sans_mouvement(): void
    {
        $a = $this->article('Agrafes', 10);
        $b = $this->article('Bloc-notes', 4);
        $i = $this->creer(Inventaire::TYPE_PARTIEL, [$a, $b]);
        $this->demarrer($i);
        $this->compter($i, [$a->id => '7']);
        $this->soumettre($i);
        $this->valider($i)->assertSessionHas('success');
        $this->assertSame(0, MouvementStock::where('article_id', $b->id)->count());
        $this->assertSame(4, (int) $b->fresh()->stock_disponible);
        $this->assertSame('NON_COMPTE', $this->ligne($i, $b)->statut_comptage);
    }

    public function test_refus_si_l_ajustement_rend_le_stock_negatif(): void
    {
        $a = $this->article('Agrafes', 10);
        $i = $this->inventaireSoumis([[$a, 2]]);  // manque de 8
        $this->sortie($a, 5);                       // stock actuel 5 : 5 - 8 < 0

        $this->valider($i)->assertSessionHas('error');
        $this->assertStringContainsString('recomptées', session('error'));
        $this->assertSame(Inventaire::A_VALIDER, $i->fresh()->statut);
        $this->assertSame(1, MouvementStock::count());
        $this->assertSame(5, (int) $a->fresh()->stock_disponible);

        $this->actingAs($this->validateur)->get(route('inventaires.validation', $i))->assertOk()
            ->assertSee('Validation impossible en l’état', false)->assertSee('deviendrait négatif');
    }

    public function test_mouvements_apres_comptage_pris_en_compte_sans_reecrire_l_ecart(): void
    {
        $a = $this->article('Agrafes', 10);
        $i = $this->inventaireSoumis([[$a, 8]]); // manque de 2 constaté
        $this->sortie($a, 3);                      // livraison après le comptage
        $this->entree($a, 4, 100);                 // réception après le comptage

        $this->valider($i)->assertSessionHas('success');
        // 10 − 3 + 4 = 11, ajustement −2 : 9 = physique (8) − 3 + 4.
        $this->assertSame([9, 9], [(int) $a->fresh()->stock_disponible, $this->registre($a)]);
        $this->assertSame(-2, $this->ligne($i, $a)->ajustement);
    }

    public function test_validation_atomique_une_ligne_bloquante_annule_tout(): void
    {
        $ok = $this->article('Correct', 10);
        $ko = $this->article('Bloquant', 10);
        $i = $this->inventaireSoumis([[$ok, 12], [$ko, 4]]);
        // Stock initial modifié après le comptage (hors mouvement) : ligne bloquante.
        EtatStockHistorique::ecrire($ko->id, ['stock_initial' => 30, 'stock_disponible' => 30]);

        $this->valider($i)->assertSessionHas('error');
        $details = session('details_refus');
        $this->assertNotEmpty($details);
        $this->assertStringContainsString('Bloquant : Le registre a changé hors mouvement', $details[0]);

        $this->assertSame(0, MouvementStock::count());
        $this->assertSame(10, (int) $ok->fresh()->stock_disponible);
        $this->assertSame(Inventaire::A_VALIDER, $i->fresh()->statut);
        $this->assertNotNull($this->ligne($i, $ok)->article_engage);
        $this->assertFalse(HistoriqueInventaire::where('inventaire_id', $i->id)->whereIn('action', ['validation', 'ajustement_cree'])->exists());
    }

    public function test_erreur_en_cours_d_ecriture_annule_toute_la_validation(): void
    {
        $a = $this->article('Agrafes', 10);
        $b = $this->article('Bloc-notes', 10);
        $i = $this->inventaireSoumis([[$a, 12], [$b, 7]]);
        // Mouvement parasite déjà rattaché à la 2e ligne : la contrainte unique
        // fait échouer l'écriture du second ajustement, après le premier.
        $lb = $this->ligne($i, $b);
        \Illuminate\Support\Facades\DB::table('mouvement_stocks')->insert(['article_id' => $b->id, 'type' => 'AJUSTEMENT', 'quantite' => 1,
            'inventaire_ligne_id' => $lb->id, 'date_mouvement' => now()->toDateString(), 'created_at' => now(), 'updated_at' => now()]);
        $avant = MouvementStock::count();

        try {
            app(GestionInventaires::class)->valider($i, $this->validateur);
            $this->fail('La validation aurait dû échouer.');
        } catch (QueryException $e) {
            // attendu
        }
        $this->assertSame($avant, MouvementStock::count());
        $this->assertSame(10, (int) $a->fresh()->stock_disponible);
        $this->assertSame(Inventaire::A_VALIDER, $i->fresh()->statut);
        $this->assertNull($this->ligne($i, $a)->mouvement_id);
    }

    public function test_double_validation_sans_double_ajustement(): void
    {
        $a = $this->article('Agrafes', 10);
        $i = $this->inventaireSoumis([[$a, 7]]);
        $this->valider($i)->assertSessionHas('success');
        $this->valider($i)->assertSessionHas('error', 'Cet inventaire est déjà validé : aucun nouvel ajustement n’a été créé.');

        try {
            app(GestionInventaires::class)->valider($i->fresh(), $this->validateur);
            $this->fail('Une seconde validation doit être refusée.');
        } catch (RefusInventaire $e) {
            $this->assertStringContainsString('déjà validé', $e->getMessage());
        }
        $this->assertSame(1, MouvementStock::count());
        $this->assertSame(7, (int) $a->fresh()->stock_disponible);
        $this->assertSame(1, HistoriqueInventaire::where('inventaire_id', $i->id)->where('action', 'validation')->count());

        // Contrainte unique : jamais deux mouvements pour une ligne.
        $this->expectException(QueryException::class);
        EtatStockHistorique::mouvement(['article_id' => $a->id, 'type' => 'AJUSTEMENT', 'sens' => '-', 'quantite' => 3, 'source_type' => OrigineMouvement::INVENTAIRE,
            'source_id' => $i->id, 'reference_source' => $i->reference, 'inventaire_ligne_id' => $this->ligne($i, $a)->id, 'date_mouvement' => now()->toDateString()]);
    }

    public function test_auto_validation_interdite(): void
    {
        $double = $this->compte(['ControleurStock', 'ValidateurInventaire']);
        $a = $this->article('Agrafes', 10);
        $i = $this->creer(Inventaire::TYPE_PARTIEL, [$a], $double);
        $this->demarrer($i, $double);
        $this->compter($i, [$a->id => '7'], $double);
        $this->soumettre($i, $double)->assertSessionHas('success');

        $this->valider($i, $double)->assertForbidden();
        $this->actingAs($double)->from('/x')->put(route('inventaires.rejeter', $i), ['motif_rejet' => 'Non'])->assertForbidden();
        $this->actingAs($double)->get(route('inventaires.validation', $i))->assertOk()
            ->assertSee('vous ne pouvez ni le valider ni le rejeter')->assertDontSee('Confirmer la validation');
        $this->assertSame(0, MouvementStock::count());

        // Un contrôleur qui a seulement saisi une quantité est aussi exclu.
        $aide = $this->compte(['ControleurStock', 'ValidateurInventaire']);
        $this->assertTrue(app(\App\Inventaires\Perimetre::class)::aParticipe($double, $i));
        $this->assertFalse(app(\App\Inventaires\Perimetre::class)::aParticipe($aide, $i));

        $this->valider($i, $this->validateur)->assertSessionHas('success');
    }

    public function test_le_validateur_ne_peut_pas_modifier_les_quantites(): void
    {
        $a = $this->article('Agrafes', 10);
        $i = $this->inventaireSoumis([[$a, 7]]);
        $this->compter($i, [$a->id => '10'], $this->validateur)->assertForbidden();
        $this->actingAs($this->validateur)->get(route('inventaires.comptage', $i))->assertForbidden();
        $this->actingAs($this->validateur)->from('/x')->put(route('inventaires.reprendre', $i))->assertForbidden();
        $this->assertSame(7, $this->ligne($i, $a)->quantite_physique);
    }

    public function test_divergence_historique_conservee_sans_regularisation(): void
    {
        $a = $this->article('Agrafes', 10);
        EtatStockHistorique::poser($a, ['stock_disponible' => 14]); // écart historique +4
        $i = $this->inventaireSoumis([[$a, 8]]);                   // théorique 10 → manque 2
        $this->assertSame(4, $this->ligne($i, $a)->ecart_projection);

        $this->valider($i)->assertSessionHas('success');
        // Registre 8 ; projection 14 − 2 = 12 : l'écart historique (+4) n'est pas corrigé en silence.
        $this->assertSame([8, 12], [$this->registre($a), (int) $a->fresh()->stock_disponible]);
        $this->assertFalse(HistoriqueInventaire::where('inventaire_id', $i->id)->where('action', 'regularisation_projection')->exists());
    }

    public function test_regularisation_de_projection_explicite_et_tracee(): void
    {
        $a = $this->article('Agrafes', 10);
        EtatStockHistorique::poser($a, ['stock_disponible' => 14]);
        $b = $this->article('Bloc-notes', 5);
        EtatStockHistorique::poser($b, ['stock_disponible' => 2]); // projection < registre, écart physique nul
        $i = $this->creer(Inventaire::TYPE_PARTIEL, [$a, $b]);
        $this->demarrer($i);
        $motif = 'Reprise : stock disponible faussé par le paramétrage';
        $this->compter($i, [
            $a->id => ['quantite' => '8', 'regularisation_presente' => '1', 'regularisation' => '1', 'motif_regularisation' => $motif],
            $b->id => ['quantite' => '5', 'regularisation_presente' => '1', 'regularisation' => '1', 'motif_regularisation' => $motif],
        ])->assertSessionHas('success');
        $this->soumettre($i);

        $this->actingAs($this->validateur)->get(route('inventaires.validation', $i))->assertOk()
            ->assertSee('2 réalignement(s) de projection demandé(s)', false)->assertSee($motif)
            ->assertSee('stock disponible actuel <strong>14</strong> → attendu après validation <strong>8</strong>', false)
            ->assertSee('stock disponible actuel <strong>2</strong> → attendu après validation <strong>5</strong>', false);

        $this->valider($i)->assertSessionHas('success', 'Inventaire validé : 1 mouvement(s) d’ajustement, 2 régularisation(s) de projection, 0 ligne(s) non comptée(s) sans mouvement.');
        $this->assertSame([8, 8], [$this->registre($a), (int) $a->fresh()->stock_disponible]);
        $this->assertSame([5, 5], [$this->registre($b), (int) $b->fresh()->stock_disponible]);
        $this->assertSame(0, MouvementStock::where('article_id', $b->id)->count());

        $la = $this->ligne($i, $a);
        $this->assertSame([14, 8], [$la->projection_avant_regularisation, $la->projection_apres_regularisation]);
        $r = HistoriqueInventaire::where('inventaire_id', $i->id)->where('action', 'regularisation_projection')->where('article_id', $a->id)->sole();
        $this->assertSame(14, $r->valeur_avant['stock_disponible']);
        $this->assertSame(8, $r->valeur_apres['stock_disponible']);
        $this->assertSame($motif, $r->motif);
        $this->assertSame($this->validateur->id, (int) $r->effectue_par);
    }

    public function test_projection_ecrasee_apres_comptage_bloque_la_validation(): void
    {
        $a = $this->article('Agrafes', 10);
        $i = $this->inventaireSoumis([[$a, 8]]);
        // Écriture hors mouvement simulée directement en base : depuis H2b, le
        // paramétrage refuse d'écraser le stock disponible (voir ParametrageStockH2bTest).
        EtatStockHistorique::ecrire($a->id, ['stock_disponible' => 50]);
        $this->valider($i)->assertSessionHas('error');
        $this->assertStringContainsString('Le stock disponible a été modifié hors mouvement', session('details_refus')[0]);
        $this->assertSame(0, MouvementStock::count());
    }

    public function test_cmup_conserve_sur_manque_et_surplus_au_cmup_courant(): void
    {
        $a = $this->article('Agrafes', 0, 100);
        $this->entree($a, 10, 100, now()->subDays(10)->toDateString());
        $this->entree($a, 10, 200, now()->subDays(5)->toDateString()); // CMUP 150
        $i = $this->inventaireSoumis([[$a, 16]]);                         // manque 4
        $this->valider($i)->assertSessionHas('success');

        $m = MouvementStock::where('type', 'AJUSTEMENT')->sole();
        $v = Valorisation::pour([$a->fresh()]);
        $this->assertEqualsWithDelta(150.0, $v->cmupAvant($m->id), 0.001);
        $this->assertEqualsWithDelta(150.0, $v->cmupA($a->id, now()->toDateString()), 0.001);
        $this->assertEqualsWithDelta(600.0, $v->valeurMouvement($m->id), 0.001); // 4 × 150

        // Surplus : au CMUP courant, qui ne change pas.
        $j = $this->inventaireSoumis([[$a, 19]]); // surplus 3
        $this->valider($j)->assertSessionHas('success');
        $m2 = MouvementStock::where('type', 'AJUSTEMENT')->where('sens', '+')->sole();
        $v = Valorisation::pour([$a->fresh()]);
        $this->assertEqualsWithDelta(150.0, $v->cmupA($a->id, now()->toDateString()), 0.001);
        $this->assertEqualsWithDelta(450.0, $v->valeurMouvement($m2->id), 0.001);
    }

    public function test_cmup_indeterminable_reste_inconnu(): void
    {
        $a = $this->article('Sans coût', 0, null);
        $i = $this->inventaireSoumis([[$a, 5]]); // surplus 5 sans aucun coût connu
        $this->valider($i)->assertSessionHas('success');
        $m = MouvementStock::where('type', 'AJUSTEMENT')->sole();
        $v = Valorisation::pour([$a->fresh()]);
        $etat = $v->etatA($a->id, now()->toDateString());
        $this->assertNull($etat['cmup']);
        $this->assertSame(Valorisation::AJUSTEMENT_SANS_COUT, $etat['cause']);
        $this->assertNull($v->valeurMouvement($m->id));
    }

    public function test_etats_de_stock_presentent_les_ajustements_a_part_avec_une_equation_exacte(): void
    {
        $a = $this->article('Agrafes', 0, 100);
        $this->entree($a, 10, 100, now()->subDays(3)->toDateString());
        $b = $this->article('Bloc-notes', 0, 100);
        $this->entree($b, 5, 100, now()->subDays(3)->toDateString());
        $i = $this->inventaireSoumis([[$a, 7], [$b, 6]]);
        $this->valider($i);

        $debut = now()->subDays(5)->toDateString();
        $fin = now()->toDateString();
        $etats = new EtatsStock($debut, $fin);
        // C-B : début + entrées + surplus − sorties − manques = fin.
        $qa = collect($etats->quantite())->firstWhere('article_id', $a->id);
        $this->assertSame([0, 10, 0, 0, 3, 7], [$qa['stock_debut'], $qa['entrees'], $qa['sorties'], $qa['ajust_plus'], $qa['ajust_moins'], $qa['stock_fin']]);
        $qb = collect($etats->quantite())->firstWhere('article_id', $b->id);
        $this->assertSame([0, 5, 0, 1, 0, 6], [$qb['stock_debut'], $qb['entrees'], $qb['sorties'], $qb['ajust_plus'], $qb['ajust_moins'], $qb['stock_fin']]);

        $va = collect($etats->valorise())->firstWhere('article_id', $a->id);
        $this->assertEquals($va['stock_debut_valeur'] + $va['entree_valeur'] + $va['ajust_plus_valeur'] - $va['sortie_valeur'] - $va['ajust_moins_valeur'], $va['stock_fin_valeur']);
        $this->assertEquals([1000.0, 0.0, 300.0, 700.0], [$va['entree_valeur'], $va['sortie_valeur'], $va['ajust_moins_valeur'], $va['stock_fin_valeur']]);
        // Entrées et sorties ordinaires sans ajustement.
        $this->assertCount(1, collect($etats->entrees())->where('article_id', $b->id));
        $this->assertCount(0, collect($etats->sorties())->where('article_id', $a->id));
        $this->assertCount(2, $etats->ajustements());
        $final = collect($etats->final())->firstWhere('article_id', $a->id);
        $this->assertSame(7, $final['quantite']);

        $messages = Valorisation::messagesLacunes($etats->lacunes([['article_id' => $a->id, 'article' => 'Agrafes']]));
        $this->assertStringContainsString('Ajustements d’inventaire présentés à part', implode(' ', $messages));
    }

    public function test_ancien_ajustement_sans_sens_toujours_ignore(): void
    {
        $a = $this->article('Agrafes', 10, 100);
        \Illuminate\Support\Facades\DB::table('mouvement_stocks')->insert(['article_id' => $a->id, 'type' => 'AJUSTEMENT', 'quantite' => 99,
            'date_mouvement' => now()->toDateString(), 'created_at' => now(), 'updated_at' => now()]);
        $etats = new EtatsStock(now()->subDay()->toDateString(), now()->toDateString());
        $this->assertSame(10, collect($etats->quantite())->firstWhere('article_id', $a->id)['stock_fin']);
        $this->assertSame(10, $this->registre($a));
    }
}
