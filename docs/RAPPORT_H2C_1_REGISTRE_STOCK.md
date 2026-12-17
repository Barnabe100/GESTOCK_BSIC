# GESTOK : H2c-1, service central `RegistreStock`

| | |
|---|---|
| **Date** | 16-12-2026 |
| **Branche** | `feature/etats-stock-cmup`, HEAD `97d33fa` (identique à `origin/feature/etats-stock-cmup`) |
| **Références** | Audit préalable à H2c (§ 5, architecture proposée), `docs/RAPPORT_H2C_0_TESTS_REFERENCE.md` (§ 7.2, faux refus en concurrence) |
| **Nature** | Socle technique **non branché** : aucun contrôleur, service, modèle, migration, vue, permission ni donnée modifié ; aucun chemin applicatif migré ; aucun commit. |

**État du dépôt au démarrage :** branche et commit conformes. **Les 3 fichiers de H2c-0 ne sont pas commités** : ils sont non suivis et ont été laissés tels quels, comme demandé.

---

## 1. Architecture retenue

```
app/Stock/RegistreStock.php               service central (seul point d'écriture prévu)
app/Stock/Registre/OrigineOperation.php   origine typée d'une écriture (fabriques par opération)
app/Stock/Registre/EtatStock.php          état relu sous verrou (registre, projection, écart)
app/Stock/Registre/ErreurRegistreStock.php    base des refus métier (RuntimeException)
app/Stock/Registre/StockInsuffisant.php       décrément impossible
app/Stock/Registre/ConflitDeStock.php         comparaison-écriture refusée
app/Stock/Registre/RefusStockInitial.php      règles du stock initial (code de raison stable)
app/Stock/Registre/UsageRegistreInvalide.php  erreur de programmation de l'appelant (LogicException)
```

- Le registre ne dépend d'aucun contrôleur HTTP. Il s'utilise par `new RegistreStock()` ou par le conteneur (`app(RegistreStock::class)`), sans enregistrement de service.
- Il est **réutilisé tel quel**, sans duplication :
  - `MouvementStock::create` : gel du coût, contrôles d'origine et de sens, déclencheur d'immutabilité ;
  - `LectureStock::VARIATION_SQL` : règle unique du registre ;
  - `OrigineMouvement` : types d'origine et motif de livraison.

## 2. Responsabilités

| Le registre | L'appelant (service métier, contrôleur) |
|---|---|
| Exige une transaction ouverte ; n'en ouvre, n'en valide ni n'en annule jamais | Ouvre la transaction (et ses tentatives), verrouille d'abord son document (demande, commande, inventaire) |
| Verrouille les articles par identifiant croissant ; refuse d'écrire sans verrou valide | Autorisations, statuts, anti-rejeu, jeton de réception, non-auto-validation |
| Relit registre et stock disponible sous verrou, par des lectures à jour | Plancher du comptage (`PlancherComptage`), contrôles de saisie |
| Écrit ensemble le mouvement et le stock disponible (mêmes formes que l'existant) | Journaux métier (demandes, inventaires, réceptions, régularisations) |
| Lève ses refus sans jamais les absorber | Messages à l'utilisateur, à l'identique de l'existant |
| — | Valorisation (`Valorisation`, `CoutStockInitial`) : le registre ne calcule aucun coût |

## 3. Méthodes et contrats

| Méthode | Contrôles | Écritures | Refus |
|---|---|---|---|
| `verrouiller(iterable $ids): Collection` | Transaction ouverte ; ordre croissant global (un identifiant inférieur à un article déjà verrouillé est refusé ; le reverrouillage est permis) | `SELECT … FOR UPDATE`, par identifiant croissant. Un identifiant absent n'est pas verrouillé et ne pourra donc pas être écrit. | `UsageRegistreInvalide` |
| `estVerrouille(int): bool` | Verrou pris par cette instance dans la transaction en cours | — | — |
| `etat(int): EtatStock` | Article verrouillé | Aucune. Lecture `FOR UPDATE` de l'article et agrégat des mouvements en `LOCK IN SHARE MODE`. | `UsageRegistreInvalide` |
| `controlerDisponibilite(array $besoins)` | Tous les besoins contrôlés avant toute écriture, dans l'ordre fourni | Aucune | `StockInsuffisant` (premier article fautif) |
| `entrer(id, q, OrigineOperation::commande)` (réception) | Verrou, q > 0, origine `COMMANDE` | Stock disponible +q (inconditionnel, comme aujourd'hui) ; `ENTREE` au coût de la ligne | `UsageRegistreInvalide` |
| `sortir(id, q, OrigineOperation::demande)` (livraison) | Verrou, q > 0, origine `DEMANDE` | Décrément conditionnel (≥ q) ; `SORTIE` | `StockInsuffisant` |
| `rebuter(id, q, OrigineOperation::miseAuRebut)` | Verrou, q > 0, origine `MISE_AU_REBUT` | Décrément conditionnel ; `REBUT` | `StockInsuffisant` |
| `ajusterParInventaire(ligne, écart, projectionAttendue, OrigineOperation::inventaire)` | Verrou ; ligne de l'inventaire d'origine ; écart nul : rien | `AJUSTEMENT` signé (motif historique, `inventaire_ligne_id`) ; comparaison-écriture attendue → attendue + écart (écart historique conservé) | `ConflitDeStock` ; unicité de la ligne (base) |
| `realignerProjectionParInventaire(ligne, projectionAttendue): int` | Verrou ; la cible n'est **pas** fournie par l'appelant : c'est le registre relu sous verrou | Comparaison-écriture vers le registre, sans mouvement | `ConflitDeStock` |
| `definirStockInitial(id, nouveau)` (règles H2b) | Dans l'ordre : négatif, négatif existant, mouvements (lecture à jour), divergence ; valeur identique : rien | Stock initial et stock disponible ensemble, en comparaison-écriture | `RefusStockInitial` (`NEGATIF`, `NEGATIF_EXISTANT`, `MOUVEMENTS`, `DIVERGENCE`) |
| `regulariserStockInitialNegatif(id, nouveau): int` | Nouveau ≥ 0 ; ancien < 0 | Stock initial seul ; **stock disponible inchangé** (P-D5) ; retourne l'ancienne valeur pour le journal de l'appelant | `RefusStockInitial` (`NEGATIF`, `PAS_NEGATIF`) |
| `creerArticle(array $attributs): Article` | Transaction ; un stock fourni et non nul est une erreur (jamais remplacé en silence) | `Article::create` à 0 / 0 ; article créé marqué verrouillé (ligne insérée) | `UsageRegistreInvalide` |

**Origines (`OrigineOperation`).** Les fabriques `commande`, `demande`, `miseAuRebut` et `inventaire` reproduisent exactement les valeurs actuelles : motifs (« Réception commande N° … », motif historique de livraison, « Ajustement d'inventaire … (surplus|manque) »), références, dates (maintenant pour la livraison, jour de validation pour l'inventaire) et auteur. Un type d'origine incompatible avec la méthode est refusé : il n'existe pas de méthode d'écriture générique.

## 4. Gestion des transactions

- **Refus hors transaction** : toute méthode d'écriture ou de verrouillage lève `UsageRegistreInvalide` si `transactionLevel() === 0`.
- **Aucune validation ni annulation autonome** : le registre n'appelle jamais `beginTransaction`, `commit` ni `rollBack`. Les tests le prouvent par le niveau de transaction inchangé et par une seconde connexion, qui ne voit rien avant la validation de l'appelant.
- **Refus jamais absorbés** : le registre lève et ne capture rien. L'appelant laisse l'exception annuler sa transaction (ou la convertit en refus, comme les `HttpResponseException` actuelles).
- **Tentatives** : les reprises restent celles de l'appelant (`DB::transaction(..., 3)`). Une tentative annulée périme les verrous de l'instance, qui ne conserve aucun autre état métier. Le nombre de tentatives de la réception (1) n'est **pas** modifié : il passera à 3 en H2c-3 (DC-2).

## 5. Stratégie de verrouillage

- Articles verrouillés `FOR UPDATE` par identifiant croissant ; ordre croissant imposé d'un appel à l'autre au sein d'une même instance.
- **Verrou périmé :**
  - le registre écoute la fin de la transaction la plus externe (événements `TransactionCommitted` et `TransactionRolledBack` de Laravel, au niveau 0), seul moment où le moteur relâche les verrous de lignes ;
  - chaque verrou porte l'« époque » de transaction de sa prise ;
  - après une validation, une annulation complète ou une tentative rejouée, l'époque change : l'article n'est plus considéré comme verrouillé, et toute écriture est refusée tant qu'il n'est pas reverrouillé.
- Les répartiteurs écoutés sont mémorisés par référence faible (`WeakMap`), pour éviter toute confusion entre deux objets successifs portant le même identifiant interne.

## 6. Relecture du registre après verrouillage (défaut de H2c-0)

`etat()` relit, **après** le verrou :
- la ligne de l'article en `FOR UPDATE` ;
- l'agrégat des mouvements en `LOCK IN SHARE MODE`.

Ce sont des lectures verrouillantes, donc toujours à jour, même si la transaction de l'appelant a déjà figé une image de lecture par une lecture ordinaire antérieure.

**Démonstration** (`test_scenario_h2c0_registre_relu_apres_le_verrou_sans_faux_refus`, vrai second processus) :
1. une lecture ordinaire fige l'image (registre 10) ;
2. une livraison de 3 est validée par un autre processus ;
3. après le verrou, `LectureStock` voit un registre périmé (10) face à un stock disponible à jour (7) : c'est le piège à l'origine du faux refus ;
4. `RegistreStock::etat` voit 7 / 7, cohérent ;
5. l'ajustement de −2 s'écrit, et le résultat final est 5 / 5.

Une incohérence **réelle** (stock disponible modifié par une autre connexion sans mouvement) reste détectée (écart 5) et refusée (`ConflitDeStock`), sans écriture.

`definirStockInitial` détermine l'existence de mouvements par cette même lecture à jour, ce qui supprime la fragilité signalée en H2c-0 (§ 7.2).

## 7. Mouvements et coût

- Création **uniquement** par `MouvementStock::create`.
- Le gel du coût au premier mouvement (`MouvementStock::creating` → `CoutStockInitial::figerAuPremierMouvement`) est vérifié par test : statut `FIGE`, coût = prix de la fiche.
- Les champs sont identiques à l'existant, vérifiés champ par champ pour chaque type : type, quantité, prix (réception seulement), motif, origine (type, identifiant, référence), auteur, date, sens et ligne d'inventaire (ajustements seulement).
- Le registre ne calcule aucun CMUP : `Valorisation` relit les mouvements comme aujourd'hui.

## 8. Tests réalisés

### 8.1 `tests/Feature/Stock/RegistreStockTest.php` (15 tests, `RefreshDatabase`)

- **Verrouillage :** écriture refusée sans verrou puis acceptée ; ordre croissant et reverrouillage ; article absent jamais verrouillé.
- **Mouvements et coût :**
  - entrée identique à la réception, avec gel du coût ;
  - sortie et rebut identiques à l'existant, même variation, écart historique conservé ;
  - ajustements signés et unicité de la ligne d'inventaire ;
  - origine ou quantité incohérentes refusées.
- **Cohérence :**
  - contrôle de tous les besoins avant écriture ; `StockInsuffisant` ;
  - comparaison-écriture refusée, puis tout est annulé ;
  - réalignement sur le registre relu sous verrou.
- **Stock initial :** règles H2b (4 refus, succès, valeur identique) ; régularisation sans toucher au stock disponible ; création à 0 / 0.
- **Atomicité :** panne au 2e mouvement d'une opération à deux articles, sans écriture partielle ; le registre ne valide ni n'annule la transaction de l'appelant.

### 8.2 `tests/Feature/Stock/RegistreStockTransactionsTest.php` (7 tests, `DatabaseMigrations`, transactions réelles)

- Refus de toute écriture hors transaction.
- Aucune validation autonome (seconde connexion `verification`).
- Verrou périmé après validation ou annulation.
- Tentative rejouée après un interblocage simulé : un verrou périmé est refusé, et le reverrouillage donne une seule écriture.
- Verrou du registre bloquant réellement une livraison d'un autre processus.
- **Scénario H2c-0, sans faux refus.**
- Incohérence réelle détectée sous verrou.

## 9. Résultats

| Campagne | Base | Résultat |
|---|---|---|
| `RegistreStockTest` | MariaDB 10.11.14 | **15 / 15** (78 assertions) |
| `RegistreStockTransactionsTest` | MariaDB 10.11.14 | **7 / 7** (40 assertions) ; un premier passage a échoué sur une **erreur du test lui-même** (compteur de tentatives capturé par valeur dans une fonction fléchée), corrigée sans changement du registre |
| `RegistreStockTest` | MySQL 8.0.33 (instance jetable, port 3308, arrêtée ensuite) | **15 / 15** (78 assertions) |
| `RegistreStockTransactionsTest` (2 passages) | MySQL 8.0.33 | **7 / 7** à chaque passage (40 assertions) |
| Non-régression : `Stock`, `Inventaire`, `L14`, `Finalisation` | MariaDB | **389 réussis, 2 ignorés** (les 2 tests cibles de H2c-0), 0 échec (2 718 assertions) |

**Non exécutée :** la suite complète. Aucun fichier existant n'est modifié et le registre n'est appelé par aucun code applicatif ; les dossiers concernés ont été rejoués. Référence inchangée : 1 091 / 1 093, avec les 2 échecs historiques Breeze.

**Autres contrôles :** `git diff --check` ne signale rien sur les nouveaux fichiers.

## 10. Difficultés et risques restants

| Risque | Analyse | Parade |
|---|---|---|
| **Verrous d'intervalle** de `LOCK IN SHARE MODE` sur l'index `article_id` des mouvements (isolation REPEATABLE READ) | Une insertion de mouvement pour un article voisin peut attendre la fin de la transaction qui a lu l'état. Un interblocage reste théoriquement possible entre opérations à plusieurs articles qui lisent chacune l'état. | `etat()` n'est nécessaire que pour l'inventaire, le stock initial et la régularisation, qui sont des opérations rares. La livraison, la réception et le rebut n'en ont pas besoin. Les tentatives des appelants (3) absorbent un interblocage. À mesurer en H2c-5. |
| **Écriture du stock initial par requête conditionnelle** (et non `save()` du modèle) | Elle contourne volontairement la garde `Article::saving`, que seul le drapeau privé de `RegularisationStockInitial` lève. Les mêmes règles sont appliquées par le registre (négatif, négatif existant), et `parametre_le` et le coût figé ne sont pas concernés par ces écritures. | En H2c-6, la régularisation appellera le registre ; en H2d, la garde reconnaîtra le registre. Aucun modèle n'a été modifié en H2c-1. |
| `CoutStockInitial::figerAuPremierMouvement` lit l'existence d'un mouvement par une lecture ordinaire | Effet de l'image de lecture possible en concurrence : cas limite d'un coût figé à tort pour un article « à régulariser » | Existant, non modifié ; signalé pour H2d |
| Détection des verrous périmés dépendante des événements de transaction de Laravel | En l'absence de répartiteur d'événements, le contrôle de transaction reste actif mais la péremption n'est pas détectée | Toujours présent dans GESTOK ; documenté |
| Tests de concurrence fondés sur des délais (`usleep`) | Stables sur plusieurs passages, sur les deux moteurs | Documenté |

## 11. Limites de H2c-1

- **Aucun chemin applicatif migré** : `miseRebut`, `CommandeController::livrer`, `DemandeController::livrer`, `GestionInventaires::valider`, `parametrerStock`, `RegularisationStockInitial` et `ArticleController::store` écrivent toujours comme avant.
- Le faux refus de la validation d'inventaire concurrente (H2c-0, § 7.2) **subsiste** dans l'application : il disparaîtra en H2c-5, quand la validation lira l'état par le registre. Le test cible reste ignoré.
- Le défaut de l'article disparu à la livraison **n'est pas corrigé** (H2c-4). Le registre en fournit le moyen : un article absent n'est jamais verrouillé, donc jamais écrit.
- Le plancher du comptage reste chez les appelants. Les messages à l'utilisateur seront traduits par les appelants lors de chaque migration.

## 12. Recommandation pour H2c-2 (mise au rebut)

- Remplacer, dans `ArticleController::miseRebut`, le décrément et le `MouvementStock::create` par `verrouiller` puis `rebuter`, en conservant :
  - la transaction à 3 tentatives ;
  - le contrôle « Stock insuffisant » **avant** le plancher (ordre des messages inchangé) ;
  - l'appel à `PlancherComptage` ;
  - le message de succès.
- Convertir `StockInsuffisant` en `HttpResponseException` portant « Stock insuffisant », comme aujourd'hui, pour annuler toute la transaction.
- Tests bloquants :
  - `InventaireNonRegressionTest::test_mise_au_rebut_…` ;
  - les tests H2c-0 de la mise au rebut (écart, atomicité, concurrence) ;
  - `RegistreStock*` ;
  - les dossiers Stock et Inventaire ;
  - MySQL 8.

---

### Clôture

| Élément | Détail |
|---|---|
| **Fichiers créés** | `app/Stock/RegistreStock.php` ; `app/Stock/Registre/` (`OrigineOperation.php`, `EtatStock.php`, `ErreurRegistreStock.php`, `StockInsuffisant.php`, `ConflitDeStock.php`, `RefusStockInitial.php`, `UsageRegistreInvalide.php`) ; `tests/Feature/Stock/RegistreStockTest.php` ; `tests/Feature/Stock/RegistreStockTransactionsTest.php` ; `docs/RAPPORT_H2C_1_REGISTRE_STOCK.md` |
| **Fichiers modifiés** | Aucun |
| **Chemins applicatifs migrés** | Aucun |
| **Migrations** | Aucune créée ni exécutée |
| **Commit et push** | Aucun |
| **État du dépôt** | HEAD `97d33fa` ; fichiers non suivis : les 3 fichiers de H2c-0 et les 11 fichiers de H2c-1 listés ci-dessus |

En attente de votre validation avant H2c-2.
