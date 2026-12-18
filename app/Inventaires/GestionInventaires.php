<?php

namespace App\Inventaires;

use App\Models\Article;
use App\Models\HistoriqueInventaire;
use App\Models\Inventaire;
use App\Models\InventaireLigne;
use App\Models\User;
use App\Stock\Registre\ConflitDeStock;
use App\Stock\Registre\DateHorsChronologie;
use App\Stock\Registre\OrigineOperation;
use App\Stock\RegistreStock;
use Carbon\Carbon;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * Seul point d'écriture du module Inventaire.
 *
 * Chaque opération : une transaction ; verrou de l'inventaire, puis de ses
 * lignes, puis des articles par identifiant croissant (même ordre que la
 * livraison et la réception) ; gardes d'état sous verrou ; journal dans la
 * même transaction. Les droits (rôle et permission) sont contrôlés par la
 * politique avant l'appel ; la non-auto-validation est revérifiée ici.
 *
 * Aucun stock n'est modifié avant la validation. La validation crée au plus
 * un mouvement AJUSTEMENT signé par ligne (contrainte unique), met à jour la
 * projection dans la même transaction, et n'aligne jamais silencieusement la
 * projection sur le registre : seule une régularisation demandée (motif) et
 * présentée au validateur le fait, tracée séparément.
 */
class GestionInventaires
{
    public const MOTIF_MAX = 1000;

    public const MOTIF_REGULARISATION_MIN = 10;

    public function __construct(
        private JournalInventaires $journal,
        private LectureStock $stock,
        private NumerotationInventaires $numeros,
        private AnalyseInventaire $analyse,
    ) {
    }

    /* ------------------------------------------------------------------
     | Constitution
     * ------------------------------------------------------------------ */

    /**
     * @param  array{type: string, date_debut: string, date_fin: string, libelle?: ?string, participants?: ?string, articles?: array}  $donnees
     */
    public function creer(User $par, array $donnees): Inventaire
    {
        return DB::transaction(function () use ($par, $donnees) {
            $general = $donnees['type'] === Inventaire::TYPE_GENERAL;
            $ids = $general ? $this->articlesDuCatalogue() : $this->idsEligibles($donnees['articles'] ?? []);

            if ($general && $ids === []) {
                throw new RefusInventaire('Aucun article à inventorier : le catalogue ne contient aucun article actif ni archivé avec du stock.');
            }

            $inventaire = Inventaire::create([
                'reference' => $this->numeros->prochaineReference(),
                'type' => $donnees['type'],
                'libelle' => $this->texte($donnees['libelle'] ?? null),
                'date_debut' => $donnees['date_debut'],
                'date_fin' => $donnees['date_fin'],
                'statut' => Inventaire::BROUILLON,
                'participants' => $this->texte($donnees['participants'] ?? null),
                'cree_par' => $par->id,
            ]);

            $this->journal->consigner($inventaire, JournalInventaires::CREATION, null, null, null, [
                'type' => $inventaire->libelleType(),
                'periode' => $inventaire->date_debut->format('d-m-Y').' au '.$inventaire->date_fin->format('d-m-Y'),
                'libelle' => $inventaire->libelle,
                'participants' => $inventaire->participants,
                'articles' => count($ids),
            ], null, $par);

            if ($ids !== []) {
                $libelles = $this->engager($inventaire, $ids);
                if (! $general) {
                    $this->journal->consigner($inventaire, JournalInventaires::AJOUT_ARTICLES, $inventaire->statut, null, null,
                        ['articles' => $libelles], null, $par);
                }
            }

            return $inventaire;
        }, 3);
    }

    /** Articles d'un inventaire général : actifs, et archivés ayant encore du stock (projection ou registre). */
    public function articlesDuCatalogue(): array
    {
        $actifs = Article::where('archiver', 0)->pluck('id')->all();
        $archives = Article::where('archiver', 1)->get(['id', 'stock_disponible', 'stock_initial']);
        $registres = $this->stock->registres($archives->pluck('id'));
        $archivesAvecStock = $archives->filter(fn ($a) => (int) $a->stock_disponible !== 0 || ($registres[$a->id] ?? 0) !== 0)
            ->pluck('id')->all();

        $ids = array_map('intval', array_merge($actifs, $archivesAvecStock));
        sort($ids);

        return $ids;
    }

    /** Un article est éligible s'il est actif, ou archivé avec du stock. */
    private function idsEligibles(array $ids): array
    {
        $ids = collect($ids)->filter(fn ($id) => filter_var($id, FILTER_VALIDATE_INT) !== false)->map(fn ($id) => (int) $id)->unique()->sort()->values()->all();
        if ($ids === []) {
            return [];
        }

        $articles = Article::whereIn('id', $ids)->get(['id', 'libelle', 'archiver', 'stock_disponible', 'stock_initial'])->keyBy('id');
        if ($articles->count() !== count($ids)) {
            throw ValidationException::withMessages(['articles' => 'Un article sélectionné est introuvable.']);
        }

        $registres = $this->stock->registres($articles->where('archiver', 1)->pluck('id'));
        foreach ($articles as $a) {
            if ($a->archiver && (int) $a->stock_disponible === 0 && ($registres[$a->id] ?? 0) === 0) {
                throw ValidationException::withMessages(['articles' => "L’article « {$a->libelle} » est archivé et sans stock : il ne peut pas être inventorié."]);
            }
        }

        return $ids;
    }

    /**
     * Engage les articles dans l'inventaire (une ligne non comptée par article).
     * Exclusivité : contrôle préalable (message lisible) et index unique
     * `article_engage` (créations simultanées).
     *
     * @return list<string> libellés engagés
     */
    private function engager(Inventaire $inventaire, array $ids): array
    {
        $conflits = InventaireLigne::whereIn('article_engage', $ids)->with('inventaire:id,reference')->get();
        if ($conflits->isNotEmpty()) {
            throw new RefusInventaire(
                'Certains articles sont déjà engagés dans un autre inventaire non validé : terminez ou abandonnez cet inventaire d’abord.',
                $conflits->map(fn ($l) => $l->article_libelle.' ('.$l->inventaire->reference.')')->sort()->values()->all()
            );
        }

        $articles = Article::whereIn('id', $ids)->orderBy('id')->get(['id', 'code', 'libelle']);
        $maintenant = now();
        try {
            foreach ($articles->chunk(500) as $paquet) {
                InventaireLigne::insert($paquet->map(fn ($a) => [
                    'inventaire_id' => $inventaire->id,
                    'article_id' => $a->id,
                    'article_engage' => $a->id,
                    'article_code' => $a->code,
                    'article_libelle' => $a->libelle,
                    'statut_comptage' => InventaireLigne::NON_COMPTE,
                    'regularisation_projection' => false,
                    'created_at' => $maintenant,
                    'updated_at' => $maintenant,
                ])->values()->all());
            }
        } catch (UniqueConstraintViolationException $e) {
            throw new RefusInventaire('Un article vient d’être engagé dans un autre inventaire non validé : rechargez la page et recommencez.');
        }

        return $articles->pluck('libelle')->all();
    }

    public function modifierEntete(Inventaire $inventaire, User $par, array $donnees): Inventaire
    {
        return DB::transaction(function () use ($inventaire, $par, $donnees) {
            $i = $this->verrouiller($inventaire);
            if (! $i->enteteModifiable()) {
                throw new RefusInventaire('L’en-tête ne peut plus être modifié à ce stade.');
            }

            $avant = $this->entete($i);
            $i->fill([
                'libelle' => $this->texte($donnees['libelle'] ?? null),
                'date_debut' => $donnees['date_debut'],
                'date_fin' => $donnees['date_fin'],
                'participants' => $this->texte($donnees['participants'] ?? null),
            ]);
            $apres = $this->entete($i);
            if ($avant === $apres) {
                throw new RefusInventaire('Aucune modification à enregistrer.');
            }
            $i->save();

            $this->journal->consigner($i, JournalInventaires::MODIFICATION_ENTETE, $i->statut, null,
                array_diff_assoc($avant, $apres), array_diff_assoc($apres, $avant), null, $par);

            return $i;
        }, 3);
    }

    public function ajouterArticles(Inventaire $inventaire, User $par, array $articleIds): int
    {
        return DB::transaction(function () use ($inventaire, $par, $articleIds) {
            $i = $this->verrouiller($inventaire);
            if (! $i->selectionModifiable()) {
                throw new RefusInventaire('La sélection d’articles ne peut plus être modifiée à ce stade.');
            }

            $deja = InventaireLigne::where('inventaire_id', $i->id)->pluck('article_id')->map(fn ($id) => (int) $id)->all();
            $ids = array_values(array_diff($this->idsEligibles($articleIds), $deja));
            if ($ids === []) {
                throw new RefusInventaire('Aucun nouvel article à ajouter.');
            }

            $libelles = $this->engager($i, $ids);
            $this->journal->consigner($i, JournalInventaires::AJOUT_ARTICLES, $i->statut, null, null, ['articles' => $libelles], null, $par);

            return count($ids);
        }, 3);
    }

    public function retirerLigne(Inventaire $inventaire, User $par, int $ligneId): void
    {
        DB::transaction(function () use ($inventaire, $par, $ligneId) {
            $i = $this->verrouiller($inventaire);
            if (! $i->selectionModifiable()) {
                throw new RefusInventaire('La sélection d’articles ne peut plus être modifiée à ce stade.');
            }

            $ligne = InventaireLigne::where('inventaire_id', $i->id)->whereKey($ligneId)->lockForUpdate()->first();
            if (! $ligne) {
                abort(404);
            }
            if ($ligne->estComptee()) {
                throw new RefusInventaire('Cet article a déjà été compté : il ne peut plus être retiré de l’inventaire.');
            }

            $this->journal->consigner($i, JournalInventaires::RETRAIT_ARTICLE, $i->statut, $ligne, ['article' => $ligne->article_libelle], null, null, $par);
            $ligne->delete();
        }, 3);
    }

    /* ------------------------------------------------------------------
     | Comptage
     * ------------------------------------------------------------------ */

    public function demarrer(Inventaire $inventaire, User $par): void
    {
        DB::transaction(function () use ($inventaire, $par) {
            $i = $this->verrouiller($inventaire);
            if ($i->statut !== Inventaire::BROUILLON) {
                throw new RefusInventaire('Le comptage ne peut être démarré que depuis le brouillon.');
            }
            if (! InventaireLigne::where('inventaire_id', $i->id)->exists()) {
                throw new RefusInventaire('Ajoutez au moins un article avant de démarrer le comptage.');
            }

            $avant = $i->statut;
            $i->update(['statut' => Inventaire::EN_COMPTAGE, 'comptage_demarre_le' => now()]);
            $this->journal->consigner($i, JournalInventaires::DEMARRAGE, $avant, null, null, null, null, $par);
        }, 3);
    }

    /**
     * Saisie du comptage (plusieurs lignes à la fois).
     *
     * $saisies : ligne_id => [quantite, recompter, motif_ecart, regularisation, motif_regularisation]
     * - une quantité saisie (ligne non comptée, valeur différente, ou case
     *   « recompter ») est un COMPTAGE : instantané du registre, de la
     *   projection et du dernier mouvement pris à cet instant, sous verrou de
     *   l'article ; une correction est donc un nouveau comptage, journalisé
     *   avec l'ancienne et la nouvelle valeur ;
     * - un champ de quantité vide ne change rien (jamais transformé en zéro).
     *
     * @return int nombre d'opérations enregistrées
     */
    public function saisir(Inventaire $inventaire, User $par, array $saisies): int
    {
        return DB::transaction(function () use ($inventaire, $par, $saisies) {
            $i = $this->verrouiller($inventaire);
            if ($i->statut !== Inventaire::EN_COMPTAGE) {
                throw new RefusInventaire('La saisie n’est possible que pendant le comptage.');
            }
            if (! $i->dansLaPeriode()) {
                throw new RefusInventaire(sprintf('La saisie n’est possible que pendant la période de comptage (du %s au %s). Modifiez la période si nécessaire.',
                    $i->date_debut->format('d-m-Y'), $i->date_fin->format('d-m-Y')));
            }

            $ids = array_map('intval', array_keys($saisies));
            $lignes = InventaireLigne::where('inventaire_id', $i->id)->whereIn('id', $ids)->orderBy('id')->lockForUpdate()->get()->keyBy('id');
            if ($lignes->count() !== count(array_unique($ids))) {
                abort(403);
            }

            // 1. Contrôle de toutes les valeurs AVANT toute écriture.
            $aCompter = [];
            $erreurs = [];
            foreach ($saisies as $id => $s) {
                $ligne = $lignes->get((int) $id);
                $brut = is_string($s['quantite'] ?? null) ? trim($s['quantite']) : ($s['quantite'] ?? null);
                if ($brut === null || $brut === '') {
                    continue;
                }
                if (filter_var($brut, FILTER_VALIDATE_INT) === false || (int) $brut < 0) {
                    $erreurs["saisies.{$id}.quantite"] = "Quantité invalide pour « {$ligne->article_libelle} » : un nombre entier positif ou nul est attendu.";

                    continue;
                }
                $q = (int) $brut;
                if ($q > 1000000000) {
                    $erreurs["saisies.{$id}.quantite"] = "Quantité trop élevée pour « {$ligne->article_libelle} ».";

                    continue;
                }
                if (! $ligne->estComptee() || (int) $ligne->quantite_physique !== $q || ! empty($s['recompter'])) {
                    $aCompter[$ligne->id] = $q;
                }
            }
            if ($erreurs) {
                throw ValidationException::withMessages($erreurs);
            }

            $operations = 0;
            $motifsEffaces = [];

            // 2. Comptages : articles verrouillés par identifiant croissant.
            if ($aCompter !== []) {
                $articles = Article::whereIn('id', $lignes->only(array_keys($aCompter))->pluck('article_id'))
                    ->orderBy('id')->lockForUpdate()->get()->keyBy('id');
                $instant = now();
                foreach ($aCompter as $ligneId => $q) {
                    $ligne = $lignes->get($ligneId);
                    $etat = $this->stock->etat($articles->get($ligne->article_id));
                    $correction = $ligne->estComptee();
                    $avant = $correction ? $this->instantane($ligne) : null;

                    $ligne->update([
                        'statut_comptage' => InventaireLigne::COMPTE,
                        'stock_theorique' => $etat['registre'],
                        'stock_operationnel' => $etat['projection'],
                        'ecart_projection' => $etat['projection'] - $etat['registre'],
                        'dernier_mouvement_id' => $etat['dernier_mouvement_id'],
                        'quantite_physique' => $q,
                        'ecart' => $q - $etat['registre'],
                        'compte_le' => $instant,
                        'compte_par' => $par->id,
                    ]);

                    $this->journal->consigner($i, $correction ? JournalInventaires::CORRECTION : JournalInventaires::SAISIE,
                        $i->statut, $ligne, $avant, $this->instantane($ligne), null, $par);
                    $operations++;

                    // C-A : un motif justifie un écart précis. Si le recomptage
                    // change la valeur de l'écart, l'ancien motif est effacé
                    // (journalisé) et doit être ressaisi ; sinon il est conservé.
                    if ($correction && $ligne->motif_ecart !== null && (int) $avant['ecart'] !== (int) $ligne->ecart) {
                        $ancien = $ligne->motif_ecart;
                        $motifsEffaces[$ligne->id] = $ancien;
                        $ligne->update(['motif_ecart' => null]);
                        $this->journal->consigner($i, JournalInventaires::MOTIF_EFFACE, $i->statut, $ligne,
                            ['motif' => $ancien, 'ecart' => (int) $avant['ecart']], ['motif' => null, 'ecart' => (int) $ligne->ecart],
                            'Écart modifié par le recomptage : motif à ressaisir.', $par);
                    }
                }
            }

            // 3. Motifs d'écart et régularisations de projection.
            foreach ($saisies as $id => $s) {
                $ligne = $lignes->get((int) $id);

                if (array_key_exists('motif_ecart', $s)) {
                    $motif = $this->texte($s['motif_ecart']);
                    // Motif effacé par un recomptage dans cette même saisie : le
                    // formulaire renvoie l'ancien motif prérempli, qui n'est pas repris.
                    if (isset($motifsEffaces[$ligne->id]) && $motif === $motifsEffaces[$ligne->id]) {
                        $motif = null;
                    }
                    if ($motif !== null && mb_strlen($motif) > self::MOTIF_MAX) {
                        throw ValidationException::withMessages(["saisies.{$id}.motif_ecart" => 'Le motif d’écart ne doit pas dépasser '.self::MOTIF_MAX.' caractères.']);
                    }
                    if ($motif !== null && ! AnalyseInventaire::motifValable($motif)) {
                        throw ValidationException::withMessages(["saisies.{$id}.motif_ecart" => "Le motif d’écart de « {$ligne->article_libelle} » doit contenir au moins ".AnalyseInventaire::MOTIF_ECART_MIN.' caractères (espaces non compris).']);
                    }
                    if ($motif !== $ligne->motif_ecart) {
                        if (! $ligne->estComptee()) {
                            throw new RefusInventaire("Comptez « {$ligne->article_libelle} » avant d’en renseigner le motif d’écart.");
                        }
                        $ancien = $ligne->motif_ecart;
                        $ligne->update(['motif_ecart' => $motif]);
                        $this->journal->consigner($i, JournalInventaires::MOTIF_ECART, $i->statut, $ligne,
                            ['motif' => $ancien], ['motif' => $motif], $motif, $par);
                        $operations++;
                    }
                }

                if (array_key_exists('regularisation', $s)) {
                    $demandee = (bool) $s['regularisation'];
                    if ($demandee !== (bool) $ligne->regularisation_projection) {
                        if ($demandee) {
                            $motif = $this->texte($s['motif_regularisation'] ?? null);
                            if (! $ligne->estComptee()) {
                                throw new RefusInventaire("Comptez « {$ligne->article_libelle} » avant de demander la régularisation de sa projection.");
                            }
                            // C-D : rien à réaligner si le stock disponible égalait le registre au comptage.
                            if ((int) $ligne->ecart_projection === 0) {
                                throw new RefusInventaire("Aucun écart entre le stock disponible et le registre pour « {$ligne->article_libelle} » : il n’y a rien à réaligner.");
                            }
                            if ($motif === null || mb_strlen($motif) < self::MOTIF_REGULARISATION_MIN || mb_strlen($motif) > self::MOTIF_MAX) {
                                throw ValidationException::withMessages(["saisies.{$id}.motif_regularisation" => "Le motif de la régularisation de projection de « {$ligne->article_libelle} » est obligatoire (".self::MOTIF_REGULARISATION_MIN.' caractères au moins).']);
                            }
                            $ligne->update(['regularisation_projection' => true, 'motif_regularisation' => $motif]);
                            $this->journal->consigner($i, JournalInventaires::REGULARISATION_DEMANDEE, $i->statut, $ligne,
                                ['stock_disponible' => $ligne->stock_operationnel], ['stock_registre' => $ligne->stock_theorique], $motif, $par);
                        } else {
                            $ancien = $ligne->motif_regularisation;
                            $ligne->update(['regularisation_projection' => false, 'motif_regularisation' => null]);
                            $this->journal->consigner($i, JournalInventaires::REGULARISATION_RETIREE, $i->statut, $ligne,
                                ['motif' => $ancien], null, null, $par);
                        }
                        $operations++;
                    }
                }
            }

            if ($operations === 0) {
                throw new RefusInventaire('Aucune modification à enregistrer.');
            }

            return $operations;
        }, 3);
    }

    /* ------------------------------------------------------------------
     | Circuit
     * ------------------------------------------------------------------ */

    public function soumettre(Inventaire $inventaire, User $par): void
    {
        DB::transaction(function () use ($inventaire, $par) {
            $i = $this->verrouiller($inventaire);
            if ($i->statut !== Inventaire::EN_COMPTAGE) {
                throw new RefusInventaire('Seul un inventaire en comptage peut être soumis.');
            }
            $lignes = InventaireLigne::where('inventaire_id', $i->id)->lockForUpdate()->get();
            if ($lignes->filter->estComptee()->isEmpty()) {
                throw new RefusInventaire('Aucun article n’a été compté : l’inventaire ne peut pas être soumis.');
            }
            // C-A : tout écart non nul (surplus ou manque) doit être motivé.
            if ($manquants = $this->analyse->messagesMotifsManquants($lignes)) {
                throw new RefusInventaire('Soumission impossible : chaque écart non nul doit avoir un motif.', $manquants);
            }

            $resoumission = HistoriqueInventaire::where('inventaire_id', $i->id)->where('action', JournalInventaires::REJET)->exists();
            $avant = $i->statut;
            $i->update(['statut' => Inventaire::A_VALIDER, 'soumis_par' => $par->id, 'soumis_le' => now()]);
            $this->journal->consigner($i, $resoumission ? JournalInventaires::RESOUMISSION : JournalInventaires::SOUMISSION,
                $avant, null, null, $this->analyse->recapitulatif($lignes), null, $par);
        }, 3);
    }

    public function rejeter(Inventaire $inventaire, User $par, ?string $motif): void
    {
        $motif = $this->motifObligatoire($motif, 'motif_rejet', 'Le motif du rejet est obligatoire.');

        DB::transaction(function () use ($inventaire, $par, $motif) {
            $i = $this->verrouiller($inventaire);
            if ($i->statut !== Inventaire::A_VALIDER) {
                throw new RefusInventaire('Seul un inventaire à valider peut être rejeté.');
            }
            $this->refuserAutoDecision($par, $i);

            $avant = $i->statut;
            $i->update(['statut' => Inventaire::REJETE]);
            $this->journal->consigner($i, JournalInventaires::REJET, $avant, null, null, null, $motif, $par);
        }, 3);
    }

    public function reprendre(Inventaire $inventaire, User $par): void
    {
        DB::transaction(function () use ($inventaire, $par) {
            $i = $this->verrouiller($inventaire);
            if ($i->statut !== Inventaire::REJETE) {
                throw new RefusInventaire('Seul un inventaire rejeté peut être repris.');
            }

            $avant = $i->statut;
            $i->update(['statut' => Inventaire::EN_COMPTAGE]);
            $this->journal->consigner($i, JournalInventaires::REPRISE, $avant, null, null, null, null, $par);
        }, 3);
    }

    public function abandonner(Inventaire $inventaire, User $par, ?string $motif): void
    {
        $motif = $this->motifObligatoire($motif, 'motif_abandon', 'Le motif de l’abandon est obligatoire.');

        DB::transaction(function () use ($inventaire, $par, $motif) {
            $i = $this->verrouiller($inventaire);
            // DM-4 : abandon en Brouillon, En comptage ou Rejeté seulement ; un
            // inventaire à valider doit d'abord être rejeté par le validateur.
            if ($i->statut === Inventaire::A_VALIDER) {
                throw new RefusInventaire('Un inventaire à valider ne peut pas être abandonné : le validateur doit d’abord le rejeter avec un motif.');
            }
            if (! $i->estAbandonnable()) {
                throw new RefusInventaire('Un inventaire validé ou déjà abandonné ne peut pas être abandonné.');
            }

            // Libération des articles ; lignes et comptages conservés ; aucun mouvement.
            InventaireLigne::where('inventaire_id', $i->id)->update(['article_engage' => null]);

            $avant = $i->statut;
            $i->update(['statut' => Inventaire::ABANDONNE, 'abandonne_par' => $par->id, 'abandonne_le' => now()]);
            $this->journal->consigner($i, JournalInventaires::ABANDON, $avant, null, null, null, $motif, $par);
        }, 3);
    }

    /**
     * Validation : tout ou rien.
     *
     * Idempotente : un second appel (double clic, seconde soumission) attend le
     * verrou de l'inventaire puis constate qu'il est déjà validé ; la
     * contrainte unique sur mouvement_stocks.inventaire_ligne_id interdit en
     * outre tout second ajustement pour une même ligne.
     *
     * @return array{mouvements: int, regularisations: int, non_comptees: int}
     */
    public function valider(Inventaire $inventaire, User $par): array
    {
        return DB::transaction(function () use ($inventaire, $par) {
            $i = $this->verrouiller($inventaire);
            if ($i->statut === Inventaire::VALIDE) {
                throw new RefusInventaire('Cet inventaire est déjà validé : aucun nouvel ajustement n’a été créé.');
            }
            if ($i->statut !== Inventaire::A_VALIDER) {
                throw new RefusInventaire('Seul un inventaire à valider peut être validé.');
            }
            $this->refuserAutoDecision($par, $i);

            $lignes = InventaireLigne::where('inventaire_id', $i->id)->orderBy('id')->lockForUpdate()->get();
            $comptees = $lignes->filter->estComptee();

            // H2c-5 : articles verrouillés par RegistreStock (identifiant
            // croissant ; nouvelle instance à chaque tentative), puis contrôles
            // sur le registre RELU SOUS VERROU (lectures à jour) : plus de faux
            // refus quand une livraison a été validée pendant l'attente du verrou.
            $registre = new RegistreStock();
            $articles = $registre->verrouiller($comptees->pluck('article_id'));

            // Contrôles de TOUTES les lignes avant la moindre écriture.
            $controles = $this->analyse->controler($comptees, $articles, $registre);
            $bloquants = array_merge(
                $this->analyse->messagesMotifsManquants($comptees),
                AnalyseInventaire::messagesBloquants($comptees, $controles)
            );
            if ($bloquants !== []) {
                throw new RefusInventaire('Validation impossible : certaines lignes doivent être motivées ou recomptées. Rejetez l’inventaire en indiquant les corrections attendues.', $bloquants);
            }

            $mouvements = 0;
            $regularisations = 0;
            $origine = OrigineOperation::inventaire($i, $par->id);

            // H3 (D-02) : ajustements datés du jour par construction ; chronologie
            // de toutes les lignes à écart non nul contrôlée sous verrou, avant
            // la moindre écriture.
            try {
                $registre->controlerChronologie($comptees->filter(fn ($l) => (int) $l->ecart !== 0)->pluck('article_id'), $origine);
            } catch (DateHorsChronologie $e) {
                throw new RefusInventaire('Validation impossible : '.$e->getMessage());
            }

            foreach ($comptees->sortBy('article_id') as $ligne) {
                $c = $controles[$ligne->id];
                $ecart = (int) $ligne->ecart;
                $mouvementId = null;
                $effective = $c['regularisation_effective'];

                // Projection : même variation que le registre (l'écart historique
                // éventuel est conservé), sauf régularisation demandée (elle n'a
                // d'effet que si la projection diffère du registre).
                $cible = $c['projection_apres'];

                // H2c-5 : mouvement AJUSTEMENT signé et projection déplacée de
                // l'écart (comparaison-écriture), puis réalignement éventuel sur
                // le registre, écrits par le registre. Une projection modifiée
                // entre-temps est refusée avec le message d'origine.
                try {
                    if ($ecart !== 0) {
                        $mouvementId = $registre->ajusterParInventaire($ligne, $ecart, $c['projection'], $origine)->id;
                        $mouvements++;
                    }
                    if ($effective) {
                        $registre->realignerProjectionParInventaire($ligne, $c['projection'] + $ecart);
                    }
                } catch (ConflitDeStock) {
                    throw new RefusInventaire('Le stock disponible de « '.$ligne->article_libelle.' » a changé pendant la validation : recommencez.');
                } catch (DateHorsChronologie $e) {
                    throw new RefusInventaire('Validation impossible : '.$e->getMessage());
                }

                $ligne->update(array_filter([
                    'mouvement_id' => $mouvementId,
                    'ajustement' => $ecart !== 0 ? $ecart : null,
                    'projection_avant_regularisation' => $effective ? $c['projection'] : null,
                    'projection_apres_regularisation' => $effective ? $cible : null,
                ], fn ($v) => $v !== null));

                if ($mouvementId !== null) {
                    $this->journal->consigner($i, JournalInventaires::AJUSTEMENT, $i->statut, $ligne,
                        ['registre' => $c['registre'], 'stock_disponible' => $c['projection']],
                        ['registre' => $c['registre_apres'], 'stock_disponible' => $effective ? null : $cible,
                            'mouvement' => $mouvementId, 'sens' => $ecart > 0 ? '+' : '-', 'quantite' => abs($ecart)],
                        $ligne->motif_ecart, $par);
                }

                // C-D : réalignement (jamais de mouvement) seulement s'il a un effet ;
                // sinon, absence d'effet tracée et non comptée comme régularisation.
                if ($effective) {
                    $this->journal->consigner($i, JournalInventaires::REGULARISATION_PROJECTION, $i->statut, $ligne,
                        ['stock_disponible' => $c['projection'], 'ecart_projection' => $c['ecart_projection_actuel']],
                        ['stock_disponible' => $cible, 'registre' => $c['registre_apres']],
                        $ligne->motif_regularisation, $par);
                    $regularisations++;
                } elseif ($ligne->regularisation_projection) {
                    $this->journal->consigner($i, JournalInventaires::REGULARISATION_SANS_EFFET, $i->statut, $ligne,
                        ['stock_disponible' => $c['projection'], 'registre' => $c['registre']],
                        ['stock_disponible' => $cible, 'registre' => $c['registre_apres']],
                        'Stock disponible déjà égal au registre à la validation : aucun réalignement effectué.', $par);
                }
            }

            InventaireLigne::where('inventaire_id', $i->id)->update(['article_engage' => null]);

            $avant = $i->statut;
            $i->update(['statut' => Inventaire::VALIDE, 'valide_par' => $par->id, 'valide_le' => now()]);
            $resultat = [
                'mouvements' => $mouvements,
                'regularisations' => $regularisations,
                'non_comptees' => $lignes->count() - $comptees->count(),
            ];
            $this->journal->consigner($i, JournalInventaires::VALIDATION, $avant, null, null, $resultat, null, $par);

            return $resultat;
        }, 3);
    }

    /* ------------------------------------------------------------------
     | Outils
     * ------------------------------------------------------------------ */

    private function verrouiller(Inventaire $inventaire): Inventaire
    {
        return Inventaire::whereKey($inventaire->id)->lockForUpdate()->firstOrFail();
    }

    private function refuserAutoDecision(User $par, Inventaire $i): void
    {
        if (Perimetre::aParticipe($par, $i)) {
            throw new RefusInventaire('Vous avez participé à cet inventaire : vous ne pouvez ni le valider ni le rejeter.');
        }
    }

    private function motifObligatoire(?string $motif, string $champ, string $message): string
    {
        $motif = $this->texte($motif);
        if ($motif === null) {
            throw ValidationException::withMessages([$champ => $message]);
        }
        if (mb_strlen($motif) > self::MOTIF_MAX) {
            throw ValidationException::withMessages([$champ => 'Le motif ne doit pas dépasser '.self::MOTIF_MAX.' caractères.']);
        }

        return $motif;
    }

    private function texte(?string $valeur): ?string
    {
        $valeur = $valeur === null ? null : trim($valeur);

        return $valeur === '' ? null : $valeur;
    }

    private function entete(Inventaire $i): array
    {
        return [
            'libelle' => $i->libelle,
            'date_debut' => Carbon::parse($i->date_debut)->format('d-m-Y'),
            'date_fin' => Carbon::parse($i->date_fin)->format('d-m-Y'),
            'participants' => $i->participants,
        ];
    }

    private function instantane(InventaireLigne $l): array
    {
        return [
            'quantite_physique' => $l->quantite_physique,
            'stock_theorique' => $l->stock_theorique,
            'stock_operationnel' => $l->stock_operationnel,
            'ecart' => $l->ecart,
            'compte_le' => $l->compte_le?->format('d-m-Y H:i:s'),
        ];
    }
}
