{{--
    Refonte : formulaire commun d'un type d'article (création et modification).
    Complément E5 : code contrôlé côté serveur (CodificationArticle) ; en
    modification, jamais transformé automatiquement et verrouillé dès que des
    articles portent son préfixe ; un ancien code non conforme se régularise ici.
--}}
@php
    $enModification = isset($typeArticle) && $typeArticle !== null;
    $codeVerrouille = $enModification && ($codeConforme ?? true) && ($articlesCodifies ?? 0) > 0;
    $longueurMax = $enModification
        ? max(\App\Articles\CodificationArticle::LONGUEUR_MAX_CODE_TYPE, mb_strlen((string) $typeArticle->code))
        : \App\Articles\CodificationArticle::LONGUEUR_MAX_CODE_TYPE;
@endphp
<x-formulaire.erreurs />
<x-formulaire.mention-requis />

<x-formulaire.section titre="Identification du type d’article" icone="fa-cubes">
    @if ($enModification && ! ($codeConforme ?? true))
        <div class="alert alert-warning py-2 mb-3" id="code-type-non-conforme">
            Code actuel non conforme ({{ \App\Articles\CodificationArticle::raisonNonConformiteType($typeArticle->code) }}) :
            aucun article ne peut être codifié avec ce type tant que le code n'est pas régularisé.
            Saisissez un code conforme (majuscules, chiffres, tirets intérieurs) puis enregistrez.
            @if (($articlesCodifies ?? 0) > 0)
                {{ $articlesCodifies }} article(s) garderont leur code actuel.
            @endif
        </div>
    @endif

    <div class="row">
        <x-formulaire.champ nom="code" id="code" label="Code du type d’article" requis col="col-md-4">
            <input type="text" id="code" name="code" required maxlength="{{ $longueurMax }}" aria-describedby="code_aide_specifique"
                class="form-control @if (! $codeVerrouille) text-uppercase @endif @error('code') is-invalid @enderror"
                value="{{ old('code', $typeArticle->code ?? '') }}"
                @if ($codeVerrouille) readonly @else pattern="[A-Za-z0-9](?:[A-Za-z0-9\-]*[A-Za-z0-9])?" title="Lettres, chiffres et tirets intérieurs, sans espace ni underscore" @endif>
            @if ($codeVerrouille)
                <div class="form-text" id="code-type-verrouille">Code verrouillé : {{ $articlesCodifies }} article(s) utilisent le préfixe « {{ \App\Articles\CodificationArticle::prefixe($typeArticle) }} ».</div>
            @else
                <div class="form-text" id="code_aide_specifique">Majuscules, chiffres et tirets intérieurs, sans espace ni underscore (ex. ARTIMP). Il sert de préfixe aux codes des articles de ce type (ARTIMP_001).</div>
            @endif
        </x-formulaire.champ>

        <x-formulaire.champ nom="libelle" id="libelle" label="Libellé du type d’article" requis col="col-md-8">
            <input type="text" id="libelle" name="libelle" maxlength="255" required placeholder="Ex. : Stylos"
                class="form-control @error('libelle') is-invalid @enderror" value="{{ old('libelle', $typeArticle->libelle ?? '') }}">
        </x-formulaire.champ>
    </div>

    <div class="row">
        <x-formulaire.champ nom="description" id="description" label="Description" col="col-12">
            <textarea id="description" name="description" rows="3" placeholder="Description du type d’article"
                class="form-control @error('description') is-invalid @enderror">{{ old('description', $typeArticle->description ?? '') }}</textarea>
        </x-formulaire.champ>
    </div>
</x-formulaire.section>
