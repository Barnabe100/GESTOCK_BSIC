{{-- Module de sauvegarde : navigation commune. --}}
@php
    $onglets = [
        'sauvegardes.tableau-de-bord' => ['Tableau de bord', 'fa-gauge'],
        'sauvegardes.historique' => ['Historique', 'fa-list'],
        'sauvegardes.politiques.index' => ['Politiques et rétention', 'fa-calendar-alt'],
        'sauvegardes.restaurations.index' => ['Restaurations', 'fa-undo'],
        'sauvegardes.journal' => ['Journal', 'fa-history'],
    ];
@endphp
<ul class="nav nav-tabs mb-3" role="tablist">
    @foreach ($onglets as $route => [$libelle, $icone])
        <li class="nav-item">
            <a class="nav-link {{ request()->routeIs(str_replace('.index', '.*', $route)) || request()->routeIs($route) ? 'active' : '' }}"
                href="{{ route($route) }}" @if (request()->routeIs($route)) aria-current="page" @endif>
                <i class="fas {{ $icone }}" aria-hidden="true"></i> {{ $libelle }}
            </a>
        </li>
    @endforeach
</ul>
