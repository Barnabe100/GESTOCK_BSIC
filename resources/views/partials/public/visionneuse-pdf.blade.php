{{--
    Visionneuse PDF centralisée de GESTOK (PDF.js, public/assets/pdfjs).
    Incluse une fois dans le gabarit commun (includes/master). Mode d'emploi :
    docs/RAPPORT_VISIONNEUSE_PDF_GESTOK.md, section « Utilisation du composant ».

    - Déclaratif : ajouter data-visionneuse-pdf à un formulaire GET ou à un lien
      menant à une route PDF (data-visionneuse-titre="…" facultatif).
    - Programmatique : GestokPdf.ouvrir(url, { titre, declencheur, bouton, imprimer }).
    Le document est chargé par la route sécurisée de l'application, avec la
    session de l'utilisateur ; les refus du serveur (aucune donnée, critères
    invalides, erreur technique, accès refusé, session expirée) sont affichés sur
    la page d'origine, sans ouvrir la visionneuse.
--}}
<style>
    .visionneuse-pdf .modal-dialog {
        max-width: 90vw;
        width: 90vw;
    }

    .visionneuse-pdf .modal-content {
        height: 88vh;
    }

    .visionneuse-pdf .modal-dialog.modal-fullscreen,
    .visionneuse-pdf .modal-dialog.modal-fullscreen .modal-content {
        max-width: none;
        width: 100vw;
        height: 100%;
    }

    @media (max-width: 767.98px) {
        .visionneuse-pdf .modal-dialog {
            width: 100vw;
            max-width: none;
            margin: 0;
        }

        .visionneuse-pdf .modal-content {
            height: 100%;
        }
    }

    .visionneuse-pdf__zone {
        position: relative;
        overflow: auto;
        background-color: #edf4f4;
        padding: 12px;
        text-align: center;
    }

    .visionneuse-pdf__zone canvas {
        display: inline-block;
        background-color: #fff;
        box-shadow: 0 0 6px rgba(0, 0, 0, 0.25);
        max-width: none;
    }

    .visionneuse-pdf__chargement {
        position: absolute;
        inset: 0;
        display: flex;
        flex-direction: column;
        align-items: center;
        justify-content: center;
        gap: 8px;
        background-color: rgba(237, 244, 244, 0.85);
    }

    .visionneuse-pdf__barre .form-control,
    .visionneuse-pdf__barre .form-select {
        width: auto;
    }

    .visionneuse-pdf__page {
        width: 4.5em !important;
        text-align: center;
    }

    .visionneuse-pdf-attente {
        position: fixed;
        right: 16px;
        bottom: 16px;
        z-index: 2000;
    }
</style>

<div class="modal fade visionneuse-pdf" id="visionneusePdf" tabindex="-1" aria-labelledby="visionneusePdfTitre"
    aria-hidden="true">
    <div class="modal-dialog modal-dialog-centered modal-fullscreen-md-down">
        <div class="modal-content">

            <div class="modal-header bg-primary text-white py-2">
                <h5 class="modal-title text-truncate" id="visionneusePdfTitre">Document</h5>
                <button type="button" class="btn-close btn-close-white" data-bs-dismiss="modal"
                    aria-label="Fermer la visionneuse"></button>
            </div>

            <div class="visionneuse-pdf__barre border-bottom bg-light px-2 py-1 d-flex flex-wrap align-items-center gap-1"
                role="toolbar" aria-label="Commandes de la visionneuse">

                <div class="d-flex align-items-center gap-1 me-2">
                    <button type="button" class="btn btn-light btn-sm border" data-vp="precedente"
                        title="Page précédente" aria-label="Page précédente">
                        <i class="fas fa-chevron-left"></i>
                    </button>
                    <input type="number" min="1" value="1" class="form-control form-control-sm visionneuse-pdf__page"
                        data-vp="page" aria-label="Page actuelle">
                    <span class="small text-nowrap">/ <span data-vp="total">0</span></span>
                    <button type="button" class="btn btn-light btn-sm border" data-vp="suivante" title="Page suivante"
                        aria-label="Page suivante">
                        <i class="fas fa-chevron-right"></i>
                    </button>
                </div>

                <div class="d-flex align-items-center gap-1 me-auto">
                    <button type="button" class="btn btn-light btn-sm border" data-vp="zoom-moins"
                        title="Zoom arrière" aria-label="Zoom arrière">
                        <i class="fas fa-search-minus"></i>
                    </button>
                    <select class="form-select form-select-sm" data-vp="zoom" aria-label="Zoom">
                        <option value="largeur">Ajuster à la largeur</option>
                        <option value="page">Ajuster à la page</option>
                        <option value="0.5">50 %</option>
                        <option value="0.75">75 %</option>
                        <option value="1">100 %</option>
                        <option value="1.25">125 %</option>
                        <option value="1.5">150 %</option>
                        <option value="2">200 %</option>
                        <option value="3">300 %</option>
                        <option value="libre" hidden></option>
                    </select>
                    <button type="button" class="btn btn-light btn-sm border" data-vp="zoom-plus" title="Zoom avant"
                        aria-label="Zoom avant">
                        <i class="fas fa-search-plus"></i>
                    </button>
                </div>

                <div class="d-flex align-items-center gap-1">
                    <button type="button" class="btn btn-primary btn-sm" data-vp="imprimer" title="Imprimer">
                        <i class="fas fa-print"></i> <span class="d-none d-sm-inline">Imprimer</span>
                    </button>
                    <button type="button" class="btn btn-success btn-sm" data-vp="telecharger" title="Télécharger">
                        <i class="fas fa-download"></i> <span class="d-none d-sm-inline">Télécharger</span>
                    </button>
                    <button type="button" class="btn btn-light btn-sm border" data-vp="plein-ecran"
                        title="Plein écran" aria-label="Plein écran">
                        <i class="fas fa-expand"></i>
                    </button>
                </div>
            </div>

            <div class="modal-body visionneuse-pdf__zone" data-vp="zone" tabindex="0">
                <canvas data-vp="canevas" aria-label="Page du document" role="img"></canvas>
                <div class="alert alert-danger m-3 d-none text-start" role="alert" data-vp="erreur"></div>
                <div class="visionneuse-pdf__chargement d-none" data-vp="chargement" role="status">
                    <div class="spinner-border text-primary" aria-hidden="true"></div>
                    <div data-vp="chargement-texte">Chargement du document…</div>
                </div>
            </div>

            <div class="modal-footer py-2 justify-content-center">
                <button type="button" class="btn btn-secondary" data-bs-dismiss="modal">Fermer</button>
            </div>

        </div>
    </div>
</div>

<script>
    (function() {
        'use strict';

        var BIBLIOTHEQUE = @json(asset('assets/pdfjs/pdf.min.js'));
        var TRAVAILLEUR = @json(asset('assets/pdfjs/pdf.worker.min.js'));
        var POLICES = @json(asset('assets/pdfjs/standard_fonts') . '/');

        var MESSAGES = {
            session: 'Votre session a expiré. Veuillez vous reconnecter, puis réessayer.',
            interdit: 'Vous n\'êtes pas autorisé à consulter ce document.',
            introuvable: 'Le document demandé est introuvable.',
            criteres: 'Les critères saisis sont invalides. Veuillez les corriger, puis réessayer.',
            echec: 'Le document n\'a pas pu être chargé. Veuillez réessayer ; si le problème persiste, contactez l\'administrateur.',
            illisible: 'Le document reçu est illisible et ne peut pas être affiché. Veuillez réessayer ; si le problème persiste, contactez l\'administrateur.',
            impression: 'L\'impression n\'a pas pu être préparée. Vous pouvez télécharger le document pour l\'imprimer.'
        };

        var ZOOM_MIN = 0.25;
        var ZOOM_MAX = 4;
        var MARGE = 24;

        var fenetre = document.getElementById('visionneusePdf');
        if (!fenetre) {
            return;
        }

        function el(nom) {
            return fenetre.querySelector('[data-vp="' + nom + '"]');
        }

        var etat = {
            pdfjs: null,
            documentPdf: null,
            octets: null,
            nomFichier: 'document.pdf',
            page: 1,
            zoom: 'largeur',
            echelle: 1,
            rendu: null,
            enCours: false,
            origine: null,
            valeursOrigine: [],
            visible: false,
            imprimerApresOuverture: false
        };

        // Valeurs saisies dans la fenêtre d'origine : les écrans peuvent la réinitialiser à sa
        // fermeture (cas des états) ; elles sont restaurées quand la visionneuse se ferme.
        function memoriserChamps(modale) {
            return Array.prototype.map.call(modale.querySelectorAll('input, select, textarea'), function(c) {
                return [c, (c.type === 'checkbox' || c.type === 'radio') ? c.checked : c.value];
            }).filter(function(p) {
                return p[0].type !== 'file';
            });
        }

        function restaurerChamps(valeurs) {
            valeurs.forEach(function(p) {
                var c = p[0];
                if (c.type === 'checkbox' || c.type === 'radio') {
                    c.checked = p[1];
                } else {
                    c.value = p[1];
                }
                if (c.tagName === 'SELECT') {
                    c.dispatchEvent(new Event('change', {
                        bubbles: true
                    }));
                }
            });
        }

        // ---------------- Chargement de PDF.js (une seule fois, à la demande) ----------------

        function chargerPdfJs() {
            if (etat.pdfjs) {
                return Promise.resolve(etat.pdfjs);
            }
            return import(BIBLIOTHEQUE).then(function(module) {
                module.GlobalWorkerOptions.workerSrc = TRAVAILLEUR;
                etat.pdfjs = module;
                return module;
            });
        }

        // ---------------- Messages sur la page d'origine ----------------

        function retirerMessages() {
            document.querySelectorAll('.alerte-visionneuse-pdf').forEach(function(a) {
                a.remove();
            });
        }

        function afficherMessage(declencheur, classe, message, erreurs) {
            retirerMessages();
            var alerte = document.createElement('div');
            alerte.className = 'alert ' + classe + ' alerte-visionneuse-pdf';
            alerte.setAttribute('role', 'alert');
            var texte = document.createElement('div');
            texte.textContent = message;
            alerte.appendChild(texte);

            var lignes = [];
            Object.keys(erreurs || {}).forEach(function(champ) {
                [].concat(erreurs[champ]).forEach(function(l) {
                    lignes.push(l);
                });
            });
            if (lignes.length) {
                var liste = document.createElement('ul');
                liste.className = 'mb-0 mt-1';
                lignes.forEach(function(l) {
                    var li = document.createElement('li');
                    li.textContent = l;
                    liste.appendChild(li);
                });
                alerte.appendChild(liste);
            }

            var modale = declencheur && declencheur.closest ? declencheur.closest('.modal') : null;
            var cible = modale ? modale.querySelector('.modal-body') :
                (document.querySelector('#page-content-wrapper > .container-fluid') || document.body);
            cible.prepend(alerte);
            if (!modale) {
                alerte.scrollIntoView({
                    block: 'nearest'
                });
            }
        }

        // ---------------- Indicateur d'attente avant ouverture ----------------

        // Bouton désactivé pendant le chargement : celui fourni (option bouton), sinon le bouton
        // d'envoi du formulaire déclencheur, sinon le déclencheur lui-même (lien ou bouton).
        function attente(declencheur, boutonFourni) {
            var bouton = boutonFourni || (declencheur && declencheur.tagName === 'FORM' ?
                declencheur.querySelector('[type="submit"], button:not([type])') : declencheur);
            var badge = document.createElement('div');
            badge.className = 'visionneuse-pdf-attente alert alert-light border shadow-sm py-2 px-3 mb-0 d-flex align-items-center gap-2';
            badge.setAttribute('role', 'status');
            badge.innerHTML = '<span class="spinner-border spinner-border-sm text-primary" aria-hidden="true"></span>';
            var texte = document.createElement('span');
            texte.textContent = 'Préparation du document…';
            badge.appendChild(texte);
            document.body.appendChild(badge);
            if (bouton) {
                bouton.disabled = true;
                bouton.setAttribute('aria-busy', 'true');
            }
            return {
                progression: function(pourcentage) {
                    texte.textContent = 'Chargement du document… ' + pourcentage + ' %';
                },
                fin: function() {
                    badge.remove();
                    if (bouton) {
                        bouton.disabled = false;
                        bouton.removeAttribute('aria-busy');
                    }
                }
            };
        }

        // ---------------- Récupération du document (route sécurisée) ----------------

        function nomDepuisEntete(entete) {
            var m = /filename\*=UTF-8''([^;]+)|filename="?([^";]+)"?/i.exec(entete || '');
            if (!m) {
                return 'document.pdf';
            }
            try {
                return decodeURIComponent(m[1] || m[2]);
            } catch (e) {
                return m[1] || m[2];
            }
        }

        function lireAvecProgression(reponse, surProgression) {
            var total = parseInt(reponse.headers.get('Content-Length') || '0', 10);
            if (!reponse.body || !reponse.body.getReader || !total) {
                return reponse.arrayBuffer().then(function(b) {
                    return new Uint8Array(b);
                });
            }
            var lecteur = reponse.body.getReader();
            var morceaux = [];
            var recu = 0;

            function lire() {
                return lecteur.read().then(function(r) {
                    if (r.done) {
                        var octets = new Uint8Array(recu);
                        var pos = 0;
                        morceaux.forEach(function(m) {
                            octets.set(m, pos);
                            pos += m.length;
                        });
                        return octets;
                    }
                    morceaux.push(r.value);
                    recu += r.value.length;
                    surProgression(Math.min(100, Math.round(recu * 100 / total)));
                    return lire();
                });
            }
            return lire();
        }

        function refus(reponse) {
            var type = reponse.headers.get('Content-Type') || '';
            var json = type.indexOf('json') !== -1 ? reponse.json().catch(function() {
                return {};
            }) : Promise.resolve({});
            return json.then(function(corps) {
                if (corps && corps.statut) {
                    return {
                        classe: corps.statut === 'aucune_donnee' ? 'alert-warning' : 'alert-danger',
                        message: corps.message,
                        erreurs: corps.erreurs
                    };
                }
                switch (reponse.status) {
                    case 401:
                    case 419:
                        return { classe: 'alert-danger', message: MESSAGES.session };
                    case 403:
                        return { classe: 'alert-danger', message: MESSAGES.interdit };
                    case 404:
                        return { classe: 'alert-danger', message: MESSAGES.introuvable };
                    case 422:
                        return { classe: 'alert-danger', message: MESSAGES.criteres, erreurs: corps.errors };
                    default:
                        return { classe: 'alert-danger', message: MESSAGES.echec };
                }
            });
        }

        // ---------------- Rendu ----------------

        function afficherChargement(texte) {
            el('chargement-texte').textContent = texte;
            el('chargement').classList.remove('d-none');
        }

        function masquerChargement() {
            el('chargement').classList.add('d-none');
        }

        function afficherErreur(message) {
            masquerChargement();
            el('canevas').classList.add('d-none');
            el('erreur').textContent = message;
            el('erreur').classList.remove('d-none');
        }

        function echelleVoulue(page) {
            var vue = page.getViewport({
                scale: 1
            });
            var zone = el('zone');
            var largeur = Math.max(100, zone.clientWidth - MARGE);
            var hauteur = Math.max(100, zone.clientHeight - MARGE);
            if (etat.zoom === 'largeur') {
                return largeur / vue.width;
            }
            if (etat.zoom === 'page') {
                return Math.min(largeur / vue.width, hauteur / vue.height);
            }
            return etat.zoom;
        }

        function majCommandes() {
            var total = etat.documentPdf ? etat.documentPdf.numPages : 0;
            el('page').value = etat.page;
            el('page').max = total;
            el('total').textContent = total;
            el('precedente').disabled = etat.page <= 1;
            el('suivante').disabled = etat.page >= total;
            var choix = el('zoom');
            var valeur = typeof etat.zoom === 'number' ? String(etat.zoom) : etat.zoom;
            var existe = Array.prototype.some.call(choix.options, function(o) {
                return o.value === valeur && !o.hidden;
            });
            if (existe) {
                choix.value = valeur;
            } else {
                var libre = choix.querySelector('option[value="libre"]');
                libre.textContent = Math.round(etat.zoom * 100) + ' %';
                choix.value = 'libre';
            }
        }

        function rendre() {
            if (!etat.documentPdf) {
                return Promise.resolve();
            }
            var numero = etat.page;
            if (etat.rendu) {
                etat.rendu.cancel();
            }
            return etat.documentPdf.getPage(numero).then(function(page) {
                if (numero !== etat.page) {
                    return;
                }
                etat.echelle = echelleVoulue(page);
                var ratio = window.devicePixelRatio || 1;
                var vue = page.getViewport({
                    scale: etat.echelle
                });
                var canevas = el('canevas');
                canevas.width = Math.floor(vue.width * ratio);
                canevas.height = Math.floor(vue.height * ratio);
                canevas.style.width = Math.floor(vue.width) + 'px';
                canevas.style.height = Math.floor(vue.height) + 'px';
                canevas.setAttribute('aria-label', 'Page ' + numero + ' sur ' + etat.documentPdf.numPages);
                var tache = page.render({
                    canvasContext: canevas.getContext('2d'),
                    viewport: vue,
                    transform: ratio !== 1 ? [ratio, 0, 0, ratio, 0, 0] : null
                });
                etat.rendu = tache;
                majCommandes();
                return tache.promise.then(function() {
                    if (etat.rendu === tache) {
                        etat.rendu = null;
                    }
                    masquerChargement();
                }, function(e) {
                    if (!e || e.name !== 'RenderingCancelledException') {
                        throw e;
                    }
                });
            }).catch(function() {
                afficherErreur(MESSAGES.illisible);
            });
        }

        function allerA(numero) {
            if (!etat.documentPdf) {
                return;
            }
            numero = Math.max(1, Math.min(etat.documentPdf.numPages, parseInt(numero, 10) || 1));
            if (numero !== etat.page) {
                etat.page = numero;
                el('zone').scrollTop = 0;
                rendre();
            } else {
                majCommandes();
            }
        }

        function zoomer(facteur) {
            var echelle = Math.max(ZOOM_MIN, Math.min(ZOOM_MAX, Math.round(etat.echelle * facteur * 100) / 100));
            etat.zoom = echelle;
            rendre();
        }

        // ---------------- Impression (rendu PDF.js, indépendant du lecteur du navigateur) ----------------

        function imprimer() {
            if (!etat.documentPdf || etat.enCours) {
                return;
            }
            etat.enCours = true;
            var total = etat.documentPdf.numPages;
            var images = [];
            var echelleImpression = 150 / 72;

            function preparer(numero) {
                if (numero > total) {
                    return Promise.resolve();
                }
                afficherChargement('Préparation de l\'impression : page ' + numero + ' sur ' + total + '…');
                return etat.documentPdf.getPage(numero).then(function(page) {
                    var vue = page.getViewport({
                        scale: echelleImpression
                    });
                    var c = document.createElement('canvas');
                    c.width = Math.floor(vue.width);
                    c.height = Math.floor(vue.height);
                    return page.render({
                        canvasContext: c.getContext('2d'),
                        viewport: vue
                    }).promise.then(function() {
                        return new Promise(function(resolve) {
                            c.toBlob(function(blob) {
                                images.push({
                                    url: URL.createObjectURL(blob),
                                    paysage: vue.width > vue.height
                                });
                                c.width = c.height = 0;
                                resolve();
                            }, 'image/png');
                        });
                    });
                }).then(function() {
                    return preparer(numero + 1);
                });
            }

            preparer(1).then(function() {
                var cadre = document.createElement('iframe');
                cadre.setAttribute('aria-hidden', 'true');
                cadre.style.cssText = 'position:fixed;right:0;bottom:0;width:0;height:0;border:0;visibility:hidden;';
                document.body.appendChild(cadre);
                var doc = cadre.contentWindow.document;
                doc.open();
                doc.write('<!DOCTYPE html><html><head><title></title><style>' +
                    '@page{margin:0}html,body{margin:0;padding:0}' +
                    'img{display:block;width:100%;height:auto;page-break-after:always;break-after:page}' +
                    'img:last-child{page-break-after:auto;break-after:auto}</style></head><body></body></html>');
                doc.close();
                var chargees = images.map(function(image) {
                    return new Promise(function(resolve) {
                        var img = doc.createElement('img');
                        img.onload = img.onerror = resolve;
                        img.src = image.url;
                        doc.body.appendChild(img);
                    });
                });
                return Promise.all(chargees).then(function() {
                    masquerChargement();
                    var nettoyer = function() {
                        setTimeout(function() {
                            images.forEach(function(i) {
                                URL.revokeObjectURL(i.url);
                            });
                            cadre.remove();
                        }, 1000);
                    };
                    cadre.contentWindow.addEventListener('afterprint', nettoyer);
                    cadre.contentWindow.focus();
                    cadre.contentWindow.print();
                    setTimeout(nettoyer, 60000);
                });
            }).catch(function() {
                masquerChargement();
                images.forEach(function(i) {
                    URL.revokeObjectURL(i.url);
                });
                alert(MESSAGES.impression);
            }).then(function() {
                etat.enCours = false;
            });
        }

        // ---------------- Téléchargement (document déjà chargé, sans nouvelle génération) ----------------

        function telecharger() {
            if (!etat.octets) {
                return;
            }
            var url = URL.createObjectURL(new Blob([etat.octets], {
                type: 'application/pdf'
            }));
            var lien = document.createElement('a');
            lien.href = url;
            lien.download = etat.nomFichier;
            document.body.appendChild(lien);
            lien.click();
            lien.remove();
            setTimeout(function() {
                URL.revokeObjectURL(url);
            }, 30000);
        }

        // ---------------- Plein écran ----------------

        function basculerPleinEcran() {
            var contenu = fenetre.querySelector('.modal-content');
            var dialogue = fenetre.querySelector('.modal-dialog');
            if (document.fullscreenEnabled && contenu.requestFullscreen) {
                if (document.fullscreenElement) {
                    document.exitFullscreen();
                } else {
                    contenu.requestFullscreen().catch(function() {
                        dialogue.classList.toggle('modal-fullscreen');
                        rendre();
                    });
                }
            } else if (document.webkitFullscreenEnabled && contenu.webkitRequestFullscreen) {
                if (document.webkitFullscreenElement) {
                    document.webkitExitFullscreen();
                } else {
                    contenu.webkitRequestFullscreen();
                }
            } else {
                // Repli (iPhone notamment) : la fenêtre occupe tout l'écran.
                dialogue.classList.toggle('modal-fullscreen');
                rendre();
            }
        }

        function surChangementPleinEcran() {
            var actif = document.fullscreenElement || document.webkitFullscreenElement;
            var icone = el('plein-ecran');
            icone.setAttribute('title', actif ? 'Quitter le plein écran' : 'Plein écran');
            icone.setAttribute('aria-label', actif ? 'Quitter le plein écran' : 'Plein écran');
            setTimeout(rendre, 150);
        }
        document.addEventListener('fullscreenchange', surChangementPleinEcran);
        document.addEventListener('webkitfullscreenchange', surChangementPleinEcran);

        // ---------------- Ouverture et fermeture ----------------

        function reinitialiser() {
            if (etat.rendu) {
                etat.rendu.cancel();
                etat.rendu = null;
            }
            if (etat.documentPdf) {
                etat.documentPdf.destroy();
            }
            etat.documentPdf = null;
            etat.octets = null;
            etat.page = 1;
            etat.zoom = 'largeur';
            var canevas = el('canevas');
            canevas.width = canevas.height = 0;
            canevas.classList.remove('d-none');
            el('erreur').classList.add('d-none');
            fenetre.querySelector('.modal-dialog').classList.remove('modal-fullscreen');
        }

        // Un seul chargement à la fois : un double clic ou une seconde demande pendant le
        // chargement est ignoré (pas de double requête ni de double ouverture).
        var chargementEnCours = false;

        function ouvrir(url, options) {
            options = options || {};
            if (chargementEnCours) {
                return Promise.resolve(false);
            }
            chargementEnCours = true;
            var declencheur = options.declencheur || null;
            var attenteEnCours = attente(declencheur, options.bouton || null);
            var indicateur = {
                progression: attenteEnCours.progression,
                fin: function() {
                    chargementEnCours = false;
                    attenteEnCours.fin();
                }
            };
            retirerMessages();

            return fetch(url, {
                method: 'GET',
                credentials: 'same-origin',
                cache: 'no-store',
                headers: {
                    'Accept': 'application/json, application/pdf',
                    'X-Requested-With': 'XMLHttpRequest',
                    'X-Visionneuse-Pdf': '1'
                }
            }).then(function(reponse) {
                var type = reponse.headers.get('Content-Type') || '';
                if (!reponse.ok || type.indexOf('application/pdf') === -1) {
                    return refus(reponse).then(function(r) {
                        indicateur.fin();
                        afficherMessage(declencheur, r.classe, r.message, r.erreurs);
                        return false;
                    });
                }
                var nom = nomDepuisEntete(reponse.headers.get('Content-Disposition'));
                return Promise.all([lireAvecProgression(reponse, indicateur.progression), chargerPdfJs()])
                    .then(function(resultats) {
                        indicateur.fin();
                        afficher(resultats[0], nom, options);
                        return true;
                    });
            }).catch(function() {
                indicateur.fin();
                afficherMessage(declencheur, 'alert-danger', MESSAGES.echec);
                return false;
            });
        }

        function afficher(octets, nomFichier, options) {
            reinitialiser();
            etat.octets = octets;
            etat.nomFichier = nomFichier;
            document.getElementById('visionneusePdfTitre').textContent = options.titre || nomFichier;
            el('total').textContent = '…';
            afficherChargement('Ouverture du document…');

            // Bootstrap 5.2 ne gère pas les fenêtres empilées : la fenêtre d'origine (critères)
            // est masquée pendant la consultation, puis rouverte à la fermeture.
            var origine = options.declencheur && options.declencheur.closest ? options.declencheur.closest('.modal.show') : null;
            etat.origine = origine;
            etat.valeursOrigine = origine ? memoriserChamps(origine) : [];
            if (origine) {
                origine.addEventListener('hidden.bs.modal', function montrer() {
                    origine.removeEventListener('hidden.bs.modal', montrer);
                    bootstrap.Modal.getOrCreateInstance(fenetre).show();
                });
                bootstrap.Modal.getOrCreateInstance(origine).hide();
            } else {
                bootstrap.Modal.getOrCreateInstance(fenetre).show();
            }

            // PDF.js reçoit une copie : les octets d'origine servent au téléchargement.
            etat.pdfjs.getDocument({
                data: octets.slice(),
                isEvalSupported: false,
                standardFontDataUrl: POLICES
            }).promise.then(function(documentPdf) {
                etat.documentPdf = documentPdf;
                etat.imprimerApresOuverture = !!options.imprimer;
                // Premier rendu une fois la fenêtre affichée (dimensions définitives).
                if (etat.visible) {
                    return rendre().then(imprimerSiDemande);
                }
            }).catch(function() {
                afficherErreur(MESSAGES.illisible);
            });
        }

        function imprimerSiDemande() {
            if (etat.imprimerApresOuverture && etat.documentPdf) {
                etat.imprimerApresOuverture = false;
                imprimer();
            }
        }

        // Rendu après l'animation d'ouverture (dimensions définitives de la zone).
        fenetre.addEventListener('shown.bs.modal', function() {
            etat.visible = true;
            el('zone').focus({
                preventScroll: true
            });
            if (etat.documentPdf) {
                rendre().then(imprimerSiDemande);
            }
        });
        fenetre.addEventListener('hidden.bs.modal', function() {
            if (document.fullscreenElement) {
                document.exitFullscreen();
            }
            etat.visible = false;
            reinitialiser();
            if (etat.origine) {
                var origine = etat.origine;
                etat.origine = null;
                restaurerChamps(etat.valeursOrigine);
                etat.valeursOrigine = [];
                bootstrap.Modal.getOrCreateInstance(origine).show();
            }
        });

        // ---------------- Commandes ----------------

        el('precedente').addEventListener('click', function() {
            allerA(etat.page - 1);
        });
        el('suivante').addEventListener('click', function() {
            allerA(etat.page + 1);
        });
        el('page').addEventListener('change', function() {
            allerA(this.value);
        });
        el('zoom-plus').addEventListener('click', function() {
            zoomer(1.25);
        });
        el('zoom-moins').addEventListener('click', function() {
            zoomer(0.8);
        });
        el('zoom').addEventListener('change', function() {
            if (this.value === 'libre') {
                return;
            }
            etat.zoom = (this.value === 'largeur' || this.value === 'page') ? this.value : parseFloat(this.value);
            rendre();
        });
        el('imprimer').addEventListener('click', imprimer);
        el('telecharger').addEventListener('click', telecharger);
        el('plein-ecran').addEventListener('click', basculerPleinEcran);

        var minuterie = null;
        window.addEventListener('resize', function() {
            if (!fenetre.classList.contains('show') || typeof etat.zoom === 'number') {
                return;
            }
            clearTimeout(minuterie);
            minuterie = setTimeout(rendre, 150);
        });

        // Clavier : pages (flèches, Page précédente/suivante, Début/Fin), zoom (+ / -), impression (Ctrl+P).
        fenetre.addEventListener('keydown', function(e) {
            if (!etat.documentPdf || (e.target && /INPUT|SELECT|TEXTAREA/.test(e.target.tagName))) {
                return;
            }
            var zone = el('zone');
            var defilable = zone.scrollHeight > zone.clientHeight + 1;
            switch (e.key) {
                case 'ArrowLeft':
                case 'PageUp':
                    if (e.key === 'PageUp' && defilable && zone.scrollTop > 0) {
                        return;
                    }
                    allerA(etat.page - 1);
                    break;
                case 'ArrowRight':
                case 'PageDown':
                    if (e.key === 'PageDown' && defilable && zone.scrollTop + zone.clientHeight < zone.scrollHeight - 1) {
                        return;
                    }
                    allerA(etat.page + 1);
                    break;
                case 'Home':
                    allerA(1);
                    break;
                case 'End':
                    allerA(etat.documentPdf.numPages);
                    break;
                case '+':
                case '=':
                    zoomer(1.25);
                    break;
                case '-':
                    zoomer(0.8);
                    break;
                case 'p':
                case 'P':
                    if (!(e.ctrlKey || e.metaKey)) {
                        return;
                    }
                    imprimer();
                    break;
                default:
                    return;
            }
            e.preventDefault();
        });

        // ---------------- Déclencheurs déclaratifs ----------------

        function urlDepuisFormulaire(formulaire) {
            var url = new URL(formulaire.getAttribute('action') || window.location.href, window.location.href);
            new FormData(formulaire).forEach(function(valeur, cle) {
                if (cle !== '_token' && typeof valeur === 'string') {
                    url.searchParams.append(cle, valeur);
                }
            });
            return url.toString();
        }

        document.addEventListener('submit', function(e) {
            var formulaire = e.target;
            if (!formulaire.matches || !formulaire.matches('form[data-visionneuse-pdf]') ||
                (formulaire.getAttribute('method') || 'get').toLowerCase() !== 'get') {
                return;
            }
            e.preventDefault();
            ouvrir(urlDepuisFormulaire(formulaire), {
                titre: formulaire.getAttribute('data-visionneuse-titre'),
                declencheur: formulaire,
                imprimer: formulaire.hasAttribute('data-visionneuse-imprimer')
            });
        });

        document.addEventListener('click', function(e) {
            var lien = e.target.closest ? e.target.closest('a[data-visionneuse-pdf]') : null;
            if (!lien || e.ctrlKey || e.metaKey || e.shiftKey || e.button !== 0) {
                return;
            }
            e.preventDefault();
            ouvrir(lien.href, {
                titre: lien.getAttribute('data-visionneuse-titre'),
                declencheur: lien,
                imprimer: lien.hasAttribute('data-visionneuse-imprimer')
            });
        });

        // ---------------- API publique ----------------

        window.GestokPdf = {
            /** Ouvre un document PDF dans la visionneuse. Renvoie une promesse (vrai si affiché). */
            ouvrir: ouvrir,
            /** Ouvre puis lance l'impression. */
            imprimer: function(url, options) {
                options = options || {};
                options.imprimer = true;
                return ouvrir(url, options);
            },
            /** Téléchargement direct (pièce jointe), sans visionneuse. */
            telecharger: function(url) {
                var u = new URL(url, window.location.href);
                u.searchParams.set('telecharger', '1');
                window.location.assign(u.toString());
            }
        };
    })();
</script>
