<?php

namespace App\Etats;

use App\Models\Article;
use App\Models\MouvementStock;
use App\Stock\CoutStockInitial;
use Carbon\Carbon;
use Carbon\CarbonInterface;
use Illuminate\Support\Collection;

/**
 * Valorisation des stocks au coût moyen unitaire pondéré (CMUP), source
 * unique de tous les états PDF et Excel et de la fiche article.
 *
 * Méthode : CMUP recalculé après chaque entrée (inventaire permanent).
 * - Position d'ouverture : le stock initial de la fiche, compté à partir de
 *   la création de l'article (self::stockInitialCompte), valorisé à son coût
 *   (App\Stock\CoutStockInitial : coût figé au premier mouvement, distinct du
 *   prix actuel de la fiche).
 * - Entrée valorisée : CMUP = (stock × CMUP + quantité × prix) / (stock + quantité).
 * - Sortie et mise au rebut : le stock diminue, le CMUP ne change pas.
 * - Mouvements traités par date, puis par ordre d'enregistrement.
 *
 * Valeur d'un mouvement : variation de la valeur du stock arrondie au franc
 * (valeur après − valeur avant, chacune = quantité × CMUP arrondie). Les
 * valeurs des mouvements s'additionnent donc exactement : stock de début +
 * entrées − sorties = stock de fin, au franc près. Pour un prix entier, la
 * valeur d'une entrée est exactement quantité × prix.
 *
 * Aucune valeur n'est fabriquée : le CMUP vaut null (« non déterminable »)
 * quand une quantité en stock n'a pas de coût connu, avec sa cause, jusqu'à
 * ce que le stock revienne à zéro. Les anciens mouvements d'ajustement, dont
 * le sens n'est défini nulle part, sont ignorés (comme dans les quantités des
 * états).
 *
 * Module Inventaire : ajustement d'inventaire signé (`sens`).
 * - Surplus (+) : le stock augmente au CMUP courant, qui ne change pas ; si
 *   le CMUP n'est pas déterminable, il le reste (aucun coût inventé) ; sur un
 *   stock sans aucun coût connu, il devient non déterminable
 *   (`ajustement_sans_cout`).
 * - Manque (−) : traité comme une sortie (CMUP inchangé).
 */
final class Valorisation
{
    /** Causes d'un CMUP non déterminable, et anomalies signalées. */
    public const STOCK_INITIAL_SANS_PRIX = 'stock_initial_sans_prix';

    public const COUT_INITIAL_A_REGULARISER = 'cout_initial_a_regulariser';

    public const ENTREE_SANS_PRIX = 'entree_sans_prix';

    public const STOCK_NEGATIF = 'stock_negatif';

    public const AJUSTEMENT_IGNORE = 'ajustement_ignore';

    public const LIVRAISON_MEME_JOUR = 'livraison_meme_jour';

    public const STOCK_INITIAL_NEGATIF = 'stock_initial_negatif';

    public const ARTICLE_CREE_APRES = 'article_cree_apres';

    public const AJUSTEMENT_SANS_COUT = 'ajustement_sans_cout';

    public const AJUSTEMENT_INVENTAIRE = 'ajustement_inventaire';

    /** @var array<int, array> chronologies et ouverture par article */
    private array $articles = [];

    /** @var array<int, array{cmup: ?float, cause: ?string}> état juste avant chaque mouvement */
    private array $avantMouvement = [];

    /** @var array<int, ?float> valeur de chaque mouvement */
    private array $valeurs = [];

    /** @var array<int, list<array{nature: string, date: string}>> anomalies par article */
    private array $evenements = [];

    /**
     * @param  iterable<Article>|null  $articles  articles à valoriser (tous si null)
     * @param  string|null  $jusquau  date limite des mouvements (incluse)
     * @param  Collection|null  $mouvements  mouvements déjà chargés, groupés par article (mêmes critères)
     */
    public static function pour(?iterable $articles = null, ?string $jusquau = null, ?Collection $mouvements = null): self
    {
        $articles = $articles === null ? Article::all() : collect($articles);
        $ids = $articles->pluck('id');
        $mouvements ??= self::chargerMouvements($ids, $jusquau);
        $avecMouvements = MouvementStock::whereIn('article_id', $ids)->distinct()->pluck('article_id')->flip();

        $v = new self();
        foreach ($articles as $article) {
            $v->valoriser($article, $mouvements->get($article->id, collect()), isset($avecMouvements[$article->id]));
        }

        return $v;
    }

    /** Mouvements datés (jusqu'à une date incluse), triés, groupés par article : colonnes utiles seulement. */
    public static function chargerMouvements($articleIds, ?string $jusquau): Collection
    {
        return MouvementStock::query()
            ->when($articleIds !== null, fn ($q) => $q->whereIn('article_id', $articleIds))
            ->whereNotNull('date_mouvement')
            ->when($jusquau, fn ($q) => $q->where('date_mouvement', '<=', Carbon::parse($jusquau)->toDateString()))
            ->orderBy('date_mouvement')
            ->orderBy('id')
            ->get(['id', 'article_id', 'type', 'sens', 'quantite', 'prix_unitaire', 'date_mouvement', 'created_at', 'reference_source', 'inventaire_ligne_id'])
            ->groupBy('article_id');
    }

    /**
     * Stock initial compté à une date : seulement si l'article existait à
     * cette date (règle des états, ex-GenereEtats::stockInitialPertinent).
     */
    public static function stockInitialCompte(Article $article, $date): int
    {
        if ($article->created_at !== null && $article->created_at->toDateString() > Carbon::parse($date)->toDateString()) {
            return 0;
        }

        return (int) ($article->stock_initial ?? 0);
    }

    private function valoriser(Article $article, Collection $mouvements, bool $aDesMouvements): void
    {
        $initial = (int) ($article->stock_initial ?? 0);
        if ($initial < 0) {
            // Stock initial négatif (donnée antérieure à l'interdiction) : aucun
            // coût ni valeur inventés ; signalé pour régularisation.
            [$ouverture, $cause] = [null, self::STOCK_INITIAL_NEGATIF];
            $this->evenements[$article->id][] = ['nature' => self::STOCK_INITIAL_NEGATIF, 'date' => '0000-00-00'];
        } else {
            [$ouverture, $cause] = $initial > 0 ? CoutStockInitial::ouverture($article, $aDesMouvements) : [null, null];
        }

        $this->articles[$article->id] = [
            'avec' => $this->rejouer($article, $mouvements, $initial, $ouverture, $cause, true),
            // Chronologie sans le stock initial (dates antérieures à la création de
            // l'article), construite pour tout stock initial non nul, négatif compris.
            'sans' => $initial !== 0 ? $this->rejouer($article, $mouvements, 0, null, self::ARTICLE_CREE_APRES, false) : null,
            'ouverture' => $initial !== 0 ? $ouverture : null,
            'causeOuverture' => $initial !== 0 ? $cause : null,
            'initial' => $initial,
            'depuis' => $article->created_at?->toDateString(),
        ];
    }

    /** Rejoue les mouvements depuis une position d'ouverture ; renvoie l'état après chaque mouvement. */
    private function rejouer(Article $article, Collection $mouvements, int $stock, ?float $cmup, ?string $cause, bool $principal): array
    {
        $chronologie = [];
        foreach ($mouvements as $m) {
            $q = (int) $m->quantite;
            $date = Carbon::parse($m->date_mouvement)->toDateString();
            $valeurAvant = $cmup === null ? null : round($stock * $cmup, 0);
            if ($principal) {
                $this->avantMouvement[(int) $m->id] = ['cmup' => $cmup, 'cause' => $cause];
            }
            $valeur = null;

            if ($m->type === 'ENTREE') {
                $base = max($stock, 0);
                $prix = $m->prix_unitaire === null ? null : (float) $m->prix_unitaire;
                if ($prix === null) {
                    [$cmup, $cause] = [null, self::ENTREE_SANS_PRIX];
                } elseif ($base === 0) {
                    [$cmup, $cause] = [$prix, null];
                } elseif ($cmup !== null) {
                    $cmup = ($base * $cmup + $q * $prix) / ($base + $q);
                }
                $stock += $q;
                if ($prix !== null) {
                    $valeur = ($valeurAvant !== null && $cmup !== null)
                        ? round($stock * $cmup, 0) - $valeurAvant
                        : round($q * $prix, 0);
                }
            } elseif (in_array($m->type, ['SORTIE', 'REBUT'], true) || ($m->type === 'AJUSTEMENT' && $m->sens === '-')) {
                $stock -= $q;
                if ($stock < 0 && $principal) {
                    $this->evenements[$article->id][] = ['nature' => self::STOCK_NEGATIF, 'date' => $date];
                }
                $valeur = $cmup === null ? null : $valeurAvant - round($stock * $cmup, 0);
                if ($m->type === 'AJUSTEMENT' && $principal) {
                    $this->evenements[$article->id][] = ['nature' => self::AJUSTEMENT_INVENTAIRE, 'date' => $date];
                }
            } elseif ($m->type === 'AJUSTEMENT' && $m->sens === '+') {
                // Surplus d'inventaire : au CMUP courant, inchangé ; jamais de coût inventé.
                if ($cmup === null && $cause === null) {
                    $cause = self::AJUSTEMENT_SANS_COUT;
                }
                $stock += $q;
                $valeur = $cmup === null ? null : round($stock * $cmup, 0) - $valeurAvant;
                if ($principal) {
                    $this->evenements[$article->id][] = ['nature' => self::AJUSTEMENT_INVENTAIRE, 'date' => $date];
                }
            } elseif ($principal) {
                $this->evenements[$article->id][] = ['nature' => self::AJUSTEMENT_IGNORE, 'date' => $date];
            }

            if ($principal) {
                $this->valeurs[(int) $m->id] = $valeur;
            }
            $chronologie[] = [
                'date' => $date,
                'cree' => $m->created_at ? Carbon::parse($m->created_at)->toDateTimeString() : null,
                'type' => $m->type,
                'cmup' => $cmup,
                'cause' => $cmup === null ? $cause : null,
            ];
        }

        return $chronologie;
    }

    /**
     * CMUP applicable à la fin de la journée $date (mouvements datés <= $date)
     * et cause s'il n'est pas déterminable.
     *
     * $avecStockInitial aligne le CMUP sur la quantité affichée par l'état
     * (stock initial compté ou non).
     *
     * @return array{cmup: ?float, cause: ?string}
     */
    public function etatA(int $articleId, string $date, ?bool $avecStockInitial = null): array
    {
        $a = $this->articles[$articleId] ?? null;
        if ($a === null) {
            return ['cmup' => null, 'cause' => null];
        }
        $date = Carbon::parse($date)->toDateString();
        $avec = $a['initial'] === 0 || ($avecStockInitial ?? ($a['depuis'] === null || $a['depuis'] <= $date));

        $etat = $avec ? ['cmup' => $a['ouverture'], 'cause' => $a['causeOuverture']] : ['cmup' => null, 'cause' => self::ARTICLE_CREE_APRES];
        foreach (($avec ? $a['avec'] : $a['sans']) ?? [] as $e) {
            if ($e['date'] > $date) {
                break;
            }
            $etat = ['cmup' => $e['cmup'], 'cause' => $e['cause']];
        }

        return $etat;
    }

    public function cmupA(int $articleId, string $date, ?bool $avecStockInitial = null): ?float
    {
        return $this->etatA($articleId, $date, $avecStockInitial)['cmup'];
    }

    /**
     * CMUP à un instant précis : mouvements des jours antérieurs, et ceux du
     * jour même enregistrés au plus tard à cet instant.
     *
     * @return array{cmup: ?float, cause: ?string}
     */
    public function etatAuMoment(int $articleId, CarbonInterface $instant): array
    {
        $a = $this->articles[$articleId] ?? null;
        if ($a === null) {
            return ['cmup' => null, 'cause' => null];
        }
        $jour = $instant->toDateString();
        $limite = $instant->toDateTimeString();
        $avec = $a['initial'] === 0 || $a['depuis'] === null || $a['depuis'] <= $jour;

        $etat = $avec ? ['cmup' => $a['ouverture'], 'cause' => $a['causeOuverture']] : ['cmup' => null, 'cause' => self::ARTICLE_CREE_APRES];
        foreach (($avec ? $a['avec'] : $a['sans']) ?? [] as $e) {
            if ($e['date'] > $jour) {
                break;
            }
            if ($e['date'] < $jour || ($e['cree'] !== null && $e['cree'] <= $limite)) {
                $etat = ['cmup' => $e['cmup'], 'cause' => $e['cause']];
            }
        }

        return $etat;
    }

    /** Une entrée a-t-elle eu lieu ce jour-là (ordre intra-journalier inconnu sans horodatage) ? */
    public function entreeLeJour(int $articleId, string $date): bool
    {
        $date = Carbon::parse($date)->toDateString();

        return collect($this->articles[$articleId]['avec'] ?? [])->contains(fn ($e) => $e['date'] === $date && $e['type'] === 'ENTREE');
    }

    /** CMUP applicable juste avant un mouvement. */
    public function cmupAvant(int $mouvementId): ?float
    {
        return $this->avantMouvement[$mouvementId]['cmup'] ?? null;
    }

    public function causeAvant(int $mouvementId): ?string
    {
        return $this->avantMouvement[$mouvementId]['cause'] ?? null;
    }

    /** Valeur d'un mouvement (variation de la valeur du stock), null si non déterminable. */
    public function valeurMouvement(int $mouvementId): ?float
    {
        return $this->valeurs[$mouvementId] ?? null;
    }

    /**
     * Limites de données propres aux lignes affichées : causes portées par
     * les lignes (clé « causes ») et anomalies des articles affichés (stock
     * négatif dans la période, ajustement ignoré jusqu'à la date de fin).
     *
     * @return array<string, array<int, string>>
     */
    public function lacunesDesLignes(array $lignes, ?string $debut = null, ?string $fin = null): array
    {
        $lacunes = Presentation::lacunes($lignes);
        $affiches = [];
        foreach ($lignes as $l) {
            $affiches[$l['article_id']] = $l['article'];
        }
        foreach ($affiches as $id => $libelle) {
            foreach ($this->evenements[$id] ?? [] as $e) {
                $dansLaPeriode = ($fin === null || $e['date'] <= $fin)
                    && (! in_array($e['nature'], [self::STOCK_NEGATIF, self::AJUSTEMENT_INVENTAIRE], true) || $debut === null || $e['date'] >= $debut);
                if ($dansLaPeriode) {
                    $lacunes[$e['nature']][$id] = $libelle;
                }
            }
        }

        return $lacunes;
    }

    /**
     * Valeur d'une quantité au CMUP, arrondie au franc. Null si le CMUP n'est
     * pas déterminable pour une quantité non nulle (aucune valeur inventée).
     */
    public static function valeur(int|float $quantite, ?float $cmup): ?float
    {
        if ((float) $quantite == 0.0) {
            return 0.0;
        }

        return $cmup === null ? null : round($quantite * $cmup, 0);
    }

    /** CMUP présenté (deux décimales), null conservé. */
    public static function cmupPresente(?float $cmup): ?float
    {
        return $cmup === null ? null : round($cmup, 2);
    }

    /** Phrases décrivant les limites de données, pour la note de bas d'état. */
    public static function messagesLacunes(array $lacunes): array
    {
        $libelles = [
            self::COUT_INITIAL_A_REGULARISER => 'Coût du stock initial à régulariser : mouvements antérieurs au gel du coût, coût historique non déterminable (CMUP non déterminable)',
            self::STOCK_INITIAL_SANS_PRIX => 'Stock initial sans coût unitaire (CMUP non déterminable)',
            self::ENTREE_SANS_PRIX => 'Entrée de stock sans prix unitaire (CMUP non déterminable jusqu’au retour du stock à zéro)',
            self::LIVRAISON_MEME_JOUR => 'Livraison sans mouvement rattaché, le jour d’une entrée : CMUP de fin de journée (ordre des opérations inconnu)',
            self::STOCK_INITIAL_NEGATIF => 'Stock initial négatif à régulariser : aucun coût ni valeur attribués à ce stock (CMUP non déterminable tant qu’il n’est pas compensé par une entrée)',
            self::ARTICLE_CREE_APRES => 'Article créé après la date de l’opération : son stock initial n’est pas compté à cette date (CMUP non déterminable)',
            self::STOCK_NEGATIF => 'Stock devenu négatif',
            self::AJUSTEMENT_IGNORE => 'Mouvement d’ajustement non pris en compte',
            self::AJUSTEMENT_SANS_COUT => 'Surplus d’inventaire sans coût connu (CMUP non déterminable)',
            self::AJUSTEMENT_INVENTAIRE => 'Ajustements d’inventaire présentés à part, dans les colonnes « Ajustements + (surplus) » et « Ajustements − (manques) » (détail : état des ajustements d’inventaire)',
        ];
        $messages = [];
        foreach ($libelles as $nature => $libelle) {
            if (! empty($lacunes[$nature])) {
                $messages[] = $libelle.' : '.implode(', ', Classement::trierTextes(array_values($lacunes[$nature]))).'.';
            }
        }

        return $messages;
    }
}
