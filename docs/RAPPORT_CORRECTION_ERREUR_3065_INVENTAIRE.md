# GESTOK : correction de l'erreur SQL 3065 après « Créer l'inventaire »

| | |
|---|---|
| **Date** | 16-12-2026 |
| **Branche** | `feature/etats-stock-cmup` (base `481c66f`), correction **non commitée** |
| **Symptôme** | Au clic sur « Créer l'inventaire » : `SQLSTATE[HY000]: General error: 3065 Expression #1 of ORDER BY clause is not in SELECT list, references column 'ges_stock.inventaire_lignes.article_libelle' … incompatible with DISTINCT` |

---

## 1. Cause exacte

### 1.1 Chemin d'exécution

1. Le bouton « Créer l'inventaire » envoie `POST /inventaires` (`InventaireController::store`).
2. `GestionInventaires::creer` crée l'inventaire et ses lignes dans une transaction. **Cette étape réussit** et la transaction est validée.
3. Le contrôleur redirige vers la fiche : `redirect()->route('inventaires.show', $inventaire)`.
4. `InventaireController::show` appelle `Perimetre::intervenants($inventaire)`, qui alimente le champ « Intervenants GESTOK » de la fiche, ajouté par la correction C-C.
5. `Perimetre::intervenants` exécutait :

   ```php
   $i->lignes()->getQuery()->whereNotNull('compte_par')->distinct()->pluck('compte_par')
   ```

**L'erreur ne survient donc pas pendant la création**, mais à l'affichage de la fiche, juste après la redirection. Pour l'utilisateur, elle apparaît comme une erreur du bouton.

### 1.2 Origine du tri

La relation `Inventaire::lignes()` (`app/Models/Inventaire.php`) définit un tri d'affichage :

```php
return $this->hasMany(InventaireLigne::class)->orderBy('article_libelle')->orderBy('id');
```

`getQuery()` conserve ce tri. `distinct()->pluck('compte_par')` produit alors :

```sql
SELECT DISTINCT compte_par FROM inventaire_lignes
WHERE inventaire_id = ? AND compte_par IS NOT NULL
ORDER BY article_libelle ASC, id ASC
```

MySQL (5.7 et suivants) refuse un `DISTINCT` trié sur des colonnes absentes de la liste sélectionnée : c'est l'erreur 3065. **MariaDB, qui sert aux tests, accepte cette requête** : c'est pourquoi les tests ne l'avaient pas révélée. La base de l'environnement concerné (`ges_stock`) est un serveur MySQL.

### 1.3 La requête est-elle nécessaire ?

Pendant la création, elle **n'est pas exécutée** : elle appartient à l'affichage de la fiche (et de la page de validation). Elle y est **nécessaire** : elle recense les contrôleurs ayant compté au moins une ligne (règle C-C, affichage des intervenants). Elle est conservée ; seul son tri est corrigé.

---

## 2. Correction

**Fichier modifié :** `app/Inventaires/Perimetre.php`, méthode `intervenants()`, une seule requête :

```php
->merge($i->lignes()->reorder()->whereNotNull('compte_par')->distinct()->orderBy('compte_par')->pluck('compte_par'))
```

- `reorder()` retire le tri d'affichage (`article_libelle`, `id`) **pour cette requête seulement**.
- `orderBy('compte_par')` est un tri compatible : il porte sur la seule colonne sélectionnée.
- SQL produit : `SELECT DISTINCT compte_par … ORDER BY compte_par ASC`.

**Non modifié :**
- la relation `Inventaire::lignes()` et son tri d'affichage, conservés (vérifié par test) ;
- les règles métier ;
- les autres requêtes. Les autres `DISTINCT` de l'application (valorisation, tableaux de bord, commande des coûts initiaux) n'ont aucun tri et ne sont pas concernés. La requête `exists()` de `Perimetre::aParticipe` (avec tri, sans `DISTINCT`) est acceptée par MySQL.

**Test ajouté :** `tests/Feature/Inventaire/InventaireRequetesDistinctTest.php`.
- Il capture le SQL réellement exécuté et applique la règle de MySQL : avec `SELECT DISTINCT`, chaque colonne triée doit être sélectionnée. Ce contrôle compense la tolérance de MariaDB.
- **Preuve :** avec l'ancienne version de `Perimetre.php`, 3 des 4 tests échouent et affichent exactement la requête du message d'erreur. Avec la correction, les 4 passent.

---

## 3. Vérifications

| Vérification | Résultat | Test |
|---|---|---|
| Création d'un inventaire **général**, puis affichage de la fiche | OK : lignes générées pour tous les articles éligibles ; fiche affichée ; aucune requête incompatible | `test_creation_d_un_inventaire_general_puis_affichage_sans_erreur_3065` |
| Création d'un inventaire **partiel**, puis affichage | OK : une ligne par article sélectionné | `test_creation_d_un_inventaire_partiel_puis_affichage_sans_erreur_3065` |
| Récupération des personnes ayant compté | OK : deux contrôleurs, chacun une fois ; fiche, comptage et validation sans requête incompatible | `test_recuperation_des_personnes_ayant_compte` |
| Tri d'affichage des lignes conservé | OK : ordre par libellé d'article | Même test |
| Nouvelle tentative sans doublon | OK : une seconde création (partielle ou générale) est refusée par l'exclusivité des articles ; un seul inventaire, une seule ligne par article | `test_nouvelle_tentative_de_creation_sans_doublon_de_lignes` |
| Tests du module Inventaires | **85/85** (752 assertions) | `tests/Feature/Inventaire` |
| Suite complète | **1 072/1 074** (8 659 assertions) : 2 échecs historiques `AuthenticationTest::test_users_can_logout`, `ExampleTest` | — |

Toutes les exécutions ont eu lieu sur la base de test isolée `gestok_test`.

---

## 4. Conséquence sur l'environnement où l'erreur est apparue

Le message cite l'inventaire **n° 2** de la base `ges_stock`. La création ayant été validée avant l'erreur d'affichage, **cet inventaire existe**, au statut Brouillon, avec ses lignes, et ses articles sont engagés.
- Une nouvelle tentative de création pour les mêmes articles a été, ou sera, **refusée** par la règle d'exclusivité. Il n'y a donc pas de doublon.
- Une fois la correction déployée, l'inventaire s'ouvre normalement depuis la liste des inventaires : on peut le poursuivre, ou l'abandonner avec un motif pour libérer ses articles.
- **Aucune modification manuelle des données n'a été faite ni n'est nécessaire.**

---

## 5. Fichiers

| Fichier | Statut |
|---|---|
| `app/Inventaires/Perimetre.php` | Modifié : une requête, 4 lignes dont 3 de commentaire |
| `tests/Feature/Inventaire/InventaireRequetesDistinctTest.php` | Créé : 4 tests |
| `docs/RAPPORT_CORRECTION_ERREUR_3065_INVENTAIRE.md` | Créé : ce rapport |

**Contraintes respectées :**
- aucune règle métier modifiée ;
- aucune migration ;
- aucune donnée modifiée ;
- aucun commit, aucun push, aucun déploiement.

**Limite :** l'environnement de test utilise MariaDB. Le comportement de MySQL est vérifié par l'analyse du SQL exécuté, et non par une exécution sur un serveur MySQL. Une vérification sur l'environnement MySQL, après déploiement, reste recommandée.
