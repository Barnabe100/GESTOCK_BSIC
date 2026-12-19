@extends('includes.master')

@section('title', 'Modifier un jour férié')

@section('content')

    <div class="container-fluid mt-4">

        <div class="card shadow-sm">

            <div class="card-header bg-primary text-white">
                <h5>Modifier un jour férié</h5>
            </div>

            <div class="card-body">

                <form method="POST" action="{{ route('jours-feries.update', $jour) }}">
                    @csrf
                    @method('PUT')

                    @include('jours-feries.partials.champs', ['date' => old('date', $jour->date->format('Y-m-d')), 'libelle' => old('libelle', $jour->libelle)])

                    <x-actions-formulaire :retour="route('jours-feries.index', ['annee' => $jour->date->format('Y')])" />

                </form>

                {{-- JF-2 : désactivation motivée ; l'enregistrement est conservé, jamais supprimé. --}}
                <hr>
                <h6>Désactiver ce jour férié</h6>
                <form method="POST" action="{{ route('jours-feries.desactiver', $jour) }}">
                    @csrf
                    @method('PATCH')
                    <div class="row">
                        <div class="col-md-12 mb-3">
                            <label for="motif_desactivation">Motif de la désactivation</label>
                            <span class="text-danger">*</span>
                            <textarea id="motif_desactivation" name="motif" class="form-control" rows="2" maxlength="500" required></textarea>
                        </div>
                    </div>
                    <button type="submit" class="btn btn-outline-danger">
                        <i class="fas fa-ban"></i> Désactiver
                    </button>
                </form>
            </div>
        </div>
    </div>
@endsection
