{{--
    Lots A3, C2, E1 et E3 : actions disponibles depuis le DÉTAIL d'une
    commande, après le tableau des articles, présentées de façon homogène.
    Mêmes règles que la liste (App\Interface\ActionsCommande) et mêmes routes ;
    les routes gardent leurs contrôles serveur (capacités, statut, décision
    3.6, motif obligatoire, transaction).
--}}
@php
    $a = \App\Interface\ActionsCommande::pour(auth()->user(), $commande);
    $reprise = app(\App\Commandes\JournalCommandes::class)->aDejaEteRejetee($commande);
@endphp

@include('partials.zone-actions')

@if (in_array(true, $a, true))
    <div class="card mt-3 border-primary" id="actions-commande">
        <div class="card-header bg-light"><strong>Actions disponibles</strong>
            <small class="text-muted">· étape : {{ $commande->estCloturee() ? $commande->statut : ($commande->validation ? 'Validée' : $commande->statut) }}</small></div>
        <div class="card-body zone-actions">
            @if ($a['modifier'])
                <a href="{{ route('commandes.edit', $commande) }}" class="btn btn-warning" data-action="modifier">
                    <i class="fas fa-edit"></i> Modifier
                </a>
            @endif

            @if ($a['soumettre'])
                {{-- Décision 3.6 : soumission réservée au Gestionnaire --}}
                <form action="{{ route('commandes.soumettre', $commande) }}" method="POST">
                    @csrf
                    @method('PUT')
                    <button type="button" class="btn btn-primary" data-action="soumettre"
                        onclick="confirmAction(this.form, 'Soumettre cette commande pour validation ?')">
                        <i class="fas fa-paper-plane"></i>
                        {{ $reprise ? 'Soumettre à nouveau la commande corrigée' : 'Soumettre la commande' }}
                    </button>
                </form>
            @endif

            @if ($a['valider'])
                <form action="{{ route('commandes.valider', $commande) }}" method="POST">
                    @csrf
                    <button type="button" class="btn btn-success" data-action="valider"
                        onclick="confirmAction(this.form, 'Confirmer la validation de cette commande ?')">
                        <i class="fas fa-check"></i> Valider
                    </button>
                </form>
            @endif

            @if ($a['rejeter'])
                <button type="button" class="btn btn-danger" data-action="rejeter" data-bs-toggle="modal" data-bs-target="#rejetCommandeModal">
                    <i class="fas fa-times"></i> Rejeter
                </button>
            @endif

            @if ($a['receptionner'])
                {{-- E1.3 : réception, comme dans la liste (même fenêtre, même route) --}}
                <button type="button" class="btn btn-primary" data-action="receptionner" data-bs-toggle="modal" data-bs-target="#livrer{{ $commande->ulid }}">
                    <i class="fas fa-box-open"></i> Réceptionner
                </button>
            @endif

            @if ($a['solder'])
                <button type="button" class="btn btn-warning" data-action="solder" data-bs-toggle="modal" data-bs-target="#solderCommandeModal">
                    <i class="fas fa-flag-checkered"></i> Solder
                </button>
            @endif

            @if ($a['annuler'])
                <button type="button" class="btn btn-outline-danger" data-action="annuler" data-bs-toggle="modal" data-bs-target="#annulerCommandeModal">
                    <i class="fas fa-ban"></i> Annuler la commande
                </button>
            @endif

            @if ($a['archiver'])
                <form action="{{ route('commandes.destroy', $commande) }}" method="POST">
                    @csrf
                    @method('DELETE')
                    <input type="hidden" name="motif_archivage" value="">
                    <button type="button" class="btn btn-danger" data-action="archiver" onclick="confirmArchivage(this.form, 'Archiver la commande')">
                        <i class="fas fa-archive"></i> Archiver
                    </button>
                </form>
            @endif
        </div>
    </div>

    @if ($a['rejeter'])
        @include('commandes.partials.rejet_modal', ['commande' => $commande])
    @endif
    @if ($a['receptionner'])
        @include('commandes.partials.reception', ['commande' => $commande])
    @endif
    @if ($a['solder'])
        @include('commandes.partials.cloture_modal', ['commande' => $commande, 'mode' => 'solder'])
    @endif
    @if ($a['annuler'])
        @include('commandes.partials.cloture_modal', ['commande' => $commande, 'mode' => 'annuler'])
    @endif
@endif
