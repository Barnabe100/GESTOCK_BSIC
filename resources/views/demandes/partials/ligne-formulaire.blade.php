{{--
    Refonte : une ligne « article demandé » du formulaire de demande.
    $cle : clé de la ligne (« __INDEX__ » dans le modèle d'ajout) ;
    $ligne : ['article_id' => …, 'quantite' => …] ; $articles : catalogue.
--}}
@php
    $idArticle = 'lignes_'.$cle.'_article_id';
    $idQuantite = 'lignes_'.$cle.'_quantite';
    $erreurArticle = $cle !== '__INDEX__' ? $errors->first("lignes.$cle.article_id") : null;
    $erreurQuantite = $cle !== '__INDEX__' ? $errors->first("lignes.$cle.quantite") : null;
    $choisi = (string) ($ligne['article_id'] ?? '');
@endphp
<div class="ligne-formulaire row g-2 align-items-start" data-ligne>
    <div class="col-12 col-md-7 {{ $erreurArticle ? 'a-erreur' : '' }}">
        <label for="{{ $idArticle }}" class="form-label etiquette-ligne">Article <span class="marque-requis" aria-hidden="true">*</span></label>
        <select id="{{ $idArticle }}" name="lignes[{{ $cle }}][article_id]" class="form-control article-select2"
            data-champ="article" data-placeholder="Rechercher un article du catalogue..." data-recherche="toujours"
            @if ($erreurArticle) aria-invalid="true" aria-describedby="{{ $idArticle }}_erreur" @endif>
            <option value=""></option>
            @foreach ($articles as $article)
                <option value="{{ $article->id }}" @selected($choisi !== '' && $choisi === (string) $article->id)>{{ $article->libelle }}</option>
            @endforeach
        </select>
        <div class="invalid-feedback d-none" data-erreur-doublon role="alert"></div>
        @if ($erreurArticle)
            <div id="{{ $idArticle }}_erreur" class="invalid-feedback d-block" role="alert">{{ $erreurArticle }}</div>
        @endif
    </div>
    <div class="col-8 col-md-3 {{ $erreurQuantite ? 'a-erreur' : '' }}">
        <label for="{{ $idQuantite }}" class="form-label etiquette-ligne">Quantité demandée <span class="marque-requis" aria-hidden="true">*</span></label>
        <input type="number" id="{{ $idQuantite }}" name="lignes[{{ $cle }}][quantite]" min="1" step="1" inputmode="numeric"
            class="form-control @if ($erreurQuantite) is-invalid @endif" data-champ="quantite" placeholder="Quantité"
            value="{{ is_scalar($ligne['quantite'] ?? null) ? $ligne['quantite'] : '' }}"
            @if ($erreurQuantite) aria-invalid="true" aria-describedby="{{ $idQuantite }}_erreur" @endif>
        @if ($erreurQuantite)
            <div id="{{ $idQuantite }}_erreur" class="invalid-feedback d-block" role="alert">{{ $erreurQuantite }}</div>
        @endif
    </div>
    <div class="col-4 col-md-2">
        <span class="form-label etiquette-ligne d-block" aria-hidden="true">&nbsp;</span>
        <button type="button" class="btn btn-outline-danger w-100 ligne-formulaire__retirer" data-retirer-ligne
            title="Retirer cette ligne" aria-label="Retirer cette ligne">
            <i class="fas fa-trash-alt" aria-hidden="true"></i><span class="d-none d-lg-inline"> Retirer</span>
        </button>
    </div>
</div>
