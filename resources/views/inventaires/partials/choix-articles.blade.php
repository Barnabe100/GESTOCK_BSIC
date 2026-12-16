{{--
    Sélection d'articles (inventaire partiel) : articles actifs et archivés
    ayant encore du stock ; ceux déjà engagés dans un autre inventaire non
    validé sont affichés mais non sélectionnables (contrôle serveur identique).
--}}
<div class="mb-2 d-flex flex-wrap gap-2 align-items-center">
    <input type="search" class="form-control form-control-sm recherche-articles" style="max-width: 22rem" placeholder="Rechercher un article (code, libellé, catégorie)" aria-label="Rechercher un article">
    <button type="button" class="btn btn-outline-secondary btn-sm cocher-visibles">Cocher les articles affichés</button>
    <button type="button" class="btn btn-outline-secondary btn-sm decocher-tous">Tout décocher</button>
    <span class="small text-muted"><span class="compteur-selection">0</span> article(s) sélectionné(s)</span>
</div>
<div class="table-responsive border rounded" style="max-height: 26rem; overflow-y: auto;">
    <table class="table table-sm table-hover align-middle mb-0 liste-articles">
        <thead class="table-light" style="position: sticky; top: 0;">
            <tr><th style="width: 2.5rem"></th><th>Article</th><th>Catégorie</th><th class="text-end">Stock disponible</th><th class="text-end">Registre</th><th>Remarque</th></tr>
        </thead>
        <tbody>
            @forelse ($articles as $a)
                <tr data-recherche="{{ mb_strtolower($a['code'].' '.$a['libelle'].' '.$a['categorie']) }}" @class(['text-muted' => $a['engage_dans']])>
                    <td>
                        <input class="form-check-input choix-article" type="checkbox" name="articles[]" value="{{ $a['id'] }}" id="article-{{ $a['id'] }}"
                            @disabled($a['engage_dans']) @checked(in_array($a['id'], old('articles', [])))>
                    </td>
                    <td><label for="article-{{ $a['id'] }}" class="mb-0">{{ $a['libelle'] }}</label><br><small class="text-muted">{{ $a['code'] }}</small></td>
                    <td>{{ $a['categorie'] }}</td>
                    <td class="text-end">{{ $a['stock_disponible'] }}</td>
                    <td class="text-end">{{ $a['registre'] }}</td>
                    <td class="small">
                        @if ($a['archive'])<span class="badge bg-secondary">Archivé avec stock</span>@endif
                        @if ($a['stock_disponible'] !== $a['registre'])<span class="badge bg-warning text-dark">Écart disponible / registre</span>@endif
                        @if ($a['engage_dans'])<span class="badge bg-dark">Engagé : {{ $a['engage_dans'] }}</span>@endif
                    </td>
                </tr>
            @empty
                <tr><td colspan="6" class="text-muted">Aucun article disponible.</td></tr>
            @endforelse
        </tbody>
    </table>
</div>
@once
    @push('scripts')
        <script>
            // La pile « scripts » est rendue deux fois par le gabarit : exécution unique, après le chargement du DOM.
            if (!window.gestokInventaire_choixArticles) {
                window.gestokInventaire_choixArticles = true;
                document.addEventListener('DOMContentLoaded', function () {

            (function () {
                function zone(el) { return el.closest('form'); }
                function compter(form) {
                    const n = form.querySelectorAll('.choix-article:checked').length;
                    form.querySelectorAll('.compteur-selection').forEach(c => c.textContent = n);
                }
                document.addEventListener('input', function (e) {
                    if (!e.target.classList.contains('recherche-articles')) { return; }
                    const terme = e.target.value.trim().toLowerCase();
                    zone(e.target).querySelectorAll('.liste-articles tbody tr[data-recherche]').forEach(tr => {
                        tr.style.display = !terme || tr.dataset.recherche.includes(terme) ? '' : 'none';
                    });
                });
                document.addEventListener('change', function (e) {
                    if (e.target.classList.contains('choix-article')) { compter(zone(e.target)); }
                });
                document.addEventListener('click', function (e) {
                    const form = e.target.closest('form');
                    if (!form) { return; }
                    if (e.target.classList.contains('cocher-visibles')) {
                        form.querySelectorAll('.liste-articles tbody tr[data-recherche]').forEach(tr => {
                            const c = tr.querySelector('.choix-article');
                            if (tr.style.display !== 'none' && c && !c.disabled) { c.checked = true; }
                        });
                        compter(form);
                    } else if (e.target.classList.contains('decocher-tous')) {
                        form.querySelectorAll('.choix-article').forEach(c => c.checked = false);
                        compter(form);
                    }
                });
                document.querySelectorAll('.liste-articles').forEach(t => compter(zone(t)));
            })();

                });
            }
        </script>
    @endpush
@endonce
