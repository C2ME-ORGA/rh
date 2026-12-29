# Authentification — socle `Shared\Authentication` (RC-245, LOT 1)

Documentation technique du socle transverse d’authentification RC-245 : responsabilités, contrat public, intégration Laravel, frontières avec Authorization, Audit et Employees, sécurité et tests.

> **Périmètre actuel** : le LOT 1 de RC-245 implémente le socle minimal `app/Shared/Authentication`. Les mécanismes natifs Laravel et Filament existants sont conservés sans duplication : guard `web`, provider Eloquent `App\Models\User`, sessions Laravel, pages de connexion et déconnexion Filament, listener `App\Listeners\AuditAuthenticationListener` et service public Authorization. Aucun parcours de récupération de mot de passe, aucune nouvelle page Filament, aucune révocation globale de session et aucune gestion métier de compte salarié ne sont ajoutés dans ce lot.

## 1. Responsabilités du domaine

| Domaine | Responsabilité |
|---|---|
| **Authentication** | Identité technique, authentification, sessions et lecture de l’existence d’une identité auprès du fournisseur Laravel. |
| **Authorization** | Rôles, permissions et décisions d’autorisation, y compris l’accès aux panneaux Filament. |
| **Audit** | Traçabilité des événements d’authentification et des opérations sensibles. |
| **Employees / RC-16** | Cycle de vie métier des comptes salariés, association compte-salarié et futures règles d’activation, de désactivation ou de révocation métier. |

Authentication ne détermine jamais si un utilisateur possède un rôle, une permission ou un droit métier. Un utilisateur sans rôle conserve donc une identité technique lisible ; les décisions d’accès restent déléguées à `App\Shared\Authorization\Contracts\AuthorizationService`.

Le LOT 1 ne fournit aucun état d’accès actif ou révoqué : la seule information disponible est l’existence technique d’une identité chez le fournisseur d’utilisateurs Laravel configuré. Cet état d’accès métier devra être défini en coordination avec RC-16.

## 2. Architecture et composants

```text
app/Shared/Authentication/
├── Contracts/
│   └── IdentityReader.php
├── Data/
│   └── IdentityData.php
├── Providers/
│   └── AuthenticationServiceProvider.php
└── Services/
    └── LaravelIdentityReader.php
```

| Composant | Rôle |
|---|---|
| `Contracts\IdentityReader` | Contrat public de lecture d’une identité technique par identifiant utilisateur, sans exposer le modèle Eloquent `User`. |
| `Data\IdentityData` | DTO immuable `final readonly` exposant uniquement l’identifiant technique `userId`. |
| `Services\LaravelIdentityReader` | Implémentation interne qui interroge le fournisseur d’utilisateurs du guard Laravel configuré pour vérifier l’existence de l’identité. |
| `Providers\AuthenticationServiceProvider` | Provider transverse enregistré dans `bootstrap/providers.php` ; lie le contrat à son implémentation en singleton. |

Aucun répertoire `Enums`, `Exceptions` ou `Listeners` n’est créé : aucun besoin concret ne le justifie au LOT 1. Les identifiants invalides utilisent `InvalidArgumentException` ; une configuration de guard sans fournisseur d’utilisateurs lève `LogicException`.

## 3. Contrat public `IdentityReader`

Le contrat public est la seule API inter-domaines du socle Authentication :

```php
use App\Shared\Authentication\Contracts\IdentityReader;
use App\Shared\Authentication\Data\IdentityData;

interface IdentityReader
{
    public function forUserId(int $userId): ?IdentityData;
}
```

Comportement :

- `forUserId(int $userId)` retourne `null` lorsque l’identité n’est pas connue du fournisseur d’utilisateurs Laravel configuré ;
- pour une identité existante, il retourne un `IdentityData` contenant uniquement :
  - `userId` : identifiant entier positif demandé ;
- un identifiant inférieur à `1` lève `InvalidArgumentException` avant toute lecture du fournisseur ;
- le contrat n’expose ni modèle Eloquent, ni adresse e-mail, ni nom, ni rôle, ni permission, ni mot de passe, ni hash, ni jeton de session ou de mémorisation.

`IdentityData` est `final readonly`. Sa sérialisation ne contient que la propriété publique `userId`.

L’existence d’une identité technique ne signifie pas que l’utilisateur est authentifié, que son compte est actif, que son accès n’est pas révoqué ou qu’il possède une autorisation métier.

Exemple d’utilisation par un domaine consommateur :

```php
use App\Shared\Authentication\Contracts\IdentityReader;

final class ExempleConsommateur
{
    public function __construct(
        private readonly IdentityReader $identities,
    ) {}

    public function identiteConnue(int $userId): bool
    {
        return $this->identities->forUserId($userId) !== null;
    }
}
```

Le DTO ne constitue pas une décision d’autorisation ni une validation de cycle de vie de compte.

### Contrats volontairement non créés au LOT 1

- **`AuthenticationService`** : aucun consommateur concret n’existe. Les connexions et déconnexions restent assurées par les mécanismes natifs Laravel et les pages Filament existantes ; créer un service de tentative de connexion ou de logout dupliquerait ces mécanismes sans besoin démontré.
- **`SessionManager`** : aucune opération de session nouvelle n’est nécessaire au LOT 1. Les mécanismes natifs Laravel/Filament et le traitement d’échec d’audit existant restent inchangés ; la révocation globale de session est hors périmètre.
- **Contrat d’état d’accès métier** : aucun champ `is_active`, aucun statut de compte et aucune règle de révocation ne sont inventés dans ce lot. La définition de cet état devra être coordonnée avec RC-16.
- **Contrat de récupération de mot de passe** : la configuration Laravel des brokers existe, mais aucun parcours applicatif complet n’est développé dans ce lot.

Ces contrats pourront être introduits dans un lot ultérieur uniquement si un consommateur concret et un périmètre validé le justifient.

## 4. Intégration Laravel

Le socle s’appuie exclusivement sur la configuration Laravel existante :

- guard par défaut : `web` (`driver = session`) ;
- provider : `users` (`driver = eloquent`, modèle `App\Models\User`) ;
- sessions et cookies gérés par Laravel ;
- panneaux Administration et Salarié, pages `AuditLogin`, logout et protections `canAccessPanel()` inchangés.

`LaravelIdentityReader` résout le guard par défaut via `Illuminate\Contracts\Auth\Factory`, récupère son `UserProvider` et appelle `retrieveById($userId)`. Il ne lit ni attribut de mot de passe, ni hash, ni jeton, ni donnée personnelle ; il ne modifie aucune session, aucun cookie et aucune donnée, et n’émet aucun événement d’authentification.

### Bindings

`bootstrap/providers.php` enregistre explicitement `AuthenticationServiceProvider::class` à côté des providers transverses Audit et Authorization. Le provider déclare :

```php
$this->app->singleton(IdentityReader::class, LaravelIdentityReader::class);
```

Le contrat se résout donc en une instance unique de `LaravelIdentityReader` dans le container Laravel.

## 5. Interaction avec Authorization

- Authentication ne référence pas les modèles internes `Role` et `Permission`, ni les services internes Authorization.
- Aucune logique `hasRole()`, `hasPermission()` ou `authorize()` n’est dupliquée.
- `User::canAccessPanel()` et les Policies continuent d’utiliser `App\Shared\Authorization\Contracts\AuthorizationService`.
- L’existence d’une identité technique est indépendante du profil et des permissions. Si un futur besoin d’autorisation reçoit un identifiant technique, le consommateur devra résoudre l’identité puis appeler le contrat public Authorization selon les règles en vigueur.

## 6. Interaction avec Audit

- `App\Listeners\AuditAuthenticationListener` reste inchangé et continue de journaliser `authentication.login_succeeded`, `authentication.login_failed` et `authentication.logout`.
- `app/Support/Filament/Auth/AuditLogin.php` reste inchangé.
- Authentication ne crée aucun listener et n’émet aucun événement Audit parallèle.
- `IdentityReader` est en lecture seule et ne produit aucun événement d’authentification ni enregistrement `activity_log`.
- L’anomalie connue de la signature non nullable de `recordLogout(Authenticatable $user)` dans le listener Audit reste hors du périmètre du LOT 1 et n’est pas modifiée.

## 7. Frontière avec Employees et RC-16

Le domaine Authentication ne référence pas `App\Domains\Employees` et ne consulte ni le statut du dossier salarié, ni l’association `employees.user_id`, ni les règles de désactivation ou de révocation métier.

Le LOT 1 fournit uniquement la vérification de l’existence d’une identité technique auprès du fournisseur Laravel configuré. La définition d’un état métier « compte actif / accès autorisé / accès révoqué » relève de RC-16 ou d’un lot ultérieur explicite. Toute évolution devra préciser la source de vérité et préserver l’absence de dépendance de `App\Shared` vers `App\Domains`.

## 8. Règles de sécurité

- Le contrat public n’expose que l’identifiant technique `userId`.
- Aucun mot de passe en clair, hash, jeton de réinitialisation, `remember_token`, cookie de session, contenu de session ou donnée d’authentification brute n’est lu ni exposé.
- Le service n’appelle jamais `getAuthPassword()` ni ne consulte le contenu du mot de passe ou du jeton de mémorisation.
- Le service ne journalise aucun secret et ne retourne pas le modèle Eloquent `User`.
- Les identifiants non positifs sont refusés avant toute lecture.
- Les protections existantes de minimisation Audit, de session et de panneaux Filament sont conservées sans modification.
- Le socle n’effectue aucune écriture en base de données et n’exige aucune migration.

## 9. Dépendances autorisées et interdites

Dépendances autorisées pour `app/Shared/Authentication` :

- `Illuminate\Contracts\Auth\Factory` et `Illuminate\Contracts\Auth\UserProvider` dans l’implémentation interne ;
- types publics propres à `App\Shared\Authentication` ;
- types standards PHP (`InvalidArgumentException`, `LogicException`).

Dépendances interdites :

- `App\Domains\*` (règle générale de `App\Shared`) ;
- `App\Models\User` et toute dépendance Eloquent dans le contrat et le DTO ;
- implémentations internes Authorization (`Services`, `Models`, `Policies`, `Support`, `Filament`, `Providers`) ;
- implémentations internes Audit et `Spatie\Activitylog` ;
- Filament dans le socle transverse ;
- références sortantes vers Authorization ou Audit créant un cycle.

`tests/Feature/Architecture/AuthenticationIsolationTest.php` vérifie ces frontières, la signature du contrat, l’immuabilité du DTO, l’absence de lecture de mot de passe ou de jeton de mémorisation et l’absence de dépendance entrante depuis Authorization ou Audit.

## 10. Tests disponibles

Tests dédiés au LOT 1 :

- `tests/Unit/Shared/Authentication/IdentityDataTest.php` : exposition unique de l’identifiant et refus des identifiants non positifs ;
- `tests/Feature/Shared/Authentication/AuthenticationFoundationTest.php` :
  - enregistrement unique du provider et résolution singleton du contrat ;
  - conservation de la configuration Laravel (`web`, `session`, provider `users`, modèle `User`) ;
  - lecture d’une identité existante sans exposition d’e-mail, de mot de passe, de hash ou de jeton de mémorisation ;
  - retour `null` pour une identité inconnue ;
  - indépendance vis-à-vis du contenu du mot de passe ;
  - indépendance vis-à-vis du rôle ;
  - rejet des identifiants invalides ;
  - absence d’événement d’authentification et d’écriture Audit lors de la lecture ;
- `tests/Feature/Architecture/AuthenticationIsolationTest.php` :
  - absence de dépendances interdites vers domaines, modèles, Filament, Spatie Activitylog, implémentations internes Authorization et Audit ;
  - absence de dépendance circulaire avec Authorization et Audit ;
  - signature publique et immuabilité du DTO ;
  - absence de lecture de mot de passe ou de jeton de mémorisation dans le code Authentication.

Commandes de validation :

```powershell
php artisan test --do-not-cache-result
composer analyse
vendor\bin\pint --test
composer validate --no-check-publish
npm.cmd run build
git diff --check
```

Les tests utilisent exclusivement SQLite `:memory:` et les réglages de `phpunit.xml`. Aucune migration n’est exécutée sur une base locale ou distante dans le cadre de ce lot.
