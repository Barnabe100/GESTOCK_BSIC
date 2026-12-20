@extends('includes.master')

@section('title', 'Modifier demande')

@section('content')

    <div class="container-fluid mt-4">

        <div class="card shadow-sm">

            <div class="card-header bg-primary text-white">
                <h5 class="mb-0">Modifier la demande</h5>
            </div>

            <div class="card-body">

                {{-- Refonte : même présentation qu'à la création. La page n'est
                     accessible qu'au propriétaire, avant la validation du
                     supérieur (lignes modifiables dans ces seules conditions). --}}
                <form method="POST" action="{{ route('demandes.update', $demande) }}" data-envoi-unique>
                    @csrf
                    @method('PUT')

                    @include('demandes.partials.formulaire', [
                        'demande' => $demande,
                        'lignes' => \App\Formulaires\LignesSaisies::aAfficher($lignesInitiales),
                    ])

                    @if ($demande->statut !== 'En préparation')
                        <div class="alert alert-info small" role="status">
                            <i class="fas fa-history" aria-hidden="true"></i>
                            Demande déjà soumise : chaque ajout, modification ou retrait d’article sera inscrit à l’historique de la demande.
                        </div>
                    @endif

                    <x-actions-formulaire :retour="route('demandes.show', $demande)" libelle="Enregistrer les modifications" />

                </form>

            </div>

        </div>

    </div>

@endsection
