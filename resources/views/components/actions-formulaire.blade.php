{{--
    Lot G : boutons d'un formulaire, regroupés et homogènes (même hauteur,
    largeur minimale commune, espacement régulier, pleine largeur sur mobile).
    Action principale (enregistrement) puis Retour, immédiatement à côté.
    Usage : <x-actions-formulaire :retour="route('services.index')" />
--}}
@props(['retour', 'libelle' => 'Enregistrer', 'icone' => 'fa-save', 'retourLibelle' => 'Retour', 'classeBouton' => 'btn-success'])
@include('partials.zone-actions')
<div {{ $attributes->merge(['class' => 'zone-actions mt-2']) }}>
    <button type="submit" class="btn {{ $classeBouton }}">
        <i class="fas {{ $icone }}"></i> {{ $libelle }}
    </button>
    {{ $slot }}
    <a href="{{ $retour }}" class="btn btn-secondary">
        <i class="fas fa-arrow-left"></i> {{ $retourLibelle }}
    </a>
</div>
