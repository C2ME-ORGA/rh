# Tests d’intégration SQL — MySQL 8.4 et MariaDB 11.4

Cette documentation décrit l’infrastructure de validation réelle du sous-lot 5 du LOT 3 RC-246 : étapes B à D pour SQL, concurrence et transactions, puis étape E pour Redis réel, queue Laravel réelle, workers, Mailpit, serveur SMTP programmable, chiffrement/rotation, charge et incidents combinés. Elle complète [`docs/notifications.md`](notifications.md) et ne remplace pas la suite SQLite existante.

## 1. Périmètre et principe

- La suite SQLite `:memory:` reste la suite fonctionnelle de référence exécutée par `phpunit.xml` et les jobs `quality` de la CI. Son comportement n’est pas modifié.
- Les tests SQL réels sont isolés dans `tests/Integration` et utilisent deux configurations dédiées : `phpunit.mysql.xml` et `phpunit.mariadb.xml`. Chaque configuration sépare `SqlIntegration` (tests SQL simples), `SqlConcurrency` (harnais multi-processus C-01 à C-16), `SqlTransactions` (harnais transactionnel D-01 à D-16) et `SqlInfrastructure` (étape E : scénarios E-01 à E-40 et charge `E-LOAD-*`).
- Les tests SQL s’exécutent avec `pdo_mysql` contre un vrai serveur MySQL ou MariaDB. SQLite n’est jamais utilisé comme substitut.
- Chaque test d’intégration recrée son schéma avec `migrate:fresh` dans la base dédiée `rh_c2me_test`. Aucune transaction de test partagée ni base de production n’est utilisée.
- Les tests SQL vérifient la connexion, le moteur et la version réels, les migrations, les tables, les colonnes, les index, les clés étrangères, les contraintes uniques, les contraintes `CHECK`, les relations entre les tables de notifications et le stockage chiffré de `notifications.data`.
- L’étape E utilise des services temporaires et isolés : Redis dédié, Mailpit dédié, MariaDB 11.4 temporaire ou MySQL 8.4 de test selon le moteur, et un serveur SMTP programmable PHP lancé par les tests. Aucun service existant de C2ME n’est arrêté, reconfiguré ou supprimé.

## 2. Prérequis locaux

- PHP compatible avec le projet (`^8.4`) et les extensions `pdo_mysql`, `redis` (client `phpredis`) et `curl` (API Mailpit) actives, en plus des extensions Laravel usuelles.
- Extensions PHP nécessaires : `pdo_mysql`, `redis`, `mbstring`, `xml`, `curl`, `zip`, `intl`, `bcmath` (ainsi que les extensions déjà requises par Laravel).
- Un serveur MySQL **8.4** accessible et/ou un serveur MariaDB **11.4** accessible.
- Pour l’étape E locale : le CLI Docker (utilisé uniquement pour arrêter, redémarrer et vider le conteneur Redis temporaire de validation) et les ports dédiés `36379` (Redis), `33125`/`33126` (Mailpit), `33306` (MySQL temporaire) et `33317` (MariaDB temporaire) libres.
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

- MySQL attendu : branche **8.4** (version mineure `8.4` vérifiée par le garde-fou). Versions observées pendant les validations locales : **8.4.11-0ubuntu0.26.04.1** (conteneur MySQL de test existant) et **8.4.13** (conteneur temporaire isolé `rc246-mysql84-e-validation`).
- MariaDB attendu : branche **11.4** (version mineure `11.4` vérifiée par le garde-fou). Version observée pendant la validation isolée de cette étape : **11.4.14-MariaDB-ubu2404**.
- Les configurations forcent `DB_CONNECTION=mysql` ou `DB_CONNECTION=mariadb`, `DB_DATABASE=rh_c2me_test`, `DB_URL` vide, ainsi que `SQL_INTEGRATION_ENGINE` et `SQL_INTEGRATION_VERSION`.
- Avant toute migration, `Tests\Integration\SqlIntegrationTestCase`, `SqlTestDatabaseResetter` et le script de préflight `tests/Support/SqlIntegration/preflight.php` échouent clairement si :
  - l’extension `pdo_mysql` ou le driver PDO `mysql` est absent ;
  - la connexion est impossible ou la base est indisponible ;
  - la connexion configurée n’est pas celle attendue ;
  - la base réelle n’est pas `rh_c2me_test` ;
  - le moteur réel détecté par `SELECT VERSION()` n’est pas celui attendu (MySQL vs MariaDB) ;
  - la version majeure.mineure réelle ne correspond pas à `8.4` ou `11.4` ;
  - l’identité réelle du serveur (empreinte dérivée du moteur, de la version, de l’hôte, du port et de `@@server_uuid` ou `@@server_id`) ne peut pas être lue ;
  - le jeton explicite `SQL_INTEGRATION_AUTHORIZATION_TOKEN` est absent, invalide ou ne correspond pas au marqueur `rc246_test_isolation_authorization` de la base, ni à l’empreinte de l’instance connectée.
- L’autorisation SQL est explicite et liée à l’instance : `php tests/Support/SqlIntegration/authorize.php` vérifie d’abord le moteur et la base, puis écrit dans `rc246_test_isolation_authorization` le hash SHA-256 du jeton et l’empreinte réelle du serveur. `migrate:fresh` n’est exécuté que par `SqlTestDatabaseResetter` sur la connexion réellement vérifiée et épinglée, avec une revalidation complète immédiatement avant l’opération destructive. Toute reconnexion pendant la migration recalcule l’identité du serveur et refuse une empreinte différente avant d’exécuter la requête suivante ; le marqueur n’est recréé qu’après une migration réussie sur la même instance. Une base absente du marqueur, un jeton différent, un changement de connexion ou une instance dont l’empreinte diffère est refusé avant toute opération destructive. Le marqueur survit à `migrate:fresh` par recréation contrôlée ; il doit être réinitialisé via `authorize.php` si la migration échoue ou si le marqueur est supprimé.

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
| `SQL_INTEGRATION_AUTHORIZATION_TOKEN` | aucune valeur par défaut | jeton explicite de 16 à 128 caractères `[A-Za-z0-9._:-]` ; requis pour `authorize.php`, le préflight et chaque connexion SQL des tests |
| `REDIS_HOST` | `127.0.0.1` | hôte du Redis temporaire dédié E |
| `REDIS_PORT` | `36379` | port dédié du Redis temporaire E |
| `E_REDIS_CONTAINER` | `rc246-redis-e-validation` | référence Docker inspectée avant toute opération destructive ; le conteneur doit porter le label `rh-c2me.test.role=notifications-e-redis`, publier le port configuré et présenter le même `run_id` Redis que la connexion de test ; en CI : `${{ job.services.redis.id }}` |
| `MAILPIT_SMTP_PORT` | `33125` | port SMTP du Mailpit temporaire E |
| `MAILPIT_HTTP_URL` | `http://127.0.0.1:33126` | URL API HTTP du Mailpit temporaire E |
| `SQL_CONCURRENCY_PROFILE` | `standard` | profil obligatoire pour E (`standard` uniquement ; `stress` refusé par les tests de charge) |

Les autres variables de test (`APP_ENV=testing`, `CACHE_STORE=array`, `QUEUE_CONNECTION=sync`, `MAIL_MAILER=array`, etc.) sont définies dans chaque configuration PHPUnit pour rester indépendantes de Redis, SMTP et de l’environnement local. Les tests E surchargent eux-mêmes la queue en `redis` et configurent des clés `APP_KEY`/`APP_PREVIOUS_KEYS` temporaires dédiées pour leurs processus et workers.

Sécurisation des opérations destructives :

- **SQL** : le nom de base, `APP_ENV=testing`, le moteur et la version ne suffisent pas. Le jeton `SQL_INTEGRATION_AUTHORIZATION_TOKEN` et le marqueur de l’instance doivent être explicites et concordants ; `authorize.php` est la seule commande prévue pour créer/remplacer ce marqueur. Ne jamais réutiliser un jeton ou une base non dédiée.
- **Redis** : `RedisServiceControl` inspecte le conteneur désigné (existence, identifiant complet, état, label d’isolation, correspondance du port publié) puis compare le `run_id` du processus Redis vu par la connexion de test à celui du conteneur. Toute incertitude fait échouer l’opération avant `FLUSHDB`, l’arrêt ou le redémarrage. En local, le conteneur temporaire doit être créé avec le label ci-dessus ; en CI, le workflow l’ajoute au service Redis et transmet `E_REDIS_CONTAINER = ${{ job.services.redis.id }}`.
- **Processus enfants** : les credentials SQL ne sont plus sérialisés dans les arguments de commande. `ProtectedProcessInput` écrit la charge utile dans un répertoire temporaire privé hors du dépôt : permissions `0700`/`0600` vérifiées sous POSIX, ACL Windows restrictives (`icacls` + vérification PowerShell de l’unique ACE complète non héritée du compte courant) sous Windows. La création est refusée si les permissions ou ACL ne peuvent pas être appliquées et vérifiées. L’enfant relit et vérifie ces protections avant de lire puis de supprimer immédiatement le fichier ; le parent nettoie dans tous les cas (`finally`, destructeur et arrêt normal). Les répertoires orphelins nommés avec le PID créateur ne sont purgés que si ce processus n’est plus actif et après un délai de grâce ; un fichier encore utilisé par un processus actif n’est jamais supprimé et aucune purge générale de TEMP n’est effectuée.

## 5. Commandes

### Suite SQLite complète (existante)

```powershell
composer test
# ou
php artisan test
```

### Tests MySQL 8.4

Avant la première exécution dans un shell (ou après suppression du marqueur / changement d’instance), choisir un jeton local non secret mais non réutilisé et autoriser explicitement l’instance SQL dédiée. Le jeton doit rester défini dans l’environnement pour toutes les commandes suivantes du même shell :

```powershell
$env:SQL_INTEGRATION_ENGINE = 'mysql'
$env:SQL_INTEGRATION_VERSION = '8.4'
$env:SQL_INTEGRATION_AUTHORIZATION_TOKEN = (php -r "echo bin2hex(random_bytes(16));")
php tests/Support/SqlIntegration/authorize.php
vendor\bin\pest --configuration=phpunit.mysql.xml --testsuite=SqlIntegration --do-not-cache-result
vendor\bin\pest --configuration=phpunit.mysql.xml --testsuite=SqlConcurrency --do-not-cache-result
vendor\bin\pest --configuration=phpunit.mysql.xml --testsuite=SqlTransactions --do-not-cache-result
```

Sous Unix/macOS :

```bash
export SQL_INTEGRATION_ENGINE=mysql
export SQL_INTEGRATION_VERSION=8.4
export SQL_INTEGRATION_AUTHORIZATION_TOKEN="$(php -r 'echo bin2hex(random_bytes(16));')"
php tests/Support/SqlIntegration/authorize.php
vendor/bin/pest --configuration=phpunit.mysql.xml --testsuite=SqlIntegration --do-not-cache-result
vendor/bin/pest --configuration=phpunit.mysql.xml --testsuite=SqlConcurrency --do-not-cache-result
vendor/bin/pest --configuration=phpunit.mysql.xml --testsuite=SqlTransactions --do-not-cache-result
```

Pour un serveur non standard, définir `DB_PORT`, `DB_HOST`, `DB_USERNAME` et `DB_PASSWORD` avant la commande. Exemple PowerShell avec un serveur MySQL 8.4 sur le port 3407 :

```powershell
$env:DB_PORT = '3407'
$env:SQL_INTEGRATION_ENGINE = 'mysql'
$env:SQL_INTEGRATION_VERSION = '8.4'
$env:SQL_INTEGRATION_AUTHORIZATION_TOKEN = 'remplacer-par-un-jeton-local-dedie-16-caracteres-minimum'
php tests/Support/SqlIntegration/authorize.php
vendor\bin\pest --configuration=phpunit.mysql.xml --testsuite=SqlIntegration --do-not-cache-result
vendor\bin\pest --configuration=phpunit.mysql.xml --testsuite=SqlConcurrency --do-not-cache-result
vendor\bin\pest --configuration=phpunit.mysql.xml --testsuite=SqlTransactions --do-not-cache-result
```

### Tests MariaDB 11.4

Sous PowerShell :

```powershell
$env:SQL_INTEGRATION_ENGINE = 'mariadb'
$env:SQL_INTEGRATION_VERSION = '11.4'
$env:SQL_INTEGRATION_AUTHORIZATION_TOKEN = (php -r "echo bin2hex(random_bytes(16));")
php tests/Support/SqlIntegration/authorize.php
vendor\bin\pest --configuration=phpunit.mariadb.xml --testsuite=SqlIntegration --do-not-cache-result
vendor\bin\pest --configuration=phpunit.mariadb.xml --testsuite=SqlConcurrency --do-not-cache-result
vendor\bin\pest --configuration=phpunit.mariadb.xml --testsuite=SqlTransactions --do-not-cache-result
```

Sous Unix/macOS :

```bash
export SQL_INTEGRATION_ENGINE=mariadb
export SQL_INTEGRATION_VERSION=11.4
export SQL_INTEGRATION_AUTHORIZATION_TOKEN="$(php -r 'echo bin2hex(random_bytes(16));')"
php tests/Support/SqlIntegration/authorize.php
vendor/bin/pest --configuration=phpunit.mariadb.xml --testsuite=SqlIntegration --do-not-cache-result
vendor/bin/pest --configuration=phpunit.mariadb.xml --testsuite=SqlConcurrency --do-not-cache-result
vendor/bin/pest --configuration=phpunit.mariadb.xml --testsuite=SqlTransactions --do-not-cache-result
```

Exemple PowerShell avec un serveur MariaDB 11.4 sur le port 3408 :

```powershell
$env:DB_PORT = '3408'
$env:SQL_INTEGRATION_ENGINE = 'mariadb'
$env:SQL_INTEGRATION_VERSION = '11.4'
$env:SQL_INTEGRATION_AUTHORIZATION_TOKEN = 'remplacer-par-un-jeton-local-dedie-16-caracteres-minimum'
php tests/Support/SqlIntegration/authorize.php
vendor\bin\pest --configuration=phpunit.mariadb.xml --testsuite=SqlIntegration --do-not-cache-result
vendor\bin\pest --configuration=phpunit.mariadb.xml --testsuite=SqlConcurrency --do-not-cache-result
vendor\bin\pest --configuration=phpunit.mariadb.xml --testsuite=SqlTransactions --do-not-cache-result
```

### Infrastructure temporaire locale E (Redis, Mailpit, MariaDB)

Les commandes suivantes créent uniquement des conteneurs temporaires dédiés, sans volume persistant et sur des ports isolés. Ne jamais supprimer les conteneurs existants `mysql-container`, `upbeat_ptolemy` ou `Mailpit`.

```powershell
docker run -d --name rc246-redis-e-validation --rm --label rh-c2me.test.role=notifications-e-redis -p 127.0.0.1:36379:6379 redis:latest
docker run -d --name rc246-mailpit-e-validation --rm -p 127.0.0.1:33125:1025 -p 127.0.0.1:33126:8025 axllent/mailpit:latest --max 5000
docker run -d --name rc246-mysql84-e-validation --rm -p 127.0.0.1:33306:3306 `
  -e MYSQL_DATABASE=rh_c2me_test -e MYSQL_USER=rh_c2me_test `
  -e MYSQL_PASSWORD=rh_c2me_test -e MYSQL_ROOT_PASSWORD=rh_c2me_root_test `
  mysql:8.4 --skip-log-bin --innodb-flush-log-at-trx-commit=2
docker run -d --name rc246-mariadb114-e-validation --rm -p 127.0.0.1:33317:3306 `
  -e MARIADB_DATABASE=rh_c2me_test -e MARIADB_USER=rh_c2me_test `
  -e MARIADB_PASSWORD=rh_c2me_test -e MARIADB_ROOT_PASSWORD=rh_c2me_root_test `
  mariadb:11.4
```

Attendre que les services répondent (`docker ps`, `redis-cli -p 36379 ping`, `Invoke-RestMethod http://127.0.0.1:33126/api/v1/info`) puis vérifier le moteur SQL avec le préflight. Le conteneur Redis temporaire doit être créé avec le label `rh-c2me.test.role=notifications-e-redis` ; le harnais refuse toute inspection, connexion, `FLUSHDB`, arrêt ou redémarrage dès que l’existence, le label, le port publié ou le `run_id` Redis ne concordent pas. Le MySQL temporaire `rc246-mysql84-e-validation` sur `127.0.0.1:33306` utilise les options `--skip-log-bin` et `--innodb-flush-log-at-trx-commit=2` uniquement pour cet environnement de test éphémère sans volume (réduction de la latence de synchronisation disque de Docker Desktop sous Windows ; aucune configuration de production ni le service MySQL existant `mysql-container` n’est modifié). Le serveur MySQL 8.4 de test existant sur `127.0.0.1:3306` reste utilisable sans changement avec `DB_PORT=3306`.

Nettoyage final (uniquement les conteneurs `rc246-*` de cette validation) :

```powershell
docker rm -f rc246-redis-e-validation rc246-mailpit-e-validation rc246-mysql84-e-validation rc246-mariadb114-e-validation
```

### Tests Redis, queue, SMTP, chiffrement, charge et incidents (étape E)

Sous PowerShell avec le MySQL 8.4 temporaire sur le port 33306 (ou `33306` remplacé par `3306` pour le serveur MySQL de test existant) ; le jeton SQL et `authorize.php` doivent avoir été exécutés dans ce shell au préalable :

```powershell
$env:DB_PORT = '33306'
$env:SQL_CONCURRENCY_PROFILE = 'standard'
vendor\bin\pest --configuration=phpunit.mysql.xml --testsuite=SqlInfrastructure --do-not-cache-result
Remove-Item Env:DB_PORT
```

Avec le MariaDB 11.4 temporaire sur le port 33317 :

```powershell
$env:DB_PORT = '33317'
$env:SQL_CONCURRENCY_PROFILE = 'standard'
vendor\bin\pest --configuration=phpunit.mariadb.xml --testsuite=SqlInfrastructure --do-not-cache-result
Remove-Item Env:DB_PORT
```

Pour une validation complète de la matrice, exécuter les commandes de `SqlIntegration`, `SqlConcurrency`, `SqlTransactions` et `SqlInfrastructure` séquentiellement pour chaque combinaison PHP 8.4/8.5 et moteur MySQL/MariaDB, avec les variables `DB_PORT` et `SQL_CONCURRENCY_PROFILE=standard` adaptées. En local, les binaires `php84` et `php85` permettent de sélectionner la version PHP sans modifier le `PATH`.

Sous Unix/macOS, remplacer `vendor\bin\pest` par `vendor/bin/pest` et définir les mêmes variables d’environnement. Pour cibler une famille de scénarios, utiliser `--filter=QueueRedisInfrastructureTest`, `--filter=SmtpInfrastructureTest`, `--filter=CryptographyRotationTest`, `--filter=CombinedIncidentTest` ou `--filter=NotificationLoadTest`. Ne jamais lancer deux tests qui partagent le même Redis, Mailpit ou la même base SQL en parallèle.

Les scénarios E sont détaillés dans [`docs/notifications.md`](notifications.md), chapitre 28. Le défaut concurrent interne historique découvert par E-07/E-10 (et E-04 selon l’ordonnancement) et sa correction ciblée sont documentés au chapitre 28.6 ; les scénarios concernés valident désormais l’insertion directe dans un savepoint et la récupération stricte des collisions sur la clé primaire attendue.

### Tests d’intégration SQL uniquement

Les deux configurations gardent les tests SQL hors de `phpunit.xml` : la suite SQLite `:memory:` et son job CI ne changent pas. Pour vérifier d’abord le moteur et la connexion sans lancer les tests :

```powershell
$env:DB_PORT = '33306'
$env:SQL_INTEGRATION_ENGINE = 'mysql'
$env:SQL_INTEGRATION_VERSION = '8.4'
$env:SQL_INTEGRATION_AUTHORIZATION_TOKEN = (php -r "echo bin2hex(random_bytes(16));")
php tests/Support/SqlIntegration/authorize.php
php tests/Support/SqlIntegration/preflight.php
```

Pour MariaDB 11.4, utiliser `DB_PORT=33317`, `SQL_INTEGRATION_ENGINE=mariadb` et `SQL_INTEGRATION_VERSION=11.4`, avec le même jeton exporté dans le shell et une exécution préalable de `authorize.php`. Le marqueur est stocké par `authorize.php` uniquement sur l’instance explicitement visée ; sans concordance du jeton et de l’empreinte serveur, le préflight et toute tentative de `migrate:fresh` échouent avant toute action destructive.

Exécuter ensuite `SqlIntegration`, `SqlConcurrency`, `SqlTransactions` puis `SqlInfrastructure`, séquentiellement avec la configuration correspondant au moteur. Chaque test recrée le schéma de la base dédiée ; ne pas lancer ces suites en parallèle contre la même base.

## 6. Harnais multi-processus de concurrence et de transactions

Les scénarios C-01 à C-16 sont sous `tests/Integration/Notifications/Concurrency` et les scénarios D-01 à D-16 sous `tests/Integration/Notifications/Transactions`. Chaque worker est un nouveau processus PHP qui vérifie le serveur et la base attendus, ouvre sa propre connexion SQL, et se synchronise avec des barrières temporaires protégées par `flock`. Les barrières n’utilisent ni Redis ni table SQL de coordination. Les fichiers temporaires propres à chaque scénario sont supprimés à la fin.

Les tests de concurrence couvrent : courses de claim à 2 et 10 workers, claims de distributions distinctes, 100 inscriptions idempotentes identiques, réutilisation concurrente conflictuelle, stale et fencing, résolutions autorisées, réservation/récupération de dispatch, un deadlock InnoDB contrôlé avec vérification du code 1213 (C-11), une course de verrouillage entre maintenances avec contrôle du rollback et de la reprise (C-12), interruption après marqueur, reprise d’un worker mis en pause, et panne SQL injectée uniquement dans la connexion du worker C-16. C-12 ne prétend pas lire le code SQL sous-jacent : le service de maintenance masque volontairement l’exception technique. Les tests ne déclenchent pas de transport SMTP réel et ne présentent pas l’arrêt d’un worker comme une annulation d’un envoi réseau déjà commencé.

Les tests transactionnels D-01 à D-16 vérifient les courses claim/finalisation/maintenance/réconciliation, la contrainte unique concurrente, les rollbacks après erreur SQL, les deadlocks InnoDB contrôlés par verrous inversés (codes `40001`/`1213`), la perte de connexion dédiée au commit (`HY000`/`2006`), le lock wait timeout de session (`HY000`/`1205`) et la reprise après rollback. Les codes SQLSTATE/natifs sont capturés par une sonde PDO de test sur les workers D avant qu’un service ne masque l’exception ; seuls des codes et messages synthétiques sont rapportés. La cartographie transactionnelle, les ordres de verrouillage et le détail par scénario figurent dans [`docs/notifications.md`](notifications.md), chapitre 27.

L’étape E réutilise les mêmes processus PHP indépendants et le même `WorkerProcess`/`WorkerEntryPoint` pour les scénarios E-18, E-19, E-35, E-36 et E-37, complétés par :

- `tests/Support/Concurrency/QueueWorkerProcess` et `tests/Support/Infrastructure/queue-worker.php` pour lancer le vrai `queue:work` Redis et collecter les événements de jobs, la mémoire, les mises à jour SQL de finalisation et les codes d’erreur via `SqlStatementProbe` ;
- `tests/Support/Infrastructure/RedisServiceControl` pour arrêter, redémarrer et vider uniquement le conteneur Redis temporaire désigné par `E_REDIS_CONTAINER`, après vérification de son label d’isolation, de sa correspondance de port publié et de son `run_id` avec la connexion de test ; toute incertitude refuse l’opération ;
- `tests/Support/Infrastructure/MailpitClient` pour piloter l’API Mailpit réelle (comptage conservé, `RuntimeStats.SMTPAccepted`/`SMTPRejected`, vidage) ;
- `tests/Support/Infrastructure/ProgrammableSmtpServer` et `programmable-smtp-server.php` pour les réponses 4xx/5xx, timeouts, coupures, perte de réponse et relais E-17 vers Mailpit ;
- `tests/Support/Infrastructure/TemporaryEncryptionKeys` pour des clés de test temporaires uniquement, sans jamais lire les clés de production ;
- `tests/Support/Process/ProtectedProcessInput` pour transmettre aux processus enfants les configurations credentials par fichier temporaire privé (ACL Windows restrictives vérifiées ou permissions POSIX 0700/0600), fichier supprimé par l’enfant dès lecture et par le parent dans tous les cas, sans credentials en arguments de commande ; les orphelins ne sont nettoyés qu’après disparition du processus propriétaire et délai de grâce.

Les barrières E restent des fichiers temporaires protégés par `flock` ; les processus sont arrêtés systématiquement au `tearDown` et les répertoires temporaires sont nettoyés. Les rapports JSON `E-xx` et `E-LOAD-*` contiennent uniquement moteur/version, PHP, Redis, Mailpit, métriques et invariants synthétiques ; aucune clé, aucun payload déchiffré, aucune adresse réelle ni sortie brute non filtrée n’est produite.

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

1. installe PHP et les extensions nécessaires, dont `pdo_mysql` et `redis` (client `phpredis`) ;
2. démarre ses propres conteneurs de service SQL (`mysql:8.4` ou `mariadb:11.4`), Redis (`redis:latest`, port `36379`, avec le label `rh-c2me.test.role=notifications-e-redis`) et Mailpit (`axllent/mailpit:latest`, ports `33125` et `33126`), chacun avec healthcheck et ports dédiés ;
3. possède sa propre base `rh_c2me_test`, ses propres identifiants de test, son propre jeton SQL explicite (`SQL_INTEGRATION_AUTHORIZATION_TOKEN`, généré pour le job) et son propre identifiant de conteneur Redis (`E_REDIS_CONTAINER = ${{ job.services.redis.id }}`), isolés des autres jobs ;
4. installe les dépendances Composer sans Node/Vite (les tests d’intégration SQL et E ne compilent pas les assets) ;
5. exécute `php tests/Support/SqlIntegration/authorize.php` pour enregistrer explicitement l’autorisation SQL dans la base dédiée du job ;
6. exécute `php tests/Support/SqlIntegration/preflight.php` pour vérifier explicitement le moteur, la version, l’identité et l’autorisation avant les tests ;
7. exécute la suite `SqlIntegration` (tests SQL simples) ;
8. exécute ensuite `SqlConcurrency` avec le profil `standard`, sur la même base dédiée du job ;
9. exécute `SqlTransactions` avec le profil `standard`, séquentiellement sur la même base dédiée du job ;
10. exécute les familles E avec la même base et les services dédiés du job : `QueueRedisInfrastructureTest`, `SmtpInfrastructureTest`, `CryptographyRotationTest`, `CombinedIncidentTest` puis `NotificationLoadTest` en profil `standard` ;
11. le timeout du job est porté à 45 minutes pour couvrir les tests de charge STANDARD et les services temporaires ; le serveur SMTP programmable est lancé par les tests PHP eux-mêmes sur un port local libre.

Aucun job n’utilise `continue-on-error` et aucune erreur SQL, Redis, SMTP ou de chargement n’est transformée en succès. Les identifiants présents dans le workflow sont uniquement des identifiants de test éphémères de conteneurs CI. Les tests de charge E n’utilisent jamais la queue `sync`, un mock Redis ou un mock SMTP ; le canal e-mail passe par le Mailpit réel et les messages sont comptés via `RuntimeStats.SMTPAccepted` (la rétention Mailpit par défaut peut être limitée à 500 messages, sans impact sur le comptage des acceptations).

## 8. Remise à zéro des bases de test

- Les tests d’intégration recréent automatiquement le schéma avec `migrate:fresh` avant chaque test, uniquement après vérification de l’autorisation de l’instance et avec recréation du marqueur `rc246_test_isolation_authorization` après migration réussie. Exécuter les suites SQL simples, concurrence puis transactions séquentiellement contre la même base dédiée ; ne pas les lancer en parallèle.
- En cas de besoin manuel, se connecter au serveur de test avec un compte administrateur et supprimer uniquement la base dédiée `rh_c2me_test` :

```sql
DROP DATABASE IF EXISTS rh_c2me_test;
CREATE DATABASE rh_c2me_test
  CHARACTER SET utf8mb4
  COLLATE utf8mb4_unicode_ci;
```

Puis recréer les droits de l’utilisateur de test si nécessaire (section 2) et réexécuter `php tests/Support/SqlIntegration/authorize.php` avec le jeton du shell avant tout test. **Ne jamais exécuter ces commandes sur une base de production ou sur la base locale `rh_c2me`.**

- En CI, l’isolation est assurée par le conteneur de service propre à chaque job ; aucun état n’est partagé entre les combinaisons PHP/moteur. Le job exécute explicitement `authorize.php` avec son jeton propre avant le préflight et les suites.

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

### 10.1 Étape E : résultats locaux, correction du défaut de concurrence et limites

- **Redis et Mailpit réels** : les validations locales utilisent Redis 8.10.3 (`rc246-redis-e-validation`, port 36379) et Mailpit v1.32.0 (`rc246-mailpit-e-validation`, SMTP 33125/HTTP 33126). Les scénarios E-01 à E-40 vérifient publication/consommation Redis réelle, réservations, doublons absorbés, redémarrage et indisponibilité Redis, mutex scheduler, queue retardée/saturée, SMTP réel, classification 4xx/5xx/incertain, fencing, références fournisseur, rotation de clés et incidents combinés. E-17 et E-18 comptent les messages réellement acceptés par Mailpit (relais effectif pour E-17, acceptation réelle avant arrêt du worker pour E-18) et vérifient l’absence de renvoi automatique.
- **Charge STANDARD** : les cibles 100/4, 500/8 et 1000/16 workers sont exécutées avec le canal e-mail réel vers Mailpit, un doublon de job intentionnel absorbé et une sonde de récupération après perte de job. Les quatre combinaisons PHP 8.4.29/8.5.14 × MySQL 8.4.13/MariaDB 11.4.14 ont exécuté les trois cibles avec succès : 100/100, 500/500 et 1000/1000 distributions réussies, 100/500/1000 messages acceptés par Mailpit, aucun retry, aucune distribution `uncertain`, aucun rejet SMTP et 3 cibles de récupération réussies par combinaison. Les mesures locales observées sont les suivantes (le JSON `E-LOAD-*` du log de validation contient toutes les métriques détaillées) :

| Moteur / PHP | Travail | Demandes | Workers | Durée bout-en-bout | Débit (dem./s) | Jobs consommés | Doublons absorbés | Acceptés Mailpit |
|---|---|---:|---:|---:|---:|---:|---:|---:|
| MySQL 8.4.13 / PHP 8.4.29 | E-LOAD-100 | 100 | 4 | 4,44 s | 22,52 | 101 | 1 | 100 |
| MySQL 8.4.13 / PHP 8.4.29 | E-LOAD-500 | 500 | 8 | 14,47 s | 34,56 | 501 | 1 | 500 |
| MySQL 8.4.13 / PHP 8.4.29 | E-LOAD-1000 | 1 000 | 16 | 25,44 s | 39,32 | 1 001 | 1 | 1 000 |
| MySQL 8.4.13 / PHP 8.5.14 | E-LOAD-100 | 100 | 4 | 4,34 s | 23,03 | 101 | 1 | 100 |
| MySQL 8.4.13 / PHP 8.5.14 | E-LOAD-500 | 500 | 8 | 15,40 s | 32,47 | 501 | 1 | 500 |
| MySQL 8.4.13 / PHP 8.5.14 | E-LOAD-1000 | 1 000 | 16 | 27,37 s | 36,53 | 1 001 | 1 | 1 000 |
| MariaDB 11.4.14 / PHP 8.4.29 | E-LOAD-100 | 100 | 4 | 4,04 s | 24,72 | 101 | 1 | 100 |
| MariaDB 11.4.14 / PHP 8.4.29 | E-LOAD-500 | 500 | 8 | 13,12 s | 38,12 | 501 | 1 | 500 |
| MariaDB 11.4.14 / PHP 8.4.29 | E-LOAD-1000 | 1 000 | 16 | 23,84 s | 41,95 | 1 001 | 1 | 1 000 |
| MariaDB 11.4.14 / PHP 8.5.14 | E-LOAD-100 | 100 | 4 | 4,29 s | 23,31 | 101 | 1 | 100 |
| MariaDB 11.4.14 / PHP 8.5.14 | E-LOAD-500 | 500 | 8 | 12,29 s | 40,69 | 501 | 1 | 500 |
| MariaDB 11.4.14 / PHP 8.5.14 | E-LOAD-1000 | 1 000 | 16 | 23,62 s | 42,33 | 1 001 | 1 | 1 000 |

  Les valeurs de mémoire et de finalisation sont dans les rapports `E-LOAD-*` : pics workers observés entre 58,7 et 60,8 Mo par processus, selon la version PHP, et temps moyen de finalisation SQL entre 2,7 et 10,6 ms par distribution selon moteur/PHP. La validation initiale sur le serveur MySQL existant 8.4.11 (Docker Desktop Windows, binlog actif) a montré de très longs temps de dispatch (plusieurs minutes pour 1 000 demandes) ; la matrice finale a donc utilisé le conteneur MySQL 8.4.13 temporaire isolé sur le port 33306 décrit ci-dessus. Ces mesures sont fonctionnelles et locales, pas un benchmark de production.
- **Limite de rétention Mailpit** : Mailpit peut limiter le nombre de messages conservés (`--max`, 500 par défaut). Les tests de charge comptent les messages acceptés via le delta `RuntimeStats.SMTPAccepted` et vérifient `SMTPRejected = 0` ainsi que l’unicité des références fournisseur en SQL ; `retained_messages` peut donc être inférieur au nombre accepté sans indiquer une perte d’envoi. En local, le conteneur temporaire est démarré avec `--max 5000` pour inspection ; en CI, la valeur par défaut reste compatible avec les assertions.
- **Fencing et SMTP** : le fencing SQL empêche une finalisation obsolète mais ne peut pas annuler un message déjà accepté par un serveur SMTP externe ; ce point est démontré par E-19 et ne doit pas être présenté comme une suppression d’effet externe. De même, un arrêt de worker après acceptation produit un état `uncertain` protégé contre le renvoi automatique (E-18, E-35, E-36).
- **Défaut de concurrence historique et correction** : les scénarios E-07 (24 demandes internes, 4 workers Redis réels), E-10 (16 demandes internes, 4 workers) et parfois E-04 (2 workers internes) reproduisaient historiquement de façon non déterministe des deadlocks InnoDB `40001`/`1213` sur `INSERT INTO notifications`, suivis de distributions `uncertain` sans notification native ni reprise. Les observations historiques locales incluaient, sur MySQL 8.4.11/8.4.13 et MariaDB 11.4.14, E-04 `1 succeeded / 1 uncertain` (1 deadlock), E-07 de `15/9` à `23/1` (`succeeded/uncertain`, 1 à 9 deadlocks), et E-10 de `7/9` à `16/0` selon l’ordonnancement ; des réexécutions ponctuelles de E-07/E-10 pouvaient donc passer, sans que le défaut disparaisse. La cause était le `SELECT ... FOR UPDATE` préalable sur une notification inexistante, créant des verrous de gap sur `notifications.PRIMARY` sous `REPEATABLE READ`. La correction ciblée du commit `9a30a670e63af07accbcca2e6ebab0414c0d3add` remplace ce verrouillage par une insertion directe dans un savepoint, une identification stricte de la collision sur la clé primaire attendue et une relecture courante `sharedLock()` après rollback du savepoint. Les erreurs SQL autres qu’une collision PK attendue (deadlock, timeout, perte de connexion, index unique différent) ne sont jamais récupérées comme idempotence. Les détails, preuves SQL et limites figurent au chapitre 28.6 de [`docs/notifications.md`](notifications.md).
- **Validation finale de la correction** : sur MySQL 8.4.13 et MariaDB 11.4.14, avec PHP 8.4.29 et PHP 8.5.14, E-04 produit 2 distributions, 2 tentatives, 2 notifications, 0 `uncertain` et 0 deadlock ; E-07 produit 24 distributions, 24 tentatives, 24 notifications, 0 `uncertain`, 0 deadlock et 0 job échoué ; E-10 produit 16 distributions, 16 tentatives, 16 notifications, 0 `uncertain` et 0 deadlock. Les trois scénarios ont été répétés cinq fois par combinaison PHP/moteur (60 exécutions réussies) et la suite complète `SqlInfrastructure` a été exécutée sur les deux moteurs et les deux versions PHP. Les tests ciblés `InternalChannelTransactionTest` vérifient en outre sur les deux moteurs le maintien des verrous distribution/tentative après rollback du savepoint, la relecture courante malgré un snapshot `REPEATABLE READ` antérieur, le refus d’une collision divergente et la non-récupération des deadlocks, timeouts, pertes de connexion et autres violations uniques. Ces validations locales ne remplacent pas une exécution GitHub Actions poussée.
- **CI** : le workflow n’a pas été poussé depuis ce poste ; les résultats GitHub Actions réels restent à consulter après une exécution autorisée. Les commandes locales documentées ci-dessus sont exécutables avec les conteneurs temporaires décrits et les configurations PHP fournies.
