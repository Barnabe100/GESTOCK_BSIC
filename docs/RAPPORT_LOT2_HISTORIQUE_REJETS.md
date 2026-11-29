# GESTOK : évolution du module Demandes, lot 2 (rejets, historique des décisions)

**Date :** 29/11/2026

**Branche :** `feature/evolution-module-demandes`

**Statut :** implémenté et testé en local (`gestok_test`). Aucun commit.

**Référence :** `docs/AUDIT_REJETS_CORRECTIONS_HISTORIQUE.md` (anomalies A1 à A14).

---

## 1. Architecture

| Élément | Rôle |
|---|---|
| Table `historique_demandes` (migration `2026_11_29_000001_creer_historique_demandes.php`) | Journal **en ajout seul** : `demande_id`, `action`, `etape`, `statut_avant`, `statut_apres`, `motif`, `donnees` (JSON), `effectue_par`, `auteur` (nom au moment de la décision), `created_at`. Index (`demande_id`, `id`) et (`action`, `created_at`) |
| Modèle `App\Models\HistoriqueDemande` | Lecture seule pour l'application : toute modification ou suppression lève une `LogicException` |
| Service `App\Demandes\JournalDemandes` | **Seul point d'écriture**, sur le modèle de `JournalRoles`. Il refuse toute écriture hors transaction (atomicité), valide les motifs (D5) et calcule le motif actif (D7) |
| `Demande::historique()` et `Demande::motifRejetActif()` | Relation chronologique et motif actif |

**Conventions reprises :** `historique_roles` (nom de l'auteur conservé, clé étrangère `nullOnDelete`), migration additive commentée, service injecté par le conteneur.

## 2. Événements journalisés (D6)

Chaque transition écrit son événement **dans la même transaction** que l'opération métier.

| Action | Étape | Méthode | Contenu particulier |
|---|---|---|---|
| `creation` | demandeur | `DemandeController::store` (désormais en transaction) | — |
| `soumission` / `nouvelle_soumission` | demandeur | `soumettre` (désormais en transaction, avec verrou) | `nouvelle_soumission` si le journal contient déjà un rejet |
| `validation_superieur` / `rejet_superieur` | superieur | `validerSuperieur`, `rejeterSuperieur` | Motif |
| `validation_gestionnaire` / `modification_quantites` | gestionnaire | `valider` | Lignes avant et après, motif si modification (D8) |
| `rejet_gestionnaire` | gestionnaire | `rejeterGestionnaire` | Motif |
| `validation_finale` / `rejet_final` | validation_finale | `validationFinale`, `rejeterFinale` | Motif |
| `livraison` | livraison | `livrer` | Quantités livrées par article. Une tentative relancée après un conflit ne laisse aucune trace |
| `reception` | reception | `confirmerReception` (désormais en transaction, avec verrou) | Commentaire de réception |

## 3. Motif obligatoire (D5)

- Pour les trois rejets, le motif est contrôlé côté serveur **avant toute écriture** : non vide une fois les espaces de début et de fin retirés (espaces insécables compris), 1 000 caractères au plus.
- Messages :
  - « Le motif du rejet est obligatoire. »
  - « Le motif du rejet ne peut pas dépasser 1 000 caractères. »
- Les autorisations sont vérifiées **avant** le motif : une personne non habilitée reçoit toujours 403.
- Les zones de saisie portent `maxlength="1000"`, ce qui ne change pas le rendu.

## 4. Motif actif et nouvelle soumission (D7, D10)

- **Motif actif :** dernier événement du journal, s'il s'agit d'un rejet **et** si la demande est « En préparation ». La nouvelle soumission ajoute un événement : le motif cesse d'être actif **sans être effacé**.
- **Encadré rouge de la fiche :** il affiche l'étape (Supérieur hiérarchique, Gestionnaire, Valideur final), le motif, la date et l'auteur. L'ancien libellé faux « Demandeur » et le doublon « Motif du rejet final » sont supprimés.
- **Les colonnes `commentaire_*` ne déterminent plus l'affichage.** Elles sont **conservées** avec leurs valeurs, toujours alimentées par les rejets, et leur comportement existant (effacement à la livraison, testé) est inchangé. Une demande antérieure au journal qui porte encore ces valeurs les affiche, en petit et sans encadré rouge, dans « Historique des décisions » : « Motifs enregistrés avant la mise en place du journal (auteur et date non disponibles) ». Aucun auteur ni aucune date n'est inventé, et aucune procédure de reprise n'est créée.

## 5. Quantités accordées après un rejet final (D8)

- Le rejet final **ne touche pas** aux quantités accordées. Elles restent après la nouvelle soumission et sont reproposées au gestionnaire.
- **Modification volontaire :** est une modification toute valeur saisie **différente d'une quantité déjà accordée**, y compris une remise à zéro. Elle exige un **motif** (mêmes règles que D5) et est journalisée avec l'auteur, la date, les anciennes et les nouvelles valeurs et le motif.
- Une validation qui reprend les valeurs conservées sans les changer n'exige pas de motif. Une ressaisie identique n'est pas journalisée.
- Les quantités demandées ne sont jamais modifiées.
- **Champ « Motif de la modification des quantités déjà accordées » :**
  - toujours présent dans la fenêtre de modification de la fiche ;
  - présent dans les fenêtres de saisie des listes (`gestionnaire`, `index`) dès qu'une ligne porte déjà une quantité accordée.

**Confirmé (correctifs finaux, D4) :** la « réinitialisation » est traitée comme une nouvelle saisie (par exemple à zéro), motivée. Il n'existe pas d'action séparée « remettre à vide » : une quantité vide signifie « pas encore décidée ».

## 6. Consultation de l'historique (D9)

Le bloc « Historique des décisions » fait partie de la fiche de la demande. Il obéit donc **exactement** au contrôle serveur existant de la fiche (`User::peutVoirDemande`) :
- le propriétaire ;
- l'entité du demandeur ;
- le supérieur désigné ou habilité, intérim compris ;
- le circuit de réception ;
- les rôles qui ont `consulter-toutes-demandes`.

**Aucun droit nouveau.** Un identifiant modifié dans l'URL donne 403 (testé pour un demandeur, un supérieur et un consultant d'une autre entité).

## 7. Fichiers

**Créés :**
- `database/migrations/2026_11_29_000001_creer_historique_demandes.php`
- `app/Models/HistoriqueDemande.php`
- `app/Demandes/JournalDemandes.php`

**Modifiés :**

| Fichier | Modification |
|---|---|
| `app/Models/Demande.php` | Relation `historique()`, méthode `motifRejetActif()` |
| `app/Http/Controllers/DemandeController.php` | Journal dans toutes les transitions ; motif obligatoire ; règle D8 ; `store`, `soumettre` et `confirmerReception` en transaction |
| `resources/views/demandes/show.blade.php` | Encadré du motif actif, bloc « Historique des décisions », motifs antérieurs au journal, champ du motif de modification |
| `resources/views/demandes/gestionnaire.blade.php`, `index.blade.php` | Champ du motif de modification (si des quantités sont déjà accordées) ; `maxlength` des motifs |
| `resources/views/demandes/indexSuperieur.blade.php`, `validationFinale/index.blade.php` | `maxlength` des motifs de rejet |
| `tests/Feature/Finalisation/WorkflowsDemandesTest.php` | Une seconde saisie qui modifie des quantités déjà accordées exige maintenant un motif (D8) : le refus sans motif est vérifié, puis la saisie motivée |

## 8. Tests

**Fichier :** `tests/Feature/Evolution/Lot2HistoriqueRejetsTest.php` (15 tests, 301 vérifications, scénarios 13 à 30).

| N° | Test |
|---|---|
| 13 à 15 | `test_13_14_15_…`, une variante par niveau : rejet, encadré (étape, motif, date), correction, nouvelle soumission, encadré retiré, motif dans l'historique, reprise jusqu'à la livraison |
| 16 et 17 | Rejet final puis rejet du supérieur ; rejet du gestionnaire puis rejet du supérieur : le motif affiché est le **nouveau** |
| 18, 19, 21, 30 | Dix rejets successifs à tous les niveaux : motif actif toujours le dernier ; aucun ancien motif réaffiché, même après la saisie du gestionnaire ; historique complet, dans l'ordre |
| 20 | Anciennes colonnes sans journal : aucun motif actif ; valeurs conservées et consultables |
| 22 | Auteur, date, étape, statuts avant et après de chaque décision, de la création à la réception |
| 23 et 24 | Motif absent, vide, fait d'espaces, ou trop long : refusé sans écriture ; 1 000 caractères acceptés |
| 25 | Périmètres de consultation : 3 refus, 6 accès autorisés |
| 26 à 28 | Quantités conservées après le rejet final et la nouvelle soumission ; modification sans motif refusée ; modification et remise à zéro motivées et journalisées (anciennes et nouvelles valeurs) ; quantité demandée intacte |
| 29 | Échec simulé du journal : la livraison (stock, mouvements, statut) et le rejet sont entièrement annulés |
| — | Le journal refuse toute modification et toute suppression |

## 9. Limites et points à valider

1. **Onglets « Rejetées »** des listes du supérieur, du gestionnaire et de la validation finale : toujours vides pour les rejets du circuit actuel (anomalie A12 de l'audit). Les alimenter depuis le journal est possible, mais n'est pas demandé dans cette mission.
2. **Garde « hors transaction » :** elle protège l'exécution réelle. En test, PHPUnit ouvre déjà une transaction : l'atomicité est donc démontrée par le test 29, pas par cette garde.
3. **Notifications :** aucune n'existe pour les demandes, et aucune n'a été ajoutée (hors périmètre).
4. **Colonnes `commentaire_*` :** elles sont conservées. Leur abandon éventuel serait une décision distincte.

## 10. Mise à jour : correctifs finaux (29/11/2026)

Voir `docs/RAPPORT_CORRECTIFS_FINAUX.md`.

- **D4 confirme le fonctionnement implémenté :**
  - quantités conservées après tout rejet et toute nouvelle soumission ;
  - aucun bouton « Réinitialiser » ;
  - modification ligne par ligne, zéro permis ;
  - motif obligatoire, côté serveur ;
  - journal dans la même transaction (demande, article, anciennes et nouvelles valeurs, auteur, date, motif).

  Aucune modification de code n'a été nécessaire. Les scénarios 25 à 32 sont couverts par `CorrectifsFinauxTest::test_d4_25_a_32_…`.
- **D3 s'ajoute à D4 :** toute modification volontaire est aussi contrôlée par rapport au stock disponible du moment.

## 11. Mise à jour : anomalie C (30/11/2026)

- **Onglets « Rejetées » :** le point 1 du § 9 est réglé. Les trois onglets affichent les rejets **actuels** de leur niveau (statut « En préparation » et dernier événement du journal = rejet de ce niveau, comme le motif actif).
- **Après une nouvelle soumission :** la demande quitte l'onglet, et l'ancienne décision reste dans l'historique.

