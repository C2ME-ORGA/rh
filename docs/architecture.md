# Architecture de RH C2ME

Documentation de référence de l'architecture modulaire de RH C2ME. Pour installer et exploiter le projet, voir [`README.md`](../README.md). Pour les règles de développement, voir [`AGENTS.md`](../AGENTS.md).

> **État général** : le socle Laravel, les mécanismes d'architecture et les services partagés `Authentication`, `Authorization` et `Audit` sont opérationnels et testés ; `Storage` dispose de son moteur de stockage privé et de sa persistance SQL (RC-247 LOT 2) sans autorisations métier, audit ni antivirus intégrés. Le domaine `Employees` porte des fonctionnalités métier documentées dans [`docs/employees.md`](employees.md) ; les neuf autres domaines restent des squelettes de répertoires et de providers vides. La présence d'un domaine ou d'un répertoire ne signifie pas que tout son métier est fonctionnel.

## 1. Vision architecturale

RH C2ME est un **monolithe modulaire** :

- une seule application Laravel 13 (`laravel/framework` 13.48.0), un seul déploiement, une seule base MySQL/MariaDB commune ;
- dix **domaines métier** autonomes sous `app/Domains/`, chacun propriétaire de ses données et de sa logique ;
- un espace de **services partagés** sous `app/Shared/`, sans dépendance vers les domaines ;
- des échanges inter-domaines uniquement par **contrats publics** (`Contracts`), **DTO** (`Data`) et **événements métier** (`Events`) ;
- des **contrôles d'architecture automatisés** qui encodent la carte des dépendances autorisées, l'isolation de `Shared`, les conventions de contrats et de DTO, et l'absence de cycles.

Les mécanismes techniques de découverte sont centralisés dans `app/Providers/` et `app/Support/` ; ils ne constituent pas des services métier partagés.

## 2. Les dix domaines et leurs responsabilités

Les domaines validés sont :

| Domaine | Responsabilité attendue (libellé générique) | Dépendances autorisées | État actuel |
|---|---|---|---|
| `Employees` | Collaborateurs | aucune | Implémenté (voir [`docs/employees.md`](employees.md)) |
| `Contracts` | Contrats | `Employees`, `SocialRules` | Squelette |
| `SocialRules` | Règles sociales | aucune | Squelette |
| `Planning` | Planification | `Employees`, `Leave`, `Sites` | Squelette |
| `Sites` | Sites | `Employees` | Squelette |
| `TimeTracking` | Suivi du temps | `Employees`, `Sites`, `SocialRules` | Squelette |
| `Leave` | Congés et absences | `Employees`, `Contracts`, `SocialRules` | Squelette |
| `Travel` | Déplacements | `Employees`, `Contracts`, `Sites`, `SocialRules`, `TimeTracking` | Squelette |
| `PayrollPreparation` | Préparation de la paie | `Contracts`, `SocialRules`, `TimeTracking`, `Leave`, `Travel` | Squelette |
| `Documents` | Documents | `Employees` | Squelette |

**Précision importante** : les responsabilités détaillées de chaque domaine sont définies par les tickets métier et leurs documentations dédiées ; les libellés génériques ci-dessus ne constituent pas une spécification fonctionnelle complète.

Le domaine `Employees` contient les composants métier livrés et documentés dans [`docs/employees.md`](employees.md) (actions, DTO, events, modèles internes, policies, services, Filament, migrations). Les neuf autres domaines conservent la structure minimale : répertoires vides `Actions/`, `Models/`, `Policies/` et `Services/` (chacun avec un `.gitkeep`) et provider `Providers/<Domaine>ServiceProvider.php` vide.

## 3. Graphe des dépendances autorisées

La carte de référence est définie dans `tests/Support/Architecture/ArchitectureRules.php` (`DOMAIN_DEPENDENCIES`). Elle est **acyclique** et doit le rester.

```mermaid
graph TD
    Employees
    SocialRules

    Contracts --> Employees
    Contracts --> SocialRules

    Sites --> Employees

    TimeTracking --> Employees
    TimeTracking --> Sites
    TimeTracking --> SocialRules

    Leave --> Employees
    Leave --> Contracts
    Leave --> SocialRules

    Planning --> Employees
    Planning --> Leave
    Planning --> Sites

    Travel --> Employees
    Travel --> Contracts
    Travel --> Sites
    Travel --> SocialRules
    Travel --> TimeTracking

    PayrollPreparation --> Contracts
    PayrollPreparation --> SocialRules
    PayrollPreparation --> TimeTracking
    PayrollPreparation --> Leave
    PayrollPreparation --> Travel

    Documents --> Employees
```

Règles associées :

- Toute flèche absente du graphe est une **dépendance interdite**.
- **Aucun cycle** n'est autorisé, direct ou indirect.
- `Shared` ne doit référencer **aucun** domaine (`App\Domains\*`).
- Les seuls namespaces publics d'un domaine référençables par un autre domaine sont `Contracts`, `Data` et `Events`.
- Les références vers `Models` ou tout autre namespace interne d'un autre domaine sont interdites.

Le graphe représente les dépendances **autorisées**. Les domaines réels n'ont aujourd'hui aucune référence inter-domaine : les tests vérifient donc que la carte est valide et acyclique, et que les domaines réels ne contiennent aucune référence interdite ou non publique.

## 4. Structure interne d'un domaine

### État actuel

`app/Domains/Employees/` utilise les sous-répertoires métier `Actions/`, `Data/`, `Database/Migrations/`, `Enums/`, `Events/`, `Exceptions/`, `Filament/`, `Models/`, `Policies/`, `Providers/` et `Services/`. Les neuf autres domaines conservent la structure minimale squelettique :

```text
app/Domains/<Domaine>/
├── Actions/
│   └── .gitkeep
├── Models/
│   └── .gitkeep
├── Policies/
│   └── .gitkeep
├── Providers/
│   └── <Domaine>ServiceProvider.php   (register() et boot() vides)
└── Services/
    └── .gitkeep
```

### Emplacements conventionnels

| Emplacement | Rôle conventionnel | État |
|---|---|---|
| `Actions/` | Actions métier du domaine | Utilisé par `Employees` ; vide ailleurs |
| `Services/` | Implémentations de services métier internes | Utilisé par `Employees` ; vide ailleurs |
| `Models/` | Modèles Eloquent du domaine et tables associées | Utilisé par `Employees` ; vide ailleurs |
| `Policies/` | Policies d'autorisation du domaine | Utilisé par `Employees` ; vide ailleurs |
| `Providers/` | Provider du domaine, découvert automatiquement | Présent dans les dix domaines |
| `Contracts/` | Interfaces publiques `*Query` et `*Service` | Non créé dans les domaines |
| `Data/` | DTO immuables `*Data` | Utilisé par `Employees` |
| `Events/` | Événements métier immuables | Utilisé par `Employees` |
| `Listeners/` | Listeners consommateurs découverts nativement | Non créé dans les domaines ; listener transverse dans `app/Listeners` |
| `Filament/{Resources,Pages,Widgets}/` | Composants Filament du domaine découverts automatiquement | Utilisé par `Employees` |
| `Database/Migrations/` | Migrations propres au domaine découvertes automatiquement | Utilisé par `Employees` |

## 5. Autoload Composer

`composer.json` déclare les mappings PSR-4 suivants :

| Namespace | Chemin |
|---|---|
| `App\` | `app/` |
| `App\Domains\` | `app/Domains/` |
| `App\Shared\` | `app/Shared/` |
| `Database\Factories\` | `database/factories/` |
| `Database\Seeders\` | `database/seeders/` |
| `Tests\` (autoload-dev) | `tests/` |

Les classes de domaine doivent respecter strictement PSR-4 : `App\Domains\<Domaine>\<SousNamespace>\<Classe>` correspond à `app/Domains/<Domaine>/<SousNamespace>/<Classe>.php`. Les tests d'architecture vérifient cette cohérence pour les contrats et les DTO.

## 6. Mécanismes de découverte automatique

### 6.1 Découverte des Domain Service Providers

- **Emplacement** : `app/Providers/AppServiceProvider.php`, enregistré dans `bootstrap/providers.php`.
- **Fonctionnement** : dans `register()`, si `app/Domains` existe, le provider parcourt chaque répertoire de domaine, puis chaque fichier `.php` directement dans son sous-répertoire `Providers/`. Pour chaque fichier, il construit le nom de classe `App\Domains\<Domaine>\Providers\<NomFichier>` et appelle `$this->app->register($providerClass)` si `class_exists()` est vrai.
- **Conventions** : un provider de domaine par domaine dans `Providers/` ; aucune liste manuelle dans `bootstrap/providers.php` ; ne pas modifier ce mécanisme sans ticket dédié.
- **Limites** : seuls les fichiers `.php` situés directement dans `Providers/` sont découverts (pas de récursion dans des sous-répertoires) ; le nom de fichier doit correspondre au nom de classe ; l'ordre de parcours dépend du système de fichiers.
- **État vérifié** : les dix `<Domaine>ServiceProvider.php` existent, étendent `Illuminate\Support\ServiceProvider` et sont enregistrés une seule fois. L'ancien provider `App\Domains\Employees\Tests\EmployeesServiceProvider` est supprimé et son absence est testée.
- **Vérification** : `php artisan test --filter=DomainProvidersTest`.

### 6.2 Découverte des composants Filament par domaine

- **Emplacements** : `app/Providers/Filament/AdminPanelProvider.php`, `app/Providers/Filament/EmployeePanelProvider.php` et `app/Support/Filament/DomainComponentDiscovery.php`.
- **Fonctionnement** : `AdminPanelProvider::panel()` configure le panneau Administration (`admin`, `/admin`, `PanelDefaults`, Dashboard, widgets et resources explicites, puis `DomainComponentDiscovery::discover($panel)`). `EmployeePanelProvider::panel()` configure le panneau Salarié (`employee`, `/employee`) avec `PanelDefaults` et des pages/widgets explicites, sans découverte automatique des composants Filament de domaine. `DomainComponentDiscovery::discover(Panel $panel, ?string $domainsPath = null, string $namespacePrefix = 'App\\Domains')` parcourt les répertoires de domaines et, pour chaque type `Resources`, `Pages`, `Widgets` :
  - vérifie l'existence du répertoire `<Domaine>/Filament/<Type>` (sinon l'ignore) ;
  - normalise et déduplique les chemins ;
  - ignore un répertoire déjà enregistré dans le panneau ;
  - appelle `discoverResources()`, `discoverPages()` ou `discoverWidgets()` avec `in: <répertoire>` et `for: App\Domains\<Domaine>\Filament\<Type>`.
- **Conventions** : composants de domaine rangés dans `<Domaine>/Filament/{Resources,Pages,Widgets}` avec le namespace `App\Domains\<Domaine>\Filament\<Type>`. Les découvertes se font **sans wildcard** et uniquement sur des répertoires existants. Les composants globaux du panneau restent déclarés dans les providers de panneau.
- **Limites** : seuls ces trois types de répertoires sont découverts et uniquement dans le panneau Administration ; les pages du portail Salarié comme `EmployeeProfile` restent déclarées explicitement dans `EmployeePanelProvider`. Les paramètres `domainsPath` et `namespacePrefix` servent aussi aux fixtures de test.
- **Vérification** : `php artisan test --filter=DomainComponentDiscoveryTest` et `FilamentPanelAccessTest`.

### 6.3 Découverte des migrations par domaine

- **Emplacements** : `app/Support/Migrations/DomainMigrationDiscovery.php`, `app/Providers/DomainMigrationServiceProvider.php` (enregistré dans `bootstrap/providers.php`).
- **Fonctionnement** : `DomainMigrationDiscovery::paths(string $domainsPath)` parcourt les répertoires de domaines et retourne les chemins réels des répertoires existants `<Domaine>/Database/Migrations`, normalisés, dédupliqués et triés (`sort` avec `SORT_STRING`). `DomainMigrationServiceProvider::register()` transmet ces chemins à `$this->loadMigrationsFrom($paths)` lorsqu'ils ne sont pas vides.
- **Conventions** : migrations propres à un domaine dans `<Domaine>/Database/Migrations` ; les migrations centrales restent dans `database/migrations/` et demeurent chargées normalement par Laravel. La liste des domaines n'est pas codée en dur dans la découverte.
- **Limites** : à ce jour seul `Employees` possède un répertoire `Database/Migrations` découvert par ce mécanisme ; les migrations centrales `database/migrations/` restent chargées par Laravel (utilisateurs, cache, jobs, `activity_log`, tables Authorization et colonne `users.role_id`).
- **Vérification** : `php artisan test --filter=DomainMigration` (couvre `DomainMigrationDiscoveryTest` et `DomainMigrationServiceProviderTest`). Les tests d'exécution utilisent exclusivement une connexion SQLite `:memory:` isolée et des répertoires de fixtures (`tests/Fixtures/MigrationDomains`).

### 6.4 Découverte native des listeners

- **Emplacement** : `bootstrap/app.php`.
- **Fonctionnement** : la configuration `->withEvents(discover: [app_path('Listeners'), str_replace('\\', '/', app_path('Domains')).'/*/Listeners'])` utilise la découverte native Laravel (`Illuminate\Foundation\Events\DiscoverEvents`) sur `app/Listeners` et sur chaque répertoire `Listeners` des domaines. Aucun provider d'événements applicatif dédié n'est défini.
- **Conventions** : les listeners consommateurs vivent dans le domaine consommateur, sous `Listeners/`, et réagissent aux événements métier publiés ; les événements métier doivent être immuables et implémenter `Illuminate\Contracts\Events\ShouldDispatchAfterCommit` (la fixture de référence `SampleDomainEvent` est `final readonly`).
- **État actuel** : `app/Listeners/AuditAuthenticationListener.php` est découvert nativement et journalise les événements d’authentification via les contrats publics Audit. Aucun domaine ne possède encore de répertoire `Listeners/`.
- **Limites** : le comportement de découverte et de traitement après commit est vérifié via `tests/Fixtures/Architecture/{Events,Listeners}`. Le listener de fixture expose une méthode `handle(SampleDomainEvent $event)`.
- **Vérification** : `php artisan test --filter=EventDiscoveryTest` et les tests Audit/Authentication. Les tests vérifient les chemins configurés, la découverte d'un listener de fixture, son enregistrement unique, l'immuabilité de l'événement, et le fait qu'un événement est traité après un commit SQLite et pas après un rollback.

## 7. Communication inter-domaines

### Conventions validées (à appliquer aux futurs développements)

| Élément | Convention | État réel |
|---|---|---|
| Consultation | Interface publique `Contracts/*Query` | Contrats partagés publics dans `app/Shared/*/Contracts` ; aucun contrat de domaine |
| Opérations métier | Interface publique `Contracts/*Service` | Contrats partagés publics (`AuditLogger`, `AuditTransactionManager`, `AuthorizationService`, `PermissionRegistrar`) ; aucun contrat de domaine |
| DTO | Classe `Data/*Data`, `final readonly` | DTO réels dans `app/Shared/{Audit,Authentication,Authorization}/Data` et `Employees/Data` |
| Événements | `Events/*` immuables, `ShouldDispatchAfterCommit` | Événements réels dans `Employees/Events` |
| Listeners | `Listeners/*` dans le domaine consommateur | Listener transverse `app/Listeners/AuditAuthenticationListener.php` ; aucun listener de domaine |

Précisions :

- Les interfaces `Contracts` doivent être des interfaces autoloadables PSR-4, nommées avec le suffixe `Query` ou `Service`, ne pas dépendre d'Eloquent et ne pas référencer de modèle métier (`\Models\...`).
- Les DTO `Data` doivent être `final`, `readonly`, avec toutes les propriétés readonly, nommés avec le suffixe `Data`, sans dépendance à Eloquent ni référence à un modèle métier (y compris dans les types de propriétés).
- Les événements doivent être immuables et publiés après validation transactionnelle via `ShouldDispatchAfterCommit` ; les listeners vivent chez le consommateur et sont découverts nativement par Laravel.
- Un domaine ne peut référencer un autre domaine que par ses namespaces publics `Contracts`, `Data` et `Events`, et uniquement si la dépendance figure dans la carte autorisée.
- Les implémentations concrètes (`Queries`, `Services`, `Actions`, `Models`, etc.) restent internes au domaine propriétaire.

### Limites de l'état actuel

- Le domaine `Employees` possède des DTO et événements réels ; aucun répertoire `Contracts/` ou `Listeners/` n'existe dans les domaines.
- Les tests prouvent les conventions sur des fixtures (`tests/Fixtures/Architecture/SampleDomain`, `Events`, `Listeners`, `Violations`) et contrôlent aussi les répertoires réels `Contracts/` et `Data/` lorsqu'ils existent (`ContractsConventionTest`, `DtoConventionTest`).
- Il n'existe pas encore de test scannant automatiquement toutes les classes `Events/*` réelles : les événements `Employees` sont couverts par leurs tests fonctionnels et la fixture de référence par réflexion. Les futurs développements devront respecter la convention et ajouter les tests adaptés.

## 8. Propriété des données

- **Une base MySQL/MariaDB commune** pour toute l'application (MySQL 8.4 en local via le conteneur existant, MariaDB en production).
- **Chaque domaine possède ses tables, migrations et modèles** : les migrations d'un domaine sont placées dans `<Domaine>/Database/Migrations` et découvrables automatiquement ; les modèles dans `<Domaine>/Models`.
- **Pas de relations Eloquent directes entre modèles de domaines différents** et pas d'accès à un modèle d'un autre domaine.
- Les références inter-domaines se font par **identifiants et contrats publics**.
- **Les contraintes SQL entre domaines ne sont pas imposées à ce stade** (pas de clés étrangères inter-domaines exigées).
- Les migrations sont organisées par domaine ; le mécanisme de découverte ne modifie pas le fonctionnement des migrations centrales.

**État actuel des données** : les migrations centrales Laravel créent les tables techniques (`users`, `password_reset_tokens`, `sessions`, `cache`, `cache_locks`, `jobs`, `job_batches`, `failed_jobs`) ainsi que `activity_log` (Audit), `roles`, `permissions`, `role_permissions` et `users.role_id` (Authorization). Le domaine `Employees` porte ses propres migrations et tables (`employees`, `employee_bank_details`, `employee_number_sequences`). `App\Models\User` reste le modèle Laravel d'authentification, partagé avec Authorization et Audit ; ce n'est pas un modèle de domaine. Aucune migration n'a été exécutée sur MySQL ou MariaDB pendant les missions d'architecture/documentation décrites ici.

**Environnements** : Laravel Herd est l'environnement local officiel. En développement, MySQL 8.4 et Redis sont fournis par les conteneurs existants hors dépôt ; les tests utilisent SQLite en mémoire et MariaDB est la cible de production. Mailpit n'est pas configuré et `.env.example` conserve `MAIL_MAILER=log`.

### Disques de stockage

La configuration `config/filesystems.php` définit trois disques :

| Disque | Pilote et racine | Visibilité / URL | Usage prévu |
|---|---|---|---|
| `local` (défaut) | `local` — `storage/app/private` | Privé | Stockage privé par défaut ; prévu pour les futurs documents RH confidentiels |
| `public` | `local` — `storage/app/public` | Publique — `APP_URL` + `/storage` | Réservé aux fichiers explicitement destinés à être accessibles publiquement |
| `s3` | `s3` — variables `AWS_*` | — | Disponible techniquement, non activé ni configuré dans l'environnement de développement actuel |

- `local` est le disque par défaut : `FILESYSTEM_DISK=local` dans `.env.example` et valeur par défaut de `config/filesystems.php`. Son répertoire physique est `storage/app/private`. Il constitue le stockage privé utilisé par `StorageService` pour les documents RH confidentiels.
- Le disque `public` a pour répertoire physique `storage/app/public` ; son URL est construite à partir de `APP_URL` suivi de `/storage`. Il est réservé aux fichiers explicitement destinés à être accessibles publiquement.
- Le lien symbolique `public/storage` vers `storage/app/public` est déclaré dans `links` de `config/filesystems.php` et se crée avec `php artisan storage:link`.
- Le disque `s3` est disponible techniquement dans la configuration (pilote S3 et variables `AWS_*`), mais son utilisation n'est pas activée ni configurée dans l'environnement de développement actuel : les identifiants et le bucket ne sont pas renseignés dans `.env.example`. Il est facultatif et non requis pour le démarrage local.

**Configuration technique et état actuel** : ces trois disques sont définis dans la configuration Laravel et les répertoires `storage/app/private` et `storage/app/public` existent. Le service `app/Shared/Storage` implémente depuis RC-247 LOT 2 son contrat public sur le disque privé `local` avec persistance SQL des documents et versions, numérotation, suppression logique, intégrité réelle et compensation SQL/filesystem (voir [`docs/storage.md`](storage.md)). Le disque `public` reste interdit pour les documents ; aucun système de gestion documentaire métier, aucune autorisation d'accès, aucune intégration Audit, aucun antivirus réel, aucune purge physique et aucune restauration ne sont implémentés dans ce lot. Le disque `public` étant exposé via `/storage`, aucun document confidentiel ne doit y être placé.

## 9. Interfaces Filament et Livewire

### Filament

- Deux panneaux Filament sont configurés : Administration (`admin`, `/admin`) dans `app/Providers/Filament/AdminPanelProvider.php` et Salarié (`employee`, `/employee`) dans `app/Providers/Filament/EmployeePanelProvider.php`.
- Les deux panneaux partagent `App\Support\Filament\PanelDefaults` : thème C2ME, pile de middlewares standard (`DisableBladeIconComponents`, `EncryptCookies`, `AddQueuedCookiesToResponse`, `StartSession`, `ShareErrorsFromSession`, `PreventRequestForgery`, `AuthenticateSession`, `SubstituteBindings`, `DispatchServingFilamentEvent`), middleware d'authentification `Authenticate`, page de connexion `AuditLogin` et pages de récupération de mot de passe partagées.
- Le panneau Administration enregistre explicitement les resources Authorization et Audit, puis découvre les composants `Filament/{Resources,Pages,Widgets}` des domaines via `DomainComponentDiscovery` (section 6.2). Le panneau Salarié déclare explicitement ses pages et widgets (dont `EmployeeProfile`).
- L'accès aux panneaux repose sur `User::canAccessPanel()`, `PanelAccess` et le contrat public `AuthorizationService::hasRole()`. L'isolation des panneaux, le thème et les resources sont détaillés dans [`docs/filament.md`](filament.md), [`docs/authorization.md`](authorization.md), [`docs/audit.md`](audit.md) et [`docs/authentication.md`](authentication.md).

### Livewire

- `livewire/livewire` 4.4 est installé (Filament s'appuie sur Livewire).
- Les pages et composants applicatifs Filament/Auth sont des composants Livewire fournis par Filament ou étendus dans `app/Support/Filament` ; le projet ne définit pas de répertoire `app/Livewire` ni de mécanisme de découverte Livewire propre.
- Aucune convention d'organisation de composants Livewire personnalisés hors Filament n'est validée à ce jour ; toute organisation future devra être décidée et documentée dans un ticket dédié.

## 10. Services partagés

Services partagés présents sous `app/Shared/` :

| Service partagé | État | Documentation |
|---|---|---|
| `Authentication` | Implémenté (RC-245) : contrat public minimal `IdentityReader`/`IdentityData`, identité technique en lecture seule, intégration des sessions et de la récupération de mot de passe natives Laravel/Filament | [`docs/authentication.md`](authentication.md) |
| `Authorization` | Implémenté (RC-243) : rôles, permissions, registre, synchronisation, `AuthorizationService`, Gate, Policies, administration Filament et audits d’attribution | [`docs/authorization.md`](authorization.md) |
| `Audit` | Implémenté (RC-244) : `AuditLogger`, `AuditEventData`, journal `activity_log` immuable, transactions, alertes, sauvegarde/restauration, consultation Filament et producteurs métier | [`docs/audit.md`](audit.md), [`docs/audit-backup.md`](audit-backup.md) |
| `Storage` | Moteur privé et persistance SQL implémentés (RC-247 LOT 2 : disque local privé, versionnement, suppression logique, intégrité, compensation SQL/filesystem) ; autorisations, Audit, antivirus et purge hors périmètre | [`docs/storage.md`](storage.md) |
| `Notifications` | Non implémenté | — |
| `Support` | Non implémenté | — |

**État actuel** : `app/Shared` contient les services `Audit`, `Authentication`, `Authorization` et `Storage`, enregistrés dans `bootstrap/providers.php` ; le mapping PSR-4 `App\Shared\` existe dans `composer.json`. Les services partagés peuvent consommer les contrats publics des autres services partagés sans jamais référencer `App\Domains\*` ; `Authentication` n'a aucune dépendance vers `Audit` ou `Authorization` et ces derniers ne dépendent pas d'`Authentication`, ce qui exclut tout cycle impliquant Authentication. Les échanges préexistants `Audit` ↔ `Authorization` passent exclusivement par leurs contrats/enums publics (`AuthorizationService`/`SystemRole` pour les policies et notifications Audit, contrats Audit pour les producteurs Authorization) et restent hors du périmètre de modification RC-245.

Règle impérative : `Shared` ne doit référencer aucun domaine (`App\Domains\*`). Les classes techniques `App\Support\Filament\DomainComponentDiscovery`, `App\Support\Migrations\DomainMigrationDiscovery` et les pages Filament d'orchestration `app/Support/Filament/Auth` sont distinctes des services partagés de `app/Shared` ; elles ne contiennent aucune règle métier ni règle de permissions.

## 11. Tests et garde-fous d'architecture

### Configuration

- `phpunit.xml` définit deux suites : `Unit` (`tests/Unit`) et `Feature` (`tests/Feature`) exécutées avec Pest 5 sur SQLite `:memory:`.
- Variables forcées : `APP_ENV=testing`, `APP_MAINTENANCE_DRIVER=file`, `BCRYPT_ROUNDS=4`, `BROADCAST_CONNECTION=null`, `CACHE_STORE=array`, `DB_CONNECTION=sqlite`, `DB_DATABASE=:memory:`, `DB_URL` vide, `MAIL_MAILER=array`, `QUEUE_CONNECTION=sync`, `SESSION_DRIVER=array`, `AUDIT_ALERT_DEDUP_STORE=array`, `AUDIT_ALERT_MAILER=array`.
- `tests/TestCase.php` étend `Illuminate\Foundation\Testing\TestCase`.
- Contrôles locaux/CI : `composer test` / `php artisan test --do-not-cache-result`, `vendor/bin/pint --test`, `composer analyse` (PHPStan/Larastan), `composer validate --no-check-publish`, `npm run build`, `git diff --check`. Les nombres de tests et fichiers évoluent : ne pas les figer dans cette documentation.

### Intégration continue (GitHub Actions)

- **Workflow** : `.github/workflows/ci.yml` (nom `CI`), job `quality` sur `ubuntu-latest` avec matrice **PHP 8.4 et PHP 8.5**, permissions `contents: read`.
- **Déclencheurs** : `push` et `pull_request` vers `develop`, `main` et `production`.
- **Étapes exécutées** :
  1. checkout du dépôt ;
  2. installation de PHP 8.4/8.5 avec les extensions `mbstring`, `xml`, `curl`, `zip`, `intl`, `bcmath`, `pdo_sqlite` et `sqlite3` ;
  3. vérification des versions PHP et Composer ;
  4. `composer install --no-interaction --prefer-dist --no-progress` depuis `composer.lock` ;
  5. copie de `.env.example` vers `.env` et génération d'une clé applicative de test ;
  6. `composer validate --no-check-publish` ;
  7. installation de **Node.js 24** avec cache npm, `npm ci`, puis `npm run build` ;
  8. `vendor/bin/pint --test` ;
  9. `composer analyse` (PHPStan/Larastan) ;
  10. `composer test` sur SQLite `:memory:`.
- **Variables et services** : le workflow ne fournit aucun secret réel ; `phpunit.xml` force SQLite `:memory:`, cache `array`, queue `sync`, session `array`, mail `array` et stockage de déduplication Audit `array`. Aucun service MySQL, Redis ou Docker n'est démarré.
- **Déploiement** : la CI ne réalise aucun déploiement ; le déploiement staging est porté par `.github/workflows/deploy-staging.yml` (voir [`docs/deployment-staging.md`](deployment-staging.md)), sans déploiement production automatisé.

### Support d'architecture

| Fichier | Rôle |
|---|---|
| `tests/Support/Architecture/ArchitectureRules.php` | Carte `DOMAIN_DEPENDENCIES`, namespaces publics `Contracts`/`Data`/`Events`, helpers `isAllowed`, `assertAllowed`, `isPublicNamespace` |
| `tests/Support/Architecture/PhpReferenceExtractor.php` | Extraction statique par tokens PHP des références (imports et noms qualifiés) vers un préfixe de namespace ; ignore les déclarations de namespace |
| `tests/Support/Architecture/DomainDependencyAnalyzer.php` | Construction des arêtes inter-domaines, détection des arêtes interdites, des références non publiques et des références à `Models` |
| `tests/Support/Architecture/DependencyGraph.php` | Détection déterministe de tous les cycles simples et message `Cycle de dépendances détecté : ...` |

### Tests existants

| Test | Ce qui est couvert |
|---|---|
| `tests/Feature/DomainProvidersTest.php` | Présence des 10 providers, héritage de `ServiceProvider`, enregistrement unique, absence de l'ancien provider `Employees\Tests` |
| `tests/Feature/Filament/DomainComponentDiscoveryTest.php` | Découverte Resources/Pages/Widgets multi-domaines, domaine sans Filament, domaine Pages seul, déduplication, namespaces, panneau `admin` réel |
| `tests/Feature/Migrations/DomainMigrationDiscoveryTest.php` | Découverte d'un ou plusieurs domaines, absence de répertoire, racine absente, déduplication, normalisation `realpath`, tri, absence de liste codée en dur |
| `tests/Feature/Migrations/DomainMigrationServiceProviderTest.php` | Provider enregistré une fois, aucun chemin sans migrations de domaine, chemins de fixtures, déduplication, `migrate:status` et `migrate` sur SQLite `:memory:` |
| `tests/Feature/Architecture/DomainDependenciesTest.php` | Les 10 domaines correspondent à la carte, carte acyclique, aucune arête interdite, aucun cycle réel, références publiques uniquement, aucun modèle externe, détection de violations sur fixtures, messages d'erreur |
| `tests/Feature/Architecture/CircularDependencyDetectionTest.php` | Absence de cycle, cycles directs/indirects, messages déterministes, tri, rejet d'une dépendance interdite |
| `tests/Feature/Architecture/ContractsConventionTest.php` | Contrats réels (`Contracts/` si présents) et fixtures : nom `Query`/`Service`, interface, PSR-4, sans Eloquent ni modèle ; résolution par le conteneur sur fixtures |
| `tests/Feature/Architecture/DtoConventionTest.php` | DTO réels (`Data/` si présents) et fixtures : suffixe `Data`, `final`, `readonly`, propriétés readonly, sans Eloquent ni modèle (y compris types) ; détection sur fixtures violantes |
| `tests/Feature/Architecture/SharedIsolationTest.php` | `app/Shared` ne référence aucun domaine ; détection sur fixture violante |
| `tests/Feature/Architecture/EventDiscoveryTest.php` | Chemins de découverte configurés, sécurité sans listener réel, découverte de fixture, enregistrement unique, événement immuable `ShouldDispatchAfterCommit`, traitement après commit et non après rollback sur SQLite `:memory:` |
| `tests/Feature/ExampleTest.php`, `tests/Unit/ExampleTest.php` | Tests de base du squelette Laravel |

### Fixtures

- `tests/Fixtures/Architecture/` : `FixtureDomains/{Alpha,Beta}` (contrat public et modèle), `SampleDomain/{Contracts,Data,Queries,Services}` (contrats, DTO et implémentations valides), `Events/SampleDomainEvent.php`, `Listeners/SampleDomainEventListener.php`, `SharedFixture/{CompliantShared,ViolatingShared}.php`, `Violations/{Contracts/InvalidContract,Data/MutableData}.php`, `Support/SampleEventRecorder.php`.
- `tests/Fixtures/FilamentDomains/` : domaines `Alpha`, `Beta`, `PagesOnly`, `NoFilament`.
- `tests/Fixtures/MigrationDomains/` : `Single/OnlyDomain`, `Multiple/{DomainA,DomainB,NoMigrations}` avec migrations de fixtures.
- Namespace des fixtures : `Tests\Fixtures\...` via l'autoload-dev `Tests\` → `tests/`.

### Limites des contrôles

- L'analyse des dépendances est **statique** (tokens PHP) : elle ne voit ni les noms de classes construits dynamiquement, ni les chaînes, ni la réflexion, ni les résolutions par le conteneur, ni les accès SQL directs.
- Les tests de conventions `Contracts` et `Data` s'appliquent aux répertoires présents et aux fixtures ; les contrôles d'isolation spécifiques (`AuditIsolationTest`, `AuthenticationIsolationTest`, `AuthenticationPasswordRecoveryArchitectureTest`, `AuthorizationWriteProtectionTest`, `BootstrapTechnicalAdminIsolationTest`) complètent la règle générale `SharedIsolationTest`.
- L'immuabilité et `ShouldDispatchAfterCommit` sont vérifiés sur la fixture d'événement de référence et les événements métier `Employees` sont couverts par leurs tests ; aucun scanner générique de toutes les classes `Events/*` n'est encore présent.
- `SharedIsolationTest` vérifie les références de `app/Shared` vers `App\Domains` ; les contrôles d'isolation vérifient en plus les frontières Authentication/Audit/Authorization et l'absence de cycle impliquant Authentication.
- PHPStan/Larastan est installé et configuré (`composer analyse`) ; Laravel Pint reste l'outil de formatage (`vendor/bin/pint --test`).
- **La CI ne teste ni MySQL, ni Redis, ni MariaDB, ni SMTP/S3 réel** : elle s'exécute sur SQLite en mémoire avec cache/session/mail/queue de test. Les tests d'intégration réels (concurrence SQL, drivers de session de production, livraison SMTP, workers, stockage S3, déploiement) restent à valider dans des environnements isolés autorisés.
- Les limites des tests d'architecture et de leurs fixtures décrites ci-dessus restent inchangées.

## 12. Limites actuelles et éléments non encore implémentés

- **Métier** : le domaine `Employees` est fonctionnel dans son périmètre documenté (`docs/employees.md`). Les neuf autres domaines restent des squelettes sans logique métier, sans contrat public dédié ni composant Filament propre.
- **Services partagés** : `Authentication`, `Authorization` et `Audit` sont implémentés et documentés dans leurs fichiers dédiés ; `Storage` implémente son moteur privé et sa persistance SQL (RC-247 LOT 2, voir [`docs/storage.md`](storage.md)), avec suppression logique et sans purge physique, restauration, antivirus réel, autorisations métier ni intégration Audit ; `Notifications` et `Support` restent non implémentés dans cette documentation.
- **Base de données** : les migrations centrales couvrent le socle Laravel, `activity_log`, les tables Authorization et `users.role_id` ; `Employees` possède ses migrations et tables métier. La validation des migrations, verrous et transactions sur MySQL/MariaDB réels reste à conduire dans un environnement isolé autorisé ; aucune migration n'est exécutée par les tests sur une base locale ou distante.
- **Exploitation** : les validations locales et CI s'appuient sur SQLite `:memory:`, les drivers `array`/`sync` et des transports simulés ; elles ne couvrent ni MySQL/MariaDB, ni Redis réel, ni SMTP, ni S3/OVHcloud, ni workers en conditions réelles. `composer dev` et Mailpit ne sont pas validés dans cette documentation.
- **Stockage** : la configuration des disques `local`, `public` et `s3` existe (voir section 8) et `StorageService` est implémenté par `PrivateDocumentStorageService` sur le disque privé `local` avec les tables `storage_documents` et `storage_document_versions` (RC-247 LOT 2, voir [`docs/storage.md`](storage.md)). La suppression logique conserve fichiers et historique ; il n'existe ni purge physique, ni restauration, ni antivirus réel, ni API HTTP, ni autorisations métier, ni intégration Audit. `public/storage` n'est pas lié dans l'état local vérifié (création via `php artisan storage:link`).
- **Déploiement** : le workflow de déploiement staging `.github/workflows/deploy-staging.yml` est défini (voir [`docs/deployment-staging.md`](deployment-staging.md)), mais aucun déploiement production n'est automatisé et les recettes réelles restent à documenter par les tickets d'exploitation.
- **Qualité** : Laravel Pint (`vendor/bin/pint --test`), PHPStan/Larastan (`composer analyse`), Pest (`composer test`), `composer validate --no-check-publish` et `npm run build` constituent les contrôles de référence ; les résultats détaillés sont à vérifier à la révision courante et dans la CI, sans figer de compteurs dans ce document.
- **Interfaces** : les deux panneaux Filament Administration et Salarié sont opérationnels avec leurs pages, resources et widgets documentés dans `docs/filament.md`, `docs/authentication.md`, `docs/authorization.md`, `docs/employees.md` et `docs/audit.md` ; aucune convention Livewire personnalisée hors Filament n'est définie.
- **Découvertes** : les providers, composants Filament de domaine et migrations de domaine `Employees` sont découverts ; les listeners natifs couvrent `app/Listeners/AuditAuthenticationListener.php`. Les composants de domaine et listeners futurs devront respecter les mécanismes décrits en section 6.
