<?php

namespace App\Stock;

use App\Inventaires\LectureStock;
use App\Models\Article;
use App\Models\InventaireLigne;
use App\Models\MouvementStock;
use App\Stock\Registre\ConflitDeStock;
use App\Stock\Registre\DateHorsChronologie;
use App\Stock\Registre\EtatStock;
use App\Stock\Registre\LectureChronologie;
use App\Stock\Registre\OrigineOperation;
use App\Stock\Registre\RefusStockInitial;
use App\Stock\Registre\StockInsuffisant;
use App\Stock\Registre\UsageRegistreInvalide;
use App\Stock\Protection\AutorisationEcriture;
use App\Stock\Protection\DetientUneAutorisationEcriture;
use App\Stock\Protection\GardeEcrituresStock;
use Carbon\Carbon;
use DateTimeInterface;
use Illuminate\Database\Connection;
use Illuminate\Database\Events\TransactionCommitted;
use Illuminate\Database\Events\TransactionRolledBack;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

/**
 * H2c-1 : point de passage unique des écritures de stock (stock disponible,
 * stock initial, mouvements). Socle technique : en H2c-1, AUCUN chemin
 * applicatif ne l'utilise encore (migrations progressives H2c-2 à H2c-6).
 *
 * Responsabilités du registre :
 * - exiger une transaction ouverte, possédée par l'appelant : il n'en ouvre,
 *   n'en valide ni n'en annule jamais ;
 * - verrouiller les articles par identifiant croissant, et refuser toute
 *   écriture sur un article qu'il n'a pas verrouillé dans la transaction en
 *   cours (un verrou d'une transaction terminée, ou d'une tentative annulée,
 *   est périmé) ;
 * - relire le registre et le stock disponible APRÈS le verrou, par des
 *   lectures à jour (jamais l'image de lecture de la transaction) ;
 * - écrire ensemble le mouvement (par le modèle MouvementStock : gel du coût,
 *   contrôles d'origine et de sens conservés) et le stock disponible, avec les
 *   mêmes formes que l'existant (décrément conditionnel, comparaison-écriture) ;
 * - lever ses refus sans jamais les absorber : la transaction de l'appelant
 *   est annulée, sans écriture partielle.
 *
 * Hors du registre : autorisations, statuts et circuits (demandes, commandes,
 * inventaires), anti-rejeu, plancher du comptage, journaux métier, messages
 * à l'utilisateur, valorisation (App\Etats\Valorisation, CoutStockInitial).
 *
 * Une instance par opération est recommandée ; une instance réutilisée par
 * erreur entre deux tentatives reste sûre (verrous périmés refusés).
 *
 * H2d : les modèles Article et MouvementStock refusent toute écriture des
 * quantités et toute création de mouvement qui ne porte pas l'autorisation à
 * usage unique ouverte ici, juste autour de chaque écriture (ecrireArticle,
 * ecrireMouvement), pour un article et des colonnes précis.
 *
 * H3 (D-02) : toute opération qui crée un mouvement contrôle sa date, sous le
 * verrou de l'article et par des lectures à jour sans verrou (exigerChronologie,
 * LectureChronologie) : jamais
 * dans le futur, jamais avant la date de la commande (réception), le dernier
 * comptage d'inventaire, le dernier mouvement de l'article ou, à défaut de
 * mouvement, sa création. La même date que le dernier mouvement est permise :
 * l'ordre (date, identifiant) reste déterministe.
 */
final class RegistreStock
{
    use DetientUneAutorisationEcriture;

    /**
     * Époque de transaction par connexion : incrémentée à chaque fin de la
     * transaction la plus externe (validation ou annulation), seul moment où
     * le moteur relâche les verrous de lignes.
     *
     * @var array<string, int>
     */
    private static array $epoques = [];

    /** Répartiteurs d'événements déjà écoutés (référence faible : un identifiant d'objet peut être réutilisé). */
    private static ?\WeakMap $ecoutes = null;

    /** @var array<int, int> article_id => époque du verrouillage */
    private array $verrous = [];

    private Connection $connexion;

    public function __construct()
    {
        $this->connexion = DB::connection();
        self::ecouterLesTransactions($this->connexion);
    }

    /* ------------------------------------------------------------------
     | Verrouillage et lecture
     * ------------------------------------------------------------------ */

    /**
     * Verrouille les articles (SELECT … FOR UPDATE) par identifiant croissant.
     * Un nouvel identifiant inférieur à un article déjà verrouillé par cette
     * instance est refusé (ordre croissant global, aucun cycle d'interblocage).
     * Un article déjà verrouillé peut être reverrouillé (lecture à jour).
     *
     * @param  iterable<int>  $articleIds
     * @return Collection<int, Article> articles existants, par identifiant ; un identifiant absent n'est pas verrouillé
     */
    public function verrouiller(iterable $articleIds): Collection
    {
        $this->exigerTransaction();
        $ids = collect($articleIds)->map(fn ($id) => (int) $id)->unique()->sort()->values();
        if ($ids->isEmpty()) {
            return collect();
        }

        $this->oublierLesVerrousPerimes();
        $dejaVerrouilles = array_keys($this->verrous);
        $plusGrand = $dejaVerrouilles === [] ? null : max($dejaVerrouilles);
        foreach ($ids as $id) {
            if ($plusGrand !== null && $id < $plusGrand && ! isset($this->verrous[$id])) {
                throw new UsageRegistreInvalide("Ordre de verrouillage non croissant : l’article {$id} après l’article {$plusGrand}.");
            }
        }

        $articles = Article::whereIn('id', $ids)->orderBy('id')->lockForUpdate()->get()->keyBy('id');
        $epoque = $this->epoque();
        foreach ($articles->keys() as $id) {
            $this->verrous[(int) $id] = $epoque;
        }

        return $articles;
    }

    /** L'article est-il verrouillé par cette instance dans la transaction en cours ? */
    public function estVerrouille(int $articleId): bool
    {
        return $this->connexion->transactionLevel() > 0
            && ($this->verrous[$articleId] ?? null) === $this->epoque();
    }

    /**
     * État relu sous verrou par des lectures à jour : ligne de l'article
     * relue FOR UPDATE, mouvements agrégés LOCK IN SHARE MODE (lecture
     * verrouillante, donc postérieure à toute image de lecture antérieure).
     */
    public function etat(int $articleId): EtatStock
    {
        $this->exigerVerrou($articleId);
        $article = Article::whereKey($articleId)->lockForUpdate()->first(['id', 'stock_initial', 'stock_disponible']);
        $agregat = MouvementStock::query()->where('article_id', $articleId)
            ->selectRaw('COALESCE(SUM('.LectureStock::VARIATION_SQL.'), 0) AS variation, MAX(id) AS dernier, COUNT(*) AS nombre')
            ->sharedLock()
            ->toBase()
            ->first();

        return new EtatStock(
            $articleId,
            (int) $article->stock_initial,
            (int) $article->stock_disponible,
            (int) $article->stock_initial + (int) $agregat->variation,
            $agregat->dernier === null ? null : (int) $agregat->dernier,
            (int) $agregat->nombre > 0,
        );
    }

    /**
     * H2c-5 : variation signée et nombre des mouvements de l'article
     * enregistrés APRÈS un mouvement de référence (null : tous), relus sous
     * verrou par une lecture verrouillante (LOCK IN SHARE MODE), donc à jour
     * même si l'image de lecture de la transaction est antérieure.
     *
     * @return array{variation: int, nombre: int}
     */
    public function variationDepuis(int $articleId, ?int $mouvementId): array
    {
        $this->exigerVerrou($articleId);
        $agregat = MouvementStock::query()->where('article_id', $articleId)
            ->when($mouvementId !== null, fn ($q) => $q->where('id', '>', $mouvementId))
            ->selectRaw('COALESCE(SUM('.LectureStock::VARIATION_SQL.'), 0) AS variation, COUNT(*) AS nombre')
            ->sharedLock()
            ->toBase()
            ->first();

        return ['variation' => (int) $agregat->variation, 'nombre' => (int) $agregat->nombre];
    }

    /**
     * Contrôle de TOUS les besoins avant la moindre écriture (règle actuelle
     * de la livraison), sur le stock disponible relu sous verrou. Le premier
     * article insuffisant, dans l'ordre donné, est signalé.
     *
     * @param  array<int, int>  $besoins  article_id => quantité totale
     */
    public function controlerDisponibilite(array $besoins): void
    {
        foreach ($besoins as $articleId => $quantite) {
            $this->exigerVerrou((int) $articleId);
            $article = Article::whereKey($articleId)->lockForUpdate()->first(['id', 'libelle', 'stock_disponible']);
            if ((int) $article->stock_disponible < (int) $quantite) {
                throw new StockInsuffisant((int) $articleId, (string) $article->libelle, (int) $article->stock_disponible, (int) $quantite);
            }
        }
    }

    /**
     * H3 (D-02) : pré-contrôle chronologique de TOUS les articles d'une
     * opération avant la moindre écriture (même contrôle que celui, définitif,
     * de chaque écriture). Articles verrouillés par cette instance. Le premier
     * article hors chronologie, par identifiant croissant, est signalé.
     *
     * @param  iterable<int>  $articleIds
     */
    public function controlerChronologie(iterable $articleIds, OrigineOperation $origine): void
    {
        foreach (collect($articleIds)->map(fn ($id) => (int) $id)->unique()->sort() as $articleId) {
            $this->exigerChronologie($articleId, $origine);
        }
    }

    /* ------------------------------------------------------------------
     | Opérations avec mouvement
     * ------------------------------------------------------------------ */

    /** Réception : stock disponible +q (inconditionnel) et mouvement ENTREE au coût de la ligne. */
    public function entrer(int $articleId, int $quantite, OrigineOperation $origine): MouvementStock
    {
        $this->exigerOperation($articleId, $quantite, $origine, OrigineMouvement::COMMANDE);
        $this->exigerChronologie($articleId, $origine);
        $this->ecrireArticle($articleId, ['stock_disponible'], fn () => Article::whereKey($articleId)->increment('stock_disponible', $quantite));

        return $this->ecrireMouvement($articleId, 'ENTREE', $quantite, $origine, $origine->motif, prix: $origine->prixUnitaire);
    }

    /** Livraison : décrément conditionnel (jamais de stock négatif) et mouvement SORTIE. */
    public function sortir(int $articleId, int $quantite, OrigineOperation $origine): MouvementStock
    {
        $this->exigerOperation($articleId, $quantite, $origine, OrigineMouvement::DEMANDE);
        $this->exigerChronologie($articleId, $origine);
        $this->decrementer($articleId, $quantite);

        return $this->ecrireMouvement($articleId, 'SORTIE', $quantite, $origine, $origine->motif);
    }

    /** Mise au rebut : décrément conditionnel et mouvement REBUT (origine sans entité source). */
    public function rebuter(int $articleId, int $quantite, OrigineOperation $origine): MouvementStock
    {
        $this->exigerOperation($articleId, $quantite, $origine, OrigineMouvement::MISE_AU_REBUT);
        $this->exigerChronologie($articleId, $origine);
        $this->decrementer($articleId, $quantite);

        return $this->ecrireMouvement($articleId, 'REBUT', $quantite, $origine, $origine->motif);
    }

    /**
     * Ajustement d'inventaire : mouvement AJUSTEMENT signé (si écart ≠ 0), puis
     * stock disponible déplacé de la même variation, par comparaison-écriture
     * à partir de la valeur attendue par l'appelant (écart historique
     * conservé). Écart nul : aucune écriture.
     */
    public function ajusterParInventaire(InventaireLigne $ligne, int $ecart, int $projectionAttendue, OrigineOperation $origine): ?MouvementStock
    {
        $articleId = (int) $ligne->article_id;
        $this->exigerOperation($articleId, max(1, abs($ecart)), $origine, OrigineMouvement::INVENTAIRE);
        if ((int) $ligne->inventaire_id !== $origine->sourceId) {
            throw new UsageRegistreInvalide('La ligne d’inventaire n’appartient pas à l’inventaire d’origine.');
        }
        if ($ecart === 0) {
            return null;
        }
        $this->exigerChronologie($articleId, $origine);

        $mouvement = $this->ecrireMouvement($articleId, 'AJUSTEMENT', abs($ecart), $origine, $origine->motifAjustement($ecart),
            sens: $ecart > 0 ? MouvementStock::SENS_SURPLUS : MouvementStock::SENS_MANQUE, ligneInventaire: (int) $ligne->id);
        $this->comparerEtEcrire($articleId, $projectionAttendue, $projectionAttendue + $ecart);

        return $mouvement;
    }

    /* ------------------------------------------------------------------
     | Opérations sans mouvement
     * ------------------------------------------------------------------ */

    /**
     * Réalignement explicite du stock disponible sur le registre (inventaire,
     * ligne avec demande de régularisation motivée). La cible n'est pas fournie
     * par l'appelant : c'est le registre relu sous verrou. Comparaison-écriture
     * depuis la valeur attendue. Retourne le nouveau stock disponible.
     */
    public function realignerProjectionParInventaire(InventaireLigne $ligne, int $projectionAttendue): int
    {
        $articleId = (int) $ligne->article_id;
        $this->exigerVerrou($articleId);
        $etat = $this->etat($articleId);
        if ($etat->projection !== $projectionAttendue) {
            throw new ConflitDeStock($articleId, $projectionAttendue, $etat->projection);
        }
        if ($etat->registre !== $projectionAttendue) {
            $this->comparerEtEcrire($articleId, $projectionAttendue, $etat->registre);
        }

        return $etat->registre;
    }

    /**
     * Stock initial (règles H2b) : nouvelle valeur ≥ 0 ; refus si le stock
     * initial actuel est négatif, si l'article a des mouvements, ou si le stock
     * disponible diffère du stock initial actuel (aucun réalignement). Sinon,
     * stock initial et stock disponible prennent la nouvelle valeur ensemble.
     * Valeur identique : aucune écriture.
     */
    public function definirStockInitial(int $articleId, int $nouveau): void
    {
        $this->exigerVerrou($articleId);
        $etat = $this->etat($articleId);
        if ($nouveau === $etat->stockInitial) {
            return;
        }
        $refus = match (true) {
            $nouveau < 0 => RefusStockInitial::NEGATIF,
            $etat->stockInitial < 0 => RefusStockInitial::NEGATIF_EXISTANT,
            $etat->aDesMouvements => RefusStockInitial::MOUVEMENTS,
            $etat->projection !== $etat->stockInitial => RefusStockInitial::DIVERGENCE,
            default => null,
        };
        if ($refus !== null) {
            throw new RefusStockInitial($refus, $articleId, $etat->stockInitial, $etat->projection);
        }

        $maj = $this->ecrireArticle($articleId, ['stock_initial', 'stock_disponible'], fn () => Article::whereKey($articleId)
            ->where('stock_initial', $etat->stockInitial)->where('stock_disponible', $etat->projection)
            ->update(['stock_initial' => $nouveau, 'stock_disponible' => $nouveau]));
        if ($maj !== 1) {
            throw new ConflitDeStock($articleId, $etat->projection, (int) Article::whereKey($articleId)->value('stock_disponible'));
        }
    }

    /**
     * Régularisation d'un stock initial négatif (décision d'audit, P-D5) :
     * nouvelle valeur ≥ 0 ; le stock disponible n'est PAS modifié. Retourne
     * l'ancien stock initial (pour le journal tenu par l'appelant).
     */
    public function regulariserStockInitialNegatif(int $articleId, int $nouveau): int
    {
        $this->exigerVerrou($articleId);
        $etat = $this->etat($articleId);
        if ($nouveau < 0) {
            throw new RefusStockInitial(RefusStockInitial::NEGATIF, $articleId, $etat->stockInitial, $etat->projection);
        }
        if ($etat->stockInitial >= 0) {
            throw new RefusStockInitial(RefusStockInitial::PAS_NEGATIF, $articleId, $etat->stockInitial, $etat->projection);
        }

        $maj = $this->ecrireArticle($articleId, ['stock_initial'], fn () => Article::whereKey($articleId)
            ->where('stock_initial', $etat->stockInitial)->update(['stock_initial' => $nouveau]));
        if ($maj !== 1) {
            throw new ConflitDeStock($articleId, $etat->projection, (int) Article::whereKey($articleId)->value('stock_disponible'));
        }

        return $etat->stockInitial;
    }

    /**
     * Création d'un article : stock initial et stock disponible à 0 (H2b).
     * Une valeur de stock non nulle fournie par l'appelant est une erreur
     * (jamais remplacée en silence). L'article créé est verrouillé (insertion).
     *
     * @param  array<string, mixed>  $attributs
     */
    public function creerArticle(array $attributs): Article
    {
        $this->exigerTransaction();
        foreach (['stock_initial', 'stock_disponible'] as $champ) {
            if (array_key_exists($champ, $attributs) && (int) $attributs[$champ] !== 0) {
                throw new UsageRegistreInvalide("Création d’article : {$champ} est toujours 0.");
            }
        }

        $article = Article::create(['stock_initial' => 0, 'stock_disponible' => 0] + $attributs);
        $this->oublierLesVerrousPerimes();
        $this->verrous[(int) $article->id] = $this->epoque();

        return $article;
    }

    /* ------------------------------------------------------------------
     | Outils internes
     * ------------------------------------------------------------------ */

    /**
     * H3 (D-02) : contrôle de la date du mouvement, sous le verrou de
     * l'article (pris par verrouiller() : deux opérations sur le même article
     * sont sérialisées). Les planchers (comptage, dernier mouvement) sont lus
     * APRÈS ce verrou, à jour et sans verrou supplémentaire (LectureChronologie) :
     * le seul verrou de l'opération reste celui des articles, pris par
     * identifiant croissant. Ordre des contrôles : futur, date de commande,
     * comptage d'inventaire, dernier mouvement, puis, sans mouvement, création
     * de l'article.
     */
    private function exigerChronologie(int $articleId, OrigineOperation $origine): void
    {
        $this->exigerVerrou($articleId);
        $article = Article::whereKey($articleId)->lockForUpdate()->first(['id', 'libelle', 'created_at']);
        $libelle = (string) $article->libelle;
        $jour = self::jour($origine->date);

        $aujourdhui = now()->toDateString();
        if ($jour > $aujourdhui) {
            throw new DateHorsChronologie(DateHorsChronologie::FUTURE, $articleId, $libelle, $jour, $aujourdhui);
        }
        if ($origine->dateMinimale !== null && $jour < $origine->dateMinimale) {
            throw new DateHorsChronologie(DateHorsChronologie::AVANT_COMMANDE, $articleId, $libelle, $jour, $origine->dateMinimale);
        }
        // Planchers relus à jour et sans verrou (LectureChronologie : ni
        // inversion de l'ordre des verrous d'inventaire, R1, ni verrou
        // d'intervalle sur mouvement_stocks, R2).
        $lecture = new LectureChronologie($this->connexion);
        $comptage = $lecture->dernierComptage($articleId);
        if ($comptage !== null && $jour < $comptage) {
            throw new DateHorsChronologie(DateHorsChronologie::AVANT_COMPTAGE, $articleId, $libelle, $jour, $comptage);
        }
        $dernier = $lecture->dernierMouvement($articleId);
        if ($dernier !== null) {
            if ($jour < $dernier) {
                throw new DateHorsChronologie(DateHorsChronologie::AVANT_MOUVEMENT, $articleId, $libelle, $jour, $dernier);
            }
        } elseif ($article->created_at !== null) {
            $creation = self::jour($article->created_at);
            if ($jour < $creation) {
                throw new DateHorsChronologie(DateHorsChronologie::AVANT_CREATION, $articleId, $libelle, $jour, $creation);
            }
        }
    }

    /** Jour (AAAA-MM-JJ) d'une date, dans le fuseau de l'application. */
    private static function jour(string|DateTimeInterface $date): string
    {
        $fuseau = config('app.timezone');

        return ($date instanceof DateTimeInterface ? Carbon::instance($date) : Carbon::parse($date, $fuseau))
            ->setTimezone($fuseau)->toDateString();
    }

    private function decrementer(int $articleId, int $quantite): void
    {
        $fait = $this->ecrireArticle($articleId, ['stock_disponible'], fn () => Article::whereKey($articleId)
            ->where('stock_disponible', '>=', $quantite)->decrement('stock_disponible', $quantite));
        if ($fait !== 1) {
            $article = Article::whereKey($articleId)->first(['id', 'libelle', 'stock_disponible']);
            throw new StockInsuffisant($articleId, (string) $article?->libelle, (int) $article?->stock_disponible, $quantite);
        }
    }

    private function comparerEtEcrire(int $articleId, int $attendu, int $cible): void
    {
        $maj = $this->ecrireArticle($articleId, ['stock_disponible'], fn () => Article::whereKey($articleId)
            ->where('stock_disponible', $attendu)->update(['stock_disponible' => $cible]));
        if ($maj !== 1) {
            throw new ConflitDeStock($articleId, $attendu, (int) Article::whereKey($articleId)->value('stock_disponible'));
        }
    }

    private function ecrireMouvement(int $articleId, string $type, int $quantite, OrigineOperation $origine, ?string $motif,
        ?float $prix = null, ?string $sens = null, ?int $ligneInventaire = null): MouvementStock
    {
        // Par le modèle : gel du coût au premier mouvement (creating), contrôles
        // d'origine et de sens (saving), déclencheur d'immutabilité de l'origine.
        // H2d : sous l'autorisation à usage unique de CE mouvement.
        $autorisation = new AutorisationEcriture($this->connexion->getName(), GardeEcrituresStock::TABLE_MOUVEMENTS,
            AutorisationEcriture::INSERTION, $articleId, null);

        return self::sousAutorisation($autorisation, fn () => MouvementStock::create(array_filter([
            'article_id' => $articleId,
            'user_id' => $origine->utilisateurId,
            'type' => $type,
            'sens' => $sens,
            'quantite' => $quantite,
            'prix_unitaire' => $prix,
            'motif' => $motif,
            'source_type' => $origine->type,
            'source_id' => $origine->sourceId,
            'reference_source' => $origine->reference,
            'inventaire_ligne_id' => $ligneInventaire,
            'date_mouvement' => $origine->date,
        ], fn ($v) => $v !== null)));
    }

    /**
     * H2d : exécute UNE écriture d'article (quantités nommées) sous
     * l'autorisation à usage unique ouverte pour cet article, refermée aussitôt.
     *
     * @param  list<string>  $colonnes
     */
    private function ecrireArticle(int $articleId, array $colonnes, \Closure $ecriture): mixed
    {
        $autorisation = new AutorisationEcriture($this->connexion->getName(), GardeEcrituresStock::TABLE_ARTICLES,
            AutorisationEcriture::MISE_A_JOUR, $articleId, $colonnes);

        return self::sousAutorisation($autorisation, $ecriture);
    }

    private function exigerOperation(int $articleId, int $quantite, OrigineOperation $origine, string $typeAttendu): void
    {
        $this->exigerVerrou($articleId);
        if ($quantite <= 0) {
            throw new UsageRegistreInvalide('La quantité d’un mouvement doit être strictement positive.');
        }
        if ($origine->type !== $typeAttendu) {
            throw new UsageRegistreInvalide("Origine {$origine->type} incompatible avec cette opération (attendue : {$typeAttendu}).");
        }
    }

    private function exigerTransaction(): void
    {
        if ($this->connexion->transactionLevel() === 0) {
            throw new UsageRegistreInvalide('Écriture de stock hors transaction : la transaction appartient à l’appelant.');
        }
    }

    private function exigerVerrou(int $articleId): void
    {
        $this->exigerTransaction();
        if (! $this->estVerrouille($articleId)) {
            throw new UsageRegistreInvalide("L’article {$articleId} n’est pas verrouillé par le registre dans la transaction en cours.");
        }
    }

    private function oublierLesVerrousPerimes(): void
    {
        $epoque = $this->epoque();
        $this->verrous = array_filter($this->verrous, fn ($e) => $e === $epoque);
    }

    private function epoque(): int
    {
        return self::$epoques[$this->connexion->getName()] ?? 0;
    }

    /** Fin de la transaction la plus externe : tous les verrous de lignes sont relâchés. */
    private static function ecouterLesTransactions(Connection $connexion): void
    {
        $repartiteur = $connexion->getEventDispatcher();
        self::$ecoutes ??= new \WeakMap();
        if ($repartiteur === null || isset(self::$ecoutes[$repartiteur])) {
            return;
        }
        self::$ecoutes[$repartiteur] = true;

        $fin = function (TransactionCommitted|TransactionRolledBack $e) {
            if ($e->connection->transactionLevel() === 0) {
                $nom = $e->connection->getName();
                self::$epoques[$nom] = (self::$epoques[$nom] ?? 0) + 1;
            }
        };
        $repartiteur->listen(TransactionCommitted::class, $fin);
        $repartiteur->listen(TransactionRolledBack::class, $fin);
    }
}
