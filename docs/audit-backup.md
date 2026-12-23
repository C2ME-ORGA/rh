# Sauvegarde et restauration Audit — RC-244 lot 5

Ce document décrit la sauvegarde quotidienne complète, le chiffrement, la
publication OVHcloud S3, la vérification, la restauration isolée et
l'exploitation systemd. Il complète [`docs/audit.md`](audit.md) et
[`docs/deployment-staging.md`](deployment-staging.md).

> **État de validation** : l'implémentation, les tests automatisés et les
> modèles systemd sont fournis dans le dépôt. Les tests utilisent SQLite en
> mémoire et un stockage S3 simulé ; **aucun test réel OVHcloud, aucun dump ou
> import MySQL/MariaDB réel, aucune installation systemd réelle et aucun
> scénario de production n'ont été exécutés** dans cet environnement. La
> validation réelle reste à effectuer avec les accès et l'hôte autorisés.

## 1. Principes et garanties

- **Une sauvegarde quotidienne complète** regroupe la base métier (y compris
  `activity_log`) et une liste blanche explicite de fichiers métier.
- **Aucun répertoire `storage` complet** n'est archivé : les chemins sont
  déclarés un par un par `AUDIT_BACKUP_PATHS`. Les secrets et fichiers
  exclus (`.env`, `.env.*`, clés privées, `vendor`, `node_modules`, `.git`,
  caches, logs, sessions, SQLite, sauvegardes de travail, liens symboliques)
  sont refusés ou ignorés.
- **Cohérence SQL démontrée** : le dump natif est réalisé avec
  `mysqldump`/`mariadb-dump` en transaction (`--single-transaction`), après
  vérification que toutes les tables sont InnoDB et que `activity_log` existe.
  La base et `activity_log` sont ainsi lues dans un même snapshot InnoDB.
  Le mode maintenance est activé avant les commandes de pause des workers et
  désactivé avant leur reprise. **La cohérence globale entre le snapshot SQL et
  les fichiers n'est pas garantie par le seul code** : elle dépend des
  commandes configurées et de l'exploitation (drainage des requêtes en cours,
  scheduler, workers, écrivains externes). Voir la section 5.1 ; les limites
  non vérifiées sont explicitement remontées par `coherence_limits`.
- **Chiffrement avant tout transfert distant** : archive AES-256-GCM en frames
  authentifiées de 64 Mio maximum, clé dérivée par HKDF-SHA256 avec sel
  aléatoire propre à chaque sauvegarde, plafond opérationnel de 1 Tio de
  données en clair par clé dérivée. L'en-tête est également authentifié.
- **Publication ordonnée et non destructive** :
  1. téléversement de l'objet chiffré et vérification distante (version,
     taille, empreinte SHA-256 et versioning du bucket) ;
  2. signature Ed25519 et publication du reçu, puis vérification du reçu ;
  3. mise à jour de l'index signé Ed25519, puis vérification de l'index ;
  4. passage à l'état `COMPLETED`.
- **Aucune suppression distante automatique** : le code ne supprime jamais
  d'objet S3, de version ou de reçu. Aucune politique de rétention ou purge
  automatique n'est configurée. Le versioning du bucket conserve les versions
  antérieures.
- **Aucune restauration automatique en production** : la restauration est
  manuelle, exige une cible isolée explicite et une confirmation (ou
  `--force` en automatisation contrôlée), et refuse la base applicative.
- **Aucune écriture dans `activity_log`** et aucun appel à `AuditLogger` ou
  `AuditTransactionManager` pour les opérations de sauvegarde/restauration.
  Les échecs utilisent le circuit d'alerte Audit existant.
- **Aucun événement Audit synthétique** : la restauration importe le dump tel
  qu'il existe dans la sauvegarde et vérifie la présence de `activity_log`
  après import ; elle ne crée jamais d'événement manquant.

## 2. Séquence d'états

```text
INITIALIZED → SOURCE_READY → APPLICATION_RESUMED → ENCRYPTED → UPLOADED → VERIFIED → COMPLETED
```

Chaque transition est vérifiée et persistée dans
`<AUDIT_BACKUP_WORKING_DIR>/<backup_id>/state.json` (permissions privées). En
cas d'échec, l'état courant est conservé avec un message d'erreur assaini ; la
progression ne peut pas sauter d'étape. Un échec après téléversement ne
supprime pas l'objet ou le reçu déjà publiés ; une nouvelle exécution crée un
nouvel identifiant de sauvegarde. Les fichiers temporaires locaux contenant
des données en clair sont nettoyés en fin d'exécution ; seul `state.json` est
conservé dans le répertoire de travail.

## 3. OVHcloud Object Storage S3

Paramètres attendus, fournis par l'environnement :

| Paramètre | Valeur attendue |
|---|---|
| Fournisseur | OVHcloud Object Storage S3 |
| Région | `gra` |
| Point de terminaison | `https://s3.gra.io.cloud.ovh.net` |
| Bucket | `c2me-rh-backups` |
| Classe | Standard |
| Accès | bucket privé, aucun accès public |
| Versioning | activé ; l'absence de versioning fait échouer la sauvegarde et la vérification |
| Identifiants | uniquement via l'environnement, jamais dans le dépôt |

Le code ne crée pas le bucket, ne modifie pas sa politique et ne configure
aucune règle de cycle de vie ou purge. Les objets sont écrits sans ACL
publique ; les clés sont organisées sous :

- `backups/<environnement>/<AAAA>/<MM>/<backup_id>/archive.c2me` : archive chiffrée ;
- `backups/<environnement>/<AAAA>/<MM>/<backup_id>/receipt.json` : reçu signé ;
- `indexes/<environnement>/backups.json` : index signé.

Une seule dépendance directe Composer a été ajoutée :
`league/flysystem-aws-s3-v3`, qui apporte le SDK AWS compatible S3 (dont
`Aws\S3\S3Client` et `Aws\S3\MultipartUploader`) utilisé directement par
`S3BackupStorage` pour les opérations versionnées. Aucune autre dépendance
directe n'a été ajoutée. Le service n'utilise pas de disque Laravel
`Storage::disk()` dédié : les anciens paramètres inutilisés
`AUDIT_BACKUP_DISK` et `AUDIT_BACKUP_URL` ont été supprimés, et le disque
`audit_backups` de `config/filesystems.php` a été retiré. Le disque `s3`
générique du projet reste disponible pour ses usages habituels.

## 4. Configuration

Toutes les valeurs sensibles sont vides dans `.env.example` et ne doivent
jamais être copiées dans un ticket, un log, la documentation ou le dépôt.
Configurer dans le fichier d'environnement du serveur (hors dépôt) :

| Variable | Rôle |
|---|---|
| `AUDIT_BACKUP_BUCKET` | Bucket S3 privé (`c2me-rh-backups`) |
| `AUDIT_BACKUP_REGION` | Région (`gra`) |
| `AUDIT_BACKUP_ENDPOINT` | Endpoint HTTPS OVHcloud |
| `AUDIT_BACKUP_USE_PATH_STYLE_ENDPOINT` | Style d'URL S3 (`false` par défaut) |
| `AUDIT_BACKUP_ACCESS_KEY_ID` / `AUDIT_BACKUP_SECRET_ACCESS_KEY` | Identifiants S3 dédiés, en secours `AWS_*` si absents |
| `AUDIT_BACKUP_WORKING_DIR` | Répertoire de travail privé absolu ; par défaut `storage/app/private/backup-work` |
| `AUDIT_BACKUP_MIN_FREE_BYTES` | Espace libre minimal avant de commencer (256 Mio par défaut) |
| `AUDIT_BACKUP_FRAME_SIZE` | Taille des frames, au maximum 67108864 octets (64 Mio) ; une valeur plus faible réduit la mémoire consommée pendant le chiffrement |
| `AUDIT_BACKUP_MAX_PLAINTEXT_BYTES` | Plafond de données en clair, au maximum 1099511627776 octets (1 Tio) |
| `AUDIT_BACKUP_PATHS` | Liste blanche de fichiers/dossiers métier relative à la racine, séparée par des virgules ; **obligatoire et non vide** |
| `AUDIT_BACKUP_KEY_ID` | Identifiant de la clé maîtresse active (`v1` par défaut) |
| `AUDIT_BACKUP_MASTER_KEY` | Clé maîtresse active en base64 (32 octets) |
| `AUDIT_BACKUP_MASTER_KEYS` | Carte JSON optionnelle d'anciennes clés pour vérifier/restaurer les sauvegardes antérieures |
| `AUDIT_BACKUP_SIGNING_KEY_ID` | Identifiant de la clé de signature Ed25519 active |
| `AUDIT_BACKUP_SIGNING_PRIVATE_KEY` / `AUDIT_BACKUP_SIGNING_PRIVATE_KEYS` | Clé privée Ed25519 active ou carte JSON pour la rotation |
| `AUDIT_BACKUP_SIGNING_PUBLIC_KEY` / `AUDIT_BACKUP_SIGNING_PUBLIC_KEYS` | Clé publique Ed25519 active ou carte JSON pour la vérification |
| `AUDIT_BACKUP_WORKER_PAUSE_COMMANDS` | Liste JSON optionnelle de commandes de pause des workers, exécutée après activation de la maintenance |
| `AUDIT_BACKUP_WORKER_STOP_CHECK_COMMANDS` | Liste JSON optionnelle de commandes de vérification d'arrêt/drainage des workers, exécutée après la pause ; tout échec annule la capture |
| `AUDIT_BACKUP_WORKER_RESUME_COMMANDS` | Liste JSON optionnelle de commandes de reprise des workers, exécutée après désactivation de la maintenance |
| `AUDIT_BACKUP_WORKER_RESUME_CHECK_COMMANDS` | Liste JSON optionnelle de commandes de vérification de reprise des workers |
| `AUDIT_BACKUP_DUMP_BINARY` / `AUDIT_BACKUP_RESTORE_BINARY` | Chemins explicites optionnels vers `mysqldump`/`mariadb-dump` et `mysql`/`mariadb` |
| `AUDIT_RESTORE_DB_CONNECTION` | Nom de la connexion Laravel autorisée pour la restauration (`audit_restore` par défaut) ; doit correspondre à une connexion déjà déclarée dans `config/database.php` |
| `AUDIT_RESTORE_FILES_DIR` | Racine par défaut des fichiers restaurés (`storage/app/private/restore` par défaut) |

**Connexion et base de restauration** : `audit_restore` est le **nom de la
connexion Laravel** ; `rh_c2me_restore` est le **nom de la base de données par
défaut** de cette connexion. La connexion `audit_restore` est déclarée dans
`config/database.php` et lit `AUDIT_RESTORE_DB_DRIVER`,
`AUDIT_RESTORE_DB_HOST`, `AUDIT_RESTORE_DB_PORT`,
`AUDIT_RESTORE_DB_DATABASE`, `AUDIT_RESTORE_DB_USERNAME` et
`AUDIT_RESTORE_DB_PASSWORD`.

La restauration utilise **exclusivement** la connexion désignée par
`audit.backup.restore_connection` (`AUDIT_RESTORE_DB_CONNECTION`). Aucune
connexion dynamique n'est créée depuis une variable d'environnement : si cette
variable désigne un nom qui n'existe pas déjà dans `config/database.php`,
l'opération échoue. L'option CLI `--connection` est conservée uniquement pour
vérification explicite : toute valeur différente de la connexion configurée est
refusée avec le code `2` ; le service et `NativeDatabaseRestorer` refusent
également toute autre connexion, y compris une connexion vide non par défaut.

La cible doit être une base **isolée et vide**. La restauration refuse la
connexion applicative par défaut, une configuration de connexion avec `url` non
vide, une cible correspondant à la base de production (même nom de base sur le
même hôte/port/socket, y compris les alias de boucle locale `localhost`,
`127.0.0.1`, `::1`), les hôtes symboliques distincts non vérifiables pour une
même base, les configurations de socket ambiguës et toute base contenant déjà
des tables.

### 4.1 Conservation indépendante des clés et restauration sur serveur vierge

Les clés doivent être générées hors dépôt. Exemple de génération locale (les
valeurs affichées ne doivent jamais être committées) :

```bash
php -r '$k = random_bytes(32); echo "master=", base64_encode($k), PHP_EOL;'
php -r '$p = sodium_crypto_sign_keypair(); $s = substr($p, 0, 64); $pub = sodium_crypto_sign_publickey_from_secretkey($s); echo "private=", base64_encode($s), PHP_EOL, "public=", base64_encode($pub), PHP_EOL;'
```

**Procédure opérationnelle à organiser hors dépôt (aucun fournisseur de
coffre-fort n'est choisi par ce ticket) :**

1. **Éléments à conserver pour chaque génération de clé** :
   - pour le chiffrement : chaque clé maîtresse (`AUDIT_BACKUP_MASTER_KEY` ou
     entrée de `AUDIT_BACKUP_MASTER_KEYS`) avec son identifiant `key_id`
     (`AUDIT_BACKUP_KEY_ID` / clé de la carte JSON) ;
   - pour la signature : la clé privée Ed25519 active de chaque génération
     (`AUDIT_BACKUP_SIGNING_PRIVATE_KEY` / `AUDIT_BACKUP_SIGNING_PRIVATE_KEYS`)
     avec son `key_id`, et **toutes** les clés publiques Ed25519 de toutes les
     générations (`AUDIT_BACKUP_SIGNING_PUBLIC_KEY` /
     `AUDIT_BACKUP_SIGNING_PUBLIC_KEYS`).
2. **Différence entre signature et restauration** :
   - la création d'une nouvelle sauvegarde exige la clé privée de signature
     active et la clé maîtresse active ;
   - la vérification et la restauration d'une sauvegarde existante exigent la
     clé maîtresse correspondant au `key_id` de chiffrement de la sauvegarde et
     la clé publique de signature correspondant au `key_id` du reçu et de
     l'index. **La clé privée de signature n'est pas nécessaire sur le serveur
     de restauration** ; les clés publiques suffisent pour vérifier l'index et
     les reçus avant déchiffrement.
3. **Conservation indépendante** : ces éléments doivent être conservés dans un
   coffre-fort ou support de secours **indépendant du serveur de production**
   (emplacement, contrôle d'accès et procédure de secours restant à organiser
   et valider par l'entreprise, sans fournisseur imposé par le dépôt). **Le
   fichier `.env` du serveur de production n'est qu'une injection de
   configuration locale et ne constitue pas une sauvegarde indépendante** :
   la perte du serveur ne doit pas entraîner la perte des seules copies des
   clés.
4. **Interdictions** : ne jamais placer les clés privées ou maîtresses dans le
   bucket de sauvegarde, les archives, les reçus, l'index ou les journaux.
5. **Restauration sur un serveur vierge** : disposer de la configuration
   Laravel et de la connexion `audit_restore` vers une base vide isolée, de
   `APP_ENV` identique à l'environnement de la sauvegarde, d'un répertoire de
   travail et d'un répertoire de fichiers canoniques sans composant
   symbolique, des clés maîtresses de toutes les générations utilisées et des
   clés publiques de signature correspondantes ; restaurer ensuite ces valeurs
   uniquement dans l'environnement d'exécution protégé, sans les journaliser.
   Vérifier aussi que `AUDIT_BACKUP_MAX_PLAINTEXT_BYTES` permet de lire les
   anciennes sauvegardes.
6. **Vérification périodique** : un administrateur autorisé doit vérifier
   périodiquement que le coffre-fort contient bien chaque `key_id` référencé par
   les sauvegardes et que `php artisan audit:backup-verify <backup_id>` réussit
   avec les clés restaurées depuis ce coffre-fort, sans dépendre du serveur de
   production. Toute rotation doit être précédée de la conservation de
   l'ancienne clé maîtresse et de l'ancienne clé publique correspondante.

La clé privée active ne doit pas être placée dans les journaux.

Prérequis serveur pour le dump/import natif : extensions PHP `openssl`,
`sodium`, `zip`, `pdo_mysql` ; binaires MySQL/MariaDB (`mysqldump`/`mysql` ou
`mariadb-dump`/`mariadb`) ; compte de dump disposant des droits de lecture et
des privilèges nécessaires aux routines/événements/déclencheurs ; compte de
restauration isolé disposant des droits de création/insertion sur la base
vide cible. Le fichier d'options SQL temporaire est créé avec des permissions
restrictives puis supprimé.

## 5. Commandes Artisan

Les commandes sont exécutées localement par Artisan, sans endpoint HTTP
supplémentaire. Elles n'écrivent pas dans `activity_log`.

| Commande | Rôle | Options | Codes de sortie |
|---|---|---|---|
| `php artisan audit:backup` | Sauvegarde complète chiffrée, téléversée, vérifiée et signée | `--json` | `0` succès, `1` échec de sauvegarde |
| `php artisan audit:backup-list` | Liste l'index signé si publié, ou signale explicitement son absence | `--json` | `0` succès (y compris aucun index publié), `1` échec de lecture/vérification, `2` erreur d'exécution/sérialisation |
| `php artisan audit:backup-verify <backup>` | Vérifie index, reçu, objet distant, déchiffrement, archive et manifeste ; nettoie ses fichiers temporaires | `--json` | `0` succès, `1` échec de vérification, `2` argument invalide |
| `php artisan audit:restore <backup>` | Restaure dans une base et un répertoire isolés | `--connection=`, `--files-dir=`, `--force`, `--json` | `0` succès, `1` échec/refus/annulation, `2` argument invalide ou connexion non autorisée |

La sortie `--json` n'écrit que du JSON sur la sortie standard. Les messages
d'erreur sont assainis et ne contiennent jamais les clés, mots de passe ou
contenus métier. Les échecs déclenchent les incidents Audit existants :

- `audit_backup_failed` (critique, action `audit.backup`) ;
- `audit_backup_verification_failed` (critique, actions
  `audit.backup.verify` ou `audit.backup.list`) ;
- `audit_backup_restore_failed` (critique, action `audit.restore`).

Ces incidents passent par `AuditIncidentReporter`, la déduplication, SMTP et
le canal Filament complémentaire existants. Aucun nouvel historique persistant
n'est créé.

### Index absent

`audit:backup-list` distingue trois cas :

- **aucun index publié** (`indexes/<environnement>/backups.json` absent) :
  sortie humaine « Aucun index de sauvegardes publié pour cet environnement. » ;
  en JSON, `status: success`, `index_status: absent`,
  `index_published: false`, `updated_at_utc: null`, `backups: []` ;
- **index existant et vérifié** : `index_status: published`,
  `index_published: true`, `updated_at_utc` issu de l'index signé et liste des
  sauvegardes ;
- **erreur de lecture ou de vérification** de l'index : code de sortie `1`,
  sortie JSON d'erreur (ou message d'erreur en mode humain) et incident
  `audit_backup_verification_failed`. Aucun horodatage synthétique n'est
  produit en l'absence d'index.

### Vérification

```bash
php artisan audit:backup-list
php artisan audit:backup-verify <backup_id>
```

La vérification `audit:backup-verify` est complète : signature de l'index,
signature et empreinte du reçu, version de l'objet S3, empreinte distante,
téléchargement, déchiffrement AES-256-GCM, vérification de l'archive et du
manifeste, cohérence de la base et des fichiers. Elle ne modifie ni ne
supprime aucun objet distant.

### Restauration isolée

1. Créer manuellement une base vide isolée (par exemple `rh_c2me_restore`) et
   vérifier que la connexion déjà déclarée `audit_restore` dans
   `config/database.php` pointe vers cette base via ses variables
   `AUDIT_RESTORE_DB_*`. Ne jamais pointer vers la base de production. Si
   `AUDIT_RESTORE_DB_CONNECTION` est modifié, il doit correspondre à une
   connexion existante déclarée dans `config/database.php` ; aucune connexion
   n'est créée dynamiquement.
2. Choisir un répertoire de fichiers vide et isolé, ou laisser le répertoire
   par défaut `storage/app/private/restore/<backup_id>/files`. Le chemin cible
   est canonicalisé : les composants symboliques (liens symboliques ou
   jonctions), les chemins relatifs, UNC, ambigus, avec `.`/`..` ou séparateurs
   répétés sont refusés, de même que les chemins applicatifs, les chemins
   métier en liste blanche, leur arborescence parente, le répertoire de travail
   et un répertoire non vide. En déploiement avec liens `current` ou `storage`,
   configurer `AUDIT_RESTORE_FILES_DIR` vers un chemin canonique dédié hors de
   la chaîne symbolique.
3. Vérifier d'abord la sauvegarde :
   ```bash
   php artisan audit:backup-verify <backup_id>
   ```
4. Lancer la restauration manuelle, avec confirmation interactive par défaut :
   ```bash
   php artisan audit:restore <backup_id> --connection=audit_restore --files-dir=/chemin/isolé/vide
   ```
   En contexte non interactif, ajouter explicitement `--force`.
5. Contrôler la base et les fichiers restaurés dans leur environnement isolé.
   Toute copie ultérieure vers un autre environnement reste une opération
   manuelle hors de cette commande.

La restauration n'est jamais planifiée automatiquement. En cas d'échec après
le début de l'import, la base isolée ou le répertoire isolé peut contenir un
résultat partiel : recréer une cible isolée vide avant une nouvelle tentative.
La commande ne supprime jamais de données distantes.

### 5.1 Cohérence SQL/fichiers et prérequis d'exploitation

**Garanties du code :**

- le dump SQL est un snapshot InnoDB cohérent de la base et `activity_log`
  (`--single-transaction`), après contrôle que toutes les tables de base sont
  InnoDB et que `activity_log` existe ;
- le mode maintenance est activé **avant** l'exécution des commandes de pause
  des workers ; la désactivation du mode maintenance est tentée **avant**
  l'exécution des commandes de reprise ;
- les commandes de pause, de vérification d'arrêt, de reprise et de
  vérification de reprise sont distinctes et optionnelles
  (`AUDIT_BACKUP_WORKER_*_COMMANDS`, listes JSON) ;
- tout échec de pause, de vérification d'arrêt ou de reprise interrompt la
  capture ; en cas d'échec de reprise, le chiffrement et le téléversement ne
  démarrent pas et l'état reste non `COMPLETED` ;
- la désactivation du mode maintenance est tentée même si la configuration des
  commandes de reprise est invalide ; les erreurs secondaires de reprise sont
  conservées dans l'état et les journaux sans masquer l'erreur initiale ;
- la vérification de l'archive détecte les modifications de fichiers entre la
  collecte et la création de l'archive.

**Ce que le code ne peut pas garantir seul :**

- le mode maintenance Laravel bloque les nouvelles requêtes HTTP via le
  middleware, mais **n'arrête ni ne draine les requêtes HTTP déjà en cours** ;
- le scheduler Laravel (`schedule:run`) et les écrivains externes (autre
  instance, client SQL, tâche cron, intégration) ne sont pas suspendus par le
  mode maintenance ;
- les commandes configurées sont déclaratives : un code de sortie nul ne
  prouve pas l'état réel des workers. Le code ne prétend pas vérifier les
  processus ;
- le snapshot SQL et la collecte des fichiers sont séparés dans le temps : une
  écriture concurrente entre les deux peut produire une base et des fichiers
  non alignés.

Chaque exécution expose ces limites dans un champ `coherence_limits` (résultat
JSON, état local et journal technique) et les affiche en mode humain.

**Prérequis opérationnels à valider sur Ubuntu/MySQL ou MariaDB (hors dépôt et
non fournis par le code) :**

1. drainage des requêtes HTTP en cours avant capture (ou fenêtre de
   maintenance avec arrêt contrôlé du trafic) ;
2. suspension du scheduler et absence de tâches planifiées concurrentes ;
3. arrêt et drainage effectif des workers configurés, avec commandes de
   vérification d'arrêt fiables définies par l'exploitation ;
4. absence d'écrivains externes ou arrêt contrôlé de ceux-ci ;
5. reprise et vérification des services après sauvegarde ;
6. test réel de bout en bout sur Ubuntu avec MySQL 8.4 ou MariaDB.

Les commandes système propres à la production ne sont jamais inventées par le
dépôt : elles restent à définir et valider par l'exploitation dans les
variables `AUDIT_BACKUP_WORKER_*_COMMANDS`.

## 6. Installation systemd

Des modèles sont fournis dans :

- [`deploy/systemd/c2me-audit-backup.service`](../deploy/systemd/c2me-audit-backup.service) ;
- [`deploy/systemd/c2me-audit-backup.timer`](../deploy/systemd/c2me-audit-backup.timer).

Le service utilise le chemin staging documenté
`/www/wwwroot/rh-staging.c2me.fr/current` comme modèle, ainsi que les
ressources partagées documentées `shared/storage` et `shared/backups`. **Aucun
chemin de production n'est documenté ni supposé par le dépôt** : avant toute
activation en production, remplacer dans le service le `WorkingDirectory`,
l'`ExecStart`, le binaire PHP, `ReadWritePaths`, `Documentation` et
`ConditionPathExists` par les chemins réellement validés de la release et du
stockage partagé ; vérifier également les dépendances `After=` et le
`TimeoutStartSec=6h` selon l'hôte et le volume des sauvegardes. Si `AUDIT_BACKUP_WORKING_DIR`
pointe vers `shared/backups`, conserver ce chemin dans `ReadWritePaths` et
s'assurer que l'utilisateur `www` y dispose des permissions nécessaires. Le
timer déclenche le service une fois par jour (`02:30`, heure locale du
serveur, avec décalage aléatoire et rattrapage `Persistent=true`).

Procédure d'installation, après validation et sur l'hôte autorisé :

```bash
sudo install -m 0644 deploy/systemd/c2me-audit-backup.service /etc/systemd/system/
sudo install -m 0644 deploy/systemd/c2me-audit-backup.timer /etc/systemd/system/
sudo systemctl daemon-reload
sudo systemctl enable --now c2me-audit-backup.timer
sudo systemctl list-timers c2me-audit-backup.timer
sudo systemctl start c2me-audit-backup.service
sudo journalctl -u c2me-audit-backup.service -n 100 --no-pager
```

Le service s'exécute sous l'utilisateur `www` avec `UMask=0077`. Vérifier que
le répertoire de travail de sauvegarde et la configuration de restauration
isolée sont accessibles en écriture par cet utilisateur. Les unités systemd ne
suspendent ni le scheduler, ni les requêtes HTTP en cours, ni les workers : ces
prérequis restent de la responsabilité de l'exploitation via les commandes
`AUDIT_BACKUP_WORKER_*_COMMANDS` et la fenêtre de maintenance. Ne pas activer
de timer de restauration et ne pas configurer de purge automatique dans le
bucket ou sur le serveur.

## 7. Vérifications automatisées et limites

Les tests couvrent : chiffrement AES-256-GCM/HKDF, rejets de clé incorrecte,
d'altération, de troncature et de dépassement de capacités ; signatures
Ed25519 et rotation de clés ; machine à états ; archive, manifeste, liste
blanche et exclusions ; flux complet avec stockage S3 simulé et vérification
de l'ordre de publication ; échecs S3, de dump et d'index ; vérification
complète et nettoyage temporaire ; refus de cibles de restauration non
isolées, symboliques ou non vides, refus de toute connexion autre que celle
autorisée ; restauration isolée et absence d'écriture dans `activity_log` ;
ordre maintenance/workers et rollback, limites de cohérence, erreurs de
configuration et de reprise ; index absent/publié/erroné ; codes de sortie ;
commandes JSON/humaines, confirmations et alertes ; client S3 avec réponses
AWS simulées ; outils natifs et échappement du fichier d'options MySQL.

Limites non levées dans cet environnement : intégration réelle OVHcloud
(bucket, versioning, upload/multipart, téléchargement), exécution réelle
`mysqldump`/`mysql` sur MySQL 8.4 ou MariaDB, installation systemd réelle,
validation de staging/production, drainage réel des requêtes/workers/scheduler,
et organisation/validation par l'entreprise d'un coffre-fort externe
indépendant pour les clés. Aucun secret réel, aucune migration et aucune base
locale n'ont été modifiés pour ces tests.
