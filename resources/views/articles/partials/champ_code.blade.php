{{--
    Lot E5 : saisie du code article = préfixe du type (code du type + « _ »),
    non modifiable, actualisé au changement de type, + suffixe saisi.
    Le serveur recontrôle tout (App\Articles\CodificationArticle).

    Paramètres : $typeArticles, $typeSelectionne (id), $article (null à la création).
--}}
@php
    $typeCourant = $typeArticles->firstWhere('id', (int) $typeSelectionne);
    $suffixeActuel = $article ? \App\Articles\CodificationArticle::suffixe($article->code, $article->typeArticle) : null;
    // Code existant non conforme (antérieur à la règle) : conservé tant que
    // l'utilisateur ne demande pas explicitement sa mise en conformité.
    $codeAncien = $article && $suffixeActuel === null;
    $recodifier = old('recodifier') || ($codeAncien && $errors->has('code_suffixe'));
@endphp

<label class="form-label" for="code_suffixe">Code <span class="marque-requis" aria-hidden="true">*</span><span class="visually-hidden"> (obligatoire)</span></label>

@if ($codeAncien)
    <div class="mb-2" id="code-ancien">
        <input type="text" class="form-control bg-light" value="{{ $article->code }}" readonly aria-label="Code actuel">
        <small class="text-muted">Code enregistré avant la codification par type : il est conservé tel quel.</small>
        <div class="form-check mt-1">
            <input class="form-check-input" type="checkbox" value="1" id="recodifier" name="recodifier" @checked($recodifier)>
            <label class="form-check-label" for="recodifier">Mettre ce code en conformité (préfixe du type + code spécifique)</label>
        </div>
    </div>
@endif

<div class="input-group @if ($codeAncien && ! $recodifier) d-none @endif" id="groupe-code">
    <span class="input-group-text fw-bold" id="prefixe-code"
        title="Préfixe imposé par le type d’article">{{ $typeCourant ? \App\Articles\CodificationArticle::prefixe($typeCourant) : 'Choisir un type_' }}</span>
    <input type="text" id="code_suffixe" name="code_suffixe" maxlength="200"
        class="form-control text-uppercase @error('code_suffixe') is-invalid @enderror"
        value="{{ old('code_suffixe', $suffixeActuel) }}"
        placeholder="Code spécifique (ex. 001, PAPIER)"
        pattern="[A-Za-z0-9](?:[A-Za-z0-9\-]*[A-Za-z0-9])?"
        title="Lettres, chiffres et tirets intérieurs"
        aria-describedby="prefixe-code"
        @if ($codeAncien && ! $recodifier) disabled @else required @endif>
    @error('code_suffixe')
        <div id="code_suffixe_erreur" class="invalid-feedback" role="alert">{{ $message }}</div>
    @enderror
</div>
<small class="text-muted d-block" id="apercu-code">
    Code final : <strong id="code-final">{{ $typeCourant ? \App\Articles\CodificationArticle::prefixe($typeCourant).old('code_suffixe', $suffixeActuel) : '—' }}</strong>
</small>

@push('scripts')
    <script>
        $(function() {
            const $type = $('select[name="type_article_id"]');
            const $suffixe = $('#code_suffixe');

            function prefixe() {
                const code = $type.find('option:selected').data('code');
                return code ? code + '_' : 'Choisir un type_';
            }

            function actualiser() {
                const p = prefixe();
                $('#prefixe-code').text(p);
                const s = ($suffixe.val() || '').trim().toUpperCase();
                $('#code-final').text(p.startsWith('Choisir') ? '—' : p + s);
            }

            const typeInitial = String($type.val() || '');
            $type.on('change', function() {
                // Code ancien : un changement de type impose un code conforme au nouveau type.
                if ($('#recodifier').length && String($type.val() || '') !== typeInitial && !$('#recodifier').prop('checked')) {
                    $('#recodifier').prop('checked', true).trigger('change');
                }
                actualiser();
            });
            $suffixe.on('input', actualiser);
            $('#recodifier').on('change', function() {
                const actif = this.checked;
                $('#groupe-code').toggleClass('d-none', !actif);
                $suffixe.prop('disabled', !actif).prop('required', actif);
            });
            actualiser();
        });
    </script>
@endpush
