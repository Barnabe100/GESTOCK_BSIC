{{--
    A3 et A5 : décisions disponibles depuis le DÉTAIL de la demande.
    Mêmes routes, mêmes contrôles serveur que les listes (policy, statut,
    motif obligatoire, transaction) : la vue n'affiche que ce que l'utilisateur
    a le droit de faire à l'étape courante, jamais sur sa propre demande
    (les politiques decider* l'excluent, SuperAdmin compris).
--}}
@php
    $u = auth()->user();
    $peutSuperieur = $demande->statut === 'En attente supérieur'
        && ! $demande->validation_superieur
        && $u->can('deciderSuperieur', $demande);
    $peutGestionnaire = $demande->statut === 'En attente gestionnaire'
        && $demande->validation_superieur
        && ! $demande->validation_finale
        && ! $demande->livraison
        && $u->can('deciderGestionnaire', $demande);
    $peutFinale = $demande->statut === 'En attente validation finale'
        && $demande->validation_gestionnaire
        && ! $demande->validation_finale
        && ! $demande->livraison
        && $u->can('deciderFinale', $demande);
    $peutConfirmer = $u->can('confirmerReception', $demande);
    $dejaAccordee = $demande->articles->whereNotNull('quantite_accordee')->isNotEmpty();
@endphp

@if ($peutSuperieur || $peutGestionnaire || $peutFinale || $peutConfirmer)
    <div class="card mt-3 border-primary" id="actions-demande">
        <div class="card-header bg-light">
            <strong>Actions disponibles</strong>
            <small class="text-muted">· étape : {{ $demande->statut }}</small>
        </div>
        <div class="card-body d-flex flex-wrap gap-2">

            {{-- Supérieur hiérarchique --}}
            @if ($peutSuperieur)
                <form action="{{ route('demandes.valider.superieur', $demande) }}" method="POST" class="d-inline">
                    @csrf
                    @method('PUT')
                    <button type="button" class="btn btn-success"
                        onclick="confirmAction(this.form, 'Confirmer la validation de cette demande ?')">
                        <i class="fas fa-check"></i> Valider
                    </button>
                </form>
                <button type="button" class="btn btn-danger" data-bs-toggle="modal" data-bs-target="#rejetDetailModal">
                    <i class="fas fa-times"></i> Rejeter
                </button>
            @endif

            {{-- Gestionnaire : saisie des quantités accordées puis transmission --}}
            @if ($peutGestionnaire)
                <button type="button" class="btn btn-success" data-bs-toggle="modal" data-bs-target="#decisionGestionnaireModal">
                    <i class="fas fa-check"></i> Valider
                </button>
                <button type="button" class="btn btn-danger" data-bs-toggle="modal" data-bs-target="#rejetDetailModal">
                    <i class="fas fa-times"></i> Rejeter
                </button>
            @endif

            {{-- Valideur final --}}
            @if ($peutFinale)
                <form action="{{ route('demandes.validation.finale', $demande) }}" method="POST" class="d-inline">
                    @csrf
                    @method('PUT')
                    <button type="button" class="btn btn-success"
                        onclick="confirmAction(this.form, 'Confirmer la validation finale de cette demande ?')">
                        <i class="fas fa-check"></i> Valider
                    </button>
                </form>
                <button type="button" class="btn btn-danger" data-bs-toggle="modal" data-bs-target="#rejetDetailModal">
                    <i class="fas fa-times"></i> Rejeter
                </button>
            @endif

            {{-- A5 : confirmation de réception (demandeur, ou collègue de la même agence ou du même département) --}}
            @if ($peutConfirmer)
                <button type="button" class="btn btn-success" data-bs-toggle="modal" data-bs-target="#receptionDetailModal">
                    <i class="fas fa-check-circle"></i>
                    {{ (int) $demande->user_id === (int) $u->id ? 'Confirmer la réception' : 'Confirmer la réception pour '.trim(($demande->user->prenom ?? '').' '.($demande->user->name ?? '')) }}
                </button>
            @endif
        </div>
    </div>

    {{-- Rejet : une seule fenêtre, adressée à la route de l'étape courante --}}
    @if ($peutSuperieur || $peutGestionnaire || $peutFinale)
        @php
            [$routeRejet, $champMotif] = $peutSuperieur
                ? ['demandes.rejeter.superieur', 'commentaire']
                : ($peutGestionnaire ? ['demandes.rejeter.gestionnaire', 'commentaire'] : ['demandes.rejet.finale', 'motif_rejet']);
        @endphp
        <div class="modal fade" id="rejetDetailModal" tabindex="-1" aria-hidden="true">
            <div class="modal-dialog">
                <div class="modal-content">
                    <div class="modal-header bg-danger text-white">
                        <h5 class="modal-title">Motif du rejet</h5>
                        <button type="button" class="btn-close" data-bs-dismiss="modal"></button>
                    </div>
                    <form action="{{ route($routeRejet, $demande) }}" method="POST">
                        @csrf
                        @method('PUT')
                        <div class="modal-body">
                            <label for="motif-rejet-detail">Veuillez renseigner le motif (obligatoire) :</label>
                            <textarea id="motif-rejet-detail" name="{{ $champMotif }}" class="form-control" rows="4" maxlength="1000" required></textarea>
                        </div>
                        <div class="modal-footer">
                            <button type="button" class="btn btn-secondary" data-bs-dismiss="modal">Annuler</button>
                            <button class="btn btn-danger">Confirmer le rejet</button>
                        </div>
                    </form>
                </div>
            </div>
        </div>
    @endif

    @if ($peutGestionnaire)
        <div class="modal fade" id="decisionGestionnaireModal" tabindex="-1">
            <div class="modal-dialog modal-lg">
                <div class="modal-content">
                    <div class="modal-header bg-success text-white">
                        <h5>Validation gestionnaire : quantités accordées</h5>
                        <button type="button" class="btn-close" data-bs-dismiss="modal"></button>
                    </div>
                    <form action="{{ route('demandes.valider', $demande) }}" method="POST">
                        @csrf
                        @method('PUT')
                        <div class="modal-body">
                            <table class="table">
                                <thead>
                                    <tr>
                                        <th>Article</th>
                                        <th>Demandée</th>
                                        <th>Disponible</th>
                                        <th>Accordée</th>
                                    </tr>
                                </thead>
                                <tbody>
                                    @foreach ($demande->articles as $item)
                                        <tr>
                                            <td>{{ $item->article->libelle }}</td>
                                            <td>{{ $item->quantite }}</td>
                                            <td>{{ $item->article->stock_disponible }}</td>
                                            <td>
                                                <input type="number" name="quantite_accordee[{{ $item->article->id }}]"
                                                    class="form-control" min="0"
                                                    max="{{ min($item->quantite, max($item->article->stock_disponible, $item->quantite_accordee ?? 0)) }}"
                                                    value="{{ $item->quantite_accordee ?? min($item->quantite, max(0, $item->article->stock_disponible)) }}">
                                            </td>
                                        </tr>
                                    @endforeach
                                </tbody>
                            </table>
                            @if ($dejaAccordee)
                                <div class="mb-3">
                                    <label>Motif de la modification des quantités déjà accordées</label>
                                    <textarea name="motif_modification" class="form-control" rows="3" maxlength="1000"
                                        placeholder="Obligatoire si une quantité déjà accordée est modifiée"></textarea>
                                </div>
                            @endif
                        </div>
                        <div class="modal-footer">
                            <button type="button" class="btn btn-secondary" data-bs-dismiss="modal">Annuler</button>
                            <button type="submit" class="btn btn-success">Valider et transmettre au valideur final</button>
                        </div>
                    </form>
                </div>
            </div>
        </div>
    @endif

    @if ($peutConfirmer)
        <div class="modal fade" id="receptionDetailModal" tabindex="-1">
            <div class="modal-dialog">
                <div class="modal-content">
                    <div class="modal-header bg-success text-white">
                        <h5>Confirmer la réception</h5>
                        <button type="button" class="btn-close" data-bs-dismiss="modal"></button>
                    </div>
                    <form action="{{ route('demandes.confirmer.reception', $demande) }}" method="POST">
                        @csrf
                        @method('PUT')
                        <div class="modal-body">
                            <label for="commentaire-reception-detail">Votre retour (obligatoire)</label>
                            <textarea id="commentaire-reception-detail" name="commentaire" class="form-control" rows="4" maxlength="1000" required
                                placeholder="Bien reçu conforme / Quantité insuffisante / Article manquant..."></textarea>
                        </div>
                        <div class="modal-footer">
                            <button type="button" class="btn btn-secondary" data-bs-dismiss="modal">Annuler</button>
                            <button type="submit" class="btn btn-success">Confirmer la réception</button>
                        </div>
                    </form>
                </div>
            </div>
        </div>
    @endif
@endif
