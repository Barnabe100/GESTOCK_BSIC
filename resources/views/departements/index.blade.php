@extends('includes.master')

@section('title', 'Liste des départements')

@section('content')

    <div class="container-fluid mt-4">

        <div class="card shadow-sm">

            <!-- HEADER -->
            <div class="card-header d-flex justify-content-between align-items-center bg-primary text-white">
                <h5 class="mb-0">Liste des départements</h5>

                <div class="d-flex gap-2">
                    <!-- EXCEL -->
                    <a href="{{ route('departements.export.excel') }}" class="btn btn-success btn-sm">

                        <i class="fas fa-file-excel"></i>
                        Excel
                    </a>

                    <!-- CSV -->
                    <a href="{{ route('departements.export.csv') }}" class="btn btn-info btn-sm">

                        <i class="fas fa-file-csv"></i>
                        CSV
                    </a>
                    @can('gerer-departement')
                        <a href="{{ route('departements.create') }}" class="btn btn-light btn-sm">
                            + Ajouter
                        </a>
                    @endcan
                </div>
            </div>

            <!-- BODY -->
            <div class="card-body">

                <div class="table-responsive">
                    <table class="table table-bordered table-striped datatable">

                        <thead style="background-color: #c3c3ee;">
                            <tr>
                                <th>#</th>
                                <th>Code</th>
                                <th>Nom</th>
                                <th>Agence</th>
                                <th width="180px">Actions</th>
                            </tr>
                        </thead>

                        <tbody>
                            @foreach ($departements as $key => $dep)
                                <tr>
                                    <td>{{ $key + 1 }}</td>
                                    <td>{{ $dep->code }}</td>
                                    <td>{{ $dep->nom }}</td>
                                    <td>{{ $dep->agence->nom ?? '' }}</td>

                                    <td>
                                        <a href="{{ route('departements.show', $dep->id) }}" class="btn btn-info btn-sm"
                                            title="Détail">
                                            <i class="fas fa-eye"></i>
                                        </a>

                                        <a href="{{ route('departements.edit', $dep->id) }}" class="btn btn-warning btn-sm"
                                            title="Editer">
                                            <i class="fas fa-edit"></i>
                                        </a>

                                        <form action="{{ route('departements.destroy', $dep->id) }}" method="POST"
                                            style="display:inline-block">
                                            @csrf
                                            @method('DELETE')
                                            <input type="hidden" name="motif_archivage" value="">

                                            <button type="button" title="Archiver" class="btn btn-danger btn-sm"
                                                onclick="confirmArchivage(this.form, 'Archiver le département')">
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
                <div class="card-header bg-secondary text-white"><h6 class="mb-0">Départements archivés ({{ $archives->count() }})</h6></div>
                <div class="card-body table-responsive">
                    <table class="table table-sm table-bordered mb-0">
                        <thead><tr><th>Nom</th><th>Agence</th><th width="160px">Action</th></tr></thead>
                        <tbody>
                            @foreach ($archives as $archive)
                                <tr>
                                    <td>{{ $archive->nom }}</td>
                                    <td>{{ $archive->agence->nom ?? '—' }}</td>
                                    <td>
                                        @can('gerer-departement')
                                            <form action="{{ route('departements.reactiver', $archive->id) }}" method="POST" class="d-inline">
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
