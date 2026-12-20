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
- statut du dossier : `status` (`active` / `inactive`, cast vers l’énumération `EmployeeStatus`).

La migration additive `2026_12_21_000002_rename_employee_administrative_columns.php` aligne les colonnes historiques `hire_date` et `establishment` sur `company_entry_date` et `establishment_name` (`VARCHAR(150)`, nullable), sans modifier les migrations de création.

Le modèle `Employee` ne contient volontairement aucune donnée contractuelle faisant autorité (emploi, statut professionnel, classification, niveau conventionnel, type de contrat, rémunération, périodes d’effet). Aucune colonne redondante n’a été ajoutée pour ces informations.

Les informations professionnelles issues des contrats ne sont pas affichées dans la fiche tant qu’aucun contrat public de consultation du domaine `Contracts` n’existe. Elles devront être lues exclusivement via un contrat public `Contracts/*Query` lors de RC-17 / RC-37, sans accès direct aux modèles du domaine `Contracts` et sans duplication dans `employees`.

La création d’un salarié ne crée et ne référence aucun compte utilisateur. Le lien explicite et sécurisé entre salarié et compte utilisateur reste hors périmètre RC-36 et relève de RC-16.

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

La validation est centralisée dans `Services/EmployeeValidator` : champs obligatoires, longueurs, date de naissance non future, format e-mail, code pays ISO à deux lettres, nombre de personnes à charge entier positif, format IBAN/BIC. Les actions refusent toute donnée `employee_number` ou `status` injectée manuellement.

`ActorResolver` exige un utilisateur authentifié (`App\Models\User`) et lève une `AuthorizationException` sinon. Les actions peuvent recevoir explicitement l’acteur ou résoudre l’utilisateur courant.

**Concurrence** : `UpdateEmployee`, `DeactivateEmployee` et `UpdateEmployeeBankDetails` rechargent les lignes dans leur transaction avec `lockForUpdate()`. La création bancaire initiale est sérialisée par le verrou du salarié et la contrainte unique sur `employee_id` est conservée. SQLite ne permettant pas de démontrer un verrouillage multi-connexions réel, la validation de ces scénarios reste à effectuer sur MySQL/MariaDB.

## 3. Autorisations

Les policies sont enregistrées dans `EmployeesServiceProvider::boot()` :

- `EmployeePolicy` pour `Employee` ;
- `EmployeeBankDetailsPolicy` pour `EmployeeBankDetails`, qui délègue aux capacités bancaires du salarié.

Les policies sont **fermées par défaut** : elles s’appuient sur des capacités Laravel `Gate` qui ne sont définies nulle part dans le domaine. Aucun rôle, aucune table de permissions et aucun service d’autorisation parallèle n’ont été créés. En l’état, sans intégration RC-1, tous les accès sont refusés.

Capacités attendues à fournir par RC-1 (via le mécanisme Laravel `Gate` ou une intégration équivalente) :

| Capacité `Gate` | Opération protégée |
|---|---|
| `employees.view` | Liste, recherche et consultation de la fiche (hors banque). |
| `employees.create` | Création d’un dossier salarié. |
| `employees.update` | Modification des informations administratives. |
| `employees.deactivate` | Désactivation sans suppression. |
| `employees.bank-details.view` | Consultation dédiée des coordonnées bancaires. |
| `employees.bank-details.update` | Modification des coordonnées bancaires. |

Les capacités bancaires sont distinctes des capacités générales : disposer de `employees.view` / `employees.update` ne donne aucun accès aux coordonnées bancaires. La page bancaire dédiée est protégée par la capacité bancaire et n’exige pas `employees.view` ; à l’inverse, les capacités bancaires seules ne donnent accès ni à la liste ni à la fiche personnelle. La suppression (`delete`) est toujours refusée par les policies.

**Blocage RC-1** : les profils Administrateur technique, Direction et Salarié ainsi que leurs permissions ne sont pas définis dans le socle (RC-1 ouvert). Aucun mapping de profils n’a été inventé. L’intégration attendue consiste à définir ces capacités dans le système d’autorisation RC-1 en respectant le besoin d’en connaître ; les policies et contrôles serveur existants s’appliqueront alors sans refonte.

**Protection des données personnelles (point ouvert RC-1)** : `employees.view` autorise aujourd’hui à la fois la consultation générale de la liste et la consultation détaillée de la fiche (identité, coordonnées personnelles, situation personnelle). Aucune nouvelle capacité `Gate` n’a été inventée dans RC-36 : la distinction éventuelle entre consultation générale et consultation des informations personnelles détaillées devra être définie dans RC-1, puis appliquée dans `EmployeePolicy` et les vues Filament concernées. En attendant, les policies restent fermées par défaut et aucun système d’autorisation parallèle n’est créé.

## 4. Audit et historique

Le service partagé `App\Shared\Audit` n’existe pas dans le socle actuel. Aucun système d’audit parallèle (table, log applicatif ou service local) n’a été créé.

Les actions sensibles émettent des événements métier immuables (`final readonly`) implémentant `ShouldDispatchAfterCommit`, avec l’identifiant du salarié, l’identifiant de l’auteur et un horodatage `CarbonImmutable` :

- `EmployeeCreated` ;
- `EmployeeUpdated` (liste des noms de champs modifiés, sans valeurs avant/après ; non émis lorsqu’aucune donnée ne change réellement) ;
- `EmployeeDeactivated` ;
- `EmployeeBankDetailsUpdated` (aucune valeur IBAN/BIC).

**Blocage Audit** : la persistance des traces avec auteur, horodatage, action et ressource n’est pas réalisée tant que le service partagé `Audit` n’est pas livré. L’intégration attendue est de consommer ces événements (ou de brancher les actions sur le contrat public du service partagé `Audit` lorsqu’il existera) pour enregistrer les opérations sans exposer les données bancaires ni les données personnelles inutiles. Le critère d’acceptation « opérations sensibles historisées » n’est donc pas entièrement validé à ce stade.

## 5. Interface Filament

La ressource `EmployeeResource` est découverte automatiquement dans `app/Domains/Employees/Filament/Resources/Employees/` par le mécanisme existant `DomainComponentDiscovery`.

- **Liste** (`ListEmployees`) : matricule, nom de naissance, nom d’usage, prénom(s), statut ; recherche par matricule et identité ; aucune donnée bancaire, aucune coordonnée personnelle détaillée.
- **Création** (`CreateEmployee`) : passe par `CreateEmployee` ; le matricule est affiché en lecture seule et généré automatiquement.
- **Consultation** (`ViewEmployee`) : infolist des informations administratives ; aucune coordonnée bancaire ; actions modifier, désactiver (sans suppression) et lien conditionnel vers la page bancaire.
- **Modification** (`EditEmployee`) : passe par `UpdateEmployee` ; matricule non modifiable.
- **Coordonnées bancaires** (`ManageEmployeeBankDetails`, route `/{record}/bank-details`) : page séparée, accessible avec la capacité de consultation bancaire sans exiger `employees.view`. Sans la capacité de modification, les champs sont désactivés et l’action d’enregistrement absente ; la sauvegarde appelle toujours `UpdateEmployeeBankDetails`, qui contrôle à nouveau l’autorisation côté serveur.
- **Désactivation** : action Filament `deactivate` autorisée par policy et déléguée à `DeactivateEmployee` ; aucune action de suppression n’est exposée.

Les règles métier et validations ne sont pas dupliquées dans les composants Filament : les pages délèguent aux actions serveur.

**Données sensibles et journalisation** : le domaine n’écrit aucune valeur IBAN/BIC dans les logs applicatifs et les requêtes SQL utilisent les valeurs chiffrées par les casts. Les valeurs bancaires en clair ne sont chargées dans l’état du formulaire Livewire que pour les utilisateurs autorisés à consulter ou modifier la page bancaire dédiée ; aucun mécanisme de debug ne doit journaliser cet état.

## 6. Tests et qualité

Les tests du domaine sont dans `tests/Feature/Employees/` :

- `EmployeeNumberAndLifecycleTest` : création sans compte utilisateur, séquence `0001`/`0002`/`0003`, passage à `10000`, unicité en base, immutabilité (`save()`, `saveQuietly()`, mise à jour de masse), refus du générateur hors transaction, rollback de séquence en cas d’échec, verrouillage SQL MySQL, conservation du dossier et des coordonnées après désactivation, refus de suppression physique et événement de désactivation unique ;
- `EmployeeManagementTest` : validation serveur, rejet du matricule manuel, mise à jour administrative, absence d’événement sans changement réel, rechargement de l’état en base, absence puis ajout des coordonnées bancaires, chiffrement/hygiène de sérialisation, `employee_id` non assignable en masse, unicité bancaire, validation bancaire, refus des accès non autorisés, capacités bancaires distinctes, protection des données personnelles en sérialisation, absence de journalisation IBAN/BIC en clair, événements d’audit ;
- `EmployeeAuthorizationTest` : policies fermées par défaut, capacités distinctes, refus HTTP 403 des routes Filament non autorisées, page bancaire protégée, capacités bancaires seules sans accès aux données personnelles ;
- `EmployeeFilamentResourceTest` : découverte de la ressource, liste/recherche sans fuite bancaire, création via action et matricule automatique, consultation/modification, action de désactivation sans suppression, page bancaire en consultation seule ou modification.

Commandes de vérification :

```powershell
php artisan test --do-not-cache-result
composer analyse
vendor\bin\pint --test
```

## 7. Points ouverts et limites

- Intégration des capacités d’autorisation à définir dans RC-1 ; en attendant, les policies refusent tout accès.
- Séparation éventuelle entre consultation générale et consultation des informations personnelles détaillées à définir dans RC-1 ; `employees.view` couvre encore les deux aujourd’hui.
- Persistance d’audit via le service partagé `Audit` à brancher quand il sera disponible ; les événements d’audit sont prêts et testés.
- Affichage éventuel des informations professionnelles via un contrat public `Contracts/*Query` à créer dans RC-17 / RC-37 ; aucune donnée contractuelle n’est dupliquée dans `employees`.
- Lien salarié / compte utilisateur et cycle de vie des comptes laissés hors périmètre RC-36 (RC-16).
- Concurrence réelle du verrouillage `lockForUpdate()` à valider sur MariaDB/MySQL en dehors de SQLite `:memory:`.
- Validation des migrations et du chiffrement sur la MariaDB de l’environnement cible encore à effectuer ; la migration additive a été vérifiée localement sur SQLite et MySQL 8.4.11.
- Migration additive `2026_12_21_000001_replace_employee_bank_details_foreign_key.php` créée et testée sur SQLite et MySQL 8.4.11 : conservation des données vérifiée lors des opérations `up()` et `down()` et refus de suppression d’un salarié possédant des coordonnées bancaires vérifié sous `RESTRICT`. Elle n’a pas encore été exécutée sur le staging ; sa validation sur la MariaDB de l’environnement cible reste à effectuer. Les requêtes SQL directes ou via le Query Builder de base restent hors de la protection Eloquent pour la suppression et la modification du matricule.
