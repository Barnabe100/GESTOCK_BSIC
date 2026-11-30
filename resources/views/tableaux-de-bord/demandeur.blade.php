{{-- Tableau de bord du Demandeur (A1 à A7, A-P1) : ses demandes ; collègues réduits à trois champs. --}}
@php($i = $d['indicateurs'])

<div class="d-flex flex-wrap justify-content-between align-items-center mb-3">
    <div>
        <h4 class="mb-0">Bonjour {{ auth()->user()->prenom }}</h4>
        <small class="text-muted">Suivi de vos demandes de fournitures.</small>
    </div>
    <div>
        <a class="btn btn-success" href="{{ route('demandes.create') }}">+ Nouvelle demande</a>
        <a class="btn btn-outline-primary" href="{{ route('mes.demandes') }}">Toutes mes demandes</a>
    </div>
</div>

{{-- A2 : rejets actifs à corriger. --}}
@foreach ($d['rejets'] as $r)
    <div class="alert alert-danger" data-alerte="rejet">
        <strong>Demande rejetée à corriger :</strong> {{ $r['numero'] }}, « {{ $r['objet'] }} ».
        Motif ({{ $r['etape'] }}, {{ $r['date']->format('d/m/Y') }}) : « {{ $r['motif'] }} ».
        <a href="{{ route('demandes.show', $r['ulid']) }}">Corriger la demande</a>
    </div>
@endforeach

<div class="row">
    @include('tableaux-de-bord.partials.kpi', ['cle' => 'preparation', 'fond' => 'bg-secondary text-white', 'titre' => 'En préparation', 'valeur' => $i['preparation'],
        'detail' => $i['rejetees'] ? 'dont '.$i['rejetees'].' rejetée(s) à corriger' : 'brouillons et demandes à corriger'])
    @include('tableaux-de-bord.partials.kpi', ['cle' => 'validation', 'fond' => 'bg-warning text-dark', 'titre' => 'En cours de validation', 'valeur' => $i['validation'],
        'detail' => collect($i['validation_detail'])->map(fn ($n, $e) => e($e).' '.$n)->implode(' · ')])
    @include('tableaux-de-bord.partials.kpi', ['cle' => 'a_receptionner', 'fond' => 'bg-info text-dark', 'titre' => 'À réceptionner', 'valeur' => $i['a_receptionner'],
        'detail' => 'livrées, réception à confirmer'])
    @include('tableaux-de-bord.partials.kpi', ['cle' => 'cloturees', 'fond' => 'bg-success text-white', 'titre' => 'Clôturées', 'valeur' => $i['cloturees'],
        'detail' => 'année civile '.$i['annee']])
</div>

<div class="row">
    <div class="col-lg-8 mb-4">
        <div class="card shadow-sm h-100">
            <div class="card-header bg-primary text-white">Mes demandes en cours</div>
            <div class="card-body">
                <div class="table-responsive">
                    <table class="table table-bordered align-middle">
                        <thead>
                            <tr><th>Numéro</th><th>Objet</th><th>Étape actuelle</th><th style="min-width:150px">Avancement</th><th>Dernière action</th></tr>
                        </thead>
                        <tbody>
                            @forelse ($d['en_cours'] as $l)
                                <tr>
                                    <td class="text-nowrap"><a href="{{ route('demandes.show', $l['ulid']) }}">{{ $l['numero'] }}</a></td>
                                    <td>{{ $l['objet'] }}</td>
                                    <td><span class="badge bg-{{ $l['etape'][1] }}">{{ $l['etape'][0] }}</span></td>
                                    <td>
                                        <div class="d-flex gap-1" title="Demandeur, supérieur, gestionnaire, validation finale, livraison et réception">
                                            @for ($e = 0; $e < 5; $e++)
                                                <span class="flex-fill rounded" style="height:8px;background:{{ $e < $l['avancement'] ? '#198754' : ($e === $l['avancement'] ? ($l['rejet'] ? '#dc3545' : '#ffc107') : '#dee2e6') }}"></span>
                                            @endfor
                                        </div>
                                    </td>
                                    <td class="text-nowrap">
                                        {{ $l['derniere_action'] ? $l['derniere_action']['date']->format('d/m') . ' · ' . $l['derniere_action']['libelle'] : '—' }}
                                        @if ($l['a_receptionner'])
                                            {{-- A5 : formulaire existant (commentaire obligatoire), sur la fiche. --}}
                                            <a class="btn btn-sm btn-success ms-1" href="{{ route('demandes.show', $l['ulid']) }}">Confirmer…</a>
                                        @endif
                                    </td>
                                </tr>
                            @empty
                                <tr><td colspan="5" class="text-center">Aucune demande en cours</td></tr>
                            @endforelse
                        </tbody>
                    </table>
                </div>
                <small class="text-muted">
                    <span class="me-2"><span class="d-inline-block me-1" style="width:10px;height:10px;background:#198754"></span>étape franchie</span>
                    <span class="me-2"><span class="d-inline-block me-1" style="width:10px;height:10px;background:#ffc107"></span>étape en cours</span>
                    <span><span class="d-inline-block me-1" style="width:10px;height:10px;background:#dc3545"></span>rejet à corriger</span>
                </small>
            </div>
        </div>
    </div>

    <div class="col-lg-4">
        {{-- A1 et A-P1 : zone séparée, trois champs seulement. --}}
        <div class="card shadow-sm mb-4" id="receptions-collegues">
            <div class="card-header bg-info text-dark">Réceptions à confirmer pour vos collègues</div>
            <div class="card-body">
                <div class="table-responsive"><table class="table table-bordered table-sm">
                    <thead><tr><th>Numéro</th><th>Collègue</th><th>Livrée le</th><th></th></tr></thead>
                    <tbody>
                        @forelse ($d['collegues'] as $c)
                            <tr>
                                <td class="text-nowrap">{{ $c['numero'] }}</td>
                                <td>{{ $c['collegue'] }}</td>
                                <td class="text-nowrap">{{ $c['livree_le']?->format('d/m/Y') ?? '—' }}</td>
                                <td><a class="btn btn-sm btn-outline-success" href="{{ route('demandes.show', $c['ulid']) }}">Confirmer…</a></td>
                            </tr>
                        @empty
                            <tr><td colspan="4" class="text-center">Aucune réception en attente</td></tr>
                        @endforelse
                    </tbody>
                </table></div>
                <small class="text-muted">Demandes livrées de votre agence ou de votre département, que vous êtes autorisé à réceptionner. Votre nom est enregistré dans l’historique.</small>
            </div>
        </div>

        <div class="card shadow-sm mb-4">
            <div class="card-header bg-secondary text-white">Dernières activités <small>(journal de vos demandes)</small></div>
            <div class="card-body">
                <ul class="list-unstyled mb-0">
                    @forelse ($d['activites'] as $a)
                        <li class="mb-1 {{ $a['rejet'] ? 'text-danger' : '' }}">
                            <strong>{{ $a['date']->format('d/m H:i') }}</strong> · {{ $a['numero'] }} : {{ $a['libelle'] }}
                            @if ($a['auteur']) <small class="text-muted">({{ $a['auteur'] }})</small> @endif
                        </li>
                    @empty
                        <li>Aucune activité</li>
                    @endforelse
                </ul>
            </div>
        </div>

        <div class="card shadow-sm mb-4">
            <div class="card-header bg-secondary text-white">Dernières demandes clôturées</div>
            <div class="card-body">
                <div class="table-responsive"><table class="table table-bordered table-sm mb-0">
                    <tbody>
                        @forelse ($d['cloturees'] as $c)
                            <tr>
                                <td class="text-nowrap"><a href="{{ route('demandes.show', $c['ulid']) }}">{{ $c['numero'] }}</a></td>
                                <td>{{ $c['objet'] }}</td>
                                <td class="text-nowrap">{{ $c['date']?->format('d/m/Y') ?? '—' }}</td>
                            </tr>
                        @empty
                            <tr><td class="text-center">Aucune demande clôturée</td></tr>
                        @endforelse
                    </tbody>
                </table></div>
            </div>
        </div>
    </div>
</div>
