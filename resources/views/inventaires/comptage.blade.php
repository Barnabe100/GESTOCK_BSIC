@extends('includes.master')

@section('title', 'Comptage '.$inventaire->reference)

@section('content')
    <div class="container-fluid mt-4">
        <div class="card shadow-sm">
            <div class="card-header bg-primary text-white d-flex justify-content-between align-items-center flex-wrap gap-2">
                <h5 class="mb-0">Comptage — {{ $inventaire->reference }} <small>({{ $inventaire->libelleType() }})</small></h5>
                @include('inventaires.partials.statut')
            </div>
            <div class="card-body">
                @include('inventaires.partials.erreurs')
                @include('inventaires.partials.dernier-rejet')

                <div class="alert alert-info small">
                    <i class="fas fa-info-circle"></i>
                    Saisissez la quantité <strong>dès que l’article est compté</strong> : le stock théorique (registre) et le stock opérationnel sont figés à l’instant de l’enregistrement, et les mouvements ultérieurs ne modifient pas l’écart constaté.
                    Un champ vide n’est jamais compté comme zéro. Pour recompter un article sans changer la quantité, cochez « Recompter ».
                    <strong>Tout écart non nul exige un motif</strong> ({{ \App\Inventaires\AnalyseInventaire::MOTIF_ECART_MIN }} caractères au moins) ; si un recomptage change l’écart, l’ancien motif est effacé et doit être ressaisi.
                </div>
                @unless ($inventaire->dansLaPeriode())
                    <div class="alert alert-warning">La date du jour est hors de la période de comptage (@dateJour($inventaire->date_debut) au @dateJour($inventaire->date_fin)) : la saisie sera refusée. Modifiez la période depuis le détail de l’inventaire.</div>
                @endunless

                @include('inventaires.partials.recapitulatif')

                <div class="d-flex flex-wrap gap-2 mb-2 align-items-center">
                    <input type="search" id="recherche-comptage" class="form-control form-control-sm" style="max-width: 20rem" placeholder="Rechercher un article" aria-label="Rechercher un article">
                    <div class="btn-group btn-group-sm" role="group" aria-label="Filtrer">
                        <button type="button" class="btn btn-primary filtre-comptage" data-filtre="tous">Tous</button>
                        <button type="button" class="btn btn-outline-primary filtre-comptage" data-filtre="non-compte">Non comptés</button>
                        <button type="button" class="btn btn-outline-primary filtre-comptage" data-filtre="ecart">Avec écart</button>
                        <button type="button" class="btn btn-outline-primary filtre-comptage" data-filtre="bloquant">À recompter</button>
                    </div>
                    <button type="button" id="enregistrer-modifications" class="btn btn-success btn-sm ms-auto" disabled>
                        <i class="fas fa-save"></i> Enregistrer toutes les modifications (<span id="nb-modifications">0</span>)
                    </button>
                </div>

                <div class="table-responsive">
                    <table class="table table-bordered table-sm align-middle" id="tableau-comptage">
                        <thead style="background-color: #c3c3ee;">
                            <tr>
                                <th>Article</th>
                                <th class="text-end" title="Stock disponible actuel (projection)">Stock opérationnel</th>
                                <th class="text-end" title="Stock initial + mouvements, actuel">Stock théorique</th>
                                <th style="min-width: 8rem">Quantité physique</th>
                                <th>Dernier comptage</th>
                                <th style="min-width: 12rem">Motif d'écart</th>
                                <th style="min-width: 12rem">Régularisation de projection</th>
                                <th></th>
                            </tr>
                        </thead>
                        <tbody>
                            @foreach ($lignes as $ligne)
                                @php
                                    $c = $controles[$ligne->id] ?? null;
                                    $registre = $registres[$ligne->article_id] ?? 0;
                                    $projection = $projections[$ligne->article_id] ?? 0;
                                    $cats = [$ligne->estComptee() ? 'compte' : 'non-compte'];
                                    if ($ligne->estComptee() && (int) $ligne->ecart !== 0) { $cats[] = 'ecart'; }
                                    if ($c && $c['bloquant']) { $cats[] = 'bloquant'; }
                                    $f = 'ligne-'.$ligne->id;
                                @endphp
                                <tr data-ligne="{{ $ligne->id }}" data-categories="{{ implode(' ', $cats) }}" data-recherche="{{ mb_strtolower($ligne->article_code.' '.$ligne->article_libelle) }}"
                                    @class(['table-warning' => ! $ligne->estComptee(), 'table-danger' => $c && $c['bloquant']])>
                                    <td><span class="fw-semibold">{{ $ligne->article_libelle }}</span><br><small class="text-muted">{{ $ligne->article_code }}</small></td>
                                    <td class="text-end">{{ $projection }}</td>
                                    <td class="text-end">{{ $registre }}
                                        @if ($projection !== $registre)<br><span class="badge bg-warning text-dark" title="Écart entre stock opérationnel et registre">{{ $projection - $registre > 0 ? '+' : '' }}{{ $projection - $registre }}</span>@endif
                                    </td>
                                    <td>
                                        <input form="{{ $f }}" type="number" min="0" step="1" inputmode="numeric" class="form-control form-control-sm champ-saisie"
                                            name="saisies[{{ $ligne->id }}][quantite]" value="{{ $ligne->quantite_physique }}" aria-label="Quantité physique de {{ $ligne->article_libelle }}">
                                        @if ($ligne->estComptee())
                                            <div class="form-check mt-1">
                                                <input form="{{ $f }}" class="form-check-input champ-saisie" type="checkbox" value="1" name="saisies[{{ $ligne->id }}][recompter]" id="recompter-{{ $ligne->id }}">
                                                <label class="form-check-label small" for="recompter-{{ $ligne->id }}">Recompter</label>
                                            </div>
                                        @endif
                                    </td>
                                    <td class="small">
                                        @if ($ligne->estComptee())
                                            <strong>{{ $ligne->quantite_physique }}</strong> (théorique {{ $ligne->stock_theorique }},
                                            écart <span @class(['text-danger' => $ligne->ecart < 0, 'text-primary' => $ligne->ecart > 0])>{{ $ligne->ecart > 0 ? '+' : '' }}{{ $ligne->ecart }}</span>)
                                            <br>@dateHeure($ligne->compte_le) — {{ trim(($ligne->compteur->prenom ?? '').' '.($ligne->compteur->name ?? '')) }}
                                            @foreach ($c['problemes'] ?? [] as $p)
                                                <div class="text-danger"><i class="fas fa-exclamation-triangle"></i> {{ $p }}</div>
                                            @endforeach
                                        @else
                                            <span class="badge bg-warning text-dark">Non comptée</span>
                                        @endif
                                    </td>
                                    @php($motifRequis = $ligne->estComptee() && (int) $ligne->ecart !== 0)
                                    <td>
                                        @if ($motifRequis)
                                            <label class="small fw-semibold text-danger mb-1" for="motif-{{ $ligne->id }}">Motif obligatoire <span aria-hidden="true">*</span></label>
                                        @endif
                                        <textarea form="{{ $f }}" id="motif-{{ $ligne->id }}" rows="1" maxlength="1000" name="saisies[{{ $ligne->id }}][motif_ecart]"
                                            @class(['form-control form-control-sm champ-saisie', 'is-invalid' => $motifRequis && ! \App\Inventaires\AnalyseInventaire::motifValable($ligne->motif_ecart)])
                                            placeholder="{{ $motifRequis ? 'Obligatoire : '.\App\Inventaires\AnalyseInventaire::MOTIF_ECART_MIN.' caractères au moins' : ($ligne->estComptee() ? 'Facultatif (écart nul)' : 'Après comptage') }}"
                                            @disabled(! $ligne->estComptee())>{{ $ligne->motif_ecart }}</textarea>
                                    </td>
                                    <td>
                                        @if ($ligne->estComptee() && (int) $ligne->ecart_projection === 0 && ! $ligne->regularisation_projection)
                                            <span class="small text-muted">Aucun écart disponible / registre à réaligner</span>
                                        @elseif ($ligne->estComptee())
                                            <input form="{{ $f }}" type="hidden" name="saisies[{{ $ligne->id }}][regularisation_presente]" value="1">
                                            <div class="form-check">
                                                <input form="{{ $f }}" class="form-check-input champ-saisie" type="checkbox" value="1" name="saisies[{{ $ligne->id }}][regularisation]" id="regul-{{ $ligne->id }}" @checked($ligne->regularisation_projection)>
                                                <label class="form-check-label small" for="regul-{{ $ligne->id }}">Aligner le stock disponible sur le registre à la validation</label>
                                            </div>
                                            <textarea form="{{ $f }}" rows="1" maxlength="1000" class="form-control form-control-sm mt-1 champ-saisie" name="saisies[{{ $ligne->id }}][motif_regularisation]" placeholder="Motif (10 caractères au moins)">{{ $ligne->motif_regularisation }}</textarea>
                                        @else
                                            <span class="small text-muted">Après comptage</span>
                                        @endif
                                    </td>
                                    <td>
                                        <form id="{{ $f }}" method="POST" action="{{ route('inventaires.comptage.enregistrer', $inventaire) }}" class="form-une-fois">
                                            @csrf
                                            <button class="btn btn-success btn-sm" title="Enregistrer cette ligne"><i class="fas fa-save"></i></button>
                                        </form>
                                    </td>
                                </tr>
                            @endforeach
                        </tbody>
                    </table>
                </div>

                @include('inventaires.partials.anti-double-clic')
                <form id="form-modifications" method="POST" action="{{ route('inventaires.comptage.enregistrer', $inventaire) }}" class="d-none">@csrf</form>

                @include('partials.zone-actions')
                <div class="zone-actions mt-3">
                    <a href="{{ route('inventaires.show', $inventaire) }}" class="btn btn-secondary"><i class="fas fa-arrow-left"></i> Retour au détail</a>
                </div>
            </div>
        </div>
    </div>
@endsection

@push('scripts')
    <script>
            // La pile « scripts » est rendue deux fois par le gabarit : exécution unique, après le chargement du DOM.
            if (!window.gestokInventaire_comptage) {
                window.gestokInventaire_comptage = true;
                document.addEventListener('DOMContentLoaded', function () {

        (function () {
            const modifiees = new Set();
            function maj() {
                document.getElementById('nb-modifications').textContent = modifiees.size;
                document.getElementById('enregistrer-modifications').disabled = modifiees.size === 0;
            }
            document.addEventListener('input', function (e) {
                if (e.target.classList.contains('champ-saisie')) { modifiees.add(e.target.closest('tr').dataset.ligne); maj(); }
                if (e.target.id === 'recherche-comptage') { filtrer(); }
            });
            document.addEventListener('change', function (e) {
                if (e.target.classList.contains('champ-saisie')) { modifiees.add(e.target.closest('tr').dataset.ligne); maj(); }
            });
            let filtre = 'tous';
            function filtrer() {
                const terme = document.getElementById('recherche-comptage').value.trim().toLowerCase();
                document.querySelectorAll('#tableau-comptage tbody tr').forEach(tr => {
                    const okFiltre = filtre === 'tous' || tr.dataset.categories.split(' ').includes(filtre);
                    const okTerme = !terme || tr.dataset.recherche.includes(terme);
                    tr.style.display = okFiltre && okTerme ? '' : 'none';
                });
            }
            document.querySelectorAll('.filtre-comptage').forEach(b => b.addEventListener('click', function () {
                document.querySelectorAll('.filtre-comptage').forEach(x => { x.classList.remove('btn-primary'); x.classList.add('btn-outline-primary'); });
                b.classList.add('btn-primary'); b.classList.remove('btn-outline-primary');
                filtre = b.dataset.filtre; filtrer();
            }));
            // Enregistrement groupé : seules les lignes modifiées sont envoyées.
            document.getElementById('enregistrer-modifications').addEventListener('click', function () {
                const form = document.getElementById('form-modifications');
                modifiees.forEach(id => {
                    document.querySelectorAll('[form="ligne-' + id + '"]').forEach(champ => {
                        if ((champ.type === 'checkbox' && !champ.checked) || champ.disabled) { return; }
                        const copie = document.createElement('input');
                        copie.type = 'hidden'; copie.name = champ.name; copie.value = champ.value;
                        form.appendChild(copie);
                    });
                });
                this.disabled = true;
                form.submit();
            });
        })();

                });
            }
        </script>
@endpush
