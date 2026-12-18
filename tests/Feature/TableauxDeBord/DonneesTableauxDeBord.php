<?php

namespace Tests\Feature\TableauxDeBord;

use App\Demandes\JournalDemandes;
use App\Models\Agence;
use App\Models\Article;
use App\Models\ArticleCommande;
use App\Models\Commande;
use App\Models\Demande;
use App\Models\Departement;
use App\Models\Fournisseur;
use App\Models\HistoriqueDemande;
use App\Models\User;
use Database\Seeders\RolesAndPermissionsSeeder;
use Illuminate\Testing\TestResponse;
use Tests\Support\EtatStockHistorique;

/**
 * Jeu de données des tests des tableaux de bord (base de test jetable
 * gestok_test). Le temps est figé au lundi 30/11/2026 à 10 h.
 */
trait DonneesTableauxDeBord
{
    protected Agence $agence;

    protected Agence $autreAgence;

    protected Agence $siege;

    protected Departement $departement;

    protected function preparerDonnees(): void
    {
        $this->travelTo('2026-11-30 10:00:00');
        $this->seed(RolesAndPermissionsSeeder::class);
        $this->agence = Agence::factory()->create(['nom' => 'Agence Koudougou']);
        $this->autreAgence = Agence::factory()->create(['nom' => 'Agence Kaya']);
        $this->siege = Agence::factory()->siege()->create(['nom' => 'Siège']);
        $this->departement = Departement::factory()->create(['nom' => 'Département Informatique', 'agence_id' => $this->siege->id]);
    }

    protected function compte(string|array $roles, array $attributs = [], ?Agence $agence = null): User
    {
        $u = User::factory()->create(array_merge(['agence_id' => ($agence ?? $this->agence)->id, 'bloque' => 0], $attributs));
        $u->assignRole($roles);

        return $u;
    }

    protected function superieurDe(Agence $agence, array $attributs = []): User
    {
        return $this->compte(['Superieur', 'Demandeur'], array_merge(['superieur' => 1], $attributs), $agence);
    }

    protected function demande(User $auteur, string $statut, array $attributs = []): Demande
    {
        $valide = fn (array $etapes) => in_array($statut, $etapes, true) ? 1 : 0;

        return Demande::factory()->create(array_merge([
            'user_id' => $auteur->id, 'statut' => $statut, 'date' => now()->toDateString(), 'archiver' => 0,
            'validation_superieur' => $valide(['En attente gestionnaire', 'En attente validation finale', 'En attente livraison', 'En attente réception demandeur', 'Livrée - Demande clôturée']),
            'validation_gestionnaire' => $valide(['En attente validation finale', 'En attente livraison', 'En attente réception demandeur', 'Livrée - Demande clôturée']),
            'validation_finale' => $valide(['En attente livraison', 'En attente réception demandeur', 'Livrée - Demande clôturée']),
        ], $attributs));
    }

    protected function evenement(Demande $d, string $action, string $quand, ?User $par = null, ?string $motif = null): HistoriqueDemande
    {
        return HistoriqueDemande::forceCreate(['demande_id' => $d->id, 'action' => $action, 'etape' => JournalDemandes::ETAPES[$action],
            'statut_avant' => null, 'statut_apres' => $d->statut, 'motif' => $motif, 'effectue_par' => $par?->id,
            'auteur' => $par ? trim($par->prenom.' '.$par->name) : null, 'created_at' => $quand]);
    }

    protected function commande(array $attributs = [], ?array $ligne = null): Commande
    {
        $c = Commande::forceCreate(array_merge(['numero_bon_commande' => 'BC-'.uniqid(), 'date' => now()->toDateString(), 'montant' => 1000,
            'fournisseur_id' => Fournisseur::factory()->create()->id, 'statut' => 'Prête pour validation', 'validation' => 0,
            'livraison' => 0, 'archiver' => 0], $attributs));

        if ($ligne !== null) {
            [$quantite, $prix, $restant] = $ligne;
            ArticleCommande::forceCreate(['commande_id' => $c->id, 'article_id' => EtatStockHistorique::fabrique(['stock_disponible' => 1000])->id, 'quantite' => $quantite,
                'prix_unitaire' => $prix, 'quantite_livree' => $quantite - $restant, 'quantite_restante' => $restant, 'archiver' => 0]);
        }

        return $c;
    }

    protected function tableau(User $u, array $parametres = []): TestResponse
    {
        return $this->actingAs($u)->get(route('dashboard', $parametres));
    }

    /** Données transmises à la vue de l'espace actif. */
    protected function donnees(User $u, array $parametres = []): array
    {
        return $this->tableau($u, $parametres)->assertOk()->original->getData()['d'];
    }
}
