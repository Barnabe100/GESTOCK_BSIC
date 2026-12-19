@extends('includes.master')

@section('title', 'Liste des services')

@section('content')

    <div class="container-fluid mt-4">

        <div class="card shadow-sm">

            <div class="card-header d-flex justify-content-between align-items-center bg-primary text-white">
                <h5 class="mb-0">Liste des services</h5>

                <div class="d-flex gap-2">
                    <!-- EXCEL -->
                    <a href="{{ route('services.export.excel') }}" class="btn btn-success btn-sm">

                        <i class="fas fa-file-excel"></i>
                        Excel
                    </a>

                    <!-- CSV -->
                    <a href="{{ route('services.export.csv') }}" class="btn btn-info btn-sm">

                        <i class="fas fa-file-csv"></i>
                        CSV
                    </a>

                    @can('gerer-service')
                        <a href="{{ route('services.create') }}" class="btn btn-light btn-sm">
                            + Ajouter
                        </a>
                    @endcan
                </div>
            </div>

            <div class="card-body">

                <div class="table-responsive">
                    <table class="table table-bordered table-striped datatable">

                        <thead style="background-color: #c3c3ee;">
                            <tr>
                                <th>#</th>
                                <th>Nom</th>
                                <th>Département</th>
                                <th width="180px">Actions</th>
                            </tr>
                        </thead>

                        <tbody>
                            @foreach ($services as $key => $service)
                                <tr>
                                    <td>{{ $key + 1 }}</td>
                                    <td>{{ $service->nom }}</td>
                                    <td>{{ $service->departement->nom ?? '' }}</td>

                                    <td>
                                        <a href="{{ route('services.show', $service->id) }}" class="btn btn-info btn-sm"
                                            title="Détail">
                                            <i class="fas fa-eye"></i>
                                        </a>

                                        <a href="{{ route('services.edit', $service->id) }}" class="btn btn-warning btn-sm"
                                            title="Editer">
                                            <i class="fas fa-edit"></i>
                                        </a>

                                        <form action="{{ route('services.destroy', $service->id) }}" method="POST"
                                            style="display:inline-block">
                                            @csrf
                                            @method('DELETE')
                                            <input type="hidden" name="motif_archivage" value="">
                                            <button type="button" title="Archiver" class="btn btn-danger btn-sm"
                                                onclick="confirmArchivage(this.form, 'Archiver le service')">
                                                <i class="fas fa-trash"></i>
                                            </button>
                                        </form>
                                    </td>

                                </tr>
                            @endforeach
                        </tbody>

                    </table>
                </div>

            </div>
        </div>

    </div>

    {{-- Lot J (A-22) : entités archivées (plus aucune suppression physique), réactivables. --}}
    @if (isset($archives) && $archives->isNotEmpty())
        <div class="container-fluid mt-3">
            <div class="card shadow-sm">
                <div class="card-header bg-secondary text-white"><h6 class="mb-0">Services archivés ({{ $archives->count() }})</h6></div>
                <div class="card-body table-responsive">
                    <table class="table table-sm table-bordered mb-0">
                        <thead><tr><th>Nom</th><th>Département</th><th width="160px">Action</th></tr></thead>
                        <tbody>
                            @foreach ($archives as $archive)
                                <tr>
                                    <td>{{ $archive->nom }}</td>
                                    <td>{{ $archive->departement->nom ?? '—' }}</td>
                                    <td>
                                        @can('gerer-service')
                                            <form action="{{ route('services.reactiver', $archive->id) }}" method="POST" class="d-inline">
                                                @csrf
                                                @method('PATCH')
                                                <button type="submit" class="btn btn-outline-success btn-sm" data-action="reactiver"><i class="fas fa-undo me-1"></i>Réactiver</button>
                                            </form>
                                        @endcan
                                    </td>
                                </tr>
                            @endforeach
                        </tbody>
                    </table>
                </div>
            </div>
        </div>
    @endif

@endsection
