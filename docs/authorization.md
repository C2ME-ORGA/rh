# Autorisations — socle `Shared\Authorization` (RC-243)

Documentation technique du socle d’autorisation RC-243 : profils, permissions, synchronisation, intégration Laravel Gate, Policies, administration Filament et règles de test.

> **Périmètre actuel** : les LOT 1 à 6.2 de RC-243 sont implémentés. Les panels Filament Administration et Salarié sont créés et protégés par profil (voir [`docs/filament.md`](filament.md)). Le profil Salarié est associé de façon facultative à un dossier `Employee` et ne peut consulter que le sien via `employees.self.view` et la page `/employee/mon-dossier`. Le LOT 6.2 expose dans le panel Administration la consultation en lecture seule des profils (`RoleResource`) et des permissions (`PermissionResource`), ainsi que la consultation et la mutation des attributions de profils système (`UserRoleAssignmentResource`) via `RoleAssignmentService` et les permissions `authorization.*`.

## 1. Vue d’ensemble

Le socle est centralisé dans `app/Shared/Authorization`. Il ne référence aucun domaine métier et s’appuie sur six responsabilités :

| Élément | Rôle |
|---|---|
| `Contracts\AuthorizationService` | Contrat public de vérification d’une permission ou d’un profil et de déclenchement d’un refus Laravel. |
| `Contracts\PermissionRegistrar` | Contrat public permettant aux domaines de déclarer leurs permissions. |
| `PermissionRegistry` | Liste blanche en mémoire des permissions déclarées pendant le cycle applicatif. |
| `EloquentAuthorizationService` | Implémentation Eloquent qui vérifie registre, base et attribution au profil. |
| `PermissionSynchronizer`, `RoleSynchronizer`, `RolePermissionSynchronizer` | Synchronisation idempotente des permissions, profils système et attributions explicites. |
| `RoleAssignmentService` | Point d’entrée métier transactionnel pour attribuer, changer ou retirer le profil système d’un autre utilisateur, avec protection de l’auto-modification et du dernier Administrateur technique. |
| `BootstrapTechnicalAdminService` | Initialisation contrôlée du premier Administrateur technique, distincte du service d’attribution et utilisée par la commande CLI dédiée. |
| `SystemRoleLock` | Verrouillage et contrôle de cohérence communs d’un profil système dans une transaction. |
| `AuthorizationServiceProvider` | Enregistre les services, collecte les déclarations et branche Laravel Gate. |

Les modèles Eloquent `Role` et `Permission` sont internes au socle. Les domaines ne doivent jamais les utiliser directement : ils consomment les contrats publics et laissent les Policies porter les règles de périmètre.

## 2. Profils système et matrice

Un utilisateur possède au maximum un profil, via `users.role_id`. Un utilisateur sans profil est refusé.

| Code | Libellé |
|---|---|
| `technical_admin` | Administrateur technique |
| `management` | Direction |
| `employee` | Salarié |

Règle de décision : une permission n’est autorisée que si elle est **déclarée dans le registre**, **présente en base** et **attribuée au profil de l’utilisateur**. Toute autre combinaison est refusée.

Les profils système sont créés par `Database\Seeders\Authorization\RoleSeeder`. Leur code et leur statut `is_system` sont immuables, et leur suppression est refusée par le modèle `Role`. La matrice est définie dans `SystemRoleMatrix` ; toute évolution de cette matrice relève d’une décision de ticket explicite.

Matrice validée pour les permissions métier `Employees` : l’Administrateur technique n’a aucune permission `employees.*`, la Direction conserve les six permissions globales `employees.*` (dont la consultation et la modification bancaires), et le profil `employee` possède uniquement `employees.self.view`. Il ne possède ni `employees.view`, ni capacité de modification personnelle, ni permission bancaire personnelle.

## 3. Déclarer une nouvelle permission

Une permission appartient au domaine qui porte la fonctionnalité. Elle se déclare dans le `boot()` du provider du domaine, avec le contrat `PermissionRegistrar` et un objet `PermissionDefinition` :

```php
use App\Shared\Authorization\Contracts\PermissionRegistrar;
use App\Shared\Authorization\Data\PermissionDefinition;

public function boot(PermissionRegistrar $permissions): void
{
    $permissions->register(
        new PermissionDefinition(
            code: 'employees.view',
            name: 'Consulter les salariés',
            domain: 'employees',
            description: 'Accéder à la liste et aux dossiers des salariés.',
            isSensitive: false,
        ),
    );
}
```

Règles de déclaration :

- le code suit strictement `domain.action`, en minuscules, avec segments séparés par des points et tirets autorisés (`employees.bank-details.view`) ;
- `domain` doit correspondre exactement au premier segment du code ;
- le libellé ne peut pas être vide ;
- une permission sensible est explicitement marquée `isSensitive: true` ;
- un code déjà déclaré dans le même cycle lève une `LogicException` ;
- une déclaration ne crée aucune ligne en base et n’attribue jamais de droit à un profil ou un utilisateur.

Le modèle `Permission` revalide la cohérence code, domaine, libellé et sensibilité lors de sa persistance Eloquent.

## 4. Synchroniser le registre et la base

Les déclarations sont chargées au démarrage de l’application par les providers. Le seeder `Database\Seeders\Authorization\AuthorizationSeeder` orchestre :

1. `RoleSeeder` : profils système ;
2. `PermissionSeeder` : synchronisation des permissions déclarées ;
3. `RolePermissionSeeder` : matrice explicite des profils système.

Dans un environnement maîtrisé et après validation des migrations, la synchronisation peut être lancée avec :

```powershell
php artisan db:seed --class="Database\Seeders\Authorization\AuthorizationSeeder"
```

Ne jamais exécuter cette commande sur une base réelle sans autorisation du ticket et sans vérifier l’environnement cible.

Comportement de la synchronisation :

- `PermissionSynchronizer` crée les permissions déclarées absentes ;
- il met à jour uniquement `name` et `description` des permissions existantes ;
- il refuse une incohérence de code, de domaine ou de sensibilité sans mise à jour partielle ;
- il ne supprime jamais une permission historique absente du registre ;
- il retourne ces permissions non déclarées et `PermissionSeeder` les signale par un avertissement ;
- `RolePermissionSynchronizer` applique strictement la matrice des profils système et exige que chaque permission soit déclarée et présente en base ;
- aucun seeder n’attribue de profil à un utilisateur.

La source de vérité reste le registre des déclarations et la matrice explicite ; les seeders ne doivent pas contenir une liste parallèle de permissions.

## 5. Utiliser `AuthorizationService`

Les domaines injectent le contrat public, jamais `EloquentAuthorizationService`, `Role` ni `Permission` :

```php
use App\Models\User;
use App\Shared\Authorization\Contracts\AuthorizationService;

final class EmployeePolicy
{
    public const string ABILITY_VIEW = 'employees.view';

    public function __construct(
        private readonly AuthorizationService $authorization,
    ) {}

    public function viewAny(User $user): bool
    {
        return $this->authorization->hasPermission($user, self::ABILITY_VIEW);
    }
}
```

API disponible :

- `hasPermission(User $user, string $permission): bool` : vérification booléenne ;
- `authorize(User $user, string $permission): void` : lève `Illuminate\Auth\Access\AuthorizationException` en cas de refus ;
- `hasRole(User $user, string $roleCode): bool` : vérification ponctuelle du profil, à réserver aux règles qui dépendent réellement du profil et non à du contrôle d’accès métier codé en dur.

## 6. Gates Laravel

`AuthorizationServiceProvider::boot()` enregistre un unique `Gate::before()`. Pour toute ability valide au format `domain.action`, Laravel Gate délègue la décision à `AuthorizationService::hasPermission()`.

Aucune déclaration manuelle de Gate n’est nécessaire par permission :

```php
$user->can('employees.view');
Gate::forUser($user)->allows('employees.bank-details.view');
Gate::forUser($user)->authorize('employees.deactivate');
```

Conséquences :

- une permission déclarée, persistée et attribuée au profil retourne `true` ;
- une permission inconnue, absente du registre, absente de la base ou non attribuée retourne `false` ;
- un utilisateur non authentifié est refusé ;
- un utilisateur sans profil ou avec un profil sans permission est refusé ;
- une tentative de définition artificielle `Gate::define('employees.view', ...)` ne peut pas contourner le refus central ;
- les abilities sans format de permission (`viewAny`, `view`, `update`, etc.) ne sont pas interceptées et restent résolues par les Policies.

## 7. Policies et séparation permission / périmètre

Les Policies sont enregistrées par le provider du domaine (`Gate::policy()`). Elles portent deux responsabilités :

1. vérifier la permission générale via `AuthorizationService` ;
2. appliquer les règles de périmètre propres à l’enregistrement.

Une permission globale comme `employees.view` vérifie uniquement le droit général. Elle ne doit jamais être utilisée comme preuve d’accès à tous les enregistrements : les restrictions par ligne appartiennent à la Policy et au filtrage Eloquent du domaine. Depuis le LOT 5, `EmployeePolicy::view()` accepte soit `employees.view`, soit `employees.self.view` uniquement lorsque `employee.user_id` correspond à l’utilisateur authentifié. Le profil `employee` ne reçoit jamais `employees.view` ; il ne peut consulter que son dossier associé. Les actions de modification, désactivation et les contrôles bancaires restent exclusivement globaux. Le filtrage explicite `EmployeeBuilder::visibleTo()` et la page personnelle empêchent tout accès horizontal par identifiant manipulé.

Les actions métier et les pages Filament doivent continuer à contrôler l’autorisation côté serveur (`Gate::authorize()`, `Gate::allows()`, appels aux actions qui réexécutent les contrôles). Le masquage d’un bouton ou d’un menu n’est jamais un contrôle d’accès.

## 8. Refus par défaut

Le système applique les règles suivantes :

- utilisateur non authentifié : refus ;
- utilisateur sans profil : refus ;
- profil inconnu ou sans permission : refus ;
- permission inconnue ou mal formée : refus ;
- permission absente du registre : refus même si elle existe en base et est attachée au profil ;
- permission déclarée absente de la base : refus ;
- permission déclarée et présente en base mais non attribuée au profil : refus ;
- action serveur, route ou page protégée sans droit : refus par exception d’autorisation ou HTTP 403 ;
- suppression physique d’un enregistrement ou action non prévue par la Policy : refus.

## 9. Tester une autorisation

Les tests ne doivent pas simuler les droits avec `Gate::define()` sur un code de permission réel. Les recommandations sont :

- utiliser SQLite `:memory:` et `RefreshDatabase` ;
- appeler `AuthorizationSeeder` (ou les seeders ciblés) dans la préparation du test ;
- tester les profils système réels (`TechnicalAdmin`, `Management`, `Employee`) et leurs vraies associations `role_permissions` ;
- pour tester un sous-ensemble fin de permissions qui ne correspond à aucun profil système, créer un rôle de test `is_system = false` et l’attacher aux lignes `permissions` réelles via `role_permissions` ;
- vérifier à la fois l’autorisation (`Gate::forUser($user)->allows()` / `authorize()`) et l’absence d’effet de bord en cas de refus ;
- tester les actions métier et les URL directement, pas uniquement la visibilité d’un bouton ;
- couvrir les refus non authentifié, sans profil, permission inconnue, non déclarée, absente de la base et non attribuée.

Exemples de commandes de vérification :

```powershell
php artisan test --do-not-cache-result
php artisan test --do-not-cache-result --filter=Authorization
php artisan test --do-not-cache-result --filter=Employee
vendor\bin\pint --test
composer analyse
```

## 10. Attribution contrôlée des profils (LOT 6.1)

`RoleAssignmentService` est l’unique service de mutation des attributions utilisé par l’administration Filament. Il est l’unique point d’entrée applicatif pour modifier `users.role_id` dans le cadre métier des attributions. Son API accepte uniquement l’énumération `SystemRole` et ne reçoit aucun acteur depuis l’appelant :

- `assign(User $target, SystemRole $role): User` : exige une cible sans profil attribué ;
- `change(User $target, SystemRole $role): User` : exige une cible possédant déjà un profil ;
- `remove(User $target): User` : exige une cible possédant déjà un profil.

Si l’état de la cible ne correspond pas à l’opération, le service lève respectivement `RoleAlreadyAssignedException` (`assign`) ou `RoleNotAssignedException` (`change`, `remove`). `remove()` n’est pas idempotent : un profil déjà absent constitue un refus métier explicite, y compris en cas de retrait concurrent.

L’acteur est résolu exclusivement depuis le contexte d’authentification serveur via `Auth::user()`. Aucun identifiant d’acteur, aucun code de profil et aucune valeur arbitraire ne sont acceptés depuis le navigateur ou un argument d’appel. Si aucun utilisateur n’est authentifié, l’opération est refusée. Dans la transaction, l’acteur est rechargé depuis la base à partir de son identifiant de session, puis verrouillé avec la cible dans l’ordre croissant de leurs identifiants ; la permission `authorization.assignments.manage` est contrôlée après ce rechargement.

Déroulement sécurisé :

1. transaction avec tentatives sur erreur de concurrence ;
2. résolution de l’identifiant de l’acteur depuis `Auth::user()` ;
3. verrouillage du profil système `technical_admin` ;
4. rechargement et verrouillage de l’acteur et de la cible dans un ordre déterministe ;
5. vérification de l’existence et de la permission de l’acteur après rechargement ;
6. refus de toute modification du profil de l’acteur lui-même ;
7. résolution et contrôle du profil système demandé ;
8. comptage de tous les utilisateurs `technical_admin` avant tout retrait ou remplacement de ce profil ;
9. écriture explicite de `role_id`, sans rendre le champ mass-assignable ;
10. validation ou rollback complet de la transaction.

Exceptions métier dédiées sous `App\Shared\Authorization\Exceptions` : acteur non autorisé (`ActorNotAuthorizedException`, sous-classe d’`AuthorizationException`), auto-modification interdite (`SelfRoleModificationException`), utilisateur cible inexistant (`TargetUserNotFoundException`), profil système inexistant (`RoleNotFoundException`), profil système incohérent (`IncoherentSystemRoleException`), profil déjà attribué (`RoleAlreadyAssignedException`), profil non attribué (`RoleNotAssignedException`) et dernier Administrateur technique protégé (`LastTechnicalAdminException`). Les messages sont génériques et n’exposent aucun détail technique interne.

Un changement de `users.role_id` est lu à la requête suivante par `EloquentAuthorizationService` et `User::canAccessPanel()` ; aucune révocation globale de session n’est ajoutée. La protection du dernier Administrateur technique et la cohérence réelle des verrous concurrents restent à valider sur MariaDB/MySQL avec plusieurs connexions ; SQLite `:memory:` ne démontre pas cette concurrence.

## 11. Bootstrap du premier Administrateur technique

Le premier Administrateur technique est initialisé par une commande CLI distincte, qui refuse toute exécution non interactive et ne possède aucune option de contournement :

```powershell
php artisan authorization:bootstrap-technical-admin utilisateur@example.test
```

La commande :

- refuse si `PHP_SAPI` n’est pas `cli` ;
- exige la confirmation interactive explicite, même en présence de `--no-interaction` ;
- cible uniquement un utilisateur existant par son adresse e-mail ;
- normalise l’e-mail d’entrée avec `trim()` et une comparaison insensible à la casse (`Str::lower()` + `LOWER(email)`) sans modifier l’adresse stockée ; une correspondance multiple ambiguë est refusée ;
- attribue exclusivement le profil `technical_admin` ;
- refuse si un Administrateur technique existe déjà ;
- utilise le même verrou système que `RoleAssignmentService`, dans une transaction ;
- n’est exposée ni par HTTP, ni par Livewire, ni par Filament.

Le service `BootstrapTechnicalAdminService` ne crée aucun compte et ne supprime aucun utilisateur. Un contrôle architectural (`BootstrapTechnicalAdminIsolationTest`) impose que le seul fichier de production référençant ce service soit `BootstrapTechnicalAdminCommand`. Aucune migration n’est nécessaire pour le LOT 6.1.

## 12. Liste blanche des écritures Authorization

Les seuls points d’écriture applicatifs autorisés sont :

| Ressource | Point autorisé |
|---|---|
| `users.role_id` | `RoleAssignmentService`, `BootstrapTechnicalAdminService` |
| `roles` | `RoleSynchronizer` |
| `permissions` | `PermissionSynchronizer` |
| `role_permissions` | `RolePermissionSynchronizer` |

Le test `AuthorizationWriteProtectionTest` analyse les tokens PHP de `app/` pour détecter les affectations directes, les écritures Eloquent et Query Builder, les opérations massives, les relations et opérations pivot (`attach`, `attachOrFail`, `detach`, `sync`, `syncWithoutDetaching`, `toggle`, `updateExistingPivot`, variantes `OrFail` et personnalisées, `associate`, etc.) hors liste blanche explicite. Il couvre également les noms pleinement qualifiés, `Auth::user()` / `auth()->user()`, les variables intermédiaires typées, les alias de tables, `setAttribute()` / `offsetSet()` / `forceFill()`, l’accès tableau `['role_id']`, les appels SQL bruts via `DB::connection()` et les opérations relationnelles sans les classer à tort comme écritures du modèle parent. Les migrations de domaine et les tests sont exclus de l’analyse.

Limites restantes : cette analyse statique ne détecte pas un SQL entièrement construit dynamiquement, des appels par réflexion, des alias de classes inhabituels, une valeur de table non littérale, une écriture via un résolveur ou une variable intermédiaire dont le type de retour n’est pas identifiable, ou un accès direct privilégié à la base. Elle constitue un garde-fou de développement, pas une protection absolue contre un script SQL externe. Le LOT 6.1 n’ajoutait aucune migration, aucun profil personnalisé, aucune interface Filament et aucune journalisation d’audit ; l’administration Filament des habilitations est introduite par le LOT 6.2 (section 14).

## 13. Validation MariaDB/MySQL à réaliser

La suite automatisée s’exécute sur SQLite `:memory:` et ne démontre ni `lockForUpdate()` ni la concurrence réelle. Une campagne d’intégration doit être préparée sur une base MariaDB/MySQL dédiée et isolée, jamais sur la base locale sans autorisation, avec plusieurs connexions indépendantes :

- deux retraits concurrents de deux Administrateurs techniques distincts ;
- retraits concurrents d’une même cible et vérification qu’un profil déjà retiré produit un refus sans écriture supplémentaire ;
- retrait et remplacement concurrents du dernier Administrateur technique ;
- deux bootstraps concurrents du premier Administrateur technique ;
- course entre bootstrap et `RoleAssignmentService` ;
- attribution concurrente avec retrait ;
- comportement en cas de deadlock et tentatives de réexécution ;
- ordre effectif d’acquisition des verrous et visibilité de l’autorisation de l’acteur.

Ces scénarios ne sont pas simulés dans la suite SQLite. Aucune migration n’a été exécutée sur MariaDB/MySQL dans ce lot.

## 14. Administration Filament des habilitations (LOT 6.2)

Le LOT 6.2 expose trois Resources Filament dans le seul panel Administration. Elles sont enregistrées explicitement dans `AdminPanelProvider` et ne sont pas exposées dans le panel Salarié. Leur accès cumule :

- l’accès au panel, contrôlé par le profil via `User::canAccessPanel()` (`technical_admin` ou `management` pour `/admin`, `employee` pour `/employee`) ;
- la permission requise par chaque Resource ou action, contrôlée côté serveur par les Policies et `AuthorizationService`.

La matrice système actuelle attribue les permissions `authorization.*` au seul profil `technical_admin` ; les autres profils autorisés à accéder au panel Administration restent donc refusés sur ces Resources et leurs actions. Les invités sont redirigés vers la page de connexion du panel ; un utilisateur authentifié sans droit reçoit un HTTP 403, y compris sur une route directe ou un composant Livewire. Le masquage d’une action ne remplace jamais le contrôle serveur.

| Resource | Chemin | Permission requise | Usage |
|---|---|---|---|
| `RoleResource` | `/admin/roles` | `authorization.roles.view` | Consultation en lecture seule des profils |
| `PermissionResource` | `/admin/permissions` | `authorization.permissions.view` | Consultation en lecture seule des permissions |
| `UserRoleAssignmentResource` | `/admin/user-role-assignments` | `authorization.assignments.manage` | Consultation des attributions et actions `assign`, `change`, `remove` sur les profils système |

Aucune nouvelle permission n’est créée par le LOT 6.2 et aucune matrice système n’est modifiée. `authorization.roles.manage` et `authorization.permissions.manage` restent déclarées et attribuées à l’Administrateur technique, sans interface de mutation associée dans le périmètre actuel.

### `RoleResource`

`RolePolicy` exige `authorization.roles.view` pour `viewAny()` et `view()`. La Resource affiche les profils système et historiques/personnalisés avec leur code, nom, description, statut (« Système » ou « Historique / personnalisé »), nombre d’utilisateurs et de permissions associées, ainsi que la liste des permissions associées. Les profils historiques/personnalisés restent consultables en lecture seule.

`RolePolicy::create()`, `update()`, `delete()` et `deleteAny()` retournent toujours `false` : aucune route ni action de création, modification ou suppression n’est exposée. `authorization.roles.manage` reste conservée dans la matrice sans ouverture d’interface de mutation dans le LOT 6.2.

### `PermissionResource`

`PermissionPolicy` exige `authorization.permissions.view` pour `viewAny()` et `view()`. La Resource affiche le code, le nom, le domaine, la description, la sensibilité, le statut de déclaration et les profils associés. Une permission présente dans le registre des déclarations (`PermissionRegistry`) est identifiée « Déclarée » ; une permission historique absente du registre est identifiée « Non déclarée actuellement » et reste consultable en lecture seule.

`PermissionPolicy::create()`, `update()`, `delete()` et `deleteAny()` retournent toujours `false` : aucune route ni action de création, modification ou suppression n’est exposée, et aucune modification du catalogue, des associations `role_permissions` ou de la matrice n’est possible depuis Filament. `authorization.permissions.manage` reste conservée sans interface de mutation dans le LOT 6.2.

### `UserRoleAssignmentResource`

`UserPolicy` exige `authorization.assignments.manage` pour `viewAny()` et `view()`, ainsi que pour les abilities `assignRole`, `changeRole` et `removeRole`. Chaque ability d’action exige en outre que la cible soit différente de l’acteur et que son état de profil corresponde à l’action :

- `assign` : cible sans profil ;
- `change` : cible avec profil ;
- `remove` : cible avec profil.

La Resource permet de consulter les utilisateurs, leur profil actuel (ou « Aucun profil attribué »), le type de profil (« Système », « Historique / personnalisé » ou « Aucun profil ») et le rattachement salarié éventuel. Elle n’invente aucun statut de compte et n’expose ni création, ni modification, ni suppression de compte utilisateur ; `UserPolicy::create()`, `update()`, `delete()` et `deleteAny()` retournent `false`, et aucune route ni action CRUD n’est exposée.

Actions disponibles dans la liste et sur la page de consultation :

- `assign` (« Attribuer ») : sélection limitée aux profils `SystemRole` (`technical_admin`, `management`, `employee`), confirmation explicite et appel exclusif à `RoleAssignmentService::assign()`. Les profils historiques/personnalisés ne sont jamais proposés.
- `change` (« Changer ») : sélection limitée aux profils `SystemRole`, confirmation explicite et appel exclusif à `RoleAssignmentService::change()`.
- `remove` (« Retirer ») : confirmation renforcée indiquant le profil actuel, l’utilisateur et son adresse e-mail, la perte des droits lors de ses prochaines requêtes authentifiées et l’absence de révocation globale de session ; appel exclusif à `RoleAssignmentService::remove()`. Seule la valeur `users.role_id` est mise à `null` par le service ; le compte utilisateur n’est jamais supprimé.

Chaque action porte un contrôle serveur `->authorize('assignRole'|'changeRole'|'removeRole')` indépendant de sa visibilité. L’acteur n’est jamais transmis par Filament : `RoleAssignmentService` le résout depuis `Auth::user()`, revérifie `authorization.assignments.manage`, interdit l’auto-modification, verrouille l’acteur et la cible dans une transaction et protège le dernier Administrateur technique contre le retrait ou le remplacement. Filament n’écrit jamais directement `users.role_id`.

En cas de retrait d’une cible déjà sans profil avant l’action ou devenue sans profil concurremment, le retrait est refusé avec la notification « Retrait impossible » et aucun succès « Profil retiré » n’est émis. Un retrait effectivement réalisé affiche « Profil retiré » et rafraîchit la liste ou la vue. Les actions `assign` et `change` conservent leurs contrôles serveur, leurs confirmations, leurs notifications et le refus des états concurrents incohérents. Aucune migration n’est ajoutée par le LOT 6.2.

## 15. État et limites

- LOT 1 : socle, contrats, modèles, migrations, registre et service.
- LOT 2 : profils système, permissions initiales, synchronisation, matrice et seeders.
- LOT 3 : passerelle Gate Laravel, Policies `Employees` branchées sur le contrat public et tests réels.
- LOT 4 : panels Filament Administration (`/admin`) et Salarié (`/employee`), contrôle `FilamentUser::canAccessPanel()` par profil et séparation des ressources (voir [`docs/filament.md`](filament.md)).
- LOT 5 : relation facultative `User` / `Employee` (`employees.user_id` nullable, unique, `nullOnDelete`), service `EmployeeAccountManager`, permission `employees.self.view`, périmètre individuel des Policies, requête explicite `EmployeeBuilder::visibleTo()` et page Salarié `/employee/mon-dossier` en lecture seule sans données bancaires (voir [`docs/employees.md`](employees.md)).
- LOT 6.1 et 6.1.1 : `RoleAssignmentService` avec acteur résolu depuis `Auth::user()`, `BootstrapTechnicalAdminService` encapsulé par le contrôle architectural, commande CLI `authorization:bootstrap-technical-admin`, normalisation e-mail, verrou commun `SystemRoleLock`, exceptions métier, test de rollback après écriture SQL et analyseur architectural renforcé. Le LOT 6.1 n’ajoutait ni migration, ni profil personnalisé, ni interface Filament, ni audit trail, ni révocation de session.
- LOT 6.2 : Resources `RoleResource`, `PermissionResource` et `UserRoleAssignmentResource` dans le panel Administration ; consultation en lecture seule des profils et permissions, consultation et attributions (`assign`, `change`, `remove`) de profils système via `RoleAssignmentService`, avec permissions `authorization.*` existantes, sans nouvelle permission, sans changement de matrice, sans suppression de compte et sans révocation globale de session.
- Évolutions hors LOT 6.2 : profils personnalisés assignables, gestion interactive des permissions, historique d’audit, révocation globale des sessions et suppression ou désactivation des comptes relèvent de tickets distincts. La validation réelle de concurrence MariaDB/MySQL est reportée à une étape d’intégration dédiée.
