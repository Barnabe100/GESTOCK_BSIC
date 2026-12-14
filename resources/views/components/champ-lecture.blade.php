{{--
    Lot G : information en lecture seule d'une page de détail (libellé
    identifiable, valeur alignée, hauteur constante même vide).
    Usage : <x-champ-lecture label="Nom" col="col-md-6">{{ $x->nom }}</x-champ-lecture>
--}}
@props(['label', 'col' => 'col-md-6', 'multiligne' => false])
<div class="{{ $col }} mb-3">
    <label class="form-label fw-bold mb-1">{{ $label }}</label>
    <div {{ $attributes->merge(['class' => 'form-control bg-light text-break']) }}
        style="min-height: calc(1.5em + .75rem + 2px);{{ $multiligne ? ' white-space: pre-line;' : '' }}">{{ $slot }}</div>
</div>
