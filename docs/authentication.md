# Authentification — socle `Shared\Authentication`, sessions et récupération des accès (RC-245, LOT 1 à LOT 4)

Documentation technique du socle transverse d’authentification, de la sécurisation des sessions et du parcours de récupération/réinitialisation de mot de passe RC-245 : responsabilités, contrats publics, cycle de vie des sessions, intégration Laravel/Filament, sécurité, Audit, Authorization, limites et tests.

> **Périmètre actuel** : le LOT 1 a livré le socle minimal `app/Shared/Authentication` et le contrat `IdentityReader`. Le LOT 2 sécurise et documente les connexions, déconnexions et sessions en conservant les mécanismes natifs Laravel et Filament. Le LOT 3 ajoute le parcours complet de récupération et de réinitialisation de mot de passe pour les deux panneaux Filament (Administration et Salarié), en s’appuyant sur le Password Broker Laravel, les pages Filament natives, la notification native Laravel/Filament et le listener Audit existant. Le LOT 4 finalise et vérifie l’intégration transverse avec Audit, Authorization et les deux panneaux, sans réimplémenter les mécanismes natifs : il complète le nettoyage de session en cas d’échec Audit lors d’une déconnexion et verrouille par des tests d’intégration et d’architecture les contrats, événements, frontières et non-régressions. Aucun contrat public, DTO ou service métier n’est ajouté ; aucune activation/désactivation métier de compte, invitation, gestion de rôles ou révocation globale multi-appareils n’est incluse.

## 1. Responsabilités du domaine

| Domaine | Responsabilité |
|---|---|
| **Authentication** | Identité technique, authentification, sessions, récupération et réinitialisation technique des accès via les mécanismes natifs Laravel/Filament. |
| **Authorization** | Rôles, permissions et décisions d’autorisation, y compris l’accès aux panneaux Filament. |
| **Audit** | Traçabilité des événements d’authentification, de récupération réussie et des opérations sensibles. |
| **Employees / RC-16** | Cycle de vie métier des comptes salariés, association compte-salarié et futures règles d’activation, de désactivation ou de révocation métier. |

Authentication ne détermine jamais si un utilisateur possède un rôle, une permission ou un droit métier. Le parcours de récupération réutilise le contrôle d’accès au panneau (`FilamentUser::canAccessPanel()`, adossé à Authorization) sans le modifier : il n’attribue aucun rôle, ne modifie pas `role_id` et ne rend aucun compte métier actif.

Le socle `App\Shared\Authentication` conserve son contour minimal : aucune dépendance à `App\Domains\*`, à Authorization ou à Audit. Les pages et la notification de récupération vivent dans `App\Support\Filament\Auth`, à côté de `AuditLogin`, car elles orchestrent uniquement des composants natifs Filament/Laravel et aucun domaine ni contrat inter-domaines n’a besoin d’un nouveau service.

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

app/Support/Filament/
├── PanelDefaults.php
└── Auth/
    ├── AuditLogin.php
    ├── RequestPasswordReset.php
    ├── ResetPassword.php
    └── Notifications/
        └── ResetPassword.php
```

| Composant | Rôle |
|---|---|
| `Contracts\IdentityReader` | Contrat public de lecture d’une identité technique par identifiant utilisateur, sans exposer le modèle Eloquent `User`. |
| `Data\IdentityData` | DTO immuable `final readonly` exposant uniquement l’identifiant technique `userId`. |
| `Services\LaravelIdentityReader` | Implémentation interne qui interroge le fournisseur d’utilisateurs du guard Laravel configuré pour vérifier l’existence de l’identité. |
| `Providers\AuthenticationServiceProvider` | Provider transverse enregistré dans `bootstrap/providers.php` ; lie le contrat à son implémentation en singleton. |
| `App\Support\Filament\PanelDefaults` | Configuration commune aux deux panneaux : thème, pile de middlewares, page de connexion `AuditLogin` et pages partagées `RequestPasswordReset` / `ResetPassword`. |
| `App\Support\Filament\Auth\AuditLogin` | Page de connexion Filament partagée par les deux panneaux ; classe un refus d’accès au panneau pour Audit sans modifier le parcours d’authentification. |
| `App\Support\Filament\Auth\RequestPasswordReset` | Sous-classe de la page native Filament de demande : réponse uniforme, limitations natives, Password Broker Laravel, lien signé depuis l’URL de confiance et notification C2ME. |
| `App\Support\Filament\Auth\ResetPassword` | Sous-classe de la page native Filament de réinitialisation : hydratation de l’adresse e-mail issue de l’URL signée, encadrement transactionnel de la réinitialisation pour la cohérence Audit et limitations natives. |
| `App\Support\Filament\Auth\Notifications\ResetPassword` | Notification de réinitialisation étendant la notification native Filament, elle-même extension de `Illuminate\Auth\Notifications\ResetPassword` ; contenu français et thème e-mail C2ME. |
| `App\Listeners\AuditAuthenticationListener` | Journalisation Audit des événements `Login`, `Failed`, `Logout`, `CurrentDeviceLogout` et `PasswordReset`. |
| `lang/fr/passwords.php` | Statuts français du Password Broker Laravel ; les statuts `token` et `user` partagent le même message générique. |
| `lang/fr/validation.php` | Messages français ciblés des règles de validation utilisées par les formulaires de récupération (`required`, `email`, `string`, `min.string`, `same`). |
| `resources/views/vendor/mail/html/themes/c2me.css` | Thème Markdown Laravel de la notification, aux couleurs et à la typographie C2ME. |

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
- **`SessionManager`** : décision confirmée au LOT 2. Aucun domaine ni composant applicatif n’a besoin d’ouvrir, fermer ou sécuriser une session en dehors du parcours Filament natif. Les garanties attendues sont fournies par Laravel et Filament et vérifiées par les tests.
- **Contrat ou service de récupération de mot de passe** : décision confirmée au LOT 3. Le parcours complet est fourni par le Password Broker Laravel et les pages natives Filament étendues ; aucun domaine ne consomme ce parcours par un contrat public. Un `PasswordRecoveryService` ne ferait qu’envelopper le broker et les pages sans valeur architecturale. Aucun nouveau DTO, enum ou contrat n’est créé.
- **Contrat d’état d’accès métier** : aucun champ `is_active`, aucun statut de compte et aucune règle de révocation ne sont inventés dans ces lots. La définition de cet état devra être coordonnée avec RC-16.
- **Contrat de révocation globale de session** : hors périmètre ; aucune opération « déconnecter tous les appareils » ni révocation métier n’est exposée.

Ces contrats pourront être introduits dans un lot ultérieur uniquement si un consommateur concret et un périmètre validé le justifient.

## 4. Intégration Laravel et cycle de vie des sessions

Le socle s’appuie exclusivement sur la configuration Laravel existante, qui n’est pas modifiée par RC-245 :

- guard par défaut : `web` (`driver = session`) ;
- provider : `users` (`driver = eloquent`, modèle `App\Models\User`) ;
- sessions et cookies gérés par Laravel ;
- panneaux Administration et Salarié, pages `AuditLogin`, logout et protections `canAccessPanel()` inchangés ;
- Password Broker `users` (`table = password_reset_tokens`, `expire = 60`, `throttle = 60`) inchangé.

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
- en cas de divergence (par exemple après changement de mot de passe ou réinitialisation), il appelle `logoutCurrentDevice()`, ce qui émet `CurrentDeviceLogout`, efface les données de session et provoque la redirection vers la page de connexion du panneau ;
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

**Échec d’écriture Audit lors d’une déconnexion** : le listener Audit intercepte l’exception, termine le nettoyage local déjà entamé par Laravel (`Auth::forgetGuards()`, `session()->invalidate()`, `session()->regenerateToken()`) sans retirer le cookie d’expiration du « se souvenir de moi » déjà préparé par `SessionGuard`, puis propage l’exception. Le `remember_token` a déjà été renouvelé par la déconnexion native lorsque l’utilisateur en possédait un ; la session serveur et l’ancien cookie de session ne sont plus utilisables. La réponse HTTP est une erreur (aucun faux succès), aucune ligne Audit `authentication.logout` n’est créée et l’utilisateur reste déconnecté. Le même nettoyage s’applique à `CurrentDeviceLogout` émis par `AuthenticateSession`.

### 4.4 Protection CSRF

- `PreventRequestForgery` fait partie de la pile commune des deux panneaux ; les routes de connexion/déconnexion et les mises à jour Livewire s’appuient sur les mécanismes CSRF natifs de Laravel/Filament.
- Les tokens CSRF sont renouvelés à la connexion et à la déconnexion (voir sections 4.1 et 4.3).
- Les tests vérifient la présence effective du middleware sur les deux panneaux et le renouvellement des tokens en session.
- **Limite de test** : Laravel désactive la vérification CSRF lorsque la suite s’exécute en environnement de test (`runningUnitTests()`), donc le rejet HTTP 419 d’une requête POST sans token n’est pas simulé de bout en bout dans cette suite ; il relève du middleware natif Laravel configuré sur les routes.

## 5. Récupération et réinitialisation du mot de passe (LOT 3)

### 5.1 Activation et parcours des deux panneaux

`PanelDefaults::configure()` ajoute `->passwordReset(RequestPasswordReset::class, ResetPassword::class)`. Les mêmes classes sont donc partagées par les panneaux Administration et Salarié, sans duplication de logique entre panneaux.

Routes natives Filament activées pour chaque panneau :

- Administration :
  - `GET /admin/password-reset/request` — nom `filament.admin.auth.password-reset.request` ;
  - `GET /admin/password-reset/reset` — nom `filament.admin.auth.password-reset.reset`, protégée par le middleware `signed` ;
- Salarié :
  - `GET /employee/password-reset/request` — nom `filament.employee.auth.password-reset.request` ;
  - `GET /employee/password-reset/reset` — nom `filament.employee.auth.password-reset.reset`, protégée par le middleware `signed`.

La page de connexion native Filament affiche l’action « Mot de passe oublié ? » vers la route de demande du panneau courant dès que `hasPasswordReset()` est vrai. Les pages récupèrent automatiquement le thème C2ME, les logos clair/sombre, le mode clair/sombre/système, la typographie Inter, les composants de formulaire, les états de chargement, les notifications et les erreurs de validation Filament natifs.

### 5.2 Demande de récupération

La page `App\Support\Filament\Auth\RequestPasswordReset` étend la page native Filament. Elle surcharge `request()` uniquement pour garantir la réponse uniforme et l’URL de confiance, tout en conservant le broker, le Timebox, la limitation de tentatives et la gestion de collision natives. Elle conserve le formulaire et la validation natifs de l’adresse e-mail, ainsi que :

- la limitation Livewire native Filament : 2 tentatives par minute et par IP pour la méthode `request` ;
- une seule fenêtre `Timebox` Laravel de 200 ms (`config('auth.timebox_duration')`) englobant la pré-vérification du compte (`PasswordBroker::getUser()`, contrôle `canAccessPanel()`) et l’appel à `sendResetLink()` : aucune recherche d’utilisateur ni contrôle d’accès n’est effectué hors de cette fenêtre ;
- le Password Broker Laravel `users` et le throttling broker configuré (60 secondes entre deux jetons pour un même compte).

Comportement fonctionnel :

1. L’adresse e-mail est validée côté serveur par le formulaire Filament (format e-mail, champ obligatoire) indépendamment de l’existence du compte.
2. Le broker résout l’utilisateur et vérifie l’accès au panneau courant via `canAccessPanel()`.
3. Pour un compte autorisé sur le panneau, le broker génère le jeton, applique son throttling, puis la notification C2ME est envoyée. Pour un compte inexistant, sans accès au panneau courant ou dont le jeton est encore throttlé, aucun e-mail n’est envoyé.
4. Dans tous les cas fonctionnels (compte existant autorisé, compte inexistant, compte d’un autre panneau, throttling broker, collision concurrente de création de jeton), la page affiche exactement la même notification de succès générique :
   - titre « Demande de réinitialisation envoyée » ;
   - corps « Si un compte correspond à cette adresse e-mail, un lien de réinitialisation vous a été envoyé. Pensez à vérifier vos courriers indésirables. » ;
   - statut `success`.
5. Le formulaire est vidé dans tous ces cas et aucun message d’échec spécifique n’est affiché. Une fois la limite Livewire de 2 tentatives atteinte, la notification générique de limitation « Trop de tentatives » s’applique quel que soit le compte, sans révéler son existence.
6. Aucune adresse e-mail saisie n’est journalisée par l’application et aucun événement Audit n’est créé pour une demande de récupération.

Le compte demandeur doit pouvoir accéder au panneau depuis lequel la demande est faite : un utilisateur Salarié ne reçoit pas de lien depuis le panneau Administration et inversement. Cette vérification réutilise `FilamentUser::canAccessPanel()` et Authorization ; elle n’attribue aucun rôle et ne modifie pas `role_id`. Le message affiché reste néanmoins identique.

### 5.3 Lien signé et URL de confiance

Filament génère nativement une URL signée (middleware `signed`) contenant l’adresse e-mail, le jeton et une signature HMAC calculée par le générateur d’URL Laravel. La page personnalisée ne génère pas de jeton parallèle : elle appelle `PasswordBroker::sendResetLink()` et construit le lien avec `UrlGenerator::signedRoute()`.

Le lien est généré à partir de l’URL de confiance configurée dans `config('app.url')` (variable `APP_URL`), et non à partir de l’en-tête HTTP `Host` de la requête : un générateur d’URL cloné reçoit une requête construite depuis cette racine de confiance, puis la route native `filament.<panneau>.auth.password-reset.reset` du panneau courant est signée. Le lien :

- pointe vers la route de réinitialisation du panneau qui a reçu la demande ;
- contient l’adresse e-mail et le jeton nécessaires au Password Broker, ainsi que la signature ; aucune autre donnée personnelle n’est ajoutée ;
- est exploitable directement dans un navigateur ;
- est rejeté (HTTP 403) si l’adresse e-mail, le jeton ou la signature sont modifiés, ou si la signature est absente.

### 5.4 Password Broker et sécurité des jetons

Le parcours utilise exclusivement le Password Broker Laravel `users` configuré dans `config/auth.php`, qui n’est pas modifié :

- table `password_reset_tokens` existante (migration Laravel centrale) ;
- expiration : 60 minutes ;
- throttling : 60 secondes ;
- jeton aléatoire généré par `DatabaseTokenRepository` et stocké haché en base ; le jeton en clair n’est présent que dans le lien envoyé par e-mail ;
- validation native par le broker : utilisateur associé à l’adresse e-mail, jeton existant et non expiré, empreinte du jeton valide ;
- consommation à usage unique : le broker supprime le jeton après une réinitialisation réussie ;
- aucun broker, dépôt de jetons ou algorithme de génération parallèle n’est implémenté dans l’application.

Une tentative avec un jeton invalide, expiré, associé à une autre adresse e-mail ou déjà consommé est refusée sans modification du mot de passe, du `remember_token` ni création d’événement Audit. Les statuts `passwords.token` et `passwords.user` partagent le même message français générique « Ce lien de réinitialisation est invalide ou a expiré. », ce qui évite de distinguer l’existence d’un compte via ce formulaire.

La page de réinitialisation applique en plus les limitations natives Filament : 2 tentatives par minute et par IP (`rateLimit(2)`) ainsi que le limiteur par adresse e-mail et broker (`filament:auth:reset_password:rate_limit:*`). Les notifications de limitation sont en français.

### 5.5 Formulaire de réinitialisation et politique de mot de passe

La page `App\Support\Filament\Auth\ResetPassword` étend la page native Filament `ResetPassword`.

- **Hydratation de l’adresse e-mail** : la page personnalisée réaffecte explicitement à la propriété verrouillée `email` l’adresse issue du paramètre de montage ou de la requête signée, puis remplit le formulaire. L’adresse est affichée en champ désactivé et verrouillé par Livewire ; elle reste liée à la signature de l’URL et au jeton.
- **Validation serveur** : les champs mot de passe et confirmation sont validés côté serveur par le composant Filament natif. Un mot de passe non conforme ou une confirmation différente laisse le mot de passe et le jeton inchangés et affiche les erreurs de validation en français.
- **Politique de mot de passe** : aucune politique spécifique n’existait dans le projet ; le parcours conserve la règle native Laravel 13 utilisée par Filament : `Illuminate\Validation\Rules\Password::default()`, soit un minimum de 8 caractères, une chaîne obligatoire et la confirmation identique (`same:passwordConfirmation`). Aucune complexité arbitraire supplémentaire n’est ajoutée. Cette règle est cohérente avec les autres parcours Filament standard.
- **Stockage** : le nouveau mot de passe est hashé par le mécanisme Laravel natif (callback Filament `Hash::make()` et cast `hashed` du modèle `User`) ; il n’est jamais enregistré en clair, exposé dans un DTO/contrat ou journalisé.
- **Confirmation et redirection** : en cas de succès, la notification française « Votre mot de passe a été réinitialisé. » est affichée et l’utilisateur est redirigé vers la page de connexion du panneau (`filament.admin.auth.login` ou `filament.employee.auth.login`). La réinitialisation ne connecte pas automatiquement l’utilisateur.
- **Limitation** : les limitations Filament et broker décrites en 5.4 s’appliquent.

La réinitialisation est encadrée dans `DB::transaction()` autour de l’appel natif `parent::resetPassword()` : la mise à jour du mot de passe, la rotation du `remember_token`, la suppression du jeton et l’écriture Audit de succès sont ainsi validées ou annulées ensemble (voir 5.7).

### 5.6 Conséquences sur les sessions, le cookie de mémorisation et les mots de passe

Le callback natif Filament de réinitialisation :

- remplace le hash du mot de passe (`getAuthPasswordName()`), ce qui rend l’ancien mot de passe inutilisable pour une connexion ultérieure ;
- renouvelle le `remember_token` (`Str::random(60)`), ce qui invalide les anciens cookies « se souvenir de moi » ;
- émet l’événement Laravel `PasswordReset` ;
- le Password Broker supprime ensuite le jeton de réinitialisation.

Conséquences vérifiées par les tests sur les deux panneaux :

- l’ancien mot de passe est refusé à la connexion, le nouveau est accepté ;
- le hash stocké change, n’est pas le mot de passe en clair et passe `Hash::check()` ;
- le `remember_token` est renouvelé et non vide ;
- l’ancien cookie de mémorisation ne réauthentifie plus l’utilisateur ;
- les sessions ouvertes avant la réinitialisation sont invalidées à la requête suivante par `AuthenticateSession` (comparaison de l’empreinte du hash en session) : le middleware déconnecte l’appareil, émet `CurrentDeviceLogout` journalisé `authentication.logout`, et la session rejouée redirige vers la connexion du panneau ;
- l’utilisateur n’est pas connecté automatiquement après la réinitialisation ;
- le jeton est consommé et ne peut pas être réutilisé.

Aucune révocation globale multi-appareils supplémentaire ni règle d’historique de mot de passe n’est ajoutée : `AuthenticateSession` invalide les sessions existantes à leur prochaine requête, et Laravel/Filament ne fournit pas de mécanisme empêchant de ressaisir la même chaîne de mot de passe lors d’une nouvelle réinitialisation.

### 5.7 Notification e-mail

La notification `App\Support\Filament\Auth\Notifications\ResetPassword` étend `Filament\Auth\Notifications\ResetPassword`, qui étend elle-même `Illuminate\Auth\Notifications\ResetPassword`. Le mécanisme natif Laravel/Filament est donc conservé (canal mail, mise en file native `ShouldQueue`, protection du destinataire prévu par Filament).

La notification :

- est créée uniquement dans le callback d’envoi du Password Broker pour le panneau autorisé ;
- utilise l’URL signée de confiance (panneau courant) ;
- est rédigée en français :
  - objet « Réinitialisation de votre mot de passe — RH C2ME » ;
  - présentation de la demande de réinitialisation pour un compte RH C2ME ;
  - lien d’action « Réinitialiser mon mot de passe » ;
  - durée de validité lue depuis la configuration du Password Broker (60 minutes par défaut) et mention du caractère à usage unique ;
  - mention que le message peut être ignoré si l’utilisateur n’est pas à l’origine de la demande ;
- ne contient ni nom ni adresse e-mail dans le corps du message (l’adresse e-mail figure uniquement dans les paramètres du lien signé, nécessaires au broker) ;
- utilise le thème e-mail Markdown C2ME `resources/views/vendor/mail/html/themes/c2me.css` (couleurs `#0050D7` / `#071D49`, surfaces `#F3F5F9`, typographie Inter avec replis système).

Aucune modification n’est apportée à `.env`, `config/mail.php` ou aux paramètres SMTP. Les tests utilisent `Notification::fake()` et n’envoient aucun e-mail réel ; en production, la livraison dépend du transport mail et du worker de file configurés (la notification Filament native est `ShouldQueue`, traitée en `sync` dans les tests).

### 5.8 Intégration Audit

`AuditAuthenticationListener` écoute également `Illuminate\Auth\Events\PasswordReset`. Après une réinitialisation réussie uniquement, il journalise via le contrat public `AuditLogger` :

| Action | Déclencheur | Acteur / ressource | Motif d’échec | Métadonnées |
|---|---|---|---|---|
| `authentication.password_reset_succeeded` | Événement `Illuminate\Auth\Events\PasswordReset` émis par le callback Filament après mise à jour du mot de passe | `user` + identifiant ; ressource `User` + identifiant | — | `source=web`, `operation=password_reset` |

Le logger Audit complète l’enveloppe normalisée : résultat `success`, date/heure, UUID d’événement, adresse IP, `correlation_id` résolu depuis le contexte Audit (`AssignAuditCorrelationId` en requête HTTP, ou généré par le logger). Aucune donnée suivante n’est enregistrée dans l’événement, ses propriétés ou les logs : mot de passe, hash, jeton de réinitialisation, lien de récupération, cookie, adresse e-mail saisie lors d’une demande, contenu de notification.

Aucun événement Audit n’est créé pour une demande de récupération, une validation échouée, un jeton invalide/expiré/déjà consommé ou une tentative refusée.

**Échec d’écriture Audit** : le contrat `AuditLogger` impose de propager les exceptions d’écriture. La page `ResetPassword` encadre la réinitialisation native dans une transaction SQL ; si l’écriture Audit échoue, l’exception est propagée et la transaction est annulée : le mot de passe, le `remember_token` et le jeton de réinitialisation restent inchangés (le jeton n’est pas consommé) et aucune ligne Audit n’est créée. Les compteurs de limitation Livewire et du broker ne sont pas annulés par le rollback SQL ; l’utilisateur peut réessayer avec le même lien après la fenêtre de limitation éventuelle lorsque l’Audit redevient disponible. Aucune infrastructure Audit ni règle générale Audit n’est modifiée.

**Corrélation et acteur** : les événements d’authentification sont construits sans identifiant saisi, sans mot de passe et sans secret. Le `correlation_id` est résolu par le logger Audit depuis `AuditContext` (alimenté par `AssignAuditCorrelationId` pour chaque requête HTTP) ou généré à défaut ; chaque événement persisté porte un UUID de corrélation. Les échecs de connexion restent volontairement `anonymous` sans `actorId` ni ressource afin de ne pas exposer le compte testé dans l’événement.

## 6. Interaction avec Authorization

- Authentication ne référence pas les modèles internes `Role` et `Permission`, ni les services internes Authorization.
- Aucune logique `hasRole()`, `hasPermission()` ou `authorize()` n’est dupliquée.
- `User::canAccessPanel()` et les Policies continuent d’utiliser `App\Shared\Authorization\Contracts\AuthorizationService`.
- Une session valide ne donne pas accès à un panneau non autorisé : un refus Authorization renvoie HTTP 403 sans détruire la session ni émettre d’événement de déconnexion, et l’utilisateur reste authentifié sur le panneau autorisé.
- L’existence d’une identité technique est indépendante du profil et des permissions. Si un futur besoin d’autorisation reçoit un identifiant technique, le consommateur devra résoudre l’identité puis appeler le contrat public Authorization selon les règles en vigueur.
- La récupération de mot de passe réutilise `canAccessPanel()` pour limiter l’envoi et la réinitialisation au panneau autorisé ; elle n’attribue jamais de rôle et ne rend aucun compte actif. Un compte sans rôle ou d’un autre panneau conserve son `role_id` et reçoit la même réponse générique sans lien.

## 7. Interaction avec Audit

- `App\Listeners\AuditAuthenticationListener` conserve le contrat Audit public et journalise `authentication.login_succeeded`, `authentication.login_failed`, `authentication.logout` et `authentication.password_reset_succeeded`.
- `app/Support/Filament/Auth/AuditLogin.php` reste inchangé et classe uniquement le refus d’accès au panneau.
- Authentication ne crée aucun listener et n’émet aucun événement Audit parallèle en dehors du listener existant.
- `IdentityReader` est en lecture seule et ne produit aucun événement d’authentification ni enregistrement `activity_log`.
- Les règles générales de journalisation Audit ne sont pas modifiées : aucun mot de passe, hash, jeton de mémorisation ou de réinitialisation, lien de récupération, identifiant ou contenu de cookie de session, token CSRF, contenu de session, adresse e-mail saisie lors d’une demande, donnée personnelle inutile ni trace brute de secrets ne sont enregistrés dans les événements Audit ou les logs. Les tests capturent les événements Audit et les logs émis pendant demande/réinitialisation pour vérifier l’absence de ces secrets.
- En cas d’échec d’écriture Audit, la propagation est conservée pour toutes les actions : nettoyage de session pour une connexion réussie ou une déconnexion, rollback SQL pour une réinitialisation, exception directe pour un échec de connexion.

## 8. Frontière avec Employees et RC-16

Le domaine Authentication ne référence pas `App\Domains\Employees` et ne consulte ni le statut du dossier salarié, ni l’association `employees.user_id`, ni les règles de désactivation ou de révocation métier.

Le parcours de récupération ne crée, n’active, ne désactive ni ne révoque aucun compte métier ; il ne modifie pas `role_id` et ne consulte pas le dossier salarié. La définition d’un état métier « compte actif / accès autorisé / accès révoqué » relève de RC-16 ou d’un lot ultérieur explicite. Aucune révocation globale de session n’est implémentée dans RC-245.

## 9. Règles de sécurité

- Le contrat public n’expose que l’identifiant technique `userId`.
- Aucun mot de passe en clair, hash, jeton de réinitialisation, `remember_token`, cookie de session, contenu de session ou donnée d’authentification brute n’est lu ni exposé par `IdentityReader`.
- Le service n’appelle jamais `getAuthPassword()` ni ne consulte le contenu du mot de passe ou du jeton de mémorisation.
- Le service ne journalise aucun secret et ne retourne pas le modèle Eloquent `User`.
- Les identifiants non positifs sont refusés avant toute lecture.
- Les protections de minimisation Audit, de session et de panneaux Filament sont conservées sans réimplémentation applicative du guard ou du gestionnaire de session.
- La demande de récupération renvoie une réponse uniforme et n’écrit aucun Audit ; l’adresse saisie n’est pas journalisée.
- Les liens de réinitialisation sont signés et générés depuis `APP_URL`, pas depuis l’en-tête `Host` ; toute altération de l’adresse, du jeton ou de la signature est refusée.
- Les jetons sont générés, stockés hachés, expirés, throttlés, associés à l’adresse et consommés par le Password Broker Laravel ; aucun système parallèle n’existe.
- Le jeton et le mot de passe ne sont jamais présents dans les événements Audit ou les logs ; les erreurs de jeton sont génériques.
- La réinitialisation ne connecte pas automatiquement l’utilisateur, renouvelle le `remember_token`, invalide les anciennes sessions via `AuthenticateSession`, refuse l’ancien mot de passe à la connexion et ne modifie aucun rôle.
- En cas d’échec Audit, la transaction de réinitialisation est annulée et l’exception est propagée conformément au contrat `AuditLogger`.
- La déconnexion sans utilisateur authentifié est sûre et n’écrit pas d’événement `authentication.logout` sans acteur utilisateur.
- En cas d’échec Audit pendant une déconnexion, la session est tout de même invalidée, le token CSRF renouvelé, le cookie de mémorisation expiré et l’ancien cookie de session rejeté ; l’exception est propagée sans faux succès.
- Le socle n’effectue aucune écriture en base de données en dehors du parcours natif de réinitialisation et n’exige aucune migration supplémentaire.

## 10. Dépendances autorisées et interdites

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

Le parcours de récupération dans `app/Support/Filament/Auth` reste limité aux types natifs Laravel/Filament et au modèle `User` via le broker ; il ne référence aucun domaine métier, aucun namespace Audit et aucun namespace Authorization, même public. Le listener d’authentification consomme uniquement les contrats, DTO et enums publics Audit et ne référence ni Authorization ni les internes Audit.

`tests/Feature/Architecture/AuthenticationIsolationTest.php` vérifie ces frontières, l’absence de dépendance sortante d’Authentication et de `app/Support/Filament/Auth` vers Audit ou Authorization, l’absence de dépendance entrante depuis Authorization/Audit ou le listener, la signature du contrat, l’immuabilité du DTO, l’absence de lecture de mot de passe ou de jeton de mémorisation dans le socle, l’absence d’exposition de types HTTP/Session/Guard/Response dans les contrats et DTO publics. `tests/Feature/Architecture/AuthenticationPasswordRecoveryArchitectureTest.php` vérifie en complément l’extension des pages/notification natives Filament et Laravel, l’absence de génération de jeton ou de hachage parallèle, l’absence de broker/dépôt de jetons personnalisé, l’absence de dépendance aux domaines, à Audit ou à Authorization et le maintien du contour public minimal d’Authentication.

Ces contrôles encadrent l’absence de cycle impliquant Authentication. Les échanges préexistants entre Audit et Authorization (consommation de `AuthorizationService` par les policies/notifications Audit et des contrats Audit par les producteurs Authorization) restent limités à leurs contrats publics et ne font pas intervenir Authentication.

## 11. Tests disponibles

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
- déconnexion avec échec Audit : propagation de l’erreur (HTTP 500), invalidation de la session, rotation du token CSRF, expiration du cookie de mémorisation, renouvellement du `remember_token`, rejet des anciens cookies et absence de faux événement de succès ;
- cookie « se souvenir de moi » : expiration au logout, renouvellement du `remember_token`, rejet de l’ancien cookie de mémorisation et de l’ancienne session ;
- `AuthenticateSession` : session refusée et vidée après changement de mot de passe, événement Audit `authentication.logout` unique ;
- session expirée et cookie de session invalide : refus d’accès sans événement Audit ;
- déconnexion sans utilisateur : événements `Logout`/`CurrentDeviceLogout` avec utilisateur `null` et logout direct sans erreur ;
- absence de fuite de secrets (e-mail, mot de passe, hash, jeton de mémorisation, cookie de session, cookie de mémorisation, token CSRF) dans les événements Audit et les logs ;
- cohérence des protections des deux panneaux : middlewares, CSRF, `AuthenticateSession`, `Authenticate`, route `POST` de logout et middlewares persistants Livewire ;
- absence de régression Authorization : un refus d’accès inter-panneaux renvoie 403 sans détruire la session ni émettre de déconnexion Audit.

Tests dédiés à la récupération/réinitialisation LOT 3 :

- `tests/Feature/Shared/Authentication/AuthenticationPasswordRecoveryTest.php`, avec scénarios sur les deux panneaux :
  - demande : envoi de la notification uniquement au compte existant autorisé, réponse et état de formulaire identiques pour un compte inexistant, absence d’envoi pour un compte d’un autre panneau, aucun rôle attribué/nouveau accès, throttling Livewire et throttling broker, absence d’Audit et de données sensibles dans les logs ;
  - temporisation : pré-vérification du compte et appel `sendResetLink()` exécutés dans la même fenêtre `Timebox` pour les trois cas (compte autorisé, inexistant, interdit sur le panneau), sur les deux panneaux, avec durée minimale effective et réponse uniforme ;
  - collisions et erreurs : collision de jeton `UniqueConstraintViolationException` traitée comme une réponse uniforme sans envoi, autre erreur base propagée sans faux succès ;
  - lien : URL de confiance issue de `APP_URL` malgré un hôte de requête différent, signature valide, rejet 403 d’une adresse, d’un jeton ou d’une signature modifiés ;
  - réinitialisation : hydratation de l’e-mail et du jeton depuis la requête signée, mise à jour du mot de passe et du `remember_token`, hash vérifié, jeton consommé, non-connexion automatique, redirection vers la connexion, ancien mot de passe refusé, nouveau accepté, ancienne session rejetée, ancien cookie de mémorisation rejeté ;
  - jetons : invalide, expiré, autre adresse e-mail, déjà consommé, panneau différent (jeton consommé par le mécanisme natif, aucune modification du mot de passe, du rôle, des droits ou de l’Audit) ;
  - validation : mot de passe trop court, confirmation différente, champs vides, messages français, politique Laravel par défaut (8 caractères) acceptée ;
  - absence de fuite d’e-mail, mots de passe, hashes, jetons, URL de réinitialisation et `remember_token` dans les logs et les événements Audit.
- `tests/Feature/Filament/FilamentPasswordRecoveryTest.php` :
  - pages partagées et routes signées des deux panneaux ;
  - action « Mot de passe oublié ? » sur les deux pages de connexion ;
  - rendu des pages de demande et de réinitialisation avec thème C2ME, logos clair/sombre et libellés français ;
  - notification native Filament/Laravel, `ShouldQueue`, contenu français, durée de validité, mention d’ignorance, absence de nom/e-mail dans le corps, thème e-mail C2ME rendu.
- `tests/Feature/Shared/Audit/AuditPasswordResetProducerTest.php` :
  - événement `authentication.password_reset_succeeded` unique sur succès avec acteur `User`, ressource `User`, résultat succès, IP, UUID et `correlation_id`, sans e-mail, mot de passe, hash, jeton, lien ou `remember_token` ;
  - aucune trace Audit pour demande, jeton invalide ou validation échouée ;
  - réutilisation du `correlation_id` disponible via `AuditContext` ;
  - événement `PasswordReset` sans utilisateur ignoré ;
  - échec d’écriture Audit : propagation, rollback complet mot de passe/`remember_token`/jeton, aucune ligne Audit, absence de secrets dans les logs, réessai réussi avec le même jeton.
- `tests/Feature/Architecture/AuthenticationPasswordRecoveryArchitectureTest.php` : architecture et absence de duplication des mécanismes natifs.

Tests Audit existants conservés et complétés :

- `tests/Feature/Shared/Audit/AuditAuthenticationProducerTest.php` : succès/échec de connexion, refus de panneau, logout explicite, `CurrentDeviceLogout`, invalidation par `AuthenticateSession`, corrélation des quatre événements via `AuditContext`, échecs Audit de connexion et nettoyage sans secrets dans les logs ;
- `tests/Feature/Filament/FilamentPanelAccessTest.php` : contrôles d’accès des deux panneaux et isolation des profils ;
- `tests/Feature/Architecture/AuthenticationIsolationTest.php` et `AuthenticationPasswordRecoveryArchitectureTest.php` : absence de dépendance entrante/sortante entre Authentication et Audit/Authorization, absence de cycle impliquant Authentication et absence de duplication des mécanismes natifs.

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

## 12. Limites et réserves

- Les tests de session utilisent le driver `array` de `phpunit.xml` et la rotation temporelle de Carbon pour l’expiration ; les drivers de session de production (base de données, Redis, fichier) et la configuration runtime réelle ne sont pas validés par cette suite.
- La vérification CSRF HTTP réelle (rejet 419) n’est pas exécutée en environnement de test Laravel ; seuls la présence du middleware et le renouvellement des tokens sont couverts.
- Les tests de récupération utilisent `Notification::fake()` et le transport mail `array` de `phpunit.xml` ; aucun e-mail réel n’est envoyé et les paramètres SMTP de production ne sont ni modifiés ni validés. La notification native Filament est `ShouldQueue` : son envoi effectif en production dépend du worker de file configuré (traitement `sync` dans les tests).
- La génération du lien de réinitialisation dépend d’une `APP_URL` correctement configurée ; la valeur locale ou de production n’est pas déduite de `Host`. Les tests vérifient l’usage de la racine configurée et le rejet des signatures altérées.
- Le parcours repose sur les pages Filament 5.12.7 installées ; la page `ResetPassword` étendue réaffecte explicitement l’adresse e-mail issue de l’URL signée car la version installée ne l’affectait pas à la propriété verrouillée utilisée par `resetPassword()`. Toute montée de version Filament devra rejouer les tests de récupération.
- Comme dans le mécanisme natif Filament, un jeton valide présenté sur le formulaire d’un autre panneau est refusé par le contrôle `canAccessPanel()` (message générique, aucune mutation du mot de passe, du rôle ou des droits) et consommé par le Password Broker ; le lien généré reste lié au panneau demandeur par sa route signée. Cette consommation est inhérente au mécanisme natif retenu : le callback Filament refuse la mutation puis le Password Broker supprime le jeton après le retour du callback. L’éviter exigerait de contourner le Password Broker ou de réimplémenter la page Filament, ce qui est exclu par le périmètre ; le comportement est donc conservé et couvert par un test dédié.
- `AuthenticateSession` et le logout restent les implémentations natives Filament/Laravel ; aucune révocation globale multi-appareils, aucune déconnexion forcée administrative et aucune gestion d’état métier de compte ne sont ajoutées. Les sessions existantes sont invalidées à leur prochaine requête, pas purgées immédiatement côté serveur pour tous les drivers.
- Aucune règle d’historique empêchant de choisir à nouveau la même chaîne de mot de passe n’est ajoutée : la politique native Laravel 13 (minimum 8 caractères et confirmation) est conservée, et l’ancien mot de passe n’est plus accepté pour se connecter dès lors que le hash a changé.
- Les tests s’exécutent sur SQLite `:memory:` ; la cohérence transactionnelle de la réinitialisation et de l’écriture Audit, ainsi que les échecs Audit de connexion/déconnexion, ne sont pas revalidés sur MySQL/MariaDB ou un autre driver réel. Le comportement des verrous, transactions et sessions de production (base de données/Redis) reste à valider en intégration isolée.
- En cas d’échec Audit pendant une réinitialisation, les compteurs de limitation Livewire et du broker ne sont pas annulés par le rollback SQL : l’utilisateur peut être temporairement limité avant de pouvoir réessayer avec le même jeton.
- En cas d’échec Audit pendant une déconnexion, l’exception est propagée (réponse d’erreur) et la session est invalidée ; le cookie de mémorisation est expiré et le `remember_token` renouvelé par le mécanisme natif, mais aucun événement Audit n’est disponible pour cette déconnexion.
- Les pages de récupération réutilisent les composants et le thème natifs Filament ; les tests vérifient le rendu HTML, les libellés français, les logos, le thème clair/sombre et les erreurs de validation, mais ne remplacent pas une recette navigateur avec lecteur d’écran ni un audit d’accessibilité outillé.
- Aucun parcours d’invitation, d’activation/désactivation de compte, de gestion des rôles ou de révocation métier n’est inclus ; ces sujets relèvent des lots suivants ou de RC-16.
