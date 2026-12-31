# Tests d’intégration SQL — MySQL 8.4 et MariaDB 11.4

Cette documentation décrit l’infrastructure de validation réelle mise en place pour le sous-lot 5 du LOT 3 RC-246. Elle complète [`docs/notifications.md`](notifications.md) et ne remplace pas la suite SQLite existante.

## 1. Périmètre et principe

- La suite SQLite `:memory:` reste la suite fonctionnelle de référence exécutée par `phpunit.xml` et les jobs `quality` de la CI. Son comportement n’est pas modifié.
- Les tests SQL réels sont isolés dans `tests/Integration` et utilisent deux configurations dédiées : `phpunit.mysql.xml` et `phpunit.mariadb.xml`. Chaque configuration sépare `SqlIntegration` (tests SQL simples), `SqlConcurrency` (harnais multi-processus C-01 à C-16) et `SqlTransactions` (harnais transactionnel D-01 à D-16).
- Les tests SQL s’exécutent avec `pdo_mysql` contre un vrai serveur MySQL ou MariaDB. SQLite n’est jamais utilisé comme substitut.
- Chaque test d’intégration recrée son schéma avec `migrate:fresh` dans la base dédiée `rh_c2me_test`. Aucune transaction de test partagée ni base de production n’est utilisée.
- Les tests SQL vérifient la connexion, le moteur et la version réels, les migrations, les tables, les colonnes, les index, les clés étrangères, les contraintes uniques, les contraintes `CHECK`, les relations entre les tables de notifications et le stockage chiffré de `notifications.data`.

## 2. Prérequis locaux

- PHP compatible avec le projet (`^8.4`) et l’extension `pdo_mysql` active (driver PDO `mysql`).
- Extensions PHP nécessaires : `pdo_mysql`, `mbstring`, `xml`, `curl`, `zip`, `intl`, `bcmath` (ainsi que les extensions déjà requises par Laravel).
- Un serveur MySQL **8.4** accessible et/ou un serveur MariaDB **11.4** accessible.
- Une base dédiée nommée exactement `rh_c2me_test` et un utilisateur dédié disposant des droits sur cette seule base.
- Ne jamais utiliser une base de production, une base locale applicative (`rh_c2me`) ou un compte de production. Le garde-fou refuse toute base dont le nom n’est pas `rh_c2me_test`.

Exemple de préparation d’une instance locale isolée (à exécuter avec un compte administrateur sur l’instance de test uniquement) :

```sql
CREATE DATABASE IF NOT EXISTS rh_c2me_test
  CHARACTER SET utf8mb4
  COLLATE utf8mb4_unicode_ci;

CREATE USER IF NOT EXISTS 'rh_c2me_test'@'%' IDENTIFIED BY 'rh_c2me_test';
CREATE USER IF NOT EXISTS 'rh_c2me_test'@'localhost' IDENTIFIED BY 'rh_c2me_test';

GRANT ALL PRIVILEGES ON rh_c2me_test.* TO 'rh_c2me_test'@'%';
GRANT ALL PRIVILEGES ON rh_c2me_test.* TO 'rh_c2me_test'@'localhost';
FLUSH PRIVILEGES;
```

Ces identifiants sont des identifiants de test locaux/CI sans valeur secrète réelle. Ils peuvent être remplacés par des variables d’environnement ; aucun secret réel ne doit être ajouté au dépôt.

## 3. Versions et garde-fous

- MySQL attendu : branche **8.4** (version mineure `8.4` vérifiée par le garde-fou). Version observée pendant la validation locale de cette étape : **8.4.11-0ubuntu0.26.04.1**.
- MariaDB attendu : branche **11.4** (version mineure `11.4` vérifiée par le garde-fou). Version observée pendant la validation isolée de cette étape : **11.4.14-MariaDB-ubu2404**.
- Les configurations forcent `DB_CONNECTION=mysql` ou `DB_CONNECTION=mariadb`, `DB_DATABASE=rh_c2me_test`, `DB_URL` vide, ainsi que `SQL_INTEGRATION_ENGINE` et `SQL_INTEGRATION_VERSION`.
- Avant toute migration, `Tests\Integration\SqlIntegrationTestCase` et le script de préflight `tests/Support/SqlIntegration/preflight.php` échouent clairement si :
  - l’extension `pdo_mysql` ou le driver PDO `mysql` est absent ;
  - la connexion est impossible ou la base est indisponible ;
  - la connexion configurée n’est pas celle attendue ;
  - la base réelle n’est pas `rh_c2me_test` ;
  - le moteur réel détecté par `SELECT VERSION()` n’est pas celui attendu (MySQL vs MariaDB) ;
  - la version majeure.mineure réelle ne correspond pas à `8.4` ou `11.4`.

## 4. Variables d’environnement

| Variable | Valeur par défaut des configurations SQL | Rôle |
|---|---|---|
| `DB_HOST` | `127.0.0.1` | hôte du serveur SQL de test (surchargeable) |
| `DB_PORT` | `3306` | port du serveur SQL de test (surchargeable) |
| `DB_DATABASE` | `rh_c2me_test` | base dédiée, forcée par la configuration et contrôlée par le garde-fou |
| `DB_USERNAME` | `rh_c2me_test` | utilisateur de test (surchargeable) |
| `DB_PASSWORD` | `rh_c2me_test` | mot de passe de test local/CI (surchargeable) |
| `DB_URL` | vide | forcé vide pour éviter une URL de connexion parasite |
| `SQL_INTEGRATION_ENGINE` | `mysql` ou `mariadb` selon le fichier XML | moteur attendu, forcé par la configuration |
| `SQL_INTEGRATION_VERSION` | `8.4` ou `11.4` selon le fichier XML | version majeure.mineure attendue, forcée par la configuration |

Les autres variables de test (`APP_ENV=testing`, `CACHE_STORE=array`, `QUEUE_CONNECTION=sync`, `MAIL_MAILER=array`, etc.) sont définies dans chaque configuration PHPUnit pour rester indépendantes de Redis, SMTP et de l’environnement local.

## 5. Commandes

### Suite SQLite complète (existante)

```powershell
composer test
# ou
php artisan test
```

### Tests MySQL 8.4

```powershell
vendor\bin\pest --configuration=phpunit.mysql.xml --testsuite=SqlIntegration --do-not-cache-result
vendor\bin\pest --configuration=phpunit.mysql.xml --testsuite=SqlConcurrency --do-not-cache-result
vendor\bin\pest --configuration=phpunit.mysql.xml --testsuite=SqlTransactions --do-not-cache-result
```

Sous Unix/macOS :

```bash
vendor/bin/pest --configuration=phpunit.mysql.xml --testsuite=SqlIntegration --do-not-cache-result
vendor/bin/pest --configuration=phpunit.mysql.xml --testsuite=SqlConcurrency --do-not-cache-result
vendor/bin/pest --configuration=phpunit.mysql.xml --testsuite=SqlTransactions --do-not-cache-result
```

Pour un serveur non standard, définir `DB_PORT`, `DB_HOST`, `DB_USERNAME` et `DB_PASSWORD` avant la commande. Exemple PowerShell avec un serveur MySQL 8.4 sur le port 3407 :

```powershell
$env:DB_PORT = '3407'
vendor\bin\pest --configuration=phpunit.mysql.xml --testsuite=SqlIntegration --do-not-cache-result
vendor\bin\pest --configuration=phpunit.mysql.xml --testsuite=SqlConcurrency --do-not-cache-result
vendor\bin\pest --configuration=phpunit.mysql.xml --testsuite=SqlTransactions --do-not-cache-result
```

### Tests MariaDB 11.4

```powershell
vendor\bin\pest --configuration=phpunit.mariadb.xml --testsuite=SqlIntegration --do-not-cache-result
vendor\bin\pest --configuration=phpunit.mariadb.xml --testsuite=SqlConcurrency --do-not-cache-result
vendor\bin\pest --configuration=phpunit.mariadb.xml --testsuite=SqlTransactions --do-not-cache-result
```

Exemple PowerShell avec un serveur MariaDB 11.4 sur le port 3408 :

```powershell
$env:DB_PORT = '3408'
vendor\bin\pest --configuration=phpunit.mariadb.xml --testsuite=SqlIntegration --do-not-cache-result
vendor\bin\pest --configuration=phpunit.mariadb.xml --testsuite=SqlConcurrency --do-not-cache-result
vendor\bin\pest --configuration=phpunit.mariadb.xml --testsuite=SqlTransactions --do-not-cache-result
```

### Tests d’intégration SQL uniquement

Les deux configurations gardent les tests SQL hors de `phpunit.xml` : la suite SQLite `:memory:` et son job CI ne changent pas. Pour vérifier d’abord le moteur et la connexion sans lancer les tests :

```powershell
php tests/Support/SqlIntegration/preflight.php
```

Exécuter ensuite `SqlIntegration`, `SqlConcurrency` puis `SqlTransactions`, séquentiellement avec la configuration correspondant au moteur. Chaque test recrée le schéma de la base dédiée ; ne pas lancer ces suites en parallèle contre la même base.

## 6. Harnais multi-processus de concurrence et de transactions

Les scénarios C-01 à C-16 sont sous `tests/Integration/Notifications/Concurrency` et les scénarios D-01 à D-16 sous `tests/Integration/Notifications/Transactions`. Chaque worker est un nouveau processus PHP qui vérifie le serveur et la base attendus, ouvre sa propre connexion SQL, et se synchronise avec des barrières temporaires protégées par `flock`. Les barrières n’utilisent ni Redis ni table SQL de coordination. Les fichiers temporaires propres à chaque scénario sont supprimés à la fin.

Les tests de concurrence couvrent : courses de claim à 2 et 10 workers, claims de distributions distinctes, 100 inscriptions idempotentes identiques, réutilisation concurrente conflictuelle, stale et fencing, résolutions autorisées, réservation/récupération de dispatch, un deadlock InnoDB contrôlé avec vérification du code 1213 (C-11), une course de verrouillage entre maintenances avec contrôle du rollback et de la reprise (C-12), interruption après marqueur, reprise d’un worker mis en pause, et panne SQL injectée uniquement dans la connexion du worker C-16. C-12 ne prétend pas lire le code SQL sous-jacent : le service de maintenance masque volontairement l’exception technique. Les tests ne déclenchent pas de transport SMTP réel et ne présentent pas l’arrêt d’un worker comme une annulation d’un envoi réseau déjà commencé.

Les tests transactionnels D-01 à D-16 vérifient les courses claim/finalisation/maintenance/réconciliation, la contrainte unique concurrente, les rollbacks après erreur SQL, les deadlocks InnoDB contrôlés par verrous inversés (codes `40001`/`1213`), la perte de connexion dédiée au commit (`HY000`/`2006`), le lock wait timeout de session (`HY000`/`1205`) et la reprise après rollback. Les codes SQLSTATE/natifs sont capturés par une sonde PDO de test sur les workers D avant qu’un service ne masque l’exception ; seuls des codes et messages synthétiques sont rapportés. La cartographie transactionnelle, les ordres de verrouillage et le détail par scénario figurent dans [`docs/notifications.md`](notifications.md), chapitre 27.

### Profils

| Profil | Répétitions | Workers usuels | Distributions C-03 | Timeout par processus | Timeout global | Détails worker |
|---|---:|---:|---:|---:|---:|---|
| `standard` (défaut) | 1 | 10 | 20 | 30 s | 120 s | masqués sauf échec |
| `stress` | 5 | 16 | 40 | 60 s | 300 s | inclus par défaut |

Le job CI utilise explicitement `standard`. Le profil `stress` est réservé aux validations locales ou aux exécutions manuelles autorisées. Ses paramètres optionnels sont bornés :

| Variable | Défaut stress | Bornes |
|---|---:|---:|
| `SQL_CONCURRENCY_REPETITIONS` | 5 | 1–50 |
| `SQL_CONCURRENCY_WORKERS` | 16 | 2–64 |
| `SQL_CONCURRENCY_DISTRIBUTIONS` | 40 | 20–100 |
| `SQL_CONCURRENCY_PROCESS_TIMEOUT` | 60 s | 5–120 s |
| `SQL_CONCURRENCY_GLOBAL_TIMEOUT` | 300 s | 30–600 s, au moins le timeout processus |
| `SQL_CONCURRENCY_DETAILS` | `true` | `true` ou `false` |

Exemple PowerShell pour une exécution locale stress, après préflight et après les tests simples :

```powershell
$env:SQL_CONCURRENCY_PROFILE = 'stress'
$env:SQL_CONCURRENCY_REPETITIONS = '5'
$env:SQL_CONCURRENCY_WORKERS = '16'
vendor\bin\pest --configuration=phpunit.mysql.xml --testsuite=SqlConcurrency --do-not-cache-result
vendor\bin\pest --configuration=phpunit.mysql.xml --testsuite=SqlTransactions --do-not-cache-result
```

Utiliser `phpunit.mariadb.xml` pour MariaDB. En profil `standard`, toute variable d’ajustement `SQL_CONCURRENCY_*` est refusée afin de conserver une charge reproductible. Les scénarios transactionnels D-01 à D-16 réutilisent le même profil et les mêmes bornes ; en STRESS, les scénarios de collision D-01, D-03, D-06 et D-07 utilisent le nombre de workers configuré et les deadlocks sont répétés à chaque cycle.

Chaque scénario de concurrence émet une ligne JSON préfixée `[SQL-CONCURRENCY]` et chaque scénario transactionnel une ligne préfixée `[SQL-TRANSACTION]`, avec moteur/version, version PHP, profil, répétition, nombre de processus, durée, métriques de comptage, résultat des invariants et, pour les scénarios D, SQLSTATE/code natif observés. Les rapports omettent les sorties brutes des workers, les erreurs détaillées, les contenus, les ciphertexts, les adresses, les secrets et les variables d’environnement. Les détails optionnels sont des codes de résultat et mesures techniques synthétiques uniquement.

## 7. Matrice GitHub Actions

Le workflow `.github/workflows/ci.yml` conserve le job `quality` existant sur SQLite pour PHP 8.4 et PHP 8.5. Il ajoute un job `sql-integration` avec quatre combinaisons :

| PHP | Moteur | Image de service | Version vérifiée |
|---|---|---|---|
| 8.4 | MySQL | `mysql:8.4` | `8.4` |
| 8.5 | MySQL | `mysql:8.4` | `8.4` |
| 8.4 | MariaDB | `mariadb:11.4` | `11.4` |
| 8.5 | MariaDB | `mariadb:11.4` | `11.4` |

Chaque job :

1. installe PHP et les extensions nécessaires, dont `pdo_mysql` ;
2. démarre son propre conteneur de service SQL avec healthcheck et port `3306` exposé ;
3. possède sa propre base `rh_c2me_test` et ses propres identifiants de test, isolés des autres jobs ;
4. installe les dépendances Composer sans Node/Vite (les tests d’intégration SQL ne compilent pas les assets) ;
5. exécute `php tests/Support/SqlIntegration/preflight.php` pour vérifier explicitement le moteur et la version avant les tests ;
6. exécute la suite `SqlIntegration` (tests SQL simples) ;
7. exécute ensuite `SqlConcurrency` avec le profil `standard`, sur la même base dédiée du job ;
8. exécute enfin `SqlTransactions` avec le profil `standard`, séquentiellement sur la même base dédiée du job.

Aucun job n’utilise `continue-on-error` et aucune erreur SQL n’est transformée en succès. Les identifiants présents dans le workflow sont uniquement des identifiants de test éphémères de conteneurs CI.

## 8. Remise à zéro des bases de test

- Les tests d’intégration recréent automatiquement le schéma avec `migrate:fresh` avant chaque test. Exécuter les suites SQL simples, concurrence puis transactions séquentiellement contre la même base dédiée ; ne pas les lancer en parallèle.
- En cas de besoin manuel, se connecter au serveur de test avec un compte administrateur et supprimer uniquement la base dédiée `rh_c2me_test` :

```sql
DROP DATABASE IF EXISTS rh_c2me_test;
CREATE DATABASE rh_c2me_test
  CHARACTER SET utf8mb4
  COLLATE utf8mb4_unicode_ci;
```

Puis recréer les droits de l’utilisateur de test si nécessaire (section 2). **Ne jamais exécuter ces commandes sur une base de production ou sur la base locale `rh_c2me`.**

- En CI, l’isolation est assurée par le conteneur de service propre à chaque job ; aucun état n’est partagé entre les combinaisons PHP/moteur.

## 9. Constats sur les migrations 000004 et 000006

Les migrations existantes n’ont pas été modifiées. Exécutées et testées réellement sur MySQL 8.4.11 et MariaDB 11.4.14 :

- **`2026_12_19_000004_encrypt_existing_notification_payloads`** :
  - exécution sur base vide et test d’aller-retour avec une ligne legacy : chiffrement de `notifications.data` puis restauration plaintext au rollback conformes ;
  - limite confirmée : la migration charge et verrouille toutes les lignes `notifications` dans une transaction unique et le rollback restaure du plaintext tout en dépendant des clés précédentes. Une base volumineuse ou une rotation de clés incomplète devra être traitée avec une procédure d’exploitation dédiée (fenêtre de maintenance, sauvegarde, interdiction du rollback plaintext en production).
- **`2026_12_19_000006_add_resilience_fields_to_notification_processing`** :
  - exécution sur base vide, rollback puis ré-application conformes sur les deux moteurs, y compris `DROP CHECK` (MySQL) et `DROP CONSTRAINT` (MariaDB) ;
  - test de backfill de lignes legacy (`processing`, `completed/failed` avec `channel_execution_failed`, distribution `retry_pending`) conforme sur les deux moteurs ;
  - limite confirmée : la migration mélange DDL et DML dans un même `up()`. Sur MySQL/MariaDB, les instructions DDL ne sont pas transactionnelles ; un échec après les premiers `ALTER TABLE` peut laisser un schéma partiellement migré. Les données legacy non couvertes par les prédicats de backfill restent à contrôler avant une migration sur base existante. Ces constats restent consignés pour décision ultérieure ; cette étape n’a modifié aucune migration.

## 10. Limites et interprétation des résultats

- Les tests SQL simples vérifient l’infrastructure, les migrations, le schéma et les contraintes de base. Les scénarios multi-processus de concurrence et transactionnels complètent ces tests sur la persistance, les verrous InnoDB, les deadlocks, les timeouts et les pertes de connexion ; ils ne valident pas Redis, un transport SMTP réel, l’arrêt de processus d’exploitation ni une livraison effective d’e-mail.
- La matrice PHP 8.5 est configurée dans GitHub Actions. Cette validation locale a également exécuté les suites SQL avec PHP 8.5.14 ; les résultats CI restent à consulter pour la révision concernée.
- La validation locale de l’étape D a exécuté les scénarios D-01 à D-16 avec PHP 8.4.29 et PHP 8.5.14, sur MySQL 8.4.11 et MariaDB 11.4.14, en profils STANDARD et STRESS. Les codes observés sont `23000`/`1062` (unique), `23000`/`1452` (clé étrangère), `22001`/`1406` (donnée trop longue), `40001`/`1213` (deadlock), `HY000`/`2006` (perte de connexion au commit) et `HY000`/`1205` (lock wait timeout).
- Les tests D-14 à D-16 avec incident SQL vérifient uniquement des sessions SQL dédiées dans la base `rh_c2me_test` ; ils ne simulent pas une perte de commit déjà acquitté par le client et ne remplacent pas les procédures d’exploitation de production. Les tests de la suite SQLite ne sont pas exécutés sur MySQL/MariaDB dans cette étape ; seuls les tests d’intégration SQL dédiés le sont.
