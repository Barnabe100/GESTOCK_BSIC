{{--
    Refonte des formulaires : section homogène (titre explicite, aide
    facultative). Usage :
    <x-formulaire.section titre="Informations générales" lettre="A" icone="fa-info-circle">…</x-formulaire.section>
--}}
@props(['titre', 'lettre' => null, 'icone' => null, 'aide' => null])
<section {{ $attributes->merge(['class' => 'section-formulaire']) }}>
    <h6 class="section-formulaire__titre">
        @if ($lettre)
            <span class="section-formulaire__lettre" aria-hidden="true">{{ $lettre }}</span>
        @endif
        @if ($icone)
            <i class="fas {{ $icone }}" aria-hidden="true"></i>
        @endif
        {{ $titre }}
    </h6>
    @if ($aide)
        <p class="section-formulaire__aide">{{ $aide }}</p>
    @endif
    {{ $slot }}
</section>
