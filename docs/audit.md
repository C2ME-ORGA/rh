# Audit - socle sécurisé (RC-244, lots 1 à 5)

## Périmètre et architecture

Le domaine Audit est un service transverse situé dans `app/Shared/Audit`. Il ne
dépend d'aucun domaine métier. Son organisation interne est la suivante :

- `Contracts/` : contrat public `AuditLogger::record(AuditEventData $event): void`
  et contrat `AuditTransactionManager` pour l'encadrement transactionnel des
  opérations auditées ;
- `Data/` : DTO immuable `AuditEventData` ;
- `Enums/` : `AuditActorType`, `AuditOutcome` et `AuditFailureReason` ;
- `Models/` : modèle `AuditActivity` (extension minimale du modèle Spatie) et
  ses builders/query builders protégés ;
- `Services/` : implémentation `SpatieAuditLogger`, gestionnaire transactionnel
  `DatabaseAuditTransactionManager` et garde du modèle Spatie natif ;
- `Database/` : connexions Laravel gardées (`AuditGuarded*Connection`) et
  `AuditGuardedQueryBuilder`, qui bloque les écritures SQL construites par les
  builders Laravel vers `activity_log` ;
- `Support/` : validation centralisée (`AuditEventValidator`, `AuditMetadata`,
  `AuditAction`, `AuditUuid`), contexte de corrélation (`AuditContext`),
  contexte transactionnel (`AuditTransactionContext`) et gardes de
  configuration/connexion ;
- `Actions/` : actions Spatie neutralisées (journalisation et purge) ;
- `Policies/` : politique d'accès en lecture seule `AuditActivityPolicy` ;
- `Filament/Resources/AuditActivities/` : ressource Filament de consultation du
  journal Audit (uniquement dans le panel Administration) ;
- `Exceptions/` : `AuditConfigurationException` et `AuditTransactionException` ;
- `Http/Middleware/` : génération du `correlation_id` par requête HTTP.

Les domaines métier ne doivent dépendre que des namespaces publics
`App\Shared\Audit\Contracts`, `App\Shared\Audit\Data` et
`App\Shared\Audit\Enums`. Ils ne doivent jamais importer
`Spatie\Activitylog\*`, le modèle `AuditActivity`, les builders, services ou
validateurs internes de l'Audit. Ces règles sont vérifiées par les tests
d'architecture (`tests/Feature/Architecture/AuditIsolationTest.php`).

## Contrat public et événement

Le contrat public unique d'écriture reste :

```php
use App\Shared\Audit\Contracts\AuditLogger;
use App\Shared\Audit\Data\AuditEventData;

$auditLogger->record(new AuditEventData(
    action: 'employee.updated',
    actorType: AuditActorType::User,
    actorId: $actorId,
    subjectType: Employee::class,
    subjectId: $employeeId,
    outcome: AuditOutcome::Success,
    ipAddress: $request->ip(),
    properties: [
        'source' => 'web',
        'operation' => 'update',
    ],
));
```

`AuditEventData` est un DTO `final readonly` validé dès sa construction. Un
`event_uuid` UUID unique est généré côté serveur s'il n'est pas fourni. La clé
primaire `id` reste la clé native auto-incrémentée de Spatie. Les champs
normalisés sont :

- `action` : identifiant `domaine.action` (minuscules, segments séparés par un
  point, 150 octets maximum mesurés par `strlen()`) ;
- `actorType` (`user`, `system`, `anonymous`) et `actorId` : identifiant
  utilisateur strictement positif uniquement pour `user`, interdit pour
  `system` et `anonymous` ;
- `subjectType` / `subjectId` : renseignés ensemble ou nuls. `subjectId` est un
  entier strictement positif ; `subjectType` est un identifiant de ressource
  contrôlé (classe, alias morph ou nom normalisé, 255 octets maximum mesurés
  par `strlen()`) ;
- `outcome` (`success`, `failure`) et `failureReason` :
  - obligatoire et normalisé en échec ;
  - interdit en succès ;
  - valeurs d'échec autorisées : `authorization_denied`, `authentication_failed`,
    `validation_failed`, `operation_failed`, `technical_error` ;
- `ipAddress` : IPv4/IPv6 valide ou `null` ;
- `correlationId` : UUID valide ou `null` (résolu depuis `AuditContext`) ;
- `eventUuid` : UUID valide, généré si omis, unique en base ;
- `occurredAt` : date valide, non future (par défaut maintenant) ;
- `properties` : métadonnées strictement contrôlées (voir ci-dessous).

Toutes les règles d'intégrité sont centralisées dans
`App\Shared\Audit\Support\AuditEventValidator`. Le DTO les applique à la
construction et `SpatieAuditLogger` les rejoue avant toute persistance. Aucun
domaine métier ne doit réimplémenter ces validations.

## Intégrité et cohérence à la persistance

L'implémentation `SpatieAuditLogger` écrit toujours :

- `description` = action normalisée ;
- `log_name` = `audit` ;
- `causer_type` / `causer_id` = classe morph de l'utilisateur et `actorId`
  uniquement pour un acteur `user` ; `null` pour `system` et `anonymous` ;
- `subject_type` / `subject_id` = ressource ou `null` ;
- `properties` = enveloppe normalisée (`actor_type`, `outcome`,
  `failure_reason`, `ip_address`) suivie des seules métadonnées autorisées ;
- `attribute_changes` = `null` (aucun diff Eloquent, aucune ancienne/nouvelle
  valeur) ;
- `event` = `null` ;
- `created_at` / `updated_at` = `occurredAt`.

L'unicité de `event_uuid` est garantie par la contrainte unique de la table
`activity_log` ; toute tentative de doublon échoue et n'est jamais ignorée.
Toute incohérence d'acteur, de ressource, de résultat, de motif, de date ou de
métadonnée lève une exception explicite et empêche l'écriture.

## Politique stricte de métadonnées

Les métadonnées sont validées par `AuditMetadata` selon une **liste blanche
stricte**. Toute clé non déclarée est refusée ; aucune métadonnée invalide
n'est supprimée silencieusement pour poursuivre l'enregistrement.

### Clés autorisées

| Clé | Usage | Type |
|---|---|---|
| `source` | Origine fonctionnelle de l'action (`api`, `web`, `cli`, `scheduler`, etc.) | scalaire ou `null` |
| `operation` | Type d'opération métier (`create`, `update`, `delete`, `read`, `export`, etc.) | scalaire ou `null` |
| `document_type` | Catégorie de document concerné (`contract`, `payslip`, etc.) | scalaire ou `null` |

Cette liste est la constante `AuditMetadata::ALLOWED_KEYS`. Ajouter une clé
exige une modification explicite du domaine Audit, un test et une mise à jour
de cette documentation. Un domaine métier ne peut pas injecter de nouvelle clé.

### Règles de valeur

- valeurs scalaires ou `null` uniquement : `string`, `int`, `bool`, `float`
  fini (`NaN`, `INF`, `-INF` refusés) ;
- structures imbriquées, tableaux, objets, closures et ressources refusés ;
- clés au format normalisé `snake_case` / segments pointés, 100 octets maximum ;
- chaînes UTF-8 valides, 255 octets maximum (la limite est mesurée en octets
  par `strlen()`, comme les autres limites de longueur Audit, et non en
  caractères Unicode) ;
- caractères de contrôle et de format (`Cc`/`Cf`, notamment retours ligne,
  tabulations, NUL, DEL) refusés ;
- clés réservées de l'enveloppe normalisée ou du stockage refusées ;
- clés ou valeurs ressemblant à des secrets, jetons, coordonnées bancaires,
  emails, numéros de carte ou clés privées refusées ;
- au maximum 20 propriétés et 2048 octets de JSON total (limites de défense en
  profondeur ; la liste blanche limite déjà les clés disponibles).

Toute violation lève une `InvalidArgumentException` explicite qui empêche la
création de l'événement et donc son écriture.

La détection de valeurs sensibles par expressions régulières est une défense
complémentaire, pas une garantie exhaustive : elle peut produire des faux
positifs et ne reconnaît pas toutes les variantes encodées, obfusquées ou
composées. La liste blanche de clés et l'interdiction des valeurs libres
métier restent les protections principales.

### Données interdites

Ne jamais enregistrer dans l'Audit :

- mots de passe, phrases secrètes, jetons d'authentification, clés API, cookies
  ou sessions ;
- coordonnées bancaires (IBAN, BIC, carte, CVV) et rémunérations ;
- informations personnelles sensibles (santé, NIR, email, téléphone, adresse,
  date de naissance, identifiants de connexion) ;
- contenus de contrats, contenus de documents RH ou données confidentielles
  issues des ressources métier ;
- anciennes ou nouvelles valeurs d'attributs, diffs Eloquent, contenus de
  formulaires, traces d'exception ou messages d'erreur techniques.

L'événement Audit décrit l'action, l'acteur, la ressource, le résultat et un
motif synthétique normalisé. Les détails techniques et les stack traces restent
dans les logs Laravel.

## Fiabilité transactionnelle

Les écritures Audit sont **synchrones** : le buffer Spatie est désactivé et
aucune queue ni écriture asynchrone n'est utilisée.

### Contrat `AuditTransactionManager`

Le contrat public est :

```php
use Illuminate\Database\ConnectionInterface;

$result = $auditTransactions->run(
    operation: function (ConnectionInterface $connection): Employee {
        // Toutes les lectures/écritures métier passent par $connection.
        return $this->createEmployeeUsing($connection, $data);
    },
    successEvent: fn (Employee $employee): AuditEventData => new AuditEventData(
        action: 'employee.created',
        actorType: AuditActorType::User,
        actorId: $actorId,
        subjectType: Employee::class,
        subjectId: (int) $employee->getKey(),
        properties: ['source' => 'web', 'operation' => 'create'],
    ),
    failureEvent: fn (Throwable $exception): AuditEventData => new AuditEventData(
        action: 'employee.created',
        actorType: AuditActorType::User,
        actorId: $actorId,
        outcome: AuditOutcome::Failure,
        failureReason: AuditFailureReason::OperationFailed,
        properties: ['source' => 'web', 'operation' => 'create'],
    ),
);

$auditTransactions->recordFailure($failureEvent);
```

Signatures :

- `run(Closure $operation, Closure $successEvent, Closure|AuditEventData|null $failureEvent = null, ConnectionInterface|string|null $connection = null): mixed`
  ; la closure métier reçoit explicitement
  `ConnectionInterface $connection` ;
- `recordFailure(AuditEventData $failureEvent, ConnectionInterface|string|null $connection = null): void`.

Le paramètre `connection` est optionnel et ne permet pas de choisir une autre
connexion : seule la connexion canonique de l'Audit (celle du modèle
`AuditActivity`, définie par la configuration Laravel) est acceptée. Toute
autre connexion ou tout autre nom de connexion lève
`AuditConfigurationException`. Le gestionnaire résout cette connexion
canonique et la transmet explicitement à la closure métier ; il vérifie
également qu'une instance `ConnectionInterface` transmise est bien l'instance
canonique.

Comportement de `run()` :

1. vérifie la configuration Audit et l'absence de transaction active ;
2. ouvre une transaction racine sur la connexion Audit canonique ;
3. transmet cette connexion à l'opération métier ; toutes les lectures et
   écritures métier doivent l'utiliser ;
4. vérifie, après le démarrage, après l'opération et après l'écriture Audit :
   - que le contexte désigne toujours la connexion contrôlée ;
   - que le niveau de transaction est exactement `1` et que la transaction PDO
     est encore active ;
   - qu'aucune autre connexion Laravel n'a ouvert de transaction ;
5. exécute l'opération, construit et valide l'événement de succès, puis
   l'enregistre via `AuditLogger` dans la même transaction et sur la même
   connexion ;
6. valide la transaction racine et vérifie le retour au niveau `0` ;
7. en cas d'échec de l'opération ou de l'écriture Audit, annule la transaction
   racine jusqu'au niveau `0`, construit l'événement d'échec éventuel **après**
   ce rollback complet, puis l'enregistre dans une nouvelle transaction racine
   indépendante si `failureEvent` est fourni.

La closure métier ne peut pas valider ni annuler la transaction racine : tout
appel à `commit()` ou `rollBack()` qui la clôturerait au niveau `1` lève
`AuditTransactionException` avant l'opération. Des savepoints internes
entièrement refermés (niveau de retour `1`) sont possibles, mais le niveau doit
rester `1` à chaque point de contrôle. Un appel imbriqué à `run()` est refusé
comme transaction externe.

Cohérence commit/rollback : l'écriture Audit et l'opération métier partagent
la même instance de connexion et la même transaction racine. Aucune opération
métier réalisée selon ce contrat ne peut être validée si l'événement Audit
échoue, et tout échec annule les écritures métier de la portée contrôlée.

### Connexion à utiliser

Le contrat impose d'utiliser la connexion reçue par la closure, jamais une
autre connexion Laravel. Pendant une transaction Audit contrôlée, les
connexions Laravel gardées (`AuditGuardedSqliteConnection`,
`AuditGuardedMySqlConnection`, `AuditGuardedMariaDbConnection`,
`AuditGuardedPostgresConnection`, `AuditGuardedSqlServerConnection`) refusent
toute requête (lecture ou écriture) ou ouverture de transaction sur une autre
connexion, avant exécution, avec `AuditTransactionException`.

Limite explicite : le gestionnaire ne peut pas inspecter automatiquement
toutes les requêtes SQL exécutées par une closure. Il ne protège que les accès
passant par les connexions Laravel gardées. Un accès direct via
`$connection->getPdo()`, une nouvelle instance PDO ou un pilote non gardé
contourne ce contrôle ; l'utilisation du PDO brut est une précondition
interdite du contrat. Aucune détection magique de ces accès n'est prétendue.

### Transactions externes déjà ouvertes

`run()` et `recordFailure()` **refusent explicitement** tout appel lorsqu'une
transaction est déjà active sur la connexion Audit ou sur une autre connexion
Laravel. L'exception est `AuditTransactionException` et mentionne la ou les
connexions actives. Ce refus intervient avant l'exécution de l'opération
métier, avant la fabrique d'événement d'échec et avant toute écriture Audit :
aucun événement d'échec n'est écrit dans une transaction externe susceptible
d'être annulée par un rollback ultérieur.

Procédure obligatoire pour un appelant placé dans une transaction externe :

1. ne pas appeler `run()` dans la transaction externe ;
2. effectuer le rollback complet de la transaction externe ;
3. vérifier que le niveau de transaction est revenu à `0` sur les connexions
   concernées ;
4. appeler `recordFailure()` avec l'événement d'échec ; cette méthode exige
   elle-même l'absence totale de transaction active (y compris sur la
   connexion Audit), ouvre sa propre transaction racine et la valide ;
5. propager l'exception métier ou l'escalade prévue par l'appelant.

`recordFailure()` refuse également un appel à l'intérieur de toute transaction
active. L'événement d'échec est alors réellement indépendant et persiste après
le rollback externe. Aucune ambiguïté n'est laissée entre `run()` (transaction
racine qu'il possède et qu'il annule intégralement) et `recordFailure()`
(transaction racine indépendante à appeler après rollback complet).

### Échec d'écriture d'un événement d'échec

Si l'enregistrement de l'événement d'échec échoue à son tour :

- une entrée `critical` est transmise aux logs Laravel avec les détails
  techniques (exception Audit, exception métier éventuelle, UUID/action/motif
  de l'événement en échec, connexion) ;
- dans `run()`, l'exception métier d'origine continue d'être propagée après le
  signalement critique ;
- dans `recordFailure()` appelé directement, l'exception d'écriture Audit est
  propagée après le signalement critique.

Si le rollback de la transaction racine échoue, une entrée `critical`
spécifique est également émise avant la propagation de l'exception.

### Validation des événements

- l'événement de succès doit avoir `outcome: success` sans motif d'échec ;
- l'événement d'échec doit avoir `outcome: failure` avec un motif normalisé ;
- les données de l'exception (message, trace, SQL) ne sont jamais recopiées
  dans l'événement Audit.

### Configuration Activitylog

La configuration Activitylog est vérifiée au démarrage et à chaque écriture
(`AuditConfigurationGuard`) : modèle `AuditActivity`, buffer désactivé,
actions Spatie `log_activity` et `clean_log` désactivées. Une configuration
dangereuse lève `AuditConfigurationException`.

## Sécurité du stockage et immuabilité

La table `activity_log` est définie par
`database/migrations/2026_12_19_000000_create_activity_log_table.php` avec le
schéma natif Spatie v5 étendu par `event_uuid` (unique) et `correlation_id`
(indexé).

### Chemins d'écriture autorisés

Le **seul** chemin d'écriture autorisé est :

1. `App\Shared\Audit\Contracts\AuditLogger::record(AuditEventData $event)`
   (implémentation `SpatieAuditLogger`) ;
2. validation complète de l'événement ;
3. ouverture par le logger d'une capacité interne à usage unique
   (`AuditWriteScope`) limitée à l'instance précise d'`AuditActivity` créée
   pour l'événement, puis sauvegarde via `AuditActivity::save()` ->
   `AuditActivityBuilder::insertGetId()` -> `AuditQueryBuilder::insertGetId()`.

`AuditWriteScope` est une classe finale `@internal`, à constructeur privé et
sans aucune méthode publique. Elle n'est ni liée ni enregistrée dans le
conteneur Laravel : `app(AuditWriteScope::class)` ne permet pas de l'instancier
et aucun composant applicatif ne peut ouvrir une autorisation par une méthode
publique. Seul `SpatieAuditLogger` ouvre la capacité via une closure liée à la
portée protégée de la classe, pour l'instance précise d'`AuditActivity` créée
pour l'événement. Le modèle, le builder Eloquent et le query builder ne
disposent que des vérifications minimales (autorisation de sauvegarde pour
l'instance exacte, autorisation d'insertion du builder, consommation unique du
query builder) ; le query builder consomme l'autorisation une seule fois et le
scope est refermé dans un `finally`, y compris en cas d'exception. Aucune
vérification de pile d'appel (`debug_backtrace()`) n'est utilisée. Les classes
internes Audit ne sont pas accessibles aux domaines, et les tests
d'architecture contrôlent que `AuditWriteScope` n'est référencé que par les
composants internes autorisés.

### Chemins d'écriture interdits et protections

- le modèle Spatie natif `Spatie\Activitylog\Models\Activity` est bloqué en
  écriture par `SpatieActivityGuard` (événements Eloquent `saving`,
  `creating`, `updating`, `deleting`) et par les protections de connexion
  ci-dessous ;
- l'action Spatie `log_activity` est remplacée par
  `DisabledLogActivityAction` ; le helper `activity()` peut être résolu mais
  toute tentative de journalisation via celui-ci échoue avec une
  `LogicException` et n'écrit aucune ligne ;
- **toutes les connexions Laravel** (`sqlite`, `mysql`, `mariadb`, `pgsql`,
  `sqlsrv`) sont enregistrées via `Connection::resolverFor()` avec une
  sous-classe gardée dont `query()` retourne `AuditGuardedQueryBuilder` ;
- `AuditGuardedQueryBuilder` refuse avant exécution toute écriture construite
  par un query builder Laravel (Eloquent ou `DB::table`) ciblant
  `activity_log` : `insert`, `insertOrIgnore`, `insertGetId`,
  `insertOrIgnoreReturning`, `insertUsing`, `insertOrIgnoreUsing`, `update`,
  `updateFrom`, `updateOrInsert`, `upsert`, `increment`, `incrementEach`,
  `decrement`, `decrementEach`, `delete`, `truncate` — y compris via
  `Activity::query()->toBase()` ou `getQuery()` ;
- `AuditActivityBuilder` interdit en plus `create`, `createQuietly`,
  `forceCreate`, `update`, `updateFrom`, `upsert`, `touch`, incréments/
  décréments, `delete`, `forceDelete`, `insert`, `insertOrIgnore`,
  `insertUsing`, `insertOrIgnoreUsing`, `insertOrIgnoreReturning`,
  `updateOrInsert`, `truncate` et `setQuery` ; seul `insertGetId` couvert par
  la capacité interne à usage unique de `AuditWriteScope` est permis ;
- `AuditActivity::newBaseQueryBuilder()` retourne `AuditQueryBuilder`, qui
  bloque les écritures SQL directes via `getQuery()`/`toBase()` sur
  `AuditActivity` ;
- `AuditActivity` refuse `save` sur un événement existant, `delete`,
  `forceDelete`, `destroy` et `forceDestroy` ;
- `config/activitylog.php` impose le modèle `AuditActivity`, désactive le
  buffer et remplace l'action de nettoyage par
  `DisabledActivityLogCleanupAction` ;
- les domaines métier sont statiquement empêchés de référencer Spatie, les
  classes internes Audit ou la table `activity_log`.

### Privilèges SQL réels nécessaires à l'écriture

L'implémentation actuelle écrit dans `activity_log` par un `INSERT` exécuté
sur la connexion applicative Laravel, dans la même transaction que le métier.
Le compte SQL utilisé à l'exécution par l'application doit donc disposer :

- des droits habituels sur les tables métier ;
- sur `activity_log` : `SELECT` et `INSERT` uniquement pour le chemin Audit
  (et l'allocation de l'identifiant auto-incrémenté associée) ;
- **aucun** privilège `UPDATE`, `DELETE`, `TRUNCATE`, `DROP` ou `ALTER` sur
  `activity_log` n'est nécessaire à l'application.

Il est recommandé de configurer en production un compte applicatif distinct du
compte de migration/DDL et de révoquer sur `activity_log` les privilèges
`UPDATE`, `DELETE`, `TRUNCATE`, `DROP` et `ALTER` pour ce compte applicatif.
Cette restriction SQL est une mesure d'exploitation complémentaire : elle
n'est pas automatisée par le dépôt, n'est pas exécutable dans SQLite en CI et
n'est pas revendiquée comme démontrée par les tests automatisés actuels.

Le compte applicatif conservant le droit `INSERT` nécessaire au logger, une
écriture SQL brute exécutée hors des builders Laravel (`DB::statement`,
`DB::insert`, `DB::unprepared`, `getPdo()->exec()`, client SQL) n'est **pas**
bloquée par les gardes applicatives et reste possible si le compte dispose de
ce privilège. La protection démontrée par cette implémentation et ses tests
couvre les modèles Eloquent, les query builders Laravel et leurs méthodes
`toBase()`/`getQuery()`, pas une révocation SQL complète de l'écriture brute.
Une séparation SQL plus forte (par exemple procédure stockée MySQL/MariaDB
`SQL SECURITY DEFINER` exécutée sur la même connexion pour préserver la
transaction, avec révocation de `INSERT` sur la table pour le compte
applicatif) a été étudiée mais n'est ni implémentée ni testée ici ; elle ne
doit donc pas être présentée comme effective.

### Limites de garantie restantes

- les accès SQL bruts ou PDO directs ne sont pas interceptés par les gardes
  applicatives ; ils relèvent des privilèges SQL et d'une procédure
  d'exploitation contrôlée ;
- les triggers SQL sont exclus par la décision d'architecture ;
- la capacité interne `AuditWriteScope` est un mécanisme de protection
  applicatif en mémoire, limité au processus PHP et aux chemins
  Eloquent/Query Builder Laravel ; elle ne protège pas un accès SQL/PDO direct
  ni une altération du processus ou du code interne Audit. En PHP, du code
  arbitraire exécuté dans le même processus peut recourir à Reflection ou
  `Closure::bind` pour atteindre des membres protégés ou privés : l'absence
  d'API publique et de résolution par le conteneur supprime le contournement
  applicatif ordinaire, pas une exécution PHP malveillante disposant déjà de
  ces privilèges ;
- les méthodes de `AuditGuardedQueryBuilder` reprennent les signatures des
  builders Laravel 13.48.0 et Spatie Activitylog 5.1.8 installés. Une future
  version du framework introduisant une nouvelle méthode d'écriture DML devra
  être vérifiée et couverte par des tests ;
- la détection des données sensibles par expressions régulières est
  imparfaite (faux positifs et faux négatifs possibles) ;
- les limites de longueur sont mesurées en octets avec `strlen()`, pas en
  caractères Unicode ; cette documentation et les messages applicables
  l'indiquent explicitement ;
- `activity()` reste une API Spatie résolvable, mais toute écriture via son
  action de journalisation est désactivée ;
- la protection multi-connexions ne porte que sur les connexions Laravel
  gardées et les transactions suivies par Laravel, pas sur des PDO créés
  manuellement.

## Consultation du journal Audit (LOT 3)

### Autorisation

La consultation des événements Audit est **strictement réservée au profil
système `technical_admin`**. Le contrôle est porté côté serveur par
`App\Shared\Audit\Policies\AuditActivityPolicy`, enregistrée sur
`AuditActivity` par `AuditServiceProvider` et évaluée par Laravel Gate et
Filament :

- `viewAny()` et `view()` vérifient
  `AuthorizationService::hasRole($user, SystemRole::TechnicalAdmin->value)` ;
- les profils `management`, `employee`, les profils personnalisés, les
  utilisateurs sans profil et les invités sont refusés ;
- `create()`, `update()`, `delete()`, `deleteAny()`, `restore()`,
  `restoreAny()`, `forceDelete()`, `forceDeleteAny()`, `replicate()` et
  `reorder()` retournent toujours `false`.

Le choix de la vérification du profil système via le contrat public
`AuthorizationService` plutôt que la création d'une nouvelle permission est
volontaire : la règle du ticket dépend directement du profil système
`technical_admin` et non d'une permission métier attribuable à un autre profil.
Aucun second système d'autorisation ni nouvelle permission n'est introduit.

Le contrôle s'applique au middleware du panel Administration, aux Policies et
aux composants Livewire Filament : un utilisateur non autorisé reçoit un HTTP
403 sur une URL directe (`/admin/audit-events`, `/admin/audit-events/{id}`) ou
sur un composant Livewire, et un invité est redirigé vers la connexion du
panel. Le masquage de la navigation ne constitue pas le contrôle d'accès.

### Organisation de la ressource

La ressource Filament
`App\Shared\Audit\Filament\Resources\AuditActivities\AuditActivityResource`
est enregistrée explicitement dans `AdminPanelProvider` uniquement, sous le
libellé **Journal d'audit** et le chemin `/admin/audit-events`. Elle n'est
jamais enregistrée dans le panel Salarié et n'est pas concernée par la
découverte automatique des domaines. Ses seules pages sont :

- `ListAuditActivities` (`/admin/audit-events`) ;
- `ViewAuditActivity` (`/admin/audit-events/{record}`).

Le modèle `AuditActivity` et sa table `activity_log` restent inchangés. Le
cœur métier du domaine Audit (`Models`, `Services`, `Database`, `Support`,
`Contracts`, `Data`, `Enums`, `Actions`, `Exceptions`, `Http`, `Providers` et
`Policies`) ne dépend pas de Filament ; seule la couche
`Filament/Resources/AuditActivities` utilise l'API Filament, ce qui est
vérifié par les tests d'architecture.

### Liste, colonnes et performance

La liste est triée par défaut du plus récent au plus ancien
(`created_at` décroissant puis `id` décroissant) et paginée par défaut à
25 éléments (options 25, 50, 100). Elle exploite les index existants et
n'affiche que les données nécessaires :

- Date et heure (`created_at`) ;
- Action (`description`) ;
- Type d'acteur (`properties.actor_type`) ;
- Acteur (utilisateur `User` résolu uniquement lorsque les champs sont
  cohérents, ou représentation adaptée) ;
- Type de ressource (`subject_type`) ;
- Identifiant ressource (`subject_id`) ;
- Résultat (`properties.outcome`) ;
- Motif d'échec (`properties.failure_reason`) ;
- Adresse IP (`properties.ip_address`) ;
- Correlation ID (`correlation_id`) ;
- Event UUID (`event_uuid`).

La relation de lecture `causerUser` (`belongsTo` vers `User` sur `causer_id`)
ne résout un utilisateur que si les trois champs d'identité sont cohérents
(`properties.actor_type = user`, `causer_type` égal à la valeur morph canonique
de `User`, `causer_id` positif). Cette vérification s'applique à la relation
paresseuse, aux requêtes directes sur la relation et au chargement eager, y
compris lorsqu'une relation est réassociée manuellement. La relation est
chargée en une requête via `with('causerUser')` afin d'éviter les requêtes
N+1 sans résoudre le `morphTo` `causer`, qui échouerait sur un `causer_type`
historique inconnu. Lorsque l'acteur est un utilisateur existant, seul son nom
et son identifiant technique sont affichés à partir du modèle `User` ; aucune
donnée personnelle n'est dupliquée dans la table Audit. Les acteurs `system` et
`anonymous` sont affichés respectivement comme « Système » et « Anonyme », et
un utilisateur supprimé ou introuvable comme « Utilisateur #id (introuvable) ».
Les ressources sont affichées uniquement par type et identifiant technique.

### Cohérence de l'identité de l'acteur

Pour les nouveaux événements, `SpatieAuditLogger` garantit la cohérence des
trois informations :

- `properties.actor_type` définit la catégorie (`user`, `system` ou
  `anonymous`) ;
- pour `user`, `causer_id` porte l'identifiant utilisateur et `causer_type`
  porte la valeur canonique `(new User)->getMorphClass()` (par défaut
  `App\Models\User`, ou l'alias configuré dans une éventuelle morph map) ;
- pour `system` et `anonymous`, `causer_type` et `causer_id` sont toujours
  `null`.

L'affichage Filament applique la même source de vérité pour les données
historiques ou corrompues :

- `properties.actor_type` pilote le type d'acteur affiché ;
- un utilisateur n'est résolu et affiché que si `actor_type = user`,
  `causer_id` est positif et `causer_type` correspond à la valeur canonique de
  `User` ; sinon l'affichage est sécurisé en « Utilisateur #id (type
  incohérent) », « Utilisateur (identité incomplète) » ou « Utilisateur #id
  (introuvable) » ;
- pour `system` et `anonymous`, aucune identité utilisateur n'est affichée même
  si des colonnes `causer_*` historiques incohérentes sont présentes ;
- un `actor_type` absent ou inconnu affiche « Non renseigné » sans résoudre
  d'utilisateur.

### Morph map, `causer_type` et événements historiques

La valeur de `causer_type` est liée à la valeur morph canonique de `User` au
moment de l'enregistrement (`(new User)->getMorphClass()`, par défaut
`App\Models\User`, ou l'alias déclaré dans la morph map active). Un changement
ultérieur de la morph map (renommage, ajout ou retrait d'alias) peut modifier
cette valeur canonique et rendre certains événements historiques non résolus
par la relation `causerUser()` et par le filtre « Acteur » : leur `causer_type`
enregistré ne correspond plus à la valeur canonique courante.

Aucune migration ni réécriture de données n'est effectuée pour ce sujet. La
sécurité prévaut sur la résolution approximative : un événement dont le type
d'acteur, le type polymorphique ou l'identifiant utilisateur est incohérent ne
doit jamais être attribué arbitrairement à un utilisateur. Ces événements
historiques restent consultables avec une représentation sécurisée, mais ne
sont pas résolus comme un utilisateur tant que les trois informations ne
concordent pas.

### Filtres

Tous les filtres s'exécutent en base de données et peuvent être combinés :

- **Action** : sélection des actions présentes dans le journal (requête
  `DISTINCT` sur `description`, sans chargement des événements) ;
- **Type d'acteur** : `user`, `system`, `anonymous` via
  `properties->actor_type` ;
- **Acteur** : sélection d'un utilisateur existant, filtrée simultanément sur
  `properties->actor_type = user`, `causer_type = (new User)->getMorphClass()`
  (valeur canonique, par défaut `App\Models\User`) et `causer_id` afin
  d'éviter les collisions avec un autre type morph ou un événement historique
  `system`/`anonymous` utilisant le même identifiant ;
- **Période** : date de début et date de fin inclusives sur `created_at` ;
- **Résultat** : `success` ou `failure` via `properties->outcome` ;
- **Correlation ID** : recherche exacte sur `correlation_id`.

La liste ne charge jamais l'ensemble du journal en mémoire et le menu déroulant
d'acteurs ne charge que les utilisateurs, pas les événements.

### Consultation détaillée

La page `ViewAuditActivity` présente en lecture seule et de manière structurée :

- l'identité technique (`id`, `event_uuid`, `correlation_id`, date et heure) ;
- l'événement (action, résultat, motif d'échec, adresse IP) ;
- l'acteur (type et représentation compréhensible) ;
- la ressource (`subject_type`, `subject_id`, ou état non renseigné) ;
- les seules métadonnées autorisées présentes dans `properties` parmi la
  liste blanche `AuditMetadata::ALLOWED_KEYS` (`source`, `operation`,
  `document_type`).

La page n'affiche jamais `attribute_changes`, le contenu d'une ressource
métier, les valeurs d'attributs Eloquent, ni des clés de métadonnées hors
liste blanche.

### Garanties de lecture seule

La ressource n'expose ni création, ni modification, ni suppression, ni
suppression en masse, ni restauration, ni export, ni action personnalisée
d'écriture :

- aucune page `create` ou `edit` et aucune route correspondante ;
- `AuditActivityPolicy` refuse toutes les abilities d'écriture ;
- aucun bouton ou bulk action d'écriture n'est enregistré dans la table ;
- `AuditActivityResource` ne contient aucun appel d'écriture ;
- les protections du LOT 1 et du LOT 2 restent actives : `AuditActivity`
  refuse la modification et la suppression, `AuditActivityBuilder` et
  `AuditQueryBuilder` bloquent les écritures Eloquent/SQL du modèle,
  `AuditGuardedQueryBuilder` bloque les écritures des builders Laravel et
  `AuditLogger` reste le seul chemin d'écriture autorisé.

Comme pour le reste du socle Audit, ces protections sont applicatives et
n'interceptent **pas** les accès SQL/PDO directs : le compte SQL applicatif
conserve le droit `INSERT` nécessaire au logger et la limite décrite
précédemment reste applicable. La POC MariaDB `SQL SECURITY DEFINER` reste
étudiée mais non implémentée ni validée dans le dépôt.

### Limites connues de la consultation

- pas d'export, pas de purge et aucune modification de la politique de
  conservation ;
- les filtres JSON (`properties->...`) reposent sur le support JSON du moteur
  (SQLite en tests, MariaDB/MySQL en cible) ;
- les acteurs supprimés ne peuvent pas être identifiés par leur nom : seul
  l'identifiant technique est conservé dans l'événement ; les événements
  historiques incohérents entre `actor_type`, `causer_type` et `causer_id`
  sont affichés avec une représentation sécurisée et exclus des filtres
  incompatibles ;
- la ressource ne remplace pas une procédure SQL de protection des écritures
  brutes et ne prétend pas protéger contre un accès PDO/SQL direct.

## Corrélation

- `AuditContext` est un service `scoped` qui porte le `correlation_id` courant.
- Le middleware global `AssignAuditCorrelationId` génère un UUID côté serveur
  à chaque requête HTTP. Un en-tête client n'est jamais repris.
- Le contexte est toujours vidé en fin de requête (`finally`), y compris
  lorsqu'une exception est levée pendant le traitement.
- Un événement peut porter explicitement un `correlation_id` valide ; sinon le
  contexte est utilisé, sinon un nouvel UUID est généré.
- `AuditContext::runWith()` permet d'exécuter un traitement avec un identifiant
  dédié et de restaurer le contexte précédent.

### Propagation restante (lots ultérieurs)

La propagation automatique complète vers les jobs en file d'attente et les
commandes planifiées n'est pas branchée dans ces lots. Restent à traiter :

- ajout du `correlation_id` au payload des jobs et restauration dans le worker
  (via `AuditContext::runWith()` ou un middleware de job) ;
- initialisation d'un identifiant propre par commande CLI / tâche planifiée
  lorsque plusieurs traitements partagent un même processus.

## Séparation Audit / logs Laravel

- `activity_log` ne contient que des événements de sécurité et de traçabilité
  métier : acteur, action, ressource, date/heure, résultat, motif synthétique,
  IP éventuelle, métadonnées autorisées et UUID de corrélation.
- Les logs Laravel (`storage/logs/laravel.log` et canaux configurés)
  conservent les exceptions, stack traces, erreurs SQL, diagnostics techniques
  et détails d'exécution.
- Aucune stack trace, exception complète ou message d'erreur technique n'est
  stocké dans `activity_log`.
- Toute défaillance critique de l'Audit (notamment l'échec d'écriture d'un
  événement d'échec) est signalée dans les logs Laravel au niveau `critical`.

## Supervision et alertes des incidents Audit

Le dispositif d'alertes complète les logs techniques sans jamais écrire dans
`activity_log`, appeler `AuditLogger` ou ouvrir une transaction Audit.

- `AuditIncident` représente un incident déjà assaini (`code`, `gravité`,
  `nature`, `action`, `environnement`, `correlation_id` éventuel, date UTC,
  état et résumé technique borné).
- `AuditIncidentReporter` est le point d'entrée. Il est appelé sur échec
  d'écriture Audit, échec d'enregistrement d'un événement d'échec, échec de
  rollback et incohérence de configuration/connexion détectée.
- `AuditIncidentCode` porte les codes stables : `audit_write_failed`,
  `audit_rollback_failed`, `audit_failure_event_recording_failed`,
  `audit_corruption_detected`, `audit_backup_failed`,
  `audit_backup_verification_failed`, `audit_backup_restore_failed`
  (CRITICAL), `audit_alert_mail_delivery_failed`,
  `audit_alert_no_recipient`, `audit_alert_secondary_channel_unavailable`
  (WARNING).
- `AuditAlertRecipientResolver` résout dynamiquement les utilisateurs
  `technical_admin`. En secours, `AUDIT_ALERT_FALLBACK_RECIPIENTS` fournit une
  liste hors MySQL.
- `AuditAlertMailer` utilise le mailer SMTP configuré par
  `AUDIT_ALERT_MAILER` (par défaut `smtp`) ; le transport `log` est refusé.
- La déduplication utilise `AUDIT_ALERT_DEDUP_STORE` (par défaut Redis) avec la
  clé `audit-alert:{environment}:{incident_code}:{action}` dans un verrou
  atomique. Premier incident immédiat, rappel après 15 minutes par défaut,
  changement de gravité ou de nature immédiat, rétablissement confirmé.
  Si Redis est indisponible, l'alerte critique est tentée immédiatement vers
  les destinataires de secours sans prétendre à une déduplication.
- `AuditFilamentIncidentNotifier` est un canal complémentaire réservé aux
  `technical_admin`. Il ne conditionne jamais SMTP et n'est pas tenté lorsque
  Redis ou MySQL sont indisponibles.
- `AuditAlertGuard` empêche toute récursion de notification ; les échecs de
  canal sont journalisés dans les logs techniques sans créer d'événement Audit.

Variables d'environnement associées (valeurs non secrètes dans
`.env.example`) : `AUDIT_ALERT_DEDUP_STORE`, `AUDIT_ALERT_REMINDER_SECONDS`,
`AUDIT_ALERT_MAILER`, `AUDIT_ALERT_FALLBACK_RECIPIENTS`.

### Commandes CLI d'exploitation Audit

Les commandes sont réservées à l'exécution Artisan locale ; aucun endpoint HTTP
ni permission métier supplémentaire n'est ajouté.

Convention commune des codes de sortie :

- `0` : commande exécutée avec succès (ou état `opérationnel` pour
  `audit:status`, ou `healthy`/`degraded` pour `audit:post-deploy`) ;
- `1` : commande exécutée mais résultat métier ou contrôle en échec (état
  `dégradé`/`indisponible` pour `audit:status`, contrôle obligatoire en échec
  pour `audit:check`, vérification/restauration refusée ou échouée, etc.) ;
- `2` : argument invalide (option, identifiant, connexion non autorisée) ou
  erreur d'exécution technique.

| Commande | Rôle | Codes de sortie |
|---|---|---|
| `php artisan audit:status` | Synthèse de l'état base, stockage Audit, déduplication, configuration des alertes, mailer et destinataires ; état affiché `opérationnel`, `dégradé` ou `indisponible`. | `0` si `opérationnel`, `1` si `dégradé` ou `indisponible`, `2` si le diagnostic ne peut pas s'exécuter. |
| `php artisan audit:check` | Contrôles détaillés indépendants (connexion, structure `activity_log`, lecture, store de déduplication, configuration, mailer, destinataires). | `0` si tous les contrôles obligatoires réussissent, `1` si au moins un contrôle obligatoire échoue, `2` si les contrôles ne peuvent pas s'exécuter. |
| `php artisan audit:find` | Recherche en lecture seule des événements Audit, triée par date décroissante. | `0` succès, `2` argument invalide ou erreur d'exécution (base indisponible, etc.). |
| `php artisan audit:incidents` | Affiche la limite de consultation : aucun historique persistant fiable n'est disponible ; les états de déduplication ne sont pas un historique. | `0`. |
| `php artisan audit:alert-test [--force]` | Envoie un incident de test `audit_alert_test` de manière synchrone après confirmation interactive ou avec `--force`, sans écriture Audit ni modification de l'état de déduplication. | `0` succès, `1` refus/confirmation absente/échec d'envoi ou aucun destinataire. |
| `php artisan audit:post-deploy [--json] [--strict] [--health-url=URL]` | Contrôles non destructifs après activation d'une release ; sortie lisible ou JSON. | `0` pour `healthy` ou `degraded`, `1` pour `failed`, `2` pour argument invalide ou erreur d'exécution. |

Options de `audit:find` :

- filtres : `--id`, `--event-uuid`, `--actor`, `--actor-type`, `--actor-id`,
  `--action`, `--resource-type`, `--resource-id`, `--subject-type`,
  `--subject-id`, `--outcome`, `--result`, `--from`, `--to`,
  `--correlation-id` ;
- pagination : `--limit` (1 à 100, défaut 25) et `--page` (défaut 1).

Les commandes de sauvegarde/restauration (`audit:backup`, `audit:backup-list`,
`audit:backup-verify`, `audit:restore`) sont documentées avec leurs codes de
sortie dans [`docs/audit-backup.md`](audit-backup.md). Les commandes de
diagnostic restent en lecture seule ; `audit:backup`, `audit:restore` et
`audit:alert-test` sont explicitement des opérations avec effets de bord.

La sortie de recherche n'affiche que l'identifiant, la date, l'action, le type et
l'identifiant d'acteur, le type et l'identifiant de ressource, le résultat, l'UUID
d'événement et le `correlation_id` ; les propriétés et métadonnées ne sont jamais
affichées.

### Contrôles post-déploiement

`php artisan audit:post-deploy` orchestre des contrôles structurés
(`id`, `category`, `status`, `required`, `summary`, `duration_ms`) sans écriture
dans `activity_log`, sans envoi SMTP, sans vidage de cache et sans modification
des clés Redis existantes.

- Obligatoires : application, environnement/configuration, mode maintenance,
  connexion et structure `activity_log`, migrations appliquées, lecture Audit,
  store de déduplication et verrous, configuration/mailer/destinataires
  d'alerte, panel Filament et autorisation `technical_admin`.
- Facultatifs : santé HTTP `/up` (`skipped` si le serveur n'est pas accessible
  depuis le contexte d'exécution) et connexion au backend de file d'attente
  (`warning` si indisponible). La présence réelle des workers n'est pas
  affirmée ; elle reste du ressort des scripts d'exploitation.

Statuts : `healthy` (tous les contrôles obligatoires réussissent et aucun
facultatif n'est en warning/skipped), `degraded` (au moins un facultatif en
warning, failed ou skipped sans échec obligatoire) et `failed` (au moins un
contrôle obligatoire échoue). Codes de sortie : `0` pour `healthy` ou
`degraded`, `1` pour `failed`, `2` pour argument invalide ou erreur
d'exécution. `--strict` élève les avertissements/échecs facultatifs en échec ;
un contrôle facultatif `skipped` non applicable reste distingué. `--json`
produit uniquement un JSON sur stdout ; `--health-url` permet de cibler une URL
de santé complète différente de `APP_URL/up`.

## Conservation et historique

Aucune purge automatique ou manuelle n'est activée :

- `config/activitylog.php` positionne `clean_after_days` à `null` : la commande
  `activitylog:clean` sans option `--days` refuse l'exécution ;
- l'action `clean_log` est remplacée par `DisabledActivityLogCleanupAction`,
  qui refuse toute exécution même avec `--days` et `--force` ;
- aucun événement du planificateur n'appelle ce nettoyage ;
- le modèle, ses builders, le query builder de base et les builders de
  connexion gardés refusent toute suppression Eloquent/SQL applicative.

La politique de rétention sera définie dans un ticket ultérieur. Aucune durée
uniforme n'est imposée à ce stade.

### Suppression exceptionnelle de la table

La méthode `down()` de la migration `create_activity_log_table` refuse
explicitement de supprimer la table `activity_log` afin qu'un rollback Laravel
standard ne détruise pas l'historique Audit.

Si une suppression devait un jour être exceptionnellement autorisée, la
procédure suivante est obligatoire :

1. décision formelle et validation explicite dans un ticket et une revue
   dédiés ;
2. sauvegarde ou archivage complet de la table `activity_log` hors base ;
3. intervention manuelle contrôlée sur la base cible, hors rollback Laravel
   standard et hors code applicatif ;
4. vérification post-opération et traçabilité de l'opération.

## Producteurs métier intégrés (LOT 4)

Les producteurs ci-dessous consomment exclusivement les contrats, DTO et enums
publics Audit (`AuditLogger`, `AuditTransactionManager`, `AuditEventData`,
`AuditActorType`, `AuditOutcome`, `AuditFailureReason`). Ils ne référencent ni
Spatie, ni `AuditActivity`, ni `activity_log`, ni les services internes Audit.

### Authentification et sessions

Points d’intégration :

- `App\Listeners\AuditAuthenticationListener`, découvert par la découverte
  native des listeners dans `app/Listeners/` ;
- `App\Support\Filament\Auth\AuditLogin`, page de connexion Filament utilisée
  par les deux panneaux via `PanelDefaults`, pour distinguer un refus d’accès
  au panneau d’un échec d’authentification sans conserver les identifiants.

Actions émises :

| Action | Déclencheur | Acteur / ressource | Motif d’échec | Métadonnées |
|---|---|---|---|---|
| `authentication.login_succeeded` | Événement `Illuminate\Auth\Events\Login` après authentification valide et accès au panneau autorisé | `user` + identifiant ; ressource `User` + identifiant | — | `source=web`, `operation=login` |
| `authentication.login_failed` | Événement `Failed` sur identifiants invalides ou refus d’accès au panneau | `anonymous`, sans `actorId` ni ressource utilisateur | `authentication_failed` ou `authorization_denied` | `source=web`, `operation=login` |
| `authentication.logout` | `Logout` Filament ou `CurrentDeviceLogout` d’une session invalidée par `AuthenticateSession` | `user` + identifiant ; ressource `User` + identifiant | — | `source=web`, `operation=logout` |
| `authentication.password_reset_succeeded` | Événement `Illuminate\Auth\Events\PasswordReset` émis par le callback Filament après mise à jour du mot de passe | `user` + identifiant ; ressource `User` + identifiant | — | `source=web`, `operation=password_reset` |

Garanties et limites :

- l’identifiant saisi, le mot de passe et tout cookie, jeton ou secret ne sont
  jamais lus pour construire l’événement et ne sont jamais enregistrés ;
- les échecs de connexion restent `anonymous` sans `actorId` ni ressource afin
  de ne pas exposer le compte testé ; le `failure_reason` distingue les
  identifiants invalides du refus d’accès au panneau ;
- un refus d’autorisation ordinaire (HTTP 403) ne produit pas d’événement
  d’échec d’authentification ;
- chaque tentative échouée produit un seul événement ; les connexions réussies,
  déconnexions et réinitialisations réussies en produisent également un seul ;
- le `correlation_id` est résolu par le logger depuis `AuditContext` (UUID de
  requête HTTP posé par `AssignAuditCorrelationId`, ou généré à défaut) et
  chaque événement persisté en porte un ;
- l’écriture est synchrone via `AuditLogger::record()`, sans transaction métier
  artificielle pour les événements de session ; une exception d’écriture est
  propagée ;
- si l’écriture Audit échoue après une connexion, la session est invalidée, les
  guards en mémoire sont oubliés et le cookie de mémorisation en attente est
  retiré avant propagation de l’erreur. La session n’étant pas une transaction
  SQL, son état ne peut pas être annulé par un rollback Audit ;
- si l’écriture Audit échoue pendant une déconnexion, l’exception est propagée
  (réponse d’erreur, sans faux succès) et le nettoyage local est tout de même
  terminé : guards oubliés, session invalidée, token CSRF renouvelé, cookie de
  mémorisation expiré et `remember_token` renouvelé par Laravel. Aucune ligne
  `authentication.logout` n’est écrite ;
- la demande de récupération de mot de passe n’est jamais auditée ; seule une
  réinitialisation réussie produit `authentication.password_reset_succeeded`,
  sans mot de passe, hash, jeton, lien, cookie ni adresse e-mail ;
- la page Filament de réinitialisation encadre l’opération native et l’écriture
  Audit dans une même transaction SQL : si l’écriture Audit échoue, l’exception
  est propagée et le mot de passe, le `remember_token` et le jeton restent
  inchangés (jeton non consommé). Les compteurs de limitation de tentatives ne
  sont pas annulés par le rollback SQL.

### Gestion des autorisations

| Action | Point d’émission | Acteur / ressource | Métadonnées |
|---|---|---|---|
| `authorization.role_assigned` | `RoleAssignmentService::assign()` | `user` authentifié ; ressource `User` cible | `source=web`, `operation=assign` |
| `authorization.role_changed` | `RoleAssignmentService::change()` | `user` authentifié ; ressource `User` cible | `source=web`, `operation=change` |
| `authorization.role_removed` | `RoleAssignmentService::remove()` | `user` authentifié ; ressource `User` cible | `source=web`, `operation=remove` |
| `authorization.role_assigned` | `BootstrapTechnicalAdminService::bootstrap()` via la commande CLI dédiée | `system` ; ressource `User` cible | `source=cli`, `operation=assign` |

- Le nom, le code et l’identifiant du rôle ne sont jamais enregistrés dans les
  métadonnées, ni les anciennes ou nouvelles valeurs.
- Les opérations ordinaires restent centralisées dans `RoleAssignmentService` ;
  Filament ne produit aucun événement Audit.
- `RoleAssignmentService` et le bootstrap sont encadrés par
  `AuditTransactionManager::run()` sur la connexion canonique Audit. Les
  verrouillages, contrôles d’autorisation, protections du dernier Administrateur
  technique, rollback et tentatives en cas d’erreur de concurrence sont
  conservés. Si l’écriture Audit échoue, la mutation du rôle est annulée.
- Aucun événement n’est produit pour les refus, y compris auto-modification,
  permission absente, cible déjà pourvue ou dépourvue de profil, ou bootstrap
  refusé.
- Chaque mutation effectivement validée produit un seul événement.

### Accès aux données sensibles

Ressource identifiée : `App\Domains\Employees\Models\EmployeeBankDetails` avec
son identifiant technique.

| Action | Point d’émission | Déclencheur | Acteur / ressource | Métadonnées |
|---|---|---|---|---|
| `sensitive_data.accessed` | `ManageEmployeeBankDetails::mount()` | Coordonnées bancaires existantes effectivement chargées à l’ouverture de la page dédiée | `user` ; ressource `EmployeeBankDetails` + identifiant | `source=web`, `operation=read` |
| `sensitive_data.updated` | `UpdateEmployeeBankDetails::execute()` | Création effective ou modification réelle des coordonnées bancaires | `user` ; ressource `EmployeeBankDetails` + identifiant | `source=web`, `operation=update` |

- Aucune valeur IBAN/BIC, aucun nom, contenu ou chemin n’est enregistré.
- `sensitive_data.accessed` n’est pas émis pour une page vide, les listes,
  `ViewEmployee`, `EditEmployee`, le profil salarié, ni pour le rechargement du
  formulaire après sauvegarde. L’écriture est synchrone ; si elle échoue, le
  formulaire n’est pas chargé et l’exception est propagée.
- `sensitive_data.updated` n’est pas émis lorsque les valeurs validées sont
  identiques aux valeurs existantes. La mutation et l’événement Audit partagent
  la même transaction contrôlée ; un échec Audit annule la sauvegarde.
- L’événement métier `EmployeeBankDetailsUpdated` existant reste un événement
  de domaine `ShouldDispatchAfterCommit` distinct ; il ne déclenche pas
  l’écriture Audit.

### Événements non intégrés à ce lot

- `user.created`, `user.updated`, `user.deactivated` et `user.reactivated` :
  aucune fonctionnalité applicative de création, modification, désactivation ou
  réactivation de compte n’existe. Les factories et seeders ne sont pas des
  producteurs métier. Ces événements seront intégrés dans les services ou
  actions du futur parcours de gestion des comptes, dans la même transaction
  que l’opération métier, sans écoute globale des événements Eloquent.
- `sensitive_data.downloaded` : aucune fonctionnalité de téléchargement,
  d’export ou de document RH n’existe. Le domaine `Documents` ne contient qu’un
  provider vide. Le futur producteur devra n’émettre qu’après autorisation et
  déclenchement effectif du téléchargement, avec le type de document et
  l’identifiant technique uniquement.
- Les synchronisations techniques des rôles, permissions et associations de
  rôles ne sont pas des attributions d’utilisateurs et ne produisent pas les
  événements d’autorisation ci-dessus.

## Consignes pour ajouter un événement depuis un domaine métier

1. Ne jamais importer `Spatie\Activitylog\*`, `AuditActivity`, les builders,
   services ou validateurs internes Audit.
2. Construire un `AuditEventData` avec le contrat public et les enums Audit :
   action normalisée `domaine.action`, acteur cohérent (`user` + `actorId`
   positif, ou `system`/`anonymous` sans `actorId`), ressource `subjectType` /
   `subjectId` cohérente, résultat et motif d'échec cohérents.
3. Utiliser uniquement les métadonnées autorisées (`source`, `operation`,
   `document_type`). Ne jamais passer de contenu métier, de diff Eloquent, de
   formulaire, de secret ou de message d'exception.
4. Pour une opération métier avec mutation SQL, l'encadrer avec
   `AuditTransactionManager::run()` en utilisant exclusivement la connexion
   `ConnectionInterface` reçue par la closure ; ne jamais appeler `run()` dans
   une transaction externe. Si une transaction externe existe, effectuer le
   rollback complet puis appeler `recordFailure()`. Pour un événement de
   session sans transaction métier (authentification), utiliser l'écriture
   synchrone `AuditLogger::record()` et propager les erreurs.
5. Ne jamais avaler une exception d'écriture Audit : laisser le rollback ou
   l'escalade se produire. Si l'événement d'échec ne peut pas être écrit, le
   signalement `critical` Laravel doit être conservé.
6. Ne jamais écrire directement dans `activity_log`, ne jamais modifier ou
   supprimer un événement existant, et ne jamais réintroduire de purge.
7. Ajouter les tests de comportement et d'architecture correspondants : règles
   d'intégrité, métadonnées, transaction/rollback, absence de contournement et
   isolation des domaines.
8. Toute nouvelle clé de métadonnée ou tout changement de contrat/configuration
   Audit doit être décidé explicitement dans le domaine Audit, documenté dans
   ce fichier et couvert par un test dédié.

## Sauvegarde et restauration Audit (LOT 5)

Le lot 5 ajoute la sauvegarde quotidienne complète chiffrée et signée vers
OVHcloud S3, la vérification distante, l'index signé et la restauration dans
une cible isolée. L'exploitation, les variables d'environnement, les clés, les
commandes, les modèles systemd et les limites de validation sont détaillés
dans [`docs/audit-backup.md`](audit-backup.md).

- Aucun mécanisme de purge, rétention ou suppression distante automatique
  n'est ajouté ; le versioning du bucket privé est obligatoire.
- Les opérations de sauvegarde et de restauration n'écrivent jamais dans
  `activity_log` et n'utilisent ni `AuditLogger` ni `AuditTransactionManager`.
- Les échecs sont signalés par le circuit d'alerte existant avec les codes
  `audit_backup_failed`, `audit_backup_verification_failed` et
  `audit_backup_restore_failed`.
- La restauration est toujours manuelle, refusée vers la base applicative ou
  un répertoire non isolé/non vide, et ne recrée jamais d'événement Audit
  absent de la sauvegarde.
- Les tests automatisés s'exécutent sur SQLite en mémoire avec un stockage S3
  simulé ; aucune validation réelle OVHcloud, MySQL/MariaDB native, systemd ou
  production n'a été effectuée.
- La connexion de restauration autorisée est `audit_restore` (nom de connexion
  Laravel) ; `rh_c2me_restore` est le nom de base par défaut de cette connexion.
  `--connection` ne peut pas désigner une autre connexion.
- Le détail des codes de sortie, de l'index absent, des limites de cohérence
  workers/requêtes et de la conservation indépendante des clés figure dans
  [`docs/audit-backup.md`](audit-backup.md).
