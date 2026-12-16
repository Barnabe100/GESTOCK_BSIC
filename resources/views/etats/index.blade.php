@extends('includes.master')

@section('title', 'États')

@section('content')

    <div class="container-fluid mt-4">

        <div class="card shadow-sm">

            <div class="card-header bg-primary text-white">

                <h5>

                    Gestion des états

                </h5>

            </div>

            <div class="card-body">

                @if (session('etat_vide'))
                    <div class="alert alert-warning" role="alert">
                        {{ session('etat_vide') }}
                    </div>
                @endif

                @if ($errors->any())
                    <div class="alert alert-danger" role="alert">
                        <ul class="mb-0">
                            @foreach ($errors->all() as $error)
                                <li>{{ $error }}</li>
                            @endforeach
                        </ul>
                    </div>
                @endif

                <div class="row">

                    @include('etats.demandes.menu')

                    {{-- @include('etats.articles.menu') --}}

                    @include('etats.stocks-periode.menu')

                </div>

            </div>

        </div>

    </div>


    @include('etats.modals.stock-periode')

    @include('etats.modals.stock-valorise')

    @include('etats.modals.entrees-stock')

    @include('etats.modals.sorties-stock')

    @include('etats.scripts.etats-stock')

    @include('etats.modals.stock-final')

    @include('etats.modals.ajustements-inventaire')

    @include('etats.modals.demandes-par-agence')
    @include('etats.modals.demandes-par-departement')

    @if ($retourEtat)
        @php
            $messageModale = $errors->any()
                ? ['classe' => 'alert-danger', 'lignes' => $errors->all()]
                : (session('etat_vide')
                    ? ['classe' => 'alert-warning', 'lignes' => [session('etat_vide')]]
                    : (session('error') ? ['classe' => 'alert-danger', 'lignes' => [session('error')]] : null));
        @endphp
        <script>
            // Retour d'une génération sans données, refusée ou en erreur : la fenêtre de
            // l'état est rouverte avec les critères saisis et le message du serveur.
            document.addEventListener('DOMContentLoaded', function() {
                var retour = @json($retourEtat);
                var message = @json($messageModale);
                var modale = document.querySelector(retour.modale);

                if (!modale || !window.bootstrap) {
                    return;
                }

                Object.keys(retour.champs).forEach(function(selecteur) {
                    var champ = modale.querySelector(selecteur);
                    if (champ) {
                        champ.value = retour.champs[selecteur];
                    }
                });

                if (message) {
                    var alerte = document.createElement('div');
                    alerte.className = 'alert ' + message.classe + ' mb-3';
                    alerte.setAttribute('role', 'alert');
                    if (message.lignes.length === 1) {
                        alerte.textContent = message.lignes[0];
                    } else {
                        var liste = document.createElement('ul');
                        liste.className = 'mb-0';
                        message.lignes.forEach(function(ligne) {
                            var li = document.createElement('li');
                            li.textContent = ligne;
                            liste.appendChild(li);
                        });
                        alerte.appendChild(liste);
                    }
                    modale.querySelector('.modal-body').prepend(alerte);
                }

                bootstrap.Modal.getOrCreateInstance(modale).show();
            });
        </script>
    @endif

@endsection
