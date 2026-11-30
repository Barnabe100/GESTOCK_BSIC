# GESTOK : jours fériés dans les délais de retard des demandes

**Date :** 30/11/2026
**Branche :** `feature/evolution-module-demandes`
**Décision validée :** exclure les jours fériés du Burkina Faso du calcul des délais de retard. Ils proviennent d'une liste annuelle tenue à la main dans `config/tableaux_de_bord.php`, à partir des dates officiellement publiées. Aucune date n'est inventée et aucune fête mobile n'est calculée par formule.

---

## 1. Base légale

La **loi n° 001-2026/ALT du 9 janvier 2026** a remplacé la loi de 2015 sur les fêtes légales. Elle a été adoptée par l'Assemblée législative de transition. Elle ramène le nombre de jours chômés et payés de 15 à **11** :

| Catégorie | Jours |
|---|---|
| Dates fixes | 1er janvier ; 8 mars ; 1er mai ; 15 mai (Journée des coutumes et traditions) ; 15 août (Assomption) ; 11 décembre (Fête nationale) ; 25 décembre (Noël) |
| Fêtes mobiles | Ascension ; Ramadan (Aïd el-Fitr) ; Tabaski (Aïd el-Kébir) ; Maouloud |

Autres dispositions rapportées :
- **Journées de commémoration et de recueillement, NON chômées :** 3 janvier, 4 et 5 août, 15 octobre, 31 octobre, 1er novembre.
- **Fête tombant un dimanche :** le lendemain n'est plus chômé.
- **Journée exceptionnelle :** le ministre chargé de la Fonction publique et celui du Travail peuvent déclarer une journée chômée et payée par communiqué. Une telle journée doit alors être ajoutée à la liste.

## 2. Jours fériés configurés

### Année 2026 (déclarée complète)

| Date | Jour | Libellé | Source de la date |
|---|---|---|---|
| 01/01/2026 | jeudi | Jour de l'an | Loi 001-2026/ALT (date fixe) |
| 08/03/2026 | dimanche | Journée internationale de la femme | Loi (date fixe) |
| 20/03/2026 | vendredi | Aïd el-Fitr (fin du Ramadan) | Communiqué du ministre des Serviteurs du Peuple du 19/03/2026, après l'annonce de la FAIB |
| 01/05/2026 | vendredi | Fête du travail | Loi (date fixe) |
| 14/05/2026 | jeudi | Ascension | Loi (fête mobile) ; célébration du jeudi 14 mai 2026 confirmée (message du Président du Faso) |
| 15/05/2026 | vendredi | Journée des coutumes et traditions | Loi (date fixe) ; 3e édition célébrée le 15 mai 2026 |
| 27/05/2026 | mercredi | Tabaski (Aïd el-Kébir) | Date fixée par la FAIB ; célébrée le 27 mai 2026 |
| 15/08/2026 | samedi | Assomption | Loi (date fixe) |
| 26/08/2026 | mercredi | Maouloud | Communiqué du ministre des Serviteurs du Peuple du 24/08/2026, après la FAIB |
| 11/12/2026 | vendredi | Fête nationale | Loi (date fixe) |
| 25/12/2026 | vendredi | Noël | Loi (date fixe) |

**Exclus, car non chômés :** lundi de Pâques (06/04/2026), 3 janvier, 4 et 5 août, 15 octobre, 31 octobre et 1er novembre.

### Année 2027 (déclarée incomplète)

**Configuré :** seulement les dates fixes de la loi, soit le 01/01, le 08/03, le 01/05, le 15/05, le 15/08, le 11/12 et le 25/12/2027.

**À ajouter dès leur publication officielle :** l'Ascension, l'Aïd el-Fitr, la Tabaski et le Maouloud 2027, ainsi que toute journée déclarée chômée par communiqué. Il faudra ensuite passer `complet` à `true`.

Ces dates fixes servent aux délais qui franchissent la fin d'année (par exemple le vendredi 1er janvier 2027).

### Sources consultées

- **Loi de janvier 2026 :**
  - [Burkina24, 09/01/2026 : le pays réduit le nombre de jours chômés et payés de 15 à 11](https://burkina24.com/2026/01/09/burkina-faso-le-pays-reduit-le-nombre-de-jours-chomes-et-payes-de-15-a-11/)
  - [leFaso.net : l'ALT adopte la loi révisée sur les jours chômés et payés](https://lefaso.net/spip.php?article143624=)
  - [Assemblée législative de transition : nouvelle loi sur les jours fériés, ce qui va changer](https://www.an.bf/545)
  - [Horonya Finance : réduction des jours chômés et payés](https://www.horonyafinance.com/reduction-des-jours-chomes-et-payes-au-burkina-letat-vise-un-gain-annuel-de-169-milliards-fcfa/)
  - [Wakat Séra : les députés valident 11 jours chômés et payés](https://www.wakatsera.com/burkina-les-deputes-valident-11-jours-chomes-et-payes/)
  - [La Nouvelle Tribune : moins de jours fériés après l'adoption d'une nouvelle loi](https://lanouvelletribune.info/2026/01/burkina-moins-de-jours-feries-apres-ladoption-dune-nouvelle-loi/)
  - [AllAfrica : la nouvelle loi adoptée](https://fr.allafrica.com/stories/202601120083.html)
- **Aïd el-Fitr :**
  - [Minute.bf : le vendredi 20 mars 2026 déclaré chômé et payé](https://www.minute.bf/burkina-aid-el-fitr-la-journee-du-vendredi-20-mars-2026-declaree-chomee-et-payee/)
  - [Burkina24, 19/03/2026](https://burkina24.com/2026/03/19/burkina-faso-le-vendredi-20-mars-2026-declare-chome-et-paye-pour-la-celebration-de-laid-el-fitr/)
- **Ascension :** [Burkina24 : Ascension 2026, message du Président du Faso](https://burkina24.com/?p=441183)
- **15 mai :** [Burkina24 : Journée des coutumes et traditions](https://burkina24.com/?p=441251) ; [AllAfrica, 18/05/2026](https://fr.allafrica.com/stories/202605180590.html)
- **Tabaski :**
  - [APA News : le Burkina Faso célébrera l'Aïd el-Kébir le 27 mai 2026 selon la FAIB](https://fr.apanews.net/society/le-burkina-faso-celebrera-laid-el-kebir-le-27-mai-2026-selon-la-faib/)
  - [AllAfrica : Tabaski 2026 à Fada N'Gourma](https://fr.allafrica.com/stories/202605270506.html)
- **Maouloud :**
  - [Burkina24, 24/08/2026 : le mercredi 26 août déclaré chômé et payé](https://burkina24.com/2026/08/24/maouloud-2026-le-mercredi-26-aout-declare-chome-et-paye-au-burkina-faso/)
  - [Minute.bf](https://www.minute.bf/maouloud-2026-le-mercredi-26-aout-declare-chome-et-paye/)

### Points à confirmer sur le texte officiel

Le réseau de cette session cloud n'autorise pas la lecture directe de ces pages. Les sources ont donc été consultées par recherche web, et non par lecture intégrale.

1. **Numéro et texte de la loi :** à vérifier au Journal officiel. Les sources citent « 001-2026/ALT » ou « 01-2026/ALT ».
2. **Ascension :** sa présence dans la liste repose sur une seule énumération détaillée (Horonya Finance). Elle est cohérente avec le total de 11 jours ; les autres articles donnent des listes tronquées.
3. **Tabaski 2026 :** la date du 27 mai est celle fixée par la FAIB, et le jour de la Tabaski est chômé de droit selon la loi. Je n'ai pas retrouvé le communiqué ministériel de 2026, alors que les communiqués de l'Aïd el-Fitr et du Maouloud ont été retrouvés.
4. **Journées exceptionnelles :** aucune autre journée déclarée chômée par communiqué en 2026 n'a été trouvée.

Si l'un de ces points est infirmé, il suffit de corriger la liste dans `config/tableaux_de_bord.php`. Aucune autre modification n'est nécessaire.

## 3. Mécanisme

| Fichier | Modification |
|---|---|
| `config/tableaux_de_bord.php` | Clé `jours_feries` : liste par année (`complet`, `dates` avec un libellé par date) ; documentation de la base légale |
| `app/TableauxDeBord/JoursFeries.php` | **Nouveau.** Lecture de la liste, validation des entrées (date réelle, rangée sous la bonne année), signalement des années absentes ou incomplètes et des entrées ignorées dans le journal de l'application (une fois par année ou par entrée) |
| `app/TableauxDeBord/JoursOuvres.php` | Exclut les samedis, les dimanches **et** les dates configurées ; nouvelle méthode `estOuvre` |
| `app/TableauxDeBord/DelaisDemandes.php` | Documentation seulement ; le calcul passe par `JoursOuvres` |
| `resources/views/tableaux-de-bord/superieur.blade.php` | Libellé de l'alerte : « hors samedis, dimanches et jours fériés » (même composant, même présentation) |

**Règles de calcul :**
- **Inchangé :** la définition des jours écoulés (jours ouvrés strictement après le jour de départ, jusqu'au jour de lecture inclus), les événements de départ, les trois seuils indépendants (`GESTOK_SEUIL_RETARD_SUPERIEUR`, `GESTOK_SEUIL_RETARD_GESTIONNAIRE`, `GESTOK_SEUIL_RETARD_VALIDATION_FINALE`, 3 par défaut) et le périmètre des alertes.
- **Aucun double retrait :** un jour férié tombant un samedi ou un dimanche n'est retiré qu'une fois, puisqu'il n'était déjà pas compté. Une date ne peut figurer qu'une fois dans la liste.
- **Année absente ou incomplète :** seules les dates présentes sont exclues, sans erreur, et un avertissement est écrit dans le journal de l'application.
- **Entrée mal formée :** elle est ignorée et signalée. Exemples : date impossible, texte illisible, date d'une autre année que celle sous laquelle elle est rangée.
- **Délai moyen de décision :** il utilise le même calcul et exclut donc aussi les jours fériés.

**Hors champ, inchangés :** droits et capacités, autres tableaux de bord, présentation, commandes (toujours sans seuil de retard).

## 4. Tests

### `tests/Feature/TableauxDeBord/JoursFeriesTest.php` (8 tests)

| Test | Cas couvert |
|---|---|
| `test_calendrier_2026_conforme_a_la_loi_001_2026_alt` | Les onze dates 2026 ; les journées de commémoration et le lundi de Pâques ne sont pas fériés ; 2027 déclaré incomplet |
| `test_semaine_normale_et_fin_de_semaine` | Semaine normale ; samedi et dimanche |
| `test_jour_ferie_a_date_fixe` | 1er mai, 11 décembre, 1er janvier 2027 |
| `test_fete_mobile_configuree` | Aïd el-Fitr, Maouloud, Tabaski |
| `test_jours_feries_consecutifs_et_traversee_d_une_fin_de_semaine` | Ascension et 15 mai consécutifs, puis le week-end ; Noël suivi d'un week-end |
| `test_un_ferie_tombant_un_week_end_n_est_pas_retire_deux_fois` | 15 août et 8 mars 2026 ; date déclarée deux fois |
| `test_annee_sans_calendrier_ou_configuration_incomplete` | Année absente, année incomplète, entrées mal formées, configuration absente ; avertissements journalisés une seule fois |
| `test_les_trois_etapes_de_validation_excluent_les_jours_feries` | Supérieur, Gestionnaire et ValidateurDemande autour de l'Ascension : 4, 2 et 3 jours ouvrés, au lieu de 6, 4 et 5 sans les jours fériés ; seuils inchangés |

### Résultats

Base : `gestok_test` (locale, jetable). La configuration de PHPUnit a été vérifiée : `APP_ENV=testing`, `DB_DATABASE=gestok_test`.

| Exécution | Résultat |
|---|---|
| Tests ciblés `tests/Feature/TableauxDeBord` | **40 réussis** (32 existants, inchangés, et 8 nouveaux), 500 assertions |
| Suite complète, référence (commit `f1297c5`) | 834 réussis, 2 échecs historiques |
| Suite complète après la modification | **842 réussis, 2 échecs** (844 tests, 5 515 assertions) |

**Échecs historiques :** ce sont les deux mêmes, avec une cause identique :
- `AuthenticationTest::test_users_can_logout` : ligne 53 ;
- `ExampleTest` : `/` renvoie 404.

**Aucune régression.** Les 32 tests existants des délais et des tableaux de bord restent verts. Leurs dates (novembre 2026) ne comportent aucun jour férié chômé : le 1er novembre est désormais une journée de commémoration, et c'était un dimanche.
