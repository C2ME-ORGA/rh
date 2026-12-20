# Déploiement staging — RC-35

Ce document décrit le pipeline GitHub Actions de déploiement de l'application RH C2ME vers l'environnement staging `rh-staging.c2me.fr`. Il complète [`docs/architecture.md`](architecture.md) et ne couvre ni la production ni une quelconque intervention manuelle sur le serveur.

> **État** : le pipeline est défini dans le dépôt, mais aucun déploiement staging réel n'a encore été exécuté ni validé. Le déploiement ne doit être considéré comme opérationnel qu'après un premier déploiement staging contrôlé réussi.

## 1. Déclencheurs et portée

Workflow : [`.github/workflows/deploy-staging.yml`](../.github/workflows/deploy-staging.yml).

Déclencheurs :

- `push` sur la branche `main` uniquement ;
- `workflow_dispatch` (déclenchement manuel), uniquement depuis la branche `main`.

Le workflow ne se déclenche pas sur `develop` ni sur `production`. Le job de déploiement porte la condition `github.ref == 'refs/heads/main'` et une étape de garde vérifie à nouveau la référence avant toute opération. Lors d'un `workflow_dispatch`, la branche `main` doit donc être sélectionnée ; un déclenchement depuis une autre branche ne peut pas déployer.

Le SHA déployé est toujours celui du commit effectivement checkouté : `actions/checkout` utilise `github.sha`, puis le workflow vérifie que `git rev-parse HEAD` correspond exactement à `GITHUB_SHA` avant de construire l'archive. Ce SHA est ensuite utilisé pour l'archive et pour les commandes `upload`, `prepare` et `activate`.

Le workflow utilise `permissions: contents: read` et une concurrence de groupe `deploy-staging` avec `cancel-in-progress: false` : un déploiement en cours n'est jamais interrompu par un nouveau déclenchement, et les exécutions sont sérialisées.

Les actions GitHub officielles sont épinglées par SHA complet de commit : `actions/checkout` (`11d5960a326750d5838078e36cf38b85af677262`, version `v4.4.0`) et `actions/setup-node` (`49933ea5288caeca8642d1e84afbd3f7d6820020`, version `v4.4.0`).

La CI qualité (`.github/workflows/ci.yml`) reste un workflow distinct. La protection de `main` doit imposer la réussite des contrôles CI avant fusion ; le workflow de déploiement ne rejoue pas les tests PHP et reconstruit uniquement les assets nécessaires à la release.

## 2. Secrets GitHub à configurer

Configurer dans le dépôt GitHub les secrets suivants, sans jamais les committer ni les recopier dans la documentation :

| Secret | Rôle |
|---|---|
| `RH_STAGING_SSH_KEY` | Clé privée SSH dédiée aux GitHub Actions, **sans passphrase**, pour le compte `deploy` |
| `RH_STAGING_KNOWN_HOSTS` | Entrée `known_hosts` vérifiée du serveur staging |

L'entrée `known_hosts` doit correspondre au serveur et au port non standard du staging, sous la forme `[rh-staging.c2me.fr]:5679 <type-de-clé> <clé-publique>`. Le workflow vérifie sa présence avec `ssh-keygen -F '[rh-staging.c2me.fr]:5679'` avant toute connexion.

Aucun secret applicatif (`APP_KEY`, identifiants MariaDB, Redis, etc.) ne doit être ajouté à GitHub Actions : la configuration partagée reste exclusivement dans `shared/.env` sur le serveur. Le workflow ne lit, ne modifie et ne transmet jamais ce fichier.

### Clé SSH dédiée aux GitHub Actions (sans passphrase)

La clé actuellement installée sur le serveur est protégée par une passphrase. Elle ne peut pas être utilisée par le workflow : celui-ci impose `BatchMode=yes` et n'ouvre aucune session interactive, donc aucune passphrase ne peut être demandée. Le workflow n'ajoute volontairement ni `ssh-agent`, ni secret de passphrase, ni mécanisme interactif.

La clé utilisée par GitHub Actions doit être une clé **dédiée exclusivement à ce workflow, sans passphrase**, conservant le compte `deploy`, le port `5679` et la commande forcée `/usr/local/sbin/rh-staging-dispatcher`. Le secret GitHub reste `RH_STAGING_SSH_KEY`. Aucune clé privée ne doit être committée, collée dans un ticket, une pull request, un log ou ce document.

Procédure manuelle d'ajout ou de remplacement, à exécuter uniquement après validation et hors dépôt :

1. Générer une nouvelle paire de clés dédiée sur un poste d'administration de confiance, sans passphrase :
   ```bash
   ssh-keygen -t ed25519 -C "github-actions-rh-staging" -f <chemin-cle-privee> -N ""
   ```
   Conserver la clé privée hors dépôt avec des permissions restrictives ; seule la clé publique `<chemin-cle-privee>.pub` est destinée au serveur.
2. Se connecter manuellement au serveur avec un compte d'administration autorisé, sans passer par le workflow, et vérifier le mécanisme existant de commande forcée pour `deploy` (entrée `authorized_keys` et/ou configuration sshd). Ne modifier ni le port, ni le compte, ni le chemin `/usr/local/sbin/rh-staging-dispatcher`.
3. Ajouter la clé publique dans `~deploy/.ssh/authorized_keys` avec la commande forcée et des restrictions au moins équivalentes à l'existant, par exemple :
   ```text
   restrict,command="/usr/local/sbin/rh-staging-dispatcher" ssh-ed25519 <CLE_PUBLIQUE_ED25519> github-actions-rh-staging
   ```
   Si la commande forcée est déjà appliquée globalement pour `deploy`, respecter ce mécanisme existant sans le dupliquer de façon incompatible. Conserver les permissions et le propriétaire existants du fichier. Ne pas supprimer ni modifier la clé existante à cette étape.
4. Mettre à jour le secret GitHub `RH_STAGING_SSH_KEY` avec la clé privée complète générée (en-tête, corps et pied inclus), sans jamais l'afficher. `RH_STAGING_KNOWN_HOSTS` reste inchangé tant que la clé d'hôte du serveur ne change pas.
5. Valider l'authentification non interactive avec la nouvelle clé, sans déployer : une commande inconnue du dispatcher (par exemple `test-auth`) doit être rejetée par le dispatcher après acceptation de la clé, sans appeler `upload`, `prepare` ou `activate`. Utiliser des options strictes (`BatchMode=yes`, `StrictHostKeyChecking=yes`, `IdentitiesOnly=yes`, `UserKnownHostsFile` dédié).
6. Pour un remplacement complet, ne retirer l'ancienne clé protégée par passphrase de `~deploy/.ssh/authorized_keys` qu'après validation réussie de la nouvelle clé et uniquement après autorisation explicite. En cas de doute, conserver d'abord les deux clés.

## 3. Infrastructure et mécanisme SSH existants

Le serveur staging reste administré par aaPanel ; le workflow ne modifie ni Nginx, ni PHP-FPM, ni les permissions, ni les comptes ou clés SSH, ni les scripts serveur.

Paramètres de connexion utilisés :

| Paramètre | Valeur |
|---|---|
| Hôte | `rh-staging.c2me.fr` |
| Port | `5679` |
| Utilisateur | `deploy` |
| Authentification | clé publique uniquement |
| Commande forcée | `/usr/local/sbin/rh-staging-dispatcher` |

L'archive et les releases sont stockées sous `/www/wwwroot/rh-staging.c2me.fr` :

- `incoming/<SHA>.tar.gz` : archive reçue par `upload` ;
- `releases/<SHA>` : release préparée par `prepare` ;
- `current` : symlink actif basculé atomiquement par `activate` ;
- `shared/.env`, `shared/storage`, `shared/backups` : ressources partagées gérées par l'infrastructure serveur.

Le dispatcher n'accepte que trois commandes :

- `upload <SHA>` : reçoit l'archive gzip sur l'entrée standard et la stocke dans `incoming/<SHA>.tar.gz` ;
- `prepare <SHA>` : appelle `/usr/local/lib/c2me/rh-staging/prepare-release` et prépare `releases/<SHA>` sans modifier `current` ;
- `activate <SHA>` : appelle `/usr/local/lib/c2me/rh-staging/activate-release` et bascule atomiquement `current` vers `releases/<SHA>`.

Les scripts serveur et le dispatcher ne sont pas modifiés par ce dépôt.

### Sécurité de la connexion

Le client OpenSSH est utilisé directement, sans action tierce de déploiement. La clé privée et `known_hosts` sont écrits avec des permissions restreintes dans un répertoire temporaire du runner, puis supprimés en fin de job par une étape locale `if: always()`.

Options SSH appliquées à chaque commande :

- `BatchMode=yes`, `IdentitiesOnly=yes` ;
- `PasswordAuthentication=no`, `KbdInteractiveAuthentication=no`, `PreferredAuthentications=publickey` ;
- `StrictHostKeyChecking=yes`, `UserKnownHostsFile` pointant vers le fichier issu du secret, `GlobalKnownHostsFile=/dev/null`, `UpdateHostKeys=no` ;
- `-T` pour ne pas allouer de pseudo-terminal ;
- hôte, port et utilisateur constants (`deploy@rh-staging.c2me.fr`, port `5679`).

Aucun `StrictHostKeyChecking=no`, aucun mot de passe SSH, aucun `ssh-keyscan` et aucun compte `root` ou `ubuntu` ne sont utilisés. La clé privée fournie par `RH_STAGING_SSH_KEY` est une clé dédiée sans passphrase : `BatchMode=yes` interdit toute invite interactive et aucun secret de passphrase n'est utilisé. Le workflow vérifie en amont que la clé n'est pas protégée par passphrase avec `ssh-keygen -y -P ""` et échoue avant toute connexion dans le cas contraire. Les secrets ne sont jamais affichés dans les logs ; les commandes n'activent pas de trace (`set -x`).

L'archive est transmise par redirection directe du fichier vers l'entrée standard de `ssh` :

```text
ssh ... deploy@rh-staging.c2me.fr "upload <SHA>" < archive.tar.gz
```

L'option `-T` et la redirection binaire préservent les octets de l'archive, sans encodage ni transformation de fin de ligne.

## 4. Déroulement du pipeline

Le workflow s'exécute dans un seul job `deploy-staging` sur `ubuntu-latest`, avec un timeout de 30 minutes. Toutes les étapes utilisent `set -euo pipefail` : l'échec d'une étape arrête le job et les étapes suivantes ne s'exécutent pas.

### Phase A — Construction

1. Vérification de la référence `refs/heads/main`.
2. Checkout du dépôt au SHA exact de l'événement (`fetch-depth: 1`, `persist-credentials: false`), puis vérification de l'égalité entre `HEAD` et `GITHUB_SHA` et validation du format SHA sur 40 caractères hexadécimaux.
3. Installation de Node.js 24 avec cache npm.
4. Installation reproductible des dépendances : `npm ci`.
5. Compilation des assets : `npm run build` (Vite).
6. Vérification des assets compilés : présence de `public/build/manifest.json`, manifeste JSON valide, présence effective de tous les fichiers référencés (`file`, `css`, `assets`) et existence d'au moins un fichier sous `public/build/assets/`.
7. Création de l'archive `rh-staging-<SHA>.tar.gz` avec des métadonnées normalisées (tri par nom, horodatage fixe, propriétaire `0:0`, `gzip -n`) pour être aussi reproductible que possible. Le SHA-256 de l'archive est affiché dans les logs.
8. Vérification de l'archive : intégrité gzip, liste des membres, absence des exclusions obligatoires, absence de fichiers sensibles connus, absence de chemins absolus ou de traversées `..`, présence des fichiers Laravel requis, des migrations et des assets compilés.

### Phase B — Transmission

1. Configuration de la clé SSH et de `known_hosts` depuis les secrets GitHub.
2. Vérification que la clé privée n'est pas protégée par passphrase (`ssh-keygen -y -P ""`) et vérification de l'entrée d'hôte pour `[rh-staging.c2me.fr]:5679`.
3. Envoi de l'archive via `ssh ... "upload <SHA>" < archive.tar.gz`.

L'étape échoue si l'archive est absente ou vide, si le SHA est invalide ou si la connexion/commande SSH échoue.

### Phase C — Préparation

Appel de :

```text
ssh ... deploy@rh-staging.c2me.fr "prepare <SHA>"
```

La préparation doit réussir avant toute activation. En cas d'échec, le workflow s'arrête immédiatement et la phase d'activation n'est pas exécutée. Aucun nettoyage automatique n'est effectué côté serveur : l'archive dans `incoming/` et les éléments de diagnostic restent disponibles. Les anciennes releases et sauvegardes ne sont jamais supprimées.

### Phase D — Activation

Uniquement après succès des phases A à C, appel de :

```text
ssh ... deploy@rh-staging.c2me.fr "activate <SHA>"
```

L'activation est la dernière opération de modification du déploiement. Elle n'est suivie que du nettoyage local des identifiants SSH temporaires du runner (`if: always()`), qui ne touche pas au serveur.

Le workflow ne contient aucun mécanisme de rollback automatique, de suppression de release, de sauvegarde, de migration de base de données ou de modification de `.env`.

## 5. Contenu et exclusions de l'archive

L'archive contient les sources Laravel suivies par Git, les migrations, les fichiers de configuration, `composer.json`, `composer.lock`, le fichier `artisan`, ainsi que les assets compilés `public/build/`.

Exclusions impératives appliquées :

- `.git/` ;
- `.env` et `.env.*` (y compris `.env.example`, afin d'écarter tout fichier d'environnement de la release) ;
- `vendor/` (les dépendances Composer de production sont installées par `prepare`) ;
- `node_modules/` ;
- `storage/` (le stockage partagé est raccordé par `prepare`) ;
- le contenu de `bootstrap/cache/` (les caches et la découverte des packages sont préparés par `prepare`) ;
- ainsi que les éléments locaux non déployables : `.github/`, bases SQLite locales, cache PHPUnit, `public/hot`, `public/storage`, assets Filament générés localement (`public/css/filament/`, `public/js/filament/`, `public/fonts/filament/`), répertoires IDE et `auth.json`.

La vérification post-construction échoue si l'une de ces catégories est présente dans l'archive, si un fichier sensible connu (`.env*`, `id_rsa`, `id_ed25519`, `auth.json`, `.npmrc`, `.phpunit.result.cache`, `*.pem`, `*.key`, `*.sqlite`, `*.sqlite-journal`, `public/hot`) est détecté, ou si un fichier requis manque.

Les assets Filament sont volontairement exclus de l'archive et publiés côté serveur pendant la phase `prepare` ; les permissions nécessaires à cette publication sont détaillées à la section 6.

## 6. Préparation des assets Filament et permissions serveur

### Comportement constaté avec Laravel 13 et Filament 5.12.7

Le script serveur exécute, dans cet ordre et sous `www`, `package:discover`, `filament:upgrade`, puis `optimize`. L'analyse des sources installées (`laravel/framework` 13, `filament/*` 5.12.7, `blade-ui-kit/blade-icons`) donne les écritures suivantes :

| Commande | Opérations | Chemins écrits |
|---|---|---|
| `package:discover` | reconstruit le manifeste des packages (`PackageManifest::build`) ; le démarrage Laravel peut aussi générer le manifeste des providers/services (`ProviderRepository`) | `bootstrap/cache/packages.php` et, si absent, `bootstrap/cache/services.php` |
| `filament:upgrade` | appelle `filament:assets` (`AssetsCommand`), puis `config:clear`, `route:clear`, `view:clear`, puis diffuse `FilamentUpgraded` (aucun listener applicatif dans ce dépôt) | `public/css/filament/` (par défaut `public/css/filament/filament/app.css`), `public/js/filament/` (packages Filament et composants Alpine), `public/fonts/filament/` (par défaut `public/fonts/filament/filament/inter/`) ; suppressions dans `bootstrap/cache/` (`config.php`, `routes-v7.php`) ; nettoyage des vues compilées dans `storage/framework/views` via le stockage partagé |
| `optimize` | enchaîne `config:cache`, `event:cache`, `route:cache`, `view:cache` et les commandes d'optimisation des providers, dont `filament:optimize` et `icons:cache` | `bootstrap/cache/config.php`, `bootstrap/cache/events.php`, `bootstrap/cache/routes-v7.php`, `bootstrap/cache/filament/panels/admin.php` (via `filament:cache-components`, chemin par défaut `filament.cache_path`), `bootstrap/cache/blade-icons.php` (via `icons:cache`) ; compilation des vues Blade dans `storage/framework/views` |

Conséquences :

- `bootstrap/cache/` doit rester inscriptible par `www` **pendant les trois commandes**, et non seulement pendant `filament:upgrade` : `package:discover` y écrit les manifestes, `filament:upgrade` y supprime les caches config/routes, `optimize` y crée les caches (y compris `bootstrap/cache/filament/` et `blade-icons.php`). Le reverrouillage doit donc intervenir après `optimize`.
- Les seuls répertoires de la release à rendre temporairement inscriptibles par `www` sont `public/css/filament/`, `public/js/filament/`, `public/fonts/filament/` et `bootstrap/cache/`.
- `public/css/`, `public/js/`, `public/fonts/` (parents) doivent exister et être traversables par `www` sans être inscriptibles par `www` ; `public/build/`, `app/`, `config/`, `vendor/`, `.env` et le reste de la release restent en lecture seule.
- `storage/framework/views` (via le symlink `storage` vers `shared/storage`) doit rester inscriptible par `www` pour `view:clear`/`view:cache` : ses permissions existantes ne doivent pas être modifiées par ce patch.
- Aucune de ces commandes n'écrit dans `vendor/` ni dans le code applicatif hors des chemins indiqués.

### Correction du script serveur proposée (non appliquée)

Le script `/usr/local/lib/c2me/rh-staging/prepare-release` n'est pas versionné dans ce dépôt et n'a pas été modifié. Le patch ci-dessous utilise les variables réelles `RELEASE` et `PHP_BIN` et exécute les trois commandes Artisan sous `www` avec `runuser -u www --`. Il est à intégrer avant l'étape finale de verrouillage de la release, autour de l'appel à `filament:upgrade`.

```bash
# Répertoires cibles : seuls ceux-ci sont temporairement inscriptibles par www
FILAMENT_TARGET_DIRS=(
  "${RELEASE}/public/css/filament"
  "${RELEASE}/public/js/filament"
  "${RELEASE}/public/fonts/filament"
  "${RELEASE}/bootstrap/cache"
)

lock_filament_paths() {
  local target_path status=0
  for target_path in "${FILAMENT_TARGET_DIRS[@]}"; do
    if [[ -L "${target_path}" ]]; then
      echo "ERREUR: ${target_path} est un lien symbolique ; verrouillage ignoré pour cette cible." >&2
      status=1
      continue
    fi
    if [[ -e "${target_path}" && ! -d "${target_path}" ]]; then
      echo "ERREUR: ${target_path} n'est pas un répertoire ; verrouillage ignoré pour cette cible." >&2
      status=1
      continue
    fi
    if [[ -d "${target_path}" ]]; then
      if [[ -n "$(find -P "${target_path}" -type l -print -quit)" ]]; then
        echo "ERREUR: lien symbolique détecté dans ${target_path} ; seuls les éléments réels seront verrouillés." >&2
        status=1
      fi
      find -P "${target_path}" \( -type d -o -type f \) -exec chown -h root:www {} + || status=1
      find -P "${target_path}" -type d -exec chmod 0755 {} + || status=1
      find -P "${target_path}" -type f -exec chmod 0644 {} + || status=1
    fi
  done
  return "${status}"
}

prepare_writable_targets() {
  local target_path
  for target_path in "${FILAMENT_TARGET_DIRS[@]}"; do
    if [[ -L "${target_path}" || ! -d "${target_path}" ]]; then
      echo "ERREUR: ${target_path} doit être un répertoire réel." >&2
      return 1
    fi
    find -P "${target_path}" \( -type d -o -type f \) -exec chown -h www:www {} + || return 1
    find -P "${target_path}" -type d -exec chmod 0755 {} + || return 1
    find -P "${target_path}" -type f -exec chmod 0644 {} + || return 1
  done
}

cleanup_filament_permissions() {
  local status=$?
  trap - EXIT INT TERM HUP
  if ! lock_filament_paths; then
    echo "ERREUR: impossible de reverrouiller les répertoires Filament et bootstrap/cache." >&2
    if [[ "${status}" -eq 0 ]]; then
      status=1
    fi
  fi
  exit "${status}"
}

# Préflight en lecture seule : aucun chemin ne doit être un lien symbolique.
# Les permissions ne sont pas encore modifiées à ce stade.
for target_parent in "${RELEASE}" "${RELEASE}/public" "${RELEASE}/bootstrap"; do
  if [[ -L "${target_parent}" || ! -d "${target_parent}" ]]; then
    echo "ERREUR: ${target_parent} doit être un répertoire réel." >&2
    exit 1
  fi
  if ! runuser -u www -- test -x "${target_parent}"; then
    echo "ERREUR: ${target_parent} n'est pas traversable par www." >&2
    exit 1
  fi
done

for target_parent in \
  "${RELEASE}/public/css" \
  "${RELEASE}/public/js" \
  "${RELEASE}/public/fonts"
do
  if [[ -L "${target_parent}" || ( -e "${target_parent}" && ! -d "${target_parent}" ) ]]; then
    echo "ERREUR: ${target_parent} doit être un répertoire réel." >&2
    exit 1
  fi
  if [[ -d "${target_parent}" ]] && ! runuser -u www -- test -x "${target_parent}"; then
    echo "ERREUR: ${target_parent} n'est pas traversable par www." >&2
    exit 1
  fi
done

for target_path in "${FILAMENT_TARGET_DIRS[@]}"; do
  if [[ -L "${target_path}" ]]; then
    echo "ERREUR: ${target_path} est un lien symbolique ; refus de modifier les cibles." >&2
    exit 1
  fi
  if [[ -e "${target_path}" && ! -d "${target_path}" ]]; then
    echo "ERREUR: ${target_path} existe mais n'est pas un répertoire." >&2
    exit 1
  fi
  if [[ -d "${target_path}" ]] && [[ -n "$(find -P "${target_path}" -type l -print -quit)" ]]; then
    echo "ERREUR: lien symbolique détecté dans ${target_path} ; refus de modifier les cibles." >&2
    exit 1
  fi
done

trap cleanup_filament_permissions EXIT
trap 'exit 130' INT
trap 'exit 143' TERM
trap 'exit 129' HUP

# Créer uniquement les parents manquants, traversables mais non inscriptibles par www.
for target_parent in \
  "${RELEASE}/public/css" \
  "${RELEASE}/public/js" \
  "${RELEASE}/public/fonts"
do
  if [[ ! -d "${target_parent}" ]]; then
    install -d -o root -g www -m 0755 "${target_parent}" || exit 1
  fi
  if ! runuser -u www -- test -x "${target_parent}"; then
    echo "ERREUR: ${target_parent} n'est pas traversable par www." >&2
    exit 1
  fi
done

# Créer les quatre cibles si besoin, puis préparer récursivement tous leurs
# sous-répertoires et fichiers existants pour www, sans jamais en sortir.
install -d -o www -g www -m 0755 "${FILAMENT_TARGET_DIRS[@]}" || exit 1
prepare_writable_targets || exit 1

run_artisan_as_www() {
  local artisan_command="$1"
  local exit_code=0
  runuser -u www -- "${PHP_BIN}" "${RELEASE}/artisan" "${artisan_command}" || exit_code=$?
  if [[ "${exit_code}" -ne 0 ]]; then
    echo "ERREUR: échec de artisan ${artisan_command} sous www (code ${exit_code})." >&2
    return "${exit_code}"
  fi
}

# Ordre imposé : package:discover, filament:upgrade, puis optimize.
run_artisan_as_www package:discover || exit $?
run_artisan_as_www filament:upgrade || exit $?
run_artisan_as_www optimize || exit $?

# Dernière écriture terminée : reverrouillage récursif explicite, puis retrait des traps.
if ! lock_filament_paths; then
  echo "ERREUR: impossible de reverrouiller les répertoires Filament et bootstrap/cache." >&2
  exit 1
fi
trap - EXIT INT TERM HUP
```

Impact du patch :

- seuls `public/css/filament/`, `public/js/filament/`, `public/fonts/filament/` et `bootstrap/cache/` sont temporairement inscriptibles par `www` ; `public/build/`, `app/`, `config/`, `vendor/`, `.env` et le reste de la release ne sont pas modifiés ;
- la préparation est **récursive dans ces quatre cibles uniquement** : tous leurs sous-répertoires et fichiers préexistants, notamment `bootstrap/cache/filament/panels/` et ses fichiers, sont passés à `www:www`, dossiers en `0755` et fichiers en `0644` avant l'exécution des commandes Artisan ; cela garantit que `optimize` peut créer ou remplacer les caches imbriqués ;
- les parents `public/`, `bootstrap/` doivent déjà être traversables par `www` et ne sont pas modifiés ; les parents manquants `public/css/`, `public/js/`, `public/fonts/` sont créés en `root:www 0755`, donc traversables mais non inscriptibles par `www` ;
- `bootstrap/cache/` reste temporairement inscriptible pendant `package:discover`, `filament:upgrade` et `optimize` (nécessaire pour `packages.php`, `services.php`, `config.php`, `events.php`, `routes-v7.php`, `filament/panels/admin.php` et `blade-icons.php`), puis est reverrouillé après `optimize` ;
- après la dernière commande, les quatre cibles et tout leur contenu réel appartiennent à `root:www` avec des dossiers en `0755` et des fichiers en `0644` : `www` peut les lire et les servir via Nginx sans pouvoir les modifier ; aucun `chmod -R` n'est utilisé sur la release ;
- comportement face aux liens symboliques : un préflight en lecture seule refuse tout lien symbolique sur `RELEASE`, `public`, `bootstrap`, les parents `public/css|js|fonts`, les quatre cibles elles-mêmes ou l'un de leurs sous-répertoires/fichiers, **avant toute modification de permission** ; pendant la préparation et le reverrouillage, `find -P`, les filtres `-type d`/`-type f` et `chown -h` ne suivent jamais les liens symboliques ; une cible extérieure pointée par un lien n'est donc ni chownée ni chmodée ;
- le trap `EXIT` reverrouille récursivement les cibles en cas d'échec d'une commande ou d'un `exit` prématuré ; les traps `INT`, `TERM` et `HUP` convertissent les interruptions en sortie propre (`130`, `143`, `129`) déclenchant le trap `EXIT` ; le code d'échec d'origine de la commande Artisan ou du signal est conservé, ou forcé à `1` si le reverrouillage échoue ;
- si `prepare-release` possède déjà des traps `EXIT`/`INT`/`TERM`/`HUP`, ne pas les écraser : les chaîner pour appeler `lock_filament_paths` et préserver leurs traitements existants ;
- `shared/storage` et `shared/storage/framework/views` ne sont ni modifiés ni chownés par le patch : ils doivent rester accessibles en écriture à `www` pour `view:clear`/`view:cache`, ce qui est déjà requis pour l'exécution normale de Blade ;
- aucun droit d'écriture n'est accordé sur le code applicatif, `vendor/`, `public/build/` ou `.env`.

Le script serveur utilise `composer install --no-dev --no-interaction --prefer-dist --optimize-autoloader --no-scripts` : le hook `post-autoload-dump` de `composer.json` n'est donc pas déclenché implicitement et `package:discover`, `filament:upgrade` et `optimize` sont bien les seules commandes Artisan d'écriture exécutées dans cette phase.

## 7. Déclenchement manuel

1. Ouvrir l'onglet **Actions** du dépôt GitHub.
2. Sélectionner le workflow **Deploy Staging**.
3. Choisir **Run workflow**.
4. Sélectionner la branche **`main`** (le workflow ne déploie rien depuis une autre branche).
5. Lancer l'exécution.

Le SHA déployé est celui de la tête de `main` au moment du déclenchement ; il est vérifié avant construction puis utilisé pour toutes les commandes serveur. Il n'existe aucun champ permettant de saisir un SHA ou une release arbitraire.

## 8. Limites et opérations manuelles

Restent manuels et hors du périmètre de ce workflow :

- la protection de la branche `main` et l'obligation de CI verte avant fusion ;
- la configuration des secrets GitHub et, si souhaité, d'un environnement GitHub protégé limité à `main` ;
- toute intervention serveur : Nginx, PHP-FPM, aaPanel, permissions, comptes/clés SSH, scripts du dispatcher, services ;
- la gestion de `shared/.env`, du stockage partagé et des sauvegardes ;
- les migrations de base de données et toute restauration de sauvegarde ;
- le rollback applicatif, le nettoyage des anciennes releases ou archives et la gestion des versions ;
- la vérification fonctionnelle post-déploiement de l'application staging (le workflow s'arrête après le succès de `activate`) ;
- le déploiement en production, qui n'est pas automatisé par ce workflow.

La CI existante s'exécute sur SQLite en mémoire et ne valide ni MariaDB, ni Redis, ni le comportement HTTP réel de staging. Un premier déploiement contrôlé et une vérification fonctionnelle manuelle restent nécessaires avant de considérer le pipeline comme opérationnel.

Avant ce premier déploiement, la clé SSH dédiée sans passphrase doit être ajoutée manuellement au compte `deploy` et le secret `RH_STAGING_SSH_KEY` mis à jour, puis le patch de permissions Filament doit être relu et appliqué manuellement à `prepare-release` après validation. Aucun de ces changements serveur n'est effectué par le dépôt ou par le workflow.
