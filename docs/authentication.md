# Authentification — socle `Shared\Authentication` (RC-245, LOT 1)

Documentation technique du socle transverse d’authentification RC-245 : responsabilités, contrat public, intégration Laravel, frontières avec Authorization, Audit et Employees, sécurité et tests.

> **Périmètre actuel** : le LOT 1 de RC-245 implémente le socle minimal `app/Shared/Authentication`. Les mécanismes natifs Laravel et Filament existants sont conservés sans duplication : guard `web`, provider Eloquent `App\Models\User`, sessions Laravel, pages de connexion et déconnexion Filament, listener `App\Listeners\AuditAuthenticationListener` et service public Authorization. Aucun parcours de récupération de mot de passe, aucune nouvelle page Filament, aucune révocation globale de session et aucune gestion métier de compte salarié ne sont ajoutés dans ce lot.

## 1. Responsabilités du domaine

| Domaine | Responsabilité |
|---|---|
| **Authentication** | Identité technique, authentification, sessions et lecture de l’état technique d’accès d’un utilisateur. |
| **Authorization** | Rôles, permissions et décisions d’autorisation, y compris l’accès aux panneaux Filament. |
| **Audit** | Traçabilité des événements d’authentification et des opérations sensibles. |
| **Employees / RC-16** | Cycle de vie métier des comptes salariés, association compte-salarié et futures règles de désactivation ou de révocation métier. |

Authentication ne détermine jamais si un utilisateur possède un rôle, une permission ou un droit métier. Un utilisateur sans rôle conserve donc un état technique d’identité lisible ; les décisions d’accès restent déléguées à `App\Shared\Authorization\Contracts\AuthorizationService`.

## 2. Architecture et composants

```text
app/Shared/Authentication/
├── Contracts/
│   └── AccessStateReader.php
├── Data/
│   └── AccessStateData.php
├── Providers/
│   └── AuthenticationServiceProvider.php
└── Services/
    └── LaravelAccessStateReader.php
```

| Composant | Rôle |
|---|---|
| `Contracts\AccessStateReader` | Contrat public de lecture de l’état technique d’accès par identifiant utilisateur. |
| `Data\AccessStateData` | DTO immuable `final readonly` exposant uniquement l’identifiant et la disponibilité d’un justificatif d’authentification. |
| `Services\LaravelAccessStateReader` | Implémentation interne qui interroge le fournisseur d’utilisateurs du guard Laravel configuré. |
| `Providers\AuthenticationServiceProvider` | Provider transverse enregistré dans `bootstrap/providers.php` ; lie le contrat à son implémentation en singleton. |

Aucun répertoire `Enums`, `Exceptions` ou `Listeners` n’est créé : aucun besoin concret ne le justifie au LOT 1. Les identifiants invalides utilisent `InvalidArgumentException` ; une configuration de guard sans fournisseur d’utilisateurs lève `LogicException`.

## 3. Contrat public `AccessStateReader`

Le contrat public est la seule API inter-domaines du socle Authentication :

```php
use App\Shared\Authentication\Contracts\AccessStateReader;
use App\Shared\Authentication\Data\AccessStateData;

interface AccessStateReader
{
    public function forUserId(int $userId): ?AccessStateData;
}
```

Comportement :

- `forUserId(int $userId)` retourne `null` lorsque l’identité n’est pas connue du fournisseur d’utilisateurs Laravel configuré ;
- pour une identité existante, il retourne un `AccessStateData` contenant :
  - `userId` : identifiant entier positif demandé ;
  - `credentialsAvailable` : `true` si le fournisseur retourne un secret d’authentification non vide, `false` sinon ;
- un identifiant inférieur à `1` lève `InvalidArgumentException` avant toute lecture du fournisseur ;
- le contrat n’expose ni modèle Eloquent, ni adresse e-mail, ni nom, ni rôle, ni permission, ni hash, ni jeton de session.

`AccessStateData` est `final readonly`. Sa sérialisation ne contient que les deux propriétés publiques prévues.

Exemple d’utilisation par un domaine consommateur :

```php
use App\Shared\Authentication\Contracts\AccessStateReader;

final class ExempleConsommateur
{
    public function __construct(
        private readonly AccessStateReader $accessStates,
    ) {}

    public function identiteConnue(int $userId): bool
    {
        return $this->accessStates->forUserId($userId) !== null;
    }
}
```

Le DTO ne constitue pas une décision d’autorisation : un consommateur ne doit pas interpréter `credentialsAvailable` comme une permission métier ou comme une validation de rôle.

### Contrats volontairement non créés au LOT 1

- **`AuthenticationService`** : aucun consommateur concret n’existe. Les connexions et déconnexions restent assurées par les mécanismes natifs Laravel et les pages Filament existantes ; créer un service de tentative de connexion ou de logout dupliquerait ces mécanismes sans besoin démontré.
- **`SessionManager`** : aucune opération de session nouvelle n’est nécessaire au LOT 1. Les mécanismes natifs Laravel/Filament et le traitement d’échec d’audit existant restent inchangés ; la révocation globale de session est hors périmètre.
- **Contrat de récupération de mot de passe** : la configuration Laravel des brokers existe, mais aucun parcours applicatif complet n’est développé dans ce lot.

Ces contrats pourront être introduits dans un lot ultérieur uniquement si un consommateur concret et un périmètre validé le justifient.

## 4. Intégration Laravel

Le socle s’appuie exclusivement sur la configuration Laravel existante :

- guard par défaut : `web` (`driver = session`) ;
- provider : `users` (`driver = eloquent`, modèle `App\Models\User`) ;
- sessions et cookies gérés par Laravel ;
- panneaux Administration et Salarié, pages `AuditLogin`, logout et protections `canAccessPanel()` inchangés.

`LaravelAccessStateReader` résout le guard par défaut via `Illuminate\Contracts\Auth\Factory`, récupère son `UserProvider` et appelle `retrieveById($userId)`. Il ne lit pas directement la table `users`, ne modifie aucune session, aucun cookie et aucune donnée, et n’émet aucun événement d’authentification.

### Bindings

`bootstrap/providers.php` enregistre explicitement `AuthenticationServiceProvider::class` à côté des providers transverses Audit et Authorization. Le provider déclare :

```php
$this->app->singleton(AccessStateReader::class, LaravelAccessStateReader::class);
```

Le contrat se résout donc en une instance unique de `LaravelAccessStateReader` dans le container Laravel.

## 5. Interaction avec Authorization

- Authentication ne référence pas les modèles internes `Role` et `Permission`, ni les services internes Authorization.
- Aucune logique `hasRole()`, `hasPermission()` ou `authorize()` n’est dupliquée.
- `User::canAccessPanel()` et les Policies continuent d’utiliser `App\Shared\Authorization\Contracts\AuthorizationService`.
- L’état technique retourné par `AccessStateReader` est indépendant du profil et des permissions. Si un futur besoin d’autorisation reçoit un identifiant technique, le consommateur devra résoudre l’identité puis appeler le contrat public Authorization selon les règles en vigueur.

## 6. Interaction avec Audit

- `App\Listeners\AuditAuthenticationListener` reste inchangé et continue de journaliser `authentication.login_succeeded`, `authentication.login_failed` et `authentication.logout`.
- `app/Support/Filament/Auth/AuditLogin.php` reste inchangé.
- Authentication ne crée aucun listener et n’émet aucun événement Audit parallèle.
- `AccessStateReader` est en lecture seule et ne produit aucun événement d’authentification ni enregistrement `activity_log`.
- L’anomalie connue de la signature non nullable de `recordLogout(Authenticatable $user)` dans le listener Audit reste hors du périmètre du LOT 1 et n’est pas modifiée.

## 7. Frontière avec Employees et RC-16

Le domaine Authentication ne référence pas `App\Domains\Employees` et ne consulte ni le statut du dossier salarié, ni l’association `employees.user_id`, ni les règles de désactivation ou de révocation métier.

Le LOT 1 fournit uniquement une lecture technique de l’identité et de la présence d’un justificatif d’authentification. La définition d’un état métier « accès autorisé / révoqué » relève de RC-16 ou d’un lot ultérieur explicite. Toute évolution devra préciser la source de vérité et préserver l’absence de dépendance de `App\Shared` vers `App\Domains`.

## 8. Règles de sécurité

- Le contrat public n’expose que l’identifiant technique et un booléen de disponibilité des justificatifs.
- Aucun mot de passe en clair, hash, jeton de réinitialisation, `remember_token`, cookie de session, contenu de session ou donnée d’authentification brute n’est exposé.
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

`tests/Feature/Architecture/AuthenticationIsolationTest.php` vérifie ces frontières, la signature du contrat, l’immuabilité du DTO et l’absence de dépendance entrante depuis Authorization ou Audit.

## 10. Tests disponibles

Tests dédiés au LOT 1 :

- `tests/Unit/Shared/Authentication/AccessStateDataTest.php` : exposition des valeurs et refus des identifiants non positifs ;
- `tests/Feature/Shared/Authentication/AuthenticationFoundationTest.php` :
  - enregistrement unique du provider et résolution singleton du contrat ;
  - conservation de la configuration Laravel (`web`, `session`, provider `users`, modèle `User`) ;
  - lecture d’un utilisateur existant sans fuite d’e-mail, de mot de passe ou de hash ;
  - retour `null` pour un utilisateur inconnu ;
  - absence de justificatif utilisable ;
  - indépendance vis-à-vis du rôle ;
  - rejet des identifiants invalides ;
  - absence d’événement d’authentification et d’écriture Audit lors de la lecture ;
- `tests/Feature/Architecture/AuthenticationIsolationTest.php` :
  - absence de dépendances interdites vers domaines, modèles, Filament, Spatie Activitylog, implémentations internes Authorization et Audit ;
  - absence de dépendance circulaire avec Authorization et Audit ;
  - signature publique et immuabilité du DTO.

Commandes de validation :

```powershell
php artisan test --do-not-cache-result --filter=Authentication
php artisan test --do-not-cache-result --filter=FilamentPanelAccess
php artisan test --do-not-cache-result --filter=AuditAuthenticationProducer
php artisan test --do-not-cache-result
composer analyse
vendor\bin\pint --test
composer validate --no-check-publish
npm run build
git diff --check
```

Les tests utilisent exclusivement SQLite `:memory:` et les réglages de `phpunit.xml`. Aucune migration n’est exécutée sur une base locale ou distante dans le cadre de ce lot.
