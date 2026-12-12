{{-- Tableau de bord du Demandeur (A1 à A7, A-P1) : ses demandes ; collègues réduits à trois champs. --}}
@php($i = $d['indicateurs'])
@php($t = $d['totaux'])

<div class="d-flex flex-wrap justify-content-between align-items-center gap-2 mb-3">
    <div>
        <h4 class="mb-0">Bonjour {{ auth()->user()->prenom }}</h4>
        <small class="text-muted">Suivi de vos demandes de fournitures.</small>
    </div>
    <div>
        <a class="btn btn-success" href="{{ route('demandes.create') }}">+ Nouvelle demande</a>
        <a class="btn btn-outline-primary" href="{{ route('mes.demandes') }}">Toutes mes demandes</a>
    </div>
</div>

{{-- A2 : rejets actifs à corriger (au plus trois). --}}
@foreach ($d['rejets'] as $r)
    <div class="alert alert-danger py-2 mb-2" data-alerte="rejet">
        <strong>Demande rejetée à corriger :</strong> {{ $r['numero'] }}, « {{ $r['objet'] }} ».
        Motif ({{ $r['etape'] }}, @dateJour($r['date'])) : « {{ $r['motif'] }} ».
        <a href="{{ route('demandes.show', $r['ulid']) }}">Corriger la demande</a>
    </div>
@endforeach
@include('tableaux-de-bord.partials.voir-tout', ['total' => $t['rejets'], 'affiches' => count($d['rejets']), 'url' => route('mes.demandes')])

<div class="row">
    @include('tableaux-de-bord.partials.kpi', ['colonne' => 'col-sm-6 col-xl-3', 'cle' => 'preparation', 'fond' => 'bg-secondary text-white', 'titre' => 'En préparation', 'valeur' => $i['preparation'],
        'detail' => $i['rejetees'] ? 'dont '.$i['rejetees'].' rejetée(s) à corriger' : 'brouillons et demandes à corriger'])
    @include('tableaux-de-bord.partials.kpi', ['colonne' => 'col-sm-6 col-xl-3', 'cle' => 'validation', 'fond' => 'bg-warning text-dark', 'titre' => 'En cours de validation', 'valeur' => $i['validation'],
        'detail' => collect($i['validation_detail'])->map(fn ($n, $e) => e($e).' '.$n)->implode(' · ')])
    @include('tableaux-de-bord.partials.kpi', ['colonne' => 'col-sm-6 col-xl-3', 'cle' => 'a_receptionner', 'fond' => 'bg-info text-dark', 'titre' => 'À réceptionner', 'valeur' => $i['a_receptionner'],
        'detail' => 'livrées, réception à confirmer'])
    @include('tableaux-de-bord.partials.kpi', ['colonne' => 'col-sm-6 col-xl-3', 'cle' => 'cloturees', 'fond' => 'bg-success text-white', 'titre' => 'Clôturées', 'valeur' => $i['cloturees'],
        'detail' => 'année civile '.$i['annee']])
</div>

<div class="row rangee">
    <div class="col-lg-8">
        <div class="card shadow-sm">
            <div class="card-header bg-primary text-white">Mes demandes en cours</div>
            <div class="card-body">
                <table class="table table-bordered table-sm align-middle table-empilable">
                    <thead>
                        <tr><th>Numéro</th><th>Objet</th><th>Étape actuelle</th><th style="min-width:120px">Avancement</th><th style="min-width:10rem">Dernière action</th></tr>
                    </thead>
                    <tbody>
                        @forelse ($d['en_cours'] as $l)
                            <tr>
                                <td data-label="Numéro" class="text-nowrap"><a href="{{ route('demandes.show', $l['ulid']) }}">{{ $l['numero'] }}</a></td>
                                <td data-label="Objet"><span class="tronque" title="{{ $l['objet'] }}">{{ $l['objet'] }}</span></td>
                                <td data-label="Étape"><span class="badge bg-{{ $l['etape'][1] }}">{{ $l['etape'][0] }}</span></td>
                                <td data-label="Avancement">
                                    <div class="d-flex gap-1 flex-fill" style="min-width:110px" title="Demandeur, supérieur, gestionnaire, validation finale, livraison et réception">
                                        @for ($e = 0; $e < 5; $e++)
                                            <span class="flex-fill rounded" style="height:8px;background:{{ $e < $l['avancement'] ? '#198754' : ($e === $l['avancement'] ? ($l['rejet'] ? '#dc3545' : '#ffc107') : '#dee2e6') }}"></span>
                                        @endfor
                                    </div>
                                </td>
                                <td data-label="Dernière action" class="derniere-action">
                                    {{-- A4 : date puis libellé sur deux lignes, retour à la ligne autorisé ; plus de débordement. --}}
                                    @if ($l['derniere_action'])
                                        <span class="d-block text-nowrap small text-muted">@dateJour($l['derniere_action']['date'])</span>
                                        <span class="d-block libelle-action">{{ $l['derniere_action']['libelle'] }}</span>
                                    @else
                                        —
                                    @endif
                                    @if ($l['a_receptionner'])
                                        {{-- A5 : le formulaire de confirmation (commentaire obligatoire) est sur la fiche. --}}
                                        <a class="btn btn-sm btn-success mt-1" href="{{ route('demandes.show', $l['ulid']) }}#actions-demande">Confirmer…</a>
                                    @endif
                                </td>
                            </tr>
                        @empty
                            <tr><td colspan="5" class="text-center">Aucune demande en cours</td></tr>
                        @endforelse
                    </tbody>
                </table>
                <div class="d-flex flex-wrap justify-content-between align-items-center gap-2">
                    <small class="text-muted">
                        <span class="me-2"><span class="d-inline-block me-1" style="width:10px;height:10px;background:#198754"></span>étape franchie</span>
                        <span class="me-2"><span class="d-inline-block me-1" style="width:10px;height:10px;background:#ffc107"></span>étape en cours</span>
                        <span><span class="d-inline-block me-1" style="width:10px;height:10px;background:#dc3545"></span>rejet à corriger</span>
                    </small>
                    @include('tableaux-de-bord.partials.voir-tout', ['total' => $t['en_cours'], 'affiches' => count($d['en_cours']), 'url' => route('mes.demandes')])
                </div>
            </div>
        </div>
    </div>

    <div class="col-lg-4">
        {{-- A1 et A-P1 : zone séparée, trois champs seulement. --}}
        <div class="card shadow-sm" id="receptions-collegues">
            <div class="card-header bg-info text-dark">Réceptions à confirmer pour vos collègues</div>
            <div class="card-body">
                <ul class="list-unstyled mb-1">
                    @forelse ($d['collegues'] as $c)
                        <li class="d-flex justify-content-between align-items-center gap-2 border-bottom py-1">
                            <span><strong class="text-nowrap">{{ $c['numero'] }}</strong><br>
                                <small class="text-muted">{{ $c['collegue'] }} · livrée le @dateJour($c['livree_le'])</small></span>
                            {{-- A5 : « Détail » ; la confirmation se fait sur la fiche (même règle : même agence ou même département). --}}
                            <a class="btn btn-sm btn-outline-primary text-nowrap" href="{{ route('demandes.show', $c['ulid']) }}#actions-demande">Détail</a>
                        </li>
                    @empty
                        <li class="text-center">Aucune réception en attente</li>
                    @endforelse
                </ul>
                @include('tableaux-de-bord.partials.voir-tout', ['total' => $t['collegues'], 'affiches' => count($d['collegues']), 'url' => route('demandes.organisation')])
                <small class="text-muted">Demandes livrées de votre agence ou de votre département que vous pouvez réceptionner ; votre nom est enregistré.</small>
            </div>
        </div>
    </div>
</div>

<div class="row rangee">
    <div class="col-lg-8">
        <div class="card shadow-sm">
            <div class="card-header bg-secondary text-white">Dernières activités <small>(journal de vos demandes)</small></div>
            <div class="card-body">
                <ul class="list-unstyled mb-1">
                    @forelse ($d['activites'] as $a)
                        <li class="mb-1 {{ $a['rejet'] ? 'text-danger' : '' }}">
                            <strong>@dateHeure($a['date'])</strong> · {{ $a['numero'] }} : {{ $a['libelle'] }}
                            @if ($a['auteur']) <small class="text-muted">({{ $a['auteur'] }})</small> @endif
                        </li>
                    @empty
                        <li>Aucune activité</li>
                    @endforelse
                </ul>
                @include('tableaux-de-bord.partials.voir-tout', ['total' => $t['activites'], 'affiches' => count($d['activites']), 'url' => route('mes.demandes')])
            </div>
        </div>
    </div>
    <div class="col-lg-4">
        <div class="card shadow-sm">
            <div class="card-header bg-secondary text-white">Dernières demandes clôturées</div>
            <div class="card-body">
                <ul class="list-unstyled mb-1">
                    @forelse ($d['cloturees'] as $c)
                        <li class="border-bottom py-1">
                            <a class="text-nowrap" href="{{ route('demandes.show', $c['ulid']) }}">{{ $c['numero'] }}</a>
                            · <span class="tronque" style="max-width:9rem" title="{{ $c['objet'] }}">{{ $c['objet'] }}</span>
                            <small class="text-muted text-nowrap">· reçue le @dateJour($c['date'])</small>
                        </li>
                    @empty
                        <li class="text-center">Aucune demande clôturée</li>
                    @endforelse
                </ul>
                @include('tableaux-de-bord.partials.voir-tout', ['total' => $t['cloturees'], 'affiches' => count($d['cloturees']), 'url' => route('mes.demandes')])
            </div>
        </div>
    </div>
</div>
