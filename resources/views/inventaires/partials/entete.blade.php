{{-- En-tête d'un inventaire (lecture seule). --}}
<div class="row">
    <x-champ-lecture label="Référence" col="col-md-3">{{ $inventaire->reference }}</x-champ-lecture>
    <x-champ-lecture label="Type" col="col-md-3">{{ $inventaire->libelleType() }}</x-champ-lecture>
    <x-champ-lecture label="Période de comptage" col="col-md-3">@dateJour($inventaire->date_debut) au @dateJour($inventaire->date_fin)</x-champ-lecture>
    <div class="col-md-3 mb-3">
        <label class="form-label fw-bold mb-1">Statut</label>
        <div class="form-control bg-light">@include('inventaires.partials.statut')</div>
    </div>
    <x-champ-lecture label="Libellé" col="col-md-6">{{ $inventaire->libelle }}</x-champ-lecture>
    <x-champ-lecture label="Participants (information libre)" col="col-md-6" :multiligne="true">{{ $inventaire->participants }}</x-champ-lecture>
    <x-champ-lecture label="Créé par" col="col-md-3">{{ trim(($inventaire->createur->prenom ?? '').' '.($inventaire->createur->name ?? '')) }} — @dateHeure($inventaire->created_at)</x-champ-lecture>
    <x-champ-lecture label="Comptage démarré le" col="col-md-3">@if ($inventaire->comptage_demarre_le) @dateHeure($inventaire->comptage_demarre_le) @endif</x-champ-lecture>
    <x-champ-lecture label="Soumis" col="col-md-3">@if ($inventaire->soumis_le) {{ trim(($inventaire->soumetteur->prenom ?? '').' '.($inventaire->soumetteur->name ?? '')) }} — @dateHeure($inventaire->soumis_le) @endif</x-champ-lecture>
    @isset($intervenants)
        <x-champ-lecture label="Intervenants GESTOK (contrôleurs ayant agi)" col="col-md-12">{{ $intervenants->implode(', ') }}</x-champ-lecture>
    @endisset
    <x-champ-lecture label="Validé" col="col-md-3">@if ($inventaire->valide_le) {{ trim(($inventaire->validateur->prenom ?? '').' '.($inventaire->validateur->name ?? '')) }} — @dateHeure($inventaire->valide_le) @endif</x-champ-lecture>
</div>
