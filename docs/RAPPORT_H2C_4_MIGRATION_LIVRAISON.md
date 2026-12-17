# GESTOK : H2c-4, migration de la livraison vers `RegistreStock`

| | |
|---|---|
| **Date** | 17-12-2026 |
| **Branche** | `feature/etats-stock-cmup`, HEAD `97d33fa` (identique à `origin/feature/etats-stock-cmup`) |
| **Périmètre** | `DemandeController::livrer` uniquement : migration des écritures de stock et correction de l'anomalie « article disparu » (H2c-0, § 7.1). Aucune autre règle métier n'est modifiée. |
| **Références** | Rapports H2c-0 à H2c-3 |

**État du dépôt au démarrage :**
- HEAD `97d33fa` ; les commits locaux des phases précédentes **n'ont pas été réalisés** (aucun commit au-delà de `97d33fa`).
- `ArticleController.php` (H2c-2) et `CommandeController.php` (H2c-3) étaient modifiés ; les fichiers de H2c-0 à H2c-3 étaient non suivis.
- Aucun commit n'a été fait dans cette mission, et ces fichiers sont restés intacts, sauf l'activation prévue d'un test cible H2c-0 (§ 3).

---

## 1. Diagnostic initial et chemin d'exécution

Route `POST demandes/{id}/livrer` (`demandes.livrer`), **sans** `can:` sur la route. Autorisation dans le contrôleur : `authorize('livrer')`, puis `DemandePolicy::livrer`, puis la capacité `traiter-demandes` (rôles **Gestionnaire, SuperAdmin**).

| Étape | Avant | Nature |
|---|---|---|
| 1 | `DB::transaction(..., 3)` ; demande relue sous verrou (404 si absente) | Transaction, verrou |
| 2 | `authorize('livrer')` | Droits |
| 3 | Validation incomplète : « La demande n'a pas encore été validée complètement. » ; déjà livrée : « Demande déjà livrée » ; rejeu (une sortie existe déjà) : « Demande déjà livrée » | Contrôles |
| 4 | Lignes relues sous verrou ; aucune ligne : « Cette demande ne contient aucun article. » ; quantité négative : retour sans message ; quantité nulle : ligne ignorée | Contrôles |
| 5 | Besoin total par article ; **articles verrouillés** (`Article::whereIn()->lockForUpdate()`) | **Verrou (migré)** |
| 6 | Contrôle de tous les besoins : « Stock insuffisant pour … » — **article absent ignoré** (`if ($article && …)`) | Contrôle ; **anomalie** |
| 7 | Par ligne : **article absent ignoré** (`continue`), **décrément conditionnel** (en cas d'échec, `HttpResponseException`), **`MouvementStock::create(SORTIE …)`** | **Écritures de stock (migrées)** ; **anomalie** |
| 8 | Demande : `livraison = 1`, `date_livraison`, statut « En attente réception demandeur », commentaires effacés | Statut (non stock) |
| 9 | Journal `LIVRAISON` (lignes et quantités livrées, **y compris celles de l'article absent**) | Trace (non stock) |
| 10 | « Demande livrée » | Réponse |

Les lignes de demande n'ont ni quantité livrée ni quantité restante : la livraison est toujours **totale** (quantité accordée, ou à défaut demandée). Aucun service intermédiaire n'écrivait le stock.

**Tests existants concernés :**
- `L14/LivraisonDemandeTest` (19) et `L14/LivraisonConcurrenceTest` (4) ;
- `Securite/CircuitDemandesTest` ;
- `Finalisation/WorkflowsDemandesTest` et `ValidationEtRolesTest` ;
- `Evolution/*` (dont les quantités accordées après rejet) ;
- `Consolidation/QuantitesAccordeesSansAccordTest` ;
- `LotE/LotEActionsEtMessagesTest`, `LotsAD`, `TableauxDeBord` ;
- les tests H2c-0.

## 2. Anomalie de H2c-0 reproduite avant la correction

Les tests de l'article disparu ont été exécutés sur le code d'origine et ont **échoué pour la bonne raison**. Dans les trois cas, la livraison répondait « Demande livrée » :

| Test | Constat sur le code d'origine |
|---|---|
| `test_plusieurs_articles_dont_un_supprime_en_base_…` | « Session has unexpected key [success] » : livraison déclarée réussie |
| `test_seul_article_introuvable_…` | Aucun message d'erreur : livraison réussie sans aucune sortie |
| `test_article_supprime_pendant_la_livraison_…` (second processus) | `"success":"Demande livrée"`, `"error":null` |

L'exploration de H2c-0 avait en outre montré que le journal indiquait une quantité livrée pour l'article absent, alors qu'aucune sortie n'existait.

## 3. Fichiers modifiés et créés

| Fichier | Nature | Justification |
|---|---|---|
| `app/Http/Controllers/DemandeController.php` | **Modifié** : `livrer`, imports, constante `MESSAGE_ARTICLE_INTROUVABLE` | Migration et correction de l'anomalie. Imports `MouvementStock` et `OrigineMouvement` retirés, car ils ne servaient qu'au code migré. La variable `$motif`, devenue inutilisée, est retirée : le motif est désormais construit par `OrigineOperation::demande` avec la même fonction. |
| `tests/Feature/Stock/H2c0ReferenceEcrituresTest.php` | **Modifié** : retrait du `markTestSkipped` de `test_cible_h2c4_…` | Activation prévue dès H2c-0 (« à activer avec H2c-4 »). Seule modification d'un fichier de test existant ; aucune assertion changée. |
| `tests/Feature/Stock/H2c4LivraisonTest.php` | Créé (6 tests) | Caractérisation, article disparu, structure |
| `tests/Feature/Stock/H2c4LivraisonTransactionsTest.php` | Créé (3 tests) | Interblocages, suppression pendant la livraison (second processus) |
| `docs/RAPPORT_H2C_4_MIGRATION_LIVRAISON.md` | Créé | Présent rapport |

`RegistreStock` n'est pas modifié : `verrouiller`, `controlerDisponibilite` et `sortir` suffisent. Les modèles, migrations, routes, vues, droits et autres contrôleurs ne sont pas modifiés.

## 4. Migration vers `RegistreStock`

```php
$registre = new RegistreStock();                              // nouvelle instance à chaque tentative
$articles = $registre->verrouiller(array_keys($besoins));      // croissant, FOR UPDATE
foreach ($aLivrer as [$ligne, $q]) {                           // anomalie H2c-0
    if (! $articles->has($ligne->article_id)) {
        return back()->with('error', sprintf(self::MESSAGE_ARTICLE_INTROUVABLE, $ligne->article_id));
    }
}
try { $registre->controlerDisponibilite($besoins); }           // tous les besoins, relus sous verrou
catch (StockInsuffisant $e) { return back()->with('error', 'Stock insuffisant pour '.$e->libelle); }
foreach ($aLivrer as [$ligne, $q]) {
    try { $registre->sortir($ligne->article_id, $q, OrigineOperation::demande($demande, auth()->id())); }
    catch (StockInsuffisant $e) { throw new HttpResponseException(back()->with('error', 'Stock insuffisant pour '.$e->libelle)); }
}
// statut, journal et message inchangés ; DB::transaction(..., 3) inchangé
```

- **Supprimé :**
  - `Article::whereIn()->lockForUpdate()` ;
  - les deux branches qui ignoraient l'article absent ;
  - `Article::whereKey()->decrement()` ;
  - `MouvementStock::create`.
- **Remplacé par** `RegistreStock::sortir` : décrément conditionnel, puis `SORTIE` créée par le modèle, avec le motif historique, l'origine `DEMANDE` (identifiant et numéro), la date du moment et l'auteur.

## 5. Correction de l'anomalie des articles supprimés

- **Où :** juste après le verrouillage des articles par le registre (lecture `FOR UPDATE`, donc à jour), et **avant toute écriture**.
- **Comment :** toute ligne à livrer dont l'article n'est pas verrouillé, parce qu'il est absent, interrompt la livraison.
- **Message :** « Un article de cette demande est introuvable (article n° X) : la livraison est annulée et aucune sortie de stock n'a été enregistrée. » Il est rendu par un retour à la page précédente avec `error`, comme « Stock insuffisant pour … ».
- **Effets, vérifiés sur les données réelles :**
  - aucune sortie, ni partielle ni totale ;
  - aucune diminution de stock, même pour les articles présents de la même demande ;
  - quantités accordées et demandées inchangées ;
  - statut « En attente livraison », `livraison = 0`, `date_livraison` nulle, commentaires conservés ;
  - **aucun journal `LIVRAISON`** ;
  - une nouvelle tentative est refusée de la même façon, sans jamais aboutir à un succès partiel.
- **Disparition pendant le traitement :** reproduite de façon fiable avec un second processus. La livraison verrouille la demande et ses lignes, puis attend le verrou de l'article qu'une autre connexion est en train de supprimer. À la validation de la suppression, elle relit sous verrou, ne trouve plus l'article et refuse sans aucune écriture.
- **Cas limite** (comportement inchangé, documenté) : une ligne à quantité **nulle** dont l'article a disparu n'est pas à livrer ; elle ne produit ni sortie ni ligne de journal, et ne bloque donc pas la livraison.

## 6. Préservation des règles métier

| Élément | Preuve exécutée |
|---|---|
| **Droits** : Gestionnaire et SuperAdmin autorisés ; Consultant, ValidateurDemande, ValidateurCommande, Admin, ControleurStock, ValidateurInventaire et Demandeur refusés | `test_droits_inchanges`, `CircuitDemandesTest` |
| **Contrôles et messages existants** (validation incomplète, déjà livrée, rejeu, sans ligne, quantité négative, lignes nulles, besoin total, stock insuffisant) | `L14/LivraisonDemandeTest` (19 tests) inchangés et réussis ; `test_stock_insuffisant_…` |
| **Quantités accordées** conservées par la livraison ; jamais réinitialisées après un rejet | `test_livraison_multi_articles_…` ; `Lot2HistoriqueRejetsTest`, `CorrectifsFinauxTest::test_d4_…`, `QuantitesAccordeesSansAccordTest` (MariaDB et MySQL 8) |
| **Mouvements** : une `SORTIE` par ligne, champs identiques (auteur, motif, origine, référence, date ; sans prix, sens ni ligne d'inventaire) | `test_livraison_multi_articles_…` (champ par champ) |
| **Statut et journal** : statut « En attente réception demandeur », date, commentaires effacés, journal des lignes livrées | Idem |
| **Valorisation** : CMUP inchangé (130), sortie valorisée à 4 × 130 = 520 | Idem |
| **Redirections** : retour à la page précédente | Idem |

## 7. Atomicité et transactions

- Transaction de l'appelant, **3 tentatives** (inchangé).
- Le registre lève ses refus sans les absorber et ne valide ni n'annule la transaction.
- Le refus pour article introuvable et le refus « Stock insuffisant » précédant les écritures **retournent avant toute écriture**.
- Un refus pendant l'écriture lève une `HttpResponseException`, qui annule toute la transaction.
- Une erreur après une première sortie annule tout : `LivraisonDemandeTest::test_erreur_applicative_a_la_deuxieme_sortie_…`, `test_erreur_sql_…` (déclencheur et décrément) et `H2c4LivraisonTransactionsTest` (interblocages) sont réussis.

## 8. Interblocages et concurrence

| Scénario | Résultat |
|---|---|
| Interblocage transitoire à la 2e sortie | Opération rejouée : 1 tentative annulée, puis une seule série de sorties, un seul journal, stocks 7 et 8 |
| Interblocage persistant | 3 tentatives, puis échec : aucune sortie, aucun statut, aucun journal, transaction refermée |
| Deux livraisons de la même demande ; deux demandes sur le même article (jamais de stock négatif) ; articles croisés (aucun interblocage) ; processus tué | `L14/LivraisonConcurrenceTest` (4 / 4, MariaDB et MySQL 8) |
| Mise au rebut, paramétrage, validation d'inventaire ou réception pendant une livraison | `H2c0ConcurrenceTest`, `H2c3ReceptionTransactionsTest` réussis |
| Article supprimé pendant la livraison | Refus explicite, aucune écriture (second processus) |

À chaque tentative : nouvelle transaction (Laravel), nouvelle instance de `RegistreStock`, verrous repris, demande, lignes et stock relus, conditions métier revérifiées (déjà livrée, rejeu, disponibilité). Aucun mouvement dupliqué.

## 9. Tests avant la migration (MariaDB, exécutés)

| Commande | Résultat |
|---|---|
| `php artisan test tests/Feature/Stock/H2c4LivraisonTest.php tests/Feature/Stock/H2c4LivraisonTransactionsTest.php` | **5 réussis, 4 échecs attendus** : les 3 tests de l'anomalie (reproduite, § 2) et le test structurel (post-migration) |
| 12 fichiers ou dossiers de référence (`L14`, `CircuitDemandesTest`, `WorkflowsDemandesTest`, `ValidationEtRolesTest`, `Evolution`, `QuantitesAccordeesSansAccordTest`, `LotEActionsEtMessagesTest`, `LotsAD`, `EspacesEtAccesTest`, `NonExpositionTest`, `H2c0ReferenceEcrituresTest`, `H2c0ConcurrenceTest`) | **359 réussis, 2 ignorés** (tests cibles H2c-4 et H2c-5) |

## 10. Tests après la migration (exécutés)

**MariaDB 10.11.14**

| Commande | Résultat |
|---|---|
| Fichiers H2c-4 | **9 / 9** |
| Mêmes 12 fichiers ou dossiers de référence | **360 réussis, 1 ignoré** : le test cible H2c-4 est désormais actif et réussi ; seul le test cible H2c-5 reste ignoré |
| `php artisan test` (suite complète) | **1 152 réussis, 1 ignoré, 2 échecs** (9 342 assertions). Les 2 échecs sont historiques (Breeze : `AuthenticationTest::test_users_can_logout`, `ExampleTest`). Total = 1 142 (H2c-3) + 9 nouveaux + 1 activé. |
| `H2c4LivraisonTest` après l'ajustement décrit ci-dessous | 6 / 6 |

**MySQL 8.0.33** (instance jetable locale, port 3308, arrêtée ensuite)

| Campagne | Résultat |
|---|---|
| `tests/Feature/Stock` (1er passage) | **1 échec** : `H2c4LivraisonTest::test_livraison_multi_articles_…`. Cause : **le test lui-même**. MySQL 8 réordonne les clés des colonnes JSON du journal (les valeurs sont identiques), et le nouveau test comparait l'ordre des clés (`assertSame`). Corrigé par `assertEquals`, convention déjà retenue pour ce même phénomène (`InventaireCorrectionsFinalesTest`). Aucun code applicatif concerné. |
| `tests/Feature/Stock` (2e passage) | **80 réussis, 1 ignoré** (test cible H2c-5) |
| `H2c4LivraisonTransactionsTest` | 3 / 3 |
| `tests/Feature/L14` | 205 / 205 |
| `Securite/CircuitDemandesTest` | 14 / 14 |
| `Finalisation/WorkflowsDemandesTest` et `ValidationEtRolesTest` | 8 / 8 et 8 / 8 |
| `Evolution/Lot2HistoriqueRejetsTest`, `CorrectifsFinauxTest`, `Lot1StockEtCatalogueTest` | 15 / 15, 11 / 11, 10 / 10 |
| `Consolidation/QuantitesAccordeesSansAccordTest` | 1 / 1 |
| `tests/Feature/Inventaire` | 85 / 85 |

**Non exécutée :** la suite complète sur MySQL 8 (seules les campagnes ci-dessus).

## 11. Régressions

- **Aucune régression applicative.** Les tests de référence sont identiques avant et après, en dehors de l'anomalie corrigée.
- **Échecs préexistants :** les 2 échecs historiques Breeze.
- **Échec corrigé pendant H2c-4 :** l'ordre des clés JSON sous MySQL 8, dans un **nouveau** test (§ 10).
- **Évolution voulue :** livraison refusée lorsqu'un article est introuvable, au lieu d'un succès trompeur.

## 12. Écritures directes restantes

**Aucune** dans `DemandeController::livrer`. `test_la_livraison_ecrit_le_stock_uniquement_par_le_registre` vérifie :
- la présence de `new RegistreStock()`, `->verrouiller(`, `->controlerDisponibilite(` et `->sortir(` ;
- l'absence de `decrement(`, `increment(`, `MouvementStock::`, `'stock_disponible'`, `Article::whereIn`, `Article::whereKey` et `continue;`.

**Restent volontairement dans le contrôleur**, car ce ne sont pas des écritures de stock : le statut de la demande, la date et l'indicateur de livraison, et le journal.

**Hors périmètre, inchangés :** validation d'inventaire (H2c-5), stock initial et création (H2c-6).

## 13. État Git

| Élément | État |
|---|---|
| Branche | `feature/etats-stock-cmup` |
| Commit courant | `97d33fa` (identique à `origin/feature/etats-stock-cmup`) ; aucun commit, aucun push |
| Fichiers suivis modifiés | `app/Http/Controllers/ArticleController.php` (H2c-2), `app/Http/Controllers/CommandeController.php` (H2c-3), `app/Http/Controllers/DemandeController.php` (H2c-4) |
| Fichiers non suivis | H2c-0 (3, dont `H2c0ReferenceEcrituresTest.php`, où le test cible H2c-4 est activé), H2c-1 (11), H2c-2 (3), H2c-3 (3), H2c-4 : `tests/Feature/Stock/H2c4LivraisonTest.php`, `tests/Feature/Stock/H2c4LivraisonTransactionsTest.php`, `docs/RAPPORT_H2C_4_MIGRATION_LIVRAISON.md` |
| Migrations | Aucune |
| `git diff --check` | Aucun défaut |

## Conclusion

**H2c-4 terminé et prêt pour revue.**

- La livraison écrit le stock exclusivement par `RegistreStock`, à règles métier identiques.
- Une livraison ne peut plus être déclarée réussie lorsqu'un article est introuvable, que la disparition ait lieu avant ou pendant le traitement. Le refus est explicite, et rien n'est écrit (stock, mouvements, quantités, statut, journal).
- La livraison est validée sur MariaDB (suite complète) et MySQL 8 (campagnes ciblées).

H2c-5 n'est pas commencé.
