{{-- Circuit des demandes en six cases cliquables (B6, F9, G3), limité au périmètre. --}}
<div class="card shadow-sm mb-4">
    <div class="card-header bg-secondary text-white">{{ $titre }}</div>
    <div class="card-body">
        <div class="row g-2 text-center">
            @foreach ($circuit as $cle => $etape)
                <div class="col-4 col-xl-2">
                    <a href="{{ route('dashboard', ['espace' => $espace, 'etape' => $cle]) }}#circuit"
                        class="d-block border rounded py-2 text-decoration-none h-100 {{ ($etapeChoisie['cle'] ?? null) === $cle ? 'bg-primary text-white' : 'bg-light text-dark' }}">
                        <span class="fs-4 fw-bold d-block">{{ $etape['total'] }}</span>
                        <small>{{ $etape['libelle'] }}</small>
                    </a>
                </div>
            @endforeach
        </div>
        <p class="text-muted small mt-2 mb-0">Demandes non archivées. Chaque case ouvre la liste de l’étape, limitée à ce périmètre.</p>

        @if ($etapeChoisie)
            <div id="circuit" class="mt-3">
                <h6>Étape « {{ $etapeChoisie['libelle'] }} »
                    <a class="small ms-2" href="{{ route('dashboard', ['espace' => $espace]) }}">fermer</a>
                </h6>
                <table class="table table-bordered table-sm table-empilable mb-0">
                    <thead>
                        <tr><th>Numéro</th><th>Demandeur</th><th>Objet</th><th>Date</th><th></th></tr>
                    </thead>
                    <tbody>
                        @forelse ($etapeChoisie['lignes'] as $l)
                            <tr>
                                <td data-label="Numéro" class="text-nowrap">{{ $l['numero'] }}</td>
                                <td data-label="Demandeur"><span class="tronque" title="{{ $l['demandeur'] }} ({{ $l['entite'] }})">{{ $l['demandeur'] }}</span></td>
                                <td data-label="Objet"><span class="tronque" title="{{ $l['objet'] }}">{{ $l['objet'] }}</span></td>
                                <td data-label="Date" class="text-nowrap">{{ \Illuminate\Support\Carbon::parse($l['date'])->format('d/m/Y') }}</td>
                                <td data-label=""><a class="btn btn-sm btn-outline-primary" href="{{ route('demandes.show', $l['ulid']) }}">Voir</a></td>
                            </tr>
                        @empty
                            <tr><td colspan="5" class="text-center">Aucune demande à cette étape</td></tr>
                        @endforelse
                    </tbody>
                </table>
                @include('tableaux-de-bord.partials.voir-tout', ['total' => $etapeChoisie['total'], 'affiches' => count($etapeChoisie['lignes']), 'url' => $urlListe])
            </div>
        @endif
    </div>
</div>
