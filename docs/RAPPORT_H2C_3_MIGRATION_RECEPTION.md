# GESTOK : H2c-3, migration de la réception des commandes vers `RegistreStock`

| | |
|---|---|
| **Date** | 16-12-2026 |
| **Branche** | `feature/etats-stock-cmup`, HEAD `97d33fa` (identique à `origin/feature/etats-stock-cmup`) |
| **Périmètre** | `CommandeController::livrer` (réception) uniquement. Les règles métier sont inchangées ; la seule évolution technique, explicitement demandée, est le passage à 3 tentatives (DC-2). |
| **Références** | Rapports H2c-0, H2c-1 et H2c-2 |

---

## 1. Diagnostic initial

**État du dépôt :** HEAD `97d33fa`. Un fichier suivi était modifié (`ArticleController.php`, H2c-2) et les fichiers H2c-0, H2c-1 et H2c-2 n'étaient pas commités. Ils ont été laissés intacts.

**Chemin de réception** : route `PUT commandes/{id}/livrer` (`commandes.livrer`), middleware `can:receptionner-commandes`, accordé **au rôle Gestionnaire seul** (`Capacites`, décision A1).

| Étape | Code (avant) | Nature |
|---|---|---|
| 1 | Validation : `date_livraison` (`required|date`), `quantites.*` (`nullable|integer|min:0`), `jeton_reception` (`required|string|max:64`) | Saisie |
| 2 | `DB::transaction(...)` **en 1 seule tentative** ; commande relue sous verrou (404 si absente) | Transaction |
| 3 | Commande non validée : « Validez d'abord la commande » | Contrôle |
| 4 | Jeton déjà enregistré : « Cette réception a déjà été enregistrée. » | Anti-rejeu |
| 5 | Lignes de la commande relues sous verrou, par ordre d'identifiant | Verrou |
| 6 | Ligne étrangère à la commande : 403 | Contrôle |
| 7 | Quantité supérieure au reste : « Quantité reçue supérieure à la quantité restante pour … » ; aucune quantité : « Aucune quantité reçue n'a été saisie. » | Contrôles |
| 8 | **Articles verrouillés par identifiant croissant** (`Article::whereIn()->lockForUpdate()`) ; plancher du comptage | **Verrou (migré)** et contrôle |
| 9 | `ReceptionCommande::create` (jeton, date, total, auteur) | Trace (non stock) |
| 10 | Pour chaque ligne : **reverrouillage de l'article** (`firstOrFail`), mise à jour de `quantite_livree` et `quantite_restante`, **`$article->increment('stock_disponible')`**, **`MouvementStock::create(ENTREE …)`** | **Écritures de stock (migrées)** ; quantités de ligne (non stock) |
| 11 | Commande soldée : `livraison = 1`, `date_livraison` | Statut (non stock) |
| 12 | Retour : « Réception enregistrée » | Réponse |

Aucun service ni modèle intermédiaire n'écrivait le stock. `MouvementStock::creating` fige le coût du stock initial au premier mouvement ; la valorisation (`Valorisation`) relit les mouvements, et le CMUP rejoue les entrées à leur prix.

## 2. Fichiers modifiés et créés

| Fichier | Nature | Justification |
|---|---|---|
| `app/Http/Controllers/CommandeController.php` | **Modifié** (méthode `livrer` et imports) | Verrouillage et écritures de stock par `RegistreStock` ; 3 tentatives (DC-2). Suppression de l'import `MouvementStock`, devenu inutilisé (il ne servait qu'à l'écriture migrée). |
| `tests/Feature/Stock/H2c3ReceptionTest.php` | Créé (5 tests) | Caractérisation : réception multi-articles partielle puis soldée, champs, quantités, statuts, CMUP ; refus, messages et redirections ; droits ; rejet puis nouvelle soumission ; test structurel |
| `tests/Feature/Stock/H2c3ReceptionTransactionsTest.php` | Créé (3 tests) | Interblocage rejoué ; interblocage persistant ; réception pendant une livraison (second processus) |
| `docs/RAPPORT_H2C_3_MIGRATION_RECEPTION.md` | Créé | Présent rapport |

Aucun autre fichier modifié : `RegistreStock` (inchangé, aucune méthode manquante), modèles, migrations, routes, vues, droits, autres contrôleurs.

## 3. Migration réalisée

```php
$registre = new RegistreStock();                                           // nouvelle instance à chaque tentative
$articlesRecus = $registre->verrouiller(array_map(fn ($r) => $r[0]->article_id, $aRecevoir));   // croissant
// plancher du comptage inchangé (mêmes libellés)
ReceptionCommande::create([...]);                                          // inchangé
foreach ($aRecevoir as [$ligne, $quantiteRecue]) {
    $article = $articlesRecus->get($ligne->article_id) ?? throw (new ModelNotFoundException())->setModel(Article::class, [...]);  // 404 comme firstOrFail()
    $ligne->update([...]);                                                 // inchangé
    $registre->entrer($article->id, $quantiteRecue, OrigineOperation::commande($commande, (float) $ligne->prix_unitaire, $dateReception, auth()->id()));
}
// solde de la commande et message inchangés
}, 3);   // DC-2
```

- **Supprimé :**
  - le second verrou par article (le registre a déjà verrouillé tous les articles, par ordre croissant) ;
  - `$article->increment('stock_disponible')` ;
  - `MouvementStock::create`.
- **Remplacé par** `RegistreStock::entrer` :
  - incrément inconditionnel du stock disponible, comme avant ;
  - `ENTREE` créé par le modèle, avec le prix de la ligne, l'origine `COMMANDE` (identifiant et numéro du bon), le motif « Réception commande N° … », la date de réception et l'auteur.
- `OrigineOperation::commande` est la fabrique créée en H2c-1, qui reproduit exactement ce motif.

## 4. Préservation métier

| Élément | Avant | Après | Preuve exécutée |
|---|---|---|---|
| **Droits** | Gestionnaire seul | Inchangé | `test_seul_le_gestionnaire_receptionne` : ValidateurCommande, SuperAdmin, Consultant, Admin, Demandeur, ControleurStock et ValidateurInventaire reçoivent 403 ; non connecté : connexion. `A1CommandesTest`. |
| **Quantités de commande** (reçue, restante, contrôle du reste) | — | Inchangées | Réception partielle (4/4 et 2/3), puis solde (3/3) |
| **Quantités après rejet et nouvelle soumission** | Lignes conservées telles quelles (C3) | Inchangé | `test_commande_rejetee_puis_resoumise_…` : rejet motivé, quantités conservées, nouvelle soumission, validation, réception complète |
| **Quantités accordées des demandes** (règle impérative) | Jamais réinitialisées après un rejet ; modification explicite, motivée et tracée | **Non concernées** : H2c-3 ne touche aucun code des demandes | `Lot2HistoriqueRejetsTest` (dont `test_26_27_28…`), `CorrectifsFinauxTest::test_d4_…` et `QuantitesAccordeesSansAccordTest` réussis sur MariaDB (suite complète) et MySQL 8 |
| **CMUP** | Entrée au prix de la ligne, CMUP pondéré | Inchangé | CMUP (10 × 100 + 4 × 130) / 14 ; valeur de l'entrée 520 ; second article à 50 |
| **Gel du coût** | Au premier mouvement (modèle) | Inchangé | Statut `FIGE`, coût 100 |
| **Mouvements** | `ENTREE`, prix, motif, origine, auteur, date | Champs identiques, vérifiés un à un (sens et ligne d'inventaire nuls) | `test_reception_multi_articles_…` |
| **Réception tracée** (`receptions_commandes`) | Jeton, date, total, auteur | Inchangé | Idem |
| **Statuts** | `livraison` et `date_livraison` quand la commande est soldée | Inchangé | Partielle : 0 ; soldée : 1 et date |
| **Messages et redirections** | 6 messages, 403, 404, erreurs de validation, retour à la page précédente | Inchangés | `test_refus_messages_et_redirections_…` |

## 5. Transactions

- **Atomicité :**
  - toute erreur annule la transaction de l'appelant : réception, lignes, stock, mouvements et statut ;
  - le registre lève et n'absorbe rien, et ne valide ni n'annule la transaction.

  Preuves : `DoubleComptageStockTest::test_interruption_pendant_la_reception_rien_n_est_ecrit` (panne au 2e mouvement), `CommandesTest::test_reception_atomique_…`, `test_interblocage_persistant_…`.
- **Verrouillage :**
  - commande, puis lignes (contrôleur), puis articles par identifiant croissant (registre) ;
  - écriture refusée sans verrou valide ;
  - l'ancien reverrouillage redondant a disparu.
- **Interblocages (DC-2) :** **3 tentatives** (contre 1 avant). Chaque tentative :
  - ouvre une nouvelle transaction (Laravel) ;
  - crée une nouvelle instance de `RegistreStock` ;
  - reprend tous les verrous ;
  - relit la commande, les lignes et le jeton.

  Aucun double enregistrement : la tentative annulée n'a rien laissé, et le jeton est contrôlé à nouveau.
- **Concurrence :**
  - même réception envoyée deux fois, ou deux réceptions dépassant le reste : `ReceptionCommandeConcurrenceTest` ;
  - réception pendant une livraison du même article : la réception attend, puis 10 − 4 + 5 = 11, sans variation perdue.

## 6. Tests de référence avant la migration (MariaDB, exécutés)

| Commande | Résultat |
|---|---|
| `php artisan test tests/Feature/Stock/H2c3ReceptionTest.php tests/Feature/Stock/H2c3ReceptionTransactionsTest.php` | **5 réussis, 3 échecs attendus par construction** : `test_la_reception_ecrit_le_stock_uniquement_par_le_registre` (structure post-migration) ; `test_interblocage_operation_complete_rejouee_une_seule_reception` (une seule tentative avant, donc pas de reprise) ; `test_interblocage_persistant_…` (1 tentative mesurée au lieu de 3). Ces 3 tests encodent la migration et DC-2. |
| Tests existants de la réception (13 fichiers ou dossiers : `DoubleComptageStockTest`, `A1CommandesTest`, `ExportCommandesConsultantTest`, `CorrectifsFinauxTest`, `CommandesTest`, `ReceptionCommandeConcurrenceTest`, `InventaireComptageTest`, `InventaireNonRegressionTest`, `LotEActionsEtMessagesTest`, `IndicateursStocksCommandesTest`, `NonExpositionTest`, `H2c0ReferenceEcrituresTest`, `tests/Feature/LotsAD`) | **106 réussis, 1 ignoré** (test cible H2c-4) |

## 7. Tests après la migration (exécutés)

**MariaDB 10.11.14**

| Commande | Résultat |
|---|---|
| Fichiers H2c-3 | **8 / 8** (99 assertions) |
| Mêmes 13 fichiers ou dossiers de référence | **106 réussis, 1 ignoré**, identique à la référence |
| `php artisan test` (suite complète) | **1 142 réussis, 2 ignorés, 2 échecs** (9 265 assertions). Les 2 échecs sont historiques (Breeze : `AuthenticationTest::test_users_can_logout`, `ExampleTest`). Total = référence H2c-2 (1 138) + 8. |

**MySQL 8.0.33** (instance jetable locale, port 3308, arrêtée ensuite)

| Campagne | Résultat |
|---|---|
| `tests/Feature/Stock` (H2a à H2c-3) | **70 réussis, 2 ignorés** (604 assertions), « OK, but some tests were skipped » |
| `Finalisation/CommandesTest` | 7 / 7 |
| `Finalisation/ReceptionCommandeConcurrenceTest` | 2 / 2 |
| `Consolidation/DoubleComptageStockTest` | 6 / 6 |
| `Consultant/A1CommandesTest` | 6 / 6 |
| `tests/Feature/Inventaire` | 85 / 85 |
| `Evolution/Lot2HistoriqueRejetsTest` (quantités accordées après rejet) | 15 / 15 |
| `Evolution/CorrectifsFinauxTest` | 11 / 11 |
| `Consolidation/QuantitesAccordeesSansAccordTest` | 1 / 1 |

**Non exécutée :** la suite complète sur MySQL 8 (seules les campagnes ci-dessus).

## 8. Régressions

- **Aucune régression** introduite par H2c-3 : les tests de référence sont identiques avant et après.
- **Échecs préexistants :** les 2 échecs historiques Breeze, sans lien avec la réception.
- **Évolution voulue :** 3 tentatives au lieu de 1 (DC-2). Un interblocage transitoire n'aboutit plus à une erreur serveur : la réception est rejouée et réussit.

## 9. Écritures restantes

- **Dans `CommandeController::livrer` :** aucune écriture directe du stock ni des mouvements. `test_la_reception_ecrit_le_stock_uniquement_par_le_registre` vérifie l'absence de `increment(`, `decrement(`, `MouvementStock::`, `'stock_disponible'`, `Article::whereKey` et `Article::whereIn`, et la présence de `new RegistreStock()`, `->verrouiller(` et `->entrer(`.
- **Écritures non liées au stock, conservées volontairement dans le contrôleur :**
  - `ReceptionCommande` (trace) ;
  - `quantite_livree` et `quantite_restante` des lignes ;
  - le statut de la commande.
- **Hors périmètre, inchangés :** la livraison (H2c-4), l'inventaire (H2c-5), le stock initial et la création (H2c-6).

## 10. État Git

| Élément | État |
|---|---|
| Branche | `feature/etats-stock-cmup` |
| Commit courant | `97d33fa` (identique à `origin/feature/etats-stock-cmup`) |
| Fichiers suivis modifiés | `app/Http/Controllers/ArticleController.php` (H2c-2), `app/Http/Controllers/CommandeController.php` (H2c-3) |
| Fichiers non suivis | H2c-0 (3), H2c-1 (11), H2c-2 (3), H2c-3 : `tests/Feature/Stock/H2c3ReceptionTest.php`, `tests/Feature/Stock/H2c3ReceptionTransactionsTest.php`, `docs/RAPPORT_H2C_3_MIGRATION_RECEPTION.md` |
| Migrations | Aucune |
| Commit et push | Aucun |
| `git diff --check` | Aucun défaut |

## Conclusion

**H2c-3 terminé et prêt pour revue.**

- La réception écrit le stock exclusivement par `RegistreStock`, à comportement métier identique : droits, quantités, CMUP, mouvements, statuts, messages et redirections.
- Elle est atomique et bénéficie de 3 tentatives (DC-2).
- Elle est validée sur MariaDB (suite complète) et MySQL 8 (campagnes ciblées).

H2c-4 n'est pas commencé.
