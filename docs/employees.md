# Dossier salarié — domaine `Employees` (RC-36)

Documentation technique de l’implémentation RC-36 : modèles, migrations, actions métier, autorisations, audit et interface Filament du dossier administratif des salariés.

> **Périmètre** : RC-36 couvre le dossier administratif du salarié dans `app/Domains/Employees/`. Les comptes utilisateurs et leur cycle de vie relèvent de RC-16 ; les contrats, avenants et informations contractuelles de RC-17 / RC-37 ; les documents de RC-12 ; les notifications de RC-13 ; la paie de RC-10. Aucun de ces périmètres n’est implémenté ici.

## 1. Modèles et migrations

Les migrations sont découvertes automatiquement depuis `app/Domains/Employees/Database/Migrations/`.

### 1.1 Table `employees` et modèle `Employee`

Champs gérés :

- identité : `employee_number` (matricule unique), `birth_name`, `usage_name` (facultatif), `first_names`, `birth_date`, `birth_place` ;
- coordonnées : `address`, `address_complement` (facultatif), `postal_code`, `city`, `country_code` (ISO alpha-2), `personal_phone`, `personal_email` ;
- situation personnelle : `marital_status`, `dependents_count` ;
- informations administratives : `company_entry_date`, `establishment_name` (facultatif, 150 caractères maximum) ;
- statut du dossier : `status` (`active` / `inactive`, cast vers l’énumération `EmployeeStatus`) ;
- compte utilisateur associé : `user_id` nullable et unique, clé étrangère vers `users.id` avec `nullOnDelete()`.

La migration additive `2026_12_21_000002_rename_employee_administrative_columns.php` aligne les colonnes historiques `hire_date` et `establishment` sur `company_entry_date` et `establishment_name` (`VARCHAR(150)`, nullable), sans modifier les migrations de création.

La migration additive RC-243 `2026_12_21_000003_add_user_id_to_employees_table.php` ajoute `employees.user_id` sans modifier les migrations existantes. La colonne est nullable : un salarié peut exister sans compte utilisateur et aucun compte, profil ou lien n’est créé automatiquement pour les données existantes. L’unicité garantit qu’un utilisateur n’est associé qu’à un seul salarié ; `nullOnDelete()` préserve le dossier si un compte utilisateur est supprimé. `user_id` n’est pas `fillable`, est interdit dans les payloads `CreateEmployee` / `UpdateEmployee` et est bloqué dans les mises à jour de masse du builder. Relations Eloquent : `Employee::user()` (`BelongsTo`) et `User::employee()` (`HasOne`).

Le modèle `Employee` ne contient volontairement aucune donnée contractuelle faisant autorité (emploi, statut professionnel, classification, niveau conventionnel, type de contrat, rémunération, périodes d’effet). Aucune colonne redondante n’a été ajoutée pour ces informations.

Les informations professionnelles issues des contrats ne sont pas affichées dans la fiche tant qu’aucun contrat public de consultation du domaine `Contracts` n’existe. Elles devront être lues exclusivement via un contrat public `Contracts/*Query` lors de RC-17 / RC-37, sans accès direct aux modèles du domaine `Contracts` et sans duplication dans `employees`.

La création d’un salarié ne crée et ne référence aucun compte utilisateur. L’association facultative avec un compte existant est gérée exclusivement par `EmployeeAccountManager` (voir section 2), sans jamais modifier le profil de l’utilisateur.

Les attributs personnels détaillés sont exclus de la sérialisation Eloquent générique (`toArray()` / JSON) par défaut. Les formulaires et infolists Filament continuent de lire les attributs via `attributesToArray()` et restent fonctionnels ; toute future API ou export devra passer par une représentation explicite et autorisée.

### 1.2 Table `employee_bank_details` et modèle `EmployeeBankDetails`

La relation `Employee::bankDetails()` est un `hasOne` facultatif : un salarié peut ne pas avoir de coordonnées bancaires.

- `employee_id` : clé étrangère unique vers `employees`, non assignable en masse (`fillable` limité à `iban` et `bic`) ;
- `iban` et `bic` : stockés via les casts Laravel `encrypted` (`Crypt`), donc chiffrés en base avec la clé applicative ;
- attributs `iban` et `bic` masqués (`#[Hidden]`) pour éviter leur sérialisation ou exposition accidentelle ;
- aucune journalisation, aucun événement d’audit et aucune vue générale n’exposent les valeurs IBAN/BIC en clair.

Un salarié ne peut pas être supprimé physiquement par Eloquent : le modèle `Employee` et son builder Eloquent refusent `delete()`, `deleteQuietly()`, `forceDelete()` et les suppressions de masse, et la désactivation reste le mécanisme normal de sortie du dossier. La migration initiale `2026_12_20_000003_create_employee_bank_details_table.php` crée la clé étrangère `employee_bank_details.employee_id` avec `cascadeOnDelete()` ; la migration additive `2026_12_21_000001_replace_employee_bank_details_foreign_key.php` la remplace par une contrainte `RESTRICT`, et sa méthode `down()` restaure `CASCADE`. Lorsque cette migration est appliquée, la suppression physique d’un salarié possédant des coordonnées bancaires est donc également bloquée au niveau de la base. Les protections Eloquent restent complémentaires ; les requêtes SQL directes et le Query Builder restent une limite des protections applicatives.

### 1.3 Table `employee_number_sequences` et attribution des matricules

La table dédiée `employee_number_sequences` contient une ligne unique (`id = 1`) initialisée à `last_number = 0` par migration. Le service `EmployeeNumberGenerator` :

1. refuse explicitement tout appel hors transaction active (`DB::connection()->transactionLevel() < 1`) ;
2. lit la ligne avec `lockForUpdate()` ;
3. incrémente `last_number` ;
4. formate le numéro avec `str_pad(..., 4, '0', STR_PAD_LEFT)` (minimum quatre chiffres, sans plafond à `9999`).

`CreateEmployee` ouvre une transaction SQL englobant l’incrément de séquence et l’insertion du salarié : en cas d’échec de création, les deux opérations sont annulées. Le matricule est stocké en chaîne, n’est jamais dérivé de `MAX(employee_number) + 1`, n’est jamais réutilisé après désactivation et reste indépendant de l’identifiant technique `id`.

Le matricule n’est jamais accepté depuis une saisie manuelle : il est exclu des champs `fillable`, interdit par la validation des actions (`prohibited`), affiché en lecture seule dans Filament et protégé contre la modification par le modèle (`save()`, `saveQuietly()`, `updateQuietly()`), par une garde `updating` (`LogicException`), par le builder Eloquent pour les mises à jour de masse (`update()`) et par l’index unique de la base. Les mises à jour SQL directes ou via le Query Builder de base restent une limite connue hors du périmètre de protection Eloquent.

> **Concurrence et SQL** : les tests s’exécutent sur SQLite `:memory:`. SQLite ne fournit pas de verrouillage de ligne représentatif avec `lockForUpdate()` ; les tests vérifient le verrouillage SQL généré pour la grammaire MySQL (`FOR UPDATE`), l’unicité et l’atomicité transactionnelle, mais ne démontrent pas une concurrence réelle multi-connexions MySQL/MariaDB. La validation réelle de la concurrence reste à faire sur l’environnement MariaDB/MySQL cible.

## 2. Actions métier et validation

Les actions se trouvent dans `app/Domains/Employees/Actions/` et portent la logique d’autorisation et de validation côté serveur :

| Action | Rôle |
|---|---|
| `CreateEmployee` | Autorise, valide les données administratives, génère le matricule dans la transaction de création et crée le salarié actif. |
| `UpdateEmployee` | Autorise, valide une mise à jour partielle ou complète des informations administratives, recharge le salarié sous verrou dans la transaction, calcule les champs réellement modifiés à partir de l’état en base et met à jour le salarié sans toucher au matricule ni au statut. Aucune sauvegarde ni aucun événement n’est émis si aucun champ ne change. |
| `DeactivateEmployee` | Autorise, recharge le salarié sous verrou, passe le statut à `inactive` sans suppression du dossier, de ses données ni de ses coordonnées bancaires. Une désactivation déjà réalisée ne produit ni nouvelle écriture ni nouvel événement. |
| `UpdateEmployeeBankDetails` | Autorise spécifiquement l’accès bancaire, valide et normalise IBAN/BIC (majuscules, espaces retirés, format contrôlé), verrouille le salarié puis l’enregistrement bancaire dans la transaction, puis crée ou met à jour l’enregistrement bancaire unique. |

Le service `Services/EmployeeAccountManager` gère l’association et la dissociation `User` / `Employee` (`attach()`, `detach()`). Il exige la permission globale `employees.update` via `EmployeePolicy::manageAccount`, utilise une transaction avec verrouillage de l’employé et de l’utilisateur, refuse les doubles associations, vérifie l’existence de l’utilisateur et ne modifie jamais son profil. Aucune interface Filament d’association n’est exposée.

La validation est centralisée dans `Services/EmployeeValidator` : champs obligatoires, longueurs, date de naissance non future, format e-mail, code pays ISO à deux lettres, nombre de personnes à charge entier positif, format IBAN/BIC. Les actions refusent toute donnée `employee_number`, `user_id` ou `status` injectée manuellement.

`ActorResolver` exige un utilisateur authentifié (`App\Models\User`) et lève une `AuthorizationException` sinon. Les actions peuvent recevoir explicitement l’acteur ou résoudre l’utilisateur courant.

**Concurrence** : `UpdateEmployee`, `DeactivateEmployee` et `UpdateEmployeeBankDetails` rechargent les lignes dans leur transaction avec `lockForUpdate()`. La création bancaire initiale est sérialisée par le verrou du salarié et la contrainte unique sur `employee_id` est conservée. SQLite ne permettant pas de démontrer un verrouillage multi-connexions réel, la validation de ces scénarios reste à effectuer sur MySQL/MariaDB.

## 3. Autorisations

Les policies sont enregistrées dans `EmployeesServiceProvider::boot()` :

- `EmployeePolicy` pour `Employee` ;
- `EmployeeBankDetailsPolicy` pour `EmployeeBankDetails`, qui délègue aux capacités bancaires du salarié.

Depuis RC-243 (LOT 3), les policies consomment le contrat public `App\Shared\Authorization\Contracts\AuthorizationService` via injection de dépendance. Elles ne connaissent ni les modèles `Role` / `Permission` ni l’implémentation Eloquent. Les permissions sont déclarées par le domaine dans `EmployeesServiceProvider::boot()` auprès de `PermissionRegistrar` et enregistrées en base par les seeders RC-243.

Permissions du domaine :

| Permission | Opération protégée | Sensible |
|---|---|---:|
| `employees.view` | Liste, recherche et consultation de la fiche (hors banque). | Non |
| `employees.self.view` | Consultation de son propre dossier salarié associé au compte authentifié. | Non |
| `employees.create` | Création d’un dossier salarié. | Non |
| `employees.update` | Modification des informations administratives. | Non |
| `employees.deactivate` | Désactivation sans suppression. | Non |
| `employees.bank-details.view` | Consultation dédiée des coordonnées bancaires. | Oui |
| `employees.bank-details.update` | Modification des coordonnées bancaires. | Oui |

Les capacités bancaires restent distinctes des capacités générales : disposer de `employees.view` / `employees.update` ne donne aucun accès aux coordonnées bancaires. La page bancaire dédiée est protégée par la capacité bancaire et n’exige pas `employees.view` ; à l’inverse, les capacités bancaires seules ne donnent accès ni à la liste ni à la fiche personnelle. La suppression (`delete`) est toujours refusée par les policies.

Les contrôles d’autorisation sont exécutés côté serveur par les policies, les actions métier et les contrôles Filament. Les tests utilisent les profils et permissions persistés réels (Direction, Administrateur technique, Salarié) ; aucun contournement par `Gate::define()` n’est utilisé pour simuler un droit. Voir [`docs/authorization.md`](authorization.md) pour le mécanisme complet.

**Périmètre individuel** : `employees.view` reste la permission globale de consultation. Le profil Direction la possède et n’est jamais limité à un éventuel dossier associé à son compte. Le profil `employee` possède uniquement `employees.self.view` et jamais `employees.view`. `EmployeePolicy::view()` autorise un salarié uniquement si la permission `employees.self.view` est active et si `employee.user_id` correspond à son compte authentifié ; sans association, l’accès est refusé. Les modifications, la désactivation et les données bancaires restent exclusivement globales : aucune permission `employees.self.update` ni capacité bancaire personnelle n’existe. `EmployeeBuilder::visibleTo(User $user)` applique explicitement le périmètre (`employees.view` → tous, `employees.self.view` → son seul `user_id`, sinon aucun résultat), sans scope Eloquent global susceptible de masquer les données à la Direction.

## 4. Audit et historique

Le domaine Audit partagé `App\Shared\Audit` est implémenté (voir [`docs/audit.md`](audit.md)). Le domaine Employees ne maintient aucun système d’audit parallèle (table, log applicatif ou service local).

Les actions sensibles émettent des événements métier immuables (`final readonly`) implémentant `ShouldDispatchAfterCommit`, avec l’identifiant du salarié, l’identifiant de l’auteur et un horodatage `CarbonImmutable` :

- `EmployeeCreated` ;
- `EmployeeUpdated` (liste des noms de champs modifiés, sans valeurs avant/après ; non émis lorsqu’aucune donnée ne change réellement) ;
- `EmployeeDeactivated` ;
- `EmployeeBankDetailsUpdated` (aucune valeur IBAN/BIC).

**Intégration Audit** : les opérations d’association et de dissociation de compte et de consultation ou modification des coordonnées bancaires sont journalisées via les contrats publics du domaine Audit (`AuditLogger`, `AuditTransactionManager`), sans exposer les valeurs IBAN/BIC. Les événements `EmployeeCreated`, `EmployeeUpdated`, `EmployeeDeactivated` et `EmployeeBankDetailsUpdated` restent émis après commit ; leur consommation par un listener Audit dédié n’est pas encore mise en place. Aucun système d’audit parallèle n’est créé.

## 5. Interface Filament

La ressource `EmployeeResource` est découverte automatiquement dans `app/Domains/Employees/Filament/Resources/Employees/` par le mécanisme existant `DomainComponentDiscovery`.

- **Liste** (`ListEmployees`) : matricule, nom de naissance, nom d’usage, prénom(s), statut ; recherche par matricule et identité ; aucune donnée bancaire, aucune coordonnée personnelle détaillée.
- **Création** (`CreateEmployee`) : passe par `CreateEmployee` ; le matricule est affiché en lecture seule et généré automatiquement.
- **Consultation** (`ViewEmployee`) : infolist des informations administratives ; aucune coordonnée bancaire ; actions modifier, désactiver (sans suppression) et lien conditionnel vers la page bancaire.
- **Modification** (`EditEmployee`) : passe par `UpdateEmployee` ; matricule non modifiable.
- **Coordonnées bancaires** (`ManageEmployeeBankDetails`, route `/{record}/bank-details`) : page séparée, accessible avec la capacité de consultation bancaire sans exiger `employees.view`. Sans la capacité de modification, les champs sont désactivés et l’action d’enregistrement absente ; la sauvegarde appelle toujours `UpdateEmployeeBankDetails`, qui contrôle à nouveau l’autorisation côté serveur.
- **Désactivation** : action Filament `deactivate` autorisée par policy et déléguée à `DeactivateEmployee` ; aucune action de suppression n’est exposée.

### Espace Salarié

Le panel Salarié (`/employee`) contient la page en lecture seule `/employee/mon-dossier` (`App\Domains\Employees\Filament\Portal\Pages\EmployeeProfile`), enregistrée explicitement dans `EmployeePanelProvider` et donc absente du panel Administration. Elle exige `employees.self.view` via `EmployeePolicy::viewOwnProfile`, récupère uniquement l’`Employee` associé à l’utilisateur authentifié sans accepter d’identifiant depuis l’URL ou le navigateur, n’affiche aucune donnée bancaire et affiche un état explicite lorsqu’aucun dossier n’est associé. Aucune modification personnelle n’est possible au LOT 5.

Les règles métier et validations ne sont pas dupliquées dans les composants Filament : les pages délèguent aux actions serveur.

**Données sensibles et journalisation** : le domaine n’écrit aucune valeur IBAN/BIC dans les logs applicatifs et les requêtes SQL utilisent les valeurs chiffrées par les casts. Les valeurs bancaires en clair ne sont chargées dans l’état du formulaire Livewire que pour les utilisateurs autorisés à consulter ou modifier la page bancaire dédiée ; aucun mécanisme de debug ne doit journaliser cet état.

## 6. Tests et qualité

Les tests du domaine sont dans `tests/Feature/Employees/` :

- `EmployeeNumberAndLifecycleTest` : création sans compte utilisateur, séquence `0001`/`0002`/`0003`, passage à `10000`, unicité en base, immutabilité (`save()`, `saveQuietly()`, mise à jour de masse), refus du générateur hors transaction, rollback de séquence en cas d’échec, verrouillage SQL MySQL, conservation du dossier et des coordonnées après désactivation, refus de suppression physique et événement de désactivation unique ;
- `EmployeeManagementTest` : validation serveur, rejet du matricule manuel, mise à jour administrative, absence d’événement sans changement réel, rechargement de l’état en base, absence puis ajout des coordonnées bancaires, chiffrement/hygiène de sérialisation, `employee_id` non assignable en masse, unicité bancaire, validation bancaire, refus des accès non autorisés, capacités bancaires distinctes, protection des données personnelles en sérialisation, absence de journalisation IBAN/BIC en clair, événements d’audit ;
- `EmployeeAuthorizationTest` : refus par défaut, capacités bancaires distinctes, permissions réelles des profils Direction / Administrateur technique / Salarié, refus HTTP 403 des routes Filament non autorisées, page bancaire protégée, capacités bancaires seules sans accès aux données personnelles ;
- `EmployeeFilamentResourceTest` : découverte de la ressource, liste/recherche sans fuite bancaire, création via action et matricule automatique, consultation/modification, action de désactivation sans suppression, page bancaire en consultation seule ou modification ;
- `EmployeeUserAssociationTest` : relations `User::employee()` / `Employee::user()`, association facultative, unicité et clé étrangère, `nullOnDelete`, refus des mises à jour de masse et payloads `user_id`, périmètre `EmployeeAccountManager` (permission, doublons, utilisateur inexistant, transaction, absence de changement de profil) ;
- `EmployeePersonalScopeTest` : permission `employees.self.view`, consultation exclusive de son dossier, refus des accès horizontaux et actions serveur directes, salarié sans dossier, salarié sans permission, Direction non limitée, Administrateur technique sans droit métier, scope `visibleTo()` et requête de ressource ;
- `EmployeeUserMigrationTest` : migration additive `employees.user_id`, rollback SQLite en mémoire et conservation des utilisateurs et salariés existants.

Commandes de vérification :

```powershell
php artisan test --do-not-cache-result
composer analyse
vendor\bin\pint --test
```

## 7. Points ouverts et limites

- Aucune capacité `employees.self.update`, aucune modification personnelle et aucune permission bancaire personnelle ne sont définies au LOT 5 ; toute évolution nécessitera une décision de ticket explicite et un périmètre de champs validé.
- La consommation des événements `EmployeeCreated`, `EmployeeUpdated`, `EmployeeDeactivated` et `EmployeeBankDetailsUpdated` par un listener Audit dédié reste à mettre en place ; les événements sont prêts et testés, et les opérations bancaires et de compte disposent déjà de leur journalisation via les contrats publics Audit.
- Affichage éventuel des informations professionnelles via un contrat public `Contracts/*Query` à créer dans RC-17 / RC-37 ; aucune donnée contractuelle n’est dupliquée dans `employees`.
- L’association `User` / `Employee` est gérée par le service `EmployeeAccountManager`, sans interface d’administration dans Filament au LOT 5 ; la gestion administrative des habilitations relève du LOT 6.
- La migration `employees.user_id` a été vérifiée sur SQLite `:memory:` (up/down et conservation des lignes). Sa validation d’exécution sur MariaDB/MySQL réel reste à effectuer ; le type `foreignId`, l’index unique nullable et `nullOnDelete()` sont compatibles avec la cible MariaDB.
- Concurrence réelle de l’association `EmployeeAccountManager` et du verrouillage `lockForUpdate()` à valider sur MariaDB/MySQL ; les tests vérifient la transaction, les refus applicatifs, la contrainte unique et la clé étrangère sur SQLite.
- Concurrence réelle du verrouillage `lockForUpdate()` à valider sur MariaDB/MySQL en dehors de SQLite `:memory:`.
- Validation des migrations et du chiffrement sur la MariaDB de l’environnement cible encore à effectuer ; la migration additive a été vérifiée localement sur SQLite et MySQL 8.4.11.
- Migration additive `2026_12_21_000001_replace_employee_bank_details_foreign_key.php` créée et testée sur SQLite et MySQL 8.4.11 : conservation des données vérifiée lors des opérations `up()` et `down()` et refus de suppression d’un salarié possédant des coordonnées bancaires vérifié sous `RESTRICT`. Elle n’a pas encore été exécutée sur le staging ; sa validation sur la MariaDB de l’environnement cible reste à effectuer. Les requêtes SQL directes ou via le Query Builder de base restent hors de la protection Eloquent pour la suppression et la modification du matricule.
