{{--
    Suivi des écarts : lignes d'un inventaire avec leur instantané de comptage
    (jamais recalculé), le contrôle de cohérence actuel éventuel et le
    mouvement généré à la validation. Filtres côté navigateur.
--}}
@php
    $filtres = ['tous' => 'Tous', 'non-compte' => 'Non comptés', 'surplus' => 'Surplus', 'manque' => 'Manques', 'conforme' => 'Conformes', 'incoherence' => 'Écart disponible / registre', 'bloquant' => 'À recompter'];
@endphp
<div class="d-flex flex-wrap gap-1 mb-2 filtres-lignes" role="group" aria-label="Filtrer les lignes">
    @foreach ($filtres as $cle => $libelle)
        <button type="button" class="btn btn-sm {{ $cle === 'tous' ? 'btn-primary' : 'btn-outline-primary' }}" data-filtre="{{ $cle }}">{{ $libelle }}</button>
    @endforeach
</div>
<div class="table-responsive">
    <table class="table table-bordered table-sm align-middle tableau-lignes" id="lignes-inventaire">
        <thead style="background-color: #c3c3ee;">
            <tr>
                <th>Article</th>
                <th>Comptage</th>
                <th class="text-end" title="Stock disponible (projection) au moment du comptage">Stock opérationnel</th>
                <th class="text-end" title="Stock initial + mouvements au moment du comptage">Stock théorique (registre)</th>
                <th class="text-end">Quantité physique</th>
                <th class="text-end">Écart physique</th>
                <th class="text-end" title="Stock opérationnel − registre au moment du comptage">Écart disponible / registre</th>
                <th>Compté le / par</th>
                <th>Motif d'écart</th>
                <th>Régularisation de projection</th>
                @if (! empty($controles))<th>Contrôle actuel</th>@endif
                @if ($inventaire->statut === \App\Models\Inventaire::VALIDE)<th>Ajustement</th>@endif
                @isset($actionsLigne)<th></th>@endisset
            </tr>
        </thead>
        <tbody>
            @forelse ($lignes as $ligne)
                @php
                    $c = $controles[$ligne->id] ?? null;
                    $nature = $ligne->natureEcart();
                    $classes = [$ligne->estComptee() ? $nature : 'non-compte'];
                    if ($ligne->estComptee() && (int) $ligne->ecart_projection !== 0) { $classes[] = 'incoherence'; }
                    if ($c && $c['bloquant']) { $classes[] = 'bloquant'; }
                @endphp
                <tr data-categories="{{ implode(' ', $classes) }}" @class(['table-warning' => ! $ligne->estComptee(), 'table-danger' => $c && $c['bloquant']])>
                    <td><span class="fw-semibold">{{ $ligne->article_libelle }}</span><br><small class="text-muted">{{ $ligne->article_code }}</small></td>
                    <td>
                        @if ($ligne->estComptee())
                            <span class="badge bg-success">Comptée</span>
                        @else
                            <span class="badge bg-warning text-dark">Non comptée</span>
                        @endif
                    </td>
                    <td class="text-end">{{ $ligne->estComptee() ? $ligne->stock_operationnel : '—' }}</td>
                    <td class="text-end">{{ $ligne->estComptee() ? $ligne->stock_theorique : '—' }}</td>
                    <td class="text-end fw-bold">{{ $ligne->estComptee() ? $ligne->quantite_physique : '—' }}</td>
                    <td class="text-end">
                        @if ($nature === 'surplus')
                            <span class="badge bg-info text-dark">+{{ $ligne->ecart }}</span>
                        @elseif ($nature === 'manque')
                            <span class="badge bg-danger">{{ $ligne->ecart }}</span>
                        @elseif ($nature === 'conforme')
                            <span class="badge bg-success">0</span>
                        @else
                            —
                        @endif
                    </td>
                    <td class="text-end">
                        @if ($ligne->estComptee())
                            <span @class(['badge bg-warning text-dark' => (int) $ligne->ecart_projection !== 0])>{{ (int) $ligne->ecart_projection > 0 ? '+' : '' }}{{ $ligne->ecart_projection }}</span>
                        @else
                            —
                        @endif
                    </td>
                    <td class="small text-nowrap">
                        @if ($ligne->estComptee())
                            @dateHeure($ligne->compte_le)<br>{{ trim(($ligne->compteur->prenom ?? '').' '.($ligne->compteur->name ?? '')) }}
                        @endif
                    </td>
                    <td class="small">
                        {{ $ligne->motif_ecart }}
                        @if ($ligne->estComptee() && (int) $ligne->ecart !== 0 && ! \App\Inventaires\AnalyseInventaire::motifValable($ligne->motif_ecart))
                            <span class="badge bg-danger">Motif obligatoire manquant</span>
                        @endif
                    </td>
                    <td class="small">
                        @if ($ligne->regularisation_projection)
                            <span class="badge bg-warning text-dark">Demandée</span> {{ $ligne->motif_regularisation }}
                            @if ($ligne->projection_apres_regularisation !== null)
                                <br>Stock disponible : {{ $ligne->projection_avant_regularisation }} → {{ $ligne->projection_apres_regularisation }}
                            @elseif ($inventaire->statut === \App\Models\Inventaire::VALIDE)
                                <br><span class="text-muted">Sans effet à la validation (stock disponible déjà égal au registre).</span>
                            @elseif ($c)
                                @if ($c['regularisation_effective'])
                                    <br><span class="regularisation-attendue">Stock disponible actuel {{ $c['projection'] }} → attendu après validation {{ $c['projection_apres'] }}</span>
                                @else
                                    <br><span class="text-muted">Sans effet si validé maintenant : stock disponible ({{ $c['projection'] }}) égal au registre.</span>
                                @endif
                            @endif
                        @endif
                    </td>
                    @if (! empty($controles))
                        <td class="small">
                            @if ($c)
                                @foreach ($c['problemes'] as $p)
                                    <div class="text-danger"><i class="fas fa-exclamation-triangle"></i> {{ $p }}</div>
                                @endforeach
                                @if ($c['mouvements_apres'] > 0)
                                    <div class="text-muted">{{ $c['mouvements_apres'] }} mouvement(s) depuis le comptage (variation {{ $c['variation_apres'] > 0 ? '+' : '' }}{{ $c['variation_apres'] }}).</div>
                                @endif
                                @if (! $c['bloquant'] && (int) $ligne->ecart !== 0)
                                    <div class="text-muted">Après ajustement : registre {{ $c['registre_apres'] }}, disponible {{ $c['projection_apres'] }}.</div>
                                @endif
                            @endif
                        </td>
                    @endif
                    @if ($inventaire->statut === \App\Models\Inventaire::VALIDE)
                        <td class="small">
                            @if ($ligne->mouvement_id)
                                {{ $ligne->ajustement > 0 ? '+' : '' }}{{ $ligne->ajustement }} (mouvement n° {{ $ligne->mouvement_id }})
                            @elseif ($ligne->estComptee())
                                Aucun (écart nul)
                            @else
                                Aucun (non comptée)
                            @endif
                        </td>
                    @endif
                    @isset($actionsLigne)
                        <td>@include($actionsLigne, ['ligne' => $ligne])</td>
                    @endisset
                </tr>
            @empty
                <tr><td colspan="13" class="text-muted">Aucun article dans cet inventaire.</td></tr>
            @endforelse
        </tbody>
    </table>
</div>
@once
    @push('scripts')
        <script>
            // La pile « scripts » est rendue deux fois par le gabarit : exécution unique, après le chargement du DOM.
            if (!window.gestokInventaire_filtresLignes) {
                window.gestokInventaire_filtresLignes = true;
                document.addEventListener('DOMContentLoaded', function () {

            document.addEventListener('click', function (e) {
                const bouton = e.target.closest('.filtres-lignes [data-filtre]');
                if (!bouton) { return; }
                const groupe = bouton.closest('.filtres-lignes');
                groupe.querySelectorAll('[data-filtre]').forEach(b => { b.classList.remove('btn-primary'); b.classList.add('btn-outline-primary'); });
                bouton.classList.add('btn-primary'); bouton.classList.remove('btn-outline-primary');
                const filtre = bouton.dataset.filtre;
                const tableau = groupe.nextElementSibling.querySelector('table');
                tableau.querySelectorAll('tbody tr[data-categories]').forEach(tr => {
                    tr.style.display = (filtre === 'tous' || tr.dataset.categories.split(' ').includes(filtre)) ? '' : 'none';
                });
            });

                });
            }
        </script>
    @endpush
@endonce
