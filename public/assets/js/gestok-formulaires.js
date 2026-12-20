/*
 * GESTOK — comportements communs des formulaires de création et de
 * modification (aucune dépendance nouvelle : jQuery et Select2 déjà présents).
 *
 * 1. Accessibilité des erreurs : le champ en erreur est signalé
 *    (aria-invalid, aria-describedby) et le récapitulatif reçoit le focus.
 * 2. Lignes dynamiques ([data-lignes]) : ajout et retrait de lignes avant
 *    l'enregistrement, prix pré-rempli depuis l'article (toujours modifiable),
 *    montant de ligne, doublons signalés, récapitulatif et, pour une commande,
 *    rappel de l'enveloppe plafond saisie (jamais recalculée).
 *
 * Ces contrôles aident la saisie ; les règles décisives restent celles du
 * serveur (mêmes messages).
 */
(function ($) {
    'use strict';

    if (!$) {
        return;
    }

    var FORMAT_MONTANT = (window.Intl && Intl.NumberFormat)
        ? new Intl.NumberFormat('fr-FR', { minimumFractionDigits: 2, maximumFractionDigits: 2 })
        : null;
    var FORMAT_ENTIER = (window.Intl && Intl.NumberFormat) ? new Intl.NumberFormat('fr-FR') : null;

    function montant(valeur) {
        return FORMAT_MONTANT ? FORMAT_MONTANT.format(valeur) : valeur.toFixed(2);
    }

    function entier(valeur) {
        return FORMAT_ENTIER ? FORMAT_ENTIER.format(valeur) : String(valeur);
    }

    function nombre(valeur) {
        var texte = String(valeur === undefined || valeur === null ? '' : valeur).replace(/\s/g, '').replace(',', '.');
        var n = parseFloat(texte);
        return isNaN(n) ? 0 : n;
    }

    /* 1. Erreurs ------------------------------------------------------- */
    $(function () {
        $('[data-erreur-pour]').each(function () {
            var id = $(this).attr('data-erreur-pour');
            var champ = document.getElementById(id);
            if (!champ) {
                return;
            }
            champ.setAttribute('aria-invalid', 'true');
            var decrit = (champ.getAttribute('aria-describedby') || '').split(/\s+/).filter(Boolean);
            if (document.getElementById(id + '_erreur') && decrit.indexOf(id + '_erreur') === -1) {
                decrit.push(id + '_erreur');
            }
            champ.setAttribute('aria-describedby', decrit.join(' '));
        });

        var recap = document.querySelector('[data-recap-erreurs]');
        if (recap) {
            recap.focus({ preventScroll: false });
        }
    });

    /* 2. Lignes dynamiques --------------------------------------------- */
    function Lignes($bloc) {
        this.$bloc = $bloc;
        this.$form = $bloc.closest('form');
        this.$corps = $bloc.find('[data-corps-lignes]').first();
        this.modele = $bloc.find('template[data-modele-ligne]').get(0);
        this.avecPrix = $bloc.is('[data-avec-prix]');
        this.$plafond = $bloc.attr('data-plafond') ? $($bloc.attr('data-plafond')) : $();
        this.prochain = parseInt($bloc.attr('data-prochain-index'), 10) || 0;
        this.messageDoublon = $bloc.attr('data-message-doublon') || 'Cet article est déjà présent dans la liste.';
        this.brancher();
        this.mettreAJour();
    }

    Lignes.prototype.lignes = function () {
        return this.$corps.children('[data-ligne]');
    };

    Lignes.prototype.ajouter = function () {
        if (!this.modele) {
            return;
        }
        var html = this.modele.innerHTML.replace(/__INDEX__/g, String(this.prochain++));
        var $ligne = $($.parseHTML($.trim(html)));
        this.$corps.append($ligne);
        if (window.GestokSelect) {
            window.GestokSelect.initialiser($ligne);
        }
        this.mettreAJour();
        var $article = $ligne.find('[data-champ="article"]');
        if ($article.data('select2')) {
            $article.select2('open');
        } else {
            $article.trigger('focus');
        }
    };

    Lignes.prototype.retirer = function ($ligne) {
        var $article = $ligne.find('[data-champ="article"]');
        if ($article.data('select2')) {
            $article.select2('destroy');
        }
        $ligne.remove();
        this.mettreAJour();
        var $bouton = this.$bloc.find('[data-ajouter-ligne]').first();
        $bouton.trigger('focus');
    };

    Lignes.prototype.prixDepuisArticle = function ($ligne) {
        if (!this.avecPrix) {
            return;
        }
        var $prix = $ligne.find('[data-champ="prix"]');
        var prixArticle = $ligne.find('[data-champ="article"] option:selected').attr('data-prix');
        var sansPrix = prixArticle === undefined || prixArticle === '';
        // Prix pré-rempli depuis l'article tant qu'il n'a pas été saisi à la main.
        if (!sansPrix && ($prix.val() === '' || $prix.attr('data-auto') === '1')) {
            $prix.val(prixArticle).attr('data-auto', '1');
        } else if (sansPrix && $prix.attr('data-auto') === '1') {
            // Article sans prix enregistré : le prix proposé pour l'article
            // précédent est retiré ; le prix unitaire est à saisir.
            $prix.val('').attr('data-auto', '0');
        }
        $ligne.find('[data-aide-prix]').toggleClass('d-none', !(sansPrix && $ligne.find('[data-champ="article"]').val()));
    };

    Lignes.prototype.brancher = function () {
        var self = this;

        this.$bloc.on('click', '[data-ajouter-ligne]', function (e) {
            e.preventDefault();
            self.ajouter();
        });

        this.$bloc.on('click', '[data-retirer-ligne]', function (e) {
            e.preventDefault();
            self.retirer($(this).closest('[data-ligne]'));
        });

        this.$bloc.on('change', '[data-champ="article"]', function () {
            var $ligne = $(this).closest('[data-ligne]');
            self.prixDepuisArticle($ligne);
            self.mettreAJour();
        });

        this.$bloc.on('input change', '[data-champ="prix"]', function (e) {
            if (e.type === 'input') {
                $(this).attr('data-auto', '0');
            }
            self.mettreAJour();
        });

        this.$bloc.on('input change', '[data-champ="quantite"]', function () {
            self.mettreAJour();
        });

        this.$plafond.on('input change', function () {
            self.mettreAJour();
        });

        this.$form.on('submit', function (e) {
            // Lignes laissées entièrement vides : ignorées (le serveur les ignore aussi).
            self.lignes().each(function () {
                var $l = $(this);
                if (!$l.find('[data-champ="article"]').val() && $.trim($l.find('[data-champ="quantite"]').val()) === '') {
                    self.retirer($l);
                }
            });
            var etat = self.mettreAJour();
            if (etat.doublons || etat.depassement) {
                e.preventDefault();
                e.stopImmediatePropagation();
                var cible = self.$bloc.find('.ligne-en-doublon').first();
                if (!cible.length) {
                    cible = self.$form.find('[data-alerte-plafond]').first();
                }
                if (cible.length && cible.get(0).scrollIntoView) {
                    cible.get(0).scrollIntoView({ behavior: 'smooth', block: 'center' });
                }
            }
        });
    };

    Lignes.prototype.mettreAJour = function () {
        var self = this;
        var vus = {};
        var nombreLignes = 0;
        var quantites = 0;
        var total = 0;
        var doublons = false;
        var $liste = this.$form.find('[data-recap="liste"]');
        var elements = [];

        this.lignes().each(function () {
            var $l = $(this);
            var $article = $l.find('[data-champ="article"]');
            var article = $article.val();
            var quantite = Math.max(0, Math.floor(nombre($l.find('[data-champ="quantite"]').val())));
            var prix = self.avecPrix ? nombre($l.find('[data-champ="prix"]').val()) : 0;
            var montantLigne = quantite * prix;
            var enDoublon = false;

            if (article) {
                if (vus[article]) {
                    enDoublon = true;
                    doublons = true;
                }
                vus[article] = true;
                nombreLignes++;
                quantites += quantite;
                total += montantLigne;
                var libelle = $.trim($article.find('option:selected').text());
                elements.push({ libelle: libelle, quantite: quantite, montant: montantLigne });
            }

            $l.toggleClass('ligne-en-doublon', enDoublon);
            $l.find('[data-erreur-doublon]').toggleClass('d-none', !enDoublon).toggleClass('d-block', enDoublon).text(enDoublon ? self.messageDoublon : '');
            if (self.avecPrix) {
                $l.find('[data-champ="montant"]').text(article ? montant(montantLigne) : '—');
            }
        });

        var vide = this.lignes().length === 0;
        this.$bloc.find('[data-aucune-ligne]').toggleClass('d-none', !vide);
        this.$form.find('[data-recap="nombre"]').text(entier(nombreLignes));
        this.$form.find('[data-recap="quantites"]').text(entier(quantites));
        this.$form.find('[data-recap="total"]').text(montant(total));

        if ($liste.length) {
            $liste.empty();
            $.each(elements, function (i, el) {
                var texte = el.libelle + ' — quantité : ' + entier(el.quantite);
                if (self.avecPrix) {
                    texte += ' — montant : ' + montant(el.montant);
                }
                $('<li>').text(texte).appendTo($liste);
            });
            this.$form.find('[data-recap="liste-vide"]').toggleClass('d-none', elements.length > 0);
        }

        var depassement = false;
        if (this.$plafond.length) {
            var plafondSaisi = $.trim(this.$plafond.val()) !== '';
            var plafond = nombre(this.$plafond.val());
            var reste = plafond - total;
            depassement = total > plafond + 0.000001;
            this.$form.find('[data-recap="plafond"]').text(plafondSaisi ? montant(plafond) : '—');
            this.$form.find('[data-recap="reste"]').text(montant(reste));
            this.$form.find('[data-recap-bloc="reste"]').toggleClass('est-depasse', depassement);
            this.$form.find('[data-alerte-plafond]').toggleClass('d-none', !depassement);
        }

        return { doublons: doublons, depassement: depassement };
    };

    $(function () {
        $('[data-lignes]').each(function () {
            $(this).data('gestokLignes', new Lignes($(this)));
        });
    });

    /* 3. Double envoi --------------------------------------------------- */
    // Un formulaire marqué data-envoi-unique n'est envoyé qu'une fois (évite une
    // double création par un double clic) ; le bouton est réactivé si la page
    // est réaffichée depuis le cache du navigateur.
    $(document).on('submit', 'form[data-envoi-unique]', function (e) {
        if (e.isDefaultPrevented()) {
            return;
        }
        var $form = $(this);
        if ($form.data('envoye')) {
            e.preventDefault();
            return;
        }
        $form.data('envoye', true);
        $form.find('button[type="submit"]').prop('disabled', true).attr('aria-disabled', 'true');
    });

    $(window).on('pageshow', function () {
        $('form[data-envoi-unique]').each(function () {
            $(this).data('envoye', false).find('button[type="submit"]').prop('disabled', false).removeAttr('aria-disabled');
        });
    });
})(window.jQuery);
