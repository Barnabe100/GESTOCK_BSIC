{{--
    Lot G : boutons d'une page de détail, regroupés et homogènes :
    Modifier (si fourni) puis Retour, immédiatement à côté.
    Les droits restent ceux de l'appelant : ne passer :modifier que si le
    bouton était déjà affiché à cet utilisateur.
--}}
@props(['retour', 'modifier' => null])
@include('partials.zone-actions')
<div {{ $attributes->merge(['class' => 'zone-actions mt-2']) }}>
    @if ($modifier)
        <a href="{{ $modifier }}" class="btn btn-warning">
            <i class="fas fa-edit"></i> Modifier
        </a>
    @endif
    {{ $slot }}
    <a href="{{ $retour }}" class="btn btn-secondary">
        <i class="fas fa-arrow-left"></i> Retour
    </a>
</div>
