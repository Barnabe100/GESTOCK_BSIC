{{--
    Pied de page commun (gabarit includes.master). Placé dans la zone de
    travail, à droite de la barre latérale : il suit l'état de la barre
    (ouverte, réduite, masquée sur mobile) et reste en bas de page quand le
    contenu est court. Aucune coordonnée n'est affichée : seules des
    informations officielles et vérifiables (raison sociale, application,
    version si elle est configurée, année courante).
--}}
<footer class="pied-de-page" role="contentinfo">
    <div class="pied-de-page-corps">
        <div class="row g-2 align-items-center">
            <div class="col-md-7">
                <div class="pied-de-page-titre">BSIC Burkina Faso</div>
                <div class="pied-de-page-sous-titre">Banque Sahélo-Saharienne pour l’Investissement et le Commerce</div>
            </div>
            <div class="col-md-5 text-md-end">
                <div class="pied-de-page-titre">GESTOK — Gestion de Stocks</div>
                @if (filled(config('gestok.version')))
                    <div class="pied-de-page-sous-titre">Version {{ config('gestok.version') }}</div>
                @endif
            </div>
        </div>
    </div>
    <div class="pied-de-page-bas text-md-center">
        © {{ now()->year }} BSIC Burkina Faso — Tous droits réservés.
    </div>
</footer>
