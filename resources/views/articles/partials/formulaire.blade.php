{{--
    Refonte : formulaire commun d'un article (création et modification).
    Prix et stock ne se saisissent pas ici (bouton « Gestion du stock »).
--}}
@php
    $enModification = isset($article) && $article !== null;
    $categorieChoisie = (string) old('categorie_id', $article->categorie_id ?? '');
    $typeChoisi = (string) old('type_article_id', $article->type_article_id ?? '');
@endphp
<x-formulaire.erreurs />
<x-formulaire.mention-requis />

<x-formulaire.section titre="Identification de l’article" icone="fa-box">
    <div class="row">
        <div class="col-md-6 mb-3 champ-formulaire {{ $errors->has('code_suffixe') ? 'a-erreur' : '' }}">
            @include('articles.partials.champ_code', ['typeArticles' => $typeArticles, 'typeSelectionne' => $typeChoisi, 'article' => $article])
        </div>

        <x-formulaire.champ nom="libelle" id="libelle" label="Libellé" requis col="col-md-6">
            <input type="text" id="libelle" name="libelle" maxlength="255" required
                class="form-control @error('libelle') is-invalid @enderror" value="{{ old('libelle', $article->libelle ?? '') }}">
        </x-formulaire.champ>
    </div>
</x-formulaire.section>

<x-formulaire.section titre="Classement" icone="fa-layer-group"
    aide="Le type d’article fixe le préfixe du code de l’article.">
    <div class="row">
        <x-formulaire.champ nom="categorie_id" id="categorie_id" label="Catégorie" requis col="col-md-6">
            <select id="categorie_id" name="categorie_id" required class="form-control select2"
                data-placeholder="Sélectionner une catégorie..." data-recherche="toujours">
                <option value=""></option>
                @foreach ($categories as $categorie)
                    <option value="{{ $categorie->id }}" @selected($categorieChoisie !== '' && $categorieChoisie === (string) $categorie->id)>{{ $categorie->libelle }}</option>
                @endforeach
            </select>
        </x-formulaire.champ>

        <x-formulaire.champ nom="type_article_id" id="type_article_id" label="Type d’article" requis col="col-md-6">
            <select id="type_article_id" name="type_article_id" required class="form-control select2"
                data-placeholder="Sélectionner un type d’article..." data-recherche="toujours">
                <option value=""></option>
                @foreach ($typeArticles as $typeArticle)
                    <option value="{{ $typeArticle->id }}" data-code="{{ $typeArticle->code }}"
                        @selected($typeChoisi !== '' && $typeChoisi === (string) $typeArticle->id)>{{ $typeArticle->libelle }}</option>
                @endforeach
            </select>
        </x-formulaire.champ>
    </div>
</x-formulaire.section>

<div class="alert alert-info">
    <i class="fas fa-info-circle" aria-hidden="true"></i>
    @if ($enModification)
        Les informations relatives au prix et au stock sont gérées via le bouton
        <strong>Gestion du stock</strong> depuis la liste des articles.
    @else
        Les informations relatives au prix et au stock seront renseignées
        après la création de l'article via le bouton <strong>Poursuivre ...</strong>.
    @endif
</div>
