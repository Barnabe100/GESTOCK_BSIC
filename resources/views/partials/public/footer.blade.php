{{--
    Pied de page commun (gabarit includes.master). Placé après la barre
    latérale et le contenu, sur toute la largeur de la fenêtre, dans le flux
    normal de la page : en bas quand le contenu est court, après le contenu
    quand il est long, quel que soit l'état de la barre latérale. Aucune
    coordonnée n'est affichée : seules des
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
                <div class="pied-de-page-titre">GESTOCK — Gestion de Stocks</div>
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
