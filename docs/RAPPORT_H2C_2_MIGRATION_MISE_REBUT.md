# GESTOK : H2c-2, migration de la mise au rebut vers `RegistreStock`

| | |
|---|---|
| **Date** | 16-12-2026 |
| **Branche** | `feature/etats-stock-cmup`, HEAD `97d33fa` (identique à `origin/feature/etats-stock-cmup`) |
| **Périmètre** | `ArticleController::miseRebut` uniquement. Le fonctionnement métier est inchangé : seule la mécanique interne d'écriture change. |
| **Références** | `docs/RAPPORT_H2C_0_TESTS_REFERENCE.md`, `docs/RAPPORT_H2C_1_REGISTRE_STOCK.md` |

---

## 1. État initial du dépôt

| Contrôle | Constat |
|---|---|
| Branche, HEAD | `feature/etats-stock-cmup`, `97d33fa`, identique à GitHub |
| Fichiers suivis modifiés | Aucun |
| Fichiers H2c-0 et H2c-1 | **Non commités** (non suivis), laissés intacts : 3 fichiers H2c-0, 11 fichiers H2c-1 |
| Risque d'écrasement | Aucun : H2c-2 ne touche à aucun de ces fichiers |

## 2. Fonctionnement de la mise au rebut avant la migration (référence)

Route `PUT /articles/{id}/rebut` (`articles.rebut`), middleware `can:gerer-stock` : Gestionnaire, et SuperAdmin par la permission.

1. **Validation :** `quantite` `required|integer|min:1`, `motif` `required`, `date_rebut` `required|date`. Erreurs rattachées aux champs, retour à la page précédente.
2. **Transaction** `DB::transaction(..., 3)` : 3 tentatives en cas d'interblocage.
3. **Verrou :** `Article::whereKey($id)->lockForUpdate()->firstOrFail()` ; article absent : 404.
4. Si `stock_disponible < quantité` : retour avec « Stock insuffisant », sans écriture.
5. **Plancher du comptage** (`PlancherComptage::refus`) : retour avec le message de date antérieure au comptage, sans écriture.
6. **Décrément conditionnel** `stock_disponible >= q`. En cas d'échec, `HttpResponseException` « Stock insuffisant » : toute la transaction est annulée.
7. **`MouvementStock::create`** :
   - `article_id`, `user_id` = utilisateur connecté, `type` = `REBUT` ;
   - `source_type` = `MISE_AU_REBUT`, sans `source_id` ni référence ;
   - `quantite`, `motif` et `date_mouvement` = date saisie ;
   - sans prix, sans sens.
8. **Retour** à la page précédente avec « Article mis au rebut ».

**Traces :** le mouvement seul (aucun journal dédié). **Valorisation :** le rebut sort au CMUP courant, sans le modifier (`Valorisation`).

Cette référence a été **exécutée** sur le code d'origine avant toute modification :
- 260 tests existants liés à la mise au rebut, jeux de données compris (§ 10) : tous réussis ;
- 8 tests de caractérisation H2c-2, écrits puis exécutés sur le code d'origine : 8 / 8 (§ 8).

## 3. Fichiers modifiés et créés

| Fichier | Nature | Justification |
|---|---|---|
| `app/Http/Controllers/ArticleController.php` | **Modifié** : méthode `miseRebut` (20 lignes ajoutées, 18 supprimées) et 4 imports | Remplacement du verrou, du décrément et de la création du mouvement par `RegistreStock`. Aucune autre méthode n'est touchée. |
| `tests/Feature/Stock/H2c2MiseAuRebutTest.php` | Créé (6 tests) | Caractérisation : réponses, messages, redirections, ordre des contrôles, droits, champs, valorisation ; test structurel |
| `tests/Feature/Stock/H2c2MiseAuRebutTransactionsTest.php` | Créé (3 tests) | Interblocages (reprise, 3 échecs) ; deux mises au rebut simultanées (second processus) |
| `docs/RAPPORT_H2C_2_MIGRATION_MISE_REBUT.md` | Créé | Présent rapport |

Aucun autre fichier modifié : ni `RegistreStock`, ni modèles, ni migrations, ni routes, ni vues, ni droits.

## 4. Utilisation de `RegistreStock`

```php
return DB::transaction(function () use ($request, $id) {
    $registre = new RegistreStock();                         // nouvelle instance à chaque tentative
    $article = $registre->verrouiller([(int) $id])->get((int) $id)
        ?? throw (new ModelNotFoundException())->setModel(Article::class, [$id]);   // 404, comme firstOrFail()
    $quantite = (int) $request->quantite;

    try { $registre->controlerDisponibilite([$article->id => $quantite]); }
    catch (StockInsuffisant) { return back()->with('error', 'Stock insuffisant'); }

    if ($refus = app(PlancherComptage::class)->refus(...)) { return back()->with('error', $refus); }

    try { $registre->rebuter($article->id, $quantite, OrigineOperation::miseAuRebut($request->motif, $request->date_rebut, auth()->id())); }
    catch (StockInsuffisant) { throw new HttpResponseException(back()->with('error', 'Stock insuffisant')); }

    return back()->with('success', 'Article mis au rebut');
}, 3);
```

- **Contrats du registre respectés** (H2c-1) :
  - `verrouiller` (`FOR UPDATE`, identifiant croissant) ;
  - `controlerDisponibilite` (stock disponible relu sous verrou) ;
  - `rebuter` (décrément conditionnel et `MouvementStock::create` avec l'origine `MISE_AU_REBUT`).
- **Aucune méthode concurrente** n'a été créée, et le registre n'a pas été modifié.
- **Plus aucune écriture directe** dans `miseRebut` : ni `decrement`, ni `MouvementStock::`, ni `lockForUpdate`. Un test structurel le vérifie.

## 5. Responsabilités conservées dans le contrôleur

- Autorisation (route `can:gerer-stock`, inchangée).
- Validation des saisies.
- Ordre des contrôles : stock, puis plancher.
- Plancher du comptage (`PlancherComptage`).
- Messages et redirections (« Stock insuffisant », message de plancher, « Article mis au rebut »).
- Transaction et nombre de tentatives (3).
- Traduction des refus du registre : `StockInsuffisant` devient soit un retour simple, avant toute écriture, soit une `HttpResponseException`, qui annule tout, exactement comme avant.

## 6. Garanties transactionnelles

| Garantie | Mécanisme | Preuve exécutée |
|---|---|---|
| Article verrouillé avant écriture, verrou reconnu | `verrouiller` puis `rebuter` (le registre refuse sans verrou valide) | Tests `RegistreStock*` (H2c-1) ; succès H2c-2 |
| Contrôle sur une lecture postérieure au verrou | `controlerDisponibilite` relit `FOR UPDATE` | `test_deux_mises_au_rebut_simultanees_jamais_de_stock_negatif` |
| Mouvement par le modèle | `rebuter` → `MouvementStock::create` | Champs vérifiés un à un (§ 8) |
| Stock et mouvement dans la même transaction, annulation complète | Transaction de l'appelant ; refus levés et jamais absorbés | `test_mise_au_rebut_echec_a_l_ecriture_du_mouvement_rien_n_est_ecrit` (H2c-0) ; `test_trois_interblocages_echec_sans_aucune_ecriture` |
| Le registre ne valide ni n'annule la transaction | Contrat H2c-1 | `test_trois_interblocages…` (niveau de transaction revenu à 0 par l'appelant seul) |

## 7. Gestion des interblocages

- **3 tentatives conservées**, comme à l'origine (`DB::transaction(..., 3)`).
- **Opération complète rejouée :** verrou, contrôles, plancher, écriture.
- **Aucun verrou périmé :** une nouvelle instance de `RegistreStock` est créée à chaque tentative (et une instance réutilisée par erreur serait elle-même refusée, cf. H2c-1).
- **Aucun état métier** conservé entre les tentatives.
- **Aucun mouvement en double :**
  - interblocage à la 1re tentative : 2 tentatives, **1 seul** mouvement, décrément appliqué une seule fois ;
  - 3 interblocages : échec, **aucune** écriture, 3 tentatives exactement.
- Les autres opérations ne sont pas modifiées.

## 8. Résultats MariaDB 10.11.14 (exécutés en H2c-2)

| N° | Commande | Moment | Résultat |
|---|---|---|---|
| 1 | `php artisan test --filter='<13 tests existants liés au rebut>'` | **Avant** la migration | **260 / 260** (389 assertions ; jeux de données de `MatriceAccesModulesTest` compris) |
| 2 | `php artisan test tests/Feature/Stock/H2c2MiseAuRebutTest.php tests/Feature/Stock/H2c2MiseAuRebutTransactionsTest.php` | **Avant** la migration (8 tests de caractérisation) | **8 / 8** (86 assertions) |
| 3 | Mêmes fichiers, avec le test structurel ajouté | **Après** la migration | **9 / 9** (94 assertions) |
| 4 | Même filtre que la commande 1 | **Après** la migration | **260 / 260** (389 assertions) |
| 5 | `php artisan test` (suite complète) | **Après** la migration | **1 134 réussis, 2 ignorés, 2 échecs** (9 166 assertions). Les 2 échecs sont historiques : `AuthenticationTest::test_users_can_logout` et `ExampleTest`. Les 2 tests ignorés sont les tests cibles de H2c-0. |

Le total de la commande 5 (1 138) est égal à 1 093 (référence H2b) + 14 (H2c-0) + 22 (H2c-1) + 9 (H2c-2).

**Tests H2c-2 et ce qu'ils vérifient :**
- **Succès :** redirection vers la page précédente, message, aucune erreur ; champs exacts du mouvement ; Δ −4 du stock disponible et du registre ; **CMUP inchangé (130)** et **rebut valorisé à 4 × 130 = 520**.
- **Quantité :** supérieure au stock, refusée (« Stock insuffisant », redirection, aucune écriture) ; égale au stock, acceptée.
- **Saisies invalides** (0, −2, « abc », 2,5, champs absents, date invalide) : erreurs sur le bon champ, aucune écriture.
- **Ordre des contrôles :** « Stock insuffisant » avant le plancher ; message de plancher ; succès à une date valide.
- **Droits :**
  - Consultant, ControleurStock, ValidateurInventaire, Demandeur et Admin : 403 ;
  - Gestionnaire et SuperAdmin : succès ;
  - article absent : 404 ;
  - non connecté : redirection vers la connexion.
- **Structure :** passage par `RegistreStock`, aucune écriture directe.
- **Transactions :** reprise après un interblocage ; échec après 3 interblocages sans écriture ; deux rebuts simultanés (vrai second processus) sans stock négatif.

## 9. Résultats MySQL 8.0.33 (exécutés en H2c-2)

Instance jetable locale (port 3308), démarrée pour la campagne, puis arrêtée.

| Campagne | Résultat |
|---|---|
| `tests/Feature/Stock` (H2a, H2b, H2c-0, H2c-1 et H2c-2) | **62 réussis, 2 ignorés** (505 assertions) |
| `tests/Feature/Inventaire` | **85 / 85** (752 assertions) |
| `LotsAD/LotBClassementPerformancesTest` (contient `test_b2_mise_au_rebut…`) | 6 / 6 |
| `Evolution/CorrectifsFinauxTest` (contient `test_d2_16…`) | 11 / 11 |
| `Consultant/ComptesRolesRegularisationTest` (rebut sans rôle : 403) | 5 / 5 |
| `Consultant/A2A3EtatsMouvementsTest` (Consultant sans opération de stock) | 6 / 6 |

## 10. Non-régression

- **Exécutés :**
  - 260 tests existants liés à la mise au rebut, avant et après la migration, sur MariaDB ;
  - suite complète MariaDB après la migration ;
  - dossiers Stock et Inventaire et 4 fichiers de rebut sur MySQL 8.
- **Les 13 tests existants liés au rebut :**
  - `InventaireNonRegressionTest::test_mise_au_rebut_inchangee_et_desormais_atomique` ;
  - `LotBClassementPerformancesTest::test_b2_…` ;
  - `ComptesRolesRegularisationTest::test_compte_sans_role_…` ;
  - `InventaireFuseauHoraireTest::test_dates_du_module_suivent_le_fuseau_du_site` ;
  - `CorrectifsFinauxTest::test_d2_16_…` ;
  - `InventaireComptageTest::test_aucun_mouvement_antidate_avant_le_comptage` ;
  - `A2A3EtatsMouvementsTest::test_consultant_aucune_operation_de_stock` ;
  - les 4 tests H2c-0 de la mise au rebut (écart, atomicité, intégrité des mouvements antérieurs, concurrence) ;
  - `MatriceAccesModulesTest` (accès et actions sensibles, développé en 247 cas).
- **Résultats historiques réutilisés (non réexécutés ici) :** aucun. Les campagnes de H2c-0 et H2c-1 sont englobées par la suite complète exécutée (commande 5).
- **Autres opérations de stock** (réception, livraison, inventaire, paramétrage, régularisation, création) : code inchangé, tests réussis dans la suite complète.

## 11. Comportement métier avant et après

| Élément | Avant | Après | Identique |
|---|---|---|---|
| Droits (route) | `can:gerer-stock` | Inchangé | Oui |
| Validation (règles, messages, champs en erreur) | `required|integer|min:1`, `required`, `required|date` | Inchangé | Oui |
| Article absent | 404 (`firstOrFail`) | 404 (même exception, `ModelNotFoundException`) | Oui |
| Ordre des contrôles | Stock, puis plancher | Stock (relu sous verrou), puis plancher | Oui |
| Quantité supérieure au stock | « Stock insuffisant », aucune écriture | Idem | Oui |
| Quantité égale au stock | Acceptée (stock à 0) | Idem | Oui |
| Décrément | Conditionnel `>= q` | Conditionnel `>= q` (même requête, dans le registre) | Oui |
| Mouvement | `REBUT`, `MISE_AU_REBUT`, motif, date, auteur, sans prix ni sens | Champs identiques (vérifiés un à un) | Oui |
| Gel du coût au premier mouvement | Par `MouvementStock::creating` | Idem (création par le modèle) | Oui |
| Valorisation | Sortie au CMUP, CMUP inchangé | Idem (130 ; 520) | Oui |
| Message de succès, redirection | « Article mis au rebut », page précédente | Idem | Oui |
| Tentatives | 3 | 3 | Oui |
| Traces | Mouvement | Mouvement | Oui |

## 12. Anomalies découvertes

**Aucune anomalie fonctionnelle nouvelle.**

Une remarque technique, sans effet observable : `OrigineOperation::miseAuRebut` attend un motif de type chaîne. Un motif envoyé sous forme de tableau, par une requête construite à la main, provoque une erreur serveur. C'était déjà le cas avant la migration, la création du mouvement échouant de la même façon. La règle `motif: required`, qui accepte un tableau, n'a pas été modifiée (hors périmètre).

## 13. Risques résiduels

| Risque | Statut |
|---|---|
| Double lecture `FOR UPDATE` de l'article (verrouillage, puis contrôle de disponibilité) | Une requête de plus, sur une ligne déjà verrouillée par la même transaction : coût négligeable |
| Tests de concurrence fondés sur des délais | Stables sur les deux moteurs |
| Le SuperAdmin peut mettre au rebut (permission `gerer-stock`) | Comportement **existant conservé** et désormais figé par un test. La question des droits opérationnels du SuperAdmin (DC-4) reste à arbitrer hors H2c. |

## 14. Recommandation pour H2c-3 (réception)

- Dans `CommandeController::livrer`, remplacer :
  - le verrouillage des articles ;
  - le reverrouillage dans la boucle ;
  - `$article->increment` et `MouvementStock::create`

  par `verrouiller` (articles croissants, après la commande et ses lignes), puis `entrer` avec `OrigineOperation::commande($commande, $ligne->prix_unitaire, $dateReception, auth()->id())`.
- Conserver : le jeton anti-rejeu, le contrôle du reste à recevoir, le plancher, `ReceptionCommande`, la mise à jour des lignes et de la commande, et les messages.
- **Passer de 1 à 3 tentatives** (DC-2, explicitement prévu pour H2c-3).
- Écrire d'abord les tests de caractérisation, sur le même modèle qu'en H2c-2.
- Tests bloquants :
  - `CommandesTest` ;
  - `DoubleComptageStockTest` ;
  - `ReceptionCommandeConcurrenceTest` ;
  - `InventaireNonRegressionTest::test_reception_…` ;
  - `A1CommandesTest` ;
  - les tests H2c-0 de la réception ;
  - MySQL 8.

---

### Clôture

| Élément | Détail |
|---|---|
| **Fichiers modifiés** | `app/Http/Controllers/ArticleController.php` (`miseRebut` et 4 imports) |
| **Fichiers créés** | `tests/Feature/Stock/H2c2MiseAuRebutTest.php`, `tests/Feature/Stock/H2c2MiseAuRebutTransactionsTest.php`, `docs/RAPPORT_H2C_2_MIGRATION_MISE_REBUT.md` |
| **Opérations migrées** | **Mise au rebut uniquement.** Réception, livraison, inventaire, paramétrage, régularisation et création : inchangés. |
| **Tests non exécutés** | Suite complète sur MySQL 8 : seuls les dossiers et fichiers concernés y ont été passés (§ 9) |
| **Migrations** | Aucune |
| **Commit et push** | Aucun |
| **État du dépôt** | HEAD `97d33fa`. Fichier suivi modifié : `ArticleController.php`. Fichiers non suivis : 3 de H2c-0, 11 de H2c-1, 3 de H2c-2 (ce rapport compris). |

En attente de votre validation avant H2c-3.
