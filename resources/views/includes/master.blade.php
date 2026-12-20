<!DOCTYPE html>
<html lang="{{ str_replace('_', '-', app()->getLocale()) }}">

<head>
    <meta charset="utf-8" />
    <meta name="viewport" content="width=device-width, initial-scale=1, shrink-to-fit=no" />
    <meta name="description" content="" />
    <meta name="author" content="" />
    <title>GESTOK-BSIC</title>
    <!-- Favicon-->
    @include('partials.public.styles')
    @stack('styles')
    {{-- Les scripts poussés (@push('scripts')) sont émis UNE seule fois, en bas
         de page après jQuery (ils l'étaient aussi ici, avant jQuery : erreur
         « $ is not defined » et double exécution). --}}
</head>

<body class="page-gestock" style="background-color: #edf4f4;">
    <div class="d-flex" id="wrapper">
        <!-- Sidebar-->
        @include('partials.public.sidebar')

        <!-- Page content wrapper-->
        <div id="page-content-wrapper">
            <!-- Top navigation-->
            @include('partials.public.navbar')

            <!-- CONTENU PRINCIPAL -->
            <div class="container-fluid zone-contenu">

                @if (session('error'))
                    <div class="alert alert-danger">
                        {{ session('error') }}
                    </div>
                @endif

                @if (session('success'))
                    <div class="alert alert-success m-3">
                        {{ session('success') }}
                    </div>
                @endif

                {{-- A1 : message d'accompagnement (après la création d'une demande uniquement). --}}
                @if (session('accompagnement'))
                    <div class="alert alert-info m-3 mt-0" role="status">
                        <i class="fas fa-info-circle"></i> {{ session('accompagnement') }}
                    </div>
                @endif

                @if (session('warning'))
                    <div class="alert alert-warning m-3">
                        {{ session('warning') }}
                    </div>
                @endif

                @if (session('info'))
                    <div class="alert alert-info m-3" role="status">
                        <i class="fas fa-info-circle"></i> {{ session('info') }}
                    </div>
                @endif

                @yield('content')
            </div>

        </div>
    </div>

    {{-- Pied de page commun : après la barre latérale et le contenu, sur toute
         la largeur de la fenêtre (jamais recouvert par la barre latérale). --}}
    @include('partials.public.footer')

    <!-- Bootstrap core JS-->

    @include('partials.public.scripts')

    @stack('scripts')

    {{-- Visionneuse PDF centralisée (tous les modules) --}}
    @include('partials.public.visionneuse-pdf')


</body>




</html>
