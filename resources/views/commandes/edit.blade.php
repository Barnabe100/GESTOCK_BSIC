@extends('includes.master')

@section('title', 'Modifier commande')

@section('content')

    <div class="container-fluid mt-4">

        <div class="card shadow-sm">

            <div class="card-header bg-primary text-white">
                <h5 class="mb-0">Modifier la commande</h5>
            </div>

            <div class="card-body">

                {{-- Refonte : même présentation qu'à la création. La page n'est
                     accessible que pour une commande « En préparation », non
                     validée (conditions de modification inchangées). --}}
                <form method="POST" action="{{ route('commandes.update', $commande) }}" data-envoi-unique>
                    @csrf
                    @method('PUT')

                    @include('commandes.partials.formulaire', [
                        'commande' => $commande,
                        'lignes' => \App\Formulaires\LignesSaisies::aAfficher($lignesInitiales),
                    ])

                    <x-actions-formulaire :retour="route('commandes.show', $commande)" libelle="Enregistrer les modifications" />

                </form>

            </div>

        </div>

    </div>

@endsection
