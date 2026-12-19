{{-- Lot E4 : ligne de la liste des commandes, commune à tous les onglets. --}}
<tr>

    <td>{{ $numero }}</td>

    <td>{{ $commande->numero_bon_commande }}</td>

    <td>{{ $commande->fournisseur->nom ?? '' }}</td>

    {{-- <td>{{ $commande->montant }}</td> --}}

    <td data-order="{{ $commande->date }}">@dateJour($commande->date)</td>

    <!-- VALIDATION -->
    <td>
        @if ($commande->estCloturee())
            {{-- Lot I : commande soldée ou annulée --}}
            <span class="badge bg-success">Validée</span>
            <span class="badge {{ $commande->statut === \App\Models\Commande::STATUT_SOLDEE ? 'bg-warning text-dark' : 'bg-dark' }}">{{ $commande->statut }}</span>
        @elseif ($commande->validation)
            <span class="badge bg-success">Validée</span>
        @elseif ($commande->statut === \App\Models\Commande::STATUT_PRETE)
            <span class="badge bg-warning text-dark">À valider</span>
        @else
            {{-- Lot C : visible seulement des préparateurs (C1). --}}
            <span class="badge bg-secondary">En préparation</span>
            @if ($commande->derniere_action_journal === \App\Commandes\JournalCommandes::REJET)
                <span class="badge bg-danger">Rejetée</span>
            @endif
        @endif
    </td>

    <!-- LIVRAISON -->
    <td>

        @if ($commande->articles->sum('quantite_livree') == 0)
            <span class="badge bg-danger">

                En attente

            </span>
        @elseif($commande->articles->sum('quantite_restante') > 0)
            <span class="badge bg-warning">

                Partielle

            </span>
        @else
            <span class="badge bg-success">

                Receptionnée

            </span>
        @endif

    </td>

    <td>
        {{-- Consultation : capacité voir-commandes (y compris Consultant) --}}
        @if (auth()->user()->can('voir-commandes'))
            <!-- VOIR -->
            <a href="{{ route('commandes.show', $commande) }}" title="Détail"
                class="btn btn-info btn-sm">
                <i class="fas fa-eye"></i>
            </a>
        @endif
        @if (
            $commande->user_id == auth()->id() ||
                auth()->user()->hasAnyRole(['SuperAdmin', 'Gestionnaire']))
            <!-- EDIT -->
            {{-- Q2 : modification seulement « En préparation ». --}}
            @if ($commande->estModifiable())
                <a href="{{ route('commandes.edit', $commande) }}" title="Editer"
                    class="btn btn-warning btn-sm">
                    <i class="fas fa-edit"></i>
                </a>
            @else
                <button class="btn btn-secondary btn-sm" disabled>
                    <i class="fas fa-lock"></i>
                </button>
            @endif
        @endif
        @role('SuperAdmin')
            <!-- SUPPRIMER -->
            @if (!$commande->validation)
                <form action="{{ route('commandes.destroy', $commande) }}" method="POST"
                    style="display:inline-block">

                    @csrf
                    @method('DELETE')
                    <input type="hidden" name="motif_archivage" value="">

                    <button type="button" title="Archiver" class="btn btn-danger btn-sm"
                        onclick="confirmArchivage(this.form, 'Archiver la commande')">
                        <i class="fas fa-archive"></i>
                    </button>

                </form>
            @endif
        @endrole

        @php
            $actionsCommande = \App\Interface\ActionsCommande::pour(auth()->user(), $commande);
        @endphp

        <!-- VALIDER -->
        {{-- E1.3 et E3 : mêmes règles que le détail (ActionsCommande) ; décision 3.6 :
             jamais la validation ni le rejet de sa propre soumission. --}}
        @if ($actionsCommande['valider'])
            <form action="{{ route('commandes.valider', $commande) }}"
                method="POST" style="display:inline-block">
                @csrf
                <button type="button" title="Valider" class="btn btn-success btn-sm"
                    onclick="confirmAction(this.form, 'Confirmer la validation de cette commande ?')">
                    <i class="fas fa-check"></i>
                </button>
            </form>
        @endif

        <!-- REJETER -->
        {{-- E3 : même route et même mécanisme que le détail (CommandeController::rejeter),
             fenêtre de motif unique pour toute la liste. --}}
        @if ($actionsCommande['rejeter'])
            <button type="button" title="Rejeter" class="btn btn-danger btn-sm btn-rejet-commande"
                data-bs-toggle="modal" data-bs-target="#rejetCommandeModal"
                data-url="{{ route('commandes.rejeter', $commande) }}"
                data-numero="{{ $commande->numero_bon_commande }}">
                <i class="fas fa-times"></i>
            </button>
        @endif

        <!-- LIVRER -->
        {{-- A1 (décision validée) : réception réservée au Gestionnaire --}}
        @if ($actionsCommande['receptionner'])
            <button class="btn btn-primary btn-sm" title="Réceptionner" data-bs-toggle="modal"
                data-bs-target="#livrer{{ $commande->ulid }}">
                <i class="fas fa-box-open"></i>
            </button>
            @include('commandes.partials.reception', ['commande' => $commande])
        @endif
    </td>

</tr>
