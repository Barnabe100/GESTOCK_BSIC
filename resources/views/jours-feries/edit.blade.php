@extends('includes.master')

@section('title', 'Modifier un jour férié')

@section('content')

    <x-formulaire.carte titre="Modifier un jour férié">
        <form method="POST" action="{{ route('jours-feries.update', $jour) }}" data-envoi-unique>
            @csrf
            @method('PUT')

            @include('jours-feries.partials.champs', ['date' => old('date', $jour->date->format('Y-m-d')), 'libelle' => old('libelle', $jour->libelle)])

            <x-actions-formulaire :retour="route('jours-feries.index', ['annee' => $jour->date->format('Y')])" />
        </form>

        {{-- JF-2 : désactivation motivée ; l'enregistrement est conservé, jamais supprimé. --}}
        <hr>
        <form method="POST" action="{{ route('jours-feries.desactiver', $jour) }}">
            @csrf
            @method('PATCH')
            <x-formulaire.section titre="Désactiver ce jour férié" icone="fa-ban"
                aide="L’enregistrement est conservé : il cesse seulement d’être pris en compte.">
                <div class="row">
                    <div class="col-12 mb-3 champ-formulaire">
                        <label for="motif_desactivation" class="form-label">Motif de la désactivation <span class="marque-requis" aria-hidden="true">*</span><span class="visually-hidden"> (obligatoire)</span></label>
                        <textarea id="motif_desactivation" name="motif" class="form-control" rows="2" maxlength="500" required></textarea>
                    </div>
                </div>
                <div class="zone-actions mb-3">
                    <button type="submit" class="btn btn-outline-danger">
                        <i class="fas fa-ban"></i> Désactiver
                    </button>
                </div>
            </x-formulaire.section>
        </form>
    </x-formulaire.carte>
@endsection
