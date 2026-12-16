@extends('includes.master')

@section('title', 'Modifier l’inventaire')

@section('content')
    <div class="container-fluid mt-4">
        <div class="card shadow-sm">
            <div class="card-header bg-primary text-white">
                <h5 class="mb-0">Modifier l'inventaire {{ $inventaire->reference }}</h5>
            </div>
            <div class="card-body">
                @include('inventaires.partials.erreurs')
                <form method="POST" action="{{ route('inventaires.update', $inventaire) }}">
                    @csrf
                    @method('PUT')
                    <div class="row">
                        <x-champ-lecture label="Type" col="col-md-6">{{ $inventaire->libelleType() }}</x-champ-lecture>
                        <div class="col-md-3 mb-3">
                            <label class="form-label" for="date_debut">Début du comptage <span class="text-danger">*</span></label>
                            <input type="date" id="date_debut" name="date_debut" value="{{ old('date_debut', $inventaire->date_debut->format('Y-m-d')) }}" class="form-control" required>
                        </div>
                        <div class="col-md-3 mb-3">
                            <label class="form-label" for="date_fin">Fin du comptage <span class="text-danger">*</span></label>
                            <input type="date" id="date_fin" name="date_fin" value="{{ old('date_fin', $inventaire->date_fin->format('Y-m-d')) }}" class="form-control" required>
                        </div>
                        <div class="col-md-6 mb-3">
                            <label class="form-label" for="libelle">Libellé</label>
                            <input type="text" id="libelle" name="libelle" value="{{ old('libelle', $inventaire->libelle) }}" maxlength="255" class="form-control">
                        </div>
                        <div class="col-md-6 mb-3">
                            <label class="form-label" for="participants">Participants (information libre)</label>
                            <textarea id="participants" name="participants" rows="2" maxlength="2000" class="form-control">{{ old('participants', $inventaire->participants) }}</textarea>
                        </div>
                    </div>
                    <x-actions-formulaire :retour="route('inventaires.show', $inventaire)" />
                </form>
            </div>
        </div>
    </div>
@endsection
