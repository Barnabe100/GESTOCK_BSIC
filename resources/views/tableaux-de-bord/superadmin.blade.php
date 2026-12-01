{{-- Tableau de bord du SuperAdmin (F1 à F9, F-P1, P-ADM) : supervision, aucune action opérationnelle. --}}
@php($i = $d['indicateurs'])
@php($c = $d['comptes'])
@php($s = $d['structure'])
@php($p = $d['protections'])
@php($t = $d['totaux'])

<div class="d-flex flex-wrap justify-content-between align-items-center gap-2 mb-3">
    <div>
        <h4 class="mb-0">Supervision et pilotage</h4>
        <small class="text-muted">Vue de supervision : les opérations (valider, livrer, réceptionner) restent dans leurs écrans métier.</small>
    </div>
    <div>
        <a class="btn btn-primary" href="{{ route('users.create') }}">Créer un utilisateur</a>
        <a class="btn btn-outline-primary" href="{{ route('interims.index') }}">Désigner un remplaçant</a>
    </div>
</div>

{{-- F2 : état réel des protections en base (réservé au SuperAdmin). --}}
<div class="alert py-2 {{ $p['toutes_presentes'] === true ? 'alert-info' : 'alert-danger' }}" id="protections-base">
    @if ($p['toutes_presentes'] === null)
        <strong>Protections en base : état indisponible</strong> (lecture de information_schema impossible).
    @elseif ($p['toutes_presentes'])
        <strong>Protections en base : présentes</strong> ({{ count($p['etat']) }} déclencheurs ; état réel lu dans information_schema, même source que gestok:verifier-protections-base).
    @else
        <strong>Protections en base : incomplètes.</strong>
        Absentes : {{ collect($p['etat'])->filter(fn ($present) => ! $present)->keys()->implode(', ') }}.
        Lancez <code>php artisan gestok:verifier-protections-base</code>.
    @endif
</div>

@include('tableaux-de-bord.partials.remplacements', ['remplacements' => $d['remplacements']])

<div class="row">
    @include('tableaux-de-bord.partials.kpi', ['colonne' => 'col-sm-6 col-lg-4 col-xl-2', 'cle' => 'actifs', 'fond' => 'bg-success text-white', 'titre' => 'Comptes actifs', 'valeur' => $c['actifs'], 'detail' => 'non désactivés, non bloqués · bloqués : '.$c['bloques'].' · désactivés : '.$c['desactives']])
    @include('tableaux-de-bord.partials.kpi', ['colonne' => 'col-sm-6 col-lg-4 col-xl-2', 'cle' => 'en_cours', 'fond' => 'bg-warning text-dark', 'titre' => 'Demandes en cours', 'valeur' => $i['en_cours'], 'detail' => 'non clôturées, non archivées'])
    @include('tableaux-de-bord.partials.kpi', ['colonne' => 'col-sm-6 col-lg-4 col-xl-2', 'cle' => 'cloturees', 'fond' => 'bg-primary text-white', 'titre' => 'Demandes clôturées', 'valeur' => $i['cloturees'], 'detail' => 'année civile en cours ('.$i['annee'].')'])
    @include('tableaux-de-bord.partials.kpi', ['colonne' => 'col-sm-6 col-lg-4 col-xl-2', 'cle' => 'commandes_livrees', 'fond' => 'bg-info text-dark', 'titre' => 'Commandes livrées', 'valeur' => $i['commandes_livrees'], 'detail' => $i['commandes_a_receptionner'].' validée(s) en attente de réception'])
    @if ($d['finances'])
        @include('tableaux-de-bord.partials.kpi', ['colonne' => 'col-sm-6 col-lg-4 col-xl-2', 'cle' => 'montant', 'fond' => 'bg-dark text-white', 'titre' => 'Commandes validées '.$d['finances']['annee'],
            'valeur' => number_format($d['finances']['total'], 0, ',', ' '), 'detail' => 'FCFA, année selon la date de validation · dont '.number_format($d['finances']['livre'], 0, ',', ' ').' livrés'])
    @endif
    @include('tableaux-de-bord.partials.kpi', ['colonne' => 'col-sm-6 col-lg-4 col-xl-2', 'cle' => 'a_parametrer', 'fond' => 'bg-danger text-white', 'titre' => 'Articles à paramétrer', 'valeur' => $i['a_parametrer'], 'detail' => 'jamais paramétrés, exclus du stock critique'])
</div>

<div class="row rangee">
    <div class="col-xl-6">
        @include('tableaux-de-bord.partials.circuit', ['titre' => 'Circuit des demandes (toute l’organisation)', 'circuit' => $d['circuit'], 'espace' => 'superadmin',
            'etapeChoisie' => $d['etape_choisie'], 'urlListe' => route('demandes.index')])
    </div>
    <div class="col-xl-6">
        <div class="card shadow-sm">
            <div class="card-header bg-secondary text-white">Tendances : 12 mois glissants</div>
            <div class="card-body">
                @include('tableaux-de-bord.partials.graphique', ['libelle' => 'Tendances sur douze mois glissants', 'g' => \App\TableauxDeBord\GraphiqueSvg::construire($d['tendances']['mois'], [
                    ['libelle' => 'Demandes créées', 'couleur' => '#0d6efd', 'valeurs' => $d['tendances']['demandes']],
                    ['libelle' => 'Commandes validées', 'couleur' => '#fd7e14', 'valeurs' => $d['tendances']['commandes'], 'forme' => 'courbe'],
                ])])
            </div>
        </div>
    </div>
</div>

<div class="row rangee">
    <div class="col-lg-4">
        <div class="card shadow-sm">
            <div class="card-header bg-dark text-white">Raccourcis</div>
            <div class="card-body">
                <div class="row row-cols-2 g-2">
                    <div class="col"><a class="btn btn-outline-primary w-100" href="{{ route('users.index') }}">Utilisateurs</a></div>
                    <div class="col"><a class="btn btn-outline-primary w-100" href="{{ route('users.import.form') }}">Importer</a></div>
                    <div class="col"><a class="btn btn-outline-primary w-100" href="{{ route('interims.index') }}">Remplaçants</a></div>
                    <div class="col"><a class="btn btn-outline-primary w-100" href="{{ route('agences.index') }}">Organisation</a></div>
                    <div class="col"><a class="btn btn-outline-primary w-100" href="{{ route('demandes.index') }}">Demandes</a></div>
                    <div class="col"><a class="btn btn-outline-primary w-100" href="{{ route('commandes.index') }}">Commandes</a></div>
                    <div class="col"><a class="btn btn-outline-primary w-100" href="{{ route('etats.index') }}">États</a></div>
                </div>
            </div>
        </div>
    </div>
    <div class="col-lg-4">
        <div class="card shadow-sm">
            <div class="card-header bg-secondary text-white">Structure de l’organisation</div>
            <div class="card-body">
                <table class="table table-bordered table-sm mb-0">
                    <tbody>
                        <tr><td>Agences · départements · services</td><td class="text-nowrap">{{ $s['agences'] }} · {{ $s['departements'] }} · {{ $s['services'] }}</td></tr>
                        <tr><td>Remplacements en vigueur</td><td>{{ $d['remplacements']['en_vigueur'] }}</td></tr>
                    </tbody>
                </table>
            </div>
        </div>
    </div>
    <div class="col-lg-4">
        <div class="card shadow-sm">
            <div class="card-header bg-secondary text-white">Dernières actions d’administration</div>
            <div class="card-body">
                <ul class="list-unstyled mb-1">
                    @forelse ($d['actions'] as $a)
                        <li class="mb-1"><strong>{{ $a['date']->format('d/m') }}</strong> · {{ $a['action'] }} : {{ $a['cible'] }}</li>
                    @empty
                        <li>Aucune action tracée</li>
                    @endforelse
                </ul>
                @include('tableaux-de-bord.partials.voir-tout', ['total' => $t['actions'], 'affiches' => count($d['actions']), 'url' => route('users.index')])
            </div>
        </div>
    </div>
</div>
