<?php

namespace Tests\Feature\Finalisation2026;

use App\Commandes\JournalCommandes;
use App\Demandes\JournalDemandes;
use App\Models\ArticleCommande;
use App\Models\ArticleDemande;
use App\Models\Commande;
use App\Models\Demande;
use App\Models\Fournisseur;
use App\Models\Inventaire;
use App\Models\User;
use App\Notifications\EvenementGestok;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use RuntimeException;
use Tests\Feature\Inventaire\OutilsInventaire;
use Tests\Support\EtatStockHistorique;
use Tests\TestCase;

/**
 * Lot L2 (A-30, M-06) : notifications internes et relances.
 *
 * - destinataires : comptes actifs détenant la capacité de l'étape suivante,
 *   jamais l'auteur, jamais le Consultant ; A1 (réception : Gestionnaire
 *   seul) ; non-auto-validation des inventaires ;
 * - aucune notification si la transaction est annulée ;
 * - page « Notifications » : les siennes seulement, ouverture = lecture,
 *   redirection vers une adresse interne uniquement ;
 * - relances : simulation sans envoi, une seule par jour et par dossier,
 *   aucune modification du dossier ;
 * - canal courriel désactivé par défaut.
 */
class E8NotificationsTest extends TestCase
{
    use OutilsInventaire;
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->preparerInventaire();
    }

    private function commandeSoumise(User $soumisePar): Commande
    {
        $c = Commande::forceCreate(['numero_bon_commande' => 'BC-'.Str::random(6), 'date' => '2026-11-01', 'montant' => 400,
            'fournisseur_id' => Fournisseur::factory()->create()->id, 'statut' => 'Prête pour validation', 'validation' => 0,
            'livraison' => 0, 'archiver' => 0, 'soumise_par' => $soumisePar->id]);
        ArticleCommande::create(['commande_id' => $c->id, 'article_id' => EtatStockHistorique::fabrique(['stock_disponible' => 0])->id,
            'quantite' => 4, 'prix_unitaire' => 100, 'quantite_livree' => 0, 'quantite_restante' => 4]);

        return $c->fresh();
    }

    private function titres(User $u): array
    {
        return $u->fresh()->notifications->pluck('data.titre')->all();
    }

    public function test_validation_d_une_commande_notifie_les_seuls_gestionnaires_actifs(): void
    {
        $validateur = $this->compte(['ValidateurCommande']);
        $autreGestionnaire = $this->compte(['Gestionnaire']);
        $gestionnaireDesactive = $this->compte(['Gestionnaire']);
        $gestionnaireDesactive->forceFill(['desactive_le' => now()])->save();
        $gestionnaireBloque = $this->compte(['Gestionnaire']);
        $gestionnaireBloque->forceFill(['bloque' => 1])->save();
        $c = $this->commandeSoumise($this->gestionnaire);

        $this->actingAs($validateur)->from('/x')->post(route('commandes.valider', $c))->assertSessionHas('success');

        $titre = "Commande {$c->numero_bon_commande} validée : réception à enregistrer";
        $this->assertSame([$titre], $this->titres($this->gestionnaire), 'A1 : le Gestionnaire réceptionne.');
        $this->assertSame([$titre], $this->titres($autreGestionnaire));
        $this->assertSame([], $this->titres($validateur), 'Jamais l’auteur de l’action.');
        $this->assertSame([], $this->titres($this->consultant), 'Jamais le Consultant.');
        $this->assertSame([], $this->titres($gestionnaireDesactive), 'Compte désactivé exclu.');
        $this->assertSame([], $this->titres($gestionnaireBloque), 'Compte bloqué exclu.');
        $this->assertSame(route('commandes.show', $c), $this->gestionnaire->fresh()->notifications->first()->data['url']);
    }

    public function test_aucune_notification_si_la_transaction_est_annulee(): void
    {
        $validateur = $this->compte(['ValidateurCommande']);
        $c = $this->commandeSoumise($this->gestionnaire);

        try {
            DB::transaction(function () use ($c, $validateur) {
                $c->update(['validation' => 1]);
                app(JournalCommandes::class)->consigner($c, JournalCommandes::VALIDATION, 'Prête pour validation', null, null, $validateur);

                throw new RuntimeException('Échec simulé après l’écriture du journal');
            });
        } catch (RuntimeException) {
        }

        $this->assertSame(0, (int) $c->fresh()->validation);
        $this->assertSame(0, DB::table('notifications')->count(), 'Retour arrière : aucune notification.');
    }

    public function test_une_panne_de_notification_n_interrompt_pas_l_operation_metier(): void
    {
        $validateur = $this->compte(['ValidateurCommande']);
        $c = $this->commandeSoumise($this->gestionnaire);
        $this->app->instance(\App\Notifications\Notificateur::class, new class extends \App\Notifications\Notificateur
        {
            public function commande(\App\Models\HistoriqueCommande $h): void
            {
                throw new RuntimeException('Messagerie indisponible (simulée)');
            }
        });

        $this->actingAs($validateur)->from('/x')->post(route('commandes.valider', $c))->assertSessionHas('success');

        $this->assertSame(1, (int) $c->fresh()->validation, 'L’opération est validée malgré la panne.');
        $this->assertSame(1, $c->historique()->where('action', JournalCommandes::VALIDATION)->count());
        $this->assertSame(0, DB::table('notifications')->count());
    }

    public function test_soumission_d_inventaire_jamais_notifiee_a_un_validateur_participant(): void
    {
        $validateurParticipant = $this->compte(['ControleurStock', 'ValidateurInventaire']);
        $a = $this->article('Agrafes', 10);
        $i = $this->creer(Inventaire::TYPE_PARTIEL, [$a]);
        $this->demarrer($i);
        $this->compter($i, [$a->id => 8], $validateurParticipant)->assertSessionHas('success');
        $this->soumettre($i)->assertSessionHas('success');

        $titre = 'Inventaire '.$i->fresh()->reference.' à examiner';
        $this->assertSame([$titre], $this->titres($this->validateur));
        $this->assertSame([], $this->titres($validateurParticipant), 'Non-auto-validation : un participant n’est pas sollicité.');
        $this->assertSame([], $this->titres($this->controleur), 'Jamais l’auteur de la soumission.');
        $this->assertSame([], $this->titres($this->consultant));
    }

    public function test_page_des_notifications_lecture_et_redirection_interne_seulement(): void
    {
        $autre = $this->compte(['Gestionnaire']);
        $this->gestionnaire->notify(new EvenementGestok('commande', 'Interne', 'm', route('notifications.index').'?cible=1'));
        $this->gestionnaire->notify(new EvenementGestok('commande', 'Externe', 'm', 'https://exemple.invalid/piege'));
        $autre->notify(new EvenementGestok('commande', 'Celle d’un autre', 'm', route('notifications.index')));
        [$externe, $interne] = [$this->gestionnaire->notifications()->where('data->titre', 'Externe')->sole(), $this->gestionnaire->notifications()->where('data->titre', 'Interne')->sole()];

        $this->actingAs($this->gestionnaire)->get(route('notifications.index'))->assertOk()
            ->assertSee('Interne')->assertSee('Externe')->assertDontSee('Celle d’un autre');

        $this->actingAs($this->gestionnaire)->get(route('notifications.ouvrir', $interne->id))->assertRedirect(route('notifications.index').'?cible=1');
        $this->assertNotNull($interne->fresh()->read_at);

        $this->actingAs($this->gestionnaire)->get(route('notifications.ouvrir', $externe->id))->assertRedirect(route('notifications.index'));

        $this->actingAs($this->gestionnaire)->get(route('notifications.ouvrir', $autre->notifications()->sole()->id))->assertNotFound();
        $this->assertNull($autre->notifications()->sole()->read_at);

        $this->gestionnaire->notify(new EvenementGestok('demande', 'Encore une', 'm'));
        $this->actingAs($this->gestionnaire)->from('/notifications')->post(route('notifications.lues'))->assertSessionHas('success');
        $this->assertSame(0, $this->gestionnaire->fresh()->unreadNotifications()->count());
        $this->assertSame(1, $autre->fresh()->unreadNotifications()->count());
    }

    public function test_relances_simulation_une_par_jour_et_aucune_modification_du_dossier(): void
    {
        $demandeur = $this->compte(['Demandeur']);
        $superieur = $this->compte(['Demandeur', 'Superieur']);
        $superieur->forceFill(['superieur' => 1])->save();
        $d = Demande::factory()->create(['user_id' => $demandeur->id, 'superieur_id' => $superieur->id, 'statut' => 'En attente supérieur']);
        ArticleDemande::factory()->create(['demande_id' => $d->id, 'article_id' => $this->article('Stylos', 20)->id, 'quantite' => 2]);
        DB::table('historique_demandes')->insert(['demande_id' => $d->id, 'action' => JournalDemandes::SOUMISSION,
            'etape' => JournalDemandes::ETAPES[JournalDemandes::SOUMISSION], 'statut_avant' => 'En préparation',
            'statut_apres' => 'En attente supérieur', 'effectue_par' => $demandeur->id, 'created_at' => now()->subDays(30)]);
        $avant = $d->fresh()->getAttributes();

        $this->artisan('gestok:relances', ['--simulation' => true])->expectsOutputToContain('Simulation : 1 relance(s).')->assertSuccessful();
        $this->assertSame(0, DB::table('notifications')->count(), 'La simulation n’envoie rien.');

        $this->artisan('gestok:relances')->expectsOutputToContain('1 relance(s).')->assertSuccessful();
        $this->artisan('gestok:relances')->expectsOutputToContain('0 relance(s).')->assertSuccessful();

        $notifications = $superieur->fresh()->notifications;
        $this->assertCount(1, $notifications, 'Une seule relance par jour et par dossier.');
        $this->assertSame('relance', $notifications->first()->data['categorie']);
        $this->assertSame([], $this->titres($demandeur));
        $this->assertSame($avant, $d->fresh()->getAttributes(), 'Aucune relance ne modifie ni ne clôture le dossier.');
    }

    public function test_canal_courriel_desactive_par_defaut(): void
    {
        $n = new EvenementGestok('demande', 'Titre', 'Message', route('notifications.index'));

        $this->assertFalse((bool) config('gestok.notifications.courriel'));
        $this->assertSame(['database'], $n->via($this->gestionnaire));

        config(['gestok.notifications.courriel' => true]);
        $this->assertSame(['database', 'mail'], $n->via($this->gestionnaire));
        $this->assertSame('GESTOK : Titre', $n->toMail($this->gestionnaire)->subject);
    }
}
