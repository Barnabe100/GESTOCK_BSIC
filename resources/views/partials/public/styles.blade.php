<link rel="icon" href="{{ asset('assets/bsic.png') }}">
<link href="{{ asset('assets/css/styles.css') }}" rel="stylesheet">

<!-- DATATABLE-->
<link rel="stylesheet" href="{{ asset('assets/css/dataTables.bootstrap5.min.css') }}">
<!-- ICON-->
{{-- <link rel="stylesheet" href="{{ asset('assets/css/all.min.css') }}"> --}}

<!-- selection sur un champs-->
<link href="{{ asset('assets/css/select2.min.css') }}" rel="stylesheet" />
<!-- présentation commune des formulaires (sections, erreurs, lignes dynamiques) -->
<link href="{{ asset('assets/css/gestok-formulaires.css') }}" rel="stylesheet" />


<!-- FONT AWESOME-->
<link rel="stylesheet" href="{{ asset('assets/css/all.min.css') }}">
<link rel="stylesheet" href="{{ asset('assets/webfonts/brands.min.css') }}">
<link rel="stylesheet" href="{{ asset('assets/webfonts/fontawesome.min.css') }}">
<link rel="stylesheet" href="{{ asset('assets/webfonts/regular.min.css') }}">
<link rel="stylesheet" href="{{ asset('assets/webfonts/solid.min.css') }}">
<link rel="stylesheet" href="{{ asset('assets/webfonts/svg-with-js.min.css') }}">
<link rel="stylesheet" href="{{ asset('assets/webfonts/v4-font-face.min.css') }}">
<link rel="stylesheet" href="{{ asset('assets/webfonts/v4-shims.min.css') }}">
<link rel="stylesheet" href="{{ asset('assets/webfonts/v5-font-face.min.css') }}">
<!-- FONT AWESOME-->

<style>
    .dropdown-submenu {
        position: relative;
    }

    .dropdown-submenu .dropdown-menu {
        top: 0;
        left: 100%;
        margin-top: -1px;
    }
</style>

<style>
    .dropdown-submenu {
        position: relative;
    }

    .dropdown-submenu .dropdown-menu {
        top: 0;
        left: 100%;
        margin-top: -1px;
        display: none;
    }

    .dropdown-submenu:hover>.dropdown-menu {
        display: block;
    }
</style>

<style>
    .sidebar-custom {

        background-color: #9fd3fb;

    }

    .sidebar-custom .sidebar-heading {

        background-color: #8ac7f8;
    }

    .sidebar-custom .list-group-item {

        background-color: #9fd3fb;

        border: none;

        color: #000;

        font-weight: 500;

    }

    .sidebar-custom .list-group-item:hover {

        background-color: #7fc0f5;

        color: #000;
    }

    th {
        background: #ddd;
        font-weight: bold;
    }

    thead tr:first-child th {
        vertical-align: middle;
    }

    /* Listes de sélection avec recherche (Select2) : même apparence que les
       champs Bootstrap de GESTOK (hauteur, bordure, arrondi, focus), résultats
       lisibles, état invalide visible. Configuration : assets/js/gestok-select.js. */
    .select2-container--default .select2-selection--single {
        height: calc(1.5em + .75rem + 2px);
        border: 1px solid #ced4da;
        border-radius: .375rem;
        background-color: #fff;
        transition: border-color .15s ease-in-out, box-shadow .15s ease-in-out;
    }
    .select2-container--default .select2-selection--single .select2-selection__rendered {
        line-height: calc(1.5em + .75rem);
        padding-left: .75rem;
        padding-right: 3.25rem;
        color: #212529;
    }
    .select2-container--default .select2-selection--single .select2-selection__placeholder {
        color: #6c757d;
    }
    .select2-container--default .select2-selection--single .select2-selection__arrow {
        height: calc(1.5em + .75rem);
        right: .5rem;
    }
    .select2-container--default .select2-selection--single .select2-selection__clear {
        height: calc(1.5em + .75rem);
        margin-right: 1.25rem;
        color: #6c757d;
        font-size: 1.1rem;
    }
    .select2-container--default.select2-container--focus .select2-selection--single,
    .select2-container--default.select2-container--open .select2-selection--single {
        border-color: #86b7fe;
        box-shadow: 0 0 0 .25rem rgba(13, 110, 253, .25);
        outline: 0;
    }
    .select2-container--default.select2-container--disabled .select2-selection--single {
        background-color: #e9ecef;
    }
    .select2-dropdown {
        border: 1px solid #ced4da;
        border-radius: .375rem;
        box-shadow: 0 .5rem 1rem rgba(0, 0, 0, .12);
        overflow: hidden;
        z-index: 1060;
    }
    .select2-container--default .select2-search--dropdown {
        padding: .5rem;
    }
    .select2-container--default .select2-search--dropdown .select2-search__field {
        border: 1px solid #ced4da;
        border-radius: .375rem;
        padding: .375rem .75rem;
    }
    .select2-container--default .select2-search--dropdown .select2-search__field:focus {
        border-color: #86b7fe;
        outline: 0;
        box-shadow: 0 0 0 .2rem rgba(13, 110, 253, .2);
    }
    .select2-container--default .select2-results > .select2-results__options {
        max-height: 16rem;
    }
    .select2-container--default .select2-results__option {
        padding: .45rem .75rem;
    }
    /* Select2 4.1 : --selected = valeur choisie ; --highlighted = option survolée
       ou atteinte au clavier (la surbrillance l'emporte). */
    .select2-container--default .select2-results__option--selected {
        background-color: #e7f1ff;
        color: #0a58ca;
        font-weight: 600;
    }
    .select2-container--default .select2-results__option--highlighted.select2-results__option--selectable {
        background-color: #0d6efd;
        color: #fff;
    }
    .select2-container--default .select2-results__message {
        color: #6c757d;
        font-style: italic;
    }
    .is-invalid + .select2-container--default .select2-selection--single {
        border-color: #dc3545;
    }
    .form-control-sm + .select2-container--default .select2-selection--single,
    .form-select-sm + .select2-container--default .select2-selection--single {
        height: calc(1.5em + .5rem + 2px);
        font-size: .875rem;
    }
    .form-control-sm + .select2-container--default .select2-selection--single .select2-selection__rendered,
    .form-select-sm + .select2-container--default .select2-selection--single .select2-selection__rendered,
    .form-control-sm + .select2-container--default .select2-selection--single .select2-selection__arrow,
    .form-select-sm + .select2-container--default .select2-selection--single .select2-selection__arrow {
        line-height: calc(1.5em + .5rem);
        height: calc(1.5em + .5rem);
    }

    /* Colonnes « Actions » (assets/js/gestok-interface.js) : boutons alignés,
       espacés régulièrement, retour à la ligne propre sans débordement. */
    td.colonne-actions {
        white-space: normal !important;
        vertical-align: middle;
    }
    .cellule-actions {
        display: flex;
        flex-wrap: wrap;
        align-items: center;
        justify-content: flex-start;
        gap: .35rem;
        min-width: 2rem;
    }
    .cellule-actions > form,
    .cellule-actions > div:not(.modal) {
        display: inline-flex;
        margin: 0;
    }
    .cellule-actions .btn-sm {
        display: inline-flex;
        align-items: center;
        justify-content: center;
        min-width: 2rem;
        min-height: 2rem;
        margin: 0;
    }

    /* Gabarit : la page est une colonne (barre latérale + contenu, puis pied
       de page). Le bloc #wrapper occupe toute la hauteur disponible : le pied
       de page reste en bas quand le contenu est court, vient après le contenu
       quand il est long, et s'étend sur toute la largeur de la fenêtre, sous
       la barre latérale (qui ne le recouvre jamais). */
    body.page-gestock {
        display: flex;
        flex-direction: column;
        min-height: 100vh;
        margin: 0;
    }
    body.page-gestock > #wrapper {
        flex: 1 0 auto;
        width: 100%;
    }
    body.page-gestock #sidebar-wrapper {
        /* La barre latérale suit la hauteur du bloc (étirement flex) au lieu
           d'imposer 100vh, qui repoussait le pied de page hors de l'écran. */
        min-height: 0;
    }
    #page-content-wrapper {
        display: flex;
        flex-direction: column;
    }
    #page-content-wrapper > .zone-contenu {
        flex: 1 0 auto;
        padding-bottom: 1.5rem;
    }
    .pied-de-page {
        flex-shrink: 0;
        width: 100%;
        position: relative;
        z-index: 1;
        background-color: #3f4fbf;
        color: #fff;
        border-top: 4px solid #6993e0;
        font-size: .875rem;
    }
    .pied-de-page .pied-de-page-corps {
        padding: 1.25rem 1.5rem;
    }
    .pied-de-page .pied-de-page-titre {
        font-weight: 600;
        letter-spacing: .02em;
    }
    .pied-de-page .pied-de-page-sous-titre {
        opacity: .85;
    }
    .pied-de-page .pied-de-page-bas {
        border-top: 1px solid rgba(255, 255, 255, .2);
        padding: .6rem 1.5rem;
        font-size: .8rem;
        opacity: .9;
    }
    @media (max-width: 767.98px) {
        .pied-de-page .pied-de-page-corps,
        .pied-de-page .pied-de-page-bas {
            padding-left: 1rem;
            padding-right: 1rem;
            text-align: center;
        }
    }
</style>
