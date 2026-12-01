{{-- Au plus trois lignes sur le tableau de bord : lien vers la liste complète existante. --}}
@if (($total ?? 0) > ($affiches ?? 0))
    <div class="text-end voir-tout" data-voir-tout>
        <a href="{{ $url }}">Voir tout ({{ $total }})</a>
    </div>
@endif
