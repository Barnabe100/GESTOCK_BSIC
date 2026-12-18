<?php

namespace App\Stock\Registre;

use App\Inventaires\PlancherComptage;
use Carbon\Carbon;
use Illuminate\Database\Connection;
use Illuminate\Support\Facades\DB;

/**
 * H3 (D-02), correctifs R1 et R2 : lecture À JOUR et SANS AUCUN VERROU des
 * planchers chronologiques d'un article (dernier mouvement, dernier comptage
 * d'inventaire), sous le verrou de l'article pris par RegistreStock.
 *
 * Pourquoi sans verrou : une lecture verrouillante (LOCK IN SHARE MODE) prise
 * APRÈS le verrou de l'article
 * - sur inventaire_lignes et inventaires, inverse l'ordre des opérations
 *   d'inventaire (inventaire → lignes → articles) : interblocage avec la
 *   saisie et la validation (R1) ;
 * - sur mouvement_stocks, pose des verrous d'intervalle (next-key) que deux
 *   opérations sur deux articles voisins dans l'index partagent avant
 *   d'insérer chacune dans cet intervalle : interblocage (R2).
 *
 * Pourquoi la lecture est à jour : en lecture répétable, une lecture
 * ordinaire de la transaction voit son image de lecture, souvent figée AVANT
 * l'attente du verrou de l'article. La lecture est donc faite par une
 * connexion distincte, en validation automatique (hors de toute
 * transaction) : chaque requête y voit tout ce qui est validé à son
 * exécution. Elle est faite APRÈS le verrou de l'article ; or toute écriture
 * qui déplace un plancher de cet article le tient aussi :
 * - un mouvement n'est créé que par RegistreStock, sous ce verrou (H2c, H2d) ;
 * - un comptage (compte_le) n'est écrit que par la saisie, après avoir
 *   verrouillé l'article (GestionInventaires::saisir) ;
 * - les mouvements sont immuables (H2e) ; une ligne comptée n'est jamais
 *   supprimée ; seul l'abandon d'un inventaire, terminal, retire des
 *   comptages du plancher (il ne peut que l'abaisser).
 * Une écriture validée avant l'obtention du verrou est donc visible (le
 * moteur rend une validation visible avant de relâcher ses verrous) ; aucune
 * ne peut l'être ensuite tant que la transaction de l'appelant détient le
 * verrou. Le plancher lu est exact jusqu'à l'écriture du mouvement.
 *
 * La lecture de la transaction de l'appelant (sans verrou) est jointe : elle
 * apporte ses propres écritures non validées (plusieurs lignes d'un même
 * article dans une opération). Elle ne peut qu'ajouter des faits réels ; au
 * pire, un comptage d'un inventaire abandonné pendant l'opération, ce qui
 * rend le contrôle plus strict, jamais plus permissif.
 */
final class LectureChronologie
{
    /** Suffixe du nom de la connexion de lecture à jour (même configuration). */
    public const SUFFIXE_CONNEXION = '__lecture_a_jour';

    public function __construct(private readonly Connection $transaction)
    {
    }

    /** Jour (AAAA-MM-JJ) du dernier mouvement daté de l'article, ou null. */
    public function dernierMouvement(int $articleId): ?string
    {
        $jours = array_filter(array_map(
            fn (Connection $c) => $c->table('mouvement_stocks')->useWritePdo()
                ->where('article_id', $articleId)->whereNotNull('date_mouvement')
                ->max('date_mouvement'),
            [$this->connexionAJour(), $this->transaction]
        ), fn ($d) => $d !== null);

        return $jours === [] ? null : max(array_map(fn ($d) => Carbon::parse($d, config('app.timezone'))->toDateString(), $jours));
    }

    /** Jour (AAAA-MM-JJ) du dernier comptage de l'article dans un inventaire non abandonné, ou null. */
    public function dernierComptage(int $articleId): ?string
    {
        $plancher = app(PlancherComptage::class);
        $jours = array_filter([
            $plancher->planchers([$articleId], $this->connexionAJour())[$articleId] ?? null,
            $plancher->planchers([$articleId], $this->transaction)[$articleId] ?? null,
        ]);

        return $jours === [] ? null : max($jours);
    }

    /**
     * Connexion distincte, même base et même configuration que celle de la
     * transaction, toujours en validation automatique (jamais de transaction).
     */
    private function connexionAJour(): Connection
    {
        $nom = $this->transaction->getName().self::SUFFIXE_CONNEXION;
        if (! config()->has("database.connections.{$nom}")) {
            config(["database.connections.{$nom}" => config('database.connections.'.$this->transaction->getName())]);
        }
        $connexion = DB::connection($nom);
        if ($connexion->transactionLevel() !== 0) {
            throw new UsageRegistreInvalide('La connexion de lecture à jour ne doit jamais ouvrir de transaction.');
        }

        return $connexion;
    }
}
