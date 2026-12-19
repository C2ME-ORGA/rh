# AGENTS.md — Consignes de développement RH C2ME

Ce document s'adresse aux agents de développement et aux développeurs qui interviennent sur RH C2ME. Il complète [`README.md`](README.md) pour l'exploitation et [`docs/architecture.md`](docs/architecture.md) pour le détail de l'architecture.

## 1. Périmètre et gouvernance Jira

- **Travailler uniquement dans le périmètre du ticket Jira** (RC-14, RC-34 ou ticket métier explicitement autorisé). Ne pas anticiper les tickets suivants ni ajouter de fonctionnalité métier non demandée.
- **Interdiction de modifier des fonctionnalités ou des fichiers hors ticket.** Toute correction annexe découverte pendant une mission doit être signalée, pas appliquée sans autorisation.
- Ne pas modifier Jira ni GitHub sans consigne explicite.
- Ne pas initialiser de dépôt Git, créer de branche, committer, pousser ou modifier des remotes sans demande explicite.
- Ne pas modifier les mécanismes de découverte (providers, Filament, migrations, listeners) sans ticket dédié et sans validation explicite.
- Ne pas modifier les dépendances, contraintes PHP, `composer.lock`, `package-lock.json` ni les configurations d'environnement, Docker ou base de données sans autorisation explicite.
- En cas de doute sur le périmètre ou une décision d'architecture, s'arrêter et demander une validation.

## 2. Règles de sécurité et d'environnement

- **Ne jamais afficher, demander ou committer de secrets** (mots de passe, clés, tokens, contenus sensibles de `.env`). Ne pas recopier de valeurs du `.env` local dans `.env.example`, la documentation, les tests ou les fixtures.
- **Laravel Herd est l'environnement local officiel** (`https://rh.test`). Ne pas lancer `php artisan serve` sous Herd.
- En local, MySQL 8.4 et Redis sont fournis par les conteneurs existants, hors dépôt. Ne pas créer, modifier ou arrêter de conteneur Docker sans autorisation.
- **SQLite est réservé aux tests automatisés** (base `:memory:` isolée). MariaDB est la cible de production.
- Mailpit n'est pas configuré ; `.env.example` conserve `MAIL_MAILER=log`.
- `composer setup` a été validé sur clone GitHub neuf sous Laravel Herd (PHP 8.5.13, Composer 2.11.4, Node 24.22.2) : 142 packages Composer, 87 packages npm, build Vite et initialisation Laravel réussis, 58 tests / 242 assertions et 80 fichiers validés par Pint. Cette validation ne couvre ni les migrations MySQL, ni le fonctionnement réel de Redis, ni le déploiement.
- Ne jamais faire pointer la suite de tests ou une commande de test vers MySQL ou Redis locaux.
- Ne pas exécuter de migration sur la base locale sans autorisation explicite du ticket. **Ne jamais exécuter `migrate:fresh`, `db:wipe` ou toute commande destructive** sur la base locale.
- `composer setup` ne doit pas contenir de migration automatique et ne doit supposer aucune base SQLite préparée.

## 3. État actuel : opérationnel vs conventions futures

Distinguer systématiquement ce qui existe de ce qui est seulement prévu.

| Élément | Statut |
|---|---|
| Dix domaines avec `Actions/`, `Services/`, `Models/`, `Policies/` (`.gitkeep`) et `Providers/<Domaine>ServiceProvider.php` vide | **Opérationnel (squelette)** — aucun code métier |
| Découverte automatique des providers de domaine | **Opérationnel et testé** |
| Découverte des composants Filament par domaine | **Opérationnel et testé** — aucun composant de domaine réel |
| Découverte des migrations par domaine | **Opérationnel et testé** — aucun répertoire de migrations de domaine réel |
| Découverte native des listeners | **Opérationnelle et testée** — aucun listener réel |
| Tests d'architecture et de dépendances | **Opérationnels** — règles statiques et fixtures |
| `composer setup` | **Validé sur clone GitHub neuf sous Laravel Herd** (PHP 8.5.13, Composer 2.11.4, Node 24.22.2) — 142 packages Composer, 87 packages npm, build Vite, 58 tests / 242 assertions, Pint : 80 fichiers validés ; ne valide ni MySQL, ni Redis, ni le déploiement |
| `composer dev` | Script en place — **non exécuté intégralement** |
| Formatage Laravel Pint (`vendor/bin/pint --test`) | **Opérationnel** — passe sur l'ensemble du projet ; les deux fichiers précédemment signalés sont corrigés |
| Workflow GitHub Actions `.github/workflows/ci.yml` | **Opérationnel et réussi** sur le commit `600a4b1fdd1618f44bb6ee06f5652ada74345449` — PHP 8.4, Node 24, Composer/npm, build Vite, Pint, PHPUnit sur SQLite en mémoire ; aucun déploiement, ni MySQL, ni Redis, ni MariaDB |
| Analyse statique PHPStan / Larastan | **Non installée ni configurée** — relève du périmètre RC-15 / RC-35 |
| Contrats `Contracts/*Query` et `Contracts/*Service`, DTO `Data/*Data`, événements `Events/*`, listeners `Listeners/*` | **Convention validée, aucune implémentation réelle** |
| Composants Filament de domaine `Filament/{Resources,Pages,Widgets}` | **Convention outillée, aucun répertoire réel** |
| Migrations par domaine `Database/Migrations` | **Convention outillée, aucun répertoire réel** |
| Services partagés `app/Shared/{Authentication,Authorization,Audit,Storage,Notifications,Support}` | **Non implémentés** (`app/Shared` ne contient qu'un répertoire `Tests` vide) |

## 4. Architecture en monolithe modulaire

RH C2ME est un monolithe modulaire : une application Laravel unique, organisée en domaines métier autonomes et en services partagés. Les échanges entre domaines passent par des contrats publics et des événements, jamais par des accès internes.

### Responsabilités des domaines

Les responsabilités fonctionnelles détaillées ne sont pas encore spécifiées dans le dépôt. Les libellés de référence sont dans [`docs/architecture.md`](docs/architecture.md) ; ils restent génériques. Un développement doit rester dans le domaine et le périmètre du ticket concerné, sans empiéter sur les données ou la logique d'un autre domaine.

### Dépendances autorisées

Carte de référence (identique à `tests/Support/Architecture/ArchitectureRules.php`) :

| Domaine | Dépendances métier autorisées |
|---|---|
| `Employees` | aucune |
| `Contracts` | `Employees`, `SocialRules` |
| `SocialRules` | aucune |
| `Planning` | `Employees`, `Leave`, `Sites` |
| `Sites` | `Employees` |
| `TimeTracking` | `Employees`, `Sites`, `SocialRules` |
| `Leave` | `Employees`, `Contracts`, `SocialRules` |
| `Travel` | `Employees`, `Contracts`, `Sites`, `SocialRules`, `TimeTracking` |
| `PayrollPreparation` | `Contracts`, `SocialRules`, `TimeTracking`, `Leave`, `Travel` |
| `Documents` | `Employees` |

Règles impératives :

- Toute dépendance non listée est interdite.
- **Les dépendances circulaires sont interdites** ; le graphe doit rester acyclique.
- **`app/Shared` ne doit dépendre d'aucun domaine métier** (`App\Domains\*`).
- Les domaines ne doivent jamais accéder directement aux `Models`, `Actions` ou `Services` internes d'un autre domaine, ni plus généralement à ses namespaces internes (`Policies`, implémentations de `Queries`, `Providers`, etc.).
- Les seuls namespaces publics inter-domaines sont : **`Contracts`**, **`Data`** et **`Events`**.
- Aucune relation Eloquent directe entre modèles de domaines différents.

## 5. Communication inter-domaines (conventions à appliquer)

Ces conventions sont validées pour les futurs développements ; **aucun contrat, DTO, événement ou listener métier réel n'existe aujourd'hui**. Les tests les vérifient sur des fixtures et, lorsqu'ils existent, sur les répertoires réels.

- **Consultation** : interface publique `Contracts/*Query` (nom suffixé `Query`), sans dépendance à Eloquent ni référence à un modèle métier.
- **Opérations métier** : interface publique `Contracts/*Service` (nom suffixé `Service`), sans dépendance à Eloquent ni référence à un modèle métier. Les implémentations vivent dans le domaine propriétaire.
- **DTO** : classes `Data/*Data`, **`final readonly`**, suffixées `Data`, sans dépendance à Eloquent ni référence à un modèle métier ; toutes les propriétés sont readonly.
- **Événements métier** : `Events/*`, immuables (`final readonly` dans la fixture de référence), implémentant `Illuminate\Contracts\Events\ShouldDispatchAfterCommit` afin d'être publiés après validation transactionnelle.
- **Listeners** : placés chez le domaine consommateur dans `Listeners/`. La découverte Laravel couvre `app/Listeners` et `app/Domains/*/Listeners`.
- Les références inter-domaines se font par identifiants et contrats publics. Les noms de classes publiques respectent le PSR-4 et le namespace du domaine (`App\Domains\<Domaine>\Contracts\...`, `...\Data\...`, `...\Events\...`).
- Ne pas créer de dossier ou de classe « pour anticiper » hors ticket métier. Si un ticket demande une communication inter-domaines, utiliser ces conventions et ajouter les tests correspondants.

## 6. Organisation interne d'un domaine

Structure actuelle de chaque domaine :

```text
app/Domains/<Domaine>/
├── Actions/.gitkeep
├── Models/.gitkeep
├── Policies/.gitkeep
├── Providers/<Domaine>ServiceProvider.php
└── Services/.gitkeep
```

Emplacements prévus par les conventions (à créer uniquement lorsqu'un ticket les nécessite) :

- `Contracts/` : interfaces publiques `*Query` et `*Service` ;
- `Data/` : DTO `*Data` ;
- `Events/` : événements métier ;
- `Listeners/` : listeners du domaine consommateur ;
- `Filament/Resources/`, `Filament/Pages/`, `Filament/Widgets/` : composants Filament du domaine ;
- `Database/Migrations/` : migrations propres au domaine.

Ne pas déplacer les providers hors de `Providers/` ni modifier le mécanisme de découverte. Ne pas ajouter un provider de domaine dans `bootstrap/providers.php` : il est découvert automatiquement depuis `AppServiceProvider`.

## 7. Mécanismes opérationnels à respecter

- **Providers** : `AppServiceProvider::register()` découvre les fichiers PHP directement dans chaque `app/Domains/*/Providers/` et enregistre `App\Domains\<Domaine>\Providers\<NomFichier>` si la classe existe. Le nom du fichier doit correspondre au nom de la classe.
- **Filament** : `AdminPanelProvider` configure le panneau `admin` puis appelle `DomainComponentDiscovery`, qui enregistre sans wildcard les seuls répertoires existants `Filament/Resources`, `Filament/Pages`, `Filament/Widgets` avec le namespace `App\Domains\<Domaine>\Filament\<Type>`. Ne pas ajouter de chemins globaux `app/Filament/*`.
- **Migrations** : `DomainMigrationDiscovery` détecte les répertoires `<Domaine>/Database/Migrations` existants (chemins normalisés, dédupliqués, triés) et `DomainMigrationServiceProvider`, inscrit dans `bootstrap/providers.php`, les transmet à `loadMigrationsFrom()`. Les migrations centrales `database/migrations/` restent inchangées.
- **Listeners** : `bootstrap/app.php` configure `withEvents(discover: [app_path('Listeners'), app_path('Domains').'/*/Listeners'])`. Utiliser la découverte native ; ne pas créer de liste manuelle d'événements/listeners.
- **Autoload** : `composer.json` mappe `App\` vers `app/`, `App\Domains\` vers `app/Domains/`, `App\Shared\` vers `app/Shared/` et `Tests\` vers `tests/` (autoload-dev). Respecter strictement PSR-4.

## 8. Règles de tests

- Framework : PHPUnit 12, suites `Unit` (`tests/Unit`) et `Feature` (`tests/Feature`).
- **Toute la suite s'exécute sur SQLite `:memory:`** via `phpunit.xml` (cache `array`, queue `sync`, session `array`, mail `array`). Ne pas modifier ces réglages pour pointer vers la base locale.
- Toute nouvelle fonctionnalité ou correction doit être couverte par des tests ; ne pas livrer de test en échec. Ne pas supprimer ou affaiblir un test d'architecture existant pour faire passer du code.
- Respecter les conventions de nommage existantes (`test_*`), placer les fixtures sous `tests/Fixtures/` avec le namespace `Tests\Fixtures\...`, et privilégier des fixtures isolées (répertoires dédiés, bases SQLite en mémoire) plutôt que les données locales.
- Les futures classes de domaine devront rester conformes aux règles de `ArchitectureRules`, `DomainDependencyAnalyzer`, `ContractsConventionTest`, `DtoConventionTest`, `SharedIsolationTest` et `EventDiscoveryTest`.
- Les tests d'architecture sont statiques (analyse de tokens PHP) : ils ne détectent pas les chaînes, la réflexion ou les résolutions dynamiques. La responsabilité de ne pas contourner les règles reste entière.
- Commandes : `php artisan test`, `composer test`, ou un filtre ciblé comme `php artisan test --filter=DomainDependenciesTest`. Documenter les résultats réels ; ne jamais prétendre qu'une suite a été exécutée sans l'avoir lancée.

## 9. Qualité du code et formatage

- Respecter le style Laravel et le formatage **Laravel Pint** (`vendor\bin\pint <fichiers>` ou `vendor/bin/pint`).
- Après modification, vérifier au minimum les fichiers touchés avec `vendor\bin\pint --test <fichiers>`.
- Le contrôle global `vendor\bin\pint --test` passe sur l'ensemble du projet (**80 fichiers validés** lors de l'installation sur clone neuf), y compris après correction des deux fichiers précédemment signalés (`app/Providers/AppServiceProvider.php`, `tests/Feature/DomainProvidersTest.php`).
- Typage et conventions : suivre le style du code environnant, les conventions Laravel 13 / PHP `^8.3`, et ne pas introduire de nouvelle dépendance, d'outil ou de configuration sans ticket et validation.
- Le workflow GitHub Actions `.github/workflows/ci.yml` est déclenché sur `push` vers `main` et `pull_request` vers `main` ; il exécute sous PHP 8.4 et Node 24 l'installation Composer et npm, la validation Composer, le build Vite, Pint et PHPUnit sur SQLite en mémoire. Il ne réalise aucun déploiement et ne valide ni MySQL, ni Redis, ni MariaDB. Il a réussi sur le commit `600a4b1fdd1618f44bb6ee06f5652ada74345449`.
- **PHPStan et Larastan ne sont pas installés ni configurés** : ne pas les présenter comme disponibles ; leur mise en place relève du périmètre RC-15 / RC-35 et ne doit pas être anticipée.

## 10. Définition de terminé

Avant de terminer une intervention :

1. Les critères du ticket sont couverts et rien n'a été ajouté hors périmètre.
2. Les tests pertinents et la suite complète passent sur SQLite `:memory:` (ou l'absence d'exécution est clairement signalée).
3. Les tests d'architecture restent verts et aucune dépendance interdite n'a été introduite.
4. Pint passe (`vendor\bin\pint --test` sur l'ensemble du projet et sur les fichiers modifiés).
5. Aucun secret, fichier de lock, `.env`, code PHP, configuration ou fichier hors périmètre n'a été modifié sans autorisation.
6. La documentation concernée est mise à jour uniquement si le ticket le prévoit.
7. Le rapport final liste les fichiers modifiés, les commandes exécutées, les tests et les points restants.
