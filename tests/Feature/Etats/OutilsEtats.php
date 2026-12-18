<?php

namespace Tests\Feature\Etats;

use App\Models\Agence;
use App\Models\Article;
use App\Models\ArticleDemande;
use App\Models\Categorie;
use App\Models\Demande;
use App\Models\Departement;
use App\Models\MouvementStock;
use App\Models\User;
use App\Stock\OrigineMouvement;
use Database\Seeders\RolesAndPermissionsSeeder;
use Illuminate\Support\Facades\View;
use PhpOffice\PhpSpreadsheet\IOFactory;
use PhpOffice\PhpSpreadsheet\Worksheet\Worksheet;
use Tests\Support\EtatStockHistorique;

/**
 * Outils communs des tests d'états (base gestok_test uniquement, données
 * fictives) : articles, mouvements, demandes livrées, lecture des PDF
 * (pdftotext) et des fichiers Excel (PhpSpreadsheet).
 */
trait OutilsEtats
{
    protected User $gestionnaire;

    protected function preparerEtats(): void
    {
        $this->seed(RolesAndPermissionsSeeder::class);
        $this->gestionnaire = User::factory()->create();
        $this->gestionnaire->assignRole('Gestionnaire');
    }

    protected function categorie(string $libelle): Categorie
    {
        return Categorie::firstWhere('libelle', $libelle) ?? Categorie::factory()->create(['libelle' => $libelle]);
    }

    protected function article(string $libelle, ?float $prix = null, int $stockInitial = 0, string $categorie = 'Fournitures', string $creeLe = '2025-12-01 08:00:00'): Article
    {
        $a = EtatStockHistorique::fabrique([
            'libelle' => $libelle,
            'prix_unitaire' => $prix,
            'stock_initial' => $stockInitial,
            'stock_disponible' => $stockInitial,
            'categorie_id' => $this->categorie($categorie)->id,
        ]);
        $a->forceFill(['created_at' => $creeLe, 'updated_at' => $creeLe])->saveQuietly();

        return $a->fresh();
    }

    protected function entree(Article $a, int $quantite, ?float $prix, string $date): MouvementStock
    {
        return EtatStockHistorique::mouvement(['article_id' => $a->id, 'type' => 'ENTREE', 'quantite' => $quantite,
            'prix_unitaire' => $prix, 'motif' => 'Réception', 'date_mouvement' => $date]);
    }

    protected function sortie(Article $a, int $quantite, string $date, ?Demande $demande = null): MouvementStock
    {
        return EtatStockHistorique::mouvement(['article_id' => $a->id, 'type' => 'SORTIE', 'quantite' => $quantite,
            'motif' => 'Livraison', 'date_mouvement' => $date] + ($demande ? [
                'source_type' => OrigineMouvement::DEMANDE, 'source_id' => $demande->id, 'reference_source' => $demande->numero,
            ] : []));
    }

    /** Demandeur rattaché à une agence et un département donnés (créés au besoin). */
    protected function demandeur(string $agence, string $departement = 'Département A'): User
    {
        $ag = Agence::firstWhere('nom', $agence) ?? Agence::factory()->create(['nom' => $agence]);
        $dep = Departement::firstWhere('nom', $departement) ?? Departement::factory()->create(['nom' => $departement, 'agence_id' => $ag->id]);
        $u = User::factory()->create(['agence_id' => $ag->id, 'departement_id' => $dep->id]);
        $u->assignRole('Demandeur');

        return $u;
    }

    /**
     * Demande livrée et clôturée ; $lignes : [[article, demandé, accordé]].
     * $tracer : crée les sorties d'origine DEMANDE (une par ligne, comme la livraison).
     */
    protected function demandeLivree(User $u, string $date, array $lignes, bool $tracer = true): Demande
    {
        $d = Demande::factory()->create(['user_id' => $u->id, 'date' => $date, 'statut' => 'Livrée - Demande clôturée',
            'livraison' => 1, 'date_livraison' => $date.' 10:00:00', 'validation_finale' => 1]);
        foreach ($lignes as [$article, $demande, $accorde]) {
            ArticleDemande::factory()->create(['demande_id' => $d->id, 'article_id' => $article->id, 'quantite' => $demande, 'quantite_accordee' => $accorde]);
        }
        if ($tracer) {
            foreach ($lignes as [$article, $demande, $accorde]) {
                if (($accorde ?? $demande) > 0) {
                    $this->sortie($article, $accorde ?? $demande, $date, $d);
                }
            }
        }

        return $d->fresh();
    }

    /** Texte d'un PDF d'état (pdftotext -layout). */
    protected function textePdf(string $route, array $parametres = []): string
    {
        if (! trim((string) shell_exec('command -v pdftotext'))) {
            $this->markTestSkipped('pdftotext indisponible.');
        }
        $reponse = $this->actingAs($this->gestionnaire)->get(route($route, $parametres));
        $reponse->assertOk();
        $this->assertSame('application/pdf', $reponse->headers->get('content-type'));
        $fichier = tempnam(sys_get_temp_dir(), 'etat');
        file_put_contents($fichier, $reponse->getContent());
        $texte = (string) shell_exec('pdftotext -layout '.escapeshellarg($fichier).' - 2>/dev/null');
        unlink($fichier);

        return $texte;
    }

    /** Feuille Excel d'un état téléchargé (routes Excel de stock en POST, comme le formulaire). */
    protected function feuille(string $route, array $parametres = []): Worksheet
    {
        $reponse = in_array('POST', app('router')->getRoutes()->getByName($route)->methods(), true)
            ? $this->actingAs($this->gestionnaire)->post(route($route), $parametres)
            : $this->actingAs($this->gestionnaire)->get(route($route, $parametres));
        $reponse->assertOk();

        return IOFactory::load($reponse->baseResponse->getFile()->getPathname())->getActiveSheet();
    }

    /** Variables transmises à une vue PDF lors de la génération. */
    protected function donneesVue(string $route, string $vue, array $parametres = []): array
    {
        $donnees = null;
        View::composer($vue, function ($v) use (&$donnees) {
            $donnees = $v->getData();
        });
        $reponse = $this->actingAs($this->gestionnaire)->get(route($route, $parametres));
        $this->assertSame('application/pdf', $reponse->headers->get('content-type'));

        return $donnees;
    }

    /** Lignes de la feuille à partir de la ligne 5 : valeurs calculées (formatées si $formate). */
    protected function lignesFeuille(Worksheet $f, bool $formate = false): array
    {
        $lignes = [];
        foreach ($f->getRowIterator(5) as $row) {
            $valeurs = [];
            foreach ($row->getCellIterator() as $cellule) {
                $valeurs[] = $formate ? $cellule->getFormattedValue() : $cellule->getValue();
            }
            $lignes[$row->getRowIndex()] = $valeurs;
        }

        return $lignes;
    }
}
