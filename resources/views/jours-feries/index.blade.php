@extends('includes.master')

@section('title', 'Jours fériés')

@section('content')

    {{-- Lot JF : paramétrage des jours fériés (Admin et SuperAdmin, JF-1). --}}
    <div class="container-fluid mt-4">

        <div class="card shadow-sm">

            <div class="card-header d-flex align-items-center bg-primary text-white">
                <h5 class="mb-0 me-auto">Jours fériés {{ $annee }}</h5>
                <a href="{{ route('jours-feries.create') }}" class="btn btn-light btn-sm">
                    <i class="fas fa-plus"></i> Ajouter un jour férié
                </a>
            </div>

            <div class="card-body">

                @if ($errors->any())
                    <div class="alert alert-danger">
                        <ul class="mb-0">
                            @foreach ($errors->all() as $error)
                                <li>{{ $error }}</li>
                            @endforeach
                        </ul>
                    </div>
                @endif

                <p class="text-muted">
                    Jours exclus du calcul des délais (alertes de retard, délai moyen de décision), en plus des samedis et
                    dimanches. Un jour désactivé est conservé dans l’historique mais n’est plus exclu.
                </p>

                <form method="GET" action="{{ route('jours-feries.index') }}" class="mb-3">
                    <label for="annee" class="me-2">Année</label>
                    <select id="annee" name="annee" class="form-select d-inline-block w-auto" onchange="this.form.submit()">
                        @foreach ($annees as $a)
                            <option value="{{ $a }}" {{ $a === $annee ? 'selected' : '' }}>{{ $a }}</option>
                        @endforeach
                    </select>
                </form>

                {{-- JF-4 : année complète = toutes les dates de l'année sont connues (fêtes mobiles comprises). --}}
                <div class="alert {{ $complet ? 'alert-success' : 'alert-warning' }}">
                    @if ($complet)
                        Calendrier {{ $annee }} déclaré <strong>complet</strong> : toutes les dates de l’année sont connues.
                    @else
                        Calendrier {{ $annee }} <strong>incomplet</strong> : seules les dates enregistrées sont exclues des délais,
                        et la lacune est signalée dans le journal de l’application.
                    @endif
                    <form method="POST" action="{{ route('jours-feries.annee', $annee) }}" class="mt-2">
                        @csrf
                        @method('PATCH')
                        <input type="hidden" name="complet" value="{{ $complet ? 0 : 1 }}">
                        <input type="text" name="motif" class="form-control form-control-sm d-inline-block w-auto" maxlength="500"
                            placeholder="Motif (facultatif)">
                        <button type="submit" class="btn btn-sm {{ $complet ? 'btn-outline-secondary' : 'btn-success' }}">
                            {{ $complet ? 'Déclarer l’année incomplète' : 'Déclarer l’année complète' }}
                        </button>
                    </form>
                </div>

                <div class="table-responsive">
                    <table class="table table-bordered table-sm align-middle">
                        <thead class="table-light">
                            <tr>
                                <th>Date</th>
                                <th>Jour</th>
                                <th>Libellé</th>
                                <th>Statut</th>
                                <th class="text-nowrap">Actions</th>
                            </tr>
                        </thead>
                        <tbody>
                            @forelse ($jours as $jour)
                                <tr class="{{ $jour->actif ? '' : 'text-muted' }}">
                                    <td>{{ $jour->date->format('d-m-Y') }}</td>
                                    <td>{{ ucfirst($jour->date->locale('fr')->isoFormat('dddd')) }}</td>
                                    <td>{{ $jour->libelle }}</td>
                                    <td>
                                        @if ($jour->actif)
                                            <span class="badge bg-success">Actif</span>
                                        @else
                                            <span class="badge bg-secondary">Désactivé</span>
                                            <small class="d-block">{{ $jour->motif_desactivation }}</small>
                                        @endif
                                    </td>
                                    <td class="text-nowrap">
                                        @if ($jour->actif)
                                            <a href="{{ route('jours-feries.edit', $jour) }}" class="btn btn-warning btn-sm" title="Modifier ou désactiver">
                                                <i class="fas fa-edit"></i>
                                            </a>
                                        @else
                                            {{-- Arbitrage du 19/12/2026 : réactivation motivée, avec confirmation. --}}
                                            <form method="POST" action="{{ route('jours-feries.reactiver', $jour) }}" class="d-flex gap-1"
                                                onsubmit="return confirm('Réactiver ce jour férié ? Il sera de nouveau exclu du calcul des délais.');">
                                                @csrf
                                                @method('PATCH')
                                                <input type="text" name="motif" class="form-control form-control-sm" maxlength="500"
                                                    placeholder="Motif de la réactivation" required aria-label="Motif de la réactivation">
                                                <button type="submit" class="btn btn-outline-success btn-sm" title="Réactiver">
                                                    <i class="fas fa-undo"></i> Réactiver
                                                </button>
                                            </form>
                                        @endif
                                    </td>
                                </tr>
                            @empty
                                <tr>
                                    <td colspan="5" class="text-center text-muted">Aucun jour férié enregistré pour {{ $annee }}.</td>
                                </tr>
                            @endforelse
                        </tbody>
                    </table>
                </div>

                <h6 class="mt-4">Historique {{ $annee }}</h6>
                <div class="table-responsive">
                    <table class="table table-sm">
                        <thead class="table-light">
                            <tr>
                                <th>Le</th>
                                <th>Action</th>
                                <th>Avant</th>
                                <th>Après</th>
                                <th>Motif</th>
                                <th>Par</th>
                            </tr>
                        </thead>
                        <tbody>
                            @forelse ($historique as $h)
                                <tr>
                                    <td class="text-nowrap">{{ $h->created_at?->format('d-m-Y H:i') }}</td>
                                    <td>{{ $h->action }}</td>
                                    <td><small>{{ $h->avant ? json_encode($h->avant, JSON_UNESCAPED_UNICODE) : '—' }}</small></td>
                                    <td><small>{{ $h->apres ? json_encode($h->apres, JSON_UNESCAPED_UNICODE) : '—' }}</small></td>
                                    <td>{{ $h->motif ?? '—' }}</td>
                                    <td>{{ $h->auteur ? $h->auteur->name.' '.$h->auteur->prenom : '—' }}</td>
                                </tr>
                            @empty
                                <tr>
                                    <td colspan="6" class="text-center text-muted">Aucun historique.</td>
                                </tr>
                            @endforelse
                        </tbody>
                    </table>
                </div>

            </div>
        </div>
    </div>
@endsection
