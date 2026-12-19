<?php

namespace App\Parametrage;

use App\Models\Article;
use App\Models\ArticleCommande;
use App\Models\ArticleDemande;
use App\Models\Categorie;
use App\Models\Commande;
use App\Models\Demande;
use App\Models\Departement;
use App\Models\InventaireLigne;
use App\Models\Service;
use App\Models\TypeArticle;
use App\Models\User;
use Illuminate\Support\Facades\DB;

/**
 * Lot J (E-03, A-22) et M-04 (A-27) : archivage contrôlé des référentiels,
 * sans aucune suppression physique.
 *
 * - Départements et services : refus motivé tant qu'ils sont engagés
 *   (comptes actifs rattachés, services actifs du département) ; réactivation
 *   possible, à condition que l'entité parente soit active.
 * - Articles : refus s'ils sont engagés dans une demande en cours, une
 *   commande ouverte ou un inventaire non validé ; avertissement (sans refus)
 *   s'il leur reste du stock, qui reste comptabilisé.
 * - Catégories et types : refus s'ils portent encore des articles actifs.
 *
 * Chaque archivage exige un MOTIF (obligatoire, contrôlé côté serveur, non
 * vide une fois les espaces retirés, 1 000 caractères au plus) consigné au
 * journal ; chaque réactivation est journalisée (sans motif obligatoire).
 * Le motif est contrôlé AVANT toute écriture : un refus ne laisse aucune
 * modification.
 */
class ArchivageReferentiels
{
    public const MESSAGE_MOTIF_OBLIGATOIRE = 'Le motif de l’archivage est obligatoire.';

    public const LONGUEUR_MAX_MOTIF = 1000;

    public function __construct(private JournalReferentiels $journal)
    {
    }

    /**
     * Motif d'archivage nettoyé ; refus s'il est absent, vide (espaces
     * compris) ou trop long.
     */
    public static function exigerMotif(mixed $motif): string
    {
        $motif = is_string($motif) ? trim($motif) : '';
        if ($motif === '') {
            throw new RefusArchivage(self::MESSAGE_MOTIF_OBLIGATOIRE);
        }
        if (mb_strlen($motif) > self::LONGUEUR_MAX_MOTIF) {
            throw new RefusArchivage('Le motif de l’archivage ne doit pas dépasser 1 000 caractères.');
        }

        return $motif;
    }

    // ------------------------------------------------------------------
    // Départements et services
    // ------------------------------------------------------------------

    public function archiverDepartement(Departement $departement, mixed $motif, ?User $par = null): void
    {
        $motif = self::exigerMotif($motif);

        DB::transaction(function () use ($departement, $motif, $par) {
            $d = Departement::whereKey($departement->id)->lockForUpdate()->firstOrFail();
            if ($d->archiver) {
                return;
            }
            $comptes = User::where('departement_id', $d->id)->whereNull('desactive_le')->count();
            $services = Service::where('departement_id', $d->id)->where('archiver', 0)->count();
            $motifs = [];
            if ($comptes > 0) {
                $motifs[] = "{$comptes} compte(s) actif(s) y sont rattachés";
            }
            if ($services > 0) {
                $motifs[] = "{$services} service(s) actif(s) en dépendent";
            }
            if ($motifs !== []) {
                throw new RefusArchivage("Archivage du département « {$d->nom} » refusé : ".implode(' et ', $motifs).'. Réaffectez ou archivez-les d’abord.');
            }

            $d->forceFill(['archiver' => 1])->save();
            $this->journal->consigner($d, 'departement', 'archivage', ['archiver' => 0], ['archiver' => 1], $motif, $par);
        });
    }

    public function reactiverDepartement(Departement $departement, ?User $par = null): void
    {
        DB::transaction(function () use ($departement, $par) {
            $d = Departement::with('agence')->whereKey($departement->id)->lockForUpdate()->firstOrFail();
            if (! $d->archiver) {
                return;
            }
            if ($d->agence && $d->agence->archiver) {
                throw new RefusArchivage("Réactivation du département « {$d->nom} » refusée : son agence « {$d->agence->nom} » est archivée.");
            }

            $d->forceFill(['archiver' => 0])->save();
            $this->journal->consigner($d, 'departement', 'reactivation', ['archiver' => 1], ['archiver' => 0], null, $par);
        });
    }

    public function archiverService(Service $service, mixed $motif, ?User $par = null): void
    {
        $motif = self::exigerMotif($motif);

        DB::transaction(function () use ($service, $motif, $par) {
            $s = Service::whereKey($service->id)->lockForUpdate()->firstOrFail();
            if ($s->archiver) {
                return;
            }
            $comptes = User::where('service_id', $s->id)->whereNull('desactive_le')->count();
            if ($comptes > 0) {
                throw new RefusArchivage("Archivage du service « {$s->nom} » refusé : {$comptes} compte(s) actif(s) y sont rattachés. Réaffectez-les d’abord.");
            }

            $s->forceFill(['archiver' => 1])->save();
            $this->journal->consigner($s, 'service', 'archivage', ['archiver' => 0], ['archiver' => 1], $motif, $par);
        });
    }

    public function reactiverService(Service $service, ?User $par = null): void
    {
        DB::transaction(function () use ($service, $par) {
            $s = Service::with('departement')->whereKey($service->id)->lockForUpdate()->firstOrFail();
            if (! $s->archiver) {
                return;
            }
            if ($s->departement && $s->departement->archiver) {
                throw new RefusArchivage("Réactivation du service « {$s->nom} » refusée : son département « {$s->departement->nom} » est archivé.");
            }

            $s->forceFill(['archiver' => 0])->save();
            $this->journal->consigner($s, 'service', 'reactivation', ['archiver' => 1], ['archiver' => 0], null, $par);
        });
    }

    // ------------------------------------------------------------------
    // Articles, catégories, types
    // ------------------------------------------------------------------

    /**
     * Engagements d'un article (A-27).
     *
     * @return list<string> motifs de refus (vide si l'article n'est pas engagé)
     */
    public function engagementsArticle(Article $article): array
    {
        $motifs = [];

        $demandes = ArticleDemande::where('article_id', $article->id)
            ->whereHas('demande', fn ($q) => $q->where('archiver', 0)->whereNotIn('statut', Demande::STATUTS_APRES_LIVRAISON))
            ->distinct()->count('demande_id');
        if ($demandes > 0) {
            $motifs[] = "{$demandes} demande(s) en cours";
        }

        $commandes = ArticleCommande::where('article_id', $article->id)
            ->whereHas('commande', fn ($q) => $q->where('archiver', 0)->where('livraison', 0)->whereNotIn('statut', Commande::STATUTS_CLOTURES))
            ->distinct()->count('commande_id');
        if ($commandes > 0) {
            $motifs[] = "{$commandes} commande(s) ouverte(s)";
        }

        if (InventaireLigne::where('article_engage', $article->id)->exists()) {
            $motifs[] = 'un inventaire non validé';
        }

        return $motifs;
    }

    /**
     * Archive un article non engagé. Renvoie un avertissement si du stock
     * demeure (l'article reste comptabilisé dans le stock et les états).
     */
    public function archiverArticle(Article $article, mixed $motif, ?User $par = null): ?string
    {
        $motif = self::exigerMotif($motif);

        return DB::transaction(function () use ($article, $motif, $par) {
            $a = Article::whereKey($article->id)->lockForUpdate()->firstOrFail();
            if ($a->archiver) {
                return null;
            }
            $motifs = $this->engagementsArticle($a);
            if ($motifs !== []) {
                throw new RefusArchivage("Archivage de l’article « {$a->libelle} » refusé : il est engagé dans ".implode(', ', $motifs).'.');
            }

            // Archivage seul : aucune colonne de stock ni de coût n'est écrite.
            Article::whereKey($a->id)->update(['archiver' => 1]);
            $a->archiver = 1;
            $this->journal->consigner($a, 'article', 'archivage', ['archiver' => 0], ['archiver' => 1, 'stock_disponible' => (int) $a->stock_disponible], $motif, $par);

            return (int) $a->stock_disponible > 0
                ? "Attention : l’article « {$a->libelle} » a encore {$a->stock_disponible} unité(s) en stock. Il n’apparaît plus au catalogue des demandes, mais son stock reste comptabilisé dans les états."
                : null;
        });
    }

    public function archiverCategorie(Categorie $categorie, mixed $motif, ?User $par = null): void
    {
        $motif = self::exigerMotif($motif);

        DB::transaction(function () use ($categorie, $motif, $par) {
            $c = Categorie::whereKey($categorie->id)->lockForUpdate()->firstOrFail();
            if ($c->archiver) {
                return;
            }
            $actifs = Article::where('categorie_id', $c->id)->where('archiver', 0)->count();
            if ($actifs > 0) {
                throw new RefusArchivage("Archivage de la catégorie « {$c->libelle} » refusé : {$actifs} article(s) actif(s) y sont rattachés.");
            }

            $c->forceFill(['archiver' => 1])->save();
            $this->journal->consigner($c, 'categorie', 'archivage', ['archiver' => 0], ['archiver' => 1], $motif, $par);
        });
    }

    public function archiverTypeArticle(TypeArticle $type, mixed $motif, ?User $par = null): void
    {
        $motif = self::exigerMotif($motif);

        DB::transaction(function () use ($type, $motif, $par) {
            $t = TypeArticle::whereKey($type->id)->lockForUpdate()->firstOrFail();
            if ($t->archiver) {
                return;
            }
            $actifs = Article::where('type_article_id', $t->id)->where('archiver', 0)->count();
            if ($actifs > 0) {
                throw new RefusArchivage("Archivage du type d’article « {$t->libelle} » refusé : {$actifs} article(s) actif(s) y sont rattachés.");
            }

            $t->forceFill(['archiver' => 1])->save();
            $this->journal->consigner($t, 'type_article', 'archivage', ['archiver' => 0], ['archiver' => 1], $motif, $par);
        });
    }
}
