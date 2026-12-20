{{-- Refonte des formulaires : rappel commun de la marque des champs obligatoires. --}}
<p {{ $attributes->merge(['class' => 'mention-requis']) }}>
    Les champs marqués d’un <span class="marque-requis" aria-hidden="true">*</span><span class="visually-hidden">astérisque</span> sont obligatoires.
</p>
