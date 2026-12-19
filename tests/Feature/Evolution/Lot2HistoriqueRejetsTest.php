<?php

namespace Tests\Feature\Evolution;

use App\Demandes\JournalDemandes;
use App\Models\Agence;
use App\Models\Article;
use App\Models\ArticleDemande;
use App\Models\Demande;
use App\Models\HistoriqueDemande;
use App\Models\MouvementStock;
use App\Models\User;
use Database\Seeders\RolesAndPermissionsSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Tests\TestCase;
use Tests\Support\EtatStockHistorique;

/**
 * Évolution du module Demandes, lot 2 (décisions D5 à D10) : motif obligatoire,
 * journal des décisions, motif actif, quantités après rejet final, historique
 * et périmètres de consultation. Parcours complets par requêtes HTTP.
 */
class Lot2HistoriqueRejetsTest extends TestCase
{
    use RefreshDatabase;

    private Agence $agence;

    private User $demandeur;

    private User $superieur;

    private User $gestionnaire;

    private User $validateur;

    private Article $article;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed(RolesAndPermissionsSeeder::class);
        Carbon::setTestNow('2026-11-29 09:00:00');
        $this->agence = Agence::factory()->create();
        $this->demandeur = $this->compte('Demandeur', ['prenom' => 'Awa', 'name' => 'DEMANDEUSE']);
        $this->superieur = $this->compte(['Demandeur', 'Superieur'], ['superieur' => 1, 'prenom' => 'Issa', 'name' => 'CHEF']);
        $this->gestionnaire = $this->compte(['Demandeur', 'Gestionnaire'], ['prenom' => 'Gaston', 'name' => 'STOCK']);
        $this->validateur = $this->compte(['Demandeur', 'ValidateurDemande'], ['prenom' => 'Valérie', 'name' => 'FINALE']);
        $this->article = EtatStockHistorique::fabrique(['stock_disponible' => 100, 'libelle' => 'Ramette']);
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        parent::tearDown();
    }

    private function compte(string|array $roles, array $attr = [], ?Agence $agence = null): User
    {
        $u = User::factory()->create(array_merge(['agence_id' => ($agence ?? $this->agence)->id], $attr));
        $u->assignRole($roles);

        return $u;
    }

    private function avancer(int $minutes = 5): void
    {
        Carbon::setTestNow(Carbon::now()->addMinutes($minutes));
    }

    /** Demande créée et soumise par les vraies routes. */
    private function nouvelleDemande(int $quantite = 10): Demande
    {
        $this->actingAs($this->demandeur)->post(route('demandes.store'), ['objet' => 'Fournitures', 'description' => 'x']);
        $d = Demande::latest('id')->first();
        $this->actingAs($this->demandeur)->from('/x')->post(route('article_demande.store'),
            ['demande_id' => $d->id, 'article_id' => $this->article->id, 'quantite' => $quantite])->assertSessionHas('success');
        $this->soumettre($d);

        return $d->fresh();
    }

    private function soumettre(Demande $d): void
    {
        $this->avancer();
        $this->actingAs($this->demandeur)->put(route('demandes.soumettre', $d))->assertRedirect(route('mes.demandes'));
    }

    private function corriger(Demande $d, int $quantite): void
    {
        $ligne = $d->articles()->first();
        $this->actingAs($this->demandeur)->from('/x')->put(route('article-demandes.update', $ligne),
            ['article_id' => $ligne->article_id, 'quantite' => $quantite])->assertSessionHas('success');
    }

    private function validerSup(Demande $d): void
    {
        $this->avancer();
        $this->actingAs($this->superieur)->from('/x')->put(route('demandes.valider.superieur', $d))->assertSessionHas('success');
    }

    private function saisir(Demande $d, int $q, ?string $motif = null)
    {
        $this->avancer();

        return $this->actingAs($this->gestionnaire)->from('/x')->put(route('demandes.valider', $d),
            array_filter(['quantite_accordee' => [$this->article->id => $q], 'motif_modification' => $motif], fn ($v) => $v !== null));
    }

    private function validerFinale(Demande $d): void
    {
        $this->avancer();
        $this->actingAs($this->validateur)->from('/x')->put(route('demandes.validation.finale', $d))->assertSessionHas('success');
    }

    private function rejeter(string $niveau, Demande $d, ?string $motif)
    {
        $this->avancer();
        [$acteur, $route, $champ] = match ($niveau) {
            'sup' => [$this->superieur, 'demandes.rejeter.superieur', 'commentaire'],
            'gest' => [$this->gestionnaire, 'demandes.rejeter.gestionnaire', 'commentaire'],
            'fin' => [$this->validateur, 'demandes.rejet.finale', 'motif_rejet'],
        };

        return $this->actingAs($acteur)->from('/x')->put(route($route, $d), $motif === null ? [] : [$champ => $motif]);
    }

    /** Texte de l'encadré rouge « Motif du rejet » vu par le demandeur (null si absent). */
    private function encadreActif(Demande $d): ?string
    {
        $html = $this->actingAs($this->demandeur)->get(route('demandes.show', $d))->assertOk()->getContent();
        if (! preg_match('#<div class="alert alert-danger mt-3">(.*?)</div>\s*</div>#s', $html, $m)) {
            return null;
        }

        return trim(preg_replace('/\s+/', ' ', strip_tags($m[1])));
    }

    private function actions(Demande $d): array
    {
        return HistoriqueDemande::where('demande_id', $d->id)->orderBy('id')->pluck('action')->all();
    }

    // ---------------- 13 à 15 : un rejet à chaque niveau, puis correction ----------------

    #[\PHPUnit\Framework\Attributes\DataProvider('niveauxVersLeDemandeur')]
    public function test_13_14_15_rejet_correction_nouvelle_soumission(string $niveau, string $etape, string $libelle): void
    {
        $d = $this->nouvelleDemande();
        if ($niveau !== 'sup') {
            $this->validerSup($d);
        }
        if ($niveau === 'fin') {
            $this->saisir($d, 8)->assertSessionHas('success');
        }

        $this->rejeter($niveau, $d, "Motif {$niveau}")->assertSessionHas('success', 'Demande rejetée.');
        $d->refresh();
        $this->assertSame('En préparation', $d->statut);
        $this->assertSame([0, 0, 0], [(int) $d->validation_superieur, (int) $d->validation_gestionnaire, (int) $d->validation_finale]);

        // Motif actif : visible pendant la correction, avec étape, auteur et date.
        $encadre = $this->encadreActif($d);
        $this->assertStringContainsString("Motif du rejet : ({$libelle})", $encadre);
        $this->assertStringContainsString("Motif {$niveau}", $encadre);
        $this->assertStringContainsString('29-11-2026', $encadre);

        $this->corriger($d, 6);
        $this->soumettre($d);
        $this->assertNull($this->encadreActif($d), 'Après la nouvelle soumission, plus de rejet en cours affiché.');
        $this->assertSame('En attente supérieur', $d->fresh()->statut);

        $rejet = HistoriqueDemande::where('demande_id', $d->id)->where('etape', $etape)->whereIn('action', JournalDemandes::REJETS)->sole();
        $this->assertSame("Motif {$niveau}", $rejet->motif);
        $this->assertSame(JournalDemandes::NOUVELLE_SOUMISSION, last($this->actions($d)));

        // L'ancien motif reste consultable dans l'historique.
        $html = $this->actingAs($this->demandeur)->get(route('demandes.show', $d))->getContent();
        $this->assertStringContainsString('Historique des décisions', $html);
        $this->assertStringContainsString("Motif {$niveau}", $html);

        // Le circuit reprend normalement jusqu'à la livraison.
        $this->validerSup($d);
        $this->saisir($d, 6, $niveau === 'fin' ? 'Quantité corrigée par le demandeur' : null)->assertSessionHas('success');
        $this->validerFinale($d);
        $this->actingAs($this->gestionnaire)->from('/x')->post(route('demandes.livrer', $d))->assertSessionHas('success', 'Demande livrée');
        $this->assertNull($this->encadreActif($d));
    }

    /** Lot D (D2) : seuls les rejets du supérieur et du gestionnaire reviennent au demandeur. */
    public static function niveauxVersLeDemandeur(): array
    {
        return array_slice(self::niveaux(), 0, 2, true);
    }

    /** Lot D (D2, D3, D4) : le rejet final revient au gestionnaire, qui corrige et transmet à nouveau. */
    public function test_15_bis_rejet_final_correction_par_le_gestionnaire(): void
    {
        $d = $this->nouvelleDemande();
        $this->validerSup($d);
        $this->saisir($d, 8)->assertSessionHas('success');

        $this->rejeter('fin', $d, 'Motif fin')->assertSessionHas('success', 'Demande rejetée.');
        $d->refresh();
        $this->assertSame('En attente gestionnaire', $d->statut);
        $this->assertSame([1, 0, 0], [(int) $d->validation_superieur, (int) $d->validation_gestionnaire, (int) $d->validation_finale]);
        $this->assertSame(8, (int) $d->articles()->first()->quantite_accordee, 'D4 : quantités conservées.');

        // Motif actif identifiable (étape, auteur, date), avec la mention du retour au gestionnaire.
        $encadre = $this->encadreActif($d);
        $this->assertStringContainsString('Motif du rejet : (Valideur final)', $encadre);
        $this->assertStringContainsString('Motif fin', $encadre);
        $this->assertStringContainsString('29-11-2026', $encadre);
        $this->assertStringContainsString('revenue au gestionnaire', $encadre);
        // Le demandeur n'a rien à corriger (pas de rejet « à corriger » sur son tableau de bord).
        $this->assertSame([], app(\App\TableauxDeBord\Espaces\Demandeur::class)->donnees($this->demandeur, request())['rejets']);

        // Correction motivée par le gestionnaire puis nouvelle transmission.
        $this->saisir($d, 6)->assertSessionHas('error');
        $this->saisir($d, 6, 'Quantité corrigée')->assertSessionHas('success', 'Demande corrigée et transmise à nouveau au valideur final.');
        $this->assertSame('En attente validation finale', $d->fresh()->statut);
        $this->assertNull($this->encadreActif($d));
        $this->assertSame(
            [JournalDemandes::REJET_FINAL, JournalDemandes::NOUVELLE_SOUMISSION_FINALE],
            array_slice($this->actions($d), -2)
        );

        $this->validerFinale($d);
        $this->actingAs($this->gestionnaire)->from('/x')->post(route('demandes.livrer', $d))->assertSessionHas('success', 'Demande livrée');
        $this->assertSame(1, HistoriqueDemande::where('demande_id', $d->id)->where('action', JournalDemandes::REJET_FINAL)->count());
    }

    public static function niveaux(): array
    {
        return [
            'supérieur' => ['sup', 'superieur', 'Supérieur hiérarchique'],
            'gestionnaire' => ['gest', 'gestionnaire', 'Gestionnaire'],
            'validation finale' => ['fin', 'validation_finale', 'Valideur final'],
        ];
    }

    // ---------------- 16 à 21 et 30 : enchaînements ----------------

    public function test_16_rejet_final_puis_rejet_du_superieur(): void
    {
        $d = $this->nouvelleDemande();
        $this->validerSup($d);
        $this->saisir($d, 8);
        $this->rejeter('fin', $d, 'ANCIEN-FINAL');
        // Lot D (D2, D3) : retour au gestionnaire, qui renvoie au demandeur.
        $this->rejeter('gest', $d, 'ANCIEN-GEST')->assertSessionHas('success');
        $this->soumettre($d);
        $this->rejeter('sup', $d, 'NOUVEAU-SUP')->assertSessionHas('success');

        $encadre = $this->encadreActif($d);
        $this->assertStringContainsString('(Supérieur hiérarchique)', $encadre);
        $this->assertStringContainsString('NOUVEAU-SUP', $encadre);
        $this->assertStringNotContainsString('ANCIEN-FINAL', $encadre);
        $this->assertStringNotContainsString('ANCIEN-GEST', $encadre);
    }

    public function test_17_rejet_gestionnaire_puis_rejet_du_superieur(): void
    {
        $d = $this->nouvelleDemande();
        $this->validerSup($d);
        $this->rejeter('gest', $d, 'ANCIEN-GEST');
        $this->soumettre($d);
        $this->rejeter('sup', $d, 'NOUVEAU-SUP');

        $encadre = $this->encadreActif($d);
        $this->assertStringContainsString('NOUVEAU-SUP', $encadre);
        $this->assertStringNotContainsString('ANCIEN-GEST', $encadre);
    }

    public function test_18_19_21_30_rejets_successifs_motif_actif_et_historique_complet(): void
    {
        $d = $this->nouvelleDemande();
        $attendus = [];
        foreach ([['sup', 'R1-SUP'], ['gest', 'R2-GEST'], ['fin', 'R3-FIN'], ['sup', 'R4-SUP'], ['fin', 'R5-FIN']] as [$niveau, $motif]) {
            if ($niveau !== 'sup') {
                $this->validerSup($d);
            }
            if ($niveau === 'fin') {
                $this->saisir($d, 8, 'ajustement')->assertSessionHas('success');
            }
            $this->rejeter($niveau, $d, $motif)->assertSessionHas('success');
            $attendus[] = $motif;

            // 19 : le motif actif est toujours le DERNIER rejet.
            $encadre = $this->encadreActif($d);
            $this->assertStringContainsString($motif, $encadre);
            foreach (array_diff($attendus, [$motif]) as $ancien) {
                $this->assertStringNotContainsString($ancien, $encadre, "Ancien motif {$ancien} réaffiché comme actif.");
            }
            // Lot D (D2, D3) : après un rejet final, le gestionnaire renvoie au demandeur.
            if ($niveau === 'fin') {
                $this->rejeter('gest', $d, "G-{$motif}")->assertSessionHas('success');
                $attendus[] = "G-{$motif}";
                $this->assertStringContainsString("G-{$motif}", $this->encadreActif($d));
            }
            $this->soumettre($d);
            $this->assertNull($this->encadreActif($d));
            // 30 : la saisie du gestionnaire ne fait réapparaître aucun ancien motif.
            $this->validerSup($d);
            $this->saisir($d, 8, 'ajustement');
            $this->assertNull($this->encadreActif($d));
            $this->actingAs($this->validateur)->from('/x')->put(route('demandes.rejet.finale', $d), ['motif_rejet' => 'TEMP']);
            $attendus[] = 'TEMP';
            // remise dans l'état « En attente supérieur » pour le tour suivant
            // (lot D : le rejet final passe par le gestionnaire).
            $this->rejeter('gest', $d, 'TEMP-G');
            $attendus[] = 'TEMP-G';
            $this->soumettre($d);
        }

        // 21 : tous les motifs sont conservés, dans l'ordre, sans écrasement.
        $motifs = HistoriqueDemande::where('demande_id', $d->id)->whereIn('action', JournalDemandes::REJETS)->orderBy('id')->pluck('motif')->all();
        $this->assertSame($attendus, $motifs);
    }

    public function test_20_motif_inactif_apres_nouvelle_soumission_meme_avec_anciennes_colonnes(): void
    {
        // D10 : une demande portant d'anciennes valeurs commentaire_* (sans journal)
        // n'affiche aucun motif actif ; les valeurs restent consultables.
        $d = Demande::factory()->create(['user_id' => $this->demandeur->id, 'statut' => 'En préparation',
            'commentaire_superieur' => 'ANCIEN MOTIF SANS JOURNAL']);
        ArticleDemande::factory()->create(['demande_id' => $d->id, 'article_id' => $this->article->id, 'quantite' => 2]);

        $this->assertNull($this->encadreActif($d));
        $html = $this->actingAs($this->demandeur)->get(route('demandes.show', $d))->getContent();
        $this->assertStringContainsString('Motifs enregistrés avant la mise en place du journal', $html);
        $this->assertStringContainsString('ANCIEN MOTIF SANS JOURNAL', $html);
        $this->assertSame('ANCIEN MOTIF SANS JOURNAL', $d->fresh()->commentaire_superieur, 'Valeur conservée.');
    }

    // ---------------- 22 : auteur, date, étape de chaque décision ----------------

    public function test_22_auteur_date_etape_et_statuts_de_chaque_decision(): void
    {
        Carbon::setTestNow('2026-11-29 08:00:00');
        $d = $this->nouvelleDemande();
        $this->validerSup($d);
        $this->saisir($d, 7);
        $this->validerFinale($d);
        $this->avancer();
        $this->actingAs($this->gestionnaire)->from('/x')->post(route('demandes.livrer', $d));
        $this->avancer();
        $this->actingAs($this->demandeur)->from('/x')->put(route('demandes.confirmer.reception', $d), ['commentaire' => 'Bien reçu']);

        $journal = HistoriqueDemande::where('demande_id', $d->id)->orderBy('id')->get();
        $this->assertSame(
            [
                ['creation', 'demandeur', null, 'En préparation', $this->demandeur->id, '08:00'],
                ['soumission', 'demandeur', 'En préparation', 'En attente supérieur', $this->demandeur->id, '08:05'],
                ['validation_superieur', 'superieur', 'En attente supérieur', 'En attente gestionnaire', $this->superieur->id, '08:10'],
                ['validation_gestionnaire', 'gestionnaire', 'En attente gestionnaire', 'En attente validation finale', $this->gestionnaire->id, '08:15'],
                ['validation_finale', 'validation_finale', 'En attente validation finale', 'En attente livraison', $this->validateur->id, '08:20'],
                ['livraison', 'livraison', 'En attente livraison', 'En attente réception demandeur', $this->gestionnaire->id, '08:25'],
                ['reception', 'reception', 'En attente réception demandeur', 'Livrée - Demande clôturée', $this->demandeur->id, '08:30'],
            ],
            $journal->map(fn ($e) => [$e->action, $e->etape, $e->statut_avant, $e->statut_apres, (int) $e->effectue_par, $e->created_at->format('H:i')])->all()
        );
        $this->assertSame('Gaston STOCK', $journal[3]->auteur);
        // assertEquals : MySQL 8 réordonne les clés d'une colonne JSON (contenu identique).
        $this->assertEquals([['article_id' => $this->article->id, 'article' => 'Ramette', 'quantite_livree' => 7]], $journal[5]->donnees['lignes']);
        $this->assertSame('Bien reçu', $journal[6]->motif);
    }

    // ---------------- 23 et 24 : motif obligatoire (D5) ----------------

    #[\PHPUnit\Framework\Attributes\DataProvider('niveaux')]
    public function test_23_24_motif_vide_absent_ou_trop_long_refuse(string $niveau, string $etape = '', string $libelle = ''): void
    {
        $d = $this->nouvelleDemande();
        if ($niveau !== 'sup') {
            $this->validerSup($d);
        }
        if ($niveau === 'fin') {
            $this->saisir($d, 8);
        }
        $avant = [$d->fresh()->statut, $this->actions($d)];

        $this->rejeter($niveau, $d, null)->assertSessionHas('error', 'Le motif du rejet est obligatoire.');
        $this->rejeter($niveau, $d, "   \n\t \u{00A0} ")->assertSessionHas('error', 'Le motif du rejet est obligatoire.');
        $this->rejeter($niveau, $d, str_repeat('é', 1001))->assertSessionHas('error', 'Le motif du rejet ne peut pas dépasser 1 000 caractères.');
        $this->assertSame($avant, [$d->fresh()->statut, $this->actions($d)], 'Aucune écriture après un refus.');

        // Exactement 1 000 caractères (espaces de bord retirés) : accepté.
        $this->rejeter($niveau, $d, '  '.str_repeat('é', 1000).'  ')->assertSessionHas('success');
        $this->assertSame(1000, mb_strlen(HistoriqueDemande::where('demande_id', $d->id)->latest('id')->first()->motif));
    }

    // ---------------- 25 : périmètres de consultation (D9) ----------------

    public function test_25_consultation_de_l_historique_selon_les_perimetres(): void
    {
        $d = $this->nouvelleDemande();
        $this->rejeter('sup', $d, 'MOTIF-PERIMETRE');

        $autreAgence = Agence::factory()->create();
        $refuses = [
            'demandeur d’une autre entité' => $this->compte('Demandeur', [], $autreAgence),
            'supérieur d’une autre entité' => $this->compte(['Demandeur', 'Superieur'], ['superieur' => 1], $autreAgence),
            'consultant d’une autre entité' => $this->compte(['Demandeur', 'Consultant'], [], $autreAgence),
        ];
        foreach ($refuses as $cas => $u) {
            $r = $this->actingAs($u)->get(route('demandes.show', $d));
            $this->assertSame(403, $r->status(), $cas);
            $this->assertStringNotContainsString('MOTIF-PERIMETRE', $r->getContent(), $cas);
        }

        $autorises = [
            'demandeur propriétaire' => $this->demandeur,
            'supérieur du circuit' => $this->superieur,
            'gestionnaire' => $this->gestionnaire,
            'valideur final' => $this->validateur,
            'consultant de la même entité' => $this->compte(['Demandeur', 'Consultant']),
            'SuperAdmin' => $this->compte('SuperAdmin', [], $autreAgence),
        ];
        foreach ($autorises as $cas => $u) {
            $html = $this->actingAs($u)->get(route('demandes.show', $d))->assertOk()->getContent();
            $this->assertStringContainsString('MOTIF-PERIMETRE', $html, $cas);
        }
    }

    // ---------------- 26 à 28 : quantités après rejet final (D8) ----------------

    public function test_26_27_28_quantites_conservees_puis_modification_motivee_et_historisee(): void
    {
        $d = $this->nouvelleDemande(10);
        $this->validerSup($d);
        $this->saisir($d, 8);
        $ligne = $d->articles()->first();

        $this->rejeter('fin', $d, 'Revoir');
        $this->assertSame([10, 8], [(int) $ligne->fresh()->quantite, (int) $ligne->fresh()->quantite_accordee], '26-27 : rien n’est réinitialisé.');
        // Lot D (D2) : le rejet final revient directement au gestionnaire.
        $this->assertSame('En attente gestionnaire', $d->fresh()->statut);

        // La valeur conservée reste proposée au gestionnaire, avec le champ du motif.
        $html = $this->actingAs($this->gestionnaire)->get(route('demandes.gestionnaire'))->getContent();
        $this->assertStringContainsString('name="motif_modification"', $html);

        // Modifier sans motif : refusé, rien n'est écrit.
        $this->saisir($d, 5)->assertSessionHas('error', 'Le motif de la modification des quantités accordées est obligatoire.');
        $this->assertSame(8, (int) $ligne->fresh()->quantite_accordee);
        $this->assertSame('En attente gestionnaire', $d->fresh()->statut);

        // Valider sans changer les quantités conservées : aucun motif exigé.
        $d2 = $this->nouvelleDemande(4);
        $this->validerSup($d2);
        $this->saisir($d2, 4);
        $this->rejeter('fin', $d2, 'Revoir');
        $this->saisir($d2, 4)->assertSessionHas('success');

        // Modifier avec motif : accepté et historisé (anciennes et nouvelles valeurs).
        $this->saisir($d, 5, 'Arbitrage budgétaire')->assertSessionHas('success');
        $evt = HistoriqueDemande::where('demande_id', $d->id)->latest('id')->first();
        // Lot D (D3) : transmission après rejet final tracée comme nouvelle soumission au valideur final.
        $this->assertSame([JournalDemandes::NOUVELLE_SOUMISSION_FINALE, 'Arbitrage budgétaire', $this->gestionnaire->id],
            [$evt->action, $evt->motif, (int) $evt->effectue_par]);
        $this->assertEquals([['article_id' => $this->article->id, 'article' => 'Ramette', 'quantite_demandee' => 10, 'avant' => 8, 'apres' => 5]],
            $evt->donnees['lignes']);
        $this->assertTrue($evt->donnees['quantites_modifiees']);

        // Réinitialisation volontaire à zéro, dans le même cycle : motif exigé, historisée.
        $this->saisir($d, 0)->assertSessionHas('error');
        $this->saisir($d, 0, 'Article retiré du besoin')->assertSessionHas('success', 'Quantités accordées modifiées');
        $evt = HistoriqueDemande::where('demande_id', $d->id)->latest('id')->first();
        $this->assertSame([JournalDemandes::MODIFICATION_QUANTITES, 'Article retiré du besoin', 5, 0],
            [$evt->action, $evt->motif, $evt->donnees['lignes'][0]['avant'], $evt->donnees['lignes'][0]['apres']]);
        $this->assertSame(10, (int) $ligne->fresh()->quantite, '27 : quantité demandée jamais modifiée.');

        // Le motif de modification est limité à 1 000 caractères.
        $this->saisir($d, 1, str_repeat('x', 1001))
            ->assertSessionHas('error', 'Le motif de la modification des quantités accordées ne peut pas dépasser 1 000 caractères.');
    }

    // ---------------- 29 : atomicité métier + journal ----------------

    public function test_29_un_echec_du_journal_annule_la_decision(): void
    {
        $d = $this->nouvelleDemande();
        $this->validerSup($d);
        $this->saisir($d, 8);
        $this->validerFinale($d);
        $nbAvant = HistoriqueDemande::count();

        $this->app->bind(JournalDemandes::class, fn () => new class extends JournalDemandes
        {
            public function consigner(Demande $demande, string $action, ?string $statutAvant, ?string $motif = null,
                ?array $donnees = null, ?User $auteur = null): HistoriqueDemande
            {
                throw new \RuntimeException('Panne simulée du journal');
            }
        });

        // Livraison : ni sortie de stock, ni changement de la demande.
        $this->actingAs($this->gestionnaire)->from('/x')->post(route('demandes.livrer', $d))->assertStatus(500);
        $this->assertSame([100, 0], [(int) $this->article->fresh()->stock_disponible, MouvementStock::count()]);
        $this->assertSame(['En attente livraison', 0], [$d->fresh()->statut, (int) $d->fresh()->livraison]);

        // Rejet : la demande reste à son étape.
        $d2 = Demande::factory()->create(['user_id' => $this->demandeur->id, 'superieur_id' => $this->superieur->id, 'statut' => 'En attente supérieur']);
        $this->actingAs($this->superieur)->from('/x')->put(route('demandes.rejeter.superieur', $d2), ['commentaire' => 'x'])->assertStatus(500);
        $this->assertSame(['En attente supérieur', null], [$d2->fresh()->statut, $d2->fresh()->commentaire_superieur]);

        $this->assertSame($nbAvant, HistoriqueDemande::count());
    }

    public function test_le_journal_est_en_ajout_seul(): void
    {
        $d = $this->nouvelleDemande();
        $evt = HistoriqueDemande::where('demande_id', $d->id)->first();

        foreach ([fn () => $evt->update(['motif' => 'falsifié']), fn () => $evt->delete()] as $tentative) {
            try {
                $tentative();
                $this->fail('Le journal aurait dû refuser l’opération.');
            } catch (\LogicException $e) {
                $this->assertStringContainsString('journal des demandes', $e->getMessage());
            }
        }
        $this->assertNull($evt->fresh()->motif);
    }
}
