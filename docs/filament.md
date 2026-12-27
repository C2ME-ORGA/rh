# Panels Filament — Administration et Salarié (RC-243)

Documentation des panels Filament séparés et des Resources Authorization du LOT 6.2 de RC-243 : configuration, contrôle d’accès par profil, permissions, séparation des ressources et tests.

> **Périmètre actuel** : les LOT 1 à 6.2 de RC-243 sont implémentés. Les panels Administration et Salarié sont créés et protégés par profil, et le panel Salarié propose une page personnelle en lecture seule `/employee/mon-dossier`. Le LOT 6.2 ajoute dans le panel Administration trois Resources d’habilitation : `RoleResource` et `PermissionResource` en consultation, `UserRoleAssignmentResource` pour consulter les attributions et attribuer, changer ou retirer les profils système. Le LOT 1 — Socle graphique Filament C2ME ajoute le thème CSS partagé, la palette C2ME, les logos horizontaux et les modes clair/sombre/système communs aux deux panels (voir section 4). Le LOT 2 ajoute les dashboards dédiés `AdminDashboard` et `EmployeeDashboard`, avec leurs zones de widgets placeholder sans donnée métier (voir section 4).

## 1. Vue d’ensemble des panels

Filament **v5.12.7** est utilisé avec un fichier de configuration absent (`config/filament.php` non publié) : les panels sont configurés par leurs providers respectifs, enregistrés dans `bootstrap/providers.php`.

| Panneau | Identifiant | Provider | Chemin | Panel par défaut | Profils autorisés |
|---|---|---|---|---|---:|---|
| Administration | `admin` | `App\Providers\Filament\AdminPanelProvider` | `/admin` | Oui | `technical_admin`, `management` |
| Salarié | `employee` | `App\Providers\Filament\EmployeePanelProvider` | `/employee` | Non | `employee` |

Chaque panel possède sa propre page de connexion et ses propres routes :

- Administration : `/admin`, `/admin/login`, `/admin/logout` et routes de ressources administratives ;
- Salarié : `/employee`, `/employee/mon-dossier` (page personnelle en lecture seule), `/employee/login`, `/employee/logout`.

Les deux panels utilisent le guard Laravel `web` (session + provider Eloquent). Il n’existe pas de guard ou de session séparé par panel ; l’accès croisé est bloqué par le contrôle `canAccessPanel()` appliqué par Filament.

## 2. Matrice d’accès

| Profil utilisateur (`roles.code`) | `/admin` | `/employee` |
|---|:---:|:---:|
| `technical_admin` — Administrateur technique | Autorisé | Refusé (403) |
| `management` — Direction | Autorisé | Refusé (403) |
| `employee` — Salarié | Refusé (403) | Autorisé |
| Aucun profil (`users.role_id = NULL`) | Refusé (403) | Refusé (403) |
| Profil inconnu | Refusé (403) | Refusé (403) |
| Non authentifié | Redirection vers `/admin/login` | Redirection vers `/employee/login` |

Le contrôle d’accès au panel repose strictement sur le **profil**. Les permissions métier (`employees.*`, `authorization.*`) restent responsables des actions et ressources autorisées à l’intérieur d’un panel et ne donnent jamais accès à un panel à elles seules.

## 3. Fonctionnement de `canAccessPanel()`

`App\Models\User` implémente `Filament\Models\Contracts\FilamentUser` et expose :

```php
public function canAccessPanel(Panel $panel): bool
{
    foreach (PanelAccess::allowedRoleCodes($panel->getId()) as $roleCode) {
        if (app(AuthorizationService::class)->hasRole($this, $roleCode)) {
            return true;
        }
    }

    return false;
}
```

- `App\Support\Filament\PanelAccess` centralise les identifiants `admin` et `employee` et la matrice identifiant → codes de profils autorisés.
- Un identifiant de panel inconnu retourne une liste vide et est refusé.
- Le profil est vérifié via le contrat public `AuthorizationService::hasRole()`, fondé sur le registre, les rôles persistés et `users.role_id`.
- Aucune requête SQL, aucun modèle interne `Role` et aucune logique métier ne sont écrits dans les providers Filament.
- Filament applique ce contrôle au middleware `Authenticate` de chaque panel et lors de la connexion (`Login`) : un utilisateur du mauvais profil ne peut ni se connecter au panel ni atteindre une URL directe du panel.
- Un utilisateur authentifié avec le mauvais profil reçoit un HTTP 403 ; un invité est redirigé vers la page de connexion du panel demandé.

## 4. Socle graphique partagé et indépendance des panneaux

### Architecture du thème partagé (LOT 1)

`App\Support\Filament\PanelDefaults` mutualise le socle graphique commun aux deux panneaux, sans fusionner leur configuration métier :

- `viteTheme('resources/css/filament/c2me/theme.css')` ;
- palette primaire C2ME commune (`colors(['primary' => ...])`) ;
- modes clair, sombre et système (`darkMode()`, `themeSwitcher()`, `defaultThemeMode(ThemeMode::System)`) ;
- sélecteur de thème natif Filament ;
- navigation latérale réductible sur bureau (`sidebarCollapsibleOnDesktop(true)`) ;
- logos horizontaux clair et sombre ainsi que leur hauteur (`brandLogo()`, `darkModeBrandLogo()`, `brandLogoHeight('3rem')`) ;
- page de connexion (`AuditLogin`), pile de middlewares standard (`DisableBladeIconComponents`, cookies, session, CSRF, `AuthenticateSession`, bindings, `DispatchServingFilamentEvent`) et middleware d’authentification `Filament\Http\Middleware\Authenticate`.

Le thème CSS dédié est `resources/css/filament/c2me/theme.css`. Il n’utilise pas `resources/css/app.css`, qui reste réservé au frontend Laravel existant. Il :

- importe le thème Filament officiel `vendor/filament/filament/resources/css/theme.css` ;
- déclare explicitement des sources Tailwind ciblées : classes PHP et vues Blade de `app/Domains`, `app/Shared`, `app/Support/Filament`, ainsi que les vues `resources/views/filament`, `resources/views/livewire` et `resources/views/components`. Les vues générales du frontend (`welcome.blade.php`) et les e-mails ne sont pas scannés par ce thème, et aucun chemin `vendor` n’est ajouté ;
- centralise les tokens C2ME et les relie aux variables Filament (`--gray-*`, `--color-c2me-*`) ;
- adapte les surfaces principales (`fi-body`, `fi-topbar`, `fi-sidebar`, `fi-simple-main`, cartes, modales, menus, tableaux) en clair et en sombre ;
- renforce les états de focus sans réécrire les composants Filament.

L’entrée CSS est déclarée dans l’inventaire Vite de `vite.config.js` à côté de `resources/css/app.css` et `resources/js/app.js`. La compilation s’effectue avec `npm run build` et génère une entrée `theme` dans `public/build/manifest.json` (répertoire ignoré par Git).

### Palette et tokens C2ME

| Token CSS | Mode clair | Mode sombre | Usage |
|---|---|---|---|
| `--c2me-navy` | `#071D49` | `#071D49` | Bleu marine de marque |
| `--c2me-primary` | `#0050D7` | `#0050D7` | Bleu principal, actions primaires |
| `--c2me-secondary` | `#00A3E0` | `#00A3E0` | Bleu secondaire, focus en sombre |
| `--c2me-background` | `#F3F5F9` | `#0B1630` | Fond des pages |
| `--c2me-surface` | `#FFFFFF` | `#102344` | Surfaces : barre supérieure, latérale, cartes, connexion |
| `--c2me-text` | `#071D49` | `#F8FAFC` | Texte principal |
| `--c2me-text-muted` | `#5B6B88` | `#C7D2E3` | Texte secondaire |
| `--c2me-border` | `#D7DFEC` | `#2B4167` | Bordures et séparateurs des surfaces |
| `--c2me-focus` | `#0050D7` | `#00A3E0` | Anneaux et contours de focus |

La palette primaire PHP est ancrée sur `#0050D7` (teinte `600`) pour que les boutons principaux conservent exactement la couleur de marque avec un texte clair accessible (contraste supérieur à 4,5:1). Les nuances `50` à `950` sont centralisées dans `PanelDefaults::PRIMARY_PALETTE`.

Les couleurs sémantiques Filament (`success`, `warning`, `danger`, `info`) ne sont pas surchargées. L’échelle neutre Filament (`--gray-*`) est ajustée par mode pour les surfaces, textes, bordures et états désactivés ; en sombre, le texte principal des classes `text-white` utilise `#F8FAFC`. La propriété `color-scheme` suit le mode actif.

Contrastes vérifiés :

- texte principal clair `#071D49` sur `#FFFFFF` : 17,31:1 et sur `#F3F5F9` : 15,90:1 ;
- texte secondaire clair `#5B6B88` sur `#FFFFFF` : 5,36:1 et sur `#F3F5F9` : 4,92:1 ;
- focus clair `#0050D7` sur `#FFFFFF` : 6,76:1 et sur `#F3F5F9` : 6,21:1 ;
- texte principal sombre `#F8FAFC` sur `#0B1630` : 18,17:1 et sur `#102344` : 15,83:1 ;
- texte secondaire sombre `#C7D2E3` sur `#102344` : 10,96:1 et sur `#0B1630` : 12,58:1 ;
- focus sombre `#00A3E0` sur `#102344` : 5,85:1 et sur `#0B1630` : 6,72:1.

### Logos officiels

Les logos horizontaux présents dans `public/images` sont utilisés tels quels, sans modification, conversion, duplication ni déplacement :

- `logo_wide.png` : logo horizontal clair, configuré via `brandLogo()` ;
- `logo_wide_white.png` : logo horizontal sombre, configuré via `darkModeBrandLogo()`.

Les variantes carrées `logo_carre.png` et `logo_carre_white.png` sont versionnées dans Git avec les deux logos horizontaux, mais ne sont pas utilisées dans les panneaux Filament. La hauteur est fixée à `3rem` et les proportions sont préservées (`width: auto`, `object-fit: contain`). Les fichiers fournis sont au format PNG RGBA transparent (512×200 pour les logos horizontaux, 320×320 pour les carrés) et sont référencés sous leur nom réel dans `PanelDefaults`.

Le slogan contenu dans les deux logos horizontaux est noir. En mode clair, son contraste est de 21:1 sur `#FFFFFF` et 19,29:1 sur `#F3F5F9`. Pour le mode sombre, le fichier officiel `logo_wide_white.png` est conservé sans modification : le sélecteur `:root.dark .fi-logo-dark` lui applique un support blanc (`#FFFFFF`), un léger arrondi (`0.375rem`) et un rembourrage intérieur (`0.25rem 0.5rem`) en `box-sizing: content-box`, afin de conserver les proportions exactes de l’image et un contraste de 21:1 pour le slogan noir sur blanc. Ce support est limité au branding et n’est appliqué qu’en mode sombre ; le logo clair n’a aucun support supplémentaire.

### Modes d’affichage et persistance

Les deux panneaux démarrent en mode système (`ThemeMode::System`) et proposent les trois choix clair, sombre et système via le sélecteur natif Filament. La persistance repose exclusivement sur le mécanisme natif `localStorage` de Filament (`filament:theme:mode`), sans cookie, session ou mécanisme parallèle. Le thème clair et le thème sombre sont disponibles sur les pages de connexion comme sur les pages authentifiées.

### Règles pour les futures personnalisations

- Ajouter ou ajuster un token dans `resources/css/filament/c2me/theme.css` ; ne pas dupliquer de valeurs hexadécimales dans les composants.
- Ne pas réintroduire de couleur primaire propre à un panneau : toute nouvelle couleur de marque passe par le socle partagé.
- Conserver les couleurs sémantiques Filament (`success`, `warning`, `danger`, `info`).
- Ne pas modifier les fichiers du thème Filament dans `vendor/` ni recopier leurs règles ; surcharger uniquement les tokens ou les surfaces nécessaires.
- Placer les composants de domaine dans `app/Domains/<Domaine>/Filament/...` ou `app/Shared/.../Filament/...` et leurs vues dédiées dans `resources/views/filament`, `resources/views/livewire` ou `resources/views/components` : ils sont couverts par les sources Tailwind déclarées.
- Pour une classe réellement dynamique non détectable statiquement (par exemple construite par concaténation), préférer une classe statique complète ou déclarer explicitement les classes nécessaires avec `@source inline(...)` dans le thème, sans élargir les sources à tout `resources/views` ou `vendor`.
- Ne pas ajouter de police distante ; Filament fournit Inter Variable localement et aucune police externe n’est chargée.
- Ne pas créer de mécanisme de persistance du thème autre que `filament:theme:mode`.
- Après une personnalisation, exécuter `npm run build`, les tests Filament et `vendor\bin\pint --test`.

Chaque provider conserve sa configuration propre :

- **Administration** : panel par défaut, page `AdminDashboard`, widgets `AccountWidget`, `FilamentInfoWidget` et les trois placeholders `AdminSummaryPlaceholder`, `AdminActionsPlaceholder` et `AdminActivityPlaceholder`, puis découverte des composants Filament des domaines via `DomainComponentDiscovery`.
- **Salarié** : panel non par défaut, libellé `RH C2ME — Espace salarié`, page `EmployeeDashboard`, page personnelle `EmployeeProfile`, widget `AccountWidget` et les quatre placeholders `EmployeePersonalPlaceholder`, `EmployeeRequestsPlaceholder`, `EmployeeDocumentsPlaceholder` et `EmployeeActivityPlaceholder`. Aucune découverte de domaine n’est appliquée à ce panel.

### Dashboards personnalisés (LOT 2)

Les deux pages d’accueil remplacent `Filament\Pages\Dashboard` sans modifier sa classe vendor :

- `App\Support\Filament\Pages\AdminDashboard` (`/admin`) : titre « Tableau de bord », sous-titre « Vue d’ensemble de l’espace Administration », rangée dédiée pour `AccountWidget` et `FilamentInfoWidget`, puis grille responsive à 1 colonne sur mobile, 2 sur tablette et 3 sur bureau pour les zones `Synthèse générale`, `À traiter` et `Activité récente`.
- `App\Support\Filament\Pages\EmployeeDashboard` (`/employee`) : titre « Mon espace salarié », sous-titre « Bienvenue dans votre espace personnel. », rangée dédiée pour `AccountWidget`, puis grille responsive à 1 colonne sur mobile et 2 sur tablette/bureau pour les zones `Mes informations`, `Mes démarches`, `Mes documents` et `Mon activité`.

Les vues d’accueil dédiées sont `resources/views/filament/pages/admin-dashboard-hero.blade.php` et `resources/views/filament/pages/employee-dashboard-hero.blade.php`. Les widgets placeholder héritent de `App\Support\Filament\Widgets\DashboardPlaceholderWidget` et partagent la vue `resources/views/filament/widgets/dashboard-placeholder.blade.php`. Chaque placeholder affiche un titre, une description courte, l’indication discrète « À venir » et aucune donnée métier, aucun compteur, aucun graphique et aucune information personnelle. Le placeholder `EmployeePersonalPlaceholder` n’interroge pas le modèle `Employee`.

Les dashboards ne surchargent pas `getWidgets()` : ils conservent la liste des widgets du panel via la méthode héritée, puis répartissent uniquement l’affichage entre la rangée des widgets natifs et la grille des placeholders. Les widgets métier découverts dans `app/Domains/<Domaine>/Filament/Widgets/` restent donc automatiquement rattachés au panel Administration.

Pour ajouter ultérieurement un widget métier :

- **Administration** : placer le widget dans `app/Domains/<Domaine>/Filament/Widgets/`, il sera découvert via `DomainComponentDiscovery` et rendu dans la grille principale `AdminDashboard`. Un widget propre au panel peut sinon être ajouté explicitement dans `AdminPanelProvider::panel()`.
- **Salarié** : enregistrer explicitement le widget dans `EmployeePanelProvider::panel()` ; aucune découverte automatique n’est appliquée à ce panel. Ne pas placer de widget salarié dans `app/Domains/*/Filament/Widgets/` car il serait découvert par l’Administration.
- Ne pas dupliquer un widget déjà enregistré au panel dans la liste explicite des widgets natifs du dashboard. Les widgets `AccountWidget` et `FilamentInfoWidget` restent réservés respectivement aux emplacements prévus par chaque dashboard.
- Concevoir les widgets métier avec leurs propres permissions, requêtes et contrats publics ; les dashboards ne doivent contenir aucune logique métier.

## 5. Répartition des ressources et de la navigation

| Composant | Panel Administration | Panel Salarié |
|---|---:|---:|
| `EmployeeResource` et pages `Employees` | Oui, via `DomainComponentDiscovery` | Non |
| `RoleResource` — Profils (`/admin/roles`) | Oui, enregistrée explicitement | Non |
| `PermissionResource` — Permissions (`/admin/permissions`) | Oui, enregistrée explicitement | Non |
| `UserRoleAssignmentResource` - Attributions (`/admin/user-role-assignments`) | Oui, enregistrée explicitement | Non |
| `AuditActivityResource` - Journal d'audit (`/admin/audit-events`) | Oui, enregistrée explicitement, profil `technical_admin` uniquement | Non |
| `EmployeeProfile` - Mon dossier (`/employee/mon-dossier`) | Non | Oui, enregistrée explicitement |
| `AdminDashboard` — Tableau de bord (`/admin`) | Oui | Non |
| `EmployeeDashboard` — Mon espace salarié (`/employee`) | Non | Oui |
| `AccountWidget` | Oui | Oui |
| `FilamentInfoWidget` | Oui | Non |
| Placeholders `AdminSummaryPlaceholder`, `AdminActionsPlaceholder`, `AdminActivityPlaceholder` | Oui | Non |
| Placeholders `EmployeePersonalPlaceholder`, `EmployeeRequestsPlaceholder`, `EmployeeDocumentsPlaceholder`, `EmployeeActivityPlaceholder` | Non | Oui |
| Pages techniques / ressources d’administration | Oui | Non |

Le panel Salarié expose une page minimale en lecture seule `App\Domains\Employees\Filament\Portal\Pages\EmployeeProfile`, enregistrée explicitement dans `EmployeePanelProvider`. Elle n’est pas placée dans `Filament/Pages` afin de ne pas être découverte dans le panel Administration. Elle vérifie `employees.self.view` via `EmployeePolicy::viewOwnProfile`, récupère exclusivement l’`Employee` dont `user_id` correspond à l’utilisateur authentifié, n’accepte aucun identifiant depuis l’URL ou le navigateur et n’affiche aucune donnée bancaire. Sans dossier associé, elle affiche un état explicite sans données. Le masquage ou l’absence d’un élément de navigation ne constitue jamais un contrôle d’accès ; les Policies et contrôles serveur restent appliqués.

### Resources Authorization (LOT 6.2)

Les trois Resources d’habilitation sont enregistrées explicitement dans `AdminPanelProvider` et sont absentes du panel Salarié. Leur accès cumule l’autorisation d’accéder au panel (`canAccessPanel()` par profil) et la permission requise par la Resource ou l’action, contrôlée côté serveur par les Policies et `AuthorizationService`. La matrice système actuelle attribue les permissions `authorization.*` au seul profil `technical_admin` ; les autres profils autorisés à accéder au panel Administration sont donc refusés sur ces Resources. Les invités sont redirigés vers la page de connexion du panel et les utilisateurs authentifiés non autorisés reçoivent un HTTP 403, y compris sur les routes directes et les composants Livewire.

| Resource | Permission | Accès et restrictions |
|---|---|---|
| `RoleResource` (`/admin/roles`) | `authorization.roles.view` | Consultation des profils système et historiques/personnalisés, de leur statut, de leurs compteurs d’utilisateurs et de permissions et de leurs permissions associées. Les profils historiques/personnalisés restent en lecture seule. `create`, `update`, `delete` et `deleteAny` sont refusés par `RolePolicy` ; aucune route ni action CRUD n’est exposée. |
| `PermissionResource` (`/admin/permissions`) | `authorization.permissions.view` | Consultation du code, du nom, du domaine, de la description, de la sensibilité, du statut de déclaration et des profils associés. Une permission historique absente du registre est identifiée « Non déclarée actuellement » et reste consultable. `create`, `update`, `delete` et `deleteAny` sont refusés par `PermissionPolicy` ; aucune modification du catalogue, de `role_permissions` ou de la matrice n’est possible. |
| `UserRoleAssignmentResource` (`/admin/user-role-assignments`) | `authorization.assignments.manage` | Consultation des utilisateurs, de leur profil actuel ou de l’absence de profil, du type de profil et du rattachement salarié éventuel. Actions `assign`, `change` et `remove` sur les profils système, avec confirmations et contrôle serveur. Aucun CRUD de compte, aucune écriture directe de `users.role_id`, aucune suppression de compte et aucune révocation globale de session. |

`authorization.roles.manage` et `authorization.permissions.manage` restent déclarées et attribuées à l’Administrateur technique dans la matrice, sans utilisation par une interface de mutation dans le LOT 6.2. Aucune nouvelle permission n’est créée et la matrice système n’est pas modifiée.

#### `RoleResource`

`RolePolicy` exige `authorization.roles.view` pour `viewAny()` et `view()`. La Resource expose la liste et la consultation des profils avec code, nom, description, statut (« Système » ou « Historique / personnalisé »), nombre d’utilisateurs associés, nombre de permissions associées et liste des permissions associées. Les profils historiques/personnalisés restent consultables en lecture seule. Aucune création, modification ou suppression n’est disponible, ni par route ni par action Filament.

#### `PermissionResource`

`PermissionPolicy` exige `authorization.permissions.view` pour `viewAny()` et `view()`. La Resource expose le catalogue des permissions avec code, nom, domaine, description, sensibilité, profils associés et statut de déclaration. Une permission présente dans `PermissionRegistry` est identifiée « Déclarée » ; une permission historique absente du registre est identifiée « Non déclarée actuellement ». Aucune création, modification ou suppression du catalogue n’est disponible.

#### `UserRoleAssignmentResource`

`UserPolicy` exige `authorization.assignments.manage` pour `viewAny()` et `view()`, ainsi que pour `assignRole`, `changeRole` et `removeRole`. Chaque ability d’action exige en outre une cible différente de l’acteur. Les actions sont visibles et autorisées selon l’état de la cible :

- `assign` (« Attribuer ») : cible actuellement sans profil ;
- `change` (« Changer ») : cible possédant actuellement un profil ;
- `remove` (« Retirer ») : cible possédant actuellement un profil.

La sélection des profils pour `assign` et `change` est limitée aux profils `SystemRole` (`technical_admin`, `management`, `employee`) ; les profils historiques/personnalisés ne sont jamais proposés. Chaque action exige une confirmation explicite et porte un contrôle serveur `->authorize(...)` indépendant de sa visibilité.

Les actions appellent exclusivement `RoleAssignmentService` (`assign()`, `change()` ou `remove()`). L’acteur n’est jamais transmis par Filament : le service le résout depuis `Auth::user()`, revérifie `authorization.assignments.manage`, interdit l’auto-modification, verrouille l’acteur et la cible dans une transaction et protège le dernier Administrateur technique contre le retrait ou le remplacement. Filament n’écrit jamais directement `users.role_id`.

L’action `remove` affiche une confirmation renforcée avec le nom de la cible, son adresse e-mail, son profil actuel, la perte des droits associés lors de ses prochaines requêtes authentifiées et l’absence de révocation globale de session. Elle met uniquement `users.role_id` à `null` via le service et ne supprime jamais le compte utilisateur. Si la cible n’a plus de profil au moment du retrait, y compris après un retrait concurrent pendant la transaction, l’opération est refusée avec une notification « Retrait impossible » et aucune notification de succès n’est émise. Un retrait effectivement réalisé affiche « Profil retiré » puis rafraîchit la liste ou la page de consultation. La Resource n’expose ni création, ni modification, ni suppression de compte utilisateur ; `UserPolicy::create()`, `update()`, `delete()` et `deleteAny()` retournent `false`.

### Ajouter une ressource à un panel

- **Ressource administrative d’un domaine** : la placer dans `app/Domains/<Domaine>/Filament/Resources/` avec le namespace `App\Domains\<Domaine>\Filament\Resources`. Elle sera découverte automatiquement dans le panel Administration par `DomainComponentDiscovery`, jamais dans le panel Salarié. Elle doit rester protégée par ses Policies/permissions.
- **Ressource personnelle du panel Salarié** : ne pas la placer dans un répertoire découvert automatiquement par le panel Administration. La page personnelle existante est rangée sous `app/Domains/Employees/Filament/Portal/Pages/` et enregistrée explicitement dans `EmployeePanelProvider`. Pour toute nouvelle ressource ou page personnelle, suivre cette séparation explicite (ou une convention de découverte dédiée validée par un ticket) et appliquer systématiquement le périmètre de l’utilisateur courant côté serveur sans accepter d’identifiant arbitraire.
- **Page ou widget propre à un panel** : l’ajouter explicitement dans `->pages([...])` ou `->widgets([...])` du provider concerné.

## 6. Sécurité et tests

Tests dédiés : `FilamentDashboardTest`, `FilamentThemeTest`, `FilamentPanelAccessTest`, `DomainComponentDiscoveryTest`, `EmployeeProfilePageTest`, `AuthorizationResourcesTest`, `UserRoleAssignmentResourceTest` et `UserRoleAssignmentActionsTest`.

Ils vérifient avec les profils, permissions et rôles réellement persistés (sans `Gate::define()`) :

- accès autorisé et refus 403 pour chaque combinaison profil × panel ;
- enregistrement des dashboards et widgets dans le panel attendu, sans duplication ni fuite entre Administration et Salarié ;
- conservation de `AccountWidget`, `FilamentInfoWidget` en Administration uniquement, des pages `EmployeeDashboard` et `EmployeeProfile` côté Salarié, et de la découverte automatique Administration ;
- rendu des titres, sous-titres, zones placeholder et indication « À venir », thème C2ME et grilles responsives ;
- absence de données personnelles et de requête sur `employees` depuis les placeholders Salarié ;
- redirection des invités vers `/admin/login` et `/employee/login` ;
- impossibilité de franchir un panel par URL directe (`/admin/employees`, `/admin`, `/employee`) ;
- refus d’un identifiant de panel inconnu ;
- absence de `EmployeeResource` et des Resources Authorization dans le panel Salarié ;
- refus de connexion au mauvais panel et connexion acceptée sur le bon panel ;
- enregistrement des Resources Authorization uniquement dans le panel Administration et refus des accès directs sans le profil et la permission requis ;
- lecture seule de `RoleResource` et `PermissionResource` : absence de routes et d’actions de création, modification et suppression, refus des Policies, aucune écriture sur `role_permissions` ;
- affichage des profils historiques et des permissions historiques avec le statut « Non déclarée actuellement » ;
- visibilité et autorisation serveur des actions `assign`, `change` et `remove` selon la cible, l’acteur et la permission ;
- confirmations explicites, absence d’écriture avant confirmation, notifications et rafraîchissement de l’état affiché ;
- appels exclusifs à `RoleAssignmentService`, refus de l’auto-modification et protection du dernier Administrateur technique ;
- retrait d’un profil avec conservation du compte utilisateur et refus sans notification de succès lorsqu’un profil a déjà été retiré concurremment ;
- absence de CRUD ou de mutation directe dans `UserRoleAssignmentResource`, non-régression des actions `assign` et `change` ;
- couverture des règles transactionnelles et de sécurité du service par `RoleAssignmentServiceTest` et des écritures d’autorisation par `AuthorizationWriteProtectionTest`.

Commandes de vérification :

```powershell
php artisan test --do-not-cache-result --filter=Filament
php artisan test --do-not-cache-result --filter=Authorization
php artisan test --do-not-cache-result --filter=Employee
php artisan test --do-not-cache-result
vendor\bin\pint --test
composer analyse
```

## 7. Limites actuelles

- Les dashboards Administration et Salarié ne contiennent que des placeholders de présentation : aucune statistique RH, aucun indicateur de paie, de présence, de congés, de chantier ou de production, aucun graphique métier, aucune notification métier et aucune donnée fictive ne sont affichés. Les widgets métier restent à développer dans des tickets dédiés.
- Le panel Salarié propose une page personnelle en lecture seule ; la modification des données personnelles, les données bancaires personnelles et une éventuelle capacité `employees.self.update` ne sont pas implémentées.
- Dans le panel Administration, `RoleResource` et `PermissionResource` sont en consultation seule : la création, la modification et la suppression des profils ou des permissions ne sont pas disponibles. `authorization.roles.manage` et `authorization.permissions.manage` restent déclarées sans interface de mutation associée.
- `UserRoleAssignmentResource` ne propose que l’attribution, le changement et le retrait de profils système via `RoleAssignmentService`. Aucun profil personnalisé n’est assignable, aucun historique d’audit n’est conservé, aucune révocation globale de session n’est effectuée et aucune suppression ou désactivation de compte n’est exposée.
- Les tests s’exécutent sur SQLite `:memory:` ; le retrait concurrent est simulé séquentiellement et ne prouve ni `lockForUpdate()`, ni les deadlocks, ni les courses multi-connexions. La validation réelle de concurrence MariaDB/MySQL est reportée à une étape d’intégration dédiée. La configuration de session en production (base de données/Redis) n’est pas validée par ces tests.
- Les fichiers de logos officiels fournis sont des PNG RGBA (`logo_wide.png`, `logo_wide_white.png`, `logo_carre.png`, `logo_carre_white.png`) et non les fichiers `.webp` initialement annoncés ; ils sont versionnés et utilisés sous leur nom réel sans conversion.
- Les sources Tailwind du thème sont volontairement limitées aux répertoires de composants et vues des panneaux (`resources/views/filament`, `resources/views/livewire`, `resources/views/components`) ; toute nouvelle vue de panneau doit respecter ces emplacements pour être couverte.
