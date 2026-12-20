<?php

namespace Tests\Feature\LotG;

use App\Models\Agence;
use App\Models\Article;
use App\Models\Categorie;
use App\Models\Commande;
use App\Models\Demande;
use App\Models\Departement;
use App\Models\Fournisseur;
use App\Models\Service;
use App\Models\TypeArticle;
use App\Models\User;
use Database\Seeders\RolesAndPermissionsSeeder;
use DOMDocument;
use DOMXPath;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * Lot G, axes 2 et 3 : disposition des formulaires et des pages de détail
 * (aucune ligne de grille incomplète), boutons regroupés et homogènes.
 */
class LotGFormulairesTest extends TestCase
{
    use RefreshDatabase;

    private User $superAdmin;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed(RolesAndPermissionsSeeder::class);
        $this->superAdmin = User::factory()->create(['agence_id' => Agence::factory()->create()->id]);
        $this->superAdmin->assignRole(['Demandeur', 'Gestionnaire', 'Admin', 'SuperAdmin']);
    }

    /** Pages create / edit / show des modules (avec l'utilisateur qui y a accès). */
    private function pages(): array
    {
        $agence = Agence::factory()->create();
        $dep = Departement::factory()->create(['agence_id' => $agence->id]);
        $srv = Service::factory()->create(['departement_id' => $dep->id]);
        $cat = Categorie::factory()->create();
        $type = TypeArticle::factory()->create(['code' => 'ARTIMP']);
        $four = Fournisseur::factory()->create();
        $article = Article::factory()->create(['categorie_id' => $cat->id, 'type_article_id' => $type->id]);
        $commande = Commande::forceCreate(['numero_bon_commande' => 'BC-G1', 'date' => '2026-12-01', 'montant' => 0, 'fournisseur_id' => $four->id,
            'statut' => 'En préparation', 'validation' => 0, 'livraison' => 0, 'archiver' => 0]);
        $demande = Demande::factory()->create(['user_id' => $this->superAdmin->id, 'statut' => 'En préparation']);
        $autre = User::factory()->create(['agence_id' => $agence->id]);
        $autre->assignRole('Demandeur');

        return [
            route('agences.create'), route('agences.edit', $agence->id), route('agences.show', $agence->id),
            route('departements.create'), route('departements.edit', $dep->id), route('departements.show', $dep->id),
            route('services.create'), route('services.edit', $srv->id), route('services.show', $srv->id),
            route('categories.create'), route('categories.edit', $cat->id), route('categories.show', $cat->id),
            route('type-articles.create'), route('type-articles.edit', $type->id), route('type-articles.show', $type->id),
            route('fournisseurs.create'), route('fournisseurs.edit', $four->id), route('fournisseurs.show', $four->id),
            route('articles.create'), route('articles.edit', $article->id), route('articles.show', $article->id),
            route('commandes.create'), route('commandes.edit', $commande), route('commandes.show', $commande),
            route('demandes.create'), route('demandes.edit', $demande), route('demandes.show', $demande),
            route('users.create'), route('users.edit', $autre), route('users.show', $autre),
            route('interims.index'), route('etats.index'),
        ];
    }

    private function dom(string $html): DOMXPath
    {
        $d = new DOMDocument();
        libxml_use_internal_errors(true);
        $d->loadHTML('<?xml encoding="utf-8"?>'.$html);
        libxml_clear_errors();

        return new DOMXPath($d);
    }

    private static function largeur(string $classes): ?int
    {
        if (preg_match('/\bcol-(?:md|lg|sm)-(\d+)\b/', $classes, $m)) {
            return (int) $m[1];
        }

        return preg_match('/\bcol-12\b/', $classes) ? 12 : null;
    }

    public function test_aucune_ligne_de_grille_incomplete_sur_les_formulaires_et_les_fiches(): void
    {
        foreach ($this->pages() as $url) {
            $html = $this->actingAs($this->superAdmin)->get($url)->assertOk()->getContent();
            $x = $this->dom($html);
            foreach ($x->query('//div[contains(concat(" ", normalize-space(@class), " "), " row ")]') as $row) {
                $largeurs = [];
                foreach ($row->childNodes as $enfant) {
                    if ($enfant->nodeType === XML_ELEMENT_NODE && ($l = self::largeur((string) $enfant->getAttribute('class'))) !== null) {
                        $largeurs[] = $l;
                    }
                }
                if ($largeurs === []) {
                    continue;
                }
                $this->assertSame(0, array_sum($largeurs) % 12, "$url : ligne de colonnes ".json_encode($largeurs).' incomplète');
            }
        }
    }

    public function test_boutons_regroupes_action_principale_puis_retour(): void
    {
        foreach ($this->pages() as $url) {
            if (str_contains($url, 'interims') || str_contains($url, '/etats')) {
                continue;
            }
            $html = $this->actingAs($this->superAdmin)->get($url)->assertOk()->getContent();
            $x = $this->dom($html);
            $zones = $x->query('//div[contains(concat(" ", normalize-space(@class), " "), " zone-actions ")]');
            $this->assertGreaterThan(0, $zones->length, "$url : zone d'actions absente");
            // Le style commun est déclaré (hauteur, largeur, espacement, mobile).
            $this->assertStringContainsString('.zone-actions .btn { min-height: 2.5rem;', $html, $url);
            // Aucune zone d'actions n'écarte ses boutons aux deux extrémités.
            foreach ($zones as $z) {
                $this->assertStringNotContainsString('justify-content-between', (string) $z->getAttribute('class'), $url);
            }
            // Formulaires et fiches simples : bouton principal, puis Retour juste à côté (dernier bouton).
            if (preg_match('#/(create|edit)$#', parse_url($url, PHP_URL_PATH)) || preg_match('#/(agences|departements|services|categories|type-articles|fournisseurs|articles)/\d+$#', $url)) {
                $boutons = [];
                foreach ($zones->item(0)->childNodes as $n) {
                    if ($n->nodeType === XML_ELEMENT_NODE && str_contains((string) $n->getAttribute('class'), 'btn')) {
                        $boutons[] = [(string) $n->getAttribute('class'), trim($n->textContent)];
                    }
                }
                $this->assertGreaterThanOrEqual(1, count($boutons), $url);
                $this->assertStringContainsString('btn-secondary', end($boutons)[0], "$url : Retour en dernier");
                $this->assertSame('Retour', end($boutons)[1], $url);
                if (count($boutons) > 1) {
                    $this->assertMatchesRegularExpression('/btn-(success|warning|primary)/', $boutons[0][0], "$url : action principale en premier");
                }
            }
        }
    }

    public function test_formulaire_de_service_disposition_de_reference(): void
    {
        $dep = Departement::factory()->create(['agence_id' => Agence::factory()->create()->id]);
        $srv = Service::factory()->create(['departement_id' => $dep->id, 'nom' => 'Logistique', 'localisation' => 'Bâtiment B']);
        foreach ([route('services.create'), route('services.edit', $srv->id)] as $url) {
            $html = $this->actingAs($this->superAdmin)->get($url)->assertOk()->getContent();
            // Refonte des formulaires : même disposition (Nom et Localisation sur
            // une ligne, Département sur toute la largeur), libellés reliés à
            // leur champ, marque des champs obligatoires.
            $this->assertMatchesRegularExpression(
                '#<div class="row">\s*<div class="col-md-6 mb-3 champ-formulaire"[^>]*>\s*<label for="nom" class="form-label">\s*Nom\s*<span class="marque-requis".*?<div class="col-md-6 mb-3 champ-formulaire"[^>]*>\s*<label for="localisation" class="form-label">\s*Localisation\s*</label>.*?<div class="row">\s*<div class="col-12 mb-3 champ-formulaire"[^>]*>\s*<label for="departement_id" class="form-label">\s*Département de rattachement\s*<span class="marque-requis"#s',
                $html, $url);
            $this->assertMatchesRegularExpression('#<div class="zone-actions mt-2">\s*<button type="submit" class="btn btn-success">\s*<i class="fas fa-save"></i> Enregistrer\s*</button>\s*<a href="[^"]*/services" class="btn btn-secondary">#s', $html, $url);
        }
        $html = $this->actingAs($this->superAdmin)->get(route('services.show', $srv->id))->getContent();
        $this->assertMatchesRegularExpression('#col-md-6 mb-3">\s*<label class="form-label fw-bold mb-1">Nom</label>.*?col-md-6 mb-3">\s*<label class="form-label fw-bold mb-1">Localisation</label>.*?col-md-12 mb-3">\s*<label class="form-label fw-bold mb-1">Département</label>#s', $html);
        $this->assertMatchesRegularExpression('#<div class="zone-actions mt-2">\s*<a href="[^"]*/services/'.$srv->id.'/edit" class="btn btn-warning">.*?</a>\s*<a href="[^"]*/services" class="btn btn-secondary">#s', $html);
    }

    public function test_actions_inchangees_et_fiches_en_lecture_seule(): void
    {
        $dep = Departement::factory()->create(['agence_id' => Agence::factory()->create()->id]);
        $srv = Service::factory()->create(['departement_id' => $dep->id]);
        // Les formulaires pointent toujours vers les mêmes routes.
        $this->actingAs($this->superAdmin)->get(route('services.edit', $srv->id))
            ->assertSee('action="'.route('services.update', $srv->id).'"', false)->assertSee('name="_method" value="PUT"', false);
        $this->actingAs($this->superAdmin)->get(route('services.create'))->assertSee('action="'.route('services.store').'"', false);
        // Une fiche reste en lecture seule : aucun champ de saisie dans son contenu.
        $html = $this->actingAs($this->superAdmin)->get(route('services.show', $srv->id))->getContent();
        // Contenu de la fiche seulement (la visionneuse PDF commune du gabarit suit).
        $debut = strpos($html, 'card-body');
        $corps = substr($html, $debut, strpos($html, 'zone-actions mt-2', $debut) - $debut);
        $this->assertDoesNotMatchRegularExpression('#<(input|textarea|select)\b#', $corps);
        // Droits inchangés : un demandeur n'accède pas aux formulaires du référentiel.
        $demandeur = User::factory()->create();
        $demandeur->assignRole('Demandeur');
        foreach (['services.create', 'fournisseurs.create', 'categories.create', 'agences.create'] as $route) {
            $this->actingAs($demandeur)->get(route($route))->assertForbidden();
        }
    }

    public function test_filtres_des_etats_dates_sur_une_meme_ligne(): void
    {
        $html = $this->actingAs($this->superAdmin)->get(route('etats.index'))->assertOk()->getContent();
        $this->assertGreaterThanOrEqual(5, preg_match_all('#<div class="row">\s*<div class="col-sm-6 mb-3">\s*<label class="form-label">Date début</label>.*?<div class="col-sm-6 mb-3">\s*<label class="form-label">Date fin</label>#s', $html));
    }
}
