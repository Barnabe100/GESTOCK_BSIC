<?php

namespace Tests\Feature\Inventaire;

use App\Models\Article;
use App\Models\Inventaire;
use App\Models\InventaireLigne;
use App\Models\MouvementStock;
use App\Models\User;
use Database\Seeders\RolesAndPermissionsSeeder;
use Tests\Support\EtatStockHistorique;

/** Outils communs des tests du module Inventaire (base de test isolée). */
trait OutilsInventaire
{
    protected User $controleur;
    protected User $validateur;
    protected User $gestionnaire;
    protected User $consultant;
    protected User $superAdmin;

    protected function preparerInventaire(): void
    {
        $this->seed(RolesAndPermissionsSeeder::class);
        $this->controleur = $this->compte(['ControleurStock']);
        $this->validateur = $this->compte(['ValidateurInventaire']);
        $this->gestionnaire = $this->compte(['Gestionnaire']);
        $this->consultant = $this->compte(['Consultant']);
        $this->superAdmin = $this->compte(['SuperAdmin']);
    }

    protected function compte(array $roles): User
    {
        $u = User::factory()->create();
        $u->assignRole($roles);

        return $u;
    }

    /** Article cohérent : stock initial = stock disponible (aucun mouvement). */
    protected function article(string $libelle, int $stock = 10, ?float $prix = 100, bool $archive = false): Article
    {
        return EtatStockHistorique::fabrique([
            'libelle' => $libelle,
            'prix_unitaire' => $prix,
            'stock_initial' => $stock,
            'stock_disponible' => $stock,
            'archiver' => $archive ? 1 : 0,
        ]);
    }

    /** Entrée de stock écrite comme une réception (registre et projection ensemble). */
    protected function entree(Article $a, int $q, ?float $prix, ?string $date = null): MouvementStock
    {
        $m = EtatStockHistorique::mouvement(['article_id' => $a->id, 'type' => 'ENTREE', 'quantite' => $q, 'prix_unitaire' => $prix,
            'motif' => 'Réception', 'date_mouvement' => $date ?? now()->toDateString()]);
        EtatStockHistorique::deplacerDisponible($a->id, $q);

        return $m;
    }

    /** Sortie écrite comme une livraison (registre et projection ensemble). */
    protected function sortie(Article $a, int $q, ?string $date = null): MouvementStock
    {
        $m = EtatStockHistorique::mouvement(['article_id' => $a->id, 'type' => 'SORTIE', 'quantite' => $q,
            'motif' => 'Livraison', 'date_mouvement' => $date ?? now()->toDateString()]);
        EtatStockHistorique::deplacerDisponible($a->id, -$q);

        return $m;
    }

    protected function creer(string $type = Inventaire::TYPE_PARTIEL, array $articles = [], ?User $par = null, array $autres = []): Inventaire
    {
        $this->actingAs($par ?? $this->controleur)->from('/inventaires/creer')->post(route('inventaires.store'), $autres + [
            'type' => $type,
            'date_debut' => now()->toDateString(),
            'date_fin' => now()->toDateString(),
            'articles' => array_map(fn ($a) => $a instanceof Article ? $a->id : $a, $articles),
        ]);

        return Inventaire::latest('id')->firstOrFail();
    }

    protected function demarrer(Inventaire $i, ?User $par = null): void
    {
        $this->actingAs($par ?? $this->controleur)->from('/x')->put(route('inventaires.demarrer', $i))->assertSessionHas('success');
    }

    protected function ligne(Inventaire $i, Article $a): InventaireLigne
    {
        return InventaireLigne::where('inventaire_id', $i->id)->where('article_id', $a->id)->firstOrFail();
    }

    /** Saisie de comptage : [article_id => quantité|array de champs]. */
    protected function compter(Inventaire $i, array $saisies, ?User $par = null)
    {
        $donnees = [];
        foreach ($saisies as $articleId => $valeur) {
            $ligne = InventaireLigne::where('inventaire_id', $i->id)->where('article_id', $articleId)->firstOrFail();
            $donnees[$ligne->id] = is_array($valeur) ? $valeur : ['quantite' => (string) $valeur];
        }

        return $this->actingAs($par ?? $this->controleur)->from('/x')->post(route('inventaires.comptage.enregistrer', $i), ['saisies' => $donnees]);
    }

    /**
     * C-A : motive (comme le contrôleur) chaque écart non nul encore sans motif
     * valable, avant une soumission ordinaire.
     */
    protected function motiver(Inventaire $i, ?User $par = null, string $motif = 'Écart constaté au comptage'): void
    {
        $saisies = [];
        foreach (InventaireLigne::where('inventaire_id', $i->id)->get() as $l) {
            if ($l->estComptee() && (int) $l->ecart !== 0 && ! \App\Inventaires\AnalyseInventaire::motifValable($l->motif_ecart)) {
                $saisies[$l->id] = ['quantite' => '', 'motif_ecart' => $motif];
            }
        }
        if ($saisies !== []) {
            $this->actingAs($par ?? $this->controleur)->from('/x')->post(route('inventaires.comptage.enregistrer', $i), ['saisies' => $saisies])->assertSessionHas('success');
        }
    }

    /** Soumission ; $motiver = false pour vérifier le refus d'écarts sans motif. */
    protected function soumettre(Inventaire $i, ?User $par = null, bool $motiver = true)
    {
        if ($motiver && $i->fresh()->statut === Inventaire::EN_COMPTAGE) {
            $this->motiver($i, $par);
        }

        return $this->actingAs($par ?? $this->controleur)->from('/x')->put(route('inventaires.soumettre', $i));
    }

    protected function valider(Inventaire $i, ?User $par = null)
    {
        return $this->actingAs($par ?? $this->validateur)->from('/x')->put(route('inventaires.valider', $i));
    }

    /** Inventaire partiel compté puis soumis : [Article, quantité]. */
    protected function inventaireSoumis(array $comptages): Inventaire
    {
        $i = $this->creer(Inventaire::TYPE_PARTIEL, array_map(fn ($c) => $c[0], $comptages));
        $this->demarrer($i);
        $this->compter($i, collect($comptages)->mapWithKeys(fn ($c) => [$c[0]->id => $c[1]])->all())->assertSessionHas('success');
        $this->soumettre($i)->assertSessionHas('success');

        return $i->fresh();
    }

    protected function registre(Article $a): int
    {
        return app(\App\Inventaires\LectureStock::class)->etat($a->fresh())['registre'];
    }
}
