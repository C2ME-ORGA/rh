# Stockage documentaire — audit et contrat public (RC-247 LOT 1)

> **Périmètre RC-247 — LOT 1** : audit technique approfondi, choix d'architecture et fondation du contrat public du service transverse `App\Shared\Storage`. Le moteur de stockage, la persistance SQL, les migrations, les autorisations métier, les contrôles de sécurité effectifs, l'antivirus, les écrans, la suppression physique et la purge ne sont pas implémentés dans ce lot. L'unique implémentation enregistrée est fail-closed (`UnavailableStorageService`) : le contrat est injectable, mais aucune opération réelle n'est exécutée.

## 1. Objet et résultat du lot

Le LOT 1 met à disposition un contrat public unique, injectable et indépendant des détails Laravel/Filesystem : `App\Shared\Storage\Contracts\StorageService`.

Il expose les besoins fonctionnels validés sans imposer prématurément une implémentation :

- déposer un fichier (`store`) ;
- consulter les métadonnées d'un document (`metadata`) ;
- lire ou télécharger une version documentaire (`read`) ;
- effectuer une suppression logique de document (`delete`) ;
- remplacer un document actif en conservant les versions précédentes (`replace`) ;
- consulter les versions d'un document (`versions`) ;
- contrôler l'intégrité d'un fichier (`verifyIntegrity`) ;
- connaître l'état du contrôle de sécurité d'une version (`securityStatus`).

Le versionnement est représenté dès maintenant dans les DTO (`DocumentVersionData`, `DocumentVersionsData`, `DocumentMetadataData`, `ReplaceDocumentData`) et dans la sémantique des opérations `replace()` et `versions()`. La suppression logique est représentée par `DocumentStatus` et `DocumentMetadataData::$deletedAt`. Aucun modèle Eloquent, aucune migration et aucune table ne sont créés dans ce lot.

Le contrat public et ses DTO, enums et exceptions ne dépendent ni d'Eloquent, ni des objets de driver Laravel/Flysystem, ni du domaine `Documents`, ni d'un autre service partagé.

## 2. Audit technique approfondi de l'existant

### 2.1 Disques et configuration Laravel

`config/filesystems.php` définit trois disques et aucun autre disque dédié aux documents :

| Disque | Driver / racine | Options observées | Usage et contrainte |
|---|---|---|---|
| `local` (défaut) | `local` — `storage/app/private` | `serve=true`, `throw=false`, `report=false` | Stockage privé par défaut, prévu pour les futurs documents RH confidentiels |
| `public` | `local` — `storage/app/public` | `url=APP_URL/storage`, `visibility=public`, `throw=false`, `report=false` | Exposé via `/storage` ; interdit pour les documents privés |
| `s3` | `s3` — variables `AWS_*` | `throw=false`, `report=false` | Disponible techniquement, non retenu pour RC-247 LOT 1 |

Constats complémentaires :

- `FILESYSTEM_DISK` vaut `local` par défaut ; le disque `local` pointe vers `storage/app/private`.
- Le lien symbolique `public/storage` vers `storage/app/public` est déclaré dans `links`.
- Les trois disques utilisent `throw=false` et `report=false` : une opération filesystem peut retourner `false` ou `null` sans lever d'exception ni déclencher de reporting automatique. Toute implémentation future devra contrôler systématiquement les retours et lever une exception contractuelle.
- `local` est configuré avec `serve=true` : Laravel peut servir des URLs temporaires signées pour ce disque. Le contrat public n'expose aucune URL ni aucun chemin ; toute décision future d'utiliser ce mécanisme devra être encadrée par un ticket dédié et par les autorisations métier.
- La dépendance Composer `league/flysystem-aws-s3-v3` est présente pour la sauvegarde Audit. Le contrat Storage ne s'appuie pas dessus et n'utilise pas `BackupStorage`.

### 2.2 Domaine `Documents`

- Le domaine existe dans `app/Domains/Documents` avec les répertoires conventionnels `Actions/`, `Models/`, `Policies/`, `Services/` (marqueurs `.gitkeep` uniquement) et `Providers/DocumentsServiceProvider.php`.
- `DocumentsServiceProvider` est vide (`register()` et `boot()` sans contenu) et est découvert automatiquement par `AppServiceProvider`.
- Aucun contrat, DTO, enum, exception, modèle, migration, politique, événement, listener ou composant Filament n'existe dans ce domaine.
- La carte des dépendances inter-domaines autorise `Documents -> Employees` ; les échanges avec les services partagés se font par les namespaces publics `Contracts`, `Data`, `Enums` et `Exceptions` du service concerné.
- Le placeholder Filament `EmployeeDocumentsPlaceholder` affiche uniquement « Fonctionnalité non disponible » ; il ne constitue pas un service documentaire.
- Conclusion : le domaine `Documents` pourra consommer le contrat public `StorageService` sans que `Storage` ne référence jamais `Documents`.

### 2.3 Services transverses et conventions

- **Providers** : les providers des domaines sont découverts par `AppServiceProvider` ; les providers des services partagés sont déclarés explicitement dans `bootstrap/providers.php`.
- **Authorization** : contrat public `AuthorizationService` (`hasPermission`, `authorize`, `hasRole`) et `PermissionRegistrar` (`PermissionDefinition`, `SystemRole`), avec refus par défaut et policies par domaine. Le service ne connaît pas les fichiers : il ne doit pas être modifié ni appelé par `Storage`.
- **Audit** : contrat public `AuditLogger::record(AuditEventData)` et `AuditTransactionManager`, journal `activity_log` immuable. La documentation Audit prévoit que le futur producteur de `sensitive_data.downloaded` n'émette qu'après autorisation et téléchargement effectif. `BackupStorage` et `S3BackupStorage` appartiennent exclusivement au périmètre des sauvegardes Audit et ne sont pas réutilisés.
- **Notifications** : le service partagé le plus récent applique déjà les conventions de fondation : contrat public unique, DTO `final readonly` validés, enums neutres, exceptions finales, provider avec implémentation fail-closed et test d'isolation de l'architecture.
- **DTO** : classes `Data/*Data`, `final readonly`, validation dans le constructeur, sans dépendance Eloquent ni modèle métier ; les erreurs de validation dérivent d'`InvalidArgumentException`.
- **Enums** : enums string backés en minuscules, indépendants des noms techniques Laravel.
- **Exceptions** : classes `final` dérivant d'`InvalidArgumentException` pour les requêtes invalides ou de `RuntimeException` pour les erreurs d'exécution.
- **Tests** : tests unitaires sous `tests/Unit/Shared/<Service>`, tests fonctionnels sous `tests/Feature/Shared/<Service>`, tests d'isolation sous `tests/Feature/Architecture`.

### 2.4 Filesystem et état documentaire existant

- Aucun service `app/Shared/Storage`, aucun modèle documentaire, aucune migration documentaire et aucune API de téléchargement n'existait avant ce lot.
- Les seules manipulations filesystem existantes concernent :
  - la découverte technique (`File::isDirectory`, `File::directories`, `File::files`) ;
  - le backup Audit (`BackupFilesystem`, `S3BackupStorage`) avec des règles privées (`0700`, refus des liens symboliques, nettoyage contrôlé) qui ne constituent pas un contrat documentaire métier.
- `Storage::disk()` n'était pas utilisé pour des documents métier.

### 2.5 Risques et contraintes à prendre en compte

1. **Échecs silencieux `throw=false`** : `put`, `get`, `exists`, `delete`, `filesize`, etc. peuvent retourner `false`/`null`. Toute implémentation devra vérifier les retours, distinguer absence et erreur, et lever `StorageOperationException` sans exposer de chemin physique.
2. **Absence de transaction fichier + SQL** : les opérations filesystem et SQL ne sont pas transactionnelles ensemble. Un remplacement devra écrire le nouveau blob avant de basculer les métadonnées, préserver l'ancienne version et compenser/nettoyer les écritures orphelines en cas d'échec.
3. **Sécurité des chemins** : le nom fourni par l'appelant ne doit jamais devenir un chemin de stockage. Les futures implémentations généreront des clés internes opaques et ne les exposeront jamais dans les DTO, exceptions, logs ou URLs.
4. **Disque public interdit** : aucun document privé ne doit être écrit sur `public` ni servir via `/storage`. Le disque `local` privé est la seule cible de la première version.
5. **`serve=true` sur `local`** : ce réglage autorise des URLs temporaires Laravel ; il constitue un point d'attention à encadrer si une future fonctionnalité de téléchargement l'envisage.
6. **Antivirus non disponible** : aucun scanner n'est installé, exécuté ou simulé. Un statut `clean`, `rejected` ou `error` ne pourra être produit que par un contrôle réel ; par défaut une version est `not_scanned`.
7. **Métadonnées déclaratives** : le nom de fichier et le type MIME sont fournis par l'appelant et ne prouvent pas le contenu réel ; une validation du contenu ou une détection ultérieure relèvera d'un lot dédié.
8. **Taille et mémoire** : le contrat LOT 1 transporte le contenu sous forme de `string` PHP binaire, entièrement chargée en mémoire. Aucune limite de taille n'est fixée dans les DTO, et aucune normalisation textuelle n'est appliquée. Les fichiers volumineux devront faire l'objet d'une évolution ultérieure vers des flux (stream) sans imposer prématurément cette architecture dans le LOT 1.
9. **Concurrence** : le contrat n'impose ni verrou SQL ni contrôle de version attendu ; ces décisions relèveront du moteur de stockage à venir.
10. **Traçabilité** : `Storage` ne décide pas des autorisations et n'écrit pas dans Audit ; le domaine `Documents` orchestrera `Authorization`, `Storage` et `Audit` sans couplage inverse.
11. **Suppression logique et purge** : la suppression normale est logique et conserve fichiers et historique ; une suppression physique distincte, contrôlée et soumise aux règles de conservation métier n'est ni définie ni implémentée dans le LOT 1.

## 3. Architecture retenue et justification

Le service transverse est placé dans `app/Shared/Storage` et organisé ainsi :

```text
app/Shared/Storage/
├── Contracts/
│   └── StorageService.php              # unique point d'entrée public inter-domaines
├── Data/                               # 11 DTO publics final readonly
├── Enums/                              # 4 enums publics
├── Exceptions/                         # 6 exceptions contractuelles finales
├── Providers/
│   └── StorageServiceProvider.php      # enregistre le binding fail-closed
├── Security/
│   └── FileSecurityScanner.php         # port interne futur antivirus, non lié
├── Services/
│   └── UnavailableStorageService.php   # implémentation LOT 1 qui refuse toute opération
└── Support/
    └── ChecksumComparator.php          # comparaison interne en temps constant
```

Justifications :

- **Un seul contrat public** `StorageService` : les domaines ne dépendent ni des implémentations, ni des DTO internes de persistance, ni de Laravel Filesystem. Le port `FileSecurityScanner` est interne (`Security/`) pour ne pas exposer prématurément un second contrat aux domaines.
- **Fail-closed** : `StorageServiceProvider` lie `StorageService` à `UnavailableStorageService`, injectable en singleton, qui lève toujours `StorageUnavailableException`. Le contrat est donc résolvable dès le LOT 1 sans simuler de stockage, d'écriture ou de suppression.
- **Neutralité technologique** : le contrat manipule des UUID opaques, des chaînes, des entiers, des `DateTimeImmutable` et des DTO publics. Il ne retourne ni objet Flysystem/Laravel, ni chemin physique, ni clé interne, ni URL.
- **Versionnement natif modélisé** : un document possède un identifiant stable, des versions numérotées séquentiellement à partir de 1 sans trou, une version courante qui est toujours la dernière version créée et un historique intégralement conservé ; `replace()` crée une nouvelle version sans supprimer les précédentes.
- **Suppression logique** : `delete()` ne fait que basculer l'état technique du document de `active` à `logically_deleted` et enregistrer `deletedAt`. Toutes les versions, métadonnées, empreintes et dates de création sont conservées ; aucun fichier physique n'est supprimé. Aucune opération de purge physique ni de restauration n'est ajoutée dans ce lot.
- **Antivirus abstrait** : `Security\FileSecurityScanner` définit le port `scan(DocumentUploadData): FileSecurityStatusData` sans implémentation ni binding. Le statut par défaut conceptuel est `not_scanned` ; aucun mécanisme ne fabrique de résultat `clean`.
- **Séparation des responsabilités** :
  - `Storage` : état technique du document (actif ou supprimé logiquement), persistance binaire privée à venir, génération d'identifiants opaques, métadonnées techniques, versions, empreintes d'intégrité, état de sécurité ; aucune décision de conservation métier, aucune autorisation, aucune décision de purge et aucune écriture Audit.
  - `Documents` : cycle de vie métier, décision de suppression logique et de demande de purge future, rattachement aux collaborateurs et types documentaires, politiques et permissions via `AuthorizationService`, orchestration de `StorageService`, émission des événements Audit via `AuditLogger`/`AuditTransactionManager`.
  - `Authorization` : décision d'accès par rôles/permissions et policies ; ne connaît pas le stockage.
  - `Audit` : journalisation immuable des opérations métier autorisées et effectives ; ne reçoit ni contenu ni chemin physique.
- **Isolation** : `Storage` ne référence aucun domaine (`App\Domains\*`), aucun autre service partagé, ni `BackupStorage` ; aucun autre service partagé ne référence `Storage`.

## 4. Contrat public `StorageService`

```php
interface StorageService
{
    public function store(DocumentUploadData $document): DocumentMetadataData;
    public function metadata(DocumentIdentifierData $document): DocumentMetadataData;
    public function read(DocumentReferenceData $reference): DocumentContentData;
    public function delete(DocumentIdentifierData $document): void;
    public function replace(ReplaceDocumentData $request): DocumentMetadataData;
    public function versions(DocumentIdentifierData $document): DocumentVersionsData;
    public function verifyIntegrity(DocumentReferenceData $reference): IntegrityCheckData;
    public function securityStatus(DocumentReferenceData $reference): FileSecurityStatusData;
}
```

### 4.1 Sémantique des opérations

| Méthode | Comportement attendu | Version ciblée |
|---|---|---|
| `store` | Crée un document actif et sa version 1 dans le stockage privé | Version 1 |
| `metadata` | Retourne les métadonnées techniques du document, y compris son état et sa date de suppression logique éventuelle | Courante |
| `read` | Retourne la version demandée et son contenu binaire ; refuse un document supprimé logiquement | `versionNumber` si fourni, sinon courante |
| `delete` | Effectue une **suppression logique** : passe le document à `logically_deleted`, enregistre `deletedAt`, conserve toutes les versions, métadonnées, empreintes et dates de création, ne supprime aucun fichier physique | Toutes (conservées) |
| `replace` | Ajoute une nouvelle version à un document actif et met à jour la version courante sans supprimer l'historique ; refuse un document supprimé logiquement | Nouvelle version |
| `versions` | Retourne les versions conservées, ordonnées par numéro croissant et consécutif à partir de 1, y compris pour un document supprimé logiquement (consultation technique d'historique sans contenu) | Toutes |
| `verifyIntegrity` | Compare le contenu stocké à l'empreinte de référence et retourne le résultat ; consultation technique sans exposition de contenu | `versionNumber` si fourni, sinon courante |
| `securityStatus` | Retourne l'état du contrôle de sécurité de la version ; consultation technique sans exposition de contenu | `versionNumber` si fourni, sinon courante |

Aucune méthode ne prend ni ne retourne de chemin physique, de nom de disque, de clé de stockage interne, d'URL ou d'objet Laravel/Flysystem. Les identifiants `documentId` et `versionId` sont des UUID opaques ; le numéro de version est un entier positif.

### 4.2 Suppression logique et consultation d'un document supprimé

La suppression normale est une suppression logique (`DocumentStatus::LogicallyDeleted`). `delete(DocumentIdentifierData $document): void` conserve son identité et sa signature ; sa sémantique est explicitement logique :

- le document passe de `active` à `logically_deleted` avec `deletedAt` renseigné et `updatedAt` mis à jour ;
- toutes les versions sont conservées avec leurs métadonnées, empreintes, tailles, statuts de sécurité et dates de création ;
- aucun fichier physique n'est supprimé et aucune suppression physique n'est réalisée ;
- un document déjà supprimé logiquement reste inchangé (suppression logique idempotente, `deletedAt` d'origine conservé) ;
- un document inexistant lève `DocumentNotFoundException`.

**Ambiguïté de consultation et décision retenue** : le contrat ne comporte qu'une méthode de métadonnées et une méthode de lecture par référence ; il n'existe pas de paramètre « inclure les supprimés » ni de vue administrative distincte. Refuser `metadata()` sur un document supprimé rendrait impossible l'identification de l'état de suppression et de sa date dans le contrat public, alors que les métadonnées doivent être conservées. À l'inverse, autoriser `read()` exposerait le contenu d'un document que la suppression logique doit rendre inaccessible dans les consultations ordinaires.

Décision contractuelle explicite :

| Opération | Document actif | Document supprimé logiquement |
|---|---|---|
| `metadata` | Autorisée | Autorisée — retourne `status = logically_deleted` et `deletedAt` (consultation technique d'état) |
| `versions` | Autorisée | Autorisée — historique technique conservé, ordonné, sans contenu |
| `verifyIntegrity` | Autorisée | Autorisée — contrôle technique d'intégrité, sans exposition de contenu |
| `securityStatus` | Autorisée | Autorisée — état technique de sécurité, sans exposition de contenu |
| `read` | Autorisée | **Refusée** avec `DocumentDeletedException` |
| `replace` | Autorisée | **Refusée** avec `DocumentDeletedException` (aucune restauration implicite) |
| `delete` | Effectue la suppression logique | Idempotente, état inchangé |
| `store` | Crée un nouveau document | Sans objet |

Le domaine `Documents` reste responsable de ses consultations métier ordinaires : il filtre les documents `logically_deleted` hors des listes et accès fonctionnels normaux, applique les autorisations et décide des règles de conservation. Aucune restauration n'est ajoutée au contrat tant qu'un besoin métier validé ne l'exige pas.

### 4.3 Suppression physique et purge

La suppression physique est une opération distincte de `delete()`. Elle n'est pas exposée dans `StorageService` au LOT 1. Les règles métier de conservation, les autorisations et les décisions de purge appartiennent au domaine `Documents` et à un futur lot dédié ; `Storage` n'a pas à décider quand un fichier physique peut être détruit.

### 4.4 Invariants du versionnement et ordre de restitution

- Toutes les versions sont conservées ; aucune version n'est supprimée par `replace()` ou par la suppression logique.
- Les numéros de version sont des entiers strictement positifs, séquentiels et consécutifs à partir de 1, sans trou ni doublon : `1, 2, …, N`.
- Le nombre de versions `versionCount` est strictement positif et correspond à l'historique complet représenté ; la version courante est toujours la dernière version créée, donc `currentVersion->versionNumber === versionCount`.
- La version courante appartient au document décrit (`currentVersion->documentId === documentId`).
- L'ordre de restitution de `versions()` est contractuel et déterministe : **numéro de version croissant**. Les implémentations futures ne doivent pas dépendre de l'ordre accidentel d'une requête SQL et doivent garantir cet ordre.
- Un document supprimé logiquement conserve ses métadonnées, sa dernière version courante et l'intégralité de son historique.

### 4.5 Intégrité et empreintes

- `FileChecksumData` valide une empreinte SHA-256 hexadécimale minuscule de 64 caractères ; SHA-256 est le seul algorithme pris en charge dans ce lot.
- `IntegrityCheckData` exige que les deux empreintes comparées utilisent le même algorithme. La comparaison des identifiants d'algorithme et des empreintes est effectuée avec `hash_equals()` en temps constant via `Support\ChecksumComparator`.
- Le statut `valid` ou `mismatch` doit strictement correspondre au résultat de la comparaison des empreintes ; toute incohérence lève `InvalidStorageRequestException`.
- Un contrôle d'intégrité ne modifie jamais le document ni ses versions.

## 5. DTO, enums et exceptions publics

### 5.1 DTO (`App\Shared\Storage\Data`)

Tous les DTO sont `final readonly`, suffixés `Data`, sans dépendance Laravel/Eloquent et valident leurs invariants dans le constructeur (`InvalidStorageRequestException`).

| DTO | Propriétés | Règles de validation principales |
|---|---|---|
| `DocumentUploadData` | `fileName`, `mimeType`, `contents` | Nom UTF-8 non vide, sans espaces en début/fin, 255 caractères max, différent de `.`/`..`, sans `/`, `\` ni caractère de contrôle ; MIME minuscule `type/sous-type` sans paramètre, 127 caractères max ; contenu binaire non vide, accepté tel quel sans traitement textuel |
| `DocumentIdentifierData` | `documentId` | UUID valide |
| `DocumentReferenceData` | `documentId`, `versionNumber` optionnel | UUID valide ; numéro de version positif si fourni ; `null` cible la version courante |
| `ReplaceDocumentData` | `document`, `newVersion` | Identifiant et contenu candidat validés par composition |
| `FileChecksumData` | `algorithm`, `hash` | SHA-256 hexadécimal minuscule de 64 caractères |
| `FileSecurityStatusData` | `status`, `checkedAt` optionnel | `not_scanned`/`pending` sans date ; `clean`/`rejected`/`error` avec date de contrôle obligatoire |
| `DocumentVersionData` | `versionId`, `documentId`, `versionNumber`, `fileName`, `mimeType`, `sizeBytes`, `checksum`, `securityStatus`, `createdAt` | UUID valides, version positive, nom/MIME valides, taille strictement positive |
| `DocumentMetadataData` | `documentId`, `versionCount`, `currentVersion`, `createdAt`, `updatedAt`, `status`, `deletedAt` | UUID valide ; `versionCount >= 1` ; version courante du même document et `versionNumber === versionCount` ; dates cohérentes (`createdAt <= currentVersion.createdAt <= updatedAt`, `createdAt <= updatedAt`) ; `active` ⇒ `deletedAt = null` ; `logically_deleted` ⇒ `deletedAt` obligatoire avec `createdAt <= currentVersion.createdAt <= deletedAt <= updatedAt` ; méthode `isDeleted()` |
| `DocumentVersionsData` | `documentId`, `versions` (liste non vide) | UUID valide ; liste non vide ordonnée par numéro croissant et consécutif à partir de 1 ; versions du même document ; identifiants et numéros uniques ; aucun trou ; ordre incorrect refusé |
| `DocumentContentData` | `version`, `contents` | Contenu binaire non vide, taille et empreinte SHA-256 conformes aux métadonnées de la version ; aucun traitement textuel |
| `IntegrityCheckData` | `documentId`, `versionNumber`, `expectedChecksum`, `actualChecksum`, `status`, `checkedAt` | UUID et version valides ; algorithmes identiques ; statut cohérent avec la comparaison en temps constant des empreintes |

### 5.2 Enums (`App\Shared\Storage\Enums`)

- `ChecksumAlgorithm` : `sha256` (longueur hexadécimale 64).
- `DocumentStatus` : `active`, `logically_deleted`.
- `FileSecurityStatus` : `not_scanned`, `pending`, `clean`, `rejected`, `error`.
- `IntegrityStatus` : `valid`, `mismatch`.

### 5.3 Exceptions (`App\Shared\Storage\Exceptions`)

| Exception | Base | Usage |
|---|---|---|
| `InvalidStorageRequestException` | `InvalidArgumentException` | Validation des DTO et requêtes invalides |
| `DocumentNotFoundException` | `RuntimeException` | Document inexistant |
| `DocumentVersionNotFoundException` | `RuntimeException` | Version inexistante pour un document |
| `DocumentDeletedException` | `RuntimeException` | Document supprimé logiquement, pour les opérations refusées (`read`, `replace`) |
| `StorageOperationException` | `RuntimeException` | Échec technique filesystem, y compris retour `false`/`null` avec `throw=false` ; ne doit pas exposer de chemin interne |
| `StorageUnavailableException` | `RuntimeException` | Service indisponible ou non encore implémenté (implémentation fail-closed du LOT 1) |

## 6. Contenu binaire, limites mémoire et évolution future

- Les contenus (`DocumentUploadData::$contents`, `DocumentContentData::$contents`) sont des chaînes PHP binaires : elles acceptent l'octet nul, les octets non UTF-8, les retours ligne et tout autre octet sans normalisation, encodage, `trim()` ni validation textuelle.
- Les empreintes et tailles sont calculées sur les octets exacts (`strlen`, `hash('sha256', ...)`).
- **Limite mémoire explicite** : le contenu complet est chargé en mémoire PHP (chaîne). Le contrat LOT 1 ne définit pas de taille maximale au niveau DTO et n'adapte pas la mémoire aux fichiers volumineux ; un fichier plus grand que la mémoire disponible ne pourra pas être traité par cette représentation. Les futures implémentations devront plafonner les tailles au niveau des couches d'entrée ou faire évoluer le contrat vers des flux (`stream`/ressources temporaires) dans un ticket dédié, sans introduire de streaming ni de moteur dans ce lot.

## 7. Abstractions et bindings du LOT 1

- `StorageServiceProvider` enregistre `StorageService` en singleton vers `UnavailableStorageService`.
- `UnavailableStorageService` implémente toutes les méthodes du contrat et lève systématiquement `StorageUnavailableException` avec un message générique ; aucune écriture, lecture, suppression logique, suppression physique ou simulation de fichier n'est effectuée.
- `Security\FileSecurityScanner` est un port interne d'intégration antivirus future ; il n'a volontairement ni implémentation ni binding dans le LOT 1. Aucun statut de sécurité effectif n'est simulé.
- `Support\ChecksumComparator` est un utilitaire interne de comparaison d'empreintes et d'algorithmes en temps constant, sans dépendance Laravel.
- `DocumentsServiceProvider` reste inchangé et vide ; aucun code métier du domaine `Documents` n'est ajouté. Le contrat est néanmoins injectable dans le domaine par le conteneur Laravel via son namespace public.

## 8. Tests et garde-fous ajoutés

- **Unitaires** (`tests/Unit/Shared/Storage`) : valeurs des enums (dont `DocumentStatus`), validations des 11 DTO, immuabilité, contenus binaires non altérés, invariants de versionnement et de collection ordonnée, cohérence des dates et de la suppression logique, comparaison d'empreintes en temps constant et rejet d'algorithmes incompatibles au niveau du comparateur.
- **Fonctionnels** (`tests/Feature/Shared/Storage/StorageFoundationTest.php`) : provider enregistré une fois, résolution du contrat vers l'implémentation fail-closed en singleton, signatures publiques attendues, sémantique documentée de suppression logique sans purge physique ni restauration, refus de chaque opération avec `StorageUnavailableException`, existence non liée du port antivirus, hiérarchie des exceptions.
- **Architecture** (`tests/Feature/Architecture/StorageIsolationTest.php`) : neutralité Laravel/Flysystem des namespaces publics, absence de chemins/disques/URL dans le contrat et les DTO, aucun accès aux domaines ou autres services partagés, absence de dépendance entrante, non-réutilisation de `BackupStorage`, consommation future limitée aux namespaces publics `Contracts`, `Data`, `Enums`, `Exceptions`.
- Les garde-fous existants (`SharedIsolationTest`, `ContractsConventionTest`, `DtoConventionTest`, `DomainDependenciesTest`) restent applicables et n'ont pas été affaiblis.

## 9. Hors périmètre du LOT 1 et points à traiter dans les lots suivants

- Moteur de stockage effectif sur le disque privé `local` et gestion des erreurs `throw=false`.
- Persistance SQL des documents et versions, migrations, modèles internes, contraintes d'unicité et concurrence.
- Stratégie transactionnelle/compensatoire du remplacement et de la suppression logique (fichiers orphelins, pannes partielles).
- Permissions `documents.*`, policies, règles de périmètre et orchestration `Documents`.
- Intégration Audit des opérations métier, dont `sensitive_data.downloaded`.
- Intégration antivirus réelle, statuts effectifs et décisions de quarantaine/rejet ; aucun scanner autonome n'est livré.
- Adaptateur S3 ou autre backend, streaming des fichiers volumineux, URLs temporaires et téléchargement HTTP.
- Rétention métier, opération distincte de suppression physique/purge soumise aux règles de conservation, restauration éventuelle et chiffrement au repos éventuel.
- Interface Filament/Livewire.
