{{--
    Styles communs des états PDF (identité visuelle existante conservée).
    $fondEntete : fond d'origine des en-têtes de colonnes de l'état (#ddd,
    #eeeeee) ou aucun fond (null), repris tel quel pour chaque état.
--}}
<style>
    body {
        font-family: "DejaVu Sans", sans-serif;
        font-size: {{ $taille ?? 10 }}px;
    }

    table {
        width: 100%;
        border-collapse: collapse;
    }

    th,
    td {
        border: 1px solid #000;
        padding: 4px;
        text-align: center;
    }

    th {
        @if (!empty($fondEntete))
        background: {{ $fondEntete }};
        @endif
        font-weight: bold;
    }

    /* En-tête commun : logo, titre centré, période. */
    table.etat-entete {
        margin-bottom: 14px;
    }

    table.etat-entete td {
        border: none;
        padding: 4px;
        vertical-align: middle;
    }

    .etat-titre {
        font-family: "DejaVu Sans", sans-serif;
        font-size: 14px;
        font-weight: bold;
        line-height: 1.3;
        color: #000;
        text-align: center;
        text-transform: uppercase;
        margin: 0;
    }

    .etat-periode {
        font-family: "DejaVu Sans", sans-serif;
        font-size: 11px;
        font-weight: bold;
        text-align: center;
        margin-top: 4px;
    }

    .ligne-groupe td {
        font-weight: bold;
        background: #f2f2f2;
        text-align: left;
    }

    .ligne-categorie td {
        font-weight: bold;
        background: #f2f2f2;
        text-align: left;
    }

    .ligne-total td {
        font-weight: bold;
        background: #dcebff;
    }

    .ligne-total-groupe td {
        font-weight: bold;
        background: #a6cdff;
    }

    .ligne-total td.libelle,
    .ligne-total-groupe td.libelle {
        text-align: left;
    }

    .aucune-donnee td {
        font-weight: bold;
        background-color: #f2f2f2;
        color: #c0392b;
        text-align: center;
    }

    .nowrap {
        white-space: nowrap;
    }

    .notes-etat {
        margin-top: 10px;
        font-size: 9px;
        font-style: italic;
    }

    .notes-etat p {
        margin: 2px 0;
    }
</style>
