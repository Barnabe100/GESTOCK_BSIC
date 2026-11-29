# GESTOK : audit des rejets, des corrections et de l'historique des demandes

**Date :** 29/11/2026

**Branche :** `feature/consultant-regles-acces`, HEAD `97c9a56` (lecture seule)

**Nature :** audit uniquement.
- Aucun fichier de code, aucune vue, aucune migration ni aucune donnée de l'application modifiés.
- Aucun accès à la production.

**Méthode :**
1. **Lecture du code** : contrôleurs, politique, modèles, migrations, vues, tests.
2. **Observation dynamique** sur la base locale jetable `gestok_test`, au moyen d'une sonde PHPUnit placée **hors du dépôt**, dans le dossier temporaire de la session. La sonde déroule le circuit par de vraies requêtes HTTP et relève, à chaque étape, l'état de la base et les encadrés « Motif du rejet » de la fiche. Elle n'ajoute aucun fichier au projet. Comme toute exécution PHPUnit, elle recrée `gestok_test`.

**Légende :**
- **[FAIT]** : vérifié par lecture du code **et** par observation de la sonde (§ 5) ;
- **[CODE]** : vérifié par lecture du code seule ;
- **[HYPOTHÈSE]** : non vérifiable sans les données de production ;
- **[RECOMMANDATION]** : proposition, rien n'est appliqué.

Les numéros de ligne sont ceux du commit `97c9a56`.

---

## Réponse courte

| Question | Réponse |
|---|---|
| Le problème existe-t-il aux trois étapes ? | **Oui, aux trois** [FAIT]. Après une nouvelle soumission, l'ancien motif reste affiché comme « Motif du rejet » **jusqu'à la livraison**. Seule exception partielle : le motif du rejet final disparaît à la saisie suivante du gestionnaire. Il peut alors faire **réapparaître un motif plus ancien** d'un autre niveau |
| Les motifs sont-ils historisés ? | **Non** [FAIT]. Un seul champ texte par niveau, écrasé au rejet suivant du même niveau, effacé à la livraison. Ni l'auteur ni la date du rejet ne sont enregistrés. Aucune table d'historique des demandes n'existe |
| Une correction commune est-elle possible ? | **Oui** [RECOMMANDATION]. Les trois rejets alimentent le même encadré d'affichage, et la nouvelle soumission passe par une seule méthode (`soumettre`). Une correction unique couvre les trois niveaux : journal des décisions, motif actif dérivé du journal, affichage |
| Architecture recommandée | Une table **`historique_demandes`** en ajout seul, alimentée par un service unique (sur le modèle de `App\Autorisation\JournalRoles`) dans les transactions existantes. Le **motif actif** est le dernier rejet du journal, tant que la demande est « En préparation ». La fiche affiche ce motif actif et un **historique des décisions**. Ni statut ni étape nouveaux |
| Tests de non-régression | 8 scénarios détaillés au § 9, dont les cas S4, S5 et S6 qui révèlent les défauts les plus visibles |

---

## 1. Fonctionnement actuel de chaque étape de rejet

### 1.1 Rejet par le supérieur hiérarchique [FAIT]

- **Méthode :** `DemandeController::rejeterSuperieur($request, $id)`, ligne 879.
- **Route :** `PUT demandes/{id}/rejeter-superieur` (`demandes.rejeter.superieur`).
- **Formulaire :** `resources/views/demandes/indexSuperieur.blade.php`, fenêtre l. 202-241. Le champ `commentaire` porte `required` dans le navigateur uniquement.

| Point | Constat |
|---|---|
| Garde | Transaction, verrou `lockForUpdate`, `authorize('deciderSuperieur')`, `abort_unless(statut === 'En attente supérieur', 403)` |
| Écritures (l. 888-892) | `validation_superieur` = 0, `commentaire_superieur` = `$request->commentaire`, `statut` = « En préparation » |
| Validations réinitialisées | `validation_superieur` seulement ; les deux autres valent déjà 0 à cette étape |
| Quantités accordées | Non concernées (pas encore saisies) |
| Auteur et date du rejet | **Non enregistrés.** `superieur_id` n'est écrit qu'à la **validation** (l. 866) ; seul `updated_at` change |
| Validation du motif côté serveur | **Aucune.** Le motif peut être absent ou vide (cas S7) |

### 1.2 Rejet par le gestionnaire [FAIT]

- **Méthode :** `DemandeController::rejeterGestionnaire`, ligne 486.
- **Route :** `PUT demandes/{id}/rejeter-gestionnaire`.
- **Formulaires :** `gestionnaire.blade.php` l. 390-429 et `index.blade.php` l. 292-330, champ `commentaire`, `required` dans le navigateur.

| Point | Constat |
|---|---|
| Garde | Transaction, verrou, `authorize('deciderGestionnaire')`, `abort_unless(statut === 'En attente gestionnaire', 403)` |
| Écritures (l. 500-507) | `commentaire_gestionnaire` = `$request->commentaire`, `statut` = « En préparation », les trois indicateurs à 0 |
| Validations réinitialisées | `validation_superieur` (qui valait 1), `validation_gestionnaire`, `validation_finale` |
| Quantités accordées | Normalement absentes : le rejet n'est possible qu'avant la saisie. Une saisie de cycle antérieur peut subsister (§ 1.3) |
| Auteur et date | **Non enregistrés** |
| Validation du motif côté serveur | **Aucune** |

### 1.3 Rejet à la validation finale [FAIT]

- **Méthode :** `DemandeController::rejeterFinale`, ligne 998.
- **Route :** `PUT demandes/{id}/rejet-finale`.
- **Formulaire :** `validationFinale/index.blade.php` l. 217-284, champ **`motif_rejet`** (et non `commentaire`), `required` dans le navigateur.

| Point | Constat |
|---|---|
| Garde | Transaction, verrou, `authorize('deciderFinale')`, `abort_unless(statut === 'En attente validation finale' && ! validation_finale && ! livraison, 403)` |
| Écritures (l. 1016-1023) | Les trois indicateurs à 0, `commentaire_validation_finale` = `$request->motif_rejet`, `statut` = « En préparation » |
| Quantités accordées | **Conservées** sur les lignes (`article_demande.quantite_accordee`). La sonde (S3) observe la valeur 2 après le rejet, toujours 2 après la correction de la quantité demandée (4 → 3), puis **proposée par défaut** au gestionnaire (`show.blade.php` l. 637 : `value="{{ $item->quantite_accordee ?? … }}"`) |
| Auteurs et dates précédents | `gestionnaire_id` et `date_validation_gestionnaire` **conservés** malgré `validation_gestionnaire` = 0 (S3) |
| Auteur et date du rejet | **Non enregistrés** (`validateur_final_id` n'est écrit qu'à la validation finale, l. 1061) |
| Validation du motif côté serveur | **Aucune.** Avec un motif vide, le champ devient `null` et **aucun motif n'est affiché** (S7) |

### 1.4 Retour en préparation, correction et nouvelle soumission [FAIT]

- **Correction des lignes :** `ArticleDemandeController::store`, `update` et `destroy`.
  - Garde `refusSiNonModifiable` (l. 247) : propriétaire, et `validation_superieur` à 0.
  - `update` (l. 155-161) modifie `article_id` et `quantite` **sans toucher `quantite_accordee`** : une quantité accordée d'un cycle précédent reste attachée à la ligne, même si l'article change [CODE].
- **Correction de l'en-tête :** `DemandeController::update` (l. 385), politique `update` (propriétaire, `validation_superieur` à 0). `superieur_id` y est recalculé (l. 409).
- **Nouvelle soumission :** `DemandeController::soumettre` (l. 1110).
  - Contrôles : propriétaire, statut « En préparation », au moins une ligne.
  - **Seule écriture :** `statut` = « En attente supérieur » (l. 1134-1137). **Aucun motif n'est effacé ni archivé ; aucune trace de la soumission.**
  - La méthode n'utilise ni transaction ni verrou, contrairement aux autres transitions [CODE].
- **Reprise du circuit :** identique au premier passage. Les trois niveaux de validation sont de nouveau exigés.

### 1.5 Où les motifs sont-ils affichés ? [FAIT]

| Emplacement | Contenu | Qui le voit |
|---|---|---|
| `demandes/show.blade.php` l. 84-112 : encadré rouge « Motif du rejet : (acteur) » | **Un seul** motif, choisi par priorité fixe : `commentaire_validation_finale`, sinon `commentaire_gestionnaire`, sinon `commentaire_superieur`. **Aucune condition de statut** | Toute personne autorisée à consulter la fiche (`DemandePolicy::view`, puis `User::peutVoirDemande` l. 199) : demandeur, valideurs, consultants |
| `demandes/show.blade.php` l. 89 | Acteur du rejet final libellé **« Demandeur »** (faux : c'est le valideur final) | Idem |
| `demandes/show.blade.php` l. 287-297 : encadré « Motif du rejet final » | `commentaire_validation_finale` si `validation_finale` = 0 : **doublon** du premier encadré | Idem |
| `demandes/show.blade.php` l. 115-222 : « Historique des validations » | Auteurs et dates des **validations**, affichés seulement si l'indicateur correspondant vaut 1, et seulement pour les rôles Gestionnaire, Admin, SuperAdmin. **Aucun rejet** n'y figure | Gestionnaire, Admin, SuperAdmin |
| Listes (« Mes demandes », supérieur, gestionnaire, validation finale) | **Aucun motif.** Une demande rejetée apparaît avec le badge neutre « En préparation » (`includes/statut-demande.blade.php`, branche `@else`) : rien ne signale au demandeur qu'elle a été rejetée | — |
| Onglets « Rejetées » des listes du supérieur, du gestionnaire et de la validation finale | Filtrés sur les statuts hérités « Rejetée », « Rejetée gestionnaire », « Rejetée validation finale » (`DemandeController` l. 146-157, 272-281, 973-983), **que le circuit actuel n'écrit jamais**. Ces onglets sont donc **toujours vides** pour les rejets récents | — |
| Notifications, courriels | **Aucun** pour les demandes. Seul le message flash « Demande rejetée. » est affiché à l'auteur du rejet | — |
| JavaScript | Aucun composant n'intervient dans l'affichage des motifs [CODE] | — |
| Exports Excel et CSV, états PDF | Aucune colonne de motif de rejet [CODE] | — |

---

## 2. Fichiers, méthodes et champs concernés

| Élément | Référence |
|---|---|
| Colonnes de motif | `database/migrations/2026_04_14_173510_create_demandes_table.php` : `commentaire_superieur` (l. 28), `commentaire_gestionnaire` (l. 36), `commentaire_validation_finale` (l. 43), tous en `text nullable`. Aussi `commentaire_reception` (l. 54), qui n'est pas un motif de rejet |
| Modèle | `app/Models/Demande.php` : `$fillable` (l. 23-31), relations `superieur`, `gestionnaire`, `validateurFinal`, `receptionPar`. **Aucune relation d'historique** |
| Rejets | `DemandeController::rejeterSuperieur` (l. 879), `rejeterGestionnaire` (l. 486), `rejeterFinale` (l. 998) |
| Effacements de motifs | `DemandeController::valider` (l. 628 et 652 : `commentaire_validation_finale` = null à **chaque** saisie du gestionnaire) ; `DemandeController::livrer` (l. 834-836 : les **trois** motifs à null) |
| Nouvelle soumission | `DemandeController::soumettre` (l. 1110-1144) : n'efface rien |
| Validations (auteurs et dates) | `validerSuperieur` (l. 846, écrit `superieur_id` l. 866), `valider` (`gestionnaire_id` l. 646), `validationFinale` (l. 1033, `validateur_final_id` l. 1061) |
| Corrections | `ArticleDemandeController::store` (l. 24), `update` (l. 72), `destroy` (l. 183), `refusSiNonModifiable` (l. 247) ; `DemandeController::update` (l. 385) |
| Autorisations | `app/Policies/DemandePolicy.php` : `deciderSuperieur`, `deciderGestionnaire`, `deciderFinale` (`! estProprietaire` et capacité), `update`, `soumettre` ; `User::peutValiderCommeSuperieur` (l. 267) ; `app/Autorisation/Capacites.php` (l. 115, 117) |
| Vues | `demandes/show.blade.php` (l. 84-112, 115-222, 287-297, 627-637) ; `includes/statut-demande.blade.php` ; formulaires de rejet dans `indexSuperieur`, `gestionnaire`, `index`, `validationFinale/index`. Une copie morte `demandes/gestionnaire.blade copy.php` contient aussi ces formulaires (à ignorer ou supprimer lors de la correction) |
| Historique existant | **Aucun pour les demandes.** Tables existantes : `historique_roles` (`HistoriqueRole`, service `App\Autorisation\JournalRoles`), `historique_superieurs`, `HistoriqueEntite`. Aucune bibliothèque de journalisation (`spatie/laravel-activitylog` ou équivalent) dans `composer.json` |
| Tests existants | `tests/Feature/Securite/CircuitDemandesTest.php::test_un_rejet_renvoie_en_preparation_puis_la_demande_est_resoumise` (l. 232) vérifie le statut et les indicateurs, **pas les motifs** ; `LivraisonDemandeTest` (l. 186-188 et 241-243) **verrouille l'effacement des trois motifs à la livraison** ; `DemandesValideesTest` (l. 70) ; `test_personne_ne_valide_ni_ne_rejette_sa_propre_demande` (l. 80) |

---

## 3. Tableau comparatif des trois niveaux de rejet

| Critère | Supérieur | Gestionnaire | Validation finale |
|---|---|---|---|
| Statut exigé | En attente supérieur | En attente gestionnaire | En attente validation finale, sans validation finale ni livraison |
| Statut après | En préparation | En préparation | En préparation |
| Indicateurs remis à 0 | `validation_superieur` | les 3 | les 3 |
| Champ du formulaire | `commentaire` | `commentaire` | **`motif_rejet`** |
| Colonne écrite | `commentaire_superieur` | `commentaire_gestionnaire` | `commentaire_validation_finale` |
| Motif obligatoire côté serveur | Non | Non | Non |
| Auteur et date du rejet | Non | Non | Non |
| Quantités accordées | — | — (subsistent d'un cycle antérieur éventuel) | **Conservées et reproposées** |
| Auteurs et dates des validations annulées | Conservés | Conservés | Conservés |
| Libellé de l'acteur dans la fiche | « Supérieur hiérarchique » ✓ | « Gestionnaire » ✓ | **« Demandeur » ✗** |
| Encadrés affichés | 1 | 1 | **2 (doublon)** |
| Rang de priorité à l'affichage | 3 (le plus faible) | 2 | 1 (masque les autres) |
| Effacé par | la livraison | la livraison | la **saisie suivante du gestionnaire**, ou la livraison |
| Durée d'affichage après nouvelle soumission | jusqu'à la livraison | jusqu'à la livraison | jusqu'à la saisie du gestionnaire |
| Écrasé par | un nouveau rejet du supérieur | un nouveau rejet du gestionnaire | un nouveau rejet final |

**Différences de comportement relevées :**
- trois champs distincts ;
- deux noms de paramètre (`commentaire` et `motif_rejet`) ;
- une seule réinitialisation partielle (supérieur) ;
- un seul motif effacé en cours de circuit (final) ;
- libellé faux et doublon pour le rejet final.

---

## 4. Anomalies constatées et conséquences

| N° | Anomalie | Nature | Conséquence |
|---|---|---|---|
| **A1** | Le motif reste affiché après la nouvelle soumission, à **toutes** les étapes suivantes, jusqu'à la livraison (rejets du supérieur et du gestionnaire) | [FAIT] S1, S2 | Le demandeur et les valideurs voient « Motif du rejet » sur une demande qui suit son circuit normalement, voire déjà validée définitivement. **C'est le problème signalé ; il existe aussi pour le gestionnaire** |
| **A2** | Un ancien rejet final **masque** un rejet plus récent du supérieur ou du gestionnaire (priorité fixe) | [FAIT] S4 | Après « rejet final, puis rejet du supérieur », le demandeur lit l'ancien motif final (attribué au « Demandeur ») et **ne voit pas le motif qui vient de provoquer le rejet** |
| **A3** | Un ancien rejet du gestionnaire masque un rejet plus récent du supérieur | [FAIT] S5 | Même effet : le motif actuel est invisible |
| **A4** | La saisie du gestionnaire efface le motif final et **fait réapparaître** un motif plus ancien d'un autre niveau | [FAIT] S6 | Un motif périmé (premier rejet du supérieur) revient sur une demande en attente de validation finale |
| **A5** | Un nouveau rejet du même niveau **écrase** le précédent | [FAIT] S5 (`MOTIF-SUP-1` remplacé par `MOTIF-SUP-3`) | Perte définitive du motif antérieur |
| **A6** | La livraison efface les trois motifs | [FAIT] S1 | Après livraison, plus aucune trace d'un rejet |
| **A7** | Ni l'auteur ni la date d'un rejet ne sont enregistrés | [FAIT] | Impossible de savoir qui a rejeté (titulaire, second titulaire ou intérimaire) et quand |
| **A8** | Motif non obligatoire côté serveur ; un motif vide devient `null` (middleware `ConvertEmptyStringsToNull`) | [FAIT] S7 | Rejet sans explication possible par requête directe. Pire : l'affichage retombe sur **un ancien motif d'un autre niveau**, présenté comme le motif courant |
| **A9** | Libellé « Demandeur » pour le rejet final ; encadré en double | [FAIT] S3 | Information fausse sur l'auteur du rejet |
| **A10** | Quantités accordées conservées après un rejet final et reproposées par défaut, même si la ligne a été corrigée (quantité ou article) | [FAIT] S3, [CODE] pour le changement d'article | Risque qu'un gestionnaire valide sans relire une valeur d'un cycle précédent |
| **A11** | `gestionnaire_id` et ses dates conservés après un rejet, alors que l'indicateur vaut 0 | [FAIT] S3 | Pas d'affichage trompeur aujourd'hui (le bloc « Historique des validations » dépend des indicateurs), mais donnée incohérente pour tout futur état ou export |
| **A12** | Les onglets « Rejetées » sont toujours vides pour les rejets du circuit actuel | [CODE] | Les valideurs ne retrouvent pas les demandes qu'ils ont rejetées |
| **A13** | Les listes ne signalent pas qu'une demande « En préparation » a été rejetée | [CODE] | Le demandeur doit ouvrir chaque fiche pour le découvrir ; aucune notification |
| A14 | `soumettre` sans transaction ni verrou | [CODE] | Risque faible (double clic), sans effet sur les motifs aujourd'hui. À traiter si la soumission écrit dans un journal |

---

## 5. Comportement actuel après correction et nouvelle soumission

Le relevé ci-dessous est celui de la sonde : état de la base, puis encadrés de la fiche vue par le demandeur.

| Scénario | Étape | Base (`c_sup` / `c_gest` / `c_fin`) | Fiche |
|---|---|---|---|
| **S1** Rejet supérieur | après le rejet | SUP-1 / – / – | « Motif du rejet : (Supérieur hiérarchique) SUP-1 » ✓ (motif actif) |
| | après nouvelle soumission | SUP-1 / – / – | **idem** ✗ |
| | en attente du gestionnaire, de la validation finale, de la livraison | SUP-1 / – / – | **idem** ✗ (aussi pour le gestionnaire) |
| | après livraison | – / – / – | aucun motif |
| **S2** Rejet gestionnaire | après le rejet | – / GEST-1 / – | « (Gestionnaire) GEST-1 » ✓ |
| | après nouvelle soumission, jusqu'à la validation finale | – / GEST-1 / – | **idem** ✗ |
| **S3** Rejet final | après le rejet | – / – / FIN-1 | « (**Demandeur**) FIN-1 » et « Motif du rejet final : FIN-1 » (libellé faux, doublon) |
| | après nouvelle soumission et validation du supérieur | – / – / FIN-1 | **idem** ✗ |
| | après saisie du gestionnaire | – / – / – | aucun motif |
| **S4** Rejet final, puis rejet supérieur | après le 2e rejet | SUP-2 / – / FIN-1 | « (Demandeur) FIN-1 » : **le motif actif SUP-2 est invisible** ✗ |
| **S5** Supérieur, gestionnaire, puis supérieur | après le 3e rejet | **SUP-3** (SUP-1 écrasé) / GEST-2 / – | « (Gestionnaire) GEST-2 » : **le motif actif SUP-3 est invisible** ✗ |
| **S6** Supérieur, …, final, resaisie | après la resaisie du gestionnaire | SUP-1 / – / – | « (Supérieur hiérarchique) SUP-1 » : **un motif périmé réapparaît** ✗ |
| **S7** Rejet sans motif | rejet supérieur vide après un ancien rejet du gestionnaire | – / GEST-1 / – | « (Gestionnaire) GEST-1 » : **mauvais motif présenté comme actuel** ✗ |

**Réponses aux vérifications B :**

| Vérification | Réponse |
|---|---|
| B1. L'ancien motif reste-t-il visible après la nouvelle soumission ? | **Oui**, aux trois niveaux |
| B2. Est-il présenté comme un rejet actif ? | **Oui** : même encadré rouge « Motif du rejet », sans date ni mention de la nouvelle soumission |
| B3. Un nouveau rejet écrase-t-il le précédent ? | **Oui** au même niveau. D'un niveau à l'autre, les motifs coexistent sans ordre chronologique |
| B4. Les motifs antérieurs restent-ils accessibles ? | **Non** : aucun historique, et effacement à la livraison |
| B5. Le système distingue-t-il le motif actif des motifs historiques ? | **Non** : il ne connaît ni l'ordre ni l'actualité des motifs |

### 5.1 Contrôle des autorisations (vérifications D) [FAIT] S8, avec les tests existants

| Règle | Résultat |
|---|---|
| Personne ne rejette sa propre demande | ✅ HTTP 403 pour le supérieur, le gestionnaire et le valideur final sur leur propre demande |
| Seul l'intervenant habilité, à l'étape concernée | ✅ 403 pour un gestionnaire ou un demandeur sur le rejet du supérieur ; 403 pour les rejets du gestionnaire et final hors de leur étape |
| Le demandeur ne modifie que dans les conditions prévues | ✅ « Cette demande ne peut plus être modifiée. » dès la validation du supérieur ; « Cette demande ne peut plus être soumise. » hors « En préparation » |
| Le retour en préparation ne contourne pas les validations | ✅ Indicateurs remis à 0, les trois niveaux sont de nouveau exigés (`CircuitDemandesTest` l. 232) ; une demande livrée ne peut plus être rejetée (l. 225) |

**Les autorisations sont conformes.** Les anomalies portent uniquement sur la **traçabilité** et l'**affichage**.

---

## 6. Écarts par rapport au comportement fonctionnel cible

| Exigence cible | État actuel | Écart |
|---|---|---|
| Le motif actif est le dernier rejet ayant provoqué le retour en préparation | Motif choisi par priorité fixe, sans notion de dernier rejet | **Écart** (A2, A3, A4, A8) |
| Il est visible pendant la correction | Visible, mais parfois **un autre** motif s'affiche (S4, S5, S7) | **Écart partiel** |
| Il disparaît de l'affichage courant à la nouvelle soumission | Reste affiché jusqu'à la livraison, ou jusqu'à la saisie du gestionnaire pour le rejet final | **Écart** (A1) |
| L'historique conserve tous les rejets successifs | Écrasés et effacés | **Écart** (A5, A6) |
| Avec motif, auteur, date et étape | Ni auteur ni date ; étape implicite (colonne) | **Écart** (A7) |
| Il conserve aussi les autres décisions | Validations : dernier auteur et dernière date seulement ; soumissions, livraison, réception : aucune trace événementielle | **Écart** |
| Il n'est pas écrasé lors d'une nouvelle soumission | La soumission n'efface rien, mais il n'y a pas d'historique à préserver | Sans objet aujourd'hui |
| Ne pas modifier le circuit ni ajouter d'étape | — | La correction proposée respecte cette contrainte (§ 7) |

---

## 7. Corrections techniques recommandées [RECOMMANDATION]

### 7.1 Principe : un journal unique, un motif actif dérivé

**Une seule source de vérité :** une table d'historique des décisions **en ajout seul**. Le motif actif n'a **pas besoin de nouvelle colonne** : c'est le dernier événement du journal s'il s'agit d'un rejet **et** si la demande est « En préparation ».

À la nouvelle soumission, un événement « soumission » est ajouté. Le dernier événement n'est donc plus un rejet, et le motif cesse d'être actif **sans rien effacer**. La règle est la même pour les trois niveaux.

**Pourquoi ne pas simplement effacer les trois colonnes à la soumission ?** Cette correction minimale (une ligne dans `soumettre`) règle l'affichage courant (A1), mais **détruit le motif** sans historique, et ne règle ni A2 à A5, ni A7. Elle n'est acceptable qu'**après** la mise en place du journal, ou comme mesure provisoire explicitement acceptée.

### 7.2 Étapes proposées

| Ordre | Correction | Fichiers concernés |
|---|---|---|
| 1 | **Table `historique_demandes`** (§ 8) et modèle `HistoriqueDemande` ; relation `Demande::historique()` (`hasMany`, triée par date puis identifiant) | Nouvelle migration, nouveau modèle, `Demande.php` |
| 2 | **Service `JournalDemandes::consigner($demande, $action, $statutAvant, $motif = null)`**, sur le modèle de `App\Autorisation\JournalRoles`. Il enregistre aussi l'auteur (`auth()->id()` et le nom au moment de la décision) et la date. **Appel dans les transactions existantes**, juste après l'`update` | `rejeterSuperieur`, `rejeterGestionnaire`, `rejeterFinale`, `soumettre`, `validerSuperieur`, `valider` (saisie et modification), `validationFinale`, `livrer`, `confirmerReception` |
| 3 | **Motif obligatoire côté serveur** dans les trois rejets : `required|string|max:2000`, ou longueur à décider. Les formulaires l'exigent déjà ; aucun changement visible pour un usage normal | Les trois méthodes de rejet |
| 4 | **Affichage, partie « motif actif »** : remplacer le bloc des l. 84-112 et l'encadré des l. 287-297 de `show.blade.php` par un seul encadré, alimenté par `$demande->motifRejetActif()`. Il affiche l'étape, l'auteur, la date et le motif, **seulement si** le statut est « En préparation » et que le dernier événement est un rejet. Libellé correct « Valideur final » | `show.blade.php`, `Demande.php` (accesseur) |
| 5 | **Affichage, partie « historique des décisions »** : liste chronologique (soumission, validations, rejets avec motif, livraison, réception), visible du demandeur et des intervenants autorisés à consulter la fiche. Mise en forme dans les composants existants (carte, tableau Bootstrap déjà utilisés), **sans changer le design général** | `show.blade.php` |
| 6 | `soumettre` dans une transaction avec verrou, comme les autres transitions (A14). Indispensable dès qu'elle écrit dans le journal | `DemandeController::soumettre` |
| 7 | **Colonnes `commentaire_*` existantes :** cesser de les lire dans la fiche. Pendant une phase de transition, continuer à les écrire (compatibilité avec `LivraisonDemandeTest` et les données existantes). Plus tard, **décider** de les conserver comme copie dénormalisée ou de les abandonner. Ne pas les supprimer dans la même livraison | Contrôleur, tests |
| 8 | **À décider :** remise à `null` des quantités accordées au rejet final (A10), ou au minimum ne plus les reproposer par défaut ; remise à zéro de `gestionnaire_id`, `validateur_final_id` et de leurs dates après un rejet (A11). Le journal conserve l'information | `rejeterFinale`, `rejeterGestionnaire`, `show.blade.php` l. 637 |
| 9 | **Facultatif, à décider :** alimenter les onglets « Rejetées » depuis le journal (rejets du niveau concerné), au lieu des statuts hérités jamais écrits (A12) ; mention « rejetée, à corriger » dans « Mes demandes », **sans nouveau statut** (A13) | `indexGestionnaire`, `demandesSuperieur`, `validationFinaleIndex`, vues de listes |

**Ce que la correction ne change pas :**
- ni statut, ni transition, ni étape ;
- ni rôle, ni permission, ni politique ;
- pas de duplication : les auteurs et dates de **validation** déjà portés par `demandes` (`superieur_id`, `date_validation_superieur`…) restent en place. Le journal ajoute seulement ce qui manque, c'est-à-dire l'**événement** et sa chronologie.

---

## 8. Migrations nécessaires [RECOMMANDATION]

### 8.1 Création de la table (migration additive, aucune donnée existante modifiée)

| Colonne | Type | Rôle |
|---|---|---|
| `id` | identifiant | — |
| `demande_id` | clé étrangère vers `demandes`, indexée | Demande concernée. Les demandes sont archivées, jamais supprimées, mais choisir `cascadeOnDelete` ou `restrictOnDelete` |
| `action` | chaîne courte | `soumission`, `validation_superieur`, `rejet_superieur`, `saisie_gestionnaire`, `modification_gestionnaire`, `rejet_gestionnaire`, `validation_finale`, `rejet_finale`, `livraison`, `reception`, `reprise` |
| `statut_avant`, `statut_apres` | chaîne | Transition réelle |
| `motif` | texte, nullable | Motif du rejet ou commentaire de réception |
| `effectue_par` | clé étrangère vers `users`, `nullOnDelete` | Auteur |
| `auteur` | chaîne | Nom de l'auteur au moment de la décision. Même choix que `historique_roles.utilisateur` : l'historique reste lisible si le compte change |
| `created_at` | date | Date de la décision |

**Index :** (`demande_id`, `created_at`).

### 8.2 Reprise des données existantes

**[HYPOTHÈSE]** Des demandes en cours en production portent sans doute déjà des `commentaire_*` remplis. Leur nombre n'est pas connu, la production n'ayant pas été consultée.

**Ce qu'il est possible de reprendre :** une ligne `reprise` par colonne non vide, avec `effectue_par` à null et la mention « auteur et date inconnus ».
- Date : `updated_at` de la demande, signalée comme approximative ; ou null.
- **Impossible de reconstituer l'ordre réel des rejets passés** ni leurs auteurs.

**Préalable :** faire exécuter **par une personne habilitée**, en lecture seule, un comptage des demandes non livrées dont au moins une colonne `commentaire_superieur`, `commentaire_gestionnaire` ou `commentaire_validation_finale` est remplie. Cela permet de dimensionner la reprise.

**Aucune migration n'a été créée dans le cadre de cet audit.**

---

## 9. Scénarios de tests de non-régression

Ce sont des tests de fonctionnalité Laravel par requêtes HTTP, sur le modèle de `CircuitDemandesTest`, à ajouter lors de l'implémentation. La sonde d'audit en couvre déjà le déroulé ; elle constate le comportement actuel, sans le valider.

| N° | Scénario | Vérifications attendues après correction |
|---|---|---|
| T1 | Rejet du supérieur, correction, nouvelle soumission | Statut « En préparation » après le rejet. L'encadré « motif actif » montre l'étape « Supérieur », l'auteur, la date et le motif. **Après la nouvelle soumission, l'encadré disparaît**, et l'historique montre rejet puis soumission |
| T2 | Rejet du gestionnaire, correction, nouvelle soumission | Idem, étape « Gestionnaire » ; les trois indicateurs à 0 |
| T3 | Rejet final, correction, nouvelle soumission | Idem, étape « Valideur final » (plus « Demandeur ») ; **un seul encadré**. Quantités accordées conformes à la décision D4 |
| T4 | Rejet final, nouvelle soumission, rejet du supérieur | Le motif actif affiché est **celui du supérieur** (cas S4) |
| T5 | Rejet du supérieur, rejet du gestionnaire, rejet du supérieur | Motif actif : le dernier rejet du supérieur (S5). **Les trois motifs sont présents dans l'historique**, dans l'ordre |
| T6 | Rejet final, nouvelle soumission, saisie du gestionnaire | **Aucun ancien motif ne réapparaît** (S6) |
| T7 | Circuit complet jusqu'à la livraison et la réception, avec deux rejets | Après la livraison, **l'historique conserve les deux rejets** et toutes les décisions, avec auteur, date et étape exacts : titulaire, second titulaire ou intérimaire du supérieur, gestionnaire, valideur final |
| T8 | Rejets sans motif ou avec motif vide, par requête directe | Refusés avec un message de validation ; **aucune écriture** (statut, indicateurs, journal inchangés) (S7) |
| T9 | Autorisations | Auto-rejet refusé (403) aux trois niveaux ; rejet hors étape ou par un rôle non habilité refusé (403) ; demande livrée ou clôturée non rejetable ; **aucune ligne de journal** écrite lors d'un refus |
| T10 | Atomicité | Si l'écriture du journal échoue (exception simulée), le rejet ou la soumission est entièrement annulé (même transaction) |
| T11 | Consultation | Le demandeur et les intervenants autorisés voient l'historique ; un tiers d'une autre entité reçoit toujours 403 (`test_consultation_d_une_demande_d_une_autre_entite_refusee`) |
| T12 | Non-régression du circuit | Suites existantes vertes : `CircuitDemandesTest`, `LivraisonDemandeTest` (à ajuster seulement si D6 abandonne les colonnes `commentaire_*`), `LivraisonConcurrenceTest`, `LignesDemandeTest`, `ValidationEtRolesTest`, `DoubleValidateurSuperieurTest`, `DemandesValideesTest`, `WorkflowsDemandesTest`. Comparaison visuelle des écrans hors des nouveaux blocs |

---

## 10. Risques et dépendances

| Risque ou dépendance | Détail | Atténuation |
|---|---|---|
| Données existantes | Motifs actuels sans auteur ni date ni ordre [HYPOTHÈSE sur leur volume] | Reprise marquée « reprise » (§ 8.2) ; ne pas inventer d'auteur |
| Tests qui verrouillent l'existant | `LivraisonDemandeTest` attend l'effacement des trois `commentaire_*` à la livraison | Conserver ce comportement pendant la transition ; le journal, lui, n'est jamais effacé |
| Transactions | Le journal doit être écrit **dans** la transaction de chaque transition | `soumettre` à passer en transaction (A14) ; test T10 |
| Concurrence | `livrer` relance la transaction jusqu'à 3 fois | Écrire le journal dans la fermeture : une tentative annulée n'y laisse aucune trace |
| Affichage | Nouveaux blocs dans la fiche | Utiliser les classes et composants existants ; captures avant et après |
| Données personnelles | Le journal enregistre le nom des auteurs | Même pratique que `historique_roles` ; visibilité limitée à `peutVoirDemande` |
| Décision Q8 (`valider-demandeur`) | Hors périmètre ; statut jamais atteint | Prévoir une action de journal, sans rien activer |
| Volume | Environ 5 à 10 lignes par demande | Négligeable ; index sur (`demande_id`, `created_at`) |
| Copie morte `gestionnaire.blade copy.php` | Contient d'anciens formulaires de rejet | À ne pas modifier par erreur ; suppression à décider |

---

## 11. Décisions métier à confirmer avant implémentation

| N° | Décision | Proposition de l'audit |
|---|---|---|
| D1 | Valider le principe « motif actif dérivé du journal, retiré à la nouvelle soumission » | Oui |
| D2 | Actions à journaliser | Toutes les transitions : soumission, trois validations, saisie et modification du gestionnaire, trois rejets, livraison, réception |
| D3 | Qui voit l'historique des décisions | Toute personne autorisée à consulter la fiche ; le bloc actuel « Historique des validations » est réservé à certains rôles |
| D4 | Quantités accordées après un rejet final | Remise à `null`, ou du moins plus de proposition par défaut de l'ancienne valeur |
| D5 | Motif obligatoire côté serveur et longueur maximale | Obligatoire, 2 000 caractères |
| D6 | Avenir des colonnes `commentaire_*` | Conservées pendant la transition, puis décision séparée |
| D7 | Reprise des motifs existants | Oui, marquée « reprise », sans auteur |
| D8 | Onglets « Rejetées » et mention dans « Mes demandes » | Facultatif, dans un second temps |
| D9 | Auteurs et dates des validations annulées après un rejet | À remettre à zéro ou à conserver ; l'information reste dans le journal |

---

## 12. Conclusion

1. **Le problème existe aux trois étapes.**
   - Après les rejets du supérieur et du gestionnaire, l'ancien motif reste présenté comme actuel jusqu'à la livraison.
   - Après un rejet final, il reste jusqu'à la saisie suivante du gestionnaire, avec un libellé d'auteur faux et un doublon.
   - Dans les enchaînements de rejets, la priorité fixe de l'affichage **masque le motif réel** (S4, S5), ou **fait réapparaître un motif périmé** (S6).
2. **Les motifs ne sont pas historisés :** un champ par niveau, écrasé puis effacé, sans auteur ni date.
3. **Une correction commune est possible et souhaitable :** journal unique `historique_demandes` alimenté par toutes les transitions, motif actif dérivé du journal, motif obligatoire côté serveur, affichage « motif actif » et « historique des décisions ». **Ni le circuit ni les statuts ne changent.**
4. **Autorisations conformes :** aucun auto-rejet, rejet seulement par l'acteur habilité et à son étape, aucun contournement des validations.
5. **Non-régression :** les tests T1 à T12 (§ 9), avec en priorité les enchaînements T4 à T6 et l'atomicité T10.

**Mission arrêtée après ce rapport. Aucune implémentation sans autorisation explicite.**
