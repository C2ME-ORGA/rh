# Authentification — socle `Shared\Authentication` et sessions (RC-245, LOT 1 et LOT 2)

Documentation technique du socle transverse d’authentification et de la sécurisation des sessions RC-245 : responsabilités, contrat public, cycle de vie des sessions, intégration Laravel/Filament, frontières avec Authorization, Audit et Employees, sécurité et tests.

> **Périmètre actuel** : le LOT 1 a livré le socle minimal `app/Shared/Authentication` et le contrat `IdentityReader`. Le LOT 2 sécurise et documente les sessions en conservant les mécanismes natifs Laravel et Filament sans duplication : guard `web`, provider Eloquent `App\Models\User`, sessions Laravel, pages de connexion `AuditLogin` et de déconnexion Filament, middleware natif `AuthenticateSession`, listener `App\Listeners\AuditAuthenticationListener` et service public Authorization. Aucun parcours de récupération de mot de passe, aucune nouvelle page Filament, aucune révocation globale de session, aucun nouveau contrat public de session et aucune gestion métier de compte salarié ne sont ajoutés dans ces lots.

## 1. Responsabilités du domaine

| Domaine | Responsabilité |
|---|---|
| **Authentication** | Identité technique, authentification, sessions et lecture de l’existence d’une identité auprès du fournisseur Laravel. |
| **Authorization** | Rôles, permissions et décisions d’autorisation, y compris l’accès aux panneaux Filament. |
| **Audit** | Traçabilité des événements d’authentification et des opérations sensibles. |
| **Employees / RC-16** | Cycle de vie métier des comptes salariés, association compte-salarié et futures règles d’activation, de désactivation ou de révocation métier. |

Authentication ne détermine jamais si un utilisateur possède un rôle, une permission ou un droit métier. Un utilisateur sans rôle conserve donc une identité technique lisible ; les décisions d’accès restent déléguées à `App\Shared\Authorization\Contracts\AuthorizationService`.

Le socle ne fournit aucun état d’accès actif ou révoqué : la seule information disponible est l’existence technique d’une identité chez le fournisseur d’utilisateurs Laravel configuré. Cet état d’accès métier devra être défini en coordination avec RC-16.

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

Points d’intégration de session hors du namespace `App\Shared\Authentication` :

| Composant | Rôle |
|---|---|
| `App\Support\Filament\PanelDefaults` | Pile de middlewares commune aux panneaux Administration et Salarié : cookies, session, CSRF, `AuthenticateSession`, bindings et `Authenticate` Filament. |
| `App\Support\Filament\Auth\AuditLogin` | Page de connexion Filament partagée par les deux panneaux ; classe un refus d’accès au panneau pour Audit sans modifier le parcours d’authentification. |
| `Filament\Auth\Http\Controllers\LogoutController` | Déconnexion native Filament : logout du guard, invalidation de session et régénération du token CSRF. |
| `App\Listeners\AuditAuthenticationListener` | Journalisation Audit des événements `Login`, `Failed`, `Logout` et `CurrentDeviceLogout`. |

Aucun répertoire `Enums`, `Exceptions`, `Http` ou `Listeners` n’est créé dans `app/Shared/Authentication` : aucun besoin concret ne le justifie. Les identifiants invalides utilisent `InvalidArgumentException` ; une configuration de guard sans fournisseur d’utilisateurs lève `LogicException`.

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

### Contrats volontairement non créés

- **`AuthenticationService`** : aucun consommateur concret n’existe. Les connexions et déconnexions restent assurées par les mécanismes natifs Laravel et les pages Filament existantes ; créer un service de tentative de connexion ou de logout dupliquerait ces mécanismes sans besoin démontré.
- **`SessionManager`** : décision confirmée au LOT 2. Aucun domaine ni composant applicatif n’a besoin d’ouvrir, fermer ou sécuriser une session en dehors du parcours Filament natif. Les garanties attendues (régénération de session, anti-fixation, invalidation serveur, régénération CSRF, rejet des sessions expirées ou invalides) sont fournies par Laravel et Filament et vérifiées par les tests. Un service ajouté ne ferait qu’envelopper des appels natifs sans valeur architecturale ; il n’existe pas non plus de DTO de session nécessaire.
- **Contrat d’état d’accès métier** : aucun champ `is_active`, aucun statut de compte et aucune règle de révocation ne sont inventés dans ces lots. La définition de cet état devra être coordonnée avec RC-16.
- **Contrat de récupération de mot de passe** : la configuration Laravel des brokers existe, mais aucun parcours applicatif complet n’est développé dans ces lots.
- **Contrat de révocation globale de session** : hors périmètre ; aucune opération « déconnecter tous les appareils » ni révocation métier n’est exposée.

Ces contrats pourront être introduits dans un lot ultérieur uniquement si un consommateur concret et un périmètre validé le justifient.

## 4. Intégration Laravel et cycle de vie des sessions

Le socle s’appuie exclusivement sur la configuration Laravel existante, qui n’est pas modifiée par RC-245 :

- guard par défaut : `web` (`driver = session`) ;
- provider : `users` (`driver = eloquent`, modèle `App\Models\User`) ;
- sessions et cookies gérés par Laravel ;
- panneaux Administration et Salarié, pages `AuditLogin`, logout et protections `canAccessPanel()` inchangés.

La configuration de `config/session.php` conserve ses valeurs par défaut lues depuis l’environnement (`SESSION_DRIVER` avec repli `database`, `SESSION_LIFETIME` avec repli `120`, paramètres de cookie existants). Aucune durée de vie, aucun paramètre de cookie et aucune configuration `.env` ne sont modifiés par le code applicatif. Les tests s’exécutent avec le driver de session `array` imposé par `phpunit.xml` ; le comportement des drivers de production (base de données, Redis, fichier, etc.) n’est pas validé par ces tests.

### 4.1 Connexion

Les deux panneaux partagent `PanelDefaults`, qui déclare `AuditLogin` comme page de connexion et la même pile de middlewares. Le parcours réel est le suivant :

1. La page de connexion Filament effectue la limitation de tentatives, la validation des identifiants et le contrôle d’accès au panneau (`canAccessPanel()` via Authorization).
2. Filament appelle `SessionGuard::attemptWhen()`. En cas de succès, `SessionGuard::login()` écrit l’identifiant de connexion dans la session, enregistre l’empreinte du hash de mot de passe utilisée par `AuthenticateSession`, prépare le cookie « se souvenir de moi » uniquement si l’option est demandée, puis régénère l’identifiant de session avec destruction de l’ancien identifiant et régénération du token CSRF (`Store::regenerate(true)`).
3. La page Filament appelle ensuite `session()->regenerate()`, ce qui fait tourner une seconde fois l’identifiant de session et le token CSRF.
4. L’événement Laravel `Login` est émis ; `AuditAuthenticationListener` journalise `authentication.login_succeeded`. Si l’écriture Audit échoue, le listener retire le cookie de mémorisation en attente, oublie les guards, invalide la session, régénère le token CSRF et propage l’erreur.

Conséquences vérifiées par les tests :

- l’identifiant de session d’avant authentification n’est jamais conservé après une connexion réussie ; l’ancien identifiant est détruit et un cookie de session pré-authentification rejoué ne donne pas accès au panneau (protection contre la fixation de session) ;
- le token CSRF change à la connexion ;
- le comportement Filament existant et l’événement Audit de connexion sont conservés sur les deux panneaux.

### 4.2 Requêtes authentifiées et sessions invalides

Les deux panneaux appliquent la même pile, définie dans `PanelDefaults` :

- `EncryptCookies`, `AddQueuedCookiesToResponse`, `StartSession` ;
- `ShareErrorsFromSession` ;
- `PreventRequestForgery` (protection CSRF Laravel) ;
- `Filament\Http\Middleware\AuthenticateSession` (extension Filament du middleware Laravel) ;
- `SubstituteBindings`, `DispatchServingFilamentEvent` ;
- middleware d’authentification `Filament\Http\Middleware\Authenticate`, qui vérifie la session puis `canAccessPanel()`.

Filament enregistre également `Authenticate` et `AuthenticateSession` comme middlewares persistants Livewire pour les mises à jour de composants.

Fonctionnement de `AuthenticateSession` :

- à chaque requête authentifiée, il compare l’empreinte du hash de mot de passe stockée en session (`password_hash_web`) au hash actuel de l’utilisateur ; en cas d’authentification par cookie de mémorisation, il vérifie aussi la cohérence de ce cookie ;
- en cas de divergence (par exemple après changement de mot de passe), il appelle `logoutCurrentDevice()`, ce qui émet `CurrentDeviceLogout`, efface les données de session et provoque la redirection vers la page de connexion du panneau ;
- l’événement `CurrentDeviceLogout` est journalisé par Audit comme `authentication.logout` lorsqu’un utilisateur `User` est présent ;
- le middleware ne réimplémente pas la rotation de session ni le logout global d’autres appareils.

Sessions expirées ou invalides :

- une session expirée (au-delà de `session.lifetime`, contrôlée par le handler de session) ou un cookie de session invalide/inconnu ne fournit plus d’utilisateur au guard ;
- les routes protégées des deux panneaux redirigent alors vers la page de connexion du panneau concerné (`filament.admin.auth.login` ou `filament.employee.auth.login`) ;
- aucun événement Audit de déconnexion n’est émis lorsque la session n’identifie plus d’utilisateur ;
- aucun paramètre de durée de vie ou de cookie n’est modifié pour obtenir ce comportement.

### 4.3 Déconnexion

La déconnexion explicite passe par la route `POST` native de chaque panneau (`/admin/logout`, `/employee/logout`), protégée par le middleware `Authenticate` et par `PreventRequestForgery`. Le contrôleur Filament `LogoutController` exécute :

1. `Filament::auth()->logout()` : suppression de l’identifiant de connexion en session, retrait du cookie de mémorisation en attente, expiration du cookie de mémorisation présent si applicable, renouvellement du `remember_token` de l’utilisateur et émission de l’événement Laravel `Logout` ;
2. `session()->invalidate()` : vidage des données et destruction de l’identifiant de session côté handler, avec génération d’un nouvel identifiant ;
3. `session()->regenerateToken()` : régénération du token CSRF ;
4. redirection vers la page de connexion du panneau.

Conséquences vérifiées par les tests :

- la session serveur précédente est invalidée : rejouer l’ancien cookie de session sur une route protégée redirige vers la connexion ;
- le token CSRF est régénéré ;
- le cookie de mémorisation est expiré lorsque l’utilisateur s’était connecté avec « se souvenir de moi », le `remember_token` est renouvelé et rejouer l’ancien cookie de mémorisation ne réauthentifie pas l’utilisateur ;
- la déconnexion d’un invité (route protégée) redirige vers la page de connexion du panneau sans erreur ;
- si l’événement Laravel `Logout` ou `CurrentDeviceLogout` est émis sans utilisateur (`null`), le listener Audit ne lève plus d’erreur de type et n’enregistre aucun événement `authentication.logout` sans acteur `User` identifié.

### 4.4 Protection CSRF

- `PreventRequestForgery` fait partie de la pile commune des deux panneaux ; les routes de connexion/déconnexion et les mises à jour Livewire s’appuient sur les mécanismes CSRF natifs de Laravel/Filament.
- Les tokens CSRF sont renouvelés à la connexion et à la déconnexion (voir sections 4.1 et 4.3).
- Les tests vérifient la présence effective du middleware sur les deux panneaux et le renouvellement des tokens en session.
- **Limite de test** : Laravel désactive la vérification CSRF lorsque la suite s’exécute en environnement de test (`runningUnitTests()`), donc le rejet HTTP 419 d’une requête POST sans token n’est pas simulé de bout en bout dans cette suite ; il relève du middleware natif Laravel configuré sur les routes.

## 5. Interaction avec Authorization

- Authentication ne référence pas les modèles internes `Role` et `Permission`, ni les services internes Authorization.
- Aucune logique `hasRole()`, `hasPermission()` ou `authorize()` n’est dupliquée.
- `User::canAccessPanel()` et les Policies continuent d’utiliser `App\Shared\Authorization\Contracts\AuthorizationService`.
- Une session valide ne donne pas accès à un panneau non autorisé : un refus Authorization renvoie HTTP 403 sans détruire la session ni émettre d’événement de déconnexion, et l’utilisateur reste authentifié sur le panneau autorisé.
- L’existence d’une identité technique est indépendante du profil et des permissions. Si un futur besoin d’autorisation reçoit un identifiant technique, le consommateur devra résoudre l’identité puis appeler le contrat public Authorization selon les règles en vigueur.

## 6. Interaction avec Audit

- `App\Listeners\AuditAuthenticationListener` conserve le contrat Audit public et journalise `authentication.login_succeeded`, `authentication.login_failed` et `authentication.logout`.
- `app/Support/Filament/Auth/AuditLogin.php` reste inchangé et classe uniquement le refus d’accès au panneau.
- Authentication ne crée aucun listener et n’émet aucun événement Audit parallèle.
- `IdentityReader` est en lecture seule et ne produit aucun événement d’authentification ni enregistrement `activity_log`.
- Correction LOT 2 : `recordLogout()` accepte désormais un utilisateur nullable (`?Authenticatable`) car les événements Laravel `Logout` et `CurrentDeviceLogout` peuvent être émis sans utilisateur. Si aucun `User` n’est présent, le listener ignore l’événement sans erreur et sans enregistrement ; si un `User` est présent, comportement Audit inchangé (`authentication.logout`, acteur `User`, ressource `User`, identifiant technique).
- Les règles générales de journalisation Audit ne sont pas modifiées : aucun mot de passe, hash, jeton de mémorisation, identifiant ou contenu de cookie de session, token CSRF, contenu de session, donnée personnelle inutile ni trace brute de secrets ne sont enregistrés dans les événements Audit ou les logs. Les tests capturent les événements Audit et les logs émis pendant connexion/déconnexion pour vérifier l’absence de ces secrets.

## 7. Frontière avec Employees et RC-16

Le domaine Authentication ne référence pas `App\Domains\Employees` et ne consulte ni le statut du dossier salarié, ni l’association `employees.user_id`, ni les règles de désactivation ou de révocation métier.

Le socle fournit uniquement la vérification de l’existence d’une identité technique auprès du fournisseur Laravel configuré. La définition d’un état métier « compte actif / accès autorisé / accès révoqué » relève de RC-16 ou d’un lot ultérieur explicite. Toute évolution devra préciser la source de vérité et préserver l’absence de dépendance de `App\Shared` vers `App\Domains`. Aucune révocation globale de session n’est implémentée dans RC-245 LOT 2.

## 8. Règles de sécurité

- Le contrat public n’expose que l’identifiant technique `userId`.
- Aucun mot de passe en clair, hash, jeton de réinitialisation, `remember_token`, cookie de session, contenu de session ou donnée d’authentification brute n’est lu ni exposé par `IdentityReader`.
- Le service n’appelle jamais `getAuthPassword()` ni ne consulte le contenu du mot de passe ou du jeton de mémorisation.
- Le service ne journalise aucun secret et ne retourne pas le modèle Eloquent `User`.
- Les identifiants non positifs sont refusés avant toute lecture.
- Les protections de minimisation Audit, de session et de panneaux Filament sont conservées sans réimplémentation applicative du guard ou du gestionnaire de session.
- Les événements `Login`/`Failed`/`Logout`/`CurrentDeviceLogout` et les opérations réelles de session sont cohérents : la connexion réussie tourne la session et le CSRF avant l’accès au panneau, la déconnexion explicite détruit la session serveur et le CSRF, et `AuthenticateSession` vide la session sur divergence de mot de passe.
- La déconnexion sans utilisateur authentifié est sûre et n’écrit pas d’événement `authentication.logout` sans acteur utilisateur.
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

`tests/Feature/Architecture/AuthenticationIsolationTest.php` vérifie ces frontières, l’absence de dépendance circulaire avec Authorization et Audit, la signature du contrat, l’immuabilité du DTO, l’absence de lecture de mot de passe ou de jeton de mémorisation, l’absence d’exposition de types HTTP/Session/Guard/Response dans les contrats et DTO publics, et l’absence de dépendance entrante depuis Authorization ou Audit.

## 10. Tests disponibles

Tests dédiés au socle LOT 1 :

- `tests/Unit/Shared/Authentication/IdentityDataTest.php` : exposition unique de l’identifiant et refus des identifiants non positifs ;
- `tests/Feature/Shared/Authentication/AuthenticationFoundationTest.php` :
  - enregistrement unique du provider et résolution singleton du contrat ;
  - conservation de la configuration Laravel (`web`, `session`, provider `users`, modèle `User`) ;
  - lecture d’une identité existante sans exposition d’e-mail, de mot de passe, de hash ou de jeton de mémorisation ;
  - retour `null` pour une identité inconnue ;
  - indépendance vis-à-vis du contenu du mot de passe et du rôle ;
  - rejet des identifiants invalides ;
  - absence d’événement d’authentification et d’écriture Audit lors de la lecture.

Tests dédiés aux sessions LOT 2 (`tests/Feature/Shared/Authentication/AuthenticationSessionSecurityTest.php`), exécutés pour les deux panneaux lorsque le scénario le permet :

- connexion réussie : régénération de l’identifiant de session et du token CSRF, ancien identifiant pré-authentification détruit et inutilisable (anti-fixation) ;
- déconnexion explicite : invalidation de la session serveur, rotation de l’identifiant de session et du token CSRF, rejet de l’ancien cookie de session, événement Audit `authentication.logout` ;
- cookie « se souvenir de moi » : expiration au logout, renouvellement du `remember_token`, rejet de l’ancien cookie de mémorisation et de l’ancienne session (absence de réauthentification involontaire) ;
- `AuthenticateSession` : session refusée et vidée après changement de mot de passe, événement Audit `authentication.logout` unique ;
- session expirée : refus d’accès après dépassement de la durée de vie configurée, sans événement de déconnexion ;
- cookie de session invalide ou inconnu : refus d’accès sans événement Audit ;
- déconnexion sans utilisateur : événements `Logout`/`CurrentDeviceLogout` avec utilisateur `null` et logout direct sans erreur, sans événement Audit ; requête de déconnexion invité redirigée vers la connexion ;
- absence de fuite de secrets (e-mail, mot de passe, hash, jeton de mémorisation, cookie de session, cookie de mémorisation, token CSRF) dans les événements Audit et les logs ;
- cohérence des protections des deux panneaux : middlewares de session, CSRF, `AuthenticateSession`, `Authenticate`, route `POST` de logout et middleware persistants Livewire ;
- absence de régression Authorization : un refus d’accès inter-panneaux renvoie 403, ne détruit pas la session et n’émet pas de déconnexion Audit.

Tests Audit existants conservés et complétés par le scénario ci-dessus :

- `tests/Feature/Shared/Audit/AuditAuthenticationProducerTest.php` : succès/échec de connexion, refus de panneau, logout explicite, `CurrentDeviceLogout`, invalidation par `AuthenticateSession`, échecs Audit de connexion et nettoyage sans secrets dans les logs ;
- `tests/Feature/Filament/FilamentPanelAccessTest.php` : contrôles d’accès des deux panneaux et isolation des profils ;
- `tests/Feature/Architecture/AuthenticationIsolationTest.php` : frontières, absence de cycles, contrat/DTO et nouvelle vérification d’absence de types HTTP/Session/Guard/Response dans les contrats et DTO publics.

Commandes de validation :

```powershell
php artisan test --do-not-cache-result
composer analyse
vendor\bin\pint --test
composer validate --no-check-publish
npm.cmd run build
git diff --check
```

Les tests utilisent exclusivement SQLite `:memory:` et les réglages de `phpunit.xml`. Aucune migration n’est exécutée sur une base locale ou distante dans le cadre de ces lots.

## 11. Limites et réserves

- Les tests de session utilisent le driver `array` de `phpunit.xml` et la rotation temporelle de Carbon pour l’expiration ; les drivers de session de production (base de données, Redis, fichier) et la configuration runtime réelle ne sont pas validés par cette suite.
- La vérification CSRF HTTP réelle (rejet 419) n’est pas exécutée en environnement de test Laravel ; seuls la présence du middleware et le renouvellement des tokens sont couverts.
- `AuthenticateSession` et le logout restent les implémentations natives Filament/Laravel ; aucune révocation globale multi-appareils, aucune déconnexion forcée administrative et aucune gestion d’état métier de compte ne sont ajoutées.
- Aucun parcours de réinitialisation de mot de passe, d’invitation ou d’activation/désactivation de compte n’est inclus ; ces sujets relèvent des lots suivants ou de RC-16.
