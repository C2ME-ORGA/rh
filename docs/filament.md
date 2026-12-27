# Panels Filament — Administration et Salarié (RC-243) — Thème C2ME

Documentation des panels Filament séparés, des Resources Authorization du LOT 6.2 de RC-243 et du thème graphique C2ME : configuration, contrôle d’accès par profil, séparation des ressources, thème partagé, accessibilité, responsive et tests.

> **Périmètre actuel** : les LOT 1 à 6.2 de RC-243 et les LOT 1 à 4 du thème Filament C2ME sont implémentés. Les panels Administration et Salarié sont créés et protégés par profil, et le panel Salarié propose une page personnelle en lecture seule `/employee/mon-dossier`. Le LOT 6.2 ajoute dans le panel Administration trois Resources d’habilitation : `RoleResource` et `PermissionResource` en consultation, `UserRoleAssignmentResource` pour consulter les attributions et attribuer, changer ou retirer les profils système. Le LOT 1 — Socle graphique Filament C2ME ajoute le thème CSS partagé, la palette C2ME, les logos horizontaux et les modes clair/sombre/système communs aux deux panels (voir section 4). Les LOT 2 et 3 ajoutent les dashboards dédiés `AdminDashboard` et `EmployeeDashboard`, les widgets métier effectifs et répartition par établissement pour la Direction, l’activité récente et la disponibilité Audit pour l’Administrateur technique, ainsi que le résumé du dossier personnel salarié. Les fonctionnalités métier non disponibles restent explicitement signalées « Fonctionnalité non disponible ». Le LOT 4 — Audit visuel, accessibilité et finalisation complète le thème partagé : contrastes des contrôles, états de focus, callouts sémantiques, tableaux responsives, régions de défilement accessibles au clavier, harmonisation des écrans et recette documentée (sections 4 à 8).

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
- renforce les états de focus sans réécrire les composants Filament : anneau C2ME sur les boutons, liens, champs, pagination, onglets et interrupteurs, contour visible de 2 px sur les éléments de navigation et de menu dont le focus natif n’est qu’un changement de fond (`fi-sidebar-item-btn`, `fi-dropdown-list-item`, `fi-tabs-item`, etc.) ;
- renforce les bordures des contrôles de formulaire (champs, boutons neutres, cases à cocher, boutons radio) avec `--c2me-control-border` pour un contraste non textuel d’au moins 3:1, sans écraser les états invalide, désactivé ou de focus ;
- conserve les bordures sémantiques des callouts colorés Filament (`:not(.fi-color)`) tout en alignant les bordures neutres sur la palette C2ME ;
- empile les tableaux Filament sur mobile (`stackedOnMobile()`), masque les colonnes secondaires selon les points de rupture, autorise le retour à la ligne des actions de la table Attributions à 1024 px et applique la classe `c2me-hide-from-2xl` pour les colonnes secondaires masquées à partir de 1536 px ;
- rend les zones de défilement horizontal des tableaux accessibles au clavier via un script de rendu partagé (`resources/views/filament/partials/scroll-regions.blade.php`, hook Filament `panels::scripts.after`) : `tabindex="0"`, `role="region"` et libellé ARIA sont ajoutés uniquement quand la zone déborde réellement, puis retirés sinon ; il s’applique aux deux panels et aux re-rendus Livewire ;
- utilise `--gray-400` clair `#5F6F89` pour les textes indicatifs (placeholders) avec contraste AA, et `--primary-400` sombre `#8AB4FF` pour les états actifs en mode sombre ;
- rétablit une casse de titre naturelle en français sur les Resources (`hasTitleCaseModelLabel = false`) et des cibles cliquables d’au moins 24 px pour les en-têtes de tri et les actions de tableau empilées sur mobile.

L’entrée CSS est déclarée dans l’inventaire Vite de `vite.config.js` à côté de `resources/css/app.css` et `resources/js/app.js`. La compilation s’effectue avec `npm run build` et génère une entrée `theme` dans `public/build/manifest.json` (répertoire ignoré par Git).

### Palette et tokens C2ME

| Token CSS | Mode clair | Mode sombre | Usage |
|---|---|---|---|
| `--c2me-navy` | `#071D49` | `#071D49` | Bleu marine de marque |
| `--c2me-primary` | `#0050D7` | `#0050D7` | Bleu principal, actions primaires |
| `--c2me-secondary` | `#00A3E0` | `#00A3E0` | Bleu secondaire, focus en sombre |
| `--c2me-accent` | `#0050D7` | `#8AB4FF` | Texte et icônes d’accent sur surfaces teintées (AA dans les deux modes) |
| `--c2me-success` | `#166534` | `#86EFAC` | Indicateurs positifs (effectifs actifs) |
| `--c2me-background` | `#F3F5F9` | `#0B1630` | Fond des pages |
| `--c2me-surface` | `#FFFFFF` | `#102344` | Surfaces : barre supérieure, latérale, cartes, connexion |
| `--c2me-text` | `#071D49` | `#F8FAFC` | Texte principal |
| `--c2me-text-muted` | `#5B6B88` | `#C7D2E3` | Texte secondaire |
| `--c2me-border` | `#D7DFEC` | `#2B4167` | Bordures décoratives et séparateurs des surfaces |
| `--c2me-control-border` | `#7486A1` | `#6B82AB` | Bordure des contrôles de formulaire et boutons neutres (≥ 3:1) |
| `--c2me-focus` | `#0050D7` | `#00A3E0` | Anneaux, contours et zones de focus |

La palette primaire PHP est ancrée sur `#0050D7` (teinte `600`) pour que les boutons principaux conservent exactement la couleur de marque avec un texte clair accessible (contraste supérieur à 4,5:1). Les nuances `50` à `950` sont centralisées dans `PanelDefaults::PRIMARY_PALETTE`.

Les couleurs sémantiques Filament (`success`, `warning`, `danger`, `info`) ne sont pas surchargées ; les callouts colorés conservent donc leur bordure et leurs teintes sémantiques. L’échelle neutre Filament (`--gray-*`) est ajustée par mode pour les surfaces, textes, bordures et états désactivés ; en sombre, le texte principal des classes `text-white` utilise `#F8FAFC`. La propriété `color-scheme` suit le mode actif. En mode sombre, `--primary-400` est surchargé à `#8AB4FF` pour les états actifs Filament (navigation, pagination, onglets) sans modifier la palette PHP de marque.

Contrastes vérifiés (formule WCAG 2.2, valeurs calculées sur les tokens finaux et contrôlées par `FilamentThemeTest`) :

- texte principal clair `#071D49` sur `#FFFFFF` : 16,39:1 et sur `#F3F5F9` : 15,02:1 ;
- texte secondaire clair `#5B6B88` sur `#FFFFFF` : 5,38:1 et sur `#F3F5F9` : 4,93:1 ;
- accent clair et focus clair `#0050D7` sur `#FFFFFF` : 6,71:1 et sur `#F3F5F9` : 6,15:1 ;
- bordure de contrôle claire `#7486A1` sur `#FFFFFF` : 3,71:1 et sur `#F3F5F9` : 3,39:1 ;
- succès clair `#166534` sur `#FFFFFF` : 7,13:1 et sur `#F3F5F9` : 6,53:1 ;
- texte principal sombre `#F8FAFC` sur `#0B1630` : 17,13:1 et sur `#102344` : 14,91:1 ;
- texte secondaire sombre `#C7D2E3` sur `#102344` : 10,22:1 et sur `#0B1630` : 11,74:1 ;
- accent sombre `#8AB4FF` sur `#102344` : 7,47:1 ;
- focus sombre `#00A3E0` sur `#102344` : 5,44:1 et sur `#0B1630` : 6,24:1 ;
- bordure de contrôle sombre `#6B82AB` sur `#102344` : 4,02:1 et sur `#0B1630` : 4,61:1 ;
- succès sombre `#86EFAC` sur `#102344` : 11,11:1 ;
- placeholder clair `#5F6F89` sur `#FFFFFF` : 5,10:1 et sur `#F3F5F9` : 4,67:1.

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
- Conserver les couleurs sémantiques Filament (`success`, `warning`, `danger`, `info`) et ne pas neutraliser leurs bordures dans les callouts colorés.
- Ne pas modifier les fichiers du thème Filament dans `vendor/` ni recopier leurs règles ; surcharger uniquement les tokens, surfaces, bordures de contrôle, focus et règles de densité nécessaires.
- Placer les composants de domaine dans `app/Domains/<Domaine>/Filament/...` ou `app/Shared/.../Filament/...` et leurs vues dédiées dans `resources/views/filament`, `resources/views/livewire` ou `resources/views/components` : ils sont couverts par les sources Tailwind déclarées.
- Pour une classe réellement dynamique non détectable statiquement (par exemple construite par concaténation), préférer une classe statique complète ou déclarer explicitement les classes nécessaires avec `@source inline(...)` dans le thème, sans élargir les sources à tout `resources/views` ou `vendor`.
- Ne pas ajouter de police distante ; Filament fournit Inter Variable localement et aucune police externe n’est chargée.
- Ne pas créer de mécanisme de persistance du thème autre que `filament:theme:mode`.
- Ne pas ajouter de styles de couleur en dur dans les vues Blade : utiliser les classes/tokens C2ME ou les composants Filament natifs (`x-filament::section`, `x-filament::badge`, `x-filament::callout`, `x-filament::button`, `x-filament::link`).
- Après une personnalisation, exécuter `npm run build`, les tests Filament et `vendor\bin\pint --test`.

### Règles de création de composants Filament

- Réutiliser en priorité les composants natifs Filament (sections, badges, boutons, liens, callouts, modales, notifications, tableaux, formulaires) et leurs API plutôt que de recréer des équivalents HTML.
- Les vues Blade propres au thème ou aux widgets doivent rester dans `resources/views/filament` (ou `resources/views/components` / `resources/views/livewire`) et réutiliser les tokens C2ME.
- Respecter la hiérarchie : un seul `h1` par page (fourni par Filament), les sections de page en `h2`, les sections de widgets en `h3` via `heading-tag="h3"`.
- Les titres de Resources restent en casse de phrase française (`hasTitleCaseModelLabel = false`) ; ne pas réintroduire de titre en capitalisation anglaise (« Journal D'audit »).
- Les actions et badges doivent toujours porter un texte ou un libellé accessible ; ne jamais transmettre une information uniquement par la couleur.
- Les états d’erreur utilisent `x-filament::callout` avec `color="danger"` et `role="alert"` ; les états vides, refus et « Fonctionnalité non disponible » restent explicites et distincts des erreurs techniques.
- Ne pas ajouter de fonctionnalité métier ni de nouvel écran sans ticket : les règles ci-dessus s’appliquent aux composants futurs autorisés.

### Bonnes pratiques pour les formulaires

- Utiliser les champs Filament natifs avec `label()` explicite et des messages d’aide courts (`helperText`).
- Conserver les sections de formulaire (`Section::columns(2)`) : Filament les passe automatiquement en une colonne sous le point de rupture `lg`, ce qui évite les champs écrasés sur mobile.
- Ne pas supprimer les attributs `required`, les règles de validation ou les états `disabled` portés par les Actions/Policies.
- Les champs désactivés, invalides et en focus conservent les styles natifs Filament ; le thème ne remplace que la couleur de bordure au repos (`--c2me-control-border`) et l’anneau de focus (`--c2me-focus`).
- Les données sensibles (coordonnées bancaires) restent dans leurs pages et permissions dédiées ; ne pas les afficher dans les listes, widgets ou messages.

### Bonnes pratiques pour les tableaux

- Activer `stackedOnMobile()` sur toute liste destinée à être consultée sur mobile ; les colonnes deviennent des blocs étiquetés.
- Déclarer les colonnes secondaires avec `visibleFrom('xl')` ou `visibleFrom('2xl')` lorsque la largeur bureau/tablette est insuffisante ; les colonnes techniques peuvent être `toggleable(isToggledHiddenByDefault: true)` pour rester disponibles via le gestionnaire de colonnes.
- Ne pas masquer une colonne indispensable à l’identification (matricule, nom, code, résultat) pour gagner de la place.
- Pour les tableaux comportant plusieurs actions par ligne (Attributions), autoriser le retour à la ligne des actions à 1024 px plutôt que de provoquer un défilement horizontal ; conserver les libellés d’actions.
- Les régions de défilement horizontales des tableaux doivent rester accessibles au clavier : le script partagé ajoute `tabindex="0"`, `role="region"` et un libellé lorsqu’un débordement existe ; toute nouvelle zone de défilement personnalisée doit porter `data-scroll-region`, `role="region"`, un `aria-label` et `tabindex="0"`.
- Les en-têtes de tri et actions de tableau doivent conserver une cible d’au moins 24 px (règle de thème pour les en-têtes et liens d’actions empilés sur mobile).

### Bonnes pratiques responsive

- Points de rupture de référence vérifiés : mobile 375 px et 430 px, tablette 768 px et 1024 px, desktop 1440 px et 1920 px.
- Les grilles de dashboards et sections Filament gèrent les colonnes responsive ; ne pas forcer de largeur fixe en pixels sur les cartes, widgets ou tableaux.
- Pour les contenus longs (libellés d’établissement, noms, actions), privilégier `min-w-0`, `break-words`, `flex-1` et les badges `shrink-0` plutôt que `truncate` sur les informations métier importantes.
- Tester le débordement horizontal de page et des tableaux à chaque modification de colonne ou de libellé ; aucun débordement de page n’est admis aux largeurs de référence.
- Le tableau Activité récente Audit reste volontairement une région de défilement horizontal sur mobile (quatre colonnes, largeur minimale lisible) ; il est focusable et étiqueté pour les lecteurs d’écran et le clavier.

### Règles d’accessibilité (WCAG 2.2 AA)

- Tout texte visible doit atteindre 4,5:1 (3:1 pour les grands textes) ; les tokens C2ME sont couverts par les tests de contraste de `FilamentThemeTest`.
- Les contrôles interactifs (champs, cases, boutons neutres) doivent conserver une bordure d’au moins 3:1 avec les surfaces claire et sombre ; le focus doit rester visible par anneau ou contour `--c2me-focus` (2 px).
- Ne pas supprimer les contours de focus natifs ; si un composant Filament n’a qu’un changement de fond discret au focus, compléter par le contour partagé du thème.
- La navigation clavier, l’ordre de tabulation, le lien d’évitement « Aller au contenu », les libellés de champs, les messages d’erreur, les rôles ARIA et le piège de focus des modales sont fournis par Filament : ne pas les réimplémenter ; vérifier leur non-régression.
- Les icônes décoratives sont masquées aux technologies d’assistance (`aria-hidden`) ; les boutons icône seule doivent conserver un libellé accessible (API Filament ou `aria-label`).
- Les messages d’erreur asynchrones utilisent `role="alert"` ; les états de chargement natifs Filament fournissent `role="status"` et `aria-busy`.
- Respecter `prefers-reduced-motion` (géré par Filament) et ne pas introduire d’animation non essentielle.
- Ne pas corriger une anomalie fonctionnelle ou de sécurité hors périmètre dans le thème : la signaler.

### Comportements à préserver pour les futurs domaines

- La séparation des panels et les contrôles serveur (`canAccessPanel()`, Policies, permissions, `visibleTo`, restrictions Audit) restent inchangés ; le thème n’est qu’une couche de présentation.
- La confidentialité des données Audit et des coordonnées bancaires ne doit jamais être contournée par un widget ou une vue.
- Le tableau Audit conserve ses colonnes techniques masquées par défaut mais disponibles via le gestionnaire de colonnes ; toute nouvelle colonne doit être classée primaire ou secondaire selon les règles ci-dessus.
- Les deux panels partagent le même thème, les mêmes tokens et le même script de régions de défilement ; ne pas créer de thème concurrent par panneau.
- Les tests d’architecture, de sécurité et d’isolation existants restent la référence ; le thème ne doit pas introduire de dépendance inter-domaines.

Chaque provider conserve sa configuration propre :

- **Administration** : panel par défaut, page `AdminDashboard`, widgets `AccountWidget`, `FilamentInfoWidget`, `AdminActionsPlaceholder`, `AuditRecentActivityWidget`, `AuditAvailabilityWidget`, puis découverte des composants Filament des domaines via `DomainComponentDiscovery` (dont les widgets Employees `EmployeeHeadcountWidget` et `EmployeeEstablishmentDistributionWidget`).
- **Salarié** : panel non par défaut, libellé `RH C2ME — Espace salarié`, page `EmployeeDashboard`, page personnelle `EmployeeProfile`, widgets `AccountWidget`, `EmployeeSelfSummaryWidget`, `EmployeeRequestsPlaceholder`, `EmployeeDocumentsPlaceholder` et `EmployeeActivityPlaceholder`. Aucune découverte de domaine n’est appliquée à ce panel. `EmployeeSelfSummaryWidget` est placé dans `app/Domains/Employees/Filament/Widgets/` avec `$isDiscovered = false` afin d’être enregistré explicitement dans le panel Salarié et ignoré par la découverte Administration.

### Dashboards personnalisés (LOT 2 et LOT 3)

Les deux pages d’accueil remplacent `Filament\Pages\Dashboard` sans modifier sa classe vendor :

- `App\Support\Filament\Pages\AdminDashboard` (`/admin`) : titre « Tableau de bord », sous-titre « Vue d’ensemble de l’espace Administration », rangée dédiée pour `AccountWidget` et `FilamentInfoWidget`, puis grille responsive à 1 colonne sur mobile, 2 sur tablette et 3 sur bureau.
- `App\Support\Filament\Pages\EmployeeDashboard` (`/employee`) : titre « Mon espace salarié », sous-titre « Bienvenue dans votre espace personnel. », rangée dédiée pour `AccountWidget`, puis grille responsive à 1 colonne sur mobile et 2 sur tablette/bureau.

Les vues d’accueil dédiées sont `resources/views/filament/pages/admin-dashboard-hero.blade.php` et `resources/views/filament/pages/employee-dashboard-hero.blade.php`. Depuis le LOT 4, les deux blocs d’accueil ont la même composition responsive (icône au-dessus du texte sur mobile, alignement horizontal à partir de `sm`), une hiérarchie `h1` de page / `h2` d’accueil / `h3` de widget, et réutilisent les tokens d’accent, de succès et de texte secondaire du thème.

Les dashboards ne surchargent pas `getWidgets()` : ils conservent la liste des widgets du panel via la méthode héritée, puis répartissent uniquement l’affichage entre la rangée des widgets natifs et la grille principale. Les widgets métier découverts dans `app/Domains/<Domaine>/Filament/Widgets/` restent donc automatiquement rattachés au panel Administration.

#### Contenu fonctionnel Administration (LOT 3)

- **Direction (`management`)** : les widgets `EmployeeHeadcountWidget` et `EmployeeEstablishmentDistributionWidget` sont visibles uniquement avec la permission `employees.view`. Le premier affiche l’effectif total, les actifs et les inactifs. Le second regroupe les salariés par valeur réellement persistée de `establishment_name` ; les valeurs nulles ou blanches sont regroupées dans un seul groupe explicite « Non renseigné », sans catégorie artificielle. Les établissements renseignés sont triés alphabétiquement et le groupe non renseigné est placé en dernier.
- **Administrateur technique (`technical_admin`)** : `AuditRecentActivityWidget` affiche les cinq derniers événements produits par `AuditEventReader`. Seuls la date, l’action, le type d’acteur et le résultat sont exposés ; aucun identifiant d’acteur ou de ressource, UUID, corrélation, adresse IP, métadonnée ou coordonnée bancaire n’est affiché. Un lien mène au journal d’audit existant sans créer de second écran. `AuditAvailabilityWidget` résume les contrôles de `AuditDiagnosticsService` (état général et libellé/statut de chaque contrôle), sans détail de configuration ni secret.
- **Séparation des profils** : les widgets Employees exigent `employees.view` via `EmployeePolicy::viewAny` et `Employee::query()->visibleTo()`. Le profil `technical_admin` ne reçoit aucune permission Employees et les widgets effectifs sont masqués sans requête sur `employees`. Les widgets Audit sont réservés par la policy Audit `AuditActivityPolicy::viewAny` (`technical_admin` uniquement) ; `management` ne voit aucune donnée Audit et aucune requête sur le journal Audit n’est exécutée pour ses widgets.
- **Zone indisponible** : `AdminActionsPlaceholder` affiche explicitement « Fonctionnalité non disponible » pour contrats, congés et absences, planning, pointages, déplacements, documents et préparation de paie.

#### Contenu fonctionnel Salarié (LOT 3)

- `EmployeeSelfSummaryWidget` affiche le matricule, le statut, l’établissement (ou « Non renseigné ») et la date d’entrée du salarié associé au compte authentifié, ainsi qu’un accès direct à `/employee/mon-dossier`.
- La lecture passe par `EmployeeSelfProfileReader`, qui exige `employees.self.view` via `EmployeePolicy::viewOwnProfile` puis filtre par `Employee::query()->visibleTo($user)` et `employees.user_id = utilisateur authentifié`. Aucun identifiant fourni par le navigateur n’est accepté.
- Les colonnes sélectionnées sont limitées à l’identifiant technique, au matricule, au statut, à l’établissement et à la date d’entrée. `EmployeeBankDetails` n’est jamais chargé et aucune donnée bancaire ni aucun autre salarié n’est exposé.
- Les placeholders `EmployeeRequestsPlaceholder`, `EmployeeDocumentsPlaceholder` et `EmployeeActivityPlaceholder` affichent explicitement « Fonctionnalité non disponible » pour contrats, congés et absences, planning, pointages, déplacements, documents et activité personnelle salarié, sans compteur à zéro.

#### Socle de lecture et DTO (LOT 3)

- `App\Domains\Employees\Services\EmployeeWorkforceReader` : `summary(User)` et `distributionByEstablishment(User)`, toutes deux autorisées par `employees.view` avant toute requête. Le résumé utilise une agrégation SQL unique ; la répartition utilise un groupement SQL unique, sans N+1.
- `App\Domains\Employees\Services\EmployeeSelfProfileReader` : `findForUser(User)` est partagé avec `EmployeeProfile`, et `summaryForUser(User)` produit uniquement le résumé nécessaire au widget.
- DTO `final readonly` : `EmployeeWorkforceSummaryData`, `EmployeeEstablishmentCountData` et `EmployeeSelfSummaryData`, sans dépendance Eloquent ni modèle dans leur signature.
- Les widgets Audit sont dans `App\Shared\Audit\Filament\Widgets` et consomment les services de lecture Audit existants (`AuditEventReader`, `AuditDiagnosticsService`) sans accès direct à Spatie Activitylog, à `activity_log` ni aux modèles/builder internes. Aucun comportement existant du domaine Audit n’est modifié.
- Les widgets métier utilisent le chargement lazy natif Filament, sans polling, et gèrent des états distincts : chargement (placeholder Filament), absence de données, erreur technique rattrapée et signalée sans être transformée en état vide, accès refusé (widget masqué par `canView()` et refus 403 en appel Livewire direct), fonctionnalité non disponible (placeholder) et données partielles (champ « Non renseigné »).
- Les états d’erreur des widgets utilisent le callout Filament `color="danger"` avec `role="alert"` et un texte explicite ; ils restent distincts des états vides. Les listes de contrôles et de répartition appliquent `min-w-0`, `flex-1`, `break-words` et des badges `shrink-0` pour absorber les libellés longs sans débordement. L’effectif actif utilise le token sémantique `--c2me-success`. Le tableau « Activité récente Audit » reste une région de défilement horizontal sur mobile, avec `role="region"`, `aria-label`, `tabindex="0"` et `data-scroll-region` (focus visible et défilement clavier).
- Les vues spécifiques sont `resources/views/filament/widgets/employee-workforce-summary.blade.php`, `employee-establishment-distribution.blade.php`, `employee-self-summary.blade.php`, `audit-recent-activity.blade.php` et `audit-availability.blade.php`.
- Les widgets placeholder restants héritent de `App\Support\Filament\Widgets\DashboardPlaceholderWidget` et partagent `resources/views/filament/widgets/dashboard-placeholder.blade.php`. Le badge « Fonctionnalité non disponible » et la liste des fonctionnalités concernées remplacent l’ancienne mention « À venir ». Les placeholders remplacés (`AdminSummaryPlaceholder`, `AdminActivityPlaceholder`, `EmployeePersonalPlaceholder`) ont été supprimés.

Pour ajouter ultérieurement un widget métier :

- **Administration** : placer le widget dans `app/Domains/<Domaine>/Filament/Widgets/`, il sera découvert via `DomainComponentDiscovery` et rendu dans la grille principale `AdminDashboard`. Un widget propre au panel ou Audit peut sinon être ajouté explicitement dans `AdminPanelProvider::panel()`.
- **Salarié** : enregistrer explicitement le widget dans `EmployeePanelProvider::panel()` ; aucune découverte automatique n’est appliquée à ce panel. Pour un widget salarié placé dans un répertoire découvert par l’Administration, utiliser `$isDiscovered = false` ou le ranger dans un espace non découvert (`Filament/Portal/`) afin d’éviter son enregistrement dans le panel Administration.
- Ne pas dupliquer un widget déjà enregistré au panel dans la liste explicite des widgets natifs du dashboard. Les widgets `AccountWidget` et `FilamentInfoWidget` restent réservés respectivement aux emplacements prévus par chaque dashboard.
- Concevoir les widgets métier avec leurs propres permissions, requêtes et contrats publics ; les dashboards ne doivent contenir aucune logique métier. Les widgets Audit qui nécessitent les services de lecture Audit restent dans `app/Shared/Audit/Filament/Widgets` pour respecter l’isolation Audit (`AuditIsolationTest`).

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
| `EmployeeHeadcountWidget`, `EmployeeEstablishmentDistributionWidget` (`management` + `employees.view` uniquement) | Oui, découverts | Non |
| `EmployeeSelfSummaryWidget` (`employees.self.view` uniquement) | Non (`$isDiscovered = false`) | Oui, enregistré explicitement |
| `AuditRecentActivityWidget`, `AuditAvailabilityWidget` (`technical_admin` uniquement) | Oui | Non |
| `AdminActionsPlaceholder` — « Fonctionnalité non disponible » | Oui | Non |
| Placeholders `EmployeeRequestsPlaceholder`, `EmployeeDocumentsPlaceholder`, `EmployeeActivityPlaceholder` — « Fonctionnalité non disponible » | Non | Oui |
| Pages techniques / ressources d’administration | Oui | Non |

Le panel Salarié expose une page minimale en lecture seule `App\Domains\Employees\Filament\Portal\Pages\EmployeeProfile`, enregistrée explicitement dans `EmployeePanelProvider`. Elle n’est pas placée dans `Filament/Pages` afin de ne pas être découverte dans le panel Administration. Elle vérifie `employees.self.view` via `EmployeePolicy::viewOwnProfile`, récupère exclusivement l’`Employee` dont `user_id` correspond à l’utilisateur authentifié, n’accepte aucun identifiant depuis l’URL ou le navigateur et n’affiche aucune donnée bancaire. Sans dossier associé, elle affiche un état explicite sans données. Le masquage ou l’absence d’un élément de navigation ne constitue jamais un contrôle d’accès ; les Policies et contrôles serveur restent appliqués.

### Tableaux et responsive (LOT 4)

Les cinq listes administratives utilisent `stackedOnMobile()` : sous 640 px, chaque enregistrement est présenté en blocs étiquetés. Entre 640 px et 1279 px (tablette), les colonnes secondaires sont masquées ou simplifiées par `visibleFrom()` ; sur mobile empilé, la règle de thème masque aussi les cellules marquées `*:fi-visible` pour conserver la même hiérarchie d’information.

| Resource | Colonnes principales toujours visibles | Colonnes secondaires responsive |
|---|---|---|
| `EmployeeResource` | Matricule, Nom de naissance, Statut, actions | Nom d’usage et Prénom(s) à partir de `xl` (1280 px) |
| `AuditActivityResource` | Date et heure, Action, Résultat, action Voir | Type d’acteur, Acteur et Motif d’échec à partir de `xl` ; Type de ressource, Identifiant ressource, Adresse IP, Correlation ID et Event UUID `toggleable` masqués par défaut (gestionnaire de colonnes) |
| `RoleResource` | Code, Nom, Statut, Permissions, actions | Utilisateurs à partir de `xl` ; Description à partir de `2xl` (1536 px) |
| `PermissionResource` | Code, Déclaration, actions | Nom, Domaine et Sensible à partir de `xl` ; Profils associés à partir de `2xl` ; Description `toggleable` masquée par défaut (gestionnaire de colonnes) |
| `UserRoleAssignmentResource` | Nom, Profil actuellement attribué, actions | Adresse e-mail et Dossier salarié à partir de `xl` (Dossier masqué à partir de `2xl` par `c2me-hide-from-2xl` au profit de Prénom(s) et Type de profil) ; Prénom(s) du salarié et Type de profil à partir de `2xl` |

À 1024 px, les actions de la table Attributions (jusqu’à trois actions par ligne) passent sur deux lignes (`flex-wrap` et `min-width` encadrés dans le thème) au lieu de provoquer un débordement horizontal. Les zones `.fi-ta-content-ctn` réellement débordantes sont rendues focusables par le script partagé de régions de défilement ; les en-têtes de tri et actions mobiles respectent une cible minimale de 24 px. Les titres de Resources sont en casse de phrase française via `hasTitleCaseModelLabel = false` et le titre de création salarié est « Créer un salarié ».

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

Tests dédiés : `FilamentDashboardTest`, `DashboardWidgetsTest`, `FilamentThemeTest`, `FilamentResponsiveTablesTest`, `FilamentPanelAccessTest`, `DomainComponentDiscoveryTest`, `EmployeeProfilePageTest`, `EmployeeFilamentResourceTest`, `AuthorizationResourcesTest`, `UserRoleAssignmentResourceTest`, `UserRoleAssignmentActionsTest` et `AuditActivityResourceTest`.

Ils vérifient avec les profils, permissions et rôles réellement persistés (sans `Gate::define()`) :

- accès autorisé et refus 403 pour chaque combinaison profil × panel ;
- enregistrement des dashboards et widgets dans le panel attendu, sans duplication ni fuite entre Administration et Salarié ;
- conservation de `AccountWidget`, `FilamentInfoWidget` en Administration uniquement, des pages `EmployeeDashboard` et `EmployeeProfile` côté Salarié, et de la découverte automatique Administration ;
- rendu des titres, sous-titres, zones « Fonctionnalité non disponible », thème C2ME et grilles responsives ;
- absence de données personnelles et de requête sur `employees` depuis les placeholders Salarié ;
- agrégats effectifs et répartition par établissement exacts, gestion des valeurs nulles ou blanches comme « Non renseigné » ;
- visibilité des widgets effectifs selon `employees.view`, absence de widget et de requête Employees pour `technical_admin` ou `management` sans permission ;
- réservation des widgets Audit au `technical_admin`, absence de requête Audit pour `management`, contenu Audit limité aux champs sûrs sans identifiant, UUID, IP, métadonnée ni donnée bancaire ;
- résumé salarié limité au seul `user_id` authentifié, insensible aux paramètres navigateur, sans requête sur `employee_bank_details`, avec états vides et refus sans permission ;
- états d’erreur techniques distincts des états vides pour les widgets effectifs, salarié et Audit ;
- chargement lazy natif Filament sans polling et absence d’accès direct aux implémentations internes Audit ;
- tokens C2ME et contrastes AA (textes, accents, bordures de contrôle, focus) dans les modes clair et sombre ;
- présence des règles de focus, bordures de contrôle, callouts sémantiques, colonnes responsives et régions de défilement dans le thème partagé ;
- rendu du script partagé de régions de défilement sur les deux panels ;
- casse de phrase des titres de Resources et configuration responsive des colonnes des cinq tables administratives (`stackedOnMobile`, `visibleFrom`, colonnes techniques masquées par défaut, attrs de masquage `c2me-hide-from-2xl`).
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
composer validate
npm run build
git diff --check
```

## 7. Limites actuelles

- Les dashboards affichent uniquement les indicateurs disponibles dans `Employees` et les informations de lecture Audit existantes. Les fonctionnalités contrats, congés et absences, planning, pointages, déplacements, documents, préparation de paie et activité personnelle salarié restent explicitement indisponibles ; aucun compteur, graphique, statut ou donnée fictive n’est produit pour ces domaines non livrés.
- Le panel Salarié propose une page personnelle en lecture seule et un résumé de dossier ; la modification des données personnelles, les données bancaires personnelles et une éventuelle capacité `employees.self.update` ne sont pas implémentées.
- `AuditAvailabilityWidget` expose le résumé des contrôles de `AuditDiagnosticsService` sans secrets ; il ne remplace pas les commandes d’exploitation `audit:status` et `audit:post-deploy` et ne garantit pas à lui seul l’état des services externes non testés par ces diagnostics.
- Les widgets métier sont en chargement lazy natif Filament : leur contenu est récupéré après le rendu initial de la page et peut rester en état de chargement si le client désactive JavaScript ou perd la connexion Livewire.
- Les tests et vérifications navigateur utilisent SQLite `:memory:` ou une base SQLite isolée ; ils ne remplacent pas une validation de concurrence ou de performance sur MariaDB/MySQL cible.
- Dans le panel Administration, `RoleResource` et `PermissionResource` sont en consultation seule : la création, la modification et la suppression des profils ou des permissions ne sont pas disponibles. `authorization.roles.manage` et `authorization.permissions.manage` restent déclarées sans interface de mutation associée.
- `UserRoleAssignmentResource` ne propose que l’attribution, le changement et le retrait de profils système via `RoleAssignmentService`. Aucun profil personnalisé n’est assignable, aucun historique d’audit n’est conservé, aucune révocation globale de session n’est effectuée et aucune suppression ou désactivation de compte n’est exposée.
- Les tests s’exécutent sur SQLite `:memory:` ; le retrait concurrent est simulé séquentiellement et ne prouve ni `lockForUpdate()`, ni les deadlocks, ni les courses multi-connexions. La validation réelle de concurrence MariaDB/MySQL est reportée à une étape d’intégration dédiée. La configuration de session en production (base de données/Redis) n’est pas validée par ces tests.
- Les fichiers de logos officiels fournis sont des PNG RGBA (`logo_wide.png`, `logo_wide_white.png`, `logo_carre.png`, `logo_carre_white.png`) et non les fichiers `.webp` initialement annoncés ; ils sont versionnés et utilisés sous leur nom réel sans conversion.
- Les sources Tailwind du thème sont volontairement limitées aux répertoires de composants et vues des panneaux (`resources/views/filament`, `resources/views/livewire`, `resources/views/components`) ; toute nouvelle vue de panneau doit respecter ces emplacements pour être couverte.
- La recette visuelle du LOT 4 a été réalisée sur des rendus HTML générés en environnement de test SQLite `:memory:` puis chargés dans Chrome headless (clair/sombre, 375/430/768/1024/1440/1920 px), avec un contrôle complémentaire de la page de connexion servie par Herd. Elle ne remplace pas une navigation authentifiée interactive complète sur MySQL, ni un contrôle avec un lecteur d’écran réel (NVDA/VoiceOver) ou un outil d’audit automatique type axe-core.
- Les modales, notifications et messages de validation reposent sur les composants natifs Filament 5 ; leur présence, leurs rôles ARIA et leurs focus sont couverts par les tests Filament et la lecture du contrat vendor, mais n’ont pas fait l’objet d’une capture interactive dédiée dans un navigateur authentifié. Toute évolution future de Filament nécessite de rejouer cette vérification.
- Le mode système est vérifié par les tests Filament (mode par défaut `ThemeMode::System` et présence du sélecteur) et par le script natif Filament `prefers-color-scheme` ; les captures de recette ont été réalisées en clair et en sombre par application de la classe `.dark`.
- Le script de régions de défilement est un enrichissement progressif : sans JavaScript, les tableaux restent lisibles et utilisables, mais les zones `.fi-ta-content-ctn` débordantes ne reçoivent pas `tabindex` ni `role="region"`. Le widget Activité récente Audit conserve ses attributs statiques indépendamment de JavaScript.
- Le thème ne modifie pas les composants natifs Filament pour les états désactivés, erreurs de formulaire, modales, notifications ou sélecteurs avancés ; il s’appuie sur leurs styles et comportements d’accessibilité natifs complétés par les tokens C2ME.

## 8. Recette LOT 4 — résultats et limites de contrôle

### Méthode

- Inventaire de toutes les interfaces Filament existantes : 19 pages/vues rendues (dashboards Administration Direction et Administrateur technique, dashboard Salarié, Mon dossier, Ressources Employees liste/création/consultation/modification/coordonnées bancaires, Journal d’audit liste/consultation, Profils liste/consultation, Permissions liste/consultation, Attributions liste/consultation, pages de connexion Administration et Salarié) et composants de widgets.
- Contrôle statique et tests automatisés : `FilamentThemeTest`, `FilamentResponsiveTablesTest`, `FilamentDashboardTest`, `DashboardWidgetsTest`, `FilamentPanelAccessTest`, `AuditActivityResourceTest`, `AuthorizationResourcesTest`, `UserRoleAssignmentActionsTest`, `UserRoleAssignmentResourceTest`, `EmployeeProfilePageTest`, `EmployeeFilamentResourceTest`, puis suite complète, Pint, PHPStan/Larastan, Composer validate, build Vite et `git diff --check`.
- Contrôle rendu navigateur : génération de captures HTML des pages via Laravel en SQLite `:memory:` avec le CSS compilé par Vite, chargement dans Chrome headless aux largeurs 375, 430, 768, 1024, 1440 et 1920 px en clair et en sombre, mesure des débordements horizontaux, contraste des textes visibles (algorithme WCAG appliqué aux couleurs calculées) et contrôle des focus clavier sur les pages représentatives. Un contrôle complémentaire de `/admin/login` a été effectué sur le serveur Herd local.

### Résultats

- **Thèmes** : 19 pages × 2 modes × 6 largeurs contrôlées sans défaut de contraste textuel détecté sur les textes visibles après stabilisation des transitions ; tokens principaux, secondaires, accent, succès, focus et bordures de contrôle conformes AA (contrastes détaillés section 4). Bordures de contrôle renforcées sur champs, boutons neutres, cases et radios ; callouts colorés préservés ; logo sombre sur support blanc limité au branding.
- **Responsive** : aucun débordement horizontal de page aux six largeurs ; les cinq tables tiennent dans leur conteneur à 768, 1024, 1440 et 1920 px après masquage responsive des colonnes secondaires et retour à la ligne des actions Attributions à 1024 px ; les listes sont empilées et compactées sur mobile (375/430 px). Les grilles de dashboards passent de 1 à 2/3 colonnes selon les points de rupture prévus.
- **Accessibilité** : hiérarchie de titres vérifiée (`h1` unique par page, `h2` de sections, `h3` de widgets) ; champs de formulaire étiquetés ; boutons icône et liens de marque nommés ; focus clavier visible sur les liens de navigation latérale, menus, onglets et champs ; régions de défilement des tableaux focusables lorsque nécessaire ; erreurs des widgets annoncées par `role="alert"` ; états vides et refus explicites distincts.
- **États contrôlés** : chargement lazy Filament, états vides, erreurs techniques (callouts danger), refus d’accès (widgets masqués et 403 Livewire), placeholders « Fonctionnalité non disponible », formulaires en lecture seule avec champs désactivés, modales de confirmation des actions d’attribution (couvertes par les tests Livewire et le contrat Filament natif).
- **Corrections principales** : tokens accent/succès/bordure de contrôle, placeholder AA, palette primaire sombre active, focus visible des éléments de navigation/menus, bordure des callouts colorés préservée, erreurs widgets en callout Filament, tableaux responsives et colonnes secondaires, action wrapping Attributions à 1024 px, masquage `2xl` de la colonne Dossier salarié au profit des colonnes d’identité, scroll régions clavier, cibles 24 px, casse française des titres, hero Administration harmonisé sur mobile, titre « Créer un salarié ».

### Limites de vérification

- Pas de session authentifiée réelle sur la base MySQL locale ni de parcours interactif complet des modales/notifications dans un navigateur ; ces éléments sont couverts par les tests Livewire/Pest et le comportement natif Filament.
- Pas de test avec un lecteur d’écran réel ni d’outil axe-core ; les contrôles ARIA/focus reposent sur le HTML rendu, les styles calculés et les tests.
- Les contrastes des éléments générés uniquement à l’état ouvert (menus déroulants, modales, notifications) ne sont pas mesurés par le scan des pages au repos ; ils s’appuient sur les tokens C2ME et les composants natifs Filament.
- Le rendu réel sur un appareil mobile physique, les navigateurs autres que Chromium et les états de zoom 200/400 % n’ont pas été testés.
