{{--
    Lot C (C2) : motif du rejet en cours, en tête du détail de la commande.
    Les actions (A3, E1, E3) sont dans commandes.partials.actions, après le
    tableau des articles.
--}}
@if ($rejetActif)
    <div class="alert alert-danger mt-3" id="rejet-commande">
        <strong>Motif du rejet (Validateur commande)</strong>
        <hr>
        {{ $rejetActif->motif }}
        <div class="small mt-2">
            Rejet du @dateHeure($rejetActif->created_at) par {{ $rejetActif->auteur ?? '—' }}.
            La commande est revenue « En préparation » : corrigez-la puis soumettez-la à nouveau.
        </div>
    </div>
@endif
