# AGENTS.md — Consignes de développement RH C2ME

Ce document s'adresse aux agents de développement et aux développeurs qui interviennent sur RH C2ME. Il complète [`README.md`](README.md) pour l'exploitation et [`docs/architecture.md`](docs/architecture.md) pour le détail de l'architecture. En cas de divergence entre cette documentation et le code/tests de la branche cible, le code et les tests font foi : signaler la documentation obsolète et ne pas reprendre ses affirmations sans vérification.

## 1. Périmètre et gouvernance Jira

- **Travailler uniquement dans le périmètre du ticket Jira** (RC-14, RC-34 ou ticket métier explicitement autorisé). Ne pas anticiper les tickets suivants ni ajouter de fonctionnalité métier non demandée.
- **Interdiction de modifier des fonctionnalités ou des fichiers hors ticket.** Toute correction annexe découverte pendant une mission doit être signalée, pas appliquée sans autorisation.
- Ne pas modifier Jira ni GitHub sans consigne explicite.
- Ne pas initialiser de dépôt Git, créer de branche, committer, pousser ou modifier des remotes sans demande explicite.
- Ne pas modifier les mécanismes de découverte (providers, Filament, migrations, listeners) sans ticket dédié et sans validation explicite.
- Ne pas modifier les dépendances, contraintes PHP, `composer.lock`, `package-lock.json` ni les configurations d'environnement, Docker ou base de données sans autorisation explicite.
- En cas de doute sur le périmètre ou une décision d'architecture, s'arrêter et demander une validation.

### 1.1 Processus obligatoire de développement d'un ticket

Le processus suivant est obligatoire pour tout ticket nécessitant du développement. Il s'applique à OpenCode, aux agents et aux développeurs.

1. **Analyser l'existant avant de planifier** : examiner le code réellement présent sur la branche cible, l'architecture, les contrats publics, les tests, la documentation, les dépendances et les travaux déjà associés au ticket. Ne pas déduire l'état du dépôt d'un ancien rapport ou de la seule description Jira.
2. **Établir un plan avant toute implémentation** : proposer un plan détaillé, ordonné et vérifiable, strictement limité au périmètre et aux critères d'acceptation du ticket. Signaler les ambiguïtés et demander une décision lorsqu'une règle métier ou d'architecture manque.
3. **Limiter le découpage à cinq lots maximum** : un ticket comporte au plus cinq lots de développement. Chaque lot a un objectif cohérent, un périmètre explicite et des critères de validation. Ne pas créer de sous-lots artificiels pour contourner cette limite. Si le périmètre ne peut pas être traité proprement en cinq lots, demander une décision avant de coder.
4. **Une Pull Request distincte par lot** : chaque lot est développé sur une branche dédiée et fait l'objet d'une PR GitHub distincte vers la branche cible convenue. La PR contient uniquement les changements du lot et présente les tests et contrôles réellement exécutés.
5. **Avancer séquentiellement** : ne commencer aucun lot suivant avant que la PR du lot précédent soit effectivement fusionnée dans la branche cible. Après fusion, actualiser la branche de travail depuis la cible et réanalyser l'état réel avant de poursuivre. Une PR ouverte, approuvée ou prête à fusionner ne vaut pas fusion.
6. **Effectuer un audit final** : après fusion de tous les lots, réaliser une revue globale du code livré sur la branche cible : périmètre, architecture, sécurité, autorisations, confidentialité, cohérence transactionnelle, tests, qualité et documentation. Signaler les réserves restantes.
7. **Ne pas anticiper** : ne pas implémenter les besoins d'un ticket ultérieur, ne pas ajouter de fonctionnalités non demandées et ne pas corriger des anomalies hors périmètre sans autorisation explicite.

L'analyse et le plan sont obligatoires, même pour un ticket qui paraît simple. Une validation fonctionnelle ou architecturale de l'utilisateur est requise lorsqu'une décision nouvelle est nécessaire. Les opérations GitHub/Jira et les opérations Git locales restent soumises aux autorisations explicites de la section 1.

## 2. Règles de sécurité et d'environnement

- **Ne jamais afficher, demander ou committer de secrets** (mots de passe, clés, tokens, contenus sensibles de `.env`). Ne pas recopier de valeurs du `.env` local dans `.env.example`, la documentation, les tests ou les fixtures.
- **Environnement local : Windows 11 avec Laravel Herd** (`https://rh.test`). Ne pas lancer `php artisan serve` sous Herd. Ne pas supposer que Laragon est utilisé.
- **Versions de référence observées** : Laravel 13 (`^13.0`), PHP `^8.4` dans `composer.json`, Filament `^5.12`, Livewire `^4.4`, Pest 5, Tailwind CSS 4, Vite 7 et Node.js 24 dans la CI. Le poste de développement a été relevé avec PHP 8.5.13 et Composer 2.11.4 ; ces versions locales ne remplacent pas les contraintes déclarées par le dépôt.
- **Services locaux** : MySQL 8.4 et Redis sont utilisés via les conteneurs existants. Ne pas créer, modifier, redémarrer ou arrêter de conteneur Docker sans autorisation explicite. Ne pas supposer que la configuration de production est identique à l'environnement local.
- **Tests automatisés** : SQLite `:memory:` exclusivement, selon `phpunit.xml`. Ne jamais faire pointer les tests vers MySQL, MariaDB ou Redis locaux.
- Le transport mail des tests utilise `array`. Ne pas déduire la configuration locale ou de production de celle des tests.
- Ne pas exécuter de migration sur une base locale ou distante sans autorisation explicite du ticket. **Ne jamais exécuter `migrate:fresh`, `db:wipe` ou toute commande destructive** sur une base existante.
- `composer setup` installe les dépendances, initialise éventuellement `.env`, installe les dépendances npm et compile les ressources. Ce n'est pas une recette de migration, de connexion MySQL/Redis ou de déploiement. Lire le script réel avant de l'exécuter.
- Ne jamais modifier les fichiers `.env`, les secrets, les paramètres d'infrastructure ou les données locales dans le cadre d'une tâche de code sans autorisation explicite.

## 3. État technique de référence

Les informations ci-dessous ont été vérifiées sur `develop` au 27 décembre 2026 dans `composer.json`, `package.json`, `phpunit.xml`, `.github/workflows/ci.yml`, `AppServiceProvider` et `bootstrap/providers.php`. Les versions installées peuvent évoluer dans les plages déclarées : consulter les fichiers de verrouillage et les commandes de version avant toute intervention qui en dépend.

| Élément | État vérifié |
|---|---|
| Framework | Laravel 13 (`^13.0`) |
| PHP | Contrainte projet `^8.4`; CI sur PHP 8.4 et 8.5; poste local relevé en PHP 8.5.13 |
| Composer | Poste local relevé en Composer 2.11.4 |
| Administration | Filament `^5.12`, panneau Administration |
| Interface salarié | Filament `^5.12`, panneau Salarié déclaré dans `bootstrap/providers.php`; page `EmployeeProfile` présente dans le domaine Employees |
| Interactivité | Livewire `^4.4` |
| Frontend | Tailwind CSS 4, plugin Vite Tailwind, Vite 7, Node.js 24 en CI |
| Base locale | MySQL 8.4 observé dans l'environnement local; ne pas déduire le moteur/version de production sans vérification opérationnelle |
| Cache et files | Redis utilisé localement et dans les scénarios d'exploitation; tests automatisés sur `array` et `sync` |
| Audit | `app/Shared/Audit` présent : contrat public, stockage Activitylog, consultation Filament et producteurs intégrés pour les opérations métier disponibles |
| Autorisation | `app/Shared/Authorization` présent; rôles système `technical_admin`, `management`, `employee` |
| Analyse statique | PHPStan et Larastan installés/configurés; commande `composer analyse` |
| Tests | Pest 5, suites Unit et Feature, commandes `php artisan test` / `composer test` |
| Formatage | Laravel Pint; contrôle CI `vendor/bin/pint --test` |
| CI | GitHub Actions `.github/workflows/ci.yml`, push et pull request vers `develop`, `main` et `production`; matrices PHP 8.4 et 8.5 |
| Contrôles CI | Composer, npm/Node 24, validation Composer, build Vite, Pint, PHPStan/Larastan et Pest |
| Déploiement | La CI décrite ci-dessus ne déploie pas l'application |

### Règle de fraîcheur

- Ne pas conserver un nombre de tests, un nombre de fichiers, un SHA de commit ou un résultat CI comme information permanente : ces valeurs deviennent rapidement obsolètes.
- Pour connaître l'état d'une branche ou d'une fonctionnalité, examiner le dépôt et les workflows à la révision concernée.
- Distinguer une dépendance déclarée, une version réellement installée et une fonctionnalité effectivement opérationnelle.
- Ne pas recopier une ancienne mention « non implémenté » sans vérifier l'arborescence et les tests actuels.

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

Ces conventions définissent les échanges entre domaines métier. Elles ne doivent pas être confondues avec les contrats transverses de `app/Shared`. Avant toute intégration, vérifier les contrats, DTO, événements et listeners réellement présents dans les domaines concernés ; les tests et l'arborescence de la branche cible font foi.

- **Consultation** : interface publique `Contracts/*Query` (nom suffixé `Query`), sans dépendance à Eloquent ni référence à un modèle métier.
- **Opérations métier** : interface publique `Contracts/*Service` (nom suffixé `Service`), sans dépendance à Eloquent ni référence à un modèle métier. Les implémentations vivent dans le domaine propriétaire.
- **DTO** : classes `Data/*Data`, **`final readonly`**, suffixées `Data`, sans dépendance à Eloquent ni référence à un modèle métier ; toutes les propriétés sont readonly.
- **Événements métier** : `Events/*`, immuables (`final readonly` dans la fixture de référence), implémentant `Illuminate\Contracts\Events\ShouldDispatchAfterCommit` afin d'être publiés après validation transactionnelle.
- **Listeners** : placés chez le domaine consommateur dans `Listeners/`. La découverte Laravel couvre `app/Listeners` et `app/Domains/*/Listeners`.
- Les références inter-domaines se font par identifiants et contrats publics. Les noms de classes publiques respectent le PSR-4 et le namespace du domaine (`App\Domains\<Domaine>\Contracts\...`, `...\Data\...`, `...\Events\...`).
- Ne pas créer de dossier ou de classe « pour anticiper » hors ticket métier. Si un ticket demande une communication inter-domaines, utiliser ces conventions et ajouter les tests correspondants.

## 6. Organisation interne d'un domaine

L'organisation réelle varie selon la maturité et les fonctionnalités livrées de chaque domaine. Avant d'ajouter un fichier, examiner l'arborescence existante et respecter les conventions ci-dessous sans créer de dossiers/classes anticipés.

Structure conventionnelle possible :

```text
app/Domains/<Domaine>/
├── Actions/
├── Contracts/
├── Data/
├── Database/Migrations/
├── Events/
├── Filament/
│   ├── Pages/
│   ├── Resources/
│   └── Widgets/
├── Listeners/
├── Models/
├── Policies/
├── Providers/
└── Services/
```

- `Actions/` : actions applicatives si le domaine utilise ce modèle ; ne pas créer une couche supplémentaire sans besoin démontré.
- `Contracts/` : interfaces publiques inter-domaines `*Query` et `*Service`.
- `Data/` : DTO publics `*Data`.
- `Database/Migrations/` : migrations propres au domaine lorsque la découverte est configurée.
- `Events/` : événements métier publics.
- `Listeners/` : listeners du domaine consommateur.
- `Filament/Resources/`, `Filament/Pages/`, `Filament/Widgets/` : composants Filament du domaine, uniquement si le ticket le nécessite.
- `Models/`, `Policies/`, `Services/` : implémentations internes au domaine.
- `Providers/` : providers du domaine découverts automatiquement.

Ne pas déplacer les providers hors de `Providers/` ni modifier le mécanisme de découverte sans ticket dédié. Ne pas ajouter un provider de domaine dans `bootstrap/providers.php` : la découverte des providers de domaine est assurée par `AppServiceProvider`. Les providers transverses et d'infrastructure explicitement déclarés restent enregistrés dans `bootstrap/providers.php`.

## 7. Mécanismes opérationnels à respecter

- **Providers** : `AppServiceProvider::register()` découvre les fichiers PHP directement dans chaque `app/Domains/*/Providers/` et enregistre `App\Domains\<Domaine>\Providers\<NomFichier>` si la classe existe. Le nom du fichier doit correspondre au nom de la classe.
- **Filament** : les panneaux Administration et Salarié sont déclarés dans `bootstrap/providers.php`. Le panneau Administration utilise `AdminPanelProvider` et la découverte `DomainComponentDiscovery` pour les composants de domaines (`Filament/Resources`, `Filament/Pages`, `Filament/Widgets`) avec le namespace `App\Domains\<Domaine>\Filament\<Type>`. Le panneau Salarié utilise `EmployeePanelProvider` et déclare explicitement la page `App\Domains\Employees\Filament\Portal\Pages\EmployeeProfile`. Vérifier les providers et la configuration réels avant toute évolution. Ne pas ajouter de chemins globaux `app/Filament/*` sans décision d'architecture.
- **Migrations** : `DomainMigrationDiscovery` détecte les répertoires `<Domaine>/Database/Migrations` existants (chemins normalisés, dédupliqués, triés) et `DomainMigrationServiceProvider`, inscrit dans `bootstrap/providers.php`, les transmet à `loadMigrationsFrom()`. Les migrations centrales `database/migrations/` restent inchangées.
- **Listeners** : `bootstrap/app.php` configure `withEvents(discover: [app_path('Listeners'), app_path('Domains').'/*/Listeners'])`. Utiliser la découverte native ; ne pas créer de liste manuelle d'événements/listeners.
- **Autoload** : `composer.json` mappe `App\` vers `app/`, `App\Domains\` vers `app/Domains/`, `App\Shared\` vers `app/Shared/` et `Tests\` vers `tests/` (autoload-dev). Respecter strictement PSR-4.

## 8. Règles de tests

- Framework de tests : Pest 5 (sur PHPUnit 12), suites `Unit` (`tests/Unit`) et `Feature` (`tests/Feature`).
- **Toute la suite s'exécute sur SQLite `:memory:`** via `phpunit.xml` (`DB_CONNECTION=sqlite`, `DB_DATABASE=:memory:`). Le cache et la session utilisent `array`, la queue `sync` et le mail `array`. Ne pas modifier ces réglages pour pointer vers les services locaux.
- Toute nouvelle fonctionnalité ou correction doit être couverte par des tests ; ne pas livrer de test en échec. Ne pas supprimer ou affaiblir un test d'architecture existant pour faire passer du code.
- Respecter les conventions de nommage existantes (`test_*`), placer les fixtures sous `tests/Fixtures/` avec le namespace `Tests\Fixtures\...`, et privilégier des fixtures isolées plutôt que les données locales.
- Les classes de domaine doivent rester conformes aux règles et tests d'architecture réellement présents dans le dépôt. Examiner les classes de support et tests existants avant d'en citer ou d'en ajouter.
- Les tests d'architecture statiques ne détectent pas nécessairement les chaînes, la réflexion ou les résolutions dynamiques. La responsabilité de ne pas contourner les règles reste entière.
- Commandes usuelles : `php artisan test`, `composer test`, ou un filtre ciblé avec Pest. Documenter les résultats réellement exécutés ; ne jamais prétendre qu'une suite a été exécutée sans l'avoir lancée.
- Les tests d'intégration impliquant MySQL, Redis, SMTP, S3 ou le système d'exploitation doivent utiliser un environnement explicitement isolé et autorisé. Ne jamais les diriger vers les services ou données locales partagés par défaut.

## 9. Qualité du code et formatage

- Respecter le style Laravel et le formatage **Laravel Pint** (`vendor/bin/pint <fichiers>` sous Unix/macOS ou `vendor\bin\pint <fichiers>` sous Windows).
- Après modification, vérifier au minimum les fichiers touchés avec `vendor/bin/pint --test <fichiers>` (ou l'équivalent Windows).
- Exécuter le contrôle global `vendor/bin/pint --test` avant de présenter un lot comme terminé.
- Le projet utilise PHP `^8.4` et Laravel 13. Suivre les contraintes exactes de `composer.json` et les conventions du code existant ; ne pas introduire de nouvelle dépendance, d'outil ou de configuration sans ticket et validation.
- **Analyse statique** : utiliser `composer analyse` (qui lance `vendor/bin/phpstan analyse --no-progress`). Corriger les erreurs introduites par le lot ; ne pas désactiver ou affaiblir des règles pour obtenir artificiellement un résultat vert.
- **CI** : `.github/workflows/ci.yml` s'exécute sur push et pull request vers `develop`, `main` et `production`, sur PHP 8.4 et 8.5. Elle exécute Composer, npm/Node 24, validation Composer, build Vite, Pint, PHPStan/Larastan et Pest. Elle ne réalise aucun déploiement et ne valide pas à elle seule les intégrations réelles MySQL/MariaDB, Redis, SMTP, S3, systemd ou l'environnement de production.
- Ne pas modifier les fichiers de verrouillage, dépendances, contraintes de versions, workflow CI ou configuration de qualité hors du périmètre du ticket et sans autorisation explicite.

## 10. Définition de terminé

Avant de terminer une intervention :

1. Le processus de développement de la section 1.1 a été respecté : analyse préalable, plan, cinq lots maximum, une PR par lot, fusion séquentielle et audit final après le dernier lot.
2. Les critères du ticket sont couverts et rien n'a été ajouté hors périmètre.
3. Les tests pertinents et la suite complète passent sur SQLite `:memory:` (ou l'absence d'exécution est clairement signalée).
4. Les tests d'architecture restent verts et aucune dépendance interdite n'a été introduite.
5. Pint passe (`vendor\bin\pint --test` sur l'ensemble du projet et sur les fichiers modifiés) et PHPStan/Larastan est exécuté.
6. Aucun secret, fichier de lock, `.env`, code PHP, configuration ou fichier hors périmètre n'a été modifié sans autorisation.
7. La documentation concernée est mise à jour uniquement si le ticket le prévoit.
8. Le rapport final liste les fichiers modifiés, les commandes exécutées, les tests, les PR/commits fusionnés et les points restants.
