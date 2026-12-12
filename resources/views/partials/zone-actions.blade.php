{{-- Lot E1.2 : présentation homogène des boutons d'une zone d'actions
     (même hauteur, largeur minimale commune, alignement et espacement
     réguliers ; pleine largeur sur mobile). Couleurs et icônes inchangées. --}}
@once
    @push('styles')
        <style>
            .zone-actions { display: flex; flex-wrap: wrap; gap: .5rem; align-items: stretch; }
            .zone-actions > form { display: flex; margin: 0; }
            .zone-actions .btn { min-height: 2.5rem; min-width: 10.5rem; display: inline-flex; align-items: center; justify-content: center; gap: .4rem; white-space: nowrap; }
            @media (max-width: 575.98px) {
                .zone-actions { flex-direction: column; }
                .zone-actions > form, .zone-actions .btn { width: 100%; }
                .zone-actions .btn { white-space: normal; }
            }
        </style>
    @endpush
@endonce
