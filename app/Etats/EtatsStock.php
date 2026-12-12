<?php

namespace App\Etats;

use App\Models\Article;
use App\Models\MouvementStock;
use Carbon\Carbon;
use Illuminate\Support\Collection;

/**
 * Données des états de stock (quantités, valorisé, entrées, sorties, stock
 * final), communes aux PDF et aux exports Excel.
 *
 * Les quantités suivent les règles existantes, inchangées :
 * - stock initial compté s'il existait à la date de fin de période
 *   (GenereEtats::stockInitialPertinent) ;
 * - ENTREE ajoute, SORTIE et REBUT retirent ; les autres types sont ignorés ;
 * - mouvements sans date ignorés (ils ne figurent dans aucune période).
 *
 * Les montants utilisent le CMUP daté de App\Etats\Valorisation. Les lignes
 * sont triées par catégorie puis par article (App\Etats\Classement).
 */
final class EtatsStock
{
    private Collection $articles;

    private Collection $mouvements;

    private Valorisation $valorisation;

    public function __construct(private string $dateDebut, private string $dateFin)
    {
        $this->dateDebut = Carbon::parse($dateDebut)->toDateString();
        $this->dateFin = Carbon::parse($dateFin)->toDateString();
        $this->articles = Article::with('categorie')->get();
        // Mouvements lus une seule fois, partagés avec la valorisation.
        $this->mouvements = Valorisation::chargerMouvements(null, $this->dateFin);
        $this->valorisation = Valorisation::pour($this->articles, $this->dateFin, $this->mouvements);
    }

    /** Limites de données propres aux lignes affichées (note de bas d'état). */
    public function lacunes(array $lignes): array
    {
        return $this->valorisation->lacunesDesLignes($lignes, $this->dateDebut, $this->dateFin);
    }

    /** Stock initial compté à la date de fin (règle existante, Valorisation::stockInitialCompte). */
    private function stockInitial(Article $article): int
    {
        return Valorisation::stockInitialCompte($article, $this->dateFin);
    }

    private function mouvementsDe(Article $article): Collection
    {
        return $this->mouvements->get($article->id, collect());
    }

    private static function signe(MouvementStock $m): int
    {
        return match ($m->type) {
            'ENTREE' => 1,
            'SORTIE', 'REBUT' => -1,
            default => 0,
        };
    }

    private function base(Article $article): array
    {
        return [
            'article_id' => (int) $article->id,
            'article' => $article->libelle,
            'categorie' => $article->categorie->libelle ?? null,
        ];
    }

    /** Quantités de début, entrées, sorties et fin de période. */
    private function quantites(Article $article): array
    {
        $debut = $this->stockInitial($article);
        $entrees = 0;
        $sorties = 0;
        foreach ($this->mouvementsDe($article) as $m) {
            $date = Carbon::parse($m->date_mouvement)->toDateString();
            if ($date < $this->dateDebut) {
                $debut += self::signe($m) * (int) $m->quantite;
            } elseif ($m->type === 'ENTREE') {
                $entrees += (int) $m->quantite;
            } elseif (in_array($m->type, ['SORTIE', 'REBUT'], true)) {
                $sorties += (int) $m->quantite;
            }
        }

        return [$debut, $entrees, $sorties, $debut + $entrees - $sorties];
    }

    /** État des stocks en quantité (toutes les lignes, y compris à zéro : règle existante). */
    public function quantite(): array
    {
        $lignes = [];
        foreach ($this->articles as $article) {
            [$debut, $entrees, $sorties, $fin] = $this->quantites($article);
            $lignes[] = $this->base($article) + [
                'stock_debut' => $debut,
                'entrees' => $entrees,
                'sorties' => $sorties,
                'stock_fin' => $fin,
            ];
        }

        return Classement::trierLignes($lignes);
    }

    /**
     * État valorisé des stocks : début au CMUP de la veille, fin au CMUP de la
     * date de fin, entrées et sorties à la valeur de chaque mouvement
     * (variation de la valeur du stock) : début + entrées − sorties = fin.
     */
    public function valorise(): array
    {
        $veille = Carbon::parse($this->dateDebut)->subDay()->toDateString();
        $lignes = [];
        foreach ($this->articles as $article) {
            [$debut, $entrees, $sorties, $fin] = $this->quantites($article);
            $initialCompte = $this->stockInitial($article) > 0;

            $etatDebut = $this->valorisation->etatA($article->id, $veille, $initialCompte);
            $etatFin = $this->valorisation->etatA($article->id, $this->dateFin, $initialCompte);
            $causes = [];

            $valeurEntrees = 0.0;
            $valeurSorties = 0.0;
            foreach ($this->mouvementsDe($article) as $m) {
                if (Carbon::parse($m->date_mouvement)->toDateString() < $this->dateDebut) {
                    continue;
                }
                $v = $this->valorisation->valeurMouvement($m->id);
                if ($m->type === 'ENTREE') {
                    $valeurEntrees = ($valeurEntrees === null || $v === null) ? null : $valeurEntrees + $v;
                    $v === null && $causes[] = Valorisation::ENTREE_SANS_PRIX;
                } elseif (in_array($m->type, ['SORTIE', 'REBUT'], true)) {
                    $valeurSorties = ($valeurSorties === null || $v === null) ? null : $valeurSorties + $v;
                    $v === null && $causes[] = $this->valorisation->causeAvant($m->id);
                }
            }

            $valeurDebut = Valorisation::valeur($debut, $etatDebut['cmup']);
            $valeurFin = Valorisation::valeur($fin, $etatFin['cmup']);
            $valeurDebut === null && $causes[] = $etatDebut['cause'];
            $valeurFin === null && $causes[] = $etatFin['cause'];

            $lignes[] = $this->base($article) + [
                'cmp' => Valorisation::cmupPresente($etatFin['cmup']),
                'cmup_debut' => Valorisation::cmupPresente($etatDebut['cmup']),
                'stock_debut_qte' => $debut,
                'stock_debut_valeur' => $valeurDebut,
                'entree_qte' => $entrees,
                'entree_valeur' => $valeurEntrees,
                'sortie_qte' => $sorties,
                'sortie_valeur' => $valeurSorties,
                'stock_fin_qte' => $fin,
                'stock_fin_valeur' => $valeurFin,
                'causes' => self::causes($causes),
            ];
        }

        return Classement::trierLignes($lignes);
    }

    /** Causes distinctes et renseignées. */
    private static function causes(array $causes): array
    {
        return array_values(array_unique(array_filter($causes)));
    }

    /**
     * Entrées de la période, à la valeur de chaque entrée (quantité × prix pour
     * un prix entier ; voir Valorisation). Une entrée sans prix est conservée,
     * valeur non déterminable.
     */
    public function entrees(): array
    {
        $lignes = [];
        foreach ($this->articles as $article) {
            foreach ($this->mouvementsDe($article) as $m) {
                if ($m->type !== 'ENTREE' || Carbon::parse($m->date_mouvement)->toDateString() < $this->dateDebut) {
                    continue;
                }
                $valeur = $this->valorisation->valeurMouvement($m->id);
                $lignes[] = $this->base($article) + [
                    'mouvement_id' => (int) $m->id,
                    'date' => Carbon::parse($m->date_mouvement)->toDateString(),
                    'quantite' => (int) $m->quantite,
                    'prix_unitaire' => $m->prix_unitaire === null ? null : (float) $m->prix_unitaire,
                    'valeur' => $valeur,
                    'causes' => $valeur === null ? [Valorisation::ENTREE_SANS_PRIX] : [],
                ];
            }
        }

        return Classement::trierLignes($lignes, 'categorie', 'article', ['date', 'mouvement_id']);
    }

    /** Sorties et mises au rebut de la période, valorisées au CMUP applicable à chaque mouvement. */
    public function sorties(?int $articleId = null): array
    {
        $lignes = [];
        foreach ($this->articles as $article) {
            if ($articleId !== null && (int) $article->id !== $articleId) {
                continue;
            }
            foreach ($this->mouvementsDe($article) as $m) {
                if (! in_array($m->type, ['SORTIE', 'REBUT'], true) || Carbon::parse($m->date_mouvement)->toDateString() < $this->dateDebut) {
                    continue;
                }
                $valeur = $this->valorisation->valeurMouvement($m->id);
                $lignes[] = $this->base($article) + [
                    'mouvement_id' => (int) $m->id,
                    'date' => Carbon::parse($m->date_mouvement)->toDateString(),
                    'quantite' => (int) $m->quantite,
                    'cmp' => Valorisation::cmupPresente($this->valorisation->cmupAvant($m->id)),
                    'valeur' => $valeur,
                    'causes' => $valeur === null ? self::causes([$this->valorisation->causeAvant($m->id)]) : [],
                ];
            }
        }

        return Classement::trierLignes($lignes, 'categorie', 'article', ['date', 'mouvement_id']);
    }

    /**
     * État de stock final : stock disponible à la date de fin, CMUP applicable
     * à cette date, valeur = quantité × CMUP. Articles jamais paramétrés et
     * sans stock exclus (règle existante).
     */
    public function final(): array
    {
        $lignes = [];
        foreach ($this->articles as $article) {
            $stock = $this->stockInitial($article);
            foreach ($this->mouvementsDe($article) as $m) {
                $stock += self::signe($m) * (int) $m->quantite;
            }
            if ($article->prix_unitaire === null && $stock == 0) {
                continue;
            }
            $etat = $this->valorisation->etatA($article->id, $this->dateFin, $this->stockInitial($article) > 0);
            $valeur = Valorisation::valeur($stock, $etat['cmup']);
            $lignes[] = $this->base($article) + [
                'date' => $this->dateFin,
                'quantite' => $stock,
                'cmp' => Valorisation::cmupPresente($etat['cmup']),
                'valeur' => $valeur,
                'causes' => $valeur === null ? self::causes([$etat['cause']]) : [],
            ];
        }

        return Classement::trierLignes($lignes);
    }
}
