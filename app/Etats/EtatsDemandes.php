<?php

namespace App\Etats;

use App\Demandes\JournalDemandes;
use App\Models\Demande;
use App\Models\HistoriqueDemande;
use App\Models\MouvementStock;
use App\Stock\OrigineMouvement;
use Carbon\Carbon;

/**
 * Données des états « demandes par agence » et « demandes par département »,
 * communes au PDF et à l'export Excel.
 *
 * Périmètre (inchangé) : demandes non archivées, « Livrée - Demande
 * clôturée », dont la date est dans la période, filtre d'entité optionnel.
 *
 * Valorisation : VALEUR = quantité LIVRÉE × CMUP applicable au moment de la
 * livraison. La quantité livrée et le CMUP sont lus sur le mouvement de sortie
 * tracé de la demande (origine DEMANDE) ; pour une livraison antérieure à la
 * traçabilité des origines, la quantité livrée est la quantité accordée (à
 * défaut demandée, règle de livraison existante) et le CMUP celui de la date
 * de livraison.
 */
final class EtatsDemandes
{
    public const ENTITES = [
        'agence' => ['relation' => 'agence', 'colonne' => 'agence_id', 'libelle' => 'AGENCE', 'sans' => 'Sans agence', 'total' => 'TOTAL DES DEMANDES'],
        'departement' => ['relation' => 'departement', 'colonne' => 'departement_id', 'libelle' => 'DÉPARTEMENT', 'sans' => 'Sans département', 'total' => 'TOTAL DES DEMANDES DU'],
    ];

    public static function requete(string $entite, array $c)
    {
        $e = self::ENTITES[$entite];

        return Demande::with(['user.'.$e['relation'], 'articles.article.categorie'])
            ->where('archiver', 0)
            ->where('statut', 'Livrée - Demande clôturée')
            ->whereBetween('date', [$c['date_debut'], $c['date_fin']])
            ->when(! empty($c[$e['colonne']]), fn ($q) => $q->whereHas('user', fn ($u) => $u->where($e['colonne'], $c[$e['colonne']])));
    }

    /**
     * @return array{libelle: string, groupes: list<array{nom: string, categories: array, totaux: array}>, totaux: array, lacunes: array}
     */
    public static function etat(string $entite, array $c): array
    {
        $e = self::ENTITES[$entite];
        $demandes = self::requete($entite, $c)->get();

        $articles = $demandes->flatMap(fn ($d) => $d->articles->pluck('article'))->filter()->unique('id')->values();
        $valorisation = Valorisation::pour($articles);
        $sorties = MouvementStock::where('source_type', OrigineMouvement::DEMANDE)
            ->whereIn('source_id', $demandes->pluck('id'))
            ->where('type', 'SORTIE')
            ->orderBy('id')
            ->get()
            ->groupBy(fn ($m) => $m->source_id.'-'.$m->article_id)
            ->map->values()->map->all()->all();

        // Instant de livraison journalisé (anciennes livraisons sans sortie rattachée).
        $instants = HistoriqueDemande::whereIn('demande_id', $demandes->pluck('id'))
            ->where('action', JournalDemandes::LIVRAISON)
            ->selectRaw('demande_id, MAX(created_at) as instant')
            ->groupBy('demande_id')
            ->pluck('instant', 'demande_id');

        $parEntite = [];
        foreach ($demandes as $demande) {
            $nom = $demande->user?->{$e['relation']}?->nom ?: $e['sans'];
            // Une sortie par ligne livrée, créées dans l'ordre des lignes : la
            // n-ième sortie d'un article revient à sa n-ième ligne (jamais deux fois).
            foreach ($demande->articles->sortBy('id') as $ligne) {
                if (! $ligne->article) {
                    continue;
                }
                $cle = $demande->id.'-'.$ligne->article_id;
                $quantiteALivrer = (int) ($ligne->quantite_accordee ?? $ligne->quantite);
                $mouvement = $quantiteALivrer > 0 && ! empty($sorties[$cle]) ? array_shift($sorties[$cle]) : null;
                [$livree, $cmup, $valeur, $causes] = self::valoriser($demande, $ligne, $mouvement, $valorisation, $instants[$demande->id] ?? null);
                $parEntite[$nom][] = [
                    'date' => Carbon::parse($demande->date)->toDateString(),
                    'numero' => $demande->numero,
                    'article_id' => (int) $ligne->article_id,
                    'article' => $ligne->article->libelle,
                    'categorie' => $ligne->article->categorie->libelle ?? null,
                    'utilisateur' => trim(($demande->user->prenom ?? '').' '.($demande->user->name ?? '')),
                    'demande' => (int) $ligne->quantite,
                    'accorde' => $ligne->quantite_accordee === null ? null : (int) $ligne->quantite_accordee,
                    'livre' => $livree,
                    'cmp' => Valorisation::cmupPresente($cmup),
                    'valeur' => $valeur,
                    'causes' => $causes,
                ];
            }
        }

        $noms = array_keys($parEntite);
        usort($noms, fn ($a, $b) => ($a === $e['sans']) <=> ($b === $e['sans']) ?: Classement::comparer($a, $b));

        $groupes = [];
        $toutes = [];
        foreach ($noms as $nom) {
            $p = Presentation::parCategorie($parEntite[$nom], ['valeur'], ['date', 'numero']);
            $groupes[] = ['nom' => $nom, 'categories' => $p['groupes'], 'totaux' => $p['totaux']];
            array_push($toutes, ...$parEntite[$nom]);
        }

        return [
            'libelle' => $e['libelle'],
            'libelleTotal' => $e['total'],
            'groupes' => $groupes,
            'totaux' => Presentation::totaux($toutes, ['valeur']),
            // Limites propres aux lignes affichées (R-04).
            'lacunes' => Presentation::lacunes($toutes),
        ];
    }

    /**
     * Ligne livrée : quantité, CMUP, valeur et causes de limite.
     * - sortie rattachée : quantité de la sortie, CMUP juste avant elle, valeur
     *   de la sortie (variation de la valeur du stock, comme l'état des sorties) ;
     * - livraison ancienne sans sortie rattachée : quantité accordée (à défaut
     *   demandée, règle de livraison), CMUP à l'instant de livraison journalisé ;
     *   sans horodatage, CMUP de fin de journée, signalé si une entrée a eu lieu
     *   le même jour (ordre inconnu).
     *
     * @return array{0: int, 1: ?float, 2: ?float, 3: list<string>}
     */
    private static function valoriser(Demande $demande, $ligne, ?MouvementStock $mouvement, Valorisation $valorisation, ?string $instant): array
    {
        if ($mouvement !== null) {
            $valeur = $valorisation->valeurMouvement($mouvement->id);

            return [(int) $mouvement->quantite, $valorisation->cmupAvant($mouvement->id), $valeur,
                $valeur === null ? array_values(array_filter([$valorisation->causeAvant($mouvement->id)])) : []];
        }

        $quantite = (int) ($ligne->quantite_accordee ?? $ligne->quantite);
        $articleId = (int) $ligne->article_id;
        $causes = [];
        if ($instant !== null) {
            $etat = $valorisation->etatAuMoment($articleId, Carbon::parse($instant));
        } else {
            $date = Carbon::parse($demande->date_livraison ?? $demande->date)->toDateString();
            $etat = $valorisation->etatA($articleId, $date);
            if ($quantite > 0 && $valorisation->entreeLeJour($articleId, $date)) {
                $causes[] = Valorisation::LIVRAISON_MEME_JOUR;
            }
        }
        $valeur = Valorisation::valeur($quantite, $etat['cmup']);
        if ($valeur === null && $etat['cause'] !== null) {
            $causes[] = $etat['cause'];
        }

        return [$quantite, $etat['cmup'], $valeur, $causes];
    }
}
