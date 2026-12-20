<?php

namespace Tests\Feature\Sauvegardes;

use App\Models\HistoriqueSauvegarde;
use App\Models\MouvementStock;
use App\Models\Restauration;
use App\Models\RestaurationDemande;
use App\Models\Sauvegarde;
use App\Models\SauvegardeVerification;
use App\Models\User;
use App\Sauvegardes\ArchiveChiffree;
use App\Sauvegardes\GestionnaireSauvegardes;
use App\Sauvegardes\ManifesteSauvegarde;
use App\Sauvegardes\RestaurationBase;
use App\Sauvegardes\SauvegardeException;
use App\Sauvegardes\StockageSauvegardes;
use App\Sauvegardes\VerificationSauvegarde;
use App\Sauvegardes\VerrouOccupeException;
use Illuminate\Foundation\Testing\DatabaseMigrations;
use Illuminate\Support\Facades\DB;
use Tests\Feature\Inventaire\OutilsInventaire;
use Tests\Support\EnvironnementSauvegarde;
use Tests\TestCase;

/**
 * Module de sauvegarde : chaîne RÉELLE sur la base de test isolée
 * (export par l'outil du moteur, chiffrement, vérifications, restauration
 * dans une base neuve, contrôles dans un processus séparé).
 *
 * DatabaseMigrations : les données sont VALIDÉES (l'outil d'export, processus
 * séparé, ne voit que les données validées), puis la base de test est
 * réinitialisée. Les bases cibles créées sont supprimées après chaque test.
 */
class MoteurSauvegardeTest extends TestCase
{
    use DatabaseMigrations;
    use EnvironnementSauvegarde;
    use OutilsInventaire;

    private User $exploitant;

    private User $approbateur;

    protected function setUp(): void
    {
        parent::setUp();
        $this->preparerInventaire();
        $this->exploitant = $this->compte(['ExploitantSauvegarde']);
        $this->approbateur = $this->compte(['ApprobateurRestauration']);
        $a = $this->article('Ramette A4', 20, 2500);
        $this->entree($a, 10, 2600);
        $this->sortie($a, 4);
        $this->preparerSauvegarde();
        $this->droitProprietaire(true);
    }

    private function sauvegarde(): Sauvegarde
    {
        return app(GestionnaireSauvegardes::class)->creer(Sauvegarde::MANUELLE, null, 'Essai de la chaîne', false, $this->exploitant);
    }

    private function actions(): array
    {
        return HistoriqueSauvegarde::orderBy('id')->pluck('action')->all();
    }

    private function baseExiste(string $base): bool
    {
        return (int) $this->admin()->selectOne('SELECT COUNT(*) AS n FROM information_schema.SCHEMATA WHERE SCHEMA_NAME = ?', [$base])->n > 0;
    }

    private function demandeApprouvee(Sauvegarde $s, string $suffixe, bool $reconstituer = false): RestaurationDemande
    {
        $service = app(RestaurationBase::class);
        $d = $service->demander($s, $suffixe, 'Contrôle de la restauration', $reconstituer, $this->exploitant);
        $service->decider($d, true, null, $this->approbateur);

        return $d->fresh();
    }

    private function assertDeclencheursOperants(Restauration $r): void
    {
        foreach (['Modification d’un mouvement refusée', 'Suppression d’un mouvement refusée'] as $controle) {
            $c = collect($r->rapport['controles'])->firstWhere('controle', $controle);
            $this->assertNotNull($c, $controle);
            $this->assertTrue($c['conforme'], $controle.' : '.$c['detail']);
            $this->assertSame('refusée par le déclencheur', $c['detail']);
        }
    }

    /* ---------------------------- Sauvegarde ---------------------------- */

    public function test_sauvegarde_manuelle_chiffree_verifiee_et_tracee(): void
    {
        $s = $this->sauvegarde();

        $this->assertSame(Sauvegarde::VERIFIEE, $s->statut, (string) $s->erreur);
        $this->assertNotNull($s->verifiee_standard_le);
        $this->assertNotNull($s->verifiee_complete_le);
        $stockage = new StockageSauvegardes();
        $archive = $stockage->cheminArchive($s->ulid);
        $this->assertFileExists($archive);
        $this->assertSame(0600, fileperms($archive) & 0777);
        $this->assertSame(0600, fileperms($stockage->cheminManifeste($s->ulid)) & 0777);
        $this->assertSame(hash_file('sha256', $archive), $s->sha256);
        $this->assertSame(filesize($archive), (int) $s->taille);
        $this->assertSame([], glob($stockage->temporaire().'/*'), 'Aucun fichier temporaire ne subsiste.');
        $this->assertAucunSqlEnClair();
        $this->assertSame('GESTOKSV', substr((string) file_get_contents($archive), 0, 8));

        $manifeste = ManifesteSauvegarde::lire($stockage->cheminManifeste($s->ulid));
        $this->assertTrue(ManifesteSauvegarde::authentique($manifeste));
        $this->assertSame(MouvementStock::count(), $manifeste['inventaire']['tables']['mouvement_stocks']);
        $this->assertSame(User::count(), $manifeste['inventaire']['tables']['users']);
        $this->assertCount(4, $manifeste['inventaire']['declencheurs']);
        $this->assertSame('Essai de la chaîne', $manifeste['motif']);

        $this->assertSame(2, SauvegardeVerification::where('sauvegarde_id', $s->id)->where('statut', SauvegardeVerification::REUSSIE)->count());
        $this->assertSame(['sauvegarde_creee', 'verification_reussie', 'verification_reussie'], $this->actions());
        $this->assertSame($this->exploitant->id, HistoriqueSauvegarde::first()->effectue_par);
    }

    public function test_le_dump_dechiffre_contient_les_donnees_et_les_declencheurs(): void
    {
        $s = $this->sauvegarde();
        $sql = implode('', iterator_to_array(ArchiveChiffree::lire((new StockageSauvegardes())->cheminArchive($s->ulid)), false));

        $this->assertStringContainsString('CREATE TABLE `mouvement_stocks`', $sql);
        $this->assertStringContainsString('Ramette A4', $sql);
        $this->assertStringContainsString('mouvements_suppression_interdite', $sql);
        $this->assertStringContainsString('-- Dump completed', $sql);
    }

    public function test_echec_de_configuration_enregistre_et_alerte(): void
    {
        config(['sauvegardes.cle_fichier' => null]);

        $s = $this->sauvegarde();

        $this->assertSame(Sauvegarde::ECHEC, $s->statut);
        $this->assertStringContainsString('clé', mb_strtolower((string) $s->erreur));
        $this->assertContains('sauvegarde_echec', $this->actions());
        $this->assertContains('alerte', $this->actions());
        $this->assertSame([], glob((new StockageSauvegardes())->archives().'/*'));
    }

    public function test_une_seule_operation_a_la_fois(): void
    {
        $verrou = (new StockageSauvegardes())->verrouiller();
        try {
            $this->expectException(VerrouOccupeException::class);
            $this->sauvegarde();
        } finally {
            $verrou->liberer();
        }
    }

    /* ----------------------------- Intégrité ---------------------------- */

    public function test_archive_alteree_detectee_corrompue_et_non_restaurable(): void
    {
        $s = $this->sauvegarde();
        $archive = (new StockageSauvegardes())->cheminArchive($s->ulid);
        $contenu = file_get_contents($archive);
        $contenu[200] = chr(ord($contenu[200]) ^ 1);
        file_put_contents($archive, $contenu);

        $v = app(VerificationSauvegarde::class)->verifier($s->fresh(), SauvegardeVerification::STANDARD);

        $this->assertSame(SauvegardeVerification::ECHEC, $v->statut);
        $this->assertSame(Sauvegarde::CORROMPUE, $s->fresh()->statut);
        $this->expectException(SauvegardeException::class);
        app(RestaurationBase::class)->demander($s->fresh(), 'alteree', 'Essai', false, $this->exploitant);
    }

    public function test_archive_alteree_avec_empreinte_recalculee_detectee_par_la_verification_complete(): void
    {
        $s = $this->sauvegarde();
        $archive = (new StockageSauvegardes())->cheminArchive($s->ulid);
        $contenu = file_get_contents($archive);
        $contenu[strlen($contenu) - 30] = chr(ord($contenu[strlen($contenu) - 30]) ^ 1);
        file_put_contents($archive, $contenu);
        // Un attaquant sans la clé met le catalogue à jour : le manifeste signé le trahit.
        $s->forceFill(['sha256' => hash('sha256', $contenu)])->save();

        $v = app(VerificationSauvegarde::class)->verifier($s->fresh(), SauvegardeVerification::COMPLETE);

        $this->assertSame(SauvegardeVerification::ECHEC, $v->statut);
        $this->assertSame(Sauvegarde::CORROMPUE, $s->fresh()->statut);
    }

    public function test_manifeste_modifie_detecte(): void
    {
        $s = $this->sauvegarde();
        $chemin = (new StockageSauvegardes())->cheminManifeste($s->ulid);
        $m = json_decode(file_get_contents($chemin), true);
        $m['motif'] = 'Motif falsifié';
        file_put_contents($chemin, json_encode($m));

        $v = app(VerificationSauvegarde::class)->verifier($s->fresh(), SauvegardeVerification::STANDARD);

        $this->assertSame(SauvegardeVerification::ECHEC, $v->statut);
        $this->assertSame(Sauvegarde::CORROMPUE, $s->fresh()->statut);
    }

    public function test_archive_tronquee_detectee(): void
    {
        $s = $this->sauvegarde();
        $archive = (new StockageSauvegardes())->cheminArchive($s->ulid);
        $contenu = file_get_contents($archive);
        file_put_contents($archive, substr($contenu, 0, strlen($contenu) - 100));

        $v = app(VerificationSauvegarde::class)->verifier($s->fresh(), SauvegardeVerification::STANDARD);

        $this->assertSame(SauvegardeVerification::ECHEC, $v->statut);
        $this->assertSame(Sauvegarde::CORROMPUE, $s->fresh()->statut);
    }

    public function test_cle_differente_ne_dechiffre_pas_et_ne_corrompt_pas_le_catalogue(): void
    {
        $s = $this->sauvegarde();
        file_put_contents($this->fichierCle, \App\Sauvegardes\CleSauvegarde::generer());

        $v = app(VerificationSauvegarde::class)->verifier($s->fresh(), SauvegardeVerification::COMPLETE);

        $this->assertSame(SauvegardeVerification::ECHEC, $v->statut);
        $this->assertStringContainsString('lé', (string) json_encode($v->details, JSON_UNESCAPED_UNICODE));
        $this->assertSame(Sauvegarde::VERIFIEE, $s->fresh()->statut, 'Une clé absente n’est pas une corruption.');
    }

    /* --------------------------- Restauration --------------------------- */

    public function test_essai_de_restauration_complet_puis_base_supprimee(): void
    {
        $s = $this->sauvegarde();

        $r = app(RestaurationBase::class)->essai($s, false, false, $this->exploitant);

        $this->assertSame(Restauration::REUSSIE, $r->statut, $r->erreur.' '.json_encode($r->rapport['anomalies'] ?? [], JSON_UNESCAPED_UNICODE));
        $this->assertSame(Restauration::ESSAI, $r->type);
        $this->assertStringStartsWith(RestaurationBase::PREFIXE_ESSAI, $r->base_cible);
        $this->assertTrue($r->base_creee);
        $this->assertNotNull($r->base_supprimee_le);
        $this->assertFalse($this->baseExiste($r->base_cible));
        $this->assertDeclencheursOperants($r);
        $this->assertContains('base_essai_supprimee', $this->actions());
        // La continuité décrit la source (fidèlement restaurée) : observation, pas anomalie.
        $this->assertSame([], $r->rapport['anomalies']);
        $this->assertNotEmpty(array_filter($r->rapport['observations'], fn ($o) => str_contains($o, 'gestok:continuite')));
        $this->assertSame([], glob((new StockageSauvegardes())->temporaire().'/*'));
    }

    public function test_essai_conserve_garde_la_base(): void
    {
        $r = app(RestaurationBase::class)->essai($this->sauvegarde(), true);

        $this->assertSame(Restauration::REUSSIE, $r->statut, (string) $r->erreur);
        $this->assertTrue($this->baseExiste($r->base_cible));
        $this->assertNull($r->base_supprimee_le);
        $this->assertFalse(app(RestaurationBase::class)->supprimerBaseEssai($r), 'Une base conservée n’est jamais supprimée.');
        $this->assertTrue($this->baseExiste($r->base_cible));
    }

    public function test_restauration_approuvee_dans_une_base_neuve_sans_toucher_la_base_active(): void
    {
        $s = $this->sauvegarde();
        $avant = ['mouvements' => MouvementStock::count(), 'users' => User::count(), 'base' => DB::connection()->getDatabaseName()];
        $d = $this->demandeApprouvee($s, 'controle_dec');

        $r = app(RestaurationBase::class)->executerDemande($d, false, $this->exploitant);

        $this->assertSame(Restauration::REUSSIE, $r->statut, $r->erreur.' '.json_encode($r->rapport['anomalies'] ?? [], JSON_UNESCAPED_UNICODE));
        $this->assertSame('gestok_restauration_controle_dec', $r->base_cible);
        $this->assertSame(RestaurationDemande::TERMINEE, $d->fresh()->statut);
        $this->assertTrue($this->baseExiste('gestok_restauration_controle_dec'));
        $this->assertSame($avant['mouvements'], (int) $this->admin()->selectOne('SELECT COUNT(*) AS n FROM gestok_restauration_controle_dec.mouvement_stocks')->n);
        $this->assertSame(4, (int) $this->admin()->selectOne("SELECT COUNT(*) AS n FROM information_schema.TRIGGERS WHERE TRIGGER_SCHEMA = 'gestok_restauration_controle_dec'")->n);
        $this->assertSame($avant, ['mouvements' => MouvementStock::count(), 'users' => User::count(), 'base' => DB::connection()->getDatabaseName()]);
        $this->assertNull($r->base_supprimee_le, 'Une restauration demandée est conservée.');
        foreach (['restauration_demandee', 'restauration_approuvee', 'restauration_demarree', 'restauration_terminee'] as $action) {
            $this->assertContains($action, $this->actions());
        }

        // Rejouer la même demande est refusé.
        $this->expectException(SauvegardeException::class);
        app(RestaurationBase::class)->executerDemande($d->fresh());
    }

    public function test_base_cible_existante_jamais_ecrasee(): void
    {
        $s = $this->sauvegarde();
        $d = $this->demandeApprouvee($s, 'deja_la');
        $this->admin()->unprepared('CREATE DATABASE gestok_restauration_deja_la');
        $this->admin()->unprepared('CREATE TABLE gestok_restauration_deja_la.temoin (id INT)');

        $r = app(RestaurationBase::class)->executerDemande($d);

        $this->assertSame(Restauration::ECHEC, $r->statut);
        $this->assertStringContainsString('existe déjà', (string) $r->erreur);
        $this->assertFalse($r->base_creee);
        $this->assertSame(1, (int) $this->admin()->selectOne("SELECT COUNT(*) AS n FROM information_schema.TABLES WHERE TABLE_SCHEMA = 'gestok_restauration_deja_la'")->n);
    }

    public function test_sans_droit_sur_le_proprietaire_refus_par_defaut(): void
    {
        $s = $this->sauvegarde();
        $this->droitProprietaire(false);
        $d = $this->demandeApprouvee($s, 'sans_droit');

        $r = app(RestaurationBase::class)->executerDemande($d);

        $this->assertSame(Restauration::ECHEC, $r->statut);
        $this->assertStringContainsString('--reconstituer-declencheurs', (string) $r->erreur);
        $this->assertFalse($r->base_creee);
        $this->assertFalse($this->baseExiste('gestok_restauration_sans_droit'));
        $this->assertSame(RestaurationDemande::ECHEC, $d->fresh()->statut);
    }

    public function test_proprietaire_inexistant_refus_par_defaut_puis_reconstitution_explicite_tracee(): void
    {
        // Déclencheurs de la base source rattachés à un compte absent du serveur cible.
        $a = $this->admin();
        $base = DB::connection()->getDatabaseName();
        $a->unprepared("CREATE USER IF NOT EXISTS 'gestok_definer_tmp'@'localhost'");
        foreach (array_keys(\App\Support\ProtectionsBase::DEFINITIONS) as $nom) {
            $creation = (array) $a->selectOne("SHOW CREATE TRIGGER `{$base}`.`{$nom}`");
            $sql = preg_replace('/DEFINER=`[^`]+`@`[^`]+`/', 'DEFINER=`gestok_definer_tmp`@`localhost`', $creation['SQL Original Statement']);
            $a->unprepared("DROP TRIGGER `{$base}`.`{$nom}`");
            $a->unprepared('USE `'.$base.'`');
            $a->unprepared($sql);
        }
        $s = $this->sauvegarde();
        $a->unprepared("DROP USER 'gestok_definer_tmp'@'localhost'");
        $this->droitProprietaire(false);

        $refus = app(RestaurationBase::class)->essai($s->fresh());
        $this->assertSame(Restauration::ECHEC, $refus->statut);
        $this->assertStringContainsString('n’existe pas', (string) $refus->erreur);
        $this->assertFalse($refus->base_creee);

        $d = $this->demandeApprouvee($s->fresh(), 'reconstitution', true);
        $r = app(RestaurationBase::class)->executerDemande($d, true, $this->exploitant);

        $this->assertSame(Restauration::REUSSIE, $r->statut, $r->erreur.' '.json_encode($r->rapport['anomalies'] ?? [], JSON_UNESCAPED_UNICODE));
        $this->assertTrue($r->reconstitution_declencheurs);
        $proprietaires = collect($a->select("SELECT DEFINER AS p FROM information_schema.TRIGGERS WHERE TRIGGER_SCHEMA = 'gestok_restauration_reconstitution'"))->pluck('p')->unique()->values()->all();
        $this->assertCount(1, $proprietaires);
        $this->assertStringStartsWith(self::COMPTE_RESTAURATION.'@', $proprietaires[0]);
        $trace = HistoriqueSauvegarde::where('action', 'declencheurs_reconstitues')->sole();
        $this->assertSame(['gestok_definer_tmp@localhost'], $trace->details['proprietaires_origine']);
        $this->assertDeclencheursOperants($r);
    }

    public function test_sauvegarde_sans_declencheurs_obligatoires_restauration_en_echec_sans_modification(): void
    {
        // Source dépourvue des déclencheurs obligatoires (base de test, rétablis en fin de test).
        foreach (array_keys(\App\Support\ProtectionsBase::DEFINITIONS) as $nom) {
            DB::unprepared("DROP TRIGGER IF EXISTS `{$nom}`");
        }
        try {
            $s = $this->sauvegarde();
            $this->assertSame(Sauvegarde::VERIFIEE, $s->statut, (string) $s->erreur);
            $source = (array) DB::table('mouvement_stocks')->orderBy('id')->first();

            $r = app(RestaurationBase::class)->essai($s, true, false, $this->exploitant);

            $this->assertSame(Restauration::ECHEC, $r->statut, 'Jamais « réussie » ni « réussie avec anomalies ».');
            $this->assertStringContainsString('Base restaurée non conforme', (string) $r->erreur);
            $this->assertNotEmpty($r->rapport['critiques']);
            foreach (['Modification d’un mouvement refusée', 'Suppression d’un mouvement refusée'] as $controle) {
                $c = collect($r->rapport['controles'])->firstWhere('controle', $controle);
                $this->assertFalse($c['conforme'], $controle);
                $this->assertStringContainsString('déclencheur inopérant', $c['detail']);
            }
            $this->assertContains('restauration_echec', $this->actions());

            // Aucune modification : sondes annulées dans la base restaurée, base active intacte.
            $restaure = (array) $this->admin()->table($r->base_cible.'.mouvement_stocks')->orderBy('id')->first();
            $this->assertEquals($source, $restaure);
            $this->assertSame(MouvementStock::count(), (int) $this->admin()->table($r->base_cible.'.mouvement_stocks')->count());
            $this->assertEquals($source, (array) DB::table('mouvement_stocks')->orderBy('id')->first());
        } finally {
            \App\Support\ProtectionsBase::installerDeclencheursObligatoires();
        }
    }

    public function test_aucun_mouvement_fonctionnement_non_verifiable_jamais_conforme(): void
    {
        // Base de test : la suppression de mouvements est interdite par les déclencheurs ; on les retire le temps de vider.
        foreach (array_keys(\App\Support\ProtectionsBase::DEFINITIONS) as $nom) {
            DB::unprepared("DROP TRIGGER IF EXISTS `{$nom}`");
        }
        DB::table('mouvement_stocks')->delete();
        \App\Support\ProtectionsBase::installerDeclencheursObligatoires();
        $s = $this->sauvegarde();

        $r = app(RestaurationBase::class)->essai($s);

        $c = collect($r->rapport['controles'])->firstWhere('controle', 'Fonctionnement des déclencheurs de mouvement');
        $this->assertFalse($c['conforme'], '« Non vérifiable » n’est jamais « conforme ».');
        $this->assertStringContainsString('non vérifiable', $c['detail']);
        $this->assertNotEmpty(array_filter($r->rapport['observations'], fn ($o) => str_contains($o, 'non vérifiable')));
        $this->assertSame(Restauration::REUSSIE, $r->statut, (string) $r->erreur.' '.json_encode($r->rapport['anomalies'] ?? [], JSON_UNESCAPED_UNICODE));
    }

    public function test_mysql_proprietaire_systeme_exige_system_user(): void
    {
        if ($this->estMariaDb()) {
            $this->markTestSkipped('SYSTEM_USER est propre à MySQL 8.');
        }
        $s = $this->sauvegarde();
        $this->droitProprietaire(false);
        foreach (['localhost', '127.0.0.1'] as $hote) {
            $this->admin()->unprepared("GRANT SET_USER_ID ON *.* TO '".self::COMPTE_RESTAURATION."'@'{$hote}'");
        }

        $r = app(RestaurationBase::class)->essai($s);

        $this->assertSame(Restauration::ECHEC, $r->statut);
        $this->assertStringContainsString('SYSTEM_USER', (string) $r->erreur);
        $this->assertFalse($r->base_creee, 'Refus avant toute création.');
    }

    public function test_journalisation_binaire_sans_confiance_refus_explicite(): void
    {
        if ((int) $this->admin()->selectOne('SELECT @@log_bin AS b')->b !== 1 || $this->estMariaDb()) {
            $this->markTestSkipped('Serveur de test sans journalisation binaire (ou MariaDB) : cas non reproductible ici.');
        }
        $s = $this->sauvegarde();
        $this->confianceCreateurs(false);

        $r = app(RestaurationBase::class)->essai($s);

        $this->assertSame(Restauration::ECHEC, $r->statut);
        $this->assertStringContainsString('log_bin_trust_function_creators', (string) $r->erreur);
        $this->assertFalse($r->base_creee);
    }

    public function test_reconstitution_demandee_a_l_approbation_requise_a_l_execution(): void
    {
        $s = $this->sauvegarde();
        $d = $this->demandeApprouvee($s, 'sans_option');

        $this->expectException(SauvegardeException::class);
        app(RestaurationBase::class)->executerDemande($d, true);
    }

    /* ------------------- Inventaire, planificateur, commandes ------------------- */

    public function test_inventaire_reconstitue_le_catalogue_depuis_les_manifestes(): void
    {
        $s = $this->sauvegarde();
        $ulid = $s->ulid;
        DB::table('sauvegarde_verifications')->delete();
        DB::table('sauvegardes')->delete();

        $this->artisan('gestok:sauvegarde:inventorier')->assertSuccessful();
        $this->assertSame(0, Sauvegarde::count(), 'Simulation : catalogue inchangé.');

        $this->artisan('gestok:sauvegarde:inventorier', ['--appliquer' => true])->assertSuccessful();
        $retrouvee = Sauvegarde::where('ulid', $ulid)->sole();
        $this->assertSame(Sauvegarde::TERMINEE, $retrouvee->statut, 'À revérifier avant tout usage.');
        $this->assertTrue($retrouvee->protegee);
        $this->assertSame($s->sha256, $retrouvee->sha256);

        unlink((new StockageSauvegardes())->cheminArchive($ulid));
        // Manifeste orphelin signalé : code de sortie non nul pour la supervision.
        $this->artisan('gestok:sauvegarde:inventorier', ['--appliquer' => true])->assertFailed();
        $this->assertSame(Sauvegarde::ABSENTE, $retrouvee->fresh()->statut);
        $this->assertContains('inventaire', $this->actions());
    }

    public function test_planificateur_execute_demandes_politiques_et_restaurations_approuvees(): void
    {
        $manuelle = app(GestionnaireSauvegardes::class)->demander($this->exploitant, 'Avant clôture', true);
        $politique = \App\Models\SauvegardePolitique::create(['nom' => 'Nuit', 'active' => true, 'frequence' => 'quotidienne', 'heure' => '02:00',
            'conserver_quotidiennes' => 7, 'conserver_hebdomadaires' => 4, 'conserver_mensuelles' => 12]);

        $this->artisan('gestok:sauvegarde:planificateur')->assertSuccessful();

        $this->assertSame(Sauvegarde::VERIFIEE, $manuelle->fresh()->statut);
        $this->assertTrue($manuelle->fresh()->protegee);
        $this->assertNotNull(\App\Models\SauvegardeParametres::courants()->dernier_passage_planificateur_le);
        $this->assertNotNull($politique->fresh()->prochaine_execution_le, 'Premier passage : échéance calculée, pas d’exécution immédiate.');
        $this->assertSame(0, Sauvegarde::where('politique_id', $politique->id)->count());

        $politique->forceFill(['prochaine_execution_le' => now()->subDays(3)])->save();
        $d = $this->demandeApprouvee($manuelle->fresh(), 'par_planificateur');
        $this->artisan('gestok:sauvegarde:planificateur')->assertSuccessful();

        $this->assertSame(1, Sauvegarde::where('politique_id', $politique->id)->where('statut', Sauvegarde::VERIFIEE)->count(), 'Une seule exécution de rattrapage.');
        $this->assertTrue($politique->fresh()->prochaine_execution_le->isFuture());
        $this->assertSame(RestaurationDemande::TERMINEE, $d->fresh()->statut);
        $this->assertTrue($this->baseExiste('gestok_restauration_par_planificateur'));
    }

    public function test_commandes_simulation_par_defaut(): void
    {
        $this->artisan('gestok:sauvegarde:creer', ['--protegee' => true])->assertExitCode(2);
        $this->assertSame(0, Sauvegarde::count());

        $this->artisan('gestok:sauvegarde:creer', ['--motif' => 'Ligne de commande'])->assertSuccessful();
        $s = Sauvegarde::sole();
        $this->assertSame(Sauvegarde::VERIFIEE, $s->statut);
        $this->assertNull($s->demandee_par);

        $this->artisan('gestok:sauvegarde:lister')->assertSuccessful();
        $this->artisan('gestok:sauvegarde:verifier', ['sauvegarde' => $s->ulid, '--complete' => true])->assertSuccessful();
        $this->artisan('gestok:sauvegarde:purger')->assertSuccessful();

        $this->artisan('gestok:restauration:essai', ['sauvegarde' => $s->ulid])->assertSuccessful();
        $this->assertSame(0, Restauration::count(), 'Sans --appliquer : aucune restauration.');

        $d = $this->demandeApprouvee($s, 'par_commande');
        $this->artisan('gestok:restauration:valider', ['demande' => $d->ulid])->assertSuccessful();
        $this->artisan('gestok:restauration:executer', ['demande' => $d->ulid])->assertSuccessful();
        $this->assertSame(0, Restauration::count());
        $this->assertFalse($this->baseExiste('gestok_restauration_par_commande'));

        $this->artisan('gestok:restauration:executer', ['demande' => $d->ulid, '--appliquer' => true])->assertSuccessful();
        $this->assertSame(Restauration::REUSSIE, Restauration::sole()->statut);
        $this->assertTrue($this->baseExiste('gestok_restauration_par_commande'));
    }
}
