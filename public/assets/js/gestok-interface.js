/*
 * GESTOK — présentation commune des tableaux.
 *
 * Colonnes « Actions » : dans tout tableau dont l'en-tête de colonne est
 * « Actions » (ou « Action »), le contenu de chaque cellule est placé dans un
 * conteneur flexible (.cellule-actions) : boutons alignés horizontalement,
 * espacés régulièrement, retour à la ligne propre si la place manque, même
 * alignement d'une ligne à l'autre quel que soit le nombre de boutons.
 *
 * Les éléments sont seulement DÉPLACÉS dans le conteneur : formulaires,
 * confirmations (onclick), infobulles et droits d'affichage (déjà décidés
 * côté serveur) sont inchangés. Traitement idempotent, refait après chaque
 * rafraîchissement d'un tableau DataTables (pagination, recherche, tri).
 */
(function () {
    'use strict';

    var LIBELLES = ['actions', 'action'];

    function normaliser(texte) {
        return (texte || '').replace(/\s+/g, ' ').trim().toLowerCase();
    }

    function indexColonneActions(table) {
        var entete = table.tHead && table.tHead.rows.length ? table.tHead.rows[table.tHead.rows.length - 1] : null;
        if (!entete) {
            return -1;
        }
        for (var i = 0; i < entete.cells.length; i++) {
            if (LIBELLES.indexOf(normaliser(entete.cells[i].textContent)) !== -1) {
                return i;
            }
        }
        return -1;
    }

    function organiserCellule(cellule) {
        if (!cellule || cellule.classList.contains('colonne-actions')) {
            return;
        }
        cellule.classList.add('colonne-actions');
        // Une cellule vide (aucune action autorisée) reste vide.
        if (!cellule.querySelector('a, button, form, input, .btn, .badge, span')) {
            return;
        }
        var conteneur = document.createElement('div');
        conteneur.className = 'cellule-actions';
        while (cellule.firstChild) {
            conteneur.appendChild(cellule.firstChild);
        }
        cellule.appendChild(conteneur);
    }

    function organiserTable(table) {
        var index = indexColonneActions(table);
        if (index === -1) {
            return;
        }
        var entete = table.tHead.rows[table.tHead.rows.length - 1].cells[index];
        entete.classList.add('entete-actions');
        var largeurMax = 0;
        Array.prototype.forEach.call(table.tBodies, function (corps) {
            Array.prototype.forEach.call(corps.rows, function (ligne) {
                // Ligne « aucun résultat » (une seule cellule fusionnée) : ignorée.
                if (ligne.cells.length > index && ligne.cells.length === entete.parentNode.cells.length) {
                    organiserCellule(ligne.cells[index]);
                    largeurMax = Math.max(largeurMax, largeurSurUneLigne(ligne.cells[index]));
                }
            });
        });
        // Largeur de la colonne adaptée au plus grand nombre de boutons : sur
        // une seule ligne tant que c'est raisonnable, retour à la ligne au-delà.
        // Jamais au prix d'un débordement : si le tableau ne tient plus dans
        // son conteneur, la largeur imposée est retirée (retour à la ligne).
        if (largeurMax > 0) {
            entete.style.minWidth = Math.min(largeurMax, LARGEUR_MAX) + 'px';
            var conteneur = table.parentElement;
            if (conteneur && table.offsetWidth > conteneur.clientWidth + 1) {
                entete.style.minWidth = '';
            }
        }
    }

    var LARGEUR_MAX = 280;
    var ECART = 6;

    function largeurSurUneLigne(cellule) {
        var conteneur = cellule.querySelector('.cellule-actions');
        if (!conteneur) {
            return 0;
        }
        var total = 0;
        var n = 0;
        Array.prototype.forEach.call(conteneur.children, function (enfant) {
            if (enfant.offsetWidth > 0) {
                total += enfant.offsetWidth;
                n++;
            }
        });
        var style = window.getComputedStyle(cellule);
        return n === 0 ? 0 : Math.ceil(total + ECART * (n - 1) + parseFloat(style.paddingLeft) + parseFloat(style.paddingRight));
    }

    function organiser(portee) {
        var racine = portee && portee.querySelectorAll ? portee : document;
        var tables = racine.tagName === 'TABLE' ? [racine] : racine.querySelectorAll('table');
        Array.prototype.forEach.call(tables, organiserTable);
    }

    window.GestokInterface = { organiserActions: organiser };

    document.addEventListener('DOMContentLoaded', function () {
        organiser(document);
    });

    // Onglets (Bootstrap) : un tableau masqué ne se mesure pas ; il est
    // redimensionné à son affichage.
    document.addEventListener('shown.bs.tab', function () {
        organiser(document);
    });

    // DataTables : lignes réaffichées après pagination, recherche ou tri.
    if (window.jQuery) {
        window.jQuery(document).on('draw.dt', function (e) {
            organiser(e.target);
        });
    }
})();
