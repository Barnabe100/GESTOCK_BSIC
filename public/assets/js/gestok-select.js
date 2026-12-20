/*
 * GESTOK — listes de sélection avec recherche (Select2, déjà présent dans
 * l'application). Une seule configuration pour tous les formulaires :
 *
 * - cibles : <select class="select2">, <select class="article-select2"> et
 *   <select data-recherche> ;
 * - aucune présélection : le texte indicatif vient de data-placeholder, à
 *   défaut du libellé de l'option vide ; une liste sans option vide garde son
 *   comportement natif (première option) ;
 * - recherche insensible aux accents et à l'ordre des mots ;
 * - textes en français ; curseur placé dans la recherche à l'ouverture ;
 * - champ de recherche affiché à partir de 8 options (data-recherche="toujours"
 *   pour l'imposer) ; bouton d'effacement seulement pour un champ facultatif ;
 * - listes dans une fenêtre modale : rattachées à la fenêtre (défilement,
 *   clavier) et réinitialisées à chaque ouverture.
 *
 * Les options restent celles calculées par le serveur : la recherche filtre
 * l'affichage, elle n'élargit jamais la liste ; les validations côté serveur
 * restent seules décisives.
 */
(function ($) {
    'use strict';

    if (!$ || !$.fn || !$.fn.select2) {
        return;
    }

    var SELECTEUR = 'select.select2, select.article-select2, select[data-recherche]';
    var SEUIL_RECHERCHE = 8;

    function normaliser(texte) {
        return (texte || '').normalize('NFD').replace(/[\u0300-\u036f]/g, '').toLowerCase();
    }

    // Chaque mot saisi doit figurer dans le libellé, dans n'importe quel ordre
    // (« awa ouedraogo » trouve « OUEDRAOGO Awa »), sans tenir compte des accents.
    function rechercher(params, data) {
        var saisie = normaliser($.trim(params.term || ''));
        if (saisie === '') {
            return data;
        }
        if (typeof data.text === 'undefined') {
            return null;
        }
        var libelle = normaliser(data.text);
        var mots = saisie.split(/\s+/);
        for (var i = 0; i < mots.length; i++) {
            if (libelle.indexOf(mots[i]) === -1) {
                return null;
            }
        }
        return data;
    }

    var LANGUE = {
        noResults: function () { return 'Aucun résultat ne correspond à votre recherche.'; },
        searching: function () { return 'Recherche…'; },
        removeAllItems: function () { return 'Effacer la sélection'; },
        removeItem: function () { return 'Retirer'; },
        errorLoading: function () { return 'Les résultats n’ont pas pu être chargés.'; },
        loadingMore: function () { return 'Chargement…'; }
    };

    function texteIndicatif($select) {
        var indicatif = $select.attr('data-placeholder');
        if (indicatif) {
            return indicatif;
        }
        var vide = $.trim($select.find('option[value=""]').first().text());
        return vide || 'Sélectionner…';
    }

    function initialiser($select) {
        if ($select.data('select2')) {
            $select.select2('destroy');
        }
        var $modale = $select.closest('.modal');
        var aUneOptionVide = $select.find('option[value=""]').length > 0;
        var toujours = $select.attr('data-recherche') === 'toujours';

        $select.select2({
            width: '100%',
            placeholder: aUneOptionVide ? texteIndicatif($select) : undefined,
            allowClear: aUneOptionVide && !$select.prop('required') && !$select.prop('disabled'),
            matcher: rechercher,
            language: LANGUE,
            minimumResultsForSearch: toujours ? 0 : SEUIL_RECHERCHE,
            dropdownParent: $modale.length ? $modale : $(document.body)
        });
    }

    window.GestokSelect = {
        initialiser: function (portee) {
            $(portee || document).find(SELECTEUR).each(function () {
                initialiser($(this));
            });
        }
    };

    $(function () {
        window.GestokSelect.initialiser(document);
    });

    // Fenêtres modales : réinitialisation à l'ouverture (largeur et rattachement corrects).
    $(document).on('shown.bs.modal', '.modal', function () {
        window.GestokSelect.initialiser(this);
    });

    // Formulaires d'ajout d'article (demande, commande) : aucun article n'est
    // présélectionné ; quantité, prix et bouton « Ajouter » (data-apres-article)
    // ne deviennent utilisables qu'après le choix explicite d'un article.
    // Le serveur refuse de toute façon une ligne sans article.
    function synchroniserAjout($form) {
        var choisi = !!$form.find('select[name="article_id"]').val();
        $form.find('[data-apres-article]').prop('disabled', !choisi);
        $form.find('[data-aide-article]').toggleClass('d-none', choisi);
    }

    $(function () {
        $('form[data-ajout-article]').each(function () {
            var $form = $(this);
            synchroniserAjout($form);
            $form.on('change', 'select[name="article_id"]', function () {
                synchroniserAjout($form);
            });
            $form.on('submit', function (e) {
                if (!$form.find('select[name="article_id"]').val()) {
                    e.preventDefault();
                    synchroniserAjout($form);
                    var $article = $form.find('select[name="article_id"]');
                    if ($article.data('select2')) {
                        $article.select2('open');
                    } else {
                        $article.trigger('focus');
                    }
                }
            });
        });
    });

    // Ouverture : le curseur est placé directement dans le champ de recherche.
    $(document).on('select2:open', function () {
        var champ = document.querySelector('.select2-container--open .select2-search__field');
        if (champ) {
            champ.focus();
        }
    });
})(window.jQuery);
