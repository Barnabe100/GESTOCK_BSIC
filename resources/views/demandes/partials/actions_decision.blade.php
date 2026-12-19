{{--
    Lots A3, A5 et E1 : actions disponibles depuis le DÉTAIL de la demande,
    placées après le tableau des articles (E1.1), présentées de façon
    homogène (E1.2). La liste des actions vient de App\Interface\ActionsDemande
    (E1.3), qui reprend les règles des routes ; les routes gardent leurs
    contrôles serveur (politiques, statut, motif obligatoire, transaction),
    seule protection réelle. Jamais de décision sur sa propre demande.
--}}
@php
    $u = auth()->user();
    $a = \App\Interface\ActionsDemande::pour($u, $demande);
    $peutSuperieur = $a['valider_superieur'] || $a['rejeter_superieur'];
    $peutGestionnaire = $a['valider_gestionnaire'];
    $peutFinale = $a['valider_finale'] || $a['rejeter_finale'];
    $peutRejeter = $a['rejeter_superieur'] || $a['rejeter_gestionnaire'] || $a['rejeter_finale'];
    $peutConfirmer = $a['confirmer_reception'];
    $dejaAccordee = $demande->articles->whereNotNull('quantite_accordee')->isNotEmpty();
@endphp

@include('partials.zone-actions')

@if (in_array(true, $a, true))
    <div class="card mt-3 border-primary" id="actions-demande">
        <div class="card-header bg-light">
            <strong>Actions disponibles</strong>
            <small class="text-muted">· étape : {{ $demande->statut }}</small>
        </div>
        <div class="card-body zone-actions">

            @if ($a['modifier'])
                <a href="{{ route('demandes.edit', $demande) }}" class="btn btn-warning" data-action="modifier">
                    <i class="fas fa-edit"></i> Modifier
                </a>
            @endif

            @if ($a['soumettre'])
                <form action="{{ route('demandes.soumettre', $demande) }}" method="POST">
                    @csrf
                    @method('PUT')
                    <button type="button" class="btn btn-primary" data-action="soumettre"
                        onclick="confirmAction(this.form,'Soumettre cette demande au supérieur ?')">
                        <i class="fas fa-paper-plane"></i> Soumettre la demande
                    </button>
                </form>
            @endif

            {{-- Supérieur hiérarchique --}}
            @if ($a['valider_superieur'])
                <form action="{{ route('demandes.valider.superieur', $demande) }}" method="POST">
                    @csrf
                    @method('PUT')
                    <button type="button" class="btn btn-success" data-action="valider"
                        onclick="confirmAction(this.form, 'Confirmer la validation de cette demande ?')">
                        <i class="fas fa-check"></i> Valider
                    </button>
                </form>
            @endif

            {{-- Gestionnaire : saisie des quantités accordées puis transmission --}}
            @if ($a['valider_gestionnaire'])
                <button type="button" class="btn btn-success" data-action="valider" data-bs-toggle="modal" data-bs-target="#decisionGestionnaireModal">
                    <i class="fas fa-check"></i> Valider
                </button>
            @endif

            {{-- Valideur final --}}
            @if ($a['valider_finale'])
                <form action="{{ route('demandes.validation.finale', $demande) }}" method="POST">
                    @csrf
                    @method('PUT')
                    <button type="button" class="btn btn-success" data-action="valider"
                        onclick="confirmAction(this.form, 'Confirmer la validation finale de cette demande ?')">
                        <i class="fas fa-check"></i> Valider
                    </button>
                </form>
            @endif

            @if ($peutRejeter)
                <button type="button" class="btn btn-danger" data-action="rejeter" data-bs-toggle="modal" data-bs-target="#rejetDetailModal">
                    <i class="fas fa-times"></i> Rejeter
                </button>
            @endif

            {{-- Demandeur : acceptation des quantités accordées (même route que « Mes demandes ») --}}
            @if ($a['accepter_quantites'])
                <form action="{{ route('demandes.valider.demandeur', $demande) }}" method="POST">
                    @csrf
                    @method('PUT')
                    <button class="btn btn-success" data-action="accepter">
                        <i class="fas fa-check-circle"></i> Accepter les quantités
                    </button>
                </form>
            @endif

            {{-- E1.3 : livraison, comme dans la liste « En attente livraison » --}}
            @if ($a['livrer'])
                <form action="{{ route('demandes.livrer', $demande) }}" method="POST">
                    @csrf
                    <button type="button" class="btn btn-success" data-action="livrer"
                        onclick="confirmAction(this.form, 'Confirmer la livraison de cette demande ?')">
                        <i class="fas fa-truck"></i> Livrer
                    </button>
                </form>
            @endif

            {{-- A5 : confirmation de réception (demandeur, ou collègue de la même agence ou du même département) --}}
            @if ($peutConfirmer)
                <button type="button" class="btn btn-success" data-action="confirmer-reception" data-bs-toggle="modal" data-bs-target="#receptionDetailModal">
                    <i class="fas fa-check-circle"></i>
                    {{ (int) $demande->user_id === (int) $u->id ? 'Confirmer la réception' : 'Confirmer la réception pour '.trim(($demande->user->prenom ?? '').' '.($demande->user->name ?? '')) }}
                </button>
            @endif

            @if ($a['archiver'])
                <form action="{{ route('demandes.destroy', $demande) }}" method="POST">
                    @csrf
                    @method('DELETE')
                                            <input type="hidden" name="motif_archivage" value="">
                    <button type="button" class="btn btn-danger" data-action="archiver" onclick="confirmArchivage(this.form)">
                        <i class="fas fa-archive"></i> Archiver
                    </button>
                </form>
            @endif
        </div>
    </div>

    {{-- Rejet : une seule fenêtre, adressée à la route de l'étape courante --}}
    @if ($peutRejeter)
        @php
            [$routeRejet, $champMotif] = $a['rejeter_superieur']
                ? ['demandes.rejeter.superieur', 'commentaire']
                : ($a['rejeter_gestionnaire'] ? ['demandes.rejeter.gestionnaire', 'commentaire'] : ['demandes.rejet.finale', 'motif_rejet']);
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
