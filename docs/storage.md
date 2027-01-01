# Stockage documentaire privé — RC-247 LOT 2

> **Périmètre RC-247 — LOT 2** : implémentation réelle du contrat public `App\Shared\Storage\Contracts\StorageService` avec stockage physique sur le disque privé local, persistance SQL des documents et versions, versionnement, suppression logique, intégrité réelle et stratégie de compensation SQL/filesystem. Les autorisations métier, l'intégration Audit, les écrans Filament/Livewire, les API HTTP, les URLs temporaires, l'antivirus réel, la quarantaine, le backend S3, la purge physique, la restauration et le streaming restent hors périmètre.

## 1. Architecture implémentée

Le contrat public, les DTO, enums et exceptions du LOT 1 sont conservés sans rupture dans :

- `App\Shared\Storage\Contracts\StorageService`
- `App\Shared\Storage\Data\*Data`
- `App\Shared\Storage\Enums\*`
- `App\Shared\Storage\Exceptions\*`

Le binding fail-closed `UnavailableStorageService` a été remplacé par l'implémentation réelle `PrivateDocumentStorageService`, enregistrée en singleton par `StorageServiceProvider`.

Organisation interne ajoutée sous `app/Shared/Storage` :

```text
app/Shared/Storage/
├── Contracts/
│   └── StorageService.php
├── Data/                              # DTO publics inchangés
├── Enums/                             # enums publics inchangés
├── Exceptions/                        # exceptions contractuelles inchangées
├── Filesystem/
│   └── PrivateDocumentDisk.php        # accès vérifié au disque privé local
├── Models/
│   ├── StorageDocument.php            # modèle interne, non exposé
│   └── StorageDocumentVersion.php     # modèle interne, non exposé
├── Providers/
│   └── StorageServiceProvider.php     # binding de l'implémentation réelle
├── Security/
│   └── FileSecurityScanner.php        # port interne non lié (LOT 4)
├── Services/
│   ├── PrivateDocumentStorageService.php
│   └── StorageDocumentStore.php       # persistance et mapping interne
└── Support/
    ├── ChecksumComparator.php
    ├── DocumentIdentifierGenerator.php
    ├── DocumentStorageKey.php
    ├── StorageConfiguration.php
    └── UuidDocumentIdentifierGenerator.php
```

`Storage` reste un service transverse : il ne dépend d'aucun domaine métier, ni de `Authorization`, `Authentication`, `Notifications`, `Audit` ou `BackupStorage`. Le domaine `Documents` reste hors périmètre du LOT 2.

## 2. Tables et migrations

Les migrations du service partagé sont centrales, comme celles des autres services partagés, et découvertes par Laravel sans modifier `DomainMigrationServiceProvider` :

- `database/migrations/2026_12_19_000008_create_storage_documents_table.php`
- `database/migrations/2026_12_19_000009_create_storage_document_versions_table.php`

### 2.1 Table `storage_documents`

| Colonne | Type / contrainte |
|---|---|
| `id` | UUID, clé primaire |
| `status` | `string(32)`, `active` par défaut ; valeurs applicatives `active`, `logically_deleted` |
| `current_version_id` | UUID nullable au niveau SQL pendant l'insertion transactionnelle ; toujours renseigné par le service après création |
| `version_count` | entier non signé, nombre de versions |
| `created_at`, `updated_at` | timestamps |
| `deleted_at` | timestamp nullable, date de suppression logique |

Index : `storage_documents_status_index`, `storage_documents_deleted_at_index`, `storage_documents_current_version_id_index`.

### 2.2 Table `storage_document_versions`

| Colonne | Type / contrainte |
|---|---|
| `id` | UUID, clé primaire |
| `document_id` | UUID, clé étrangère vers `storage_documents.id` en `restrictOnDelete` |
| `version_number` | entier non signé, numéro de version |
| `file_name` | `string(255)`, nom original fourni par l'appelant |
| `mime_type` | `string(127)`, type MIME déclaratif fourni par l'appelant |
| `size_bytes` | entier non signé, taille réelle en octets |
| `storage_key` | `string(255)`, référence logique interne unique, jamais exposée |
| `checksum` | `char(64)`, empreinte SHA-256 hexadécimale minuscule |
| `security_status` | `string(32)`, `not_scanned` par défaut |
| `security_checked_at` | timestamp nullable, date de contrôle effectif éventuelle |
| `created_at` | timestamp de création de la version |

Contraintes et index :

- clé étrangère `document_id` vers `storage_documents.id` en `restrictOnDelete` ;
- clé étrangère composite `(id, current_version_id)` de `storage_documents` vers `(document_id, id)` de `storage_document_versions` en `restrictOnDelete`, qui garantit que la version courante appartient au document ;
- contrainte unique `storage_key` ;
- contrainte unique `(document_id, version_number)` garantissant l'unicité de la numérotation par document ;
- contrainte unique `(document_id, id)` nécessaire à la clé étrangère composite ;
- index `storage_document_versions_created_at_index` et index sur `storage_documents.current_version_id`.

La suppression physique des lignes n'est pas exposée par le service ni par les modèles (`delete()` interdit). Aucune cascade de suppression n'est définie.

## 3. Stockage physique privé

- Disque utilisé : uniquement `filesystems.disks.local` (`storage/app/private` par défaut).
- Aucun document n'est écrit sur le disque `public` (`storage/app/public`) ni exposé par un lien symbolique. Le service refuse toute configuration dont le driver n'est pas `local`, dont la racine est publique (`storage/app/public` ou `public/`) ou dont la visibilité est publique.
- Les clés internes sont opaques et déterministes : `documents/{documentUuid}/{versionUuid}.blob`.
- Les clés sont composées uniquement d'UUID générés et d'une extension fixe `.blob`. Le nom original, le type MIME et le contenu fournis par l'appelant n'entrent jamais dans le chemin physique.
- Le nom original du fichier reste uniquement dans les métadonnées de version.
- `PrivateDocumentDisk` vérifie explicitement chaque retour Laravel/Flysystem (`put`, `exists`, `size`, `get`, `delete`), car la configuration utilise `throw=false`.
- Après écriture, le fichier est relu pour vérifier son existence, sa taille et son empreinte avant de considérer l'écriture réussie.
- La présence préalable d'un fichier à la clé cible est refusée pour ne jamais écraser un fichier existant.
- Aucun chemin physique, disque, clé interne, URL ou objet Flysystem n'est retourné dans les DTO ou les exceptions publiques.

## 4. Configuration et limite de taille

- La configuration du disque reste dans `config/filesystems.php` ; le service n'utilise que le disque `local` et vérifie sa configuration avant chaque opération.
- Une configuration absente, non locale, publique ou invalide lève `StorageUnavailableException` avec le message générique contractuel.
- La limite de taille est définie dans `config/storage.php` :

```php
'documents' => [
    'max_file_size_bytes' => (int) env('STORAGE_DOCUMENT_MAX_FILE_SIZE_BYTES', 10 * 1024 * 1024),
],
```

- Valeur par défaut : **10 Mio**. Elle peut être surchargée par la variable d'environnement `STORAGE_DOCUMENT_MAX_FILE_SIZE_BYTES`, présente dans `.env.example` avec la valeur `10485760`.
- Un dépassement de limite lève `InvalidStorageRequestException` avant toute écriture physique ou insertion SQL.
- Une limite configurée invalide (non entière ou inférieure à 1) lève `StorageUnavailableException`.
- Le contenu reste transporté en chaîne binaire PHP : ce lot n'introduit pas de streaming.

## 5. Opérations du contrat

| Opération | Comportement implémenté |
|---|---|
| `store` | Valide la taille, calcule taille et SHA-256 réels, génère les UUID, vérifie l'absence de fichier, écrit et vérifie le fichier privé, puis crée en transaction le document et sa version 1. En cas d'échec SQL après écriture, rollback et suppression compensatoire du fichier. |
| `metadata` | Charge le document et sa version courante ; retourne les métadonnées y compris pour un document `logically_deleted` avec `status` et `deletedAt`. |
| `read` | Refuse un document supprimé (`DocumentDeletedException`), résout la version demandée ou courante, lit les octets réels et vérifie taille et SHA-256 avant de retourner `DocumentContentData`. |
| `delete` | Suppression logique uniquement : passe `status` à `logically_deleted`, renseigne `deleted_at` et `updated_at`. Idempotente : un document déjà supprimé reste inchangé. Aucune suppression de fichier ni de version. |
| `replace` | Refuse un document supprimé, verrouille la ligne document, crée une nouvelle version numérotée `version_count + 1`, écrit un nouveau fichier distinct, met à jour la version courante et conserve toutes les versions et fichiers précédents. |
| `versions` | Retourne toutes les versions triées par `version_number` croissant, y compris pour un document supprimé ; les invariants de `DocumentVersionsData` sont vérifiés. |
| `verifyIntegrity` | Lit réellement le fichier privé, calcule SHA-256 et retourne `IntegrityCheckData` (`valid` ou `mismatch`) sans modifier le document ni exposer le contenu ; fonctionne aussi pour un document supprimé. |
| `securityStatus` | Retourne le statut de sécurité persisté de la version cible ; par défaut `not_scanned`, sans date de contrôle. Aucun scanner n'est lié et aucun statut `clean` n'est inventé. |

Les identifiants UUID fournis en majuscules sont normalisés en minuscules pour la recherche.

## 6. Transactions, concurrence et cohérence SQL/filesystem

SQL et filesystem ne partagent pas de transaction ACID. La stratégie appliquée est explicite :

### 6.1 Dépôt (`store`)

1. Validation de configuration et de taille avant toute écriture.
2. Calcul de l'empreinte et génération des identifiants/clé.
3. Écriture physique vérifiée.
4. Transaction SQL pour le document, la version 1 et la version courante.
5. Si la transaction échoue ou si le mapping échoue avant commit : rollback SQL puis suppression compensatoire du fichier nouvellement écrit.

### 6.2 Remplacement (`replace`)

1. Transaction SQL avec verrouillage `lockForUpdate()` de la ligne document.
2. Vérification de l'existence et de l'état actif du document, cohérence de la version courante.
3. Calcul du numéro suivant et écriture vérifiée du nouveau fichier (clé distincte).
4. Insertion de la version et mise à jour de `current_version_id`, `version_count`, `updated_at`.
5. En cas d'échec SQL ou de mapping avant commit : rollback, conservation de l'ancienne version et de son fichier, suppression compensatoire du seul nouveau fichier.

La contrainte unique `(document_id, version_number)` et le verrou de ligne empêchent les doublons et les trous de numérotation. Sur MySQL/MariaDB, les remplacements concurrents sont sérialisés par le verrou de ligne ; en cas de conflit résiduel, l'opération échoue proprement, compense le nouveau fichier et ne retourne jamais de succès. Aucun retry silencieux n'est effectué.

### 6.3 Suppression logique (`delete`)

- Transaction SQL avec verrouillage de la ligne document.
- Aucune opération filesystem, donc aucun risque de fichier supprimé ou de compensation nécessaire.
- En cas d'échec SQL : rollback complet, état antérieur conservé.

### 6.4 Lectures et contrôles techniques

- Les lectures de document/version s'exécutent dans une transaction SQL pour observer un état cohérent.
- Une lecture de fichier manquant, illisible ou incohérent avec les métadonnées lève `StorageOperationException`, sans réparation automatique.
- `verifyIntegrity` retourne `mismatch` si l'empreinte calculée diffère de l'empreinte persistée ; il ne modifie jamais les métadonnées.

### 6.5 Échec de compensation

- Si la suppression compensatoire échoue (retour `false`, exception ou fichier toujours présent), l'exception contractuelle indique explicitement que l'opération a échoué **et** que la compensation a échoué.
- L'erreur initiale sûre est conservée comme exception précédente ; aucune exception SQL/filesystem brute, aucun chemin, aucune clé et aucun contenu n'est exposé.
- Aucun succès n'est retourné.
- Aucune réparation automatique ni purge arbitraire n'est mise en place : un fichier orphelin résultant d'une compensation impossible ou d'un arrêt brutal du processus reste un incident à traiter explicitement.

### 6.6 Cas d'incohérence non réparés automatiquement

- **Métadonnées présentes, fichier manquant** : `metadata()` reste disponible ; `read()` et `verifyIntegrity()` lèvent `StorageOperationException`.
- **Fichier présent, métadonnées absentes** : le service ne scanne pas le disque et ne supprime pas automatiquement les fichiers orphelins.
- **Empreinte persistée incohérente** : `verifyIntegrity()` retourne `mismatch` ; `read()` refuse de retourner le contenu.
- **Arrêt brutal entre écriture et commit SQL** : fenêtre d'orphelin possible sans confirmation de succès, documentée et non masquée.

## 7. Gestion des erreurs

| Situation | Exception / résultat |
|---|---|
| DTO invalide ou taille dépassée | `InvalidStorageRequestException` |
| Document inexistant | `DocumentNotFoundException` |
| Version inexistante | `DocumentVersionNotFoundException` |
| Lecture ou remplacement d'un document supprimé | `DocumentDeletedException` |
| Configuration/disque indisponible ou non privé | `StorageUnavailableException` (message générique) |
| Échec filesystem, retour `false`/`null`, fichier manquant/illisible, corruption, échec SQL | `StorageOperationException` (message générique) |
| Compensation impossible | `StorageOperationException` indiquant l'échec initial et l'échec secondaire, avec erreur initiale sûre en `previous` |
| Empreinte différente lors de `verifyIntegrity` | `IntegrityCheckData` avec `status = mismatch` |

Les exceptions publiques ne contiennent ni chemin physique, ni clé de stockage, ni identifiant SQL interne, ni exception brute, ni contenu de document.

## 8. Sécurité et données

- Le nom original et le type MIME restent déclaratifs et ne prouvent pas le contenu réel ; aucune détection réelle de contenu ni règle antivirus n'est implémentée dans ce lot.
- Le port `FileSecurityScanner` reste non lié. Les versions sont créées avec `not_scanned` et `security_checked_at = null` ; `securityStatus()` lit uniquement l'état persisté.
- Le stockage est privé : aucune URL, aucun lien public, aucun endpoint de téléchargement n'est introduit.
- Les autorisations métier, l'audit et l'orchestration par le domaine `Documents` resteront à intégrer dans les lots suivants.

## 9. Tests

### 9.1 Tests locaux SQLite `:memory:`

- Tests unitaires (`tests/Unit/Shared/Storage`) : DTO/enums existants et validation des clés internes opaques (`DocumentStorageKeyTest`).
- Tests fonctionnels (`tests/Feature/Shared/Storage`) :
  - `StorageFoundationTest` : provider, binding réel en singleton, signature du contrat, indisponibilité, port antivirus non lié ;
  - `StorageSchemaTest` : tables, colonnes, index, clés étrangères, rollback/réapplication SQLite, contraintes SQL ;
  - `PrivateDocumentStorageServiceTest` : dépôt, lecture, métadonnées, suppression logique idempotente, remplacement versionné, historique, versions ordonnées, intégrité valide/incohérente, fichier manquant, limite de taille, configuration indisponible, statut de sécurité persisté, absence de fuite de chemin/clé, collisions d'identifiants sans écrasement ;
  - `PrivateDocumentStorageFailureTest` : échecs SQL injectés par triggers SQLite, compensation après échec SQL, rollback de remplacement/suppression, conflit de version, retours `false`/`true` incohérents de Flysystem, échec d'écriture, échec de compensation, absence d'appel `delete()` filesystem lors de `delete()`.
- Tests d'architecture existants (`StorageIsolationTest`) conservés et verts.

### 9.2 Tests d'intégration SQL MySQL 8.4 / MariaDB 11.4

Ajoutés sous `tests/Integration/Storage` selon les conventions existantes (`SqlIntegrationTestCase`, base dédiée autorisée, garde d'autorisation) :

- `SqlStorageSchemaTest` : migrations, tables, colonnes, index, clés étrangères, moteur InnoDB, rollback/réapplication ;
- `SqlStorageConstraintsTest` : doublons, orphelins, référence croisée de version courante, suppression parentale restreinte ;
- `SqlStorageConcurrencyTest` : remplacements concurrents via deux processus SQL indépendants, versions `[1, 2, 3]` uniques et consécutives, aucun fichier orphelin.

Ces tests sont intégrés aux suites `phpunit.mysql.xml` et `phpunit.mariadb.xml` (`SqlIntegration`) et doivent être exécutés sur une instance isolée explicitement autorisée (local ou CI).

### 9.3 Contrôles exécutés dans le cadre du LOT 2

- `composer test` : suite Unit/Feature sur SQLite `:memory:` verte (un test existant de liens symboliques est ignoré par la plateforme Windows).
- `composer analyse` : PHPStan/Larastan sans erreur.
- `vendor/bin/pint --test` : formatage conforme.
- `composer validate --no-check-publish` : valide.
- `npm run build` : build Vite réussi (via `npm.cmd`/`cmd /c` sous Windows).
- `git diff --check` : aucun problème de whitespace.
- Les tests d'intégration SQL (`tests/Integration/Storage`) n'ont pas été exécutés localement faute de cible MySQL/MariaDB isolée explicitement autorisée ; ils sont destinés aux configurations `phpunit.mysql.xml` et `phpunit.mariadb.xml` de la CI.

## 10. Limites restantes

- Pas de streaming ni de traitement de fichiers volumineux ; limite mémoire liée à la chaîne binaire (10 Mio par défaut).
- Pas de purge physique, de rétention métier ni de restauration de document supprimé.
- Pas de réparation automatique des incohérences fichier/métadonnées ni de nettoyage des orphelins.
- Pas d'antivirus réel, de quarantaine ni de détection de contenu ; statut `not_scanned` par défaut.
- Pas de backend S3, d'URL temporaire, d'API HTTP, d'écran Filament/Livewire.
- Pas d'autorisations métier, de policies, d'audit ni d'orchestration par le domaine `Documents`.
- L'audit final du LOT 2 et les lots 3 à 5 restent hors de ce document.
