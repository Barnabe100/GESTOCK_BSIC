<nav class="navbar navbar-expand-lg navbar-light border-bottom" style="background-color: #6993e0;">
    <div class="container-fluid">

        <button class="btn btn-primary" id="sidebarToggle">
            <i class="fas fa-align-justify"></i>
        </button>

        <button class="navbar-toggler" type="button" data-bs-toggle="collapse" data-bs-target="#navbarSupportedContent">
            <span class="navbar-toggler-icon"></span>
        </button>

        <div class="collapse navbar-collapse" id="navbarSupportedContent">
            <ul class="navbar-nav ms-auto mt-2 mt-lg-0">
                {{-- <li class="nav-item"><a class="nav-link" href="#">Home</a></li> --}}
                @guest
                    <li class="nav-item"><a class="nav-link" href="{{ route('login') }}">Se connecter</a></li>
                @endguest
                @auth
                    {{-- Lot L2 (A-30) : notifications internes non lues. --}}
                    @php($nonLues = auth()->user()->unreadNotifications()->count())
                    <li class="nav-item me-2">
                        <a class="nav-link position-relative" href="{{ route('notifications.index') }}" title="Mes notifications" data-notifications="{{ $nonLues }}">
                            <i class="fas fa-bell"></i>
                            @if ($nonLues > 0)
                                <span class="badge bg-danger rounded-pill">{{ $nonLues }}</span>
                            @endif
                        </a>
                    </li>

                    <li class="nav-item dropdown">

                        <!-- TOGGLE -->
                        <a class="nav-link dropdown-toggle" href="#" role="button" data-bs-toggle="dropdown"
                            aria-expanded="false">

                            {{ Auth::user()->prenom }} {{ Auth::user()->name }}


                        </a>

                        <!-- MENU -->
                        <ul class="dropdown-menu dropdown-menu-end">

                            <!-- MON PROFIL : informations personnelles (prénom, nom) -->
                            <li>

                                <a class="dropdown-item" href="{{ route('mon.profil') }}">

                                    <i class="fas fa-user me-2"></i>

                                    Mon profil

                                </a>

                            </li>

                            <!-- Mon compte : authentification (changement du mot de passe uniquement) -->
                            <li>
                                <a class="dropdown-item" href="{{ route('profile.edit') }}">
                                    <i class="fas fa-key me-2"></i>
                                    Mon compte
                                </a>
                            </li>



                            <!-- SEPARATEUR -->
                            <li>
                                <hr class="dropdown-divider">
                            </li>

                            <!-- LOGOUT -->
                            <li>

                                <a class="dropdown-item text-danger" href="{{ route('logout') }}"
                                    onclick="event.preventDefault();
                                        document.getElementById('logout-form').submit();">

                                    <i class="fas fa-sign-out-alt me-2"></i>

                                    Se déconnecter

                                </a>

                            </li>

                        </ul>

                        <!-- FORM LOGOUT -->
                        <form id="logout-form" action="{{ route('logout') }}" method="POST">

                            @csrf

                        </form>

                    </li>

                    <li class="nav-item">

                    </li>
                @endauth
            </ul>
        </div>

    </div>
</nav>
