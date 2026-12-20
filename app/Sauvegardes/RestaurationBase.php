<?php

namespace App\Sauvegardes;

use App\Models\Restauration;
use App\Models\RestaurationDemande;
use App\Models\Sauvegarde;
use App\Models\SauvegardeParametres;
use App\Models\SauvegardeVerification;
use App\Models\User;
use Generator;
use Illuminate\Database\ConnectionInterface;
use Illuminate\Support\Facades\DB;
use Throwable;

/**
 * Restauration CONTRÔLÉE, uniquement vers une base NEUVE et distincte,
 * créée sur le même serveur que la base active par le compte technique
 * dédié à la restauration :
 * - `gestok_restauration_*` : restauration demandée et approuvée ;
 * - `gestok_essai_*` : restauration d'essai, supprimée ensuite (sauf
 *   --conserver), seulement si sa création par le module est enregistrée.
 *
 * Jamais : écraser une base existante, viser la base active, basculer
 * l'application vers la base restaurée (procédure manuelle documentée),
 * exécuter du SQL depuis le processus web.
 */
final class RestaurationBase
{
    public const PREFIXE_RESTAURATION = 'gestok_restauration_';
    public const PREFIXE_ESSAI = 'gestok_essai_';
    public const MOTIF_SUFFIXE = '/^[a-z0-9_]{1,44}$/';
    public const CONNEXION = 'gestok_restauration';
    public const MARQUEUR_CONTROLES = 'GESTOK-CONTROLES:';

    public function __construct(
        private readonly JournalSauvegardes $journal,
        private readonly VerificationSauvegarde $verification,
        private readonly AlertesSauvegardes $alertes,
    ) {
    }

    /* ------------------------------------------------------------------
     | Demandes (interface) : aucune exécution SQL de restauration ici
     * ------------------------------------------------------------------ */

    public function demander(Sauvegarde $s, string $suffixe, string $motif, bool $reconstituer, User $demandeur): RestaurationDemande
    {
        if (! $s->estExploitable()) {
            throw new SauvegardeException('Seule une sauvegarde vérifiée peut être restaurée.');
        }
        $motif = trim($motif);
        if ($motif === '') {
            throw new SauvegardeException('Le motif de la restauration est obligatoire.');
        }
        $base = self::nomBase(self::PREFIXE_RESTAURATION, $suffixe);
        self::exigerPasBaseActive($base);
        if (RestaurationDemande::where('base_cible', $base)->exists()) {
            throw new SauvegardeException("Une demande vise déjà la base {$base} : choisir un autre nom.");
        }

        return DB::transaction(function () use ($s, $base, $motif, $reconstituer, $demandeur) {
            $d = RestaurationDemande::create([
                'sauvegarde_id' => $s->id, 'base_cible' => $base, 'motif' => $motif, 'statut' => RestaurationDemande::EN_ATTENTE,
                'reconstituer_declencheurs' => $reconstituer, 'demandeur_id' => $demandeur->id,
            ]);
            $this->journal->consigner('restauration', $d->id, $base, 'restauration_demandee', array_filter([
                'sauvegarde' => $s->ulid, 'motif' => $motif, 'reconstitution des déclencheurs' => $reconstituer ? 'demandée' : null,
            ]), $demandeur);

            return $d;
        });
    }

    public function decider(RestaurationDemande $d, bool $approuver, ?string $motif, User $approbateur): void
    {
        DB::transaction(function () use ($d, $approuver, $motif, $approbateur) {
            $d = RestaurationDemande::whereKey($d->id)->lockForUpdate()->firstOrFail();
            if ($d->statut !== RestaurationDemande::EN_ATTENTE) {
                throw new SauvegardeException('Cette demande n’est plus en attente de décision.');
            }
            if ((int) $d->demandeur_id === (int) $approbateur->id) {
                throw new SauvegardeException('L’approbation doit être donnée par une personne distincte du demandeur.');
            }
            $motif = trim((string) $motif);
            if (! $approuver && $motif === '') {
                throw new SauvegardeException('Le motif du refus est obligatoire.');
            }
            $d->forceFill([
                'statut' => $approuver ? RestaurationDemande::APPROUVEE : RestaurationDemande::REFUSEE,
                'approbateur_id' => $approbateur->id, 'decision_le' => now(), 'decision_motif' => $motif ?: null,
            ])->save();
            $this->journal->consigner('restauration', $d->id, $d->base_cible, $approuver ? 'restauration_approuvee' : 'restauration_refusee', array_filter(['motif' => $motif]), $approbateur);
        });
    }

    public function annuler(RestaurationDemande $d, User $auteur): void
    {
        DB::transaction(function () use ($d, $auteur) {
            $d = RestaurationDemande::whereKey($d->id)->lockForUpdate()->firstOrFail();
            if (! in_array($d->statut, [RestaurationDemande::EN_ATTENTE, RestaurationDemande::APPROUVEE], true)) {
                throw new SauvegardeException('Cette demande ne peut plus être annulée.');
            }
            $d->forceFill(['statut' => RestaurationDemande::ANNULEE])->save();
            $this->journal->consigner('restauration', $d->id, $d->base_cible, 'restauration_annulee', [], $auteur);
        });
    }

    /* ------------------------------------------------------------------
     | Exécution (processus technique : planificateur ou ligne de commande)
     * ------------------------------------------------------------------ */

    /** Contrôles préalables, sans aucune écriture. @return list<array{controle: string, conforme: bool, detail?: string}> */
    public function valider(RestaurationDemande $d, bool $reconstituer = false): array
    {
        $controles = [];
        $ajouter = function (string $c, bool $ok, string $detail = '') use (&$controles) {
            $controles[] = array_filter(['controle' => $c, 'conforme' => $ok, 'detail' => $detail], fn ($v) => $v !== '');
        };
        try {
            $ajouter('Demande approuvée par une personne distincte', $d->statut === RestaurationDemande::APPROUVEE && (int) $d->approbateur_id !== (int) $d->demandeur_id, $d->libelleStatut());
            $s = $d->sauvegarde;
            $ajouter('Sauvegarde vérifiée', $s->estExploitable(), $s->libelleStatut());
            $preparation = $this->preparer($s, $d->base_cible, self::PREFIXE_RESTAURATION, $reconstituer || $d->reconstituer_declencheurs);
            foreach ($preparation['controles'] as $c) {
                $controles[] = $c;
            }
        } catch (Throwable $e) {
            $ajouter('Contrôles préalables', false, $e instanceof SauvegardeException ? $e->getMessage() : ProcessusExterne::nettoyer($e->getMessage()));
        } finally {
            DB::purge(self::CONNEXION);
        }

        return $controles;
    }

    public function executerDemande(RestaurationDemande $d, bool $reconstituer = false, ?User $lanceur = null): Restauration
    {
        // La reconstitution des déclencheurs change le propriétaire : elle doit
        // faire partie de la demande approuvée, jamais être ajoutée après coup.
        if ($reconstituer && ! $d->reconstituer_declencheurs) {
            throw new SauvegardeException('La reconstitution des déclencheurs n’a pas été demandée ni approuvée pour cette restauration : nouvelle demande nécessaire.');
        }
        $d = DB::transaction(function () use ($d) {
            $d = RestaurationDemande::whereKey($d->id)->lockForUpdate()->firstOrFail();
            if ($d->statut !== RestaurationDemande::APPROUVEE) {
                throw new SauvegardeException('Seule une demande approuvée peut être exécutée (statut : '.$d->libelleStatut().').');
            }
            if ((int) $d->approbateur_id === (int) $d->demandeur_id || $d->approbateur_id === null) {
                throw new SauvegardeException('Demande sans approbation valide par une personne distincte.');
            }
            $d->forceFill(['statut' => RestaurationDemande::EN_COURS])->save();

            return $d;
        });

        $r = $this->executer($d->sauvegarde, $d->base_cible, Restauration::DEMANDE, $d, $reconstituer || $d->reconstituer_declencheurs, true, $lanceur);
        $d->forceFill(['statut' => $r->statut === Restauration::ECHEC ? RestaurationDemande::ECHEC : RestaurationDemande::TERMINEE])->save();

        return $r;
    }

    /** Restauration d'essai dans une base jetable `gestok_essai_*`. */
    public function essai(Sauvegarde $s, bool $conserver = false, bool $reconstituer = false, ?User $lanceur = null): Restauration
    {
        return $this->executer($s, self::nomBase(self::PREFIXE_ESSAI, strtolower($s->ulid).'_'.now()->format('YmdHis')), Restauration::ESSAI, null, $reconstituer, $conserver, $lanceur);
    }

    private function executer(Sauvegarde $s, string $base, string $type, ?RestaurationDemande $demande, bool $reconstituer, bool $conserver, ?User $lanceur): Restauration
    {
        $r = Restauration::create([
            'type' => $type, 'restauration_demande_id' => $demande?->id, 'sauvegarde_id' => $s->id, 'base_cible' => $base,
            'statut' => Restauration::EN_COURS, 'reconstitution_declencheurs' => $reconstituer, 'conservee' => $conserver,
            'demarree_le' => now(), 'execute_par' => JournalSauvegardes::processus(), 'lancee_par' => $lanceur?->id,
        ]);
        $this->journal->consigner('restauration', $r->id, $base, 'restauration_demarree', ['type' => $type, 'sauvegarde' => $s->ulid], $lanceur);
        $rapport = ['controles_prealables' => [], 'import' => null, 'controles' => [], 'anomalies' => [], 'observations' => []];
        $verrou = null;
        $identifiants = null;

        try {
            $stockage = new StockageSauvegardes();
            $verrou = $stockage->verrouiller();

            // 1. Intégrité de l'archive juste avant l'import.
            $v = $this->verification->verifier($s, SauvegardeVerification::STANDARD, $lanceur);
            if ($v->statut !== SauvegardeVerification::REUSSIE || ! $s->fresh()->estExploitable()) {
                throw new SauvegardeException('La sauvegarde n’a pas passé la vérification d’intégrité préalable : restauration annulée.');
            }

            // 2. Contrôles préalables (nom, base absente, compte dédié, moteur, outil, propriétaires).
            $preparation = $this->preparer($s, $base, $type === Restauration::ESSAI ? self::PREFIXE_ESSAI : self::PREFIXE_RESTAURATION, $reconstituer);
            $rapport['controles_prealables'] = $preparation['controles'];
            $stockage->exigerEspace((int) ($preparation['manifeste']['inventaire']['taille_donnees'] ?? 0), SauvegardeParametres::courants());

            // 3. Création de la base neuve (échoue si elle existe : jamais d'écrasement).
            $connexion = $this->connexion();
            $connexion->unprepared('CREATE DATABASE `'.$base.'` CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci');
            $r->forceFill(['base_creee' => true])->save();

            // 4. Import en flux : déchiffrement → décompression → client SQL (rien en clair sur le disque).
            $identifiants = MoteurBase::fichierIdentifiants($stockage->temporaire(), MoteurBase::compteRestauration());
            $commande = [$preparation['client'], '--defaults-extra-file='.$identifiants, '--default-character-set=utf8mb4', '--binary-mode', $base];
            $entree = $this->flux($stockage->cheminArchive($s->ulid), $reconstituer);
            $debut = hrtime(true);
            try {
                $resultat = ProcessusExterne::executer($commande, $entree, null, (int) config('sauvegardes.delai_processus', 21600));
            } finally {
                @unlink($identifiants);
                $identifiants = null;
            }
            $rapport['import'] = ['code' => $resultat['code'], 'duree_ms' => (int) ((hrtime(true) - $debut) / 1_000_000)];
            if ($resultat['code'] !== 0) {
                $aide = stripos($resultat['erreur'], 'DEFINER') !== false || stripos($resultat['erreur'], 'SUPER') !== false || stripos($resultat['erreur'], 'SET USER') !== false
                    ? ' Le compte de restauration ne peut pas créer les déclencheurs avec leur propriétaire d’origine : voir l’option --reconstituer-declencheurs.'
                    : '';
                throw new SauvegardeException('Import refusé par le serveur (code '.$resultat['code'].') : '.$resultat['erreur'].$aide);
            }

            // 5. Contrôles techniques et métier, dans un processus pointé sur la base cible.
            $controle = $this->controlerCible($base, $reconstituer);
            $rapport['controles'] = $controle['controles'] ?? [];
            $rapport['anomalies'] = array_merge($controle['anomalies'] ?? [], $this->comparerComptes($preparation['manifeste'], $controle['comptes'] ?? []));
            $rapport['observations'] = $controle['observations'] ?? [];
            // Défaillance d'un déclencheur obligatoire (ou contrôles impossibles) : jamais « réussie ».
            $critiques = (array) ($controle['critiques'] ?? []);
            if ($critiques !== []) {
                $rapport['critiques'] = $critiques;
                throw new SauvegardeException('Base restaurée non conforme : '.implode(' ; ', array_map(fn ($c) => mb_strimwidth((string) $c, 0, 300, '…'), $critiques)));
            }
            if ($reconstituer) {
                $rapport['declencheurs'] = ['avant' => $preparation['manifeste']['inventaire']['declencheurs'] ?? [], 'apres' => $controle['declencheurs'] ?? []];
                $this->journal->consigner('restauration', $r->id, $base, 'declencheurs_reconstitues', [
                    'proprietaires_origine' => array_values(array_unique(array_column($rapport['declencheurs']['avant'], 'proprietaire'))),
                    'proprietaires_apres' => array_values(array_unique(array_column($rapport['declencheurs']['apres'], 'proprietaire'))),
                ], $lanceur);
            }

            $r->forceFill([
                'statut' => $rapport['anomalies'] === [] ? Restauration::REUSSIE : Restauration::REUSSIE_AVEC_ANOMALIES,
                'rapport' => $rapport, 'terminee_le' => now(),
            ])->save();
            $this->journal->consigner('restauration', $r->id, $base, 'restauration_terminee', ['résultat' => $r->libelleStatut(), 'anomalies' => count($rapport['anomalies'])], $lanceur);
            if ($rapport['anomalies'] !== []) {
                $this->alertes->signaler('restauration_anomalies', 'Restauration avec anomalies', "Restauration {$base} : ".count($rapport['anomalies']).' anomalie(s) aux contrôles.');
            }
        } catch (Throwable $e) {
            $message = $e instanceof SauvegardeException ? $e->getMessage() : 'Erreur inattendue : '.ProcessusExterne::nettoyer($e->getMessage());
            $r->forceFill(['statut' => Restauration::ECHEC, 'erreur' => $message, 'rapport' => $rapport, 'terminee_le' => now()])->save();
            $this->journal->consigner('restauration', $r->id, $base, 'restauration_echec', ['erreur' => $message], $lanceur);
            $this->alertes->signaler('echec_restauration', 'Échec de restauration', "Restauration vers {$base} : {$message}");
        } finally {
            if ($identifiants !== null) {
                @unlink($identifiants);
            }
            try {
                if ($type === Restauration::ESSAI && ! $conserver) {
                    $this->supprimerBaseEssai($r->fresh(), $lanceur);
                }
            } finally {
                DB::purge(self::CONNEXION);
                $verrou?->liberer();
            }
        }

        return $r->fresh();
    }

    /**
     * Suppression d'une base d'essai : uniquement celle que CETTE
     * restauration a créée et enregistrée, jamais d'après le seul préfixe.
     */
    public function supprimerBaseEssai(Restauration $r, ?User $auteur = null): bool
    {
        if ($r->type !== Restauration::ESSAI || ! $r->base_creee || $r->conservee || $r->base_supprimee_le !== null) {
            return false;
        }
        $base = (string) $r->base_cible;
        if (! str_starts_with($base, self::PREFIXE_ESSAI) || ! preg_match('/^'.self::PREFIXE_ESSAI.'[a-z0-9_]{1,44}$/', $base)) {
            throw new SauvegardeException("Suppression refusée : {$base} n’est pas une base d’essai du module.");
        }
        self::exigerPasBaseActive($base);
        $this->connexion()->unprepared('DROP DATABASE `'.$base.'`');
        $r->forceFill(['base_supprimee_le' => now()])->save();
        $this->journal->consigner('restauration', $r->id, $base, 'base_essai_supprimee', [], $auteur);

        return true;
    }

    /* ------------------------------------------------------------------
     | Contrôles
     * ------------------------------------------------------------------ */

    /** @return array{controles: list<array>, manifeste: array, client: string} */
    private function preparer(Sauvegarde $s, string $base, string $prefixe, bool $reconstituer): array
    {
        $controles = [];
        if (! str_starts_with($base, $prefixe) || ! preg_match('/^'.preg_quote($prefixe, '/').'[a-z0-9_]{1,44}$/', $base)) {
            throw new SauvegardeException("Base cible refusée : le nom doit commencer par {$prefixe} (lettres minuscules, chiffres, « _ »).");
        }
        self::exigerPasBaseActive($base);
        $controles[] = ['controle' => 'Base cible distincte de la base active', 'conforme' => true, 'detail' => $base];

        $stockage = new StockageSauvegardes();
        $manifeste = ManifesteSauvegarde::lire($stockage->cheminManifeste($s->ulid));
        if (! ManifesteSauvegarde::authentique($manifeste)) {
            throw new IntegriteException('Manifeste altéré : restauration refusée.');
        }

        MoteurBase::compteRestauration();
        $controles[] = ['controle' => 'Compte technique de restauration dédié', 'conforme' => true];
        $connexion = $this->connexion();
        $existe = $connexion->selectOne('SELECT COUNT(*) AS n FROM information_schema.SCHEMATA WHERE SCHEMA_NAME = ?', [$base]);
        if ((int) $existe->n > 0) {
            throw new SauvegardeException("La base {$base} existe déjà : une restauration ne vise jamais une base existante.");
        }
        $controles[] = ['controle' => 'Base cible inexistante', 'conforme' => true];

        $serveur = MoteurBase::detecter($connexion);
        $source = ['famille' => (string) ($manifeste['base']['moteur'] ?? ''), 'version' => (string) ($manifeste['base']['version'] ?? '0')];
        $source['majeure'] = MoteurBase::majeure($source['famille'], $source['version']);
        if ($source['famille'] !== $serveur['famille']) {
            throw new SauvegardeException("Moteur incompatible : sauvegarde {$source['famille']} {$source['version']}, serveur cible {$serveur['famille']} {$serveur['version']} (restauration entre moteurs différents non prise en charge).");
        }
        if (version_compare($serveur['majeure'], $source['majeure'], '<')) {
            throw new SauvegardeException("Serveur cible plus ancien ({$serveur['version']}) que la source ({$source['version']}) : restauration refusée.");
        }
        $controles[] = ['controle' => 'Compatibilité du moteur', 'conforme' => true, 'detail' => "{$source['famille']} {$source['version']} → {$serveur['version']}"];

        $client = MoteurBase::outil('client', $serveur['famille']);
        MoteurBase::exigerCompatible(MoteurBase::versionOutil($client), $serveur, 'de restauration');
        $controles[] = ['controle' => 'Outil client compatible', 'conforme' => true, 'detail' => basename($client)];

        $proprietaires = array_values(array_unique(array_column((array) ($manifeste['inventaire']['declencheurs'] ?? []), 'proprietaire')));
        foreach ($proprietaires as $p) {
            $existeCompte = $this->compteExiste($connexion, (string) $p);
            if ($existeCompte === false && ! $reconstituer) {
                throw new SauvegardeException("Le propriétaire des déclencheurs ({$p}) n’existe pas sur le serveur cible : restauration refusée. Option explicite : --reconstituer-declencheurs (propriétaire modifié et tracé).");
            }
            $controles[] = ['controle' => "Propriétaire des déclencheurs {$p}", 'conforme' => $existeCompte !== false || $reconstituer,
                'detail' => $reconstituer ? 'déclencheurs reconstitués sous le compte de restauration' : ($existeCompte === null ? 'existence non vérifiable (droits)' : 'présent')];
        }

        $compteCourant = str_replace('`', '', (string) ($connexion->selectOne('SELECT CURRENT_USER() AS u')->u ?? ''));
        $droits = $this->droits($connexion);
        $autres = array_values(array_filter($proprietaires, fn ($p) => strcasecmp(str_replace('`', '', (string) $p), $compteCourant) !== 0));
        if ($autres !== [] && ! $reconstituer) {
            $droit = $droits === null ? null : (bool) preg_match('/\b(SUPER|SET USER|SET_USER_ID|SET_ANY_DEFINER)\b|GRANT ALL PRIVILEGES ON \*\.\*/i', $droits);
            if ($droit === false) {
                throw new SauvegardeException('Le compte de restauration ('.$compteCourant.') n’a pas le droit de créer des déclencheurs pour un autre propriétaire ('.implode(', ', $autres).') : restauration refusée. Accorder le droit SET USER (MariaDB) ou SET_USER_ID / SET_ANY_DEFINER (MySQL) au compte technique, ou utiliser l’option explicite --reconstituer-declencheurs (propriétaire modifié et tracé).');
            }
            // MySQL 8 : un propriétaire doté de SYSTEM_USER (root, par exemple) ne peut être attribué que par un compte qui l'a aussi.
            if ($serveur['famille'] === MoteurBase::MYSQL && $droits !== null && ! preg_match('/\bSYSTEM_USER\b/i', $droits)) {
                foreach ($autres as $p) {
                    if ($this->compteSysteme($connexion, (string) $p) === true) {
                        throw new SauvegardeException("Le propriétaire des déclencheurs ({$p}) est un compte système (SYSTEM_USER) : le compte de restauration doit aussi disposer de SYSTEM_USER pour le reprendre. Restauration refusée ; autre possibilité : l’option explicite --reconstituer-declencheurs (propriétaire modifié et tracé). Recommandation : faire porter les déclencheurs de production par le compte applicatif plutôt que par root.");
                    }
                }
            }
            $controles[] = ['controle' => 'Droit d’attribuer le propriétaire des déclencheurs', 'conforme' => true, 'detail' => $droit === null ? 'non vérifiable (droits)' : 'présent'];
        }

        // Journalisation binaire active sans confiance accordée aux créateurs : CREATE TRIGGER exige SUPER.
        if ($proprietaires !== []) {
            $journal = $connexion->selectOne('SELECT @@log_bin AS b, @@log_bin_trust_function_creators AS t');
            $bloquant = (int) ($journal->b ?? 0) === 1 && (int) ($journal->t ?? 0) === 0;
            $super = $droits !== null && preg_match('/\bSUPER\b|GRANT ALL PRIVILEGES ON \*\.\*/i', $droits) === 1;
            if ($bloquant && ! $super && $serveur['famille'] === MoteurBase::MYSQL) {
                throw new SauvegardeException('Journalisation binaire active (log_bin = 1) avec log_bin_trust_function_creators = 0 : le serveur exige le privilège SUPER pour créer les déclencheurs, que le compte de restauration n’a pas. Restauration refusée avant toute création. L’administrateur du serveur doit, pendant la restauration, positionner log_bin_trust_function_creators = 1 ou accorder SUPER au compte technique.');
            }
            $controles[] = ['controle' => 'Création des déclencheurs autorisée par le serveur', 'conforme' => true,
                'detail' => $bloquant ? ($super ? 'journalisation binaire active, privilège SUPER présent' : 'journalisation binaire active : à vérifier (MariaDB)') : 'journalisation binaire inactive ou créateurs de confiance'];
        }

        return ['controles' => $controles, 'manifeste' => $manifeste, 'client' => $client];
    }

    /** Lance les contrôles dans un processus PHP séparé, pointé sur la base cible. */
    private function controlerCible(string $base, bool $reconstituer): array
    {
        $compte = MoteurBase::compteRestauration();
        $env = array_merge(getenv(), [
            'DB_DATABASE' => $base,
            'DB_USERNAME' => (string) $compte['utilisateur'],
            'DB_PASSWORD' => (string) $compte['mot_de_passe'],
            'DB_HOST' => (string) $compte['hote'],
            'DB_PORT' => (string) $compte['port'],
            'DB_SOCKET' => (string) $compte['socket'],
            'GESTOK_BASE_ACTIVE' => (string) DB::connection()->getDatabaseName(),
        ]);
        $commande = [(string) config('sauvegardes.outils.php', PHP_BINARY), base_path('artisan'), 'gestok:restauration:controle-cible', '--base='.$base];
        if ($reconstituer) {
            $commande[] = '--reconstituer-declencheurs';
        }
        $sortie = '';
        $resultat = ProcessusExterne::executer($commande, null, function (string $b) use (&$sortie) {
            $sortie .= $b;
        }, 3600, $env);

        foreach (explode("\n", $sortie) as $ligne) {
            if (str_starts_with($ligne, self::MARQUEUR_CONTROLES)) {
                $donnees = json_decode(substr($ligne, strlen(self::MARQUEUR_CONTROLES)), true);
                if (is_array($donnees)) {
                    return $donnees;
                }
            }
        }

        $message = 'Contrôles impossibles sur la base cible (code '.$resultat['code'].') : '.($resultat['erreur'] ?: mb_strimwidth(trim($sortie), 0, 500, '…'));

        // Sans contrôles, le fonctionnement des déclencheurs n'est pas établi : défaillance critique.
        return ['controles' => [], 'anomalies' => [$message], 'critiques' => [$message]];
    }

    private function comparerComptes(array $manifeste, array $comptes): array
    {
        $anomalies = [];
        foreach ((array) ($manifeste['inventaire']['tables'] ?? []) as $table => $attendu) {
            if (! array_key_exists($table, $comptes)) {
                $anomalies[] = "Table absente après restauration : {$table}.";
            } elseif ((int) $comptes[$table] !== (int) $attendu) {
                $anomalies[] = "Nombre de lignes différent pour {$table} : {$comptes[$table]} restaurées, {$attendu} au manifeste.";
            }
        }

        return $anomalies;
    }

    /** Flux SQL en clair, en mémoire seulement ; sans les déclencheurs si reconstitution. */
    private function flux(string $archive, bool $sansDeclencheurs): Generator
    {
        if (! $sansDeclencheurs) {
            yield from ArchiveChiffree::lire($archive);

            return;
        }
        $reste = '';
        $dansDeclencheur = false;
        foreach (ArchiveChiffree::lire($archive) as $bloc) {
            $lignes = explode("\n", $reste.$bloc);
            $reste = array_pop($lignes);
            $sortie = '';
            foreach ($lignes as $ligne) {
                [$garder, $dansDeclencheur] = self::filtrerDeclencheur($ligne, $dansDeclencheur);
                if ($garder) {
                    $sortie .= $ligne."\n";
                }
            }
            if ($sortie !== '') {
                yield $sortie;
            }
        }
        [$garder] = self::filtrerDeclencheur($reste, $dansDeclencheur);
        if ($garder && $reste !== '') {
            yield $reste;
        }
    }

    /** @return array{0: bool, 1: bool} [garder la ligne, dans un déclencheur après elle] */
    public static function filtrerDeclencheur(string $ligne, bool $dans): array
    {
        if (! $dans && str_starts_with($ligne, '/*!50003 CREATE*/') && str_contains($ligne, 'TRIGGER')) {
            $dans = true;
        }
        if ($dans) {
            return [false, ! str_ends_with(rtrim($ligne), '*/;;')];
        }

        return [true, false];
    }

    /* ------------------------------------------------------------------
     | Outils
     * ------------------------------------------------------------------ */

    public static function nomBase(string $prefixe, string $suffixe): string
    {
        $suffixe = strtolower(trim($suffixe));
        if (! preg_match(self::MOTIF_SUFFIXE, $suffixe)) {
            throw new SauvegardeException('Nom de base cible invalide : lettres minuscules, chiffres et « _ », 44 caractères au plus.');
        }

        return $prefixe.$suffixe;
    }

    public static function exigerPasBaseActive(string $base): void
    {
        $actives = array_filter([
            (string) config('database.connections.'.config('database.default').'.database'),
            (string) rescue(fn () => DB::connection()->getDatabaseName(), '', false),
            (string) (getenv('GESTOK_BASE_ACTIVE') ?: ''),
        ]);
        foreach ($actives as $active) {
            if (strcasecmp($active, $base) === 0) {
                throw new SauvegardeException('Restauration vers la base active refusée : seule une base neuve et distincte est autorisée.');
            }
        }
    }

    /** Connexion du compte technique de restauration (sans base sélectionnée). */
    public function connexion(): ConnectionInterface
    {
        $compte = MoteurBase::compteRestauration();
        $modele = config('database.connections.'.config('database.default'));
        config(['database.connections.'.self::CONNEXION => array_merge($modele, [
            'database' => null,
            'username' => $compte['utilisateur'],
            'password' => $compte['mot_de_passe'],
            'host' => $compte['hote'],
            'port' => $compte['port'],
            'unix_socket' => $compte['socket'],
        ])]);

        return DB::connection(self::CONNEXION);
    }

    /** Vrai, faux, ou null si la table des comptes n'est pas lisible. */
    /** Droits du compte courant (texte de SHOW GRANTS), ou null s'ils sont illisibles. */
    private function droits(ConnectionInterface $c): ?string
    {
        try {
            return implode("\n", array_map(fn ($l) => (string) array_values((array) $l)[0], $c->select('SHOW GRANTS')));
        } catch (Throwable) {
            return null;
        }
    }

    /** MySQL 8 : le compte possède-t-il SYSTEM_USER ? null si invérifiable (droit de lecture sur mysql.global_grants). */
    private function compteSysteme(ConnectionInterface $c, string $definer): ?bool
    {
        [$utilisateur, $hote] = array_pad(explode('@', str_replace('`', '', $definer), 2), 2, '');
        try {
            return (int) $c->selectOne("SELECT COUNT(*) AS n FROM mysql.global_grants WHERE USER = ? AND HOST = ? AND PRIV = 'SYSTEM_USER'", [$utilisateur, $hote])->n > 0;
        } catch (Throwable) {
            return null;
        }
    }

    private function compteExiste(ConnectionInterface $c, string $definer): ?bool
    {
        [$utilisateur, $hote] = array_pad(explode('@', str_replace('`', '', $definer), 2), 2, '');
        try {
            return (int) $c->selectOne('SELECT COUNT(*) AS n FROM mysql.user WHERE User = ? AND Host = ?', [$utilisateur, $hote])->n > 0;
        } catch (Throwable) {
            return null;
        }
    }
}
