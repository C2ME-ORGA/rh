# RH C2ME

Application de gestion des ressources humaines construite comme un **monolithe modulaire Laravel**. Le dépôt fournit aujourd'hui le socle technique et l'architecture modulaire ; **aucune fonctionnalité métier n'est encore implémentée**.

## État du projet

- Socle Laravel 13, Filament 5 et Livewire 4 opérationnel.
- Dix domaines métier créés avec leurs répertoires de base (`Actions/`, `Services/`, `Models/`, `Policies/`) et leurs providers vides.
- Découverte automatique des providers, composants Filament, migrations par domaine et listeners.
- Contrôles d'architecture et de dépendances inter-domaines couverts par les tests.
- Installation validée depuis un clone GitHub neuf sous Laravel Herd (voir « Validation de l'installation ») ; **58 tests réussis, 242 assertions** (SQLite en mémoire) et contrôle Pint global réussi.
- Workflow GitHub Actions `.github/workflows/ci.yml` opérationnel et réussi sur le commit `600a4b1fdd1618f44bb6ee06f5652ada74345449`.

Les conventions d'architecture et les règles de développement sont détaillées dans :

- [`AGENTS.md`](AGENTS.md) — consignes de développement pour les agents et les développeurs ;
- [`docs/architecture.md`](docs/architecture.md) — architecture modulaire, mécanismes de découverte, communication inter-domaines et limites actuelles ;
- [`docs/deployment-staging.md`](docs/deployment-staging.md) — pipeline de déploiement staging GitHub Actions (RC-35) ;
- [`docs/audit.md`](docs/audit.md) — socle Audit, alertes et contrôles post-déploiement (RC-244) ;
- [`docs/audit-backup.md`](docs/audit-backup.md) — sauvegarde chiffrée OVHcloud S3, vérification et restauration isolée (RC-244 lot 5) ;
- [`docs/sql-integration-tests.md`](docs/sql-integration-tests.md) — tests d’intégration SQL réels MySQL 8.4 et MariaDB 11.4 (RC-246 LOT 3 sous-lot 5 étape B).

## Périmètre fonctionnel

RH C2ME vise à regrouper les besoins de gestion RH autour de dix domaines :

`Employees`, `Contracts`, `SocialRules`, `Planning`, `Sites`, `TimeTracking`, `Leave`, `Travel`, `PayrollPreparation` et `Documents`.

À ce stade, les domaines existent uniquement comme structure de répertoires et providers vides. Les responsabilités fonctionnelles détaillées ne sont pas encore spécifiées dans le dépôt et ne doivent pas être déduites de la seule présence des répertoires.

## Stack technique

Versions verrouillées constatées dans `composer.lock` et `package-lock.json` lors de la rédaction (décembre 2026) :

| Composant | Version / contrainte | Remarque |
|---|---|---|
| PHP | contrainte Composer `^8.3` | PHP 8.5.13 constaté localement |
| Laravel | 13.48.0 | `laravel/framework` |
| Filament | 5.12.7 | panneau d'administration `admin` |
| Livewire | 4.4.13 | installé avec Filament ; aucun composant applicatif propre |
| Composer | 2.11.4 constaté localement | |
| MySQL | 8.4 | conteneur existant local, hors dépôt |
| MariaDB | connexion `mariadb` définie dans `config/database.php` | cible de production, non testée localement |
| Redis | conteneur existant local, hors dépôt | cache et files d'attente |
| Node.js | 24 déclaré dans `.nvmrc` | Node v24.22.2 constaté localement |
| npm | 11.19.1 constaté localement | `package-lock.json` en lockfile v3 |
| Vite | 7.3.8 | `laravel-vite-plugin` 2.1.0 |
| Tailwind CSS | 4.3.5 | plugin `@tailwindcss/vite` 4.3.5 |
| PHPUnit | 12.5.50 | tests automatisés |
| Laravel Pint | 1.33.0 | formatage PHP |
| Laravel Pail | 1.3.0 | suivi des logs |
| Laravel Tinker | 3.2.0 | console interactive |

Extensions PHP constatées sur le poste de référence : `pdo_mysql`, `pdo_sqlite`, `redis`, `openssl`, `mbstring`, `fileinfo`, `curl`, `zip`.

## Prérequis

- **Laravel Herd** : environnement local officiel du projet. Le site local est servi par Herd à l'adresse `https://rh.test`.
- PHP compatible `^8.3` (PHP 8.5 constaté localement) avec les extensions nécessaires à Laravel, MySQL (`pdo_mysql`), SQLite (`pdo_sqlite`) et Redis (`redis` pour le client `phpredis`).
- Composer.
- Node.js 24 (se référer à `.nvmrc`) et npm.
- Un conteneur **MySQL 8.4** existant avec la base et l'utilisateur attendus par `.env.example`. Le dépôt ne fournit aucun fichier Docker ou Compose et ne crée ni ne modifie ces conteneurs.
- Un conteneur **Redis** existant accessible sur `127.0.0.1:6379`.
- Mailpit figure dans l'environnement local, mais **aucune configuration Mailpit n'est validée dans le dépôt** : `.env.example` conserve `MAIL_MAILER=log`.

> **Validation de l'installation** : une installation complète a été réalisée avec succès depuis un clone GitHub neuf, sous Laravel Herd, avec **PHP 8.5.13**, **Composer 2.11.4** et **Node 24.22.2** : **142 packages Composer**, **87 packages npm**, compilation Vite réussie, initialisation Laravel réussie, **58 tests réussis (242 assertions)** et **Pint : 80 fichiers validés**. Cette validation ne couvre ni les migrations MySQL, ni le fonctionnement réel de Redis, ni un déploiement.

## Installation sous Laravel Herd

1. Récupérer le dépôt `https://github.com/C2ME-ORGA/rh.git` dans le répertoire de travail.
2. Déclarer ou vérifier le site dans Herd de manière à ce qu'il réponde à l'adresse `https://rh.test`. Cette URL correspond à `APP_URL=https://rh.test` dans le `.env` local constaté et dans `.env.example`.
3. Créer le fichier `.env` à partir du modèle et l'adapter à l'environnement local (voir ci-dessous). Ne jamais committer `.env` ni recopier de secrets dans la documentation, les tests ou `.env.example`.
4. Installer les dépendances et compiler le frontend (voir « Installation des dépendances »).
5. Préparer la base MySQL et exécuter les migrations manuellement si l'environnement le requiert (voir « Base de données et migrations »).
6. Ouvrir `https://rh.test`. **Ne pas lancer `php artisan serve`** : Herd sert déjà l'application.

Le panneau Filament `admin` est configuré sur le chemin `/admin` avec page de connexion. Il est protégé par l'authentification Filament ; aucun compte utilisateur n'est créé automatiquement.

## Configuration de `.env`

Le modèle `.env.example` cible l'environnement local suivant, sans secret :

| Variable | Valeur du modèle | Rôle |
|---|---|---|
| `APP_NAME` | `"RH C2ME"` | nom affiché |
| `APP_ENV` | `local` | environnement |
| `APP_KEY` | vide | à générer |
| `APP_DEBUG` | `true` | débogage local |
| `APP_URL` | `https://rh.test` | URL du site Herd |
| `APP_LOCALE` | `fr` | locale principale |
| `APP_FALLBACK_LOCALE` | `fr` | locale de secours |
| `APP_FAKER_LOCALE` | `en_US` | locale Faker (valeur conservée du modèle Laravel) |
| `APP_TIMEZONE` | `Europe/Paris` | lue par `config/app.php` (fallback `Europe/Paris`) |
| `DB_CONNECTION` | `mysql` | connexion MySQL locale |
| `DB_HOST` | `127.0.0.1` | hôte MySQL |
| `DB_PORT` | `3306` | port MySQL |
| `DB_DATABASE` | `rh_c2me` | nom de la base |
| `DB_USERNAME` | `rh_c2me` | utilisateur MySQL attendu |
| `DB_PASSWORD` | vide | mot de passe à fournir localement si nécessaire |
| `SESSION_DRIVER` | `database` | sessions en base de données |
| `FILESYSTEM_DISK` | `local` | disque privé par défaut (`storage/app/private`) |
| `CACHE_STORE` | `redis` | cache Redis |
| `QUEUE_CONNECTION` | `redis` | file d'attente Redis |
| `REDIS_CLIENT` | `phpredis` | client Redis |
| `REDIS_HOST` | `127.0.0.1` | hôte Redis |
| `REDIS_PASSWORD` | `null` | mot de passe Redis du modèle |
| `REDIS_PORT` | `6379` | port Redis |

Autres blocs conservés dans `.env.example` : journalisation (`LOG_*`), options de session (`SESSION_LIFETIME`, `SESSION_ENCRYPT`, `SESSION_PATH`, `SESSION_DOMAIN`), `BROADCAST_CONNECTION=log`, `MEMCACHED_HOST`, `AWS_*`, `VITE_APP_NAME` et le bloc mail (`MAIL_MAILER=log`, `MAIL_HOST=127.0.0.1`, `MAIL_PORT=2525`, etc.). En mode `log`, aucun envoi SMTP n'est effectué ; Mailpit n'est pas configuré ni validé.

Points d'attention :

- La base `rh_c2me` et l'utilisateur `rh_c2me` avec le mot de passe choisi doivent exister dans le conteneur MySQL existant. Leur existence n'est pas vérifiée par l'installation sur clone neuf et n'est pas créée par les scripts du dépôt.
- Le `.env` local peut contenir des valeurs d'identifiants différentes de `.env.example` (par exemple un autre utilisateur MySQL). Les valeurs réelles restent locales et ne doivent pas être documentées.
- `APP_TIMEZONE` est effective depuis la modification de `config/app.php` (`env('APP_TIMEZONE', 'Europe/Paris')`).

## Installation des dépendances

### Option automatisée : `composer setup`

Le script `setup` de `composer.json` enchaîne :

1. `composer install` ;
2. création de `.env` à partir de `.env.example` s'il est absent ;
3. génération de `APP_KEY` **uniquement si `APP_KEY=` est vide** dans `.env` ;
4. `npm ci` (installation reproductible depuis `package-lock.json`, sans modifier les locks) ;
5. `npm run build`.

Il **n'exécute aucune migration**, ne démarre aucun serveur et ne suppose pas de base SQLite. Il ne crée ni base ni utilisateur MySQL.

> **Validation** : ce script a été exécuté avec succès sur un clone GitHub neuf sous Laravel Herd (PHP 8.5.13, Composer 2.11.4, Node 24.22.2) : 142 packages Composer, 87 packages npm, build Vite réussi, 58 tests / 242 assertions et 80 fichiers validés par Pint. Cette validation ne couvre ni les migrations MySQL, ni le fonctionnement réel de Redis, ni le déploiement.

### Option manuelle équivalente

```powershell
composer install
Copy-Item .env.example .env   # uniquement si .env n'existe pas encore
php artisan key:generate      # uniquement si APP_KEY est vide dans .env
npm ci
npm.cmd run build
```

En local, `php artisan key:generate` réécrit `APP_KEY` sans demander de confirmation (la confirmation n'intervient qu'en production). Ne le lancer que lorsque `APP_KEY` est vide ou lorsque la rotation de clé est volontaire.

## Base de données et migrations

- Une base MySQL/MariaDB commune est utilisée ; chaque domaine possédera ses propres tables, migrations et modèles.
- **Aucune migration n'est lancée automatiquement par `composer setup`.**
- Après avoir vérifié que la base cible est préparée et que les migrations sont souhaitées, les migrations s'exécutent manuellement et explicitement avec `php artisan migrate`. Ne jamais lancer cette commande sur une base non préparée.
- Ne jamais utiliser `migrate:fresh`, `db:wipe` ou toute commande destructive sur la base locale.
- Le dépôt contient actuellement trois migrations centrales uniquement : `users` / `password_reset_tokens` / `sessions`, `cache` / `cache_locks`, et `jobs` / `job_batches` / `failed_jobs`. Aucun domaine ne possède encore de répertoire `Database/Migrations`.
- Les tests automatisés utilisent une base SQLite `:memory:` isolée et ne nécessitent ni MySQL ni Redis.
- Les hooks Laravel par défaut `post-root-package-install` et `post-create-project-cmd` restent présents dans `composer.json` ; ils concernent `composer create-project`, pas `composer setup`. `post-create-project-cmd` conserve un comportement SQLite/migration qui ne fait pas partie du parcours d'installation RH C2ME.

## Frontend

- Les sources sont dans `resources/css/app.css` et `resources/js/app.js` (point d'entrée `resources/js/bootstrap.js`).
- `npm ci` installe les dépendances à partir de `package-lock.json` sans le modifier.
- `npm.cmd run build` compile les assets de production avec Vite (commande utilisée sous Windows ; `npm run build` sous un shell compatible).
- `npm.cmd run dev` démarre le serveur de développement Vite avec rafraîchissement.
- Node 24 est déclaré dans `.nvmrc` ; il n'est activé automatiquement que si un gestionnaire de versions Node compatible est utilisé. Sinon, Node 24 doit être présent dans l'environnement.
- `package.json` ne déclare pas de champ `engines`.

## Lancement de l'application et des workers

Sous Herd, le serveur HTTP est fourni par Herd à l'adresse `https://rh.test`. Aucun `php artisan serve` n'est nécessaire.

Le script `composer dev` lance en parallèle, via `concurrently`, sans serveur HTTP :

- `php artisan queue:listen --tries=1 --timeout=0` — worker de file d'attente (Redis avec `.env.example`) ;
- `php artisan pail --timeout=0` — suivi des logs ;
- `npm run dev` — Vite.

```powershell
composer dev
```

Le script `composer dev` n'a pas été exécuté intégralement à ce jour. Les équivalents manuels, dans des terminaux séparés, sont :

```powershell
php artisan queue:listen --tries=1 --timeout=0
php artisan pail --timeout=0
npm.cmd run dev
```

Le worker de file d'attente suppose un accès à Redis fonctionnel. L'application web avec `SESSION_DRIVER=database` suppose une base MySQL accessible et migrée.

## Tests et qualité

```powershell
php artisan test
composer test
```

`composer test` exécute `php artisan config:clear --ansi` puis `php artisan test`.

- `phpunit.xml` force pour la suite : `APP_ENV=testing`, `DB_CONNECTION=sqlite`, `DB_DATABASE=:memory:`, `DB_URL` vide, `CACHE_STORE=array`, `QUEUE_CONNECTION=sync`, `SESSION_DRIVER=array`, `MAIL_MAILER=array`, `BROADCAST_CONNECTION=null`.
- La suite SQLite ne doit jamais pointer vers MySQL ou Redis locaux. Les tests d’intégration SQL réels utilisent exclusivement les configurations dédiées `phpunit.mysql.xml` et `phpunit.mariadb.xml`, la base isolée `rh_c2me_test` et un serveur MySQL 8.4 ou MariaDB 11.4 dédié ; voir [`docs/sql-integration-tests.md`](docs/sql-integration-tests.md) pour les commandes et les prérequis.
- Les tests couvrent notamment les providers de domaine, les découvertes Filament et migrations, la découverte des listeners, les événements après commit, les DTO, les contrats et les dépendances inter-domaines.
- Résultats vérifiés lors de l'installation sur clone neuf et dans la CI : **58 tests réussis, 242 assertions** (SQLite en mémoire).

Formatage avec Laravel Pint :

```powershell
vendor\bin\pint
vendor\bin\pint --test
```

Le contrôle global `vendor\bin\pint --test` passe désormais sur l'ensemble du projet (**80 fichiers validés** lors de l'installation sur clone neuf). Les deux fichiers précédemment signalés (`app/Providers/AppServiceProvider.php` et `tests/Feature/DomainProvidersTest.php`) ont été corrigés. Pour cibler des fichiers modifiés : `vendor\bin\pint <fichiers>`.

### Intégration continue (GitHub Actions)

Le workflow `.github/workflows/ci.yml` est déclenché sur `push` et `pull_request` vers `develop`, `main` et `production`. Il conserve le job `quality` sur SQLite pour PHP 8.4/8.5 (Composer, npm/Node 24, build Vite, Pint, PHPStan/Larastan et `composer test`) et ajoute le job `sql-integration` sur la matrice PHP 8.4/8.5 × MySQL 8.4/MariaDB 11.4 avec services SQL isolés, préflight moteur/version et tests d’intégration dédiés. Il ne réalise aucun déploiement et ne valide pas Redis, SMTP ou les services externes. Voir [`docs/sql-integration-tests.md`](docs/sql-integration-tests.md).

### Déploiement staging (GitHub Actions)

Le workflow `.github/workflows/deploy-staging.yml` déploie `main` vers l'environnement staging `rh-staging.c2me.fr` sur `push` et via `workflow_dispatch` déclenché depuis `main` uniquement. Il construit l'archive de release, la transmet par SSH au serveur via les commandes `upload`, `prepare` puis `activate` du dispatcher existant, sans migration ni modification de `.env` et sans déploiement production. La documentation complète, les secrets GitHub à configurer et les limites sont dans [`docs/deployment-staging.md`](docs/deployment-staging.md). Aucun déploiement staging réel n'a encore été validé.

## Stockage

- **Stockage privé local par défaut** : le disque `local` pointe vers `storage/app/private` (`FILESYSTEM_DISK=local`). Il est prévu pour les futurs documents RH confidentiels ; aucun système de gestion documentaire ni contrôle d'accès aux documents n'est encore implémenté.
- **Stockage public** : le disque `public` pointe vers `storage/app/public` (URL basée sur `APP_URL` + `/storage`) et est réservé aux fichiers explicitement destinés à être accessibles publiquement. Le lien symbolique `public/storage` vers `storage/app/public` est déclaré dans `config/filesystems.php` et se crée avec `php artisan storage:link`. Dans l'état local vérifié, ce lien n'est pas encore présent.
- **S3 facultatif** : le disque `s3` est disponible techniquement via les variables `AWS_*`, mais il n'est pas activé ni configuré dans l'environnement de développement actuel et n'est pas requis pour le démarrage local.

## Production MariaDB (principes)

Aucun déploiement de production n'a été réalisé ou validé. Le socle prévoit :

- la connexion `mariadb` dans `config/database.php`, utilisant les mêmes variables `DB_*` que MySQL ; positionner `DB_CONNECTION=mariadb` et les identifiants réels hors dépôt ;
- `APP_ENV=production`, `APP_DEBUG=false`, une `APP_URL` HTTPS réelle et une `APP_KEY` secrète ;
- des identifiants MySQL/MariaDB, Redis et mail réels fournis uniquement par l'environnement ou un gestionnaire de secrets ;
- une configuration de mail adaptée au besoin réel (le modèle local reste sur `MAIL_MAILER=log`) ;
- des migrations exécutées manuellement et de façon contrôlée après sauvegarde et vérification de la cible ;
- des workers de file d'attente et un cache de configuration/événements/routes/vues (`php artisan optimize`) adaptés à l'hébergement, sans procédure de déploiement validée à ce jour.

## Commandes utiles

| Commande | Usage |
|---|---|
| `php artisan about` | résumé de l'environnement Laravel |
| `php artisan route:list` | inventaire des routes (dont `/up` et `/admin`) |
| `php artisan migrate:status --no-ansi` | état des migrations sur la base configurée, lecture seule |
| `php artisan event:list` | événements et listeners enregistrés |
| `php artisan storage:link` | création du lien public, si nécessaire |
| `composer run-script --list` | liste des scripts Composer |
| `composer validate --no-check-publish` | validation de `composer.json` |
| `vendor\bin\pint --test` | contrôle du formatage |
| `npm.cmd run build` | build Vite de production |
| `npm.cmd run dev` | serveur de développement Vite |
| `composer dev` | Vite + worker de queue + Pail, sans serveur HTTP |

## Limites connues

- Aucune fonctionnalité métier n'est implémentée ; les dix domaines sont des squelettes.
- Aucunes autres informations n'est prioritaires.
- Aucun contrat, DTO, événement, listener, composant Filament par domaine ou migration de domaine réel n'existe encore ; les conventions sont couvertes via fixtures de test.
- Les services partagés (`Authentication`, `Authorization`, `Audit`, `Storage`, `Notifications`, `Support`) ne sont pas développés ; `app/Shared` ne contient qu'un répertoire `Tests` vide.
- `composer setup` a été validé sur clone neuf sous Herd ; `composer dev` n'a pas été exécuté intégralement. Les migrations MySQL, le fonctionnement réel de Redis et le déploiement n'ont pas été validés par cette installation.
- Mailpit n'est pas configuré ni vérifié (`MAIL_MAILER=log` dans `.env.example`) ; le lien `public/storage` n'est pas présent dans l'état local vérifié.
- PHPStan et Larastan ne sont pas installés ni configurés (périmètre RC-15 / RC-35) ; l'analyse statique avancée reste à réaliser.

Pour le détail des mécanismes et des limites, voir [`docs/architecture.md`](docs/architecture.md).
