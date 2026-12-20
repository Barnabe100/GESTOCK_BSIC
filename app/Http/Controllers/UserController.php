<?php

namespace App\Http\Controllers;

use Illuminate\Http\Request;
use App\Models\User;
use App\Models\Agence;
use App\Models\Departement;
use App\Models\Service;
use Spatie\Permission\Models\Role;
use Illuminate\Support\Facades\Hash;
use App\Exports\UsersExport;
use Maatwebsite\Excel\Facades\Excel;
use App\Imports\UsersImport;
use App\Imports\ImportInvalide;
use App\Services\DesignationSuperieur;
use App\Autorisation\CycleDeVieComptes;
use App\Autorisation\JournalRoles;
use App\Organisation\RefusOrganisation;
use App\Organisation\RattachementCompte;
use App\Comptes\PolitiqueMotDePasse;
use App\Policies\UserPolicy;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;

class UserController extends Controller
{
    public const MESSAGE_FICHE_PERSONNELLE = 'Vos informations personnelles se modifient dans « Mon profil » et votre mot de passe dans « Mon compte ».';

    use Concerns\ResoutIdentifiantsPublics;

    /** Messages de validation de l'adresse e-mail (création et modification). */
    public const MESSAGES_EMAIL = [
        'email.required' => 'L\'adresse e-mail est obligatoire.',
        'email.email' => 'L\'adresse e-mail est invalide.',
        'email.unique' => 'Cette adresse e-mail est déjà utilisée par un autre compte.',
    ];

    public function index()
    {
        $this->authorize('viewAny', User::class);

        $users = User::with(['roles', 'agence', 'departement', 'service'])
            ->latest()
            ->get();

        // Q3 §4.3 : signaler les entités qui n'ont qu'un validateur supérieur.
        $entitesUnSeulValidateur = \App\Services\GestionInterims::entitesAvecUnSeulValidateur();

        return view('users.index', compact('users', 'entitesUnSeulValidateur'));
    }

    public function create()
    {
        $this->authorize('create', User::class);

        $agences = Agence::all();
        $departements = Departement::all();
        $services = Service::all();
        $superieursRemplacables = $this->superieursEnFonction();
        $roles = Role::all();

        return view('users.create', compact('agences', 'departements', 'services', 'superieursRemplacables', 'roles'));
    }

    public function store(Request $request)
    {
        $this->authorize('create', User::class);

        // Décision validée : désigner un supérieur dans une entité qui en a
        // déjà un en fait un remplaçant ; le précédent perd sa fonction, avec
        // historique (DesignationSuperieur). Le refus « … possède déjà un
        // directeur » ne s'applique donc plus.

        $request->validate(
            [
                'name' => 'required',
                'prenom' => 'required',
                // Unicité contrôlée avant l'écriture ; la contrainte unique de
                // la base reste la garantie finale (créations simultanées).
                'email' => 'required|email|unique:users,email',

                // Lot U (U-2, C7) : politique unique ; changement imposé à la
                // première connexion (force_password_change ci-dessous).
                'password' => PolitiqueMotDePasse::regles(),
                'roles' => 'nullable|array',
                'roles.*' => 'string|exists:roles,name',
            ],
            PolitiqueMotDePasse::messages() + self::MESSAGES_EMAIL
        );

        // Rôles dès la création : « Demandeur » toujours attribué (décision
        // E11, comme l'import), les rôles cochés s'y ajoutent ; « Superieur »
        // suit la case de désignation. Mêmes contrôles que l'import et la
        // modification : SuperAdmin attribué seulement par un SuperAdmin.
        $roles = array_values(array_diff(
            array_unique(array_merge(['Demandeur'], array_map('strval', (array) $request->input('roles', [])))),
            ['Superieur']
        ));
        Gate::authorize('attribuerRolesALaCreation', [User::class, $roles]);

        // Lot U (U-7, C2) : rattachement cohérent, contrôlé avant l'écriture.
        // Arbitrage métier : agence obligatoire (hors comptes d'installation et
        // comptes techniques déclarés).
        $valeursRattachement = RattachementCompte::valeurs($request);
        RattachementCompte::exigerAgence($valeursRattachement, (string) $request->input('email'));
        $rattachement = RattachementCompte::valider($valeursRattachement);

        try {
            DB::transaction(function () use ($request, $rattachement, $roles) {
                $user = User::create([
                    'name' => $request->name,
                    'prenom' => $request->prenom,
                    'email' => $request->email,
                    'password' => Hash::make($request->password),
                    'force_password_change' => true,
                    'superieur' => false,
                ] + $rattachement);

                // Rôles tracés dans l'historique des rôles (origine « creation »).
                app(JournalRoles::class)->attribuer($user, $roles, auth()->user(), 'creation');

                if ($request->has('superieur')) {
                    app(DesignationSuperieur::class)->designer($user, auth()->user(), $this->superieurRemplace($request));
                }
            });
        } catch (RefusOrganisation|\App\Organisation\RefusContinuite $e) {
            return back()->withInput()->with('error', $e->getMessage());
        } catch (\Illuminate\Database\UniqueConstraintViolationException $e) {
            // Création simultanée du même e-mail : la base a refusé le doublon.
            return back()->withInput()->withErrors(['email' => self::MESSAGES_EMAIL['email.unique']]);
        }

        return redirect()->route('users.index')
            ->with('success', (count($roles) > 1 ? 'Utilisateur créé avec les rôles : ' : 'Utilisateur créé avec le rôle : ').implode(', ', $roles));
    }

    public function show($id)
    {
        $user = $this->trouverParIdentifiantPublic(User::class, $id, fn ($q) => $q->with(['roles', 'agence', 'departement', 'service']));

        $this->authorize('view', $user);

        // D14 : ancienne URL numérique, une fois l'accès vérifié -> URL ULID (302).
        if ($redirection = $this->versUrlCanonique($user, $id)) {
            return $redirection;
        }

        return view('users.show', compact('user'));
    }

    public function edit($id)
    {
        $user = $this->trouverParIdentifiantPublic(User::class, $id);

        $this->authorize('update', $user);

        // D14 : ancienne URL numérique, une fois l'accès vérifié -> URL ULID (302).
        if ($redirection = $this->versUrlCanonique($user, $id)) {
            return $redirection;
        }

        $profilPersonnel = (int) auth()->id() === (int) $user->id;
        // Sa propre fiche : informations personnelles dans « Mon profil »,
        // mot de passe dans « Mon compte » (plus de chemin redondant ici).
        if ($profilPersonnel) {
            return redirect()->route('mon.profil')->with('info', self::MESSAGE_FICHE_PERSONNELLE);
        }
        // Lot U (C8) : la section des habilitations suit la capacité qui
        // autorise réellement l'attribution (gerer-utilisateurs), pas le nom
        // des rôles de l'acteur ; jamais sur sa propre fiche.
        $peutGererHabilitations = ! $profilPersonnel && Gate::allows('gerer-utilisateurs');

        $roles = Role::all();
        $agences = Agence::orderBy('nom')->get();
        // Lot U (U-7, C2) : listes filtrées par le rattachement actuel ; la
        // valeur actuelle reste toujours proposée (jamais remplacée en silence).
        $departements = Departement::where('agence_id', $user->agence_id)
            ->orWhere('id', $user->departement_id)->orderBy('nom')->get();
        $services = Service::where('departement_id', $user->departement_id)
            ->orWhere('id', $user->service_id)->orderBy('nom')->get();
        $entite = $user->entiteDeValidation();
        $superieursRemplacables = $entite
            ? DesignationSuperieur::titulaires($entite, $user->id)
            : collect();

        return view('users.edit', compact('user', 'roles', 'agences', 'departements', 'services', 'superieursRemplacables',
            'profilPersonnel', 'peutGererHabilitations'));
    }

    /**
     * Lot U (C1, U-1, U-3, C8) : modification d'un compte.
     *
     * - TOUTES les validations (informations, rattachement, rôles, mot de
     *   passe) sont faites avant la moindre écriture ; les écritures se font
     *   ensuite dans UNE transaction : un refus ne laisse jamais d'écriture
     *   partielle.
     * - Mot de passe modifié seulement si la case « changer_mot_de_passe » est
     *   cochée (sinon un mot de passe transmis est ignoré).
     * - Sa propre fiche : nom et prénom (et son mot de passe) uniquement ;
     *   e-mail, rattachement, rôles et fonction de supérieur ignorés.
     * - Rôles : modifiés seulement si la section des habilitations est
     *   transmise (champ « roles » ou marqueur « habilitations_envoyees ») ;
     *   sinon les rôles existants sont conservés.
     */
    public function update(Request $request, $id)
    {
        $user = $this->trouverParIdentifiantPublic(User::class, $id);

        $this->authorize('update', $user);

        $profilPersonnel = (int) auth()->id() === (int) $user->id;
        // Sa propre fiche : aucune écriture par ce chemin (ni nom, ni mot de
        // passe) ; « Mon profil » et « Mon compte » sont les seuls chemins.
        if ($profilPersonnel) {
            return redirect()->route('mon.profil')->with('error', self::MESSAGE_FICHE_PERSONNELLE);
        }
        $changerMotDePasse = $request->boolean('changer_mot_de_passe');

        /*
        |----------------------------------------------------------------------
        | 1. Validations, sans aucune écriture
        |----------------------------------------------------------------------
        */
        $regles = [
            'name' => 'required|string|max:255',
            'prenom' => 'required|string|max:255',
        ];
        if (! $profilPersonnel) {
            $regles += [
                'email' => 'required|email|max:255|unique:users,email,'.$user->id,
                'roles' => 'nullable|array',
                'roles.*' => 'string|exists:roles,name',
            ];
        }
        if ($changerMotDePasse) {
            $regles['password'] = PolitiqueMotDePasse::regles();
        }
        $request->validate($regles, PolitiqueMotDePasse::messages() + self::MESSAGES_EMAIL);

        if ($changerMotDePasse && $profilPersonnel && Hash::check($request->password, $user->password)) {
            return back()->withErrors(['password' => 'Le nouveau mot de passe doit être différent du mot de passe actuel.'])->withInput();
        }

        $rattachement = null;
        $rolesDemandes = null;
        $habilitationsEnvoyees = false;
        if (! $profilPersonnel) {
            $valeursRattachement = RattachementCompte::valeurs($request, $user);
            $rattachement = RattachementCompte::valider($valeursRattachement, $user);

            // C8 : section des habilitations transmise ? Sinon, rôles et
            // fonction de supérieur conservés (aucun retrait implicite).
            $habilitationsEnvoyees = $request->has('roles') || $request->boolean('habilitations_envoyees');
            if ($habilitationsEnvoyees) {
                $rolesDemandes = array_values(array_unique($request->input('roles', [])));
                // Socle des droits : aucun rôle hors de ce que l'acteur peut
                // attribuer (SuperAdmin réservé au SuperAdmin, jamais ses
                // propres rôles, jamais le retrait du dernier SuperAdmin).
                Gate::authorize('attribuerRoles', [$user, $rolesDemandes]);
            }

            // Arbitrage métier : agence obligatoire pour un compte rattaché,
            // contrôlée sur le rattachement résultant, après les contrôles de
            // droits (un refus de droits reste un refus 403) et avant toute
            // écriture. Exceptions existantes : comptes d'installation et
            // comptes techniques déclarés.
            RattachementCompte::exigerAgence($valeursRattachement, (string) $request->input('email', $user->email), (int) $user->id);
        }

        /*
        |----------------------------------------------------------------------
        | 2. Écritures, en une seule transaction
        |----------------------------------------------------------------------
        | Le rôle Superieur suit la case « supérieur » (DesignationSuperieur) :
        | il n'est ni attribué ni retiré par les cases de rôles. Chaque
        | changement de rôle est enregistré (JournalRoles).
        */
        try {
            DB::transaction(function () use ($user, $request, $profilPersonnel, $changerMotDePasse, $rattachement, $rolesDemandes, $habilitationsEnvoyees) {
                // Lot L1 (C6) : journal des modifications d'informations d'un
                // compte (valeurs avant / après des champs réellement modifiés).
                $suivis = ['name', 'prenom', 'email', 'agence_id', 'departement_id', 'service_id'];
                $avant = $user->only($suivis);
                $user->update(['name' => $request->name, 'prenom' => $request->prenom]
                    + ($profilPersonnel ? [] : ['email' => $request->email] + $rattachement));
                $modifies = array_keys(array_filter($suivis === [] ? [] : array_combine($suivis, $suivis), fn ($c) => (string) ($avant[$c] ?? '') !== (string) ($user->{$c} ?? '')));
                if ($modifies !== []) {
                    app(\App\Comptes\JournalComptes::class)->consigner($user, 'modification', auth()->user(), [
                        'avant' => array_intersect_key($avant, array_flip($modifies)),
                        'apres' => $user->only($modifies),
                    ]);
                }

                if (! $profilPersonnel) {
                    if ($rolesDemandes !== null) {
                        // Lot K (A-24) : garde du dernier titulaire d'un rôle de décision.
                        app(\App\Organisation\ContinuiteOperations::class)->exigerPasDernierTitulaire(
                            $user, array_values(array_diff($user->getRoleNames()->all(), $rolesDemandes)), 'Retrait de rôle'
                        );
                        app(JournalRoles::class)->synchroniser($user, $rolesDemandes, auth()->user(), 'formulaire', ['Superieur']);
                    }

                    if ($request->has('superieur')) {
                        app(DesignationSuperieur::class)->designer($user->fresh(), auth()->user(), $this->superieurRemplace($request));
                    } elseif ($habilitationsEnvoyees && ($user->superieur || $user->hasRole('Superieur'))) {
                        app(DesignationSuperieur::class)->retirer($user->fresh(), auth()->user());
                    }
                }

                if ($changerMotDePasse) {
                    // Point d'intégration C6 (lot L1) : journal des
                    // réinitialisations (auteur, compte ; jamais le mot de passe).
                    // Mot de passe fixé par un administrateur : changement
                    // imposé à la prochaine connexion (U-2) ; choisi par
                    // l'utilisateur lui-même : obligation levée.
                    $user->update([
                        'password' => Hash::make($request->password),
                        'force_password_change' => ! $profilPersonnel,
                    ]);

                    // Lot L1 (C6) : réinitialisation par un administrateur journalisée
                    // (auteur et compte, jamais le mot de passe).
                    if (! $profilPersonnel) {
                        app(\App\Comptes\JournalComptes::class)->consigner($user, 'reinitialisation_mot_de_passe', auth()->user());
                    }
                }
            });
        } catch (RefusOrganisation|\App\Organisation\RefusContinuite $e) {
            return back()->withInput()->with('error', $e->getMessage());
        } catch (\Illuminate\Database\UniqueConstraintViolationException $e) {
            return back()->withInput()->withErrors(['email' => self::MESSAGES_EMAIL['email.unique']]);
        }

        if ($profilPersonnel) {
            return redirect()->route('mon.profil')->with('success', $changerMotDePasse ? 'Profil et mot de passe modifiés avec succès' : 'Profil modifié avec succès');
        }

        return redirect()
            ->route('users.index')
            ->with(
                'success',
                'Utilisateur modifié'
            );
    }
    public function destroy($id)
    {
        $user = $this->trouverParIdentifiantPublic(User::class, $id);

        // Q9 (décision validée) : un compte qui porte un historique métier
        // n'est jamais supprimé physiquement ; il est désactivé et conservé.
        if (UserPolicy::porteUnHistorique($user)) {
            $this->authorize('desactiver', $user);
            if ($refus = $this->refusContinuite($user, 'Désactivation')) {
                return $refus;
            }
            app(CycleDeVieComptes::class)->desactiver($user, auth()->user());

            return redirect()->route('users.index')->with(
                'success',
                'Ce compte possède un historique : il a été désactivé et conservé, pas supprimé.'
            );
        }

        // Sans historique : suppression physique (jamais soi-même, SuperAdmin
        // réservé au SuperAdmin, jamais le dernier SuperAdmin).
        $this->authorize('delete', $user);
        if ($refus = $this->refusContinuite($user, 'Suppression')) {
            return $refus;
        }

        $user->delete();

        return redirect()->route('users.index');
    }

    //Export Excel
    public function exportExcel()
    {
        $this->authorize('viewAny', User::class);

        return Excel::download(
            new UsersExport,
            'users.xlsx'
        );
    }

    //Export CSV
    public function exportCsv()
    {
        $this->authorize('viewAny', User::class);

        return Excel::download(
            new UsersExport,
            'users.csv'
        );
    }

    //Blocage et deblocage d'un utilisateur
    public function bloquer($id)
    {
        $user = $this->trouverParIdentifiantPublic(User::class, $id);

        $this->authorize('bloquer', $user);
        if ($refus = $this->refusContinuite($user, 'Blocage')) {
            return $refus;
        }

        app(CycleDeVieComptes::class)->bloquer($user, auth()->user());

        return back()->with(

            'success',

            'Utilisateur bloqué'

        );
    }

    public function debloquer($id)
    {
        $user = $this->trouverParIdentifiantPublic(User::class, $id);

        $this->authorize('bloquer', $user);

        app(CycleDeVieComptes::class)->debloquer($user, auth()->user());

        return back()->with(

            'success',

            'Utilisateur débloqué'

        );
    }

    // Q9 : réactivation d'un compte désactivé (utilisateurs habilités seulement)
    public function reactiver($id)
    {
        $user = $this->trouverParIdentifiantPublic(User::class, $id);

        $this->authorize('desactiver', $user);

        app(CycleDeVieComptes::class)->reactiver($user, auth()->user());

        return back()->with('success', 'Compte réactivé');
    }

    /** Lot K (A-24) : refus si le compte est le dernier titulaire actif d'un rôle de décision. */
    private function refusContinuite(User $user, string $operation)
    {
        try {
            app(\App\Organisation\ContinuiteOperations::class)->exigerPasDernierTitulaire($user, $user->getRoleNames()->all(), $operation);
        } catch (\App\Organisation\RefusContinuite $e) {
            return back()->with('error', $e->getMessage());
        }

        return null;
    }

    /** Supérieurs en fonction (pour le choix du supérieur remplacé). */
    private function superieursEnFonction()
    {
        return User::with(['agence', 'departement'])
            ->where('superieur', 1)
            ->whereNull('desactive_le')
            ->orderBy('name')
            ->get();
    }

    private function superieurRemplace(Request $request): ?User
    {
        $id = $request->input('superieur_remplace_id');

        return $id ? User::find($id) : null;
    }

    public function getDepartementsParAgence(
        $agenceId
    ) {

        return Departement::where(
            'agence_id',
            $agenceId
        )
            ->orderBy('nom')
            ->get();
    }

    public function getServicesParDepartement(
        $departementId
    ) {

        return Service::where(
            'departement_id',
            $departementId
        )
            ->orderBy('nom')
            ->get();
    }


    public function importForm()
    {
        $this->authorize('create', User::class);

        return view(
            'users.import'
        );
    }

    public function import(
        Request $request
    ) {

        // dd('Import appelé');
        $this->authorize('create', User::class);

        $request->validate([
            'file' => 'required|file|mimes:xlsx,xls,csv,txt|max:10240'
        ]);

        // Lot 1, L1-5 : le mot de passe initial des comptes importés est lu
        // dans la configuration du serveur (.env), jamais dans le code.
        // Sans valeur configurée, l'import est annulé avant toute création.
        if (blank(config('gestok.mot_de_passe_initial'))) {
            return back()->with(
                'error',
                "Import annulé : le mot de passe initial n'est pas configuré sur le serveur (GESTOK_MOT_DE_PASSE_INITIAL)."
            );
        }

        // Décision C : secret robuste et distinct de GESTOK_SEED_MOT_DE_PASSE
        // (message sans la valeur, aucune création).
        try {
            \App\Comptes\SecretsInitiaux::motDePasseInitial();
        } catch (\App\Comptes\SecretInvalide $e) {
            return back()->with('error', 'Import annulé : '.$e->getMessage());
        }

        // Socle des droits : import tout ou rien ; les rôles du fichier sont
        // contrôlés ligne par ligne (UsersImport).
        try {
            DB::transaction(function () use ($request) {
                Excel::import(
                    new UsersImport(auth()->user()),
                    $request->file('file')
                );
            });
        } catch (ImportInvalide $e) {
            // Aucune création conservée ; erreurs affichées ligne par ligne
            // par la vue d'import (bloc d'erreurs existant).
            return back()->withErrors(['import' => $e->erreurs]);
        }



        return redirect()
            ->route('users.index')
            ->with(
                'success',
                'Import effectué avec succès.'
            );
    }
}
