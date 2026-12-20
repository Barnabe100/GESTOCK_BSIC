<?php

namespace Tests\Feature\Sauvegardes;

use App\Models\HistoriqueSauvegarde;
use App\Models\RestaurationDemande;
use App\Models\Sauvegarde;
use App\Models\SauvegardeParametres;
use App\Models\SauvegardePolitique;
use App\Models\User;
use App\Sauvegardes\CleSauvegarde;
use App\Sauvegardes\MoteurBase;
use App\Sauvegardes\PlanificationSauvegardes;
use App\Sauvegardes\RestaurationBase;
use App\Sauvegardes\RetentionSauvegardes;
use App\Sauvegardes\SauvegardeException;
use App\Sauvegardes\StockageSauvegardes;
use Database\Seeders\RolesAndPermissionsSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Tests\Support\EnvironnementSauvegarde;
use Tests\TestCase;

/**
 * Module de sauvegarde : règles des services sans export réel
 * (rétention, planification, stockage, clé, garde-fous de restauration).
 */
class ServicesSauvegardeTest extends TestCase
{
    use EnvironnementSauvegarde;
    use RefreshDatabase;

    private User $exploitant;

    private User $approbateur;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed(RolesAndPermissionsSeeder::class);
        $this->exploitant = User::factory()->create();
        $this->exploitant->assignRole('ExploitantSauvegarde');
        $this->approbateur = User::factory()->create();
        $this->approbateur->assignRole('ApprobateurRestauration');
        $this->preparerSauvegarde(false);
    }

    /** Sauvegarde fictive au catalogue, avec ses fichiers (contenu sans importance ici). */
    private function fictive(string $terminee, array $attr = []): Sauvegarde
    {
        $s = Sauvegarde::create(array_merge([
            'type' => Sauvegarde::AUTOMATIQUE, 'statut' => Sauvegarde::VERIFIEE, 'taille' => 10,
            'demarree_le' => $terminee, 'terminee_le' => $terminee,
        ], $attr));
        $stockage = new StockageSauvegardes();
        file_put_contents($stockage->cheminArchive($s->ulid), 'x');
        file_put_contents($stockage->cheminManifeste($s->ulid), '{}');

        return $s;
    }

    private function politique(array $attr = []): SauvegardePolitique
    {
        return SauvegardePolitique::create(array_merge([
            'nom' => 'Quotidienne', 'active' => true, 'frequence' => SauvegardePolitique::QUOTIDIENNE, 'heure' => '02:30',
            'conserver_quotidiennes' => 3, 'conserver_hebdomadaires' => 0, 'conserver_mensuelles' => 0,
        ], $attr));
    }

    /* ----------------------------- Rétention ---------------------------- */

    public function test_retention_par_politique_garde_les_plus_recentes_et_simule_par_defaut(): void
    {
        SauvegardeParametres::courants()->forceFill(['minimum_verifiees' => 1])->save();
        $p = $this->politique();
        $liste = collect(range(1, 6))->map(fn ($i) => $this->fictive(now()->subDays($i)->toDateTimeString(), ['politique_id' => $p->id]));

        $candidats = collect(app(RetentionSauvegardes::class)->purger(false))->map(fn ($c) => $c['sauvegarde']->id)->sort()->values()->all();

        $this->assertSame($liste->slice(3)->pluck('id')->sort()->values()->all(), $candidats);
        $this->assertSame(6, Sauvegarde::where('statut', Sauvegarde::VERIFIEE)->count(), 'Simulation : rien n’est supprimé.');
        $this->assertSame([], HistoriqueSauvegarde::pluck('action')->all());
    }

    public function test_purge_appliquee_supprime_les_fichiers_et_trace(): void
    {
        SauvegardeParametres::courants()->forceFill(['minimum_verifiees' => 1])->save();
        $p = $this->politique(['conserver_quotidiennes' => 1]);
        $recente = $this->fictive(now()->subDay()->toDateTimeString(), ['politique_id' => $p->id]);
        $ancienne = $this->fictive(now()->subDays(2)->toDateTimeString(), ['politique_id' => $p->id]);

        $supprimes = app(RetentionSauvegardes::class)->purger(true, $this->exploitant);

        $this->assertCount(1, $supprimes);
        $this->assertSame(Sauvegarde::SUPPRIMEE, $ancienne->fresh()->statut);
        $this->assertFileDoesNotExist((new StockageSauvegardes())->cheminArchive($ancienne->ulid));
        $this->assertFileExists((new StockageSauvegardes())->cheminArchive($recente->ulid));
        $this->assertSame(['purge'], HistoriqueSauvegarde::pluck('action')->all());
    }

    public function test_retention_respecte_protection_minimum_et_usage(): void
    {
        SauvegardeParametres::courants()->forceFill(['minimum_verifiees' => 3])->save();
        $p = $this->politique(['conserver_quotidiennes' => 1]);
        $this->fictive(now()->subDay()->toDateTimeString(), ['politique_id' => $p->id]);
        $protegee = $this->fictive(now()->subDays(5)->toDateTimeString(), ['politique_id' => $p->id, 'protegee' => true, 'protection_motif' => 'Clôture annuelle']);
        $enUsage = $this->fictive(now()->subDays(4)->toDateTimeString(), ['politique_id' => $p->id]);
        RestaurationDemande::create(['sauvegarde_id' => $enUsage->id, 'base_cible' => 'gestok_restauration_x', 'motif' => 'm',
            'statut' => RestaurationDemande::EN_ATTENTE, 'demandeur_id' => $this->exploitant->id]);
        $a = $this->fictive(now()->subDays(3)->toDateTimeString(), ['politique_id' => $p->id]);
        $b = $this->fictive(now()->subDays(2)->toDateTimeString(), ['politique_id' => $p->id]);

        $ids = collect(app(RetentionSauvegardes::class)->candidats())->map(fn ($c) => $c['sauvegarde']->id)->all();

        // 5 exploitables, minimum 3 : deux candidats au plus, jamais la protégée ni celle en usage.
        $this->assertSame([$a->id, $b->id], $ids);
        $this->assertNotContains($protegee->id, $ids);
        $this->assertNotContains($enUsage->id, $ids);

        SauvegardeParametres::courants()->forceFill(['minimum_verifiees' => 4])->save();
        $this->assertSame([$a->id], collect(app(RetentionSauvegardes::class)->candidats())->map(fn ($c) => $c['sauvegarde']->id)->all());
    }

    public function test_retention_hebdomadaire_et_mensuelle_et_duree_maximale(): void
    {
        SauvegardeParametres::courants()->forceFill(['minimum_verifiees' => 1])->save();
        Carbon::setTestNow('2026-12-20 12:00:00');
        $p = $this->politique(['conserver_quotidiennes' => 2, 'conserver_hebdomadaires' => 2, 'conserver_mensuelles' => 2, 'duree_max_jours' => 60]);
        $dates = ['2026-12-19', '2026-12-18', '2026-12-17', '2026-12-10', '2026-12-03', '2026-11-20', '2026-10-15', '2026-09-01'];
        $s = collect($dates)->mapWithKeys(fn ($d) => [$d => $this->fictive($d.' 02:30:00', ['politique_id' => $p->id])]);

        $ids = collect(app(RetentionSauvegardes::class)->candidats())->map(fn ($c) => $c['sauvegarde']->id)->sort()->values()->all();

        // Conservées : 19 et 18 (jours), 19 et 10 (semaines), 19 et 20/11 (mois) ; 15/10 dépasse aussi 60 jours.
        $attendus = collect(['2026-12-17', '2026-12-03', '2026-10-15', '2026-09-01'])->map(fn ($d) => $s[$d]->id)->sort()->values()->all();
        $this->assertSame($attendus, $ids);
        Carbon::setTestNow();
    }

    public function test_manuelles_au_dela_de_la_duree_de_conservation(): void
    {
        SauvegardeParametres::courants()->forceFill(['minimum_verifiees' => 1, 'conservation_manuelles_jours' => 30])->save();
        $recente = $this->fictive(now()->subDays(10)->toDateTimeString(), ['type' => Sauvegarde::MANUELLE]);
        $vieille = $this->fictive(now()->subDays(40)->toDateTimeString(), ['type' => Sauvegarde::MANUELLE]);

        $ids = collect(app(RetentionSauvegardes::class)->candidats())->map(fn ($c) => $c['sauvegarde']->id)->all();

        $this->assertSame([$vieille->id], $ids);
        $this->assertNotContains($recente->id, $ids);
    }

    public function test_suppression_manuelle_motivee_et_protegee(): void
    {
        SauvegardeParametres::courants()->forceFill(['minimum_verifiees' => 1])->save();
        $s = $this->fictive(now()->subDay()->toDateTimeString());
        $this->fictive(now()->toDateTimeString());
        $retention = app(RetentionSauvegardes::class);

        $retention->proteger($s, true, 'Avant migration', $this->exploitant);
        try {
            $retention->supprimer($s->fresh(), 'Nettoyage', $this->exploitant);
            $this->fail('Une sauvegarde protégée ne se supprime pas.');
        } catch (SauvegardeException) {
        }
        try {
            $retention->supprimer($s->fresh(), '  ', $this->exploitant);
            $this->fail('Motif obligatoire.');
        } catch (SauvegardeException) {
        }
        $retention->proteger($s->fresh(), false, 'Migration terminée', $this->exploitant);
        $retention->supprimer($s->fresh(), 'Nettoyage', $this->exploitant);

        $this->assertSame(Sauvegarde::SUPPRIMEE, $s->fresh()->statut);
        $this->assertSame('Nettoyage', $s->fresh()->suppression_motif);
        $this->assertSame(['protection', 'deprotection', 'suppression'], HistoriqueSauvegarde::orderBy('id')->pluck('action')->all());

        // La dernière exploitable ne peut pas partir (minimum 1).
        $this->expectException(SauvegardeException::class);
        $retention->supprimer(Sauvegarde::where('statut', Sauvegarde::VERIFIEE)->sole(), 'Nettoyage', $this->exploitant);
    }

    /* --------------------------- Planification -------------------------- */

    public function test_prochaines_echeances(): void
    {
        $apres = Carbon::parse('2026-12-20 10:00:00', config('app.timezone')); // dimanche
        $q = new SauvegardePolitique(['nom' => 'q', 'frequence' => SauvegardePolitique::QUOTIDIENNE, 'heure' => '02:30']);
        $h = new SauvegardePolitique(['nom' => 'h', 'frequence' => SauvegardePolitique::HEBDOMADAIRE, 'jours' => [3, 5], 'heure' => '22:00']);
        $m = new SauvegardePolitique(['nom' => 'm', 'frequence' => SauvegardePolitique::MENSUELLE, 'jour_du_mois' => 1, 'heure' => '01:00']);
        $tard = new SauvegardePolitique(['nom' => 't', 'frequence' => SauvegardePolitique::QUOTIDIENNE, 'heure' => '23:00']);

        $this->assertSame('2026-12-21 02:30', PlanificationSauvegardes::prochaine($q, $apres)->format('Y-m-d H:i'));
        $this->assertSame('2026-12-23 22:00', PlanificationSauvegardes::prochaine($h, $apres)->format('Y-m-d H:i'));
        $this->assertSame('2027-01-01 01:00', PlanificationSauvegardes::prochaine($m, $apres)->format('Y-m-d H:i'));
        $this->assertSame('2026-12-20 23:00', PlanificationSauvegardes::prochaine($tard, $apres)->format('Y-m-d H:i'));
    }

    public function test_regles_de_saisie_des_politiques(): void
    {
        $v = validator(['nom' => 'H', 'frequence' => 'hebdomadaire', 'heure' => '25:00', 'conserver_quotidiennes' => 1,
            'conserver_hebdomadaires' => 1, 'conserver_mensuelles' => 1], PlanificationSauvegardes::regles(), PlanificationSauvegardes::MESSAGES);

        $this->assertTrue($v->fails());
        $this->assertArrayHasKey('jours', $v->errors()->toArray());
        $this->assertArrayHasKey('heure', $v->errors()->toArray());
    }

    /* ------------------------------ Stockage ---------------------------- */

    public function test_stockage_refuse_les_emplacements_dangereux(): void
    {
        $refuses = [
            'non configuré' => null,
            'relatif' => 'sauvegardes',
            'racine' => '/',
            'inexistant' => sys_get_temp_dir().'/gestok-absent-'.bin2hex(random_bytes(4)),
            'application' => base_path('storage'),
            'public' => public_path(),
        ];
        $permissif = dirname($this->dossierSauvegarde).'/permissif';
        mkdir($permissif, 0755);
        chmod($permissif, 0755);
        $refuses['permissions'] = $permissif;
        $depot = dirname($this->dossierSauvegarde).'/depot';
        mkdir($depot.'/.git', 0700, true);
        mkdir($depot.'/sous', 0700);
        $refuses['dépôt Git'] = $depot.'/sous';

        foreach ($refuses as $cas => $chemin) {
            try {
                StockageSauvegardes::valider($chemin);
                $this->fail("Emplacement accepté à tort : {$cas}");
            } catch (SauvegardeException $e) {
                $this->assertNotSame('', $e->getMessage());
            }
        }
        $this->assertSame($this->dossierSauvegarde, StockageSauvegardes::valider($this->dossierSauvegarde));
    }

    public function test_espace_insuffisant_refuse(): void
    {
        $p = SauvegardeParametres::courants();
        $espace = (new StockageSauvegardes())->espace();

        $this->expectException(SauvegardeException::class);
        (new StockageSauvegardes())->exigerEspace($espace['libre'], $p);
    }

    /* -------------------------------- Clé ------------------------------- */

    public function test_cle_refusee_si_fichier_lisible_par_d_autres_ou_mal_forme(): void
    {
        chmod($this->fichierCle, 0644);
        try {
            CleSauvegarde::active();
            $this->fail('Clé lisible par tous acceptée.');
        } catch (SauvegardeException) {
        }
        chmod($this->fichierCle, 0600);
        file_put_contents($this->fichierCle, base64_encode(random_bytes(16)));
        try {
            CleSauvegarde::active();
            $this->fail('Clé trop courte acceptée.');
        } catch (SauvegardeException) {
        }
        config(['sauvegardes.cle_fichier' => 'cle-relative']);
        $this->expectException(SauvegardeException::class);
        CleSauvegarde::active();
    }

    public function test_cle_jamais_exposee(): void
    {
        $cle = CleSauvegarde::active();
        $brute = base64_decode(trim((string) file_get_contents($this->fichierCle)), true);

        $this->assertStringNotContainsString(bin2hex($brute), print_r($cle, true));
        $this->assertStringNotContainsString(base64_encode($brute), var_export($cle->__debugInfo(), true));
        $this->expectException(\LogicException::class);
        serialize($cle);
    }

    /* ------------------- Restauration : garde-fous ---------------------- */

    public function test_restauration_jamais_vers_la_base_active(): void
    {
        $s = $this->fictive(now()->toDateTimeString());
        putenv('GESTOK_BASE_ACTIVE=gestok_restauration_production');
        try {
            app(RestaurationBase::class)->demander($s, 'production', 'Essai', false, $this->exploitant);
            $this->fail('Base active acceptée.');
        } catch (SauvegardeException $e) {
            $this->assertStringContainsString('base active', $e->getMessage());
        } finally {
            putenv('GESTOK_BASE_ACTIVE');
        }

        foreach (['Majuscules', 'a-b', 'a;drop', str_repeat('a', 45), ''] as $suffixe) {
            try {
                RestaurationBase::nomBase(RestaurationBase::PREFIXE_RESTAURATION, $suffixe);
                $this->assertSame('majuscules', strtolower($suffixe), "Suffixe accepté à tort : {$suffixe}");
            } catch (SauvegardeException) {
            }
        }
        try {
            RestaurationBase::exigerPasBaseActive(strtoupper((string) config('database.connections.mysql.database')));
            $this->fail('Base active (casse différente) acceptée.');
        } catch (SauvegardeException) {
        }
        $this->expectException(SauvegardeException::class);
        RestaurationBase::exigerPasBaseActive((string) config('database.connections.mysql.database'));
    }

    public function test_circuit_de_demande_et_separation_des_responsabilites(): void
    {
        $s = $this->fictive(now()->toDateTimeString());
        $service = app(RestaurationBase::class);

        try {
            $service->demander($s, 'sans_motif', '   ', false, $this->exploitant);
            $this->fail('Motif obligatoire.');
        } catch (SauvegardeException) {
        }
        $d = $service->demander($s, 'controle', 'Contrôle annuel', false, $this->exploitant);
        try {
            $service->demander($s, 'controle', 'Doublon', false, $this->exploitant);
            $this->fail('Nom de base déjà demandé.');
        } catch (SauvegardeException) {
        }
        try {
            $service->decider($d, true, null, $this->exploitant);
            $this->fail('Le demandeur ne peut pas approuver.');
        } catch (SauvegardeException $e) {
            $this->assertStringContainsString('distincte', $e->getMessage());
        }
        try {
            $service->executerDemande($d->fresh());
            $this->fail('Une demande non approuvée ne s’exécute pas.');
        } catch (SauvegardeException) {
        }
        try {
            $service->decider($d, false, '', $this->approbateur);
            $this->fail('Motif de refus obligatoire.');
        } catch (SauvegardeException) {
        }
        $service->decider($d, false, 'Hors période', $this->approbateur);

        $this->assertSame(RestaurationDemande::REFUSEE, $d->fresh()->statut);
        $this->assertSame(['restauration_demandee', 'restauration_refusee'], HistoriqueSauvegarde::orderBy('id')->pluck('action')->all());
        $this->expectException(SauvegardeException::class);
        $service->executerDemande($d->fresh());
    }

    public function test_sauvegarde_non_verifiee_non_restaurable(): void
    {
        $s = $this->fictive(now()->toDateTimeString(), ['statut' => Sauvegarde::TERMINEE]);

        $this->expectException(SauvegardeException::class);
        app(RestaurationBase::class)->demander($s, 'non_verifiee', 'Essai', false, $this->exploitant);
    }

    public function test_compte_de_restauration_dedie_obligatoire(): void
    {
        config(['sauvegardes.restauration.utilisateur' => null]);
        try {
            MoteurBase::compteRestauration();
            $this->fail('Compte absent accepté.');
        } catch (SauvegardeException) {
        }
        config(['sauvegardes.restauration.utilisateur' => config('database.connections.mysql.username'), 'sauvegardes.restauration.mot_de_passe' => 'x']);
        $this->expectException(SauvegardeException::class);
        MoteurBase::compteRestauration();
    }

    public function test_controle_cible_refuse_une_base_qui_n_est_pas_la_cible(): void
    {
        $this->artisan('gestok:restauration:controle-cible', ['--base' => 'gestok_essai_x'])->assertFailed();
        $this->artisan('gestok:restauration:controle-cible', ['--base' => (string) config('database.connections.mysql.database')])->assertFailed();
    }

    public function test_suppression_d_une_base_d_essai_jamais_sur_le_seul_prefixe(): void
    {
        $s = $this->fictive(now()->toDateTimeString());
        $service = app(RestaurationBase::class);
        $nonCreee = \App\Models\Restauration::create(['type' => \App\Models\Restauration::ESSAI, 'sauvegarde_id' => $s->id,
            'base_cible' => 'gestok_essai_inconnue', 'statut' => \App\Models\Restauration::ECHEC, 'base_creee' => false]);
        $demande = \App\Models\Restauration::create(['type' => \App\Models\Restauration::DEMANDE, 'sauvegarde_id' => $s->id,
            'base_cible' => 'gestok_essai_demande', 'statut' => \App\Models\Restauration::REUSSIE, 'base_creee' => true]);

        $this->assertFalse($service->supprimerBaseEssai($nonCreee));
        $this->assertFalse($service->supprimerBaseEssai($demande));
        $this->assertSame(0, HistoriqueSauvegarde::where('action', 'base_essai_supprimee')->count());
    }

    public function test_operations_interrompues_cloturees_par_le_planificateur(): void
    {
        $stockage = new StockageSauvegardes();
        file_put_contents($stockage->temporaire().'/abandon.gsk', 'chiffré');
        $ancienne = Sauvegarde::create(['type' => Sauvegarde::MANUELLE, 'statut' => Sauvegarde::EN_COURS, 'demarree_le' => now()->subHour()]);
        Sauvegarde::whereKey($ancienne->id)->update(['updated_at' => now()->subHour()]);
        $recente = Sauvegarde::create(['type' => Sauvegarde::MANUELLE, 'statut' => Sauvegarde::EN_COURS, 'demarree_le' => now()]);
        $verifiee = $this->fictive(now()->toDateTimeString());
        $r = \App\Models\Restauration::create(['type' => \App\Models\Restauration::ESSAI, 'sauvegarde_id' => $verifiee->id,
            'base_cible' => 'gestok_essai_interrompu', 'statut' => \App\Models\Restauration::EN_COURS, 'base_creee' => true]);
        \App\Models\Restauration::whereKey($r->id)->update(['updated_at' => now()->subHour()]);

        // Opération réellement en cours (verrou pris) : rien n'est touché.
        $verrou = $stockage->verrouiller();
        $this->artisan('gestok:sauvegarde:planificateur')->assertSuccessful();
        $verrou->liberer();
        $this->assertSame(Sauvegarde::EN_COURS, $ancienne->fresh()->statut);

        $this->artisan('gestok:sauvegarde:planificateur')->assertSuccessful();

        $this->assertSame(Sauvegarde::ECHEC, $ancienne->fresh()->statut);
        $this->assertStringContainsString('interrompue', (string) $ancienne->fresh()->erreur);
        $this->assertSame(Sauvegarde::EN_COURS, $recente->fresh()->statut, 'Délai de garde : une opération récente n’est pas clôturée.');
        $this->assertSame(\App\Models\Restauration::ECHEC, $r->fresh()->statut);
        $this->assertStringContainsString('à examiner', (string) $r->fresh()->erreur);
        $this->assertFileDoesNotExist($stockage->temporaire().'/abandon.gsk');
        $this->assertNull($r->fresh()->base_supprimee_le, 'Aucune base supprimée par la reprise.');
    }

    public function test_filtrage_des_declencheurs_du_flux(): void
    {
        $lignes = [
            'INSERT INTO `t` VALUES (1);',
            'DELIMITER ;;',
            '/*!50003 CREATE*/ /*!50017 DEFINER=`root`@`localhost`*/ /*!50003 TRIGGER mouvements_suppression_interdite BEFORE DELETE ON mouvement_stocks FOR EACH ROW',
            'BEGIN',
            "  SIGNAL SQLSTATE '45000';",
            'END */;;',
            'DELIMITER ;',
            'UNLOCK TABLES;',
        ];
        $dans = false;
        $gardees = [];
        foreach ($lignes as $l) {
            [$garder, $dans] = RestaurationBase::filtrerDeclencheur($l, $dans);
            if ($garder) {
                $gardees[] = $l;
            }
        }

        $this->assertSame(['INSERT INTO `t` VALUES (1);', 'DELIMITER ;;', 'DELIMITER ;', 'UNLOCK TABLES;'], $gardees);
    }
}
