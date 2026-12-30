# Notifications — service transverse

> **Périmètre RC-246 — LOT 2 et LOT 3 sous-lots 1 et 2** : distribution effective des canaux publics `internal` et `email` via Laravel Notifications, Mail et Queue, registre SQL technique persistant, chiffrement des payloads du registre et des notifications natives, idempotence persistante, revendication atomique des distributions, historique `notification_attempts` et job technique minimal. Les reprises, la classification des erreurs, la réconciliation et les commandes d’exploitation restent à livrer dans les sous-lots suivants du LOT 3.

## 1. Objet

Le domaine partagé `App\Shared\Notifications` fournit aux domaines producteurs un point d’entrée unique pour demander une distribution de notification, sans dépendre de Laravel Mail, des Jobs, des modèles internes ou des détails de stockage.

Les responsabilités sont séparées ainsi :

| Composant | Rôle |
|---|---|
| `Contracts\NotificationDispatcher` | Contrat public unique ; seul point d’entrée pour les domaines |
| `Services\LaravelNotificationDispatcher` | Implémentation Laravel et orchestration du cas d’usage |
| `Services\NotificationRegistry` | Persistance transactionnelle du registre et résolution d’idempotence |
| `Models\NotificationRequest`, `Models\NotificationDistribution`, `Models\NotificationAttempt` | Modèles Eloquent internes du registre et des tentatives |
| `Jobs\SendNotificationDistribution` | Job technique minimal portant uniquement l’identifiant de distribution |
| `Services\NotificationDistributionClaimer` | Revendication atomique `planned → processing` et création de tentative |
| `Services\NotificationPayloadLoader` | Rechargement et déchiffrement des payloads en mémoire dans le worker |
| `Services\NotificationChannelExecutor` | Exécution synchrone du canal Laravel dans le worker |
| `Services\NotificationDistributionFinalizer` | Finalisation transactionnelle tentative + distribution |
| `Services\NotificationDistributionProcessor` | Orchestration revendication, exécution et finalisation |
| `Models\EncryptedDatabaseNotification` | Modèle natif Laravel avec `data` chiffré au stockage |
| `Casts\EncryptedPayloadCast` | Cast Eloquent chiffrant/déchiffrant la colonne native `data` |
| `Support\NotificationKeyRing` | Dérivation HKDF des sous-clés HMAC et gestion du trousseau |
| `Support\NotificationKey` | Porte les clés dérivées d’empreinte et de hash d’idempotence |
| `Support\NotificationPayloadCipher` | Enveloppe chiffrée versionnée via le composant de chiffrement Laravel |
| `Support\NotificationNativePayloadMigrator` | Backfill et rollback transactionnels des notifications natives |
| `Channels\NotificationMessage` | Notification Laravel native rendue de façon synchrone par le worker |
| `Support\NotificationProducerValidator` | Contrôle technique des producteurs autorisés |
| `Support\NotificationRecipientResolver` | Résolution du destinataire logique et de son adresse e-mail |
| `Support\NotificationChannelAvailability` | Détection des prérequis de configuration des canaux |
| `Support\MailChannelInspector` | Validation statique de la configuration e-mail |
| `Support\NotificationRequestFingerprint` | Calcul et validation canonique de la demande |
| `Data\*` | DTO immuables et validés |
| `Enums\*` | Concepts publics indépendants de Laravel |
| `Exceptions\*` | Erreurs contractuelles explicites |

Le contrat public et ses DTO, enums et exceptions ne dépendent ni d’Eloquent, ni de Laravel Notifications, ni de Laravel Mail, ni des jobs ou des modèles internes.

## 2. Contrat public

```php
interface NotificationDispatcher
{
    public function dispatch(NotificationRequestData $request): NotificationRequestResultData;
}
```

Au sous-lots 1 et 2 du LOT 3, `dispatch()` :

1. valide le producteur ;
2. vérifie la disponibilité de configuration de tous les canaux demandés ;
3. résout l’utilisateur destinataire à partir de `userId` ;
4. pour le canal `email`, résout et valide l’adresse e-mail du destinataire ;
5. calcule la représentation canonique et les empreintes HMAC dérivées, puis recherche une demande existante par producteur et hash de clé d’idempotence ;
6. persiste transactionnellement la demande et ses distributions dans le registre technique lorsqu’elle est nouvelle ;
7. pour une demande identique existante, retourne `Existing` sans nouvelle écriture ni nouvelle mise en queue ;
8. pour une clé existante avec une demande différente, lève `NotificationIdempotencyConflictException` sans modifier l’existant ;
9. pour une nouvelle demande acceptée, planifie après commit un job technique par distribution, ne transportant que l’identifiant de distribution, et retourne `Accepted` décrivant les distributions persistées.

Les domaines producteurs ne manipulent jamais directement les classes Laravel Notification, Mail, les jobs internes ou les modèles du registre.

## 3. Canaux publics et correspondance interne

Les seules valeurs publiques sont :

- `internal` : notification interne ;
- `email` : notification par e-mail.

Les noms techniques Laravel ne font pas partie du contrat public. La correspondance est strictement interne au service :

| Valeur publique | Canal Laravel interne |
|---|---|
| `internal` | `database` |
| `email` | `mail` |

Les domaines producteurs ne doivent référencer que les namespaces publics `Contracts`, `Data`, `Enums` et `Exceptions` de `App\Shared\Notifications`.

## 4. Fonctionnement réel du canal interne

Le canal `internal` utilise le système natif Laravel Notifications et son stockage `notifications` :

- avant acceptation, contrôle que le destinataire existe à partir de `NotificationRecipientData::$userId` ;
- dans le worker, revendication atomique de la distribution, puis rechargement du destinataire logique depuis le registre chiffré et exécution synchrone via `NotificationMessage` et le canal Laravel `database` uniquement ;
- notification native associée au modèle `User`, sa relation `Notifiable::notifications()` et le stockage natif ;
- le contenu de la colonne native `data` est chiffré par `EncryptedDatabaseNotification` et `EncryptedPayloadCast` ; la lecture via `$user->notifications()` restitue un tableau déchiffré transparent.

La migration native `database/migrations/2026_12_19_000001_create_notifications_table.php` crée la table `notifications` standard Laravel (`id` UUID, `type`, relation polymorphe `notifiable`, `data`, `read_at`, timestamps). Les colonnes techniques `type`, `notifiable_type`, `notifiable_id`, `read_at` restent lisibles par Laravel pour assurer la relation et l’isolation ; le titre, le corps, le libellé et l’URL d’action sont chiffrés dans `data`.

### 4.1 Contenu stocké

La colonne `type` contient le type technique public de la demande (`NotificationRequestData::$notificationType`). Le payload `data` contient uniquement les champs du contrat de contenu :

```json
{
  "title": "Titre",
  "body": "Corps",
  "action_label": "Libellé d’action ou null",
  "action_url": "URL d’action ou null"
}
```

Aucune métadonnée arbitraire, aucune adresse e-mail, aucune clé d’idempotence et aucun identifiant producteur ne sont ajoutés au payload.

Le contenu est chiffré au stockage dans une enveloppe JSON versionnée (`c2me-notification-payload`, version 1). Le cast déchiffre à la lecture via le composant de chiffrement Laravel et refuse toute donnée corrompue ou en clair. Les valeurs restituées doivent toujours être échappées au moment de leur affichage (par exemple avec l’échappement Blade `{{ }}`) ; le service ne produit aucun HTML interne. Aucune requête SQL brute ni requête JSON sur `notifications.data` n’est autorisée pour les consommateurs : ils doivent passer par le modèle Eloquent ou une API applicative.

### 4.2 Isolation

Le stockage natif Laravel associe chaque notification au modèle `User` destinataire via la relation polymorphe `notifiable`. La relation `$user->notifications()` ne retourne que les notifications de cet utilisateur : aucune notification n’est visible par un autre utilisateur.

### 4.3 Destinataire inexistant

Si le `userId` ne correspond à aucun utilisateur, la distribution est refusée avant toute mise en queue avec `NotificationRecipientUnavailableException` et un message générique.

## 5. Fonctionnement réel du canal e-mail

Le canal `email` utilise Laravel Notifications et le canal Laravel `mail` :

- l’adresse destinataire est résolue et validée depuis le modèle `User` lors du dispatch, puis chiffrée dans le registre ; le worker relit cette adresse normalisée du registre après vérification que l’utilisateur destinataire existe toujours ;
- aucune adresse libre, aucun `CC`/`BCC`, aucune pièce jointe et aucun HTML arbitraire ne sont acceptés depuis le contrat ;
- la notification native utilise `MailMessage` avec le thème e-mail C2ME existant `c2me` (`resources/views/vendor/mail/html/themes/c2me.css`) ;
- Laravel génère automatiquement une version HTML responsive et une version texte exploitable à partir du même message Markdown natif.

### 5.1 Résolution et validation de l’adresse

L’adresse est lue sur le modèle `User` lors du dispatch, normalisée par suppression des espaces en début/fin et passage en minuscules, puis validée (`FILTER_VALIDATE_EMAIL`, longueur maximale 254 caractères, absence de caractères de contrôle ou d’espaces internes). Elle est ensuite stockée chiffrée dans `recipient_payload` et n’est déchiffrée qu’en mémoire par le worker pour l’envoi.

Si l’adresse est absente, vide ou invalide, la distribution est refusée avec `NotificationRecipientUnavailableException`. Le message d’erreur est générique et ne contient jamais l’adresse, l’identifiant utilisateur ou une donnée RH.

La règle canonique de `NotificationRequestFingerprint::canonicalPayload()` est vérifiée avec l’adresse normalisée pour le canal `email`. L’adresse normalisée est ensuite chiffrée dans le `recipient_payload` du registre ; elle n’est jamais stockée en clair dans le registre.

### 5.2 Présentation e-mail

- objet : `title` du contenu ;
- titre principal (`greeting`) : `title` du contenu ;
- corps : lignes du `body`, échappées par le rendu Markdown/HTML Laravel ;
- bouton d’action : `action_label` et `action_url` lorsque les deux sont fournis ;
- signature : `L’équipe RH C2ME` ;
- en-tête et pied de page : identité applicative configurée (`app.name`, `app.url`) ;
- thème : `c2me`, réutilisant les composants et le layout Laravel existants sans système de templates parallèle.

Les caractères HTML présents dans le titre, le corps ou le libellé d’action sont échappés dans la partie HTML. La partie texte reste du texte brut.

## 6. Domaines producteurs et validation de la demande

Chaque demande porte un `NotificationProducerData` explicite. Le code producteur suit une convention technique stable :

- minuscules ASCII uniquement ;
- longueur maximale : 64 caractères ;
- format : `^[a-z][a-z0-9]*(?:[._-][a-z0-9]+)*$` ;
- appartenance obligatoire à la liste blanche `config/notifications.php` (`notifications.producers`).

Producteurs autorisés :

`employees`, `contracts`, `social_rules`, `planning`, `sites`, `time_tracking`, `leave`, `travel`, `payroll_preparation`, `documents`.

Un producteur inconnu est rejeté avec `NotificationProducerNotAllowedException`.

### 6.1 Clé d’idempotence

- longueur : 8 à 191 caractères ;
- caractères autorisés : alphanumériques ASCII, `.`, `:`, `-`, `_` ;
- commence et finit par un caractère alphanumérique.

La clé brute n’est jamais stockée dans le registre. Le service calcule un HMAC-SHA-256 déterministe avec une sous-clé HKDF dédiée et stocke uniquement `idempotency_key_hash` dans `notification_requests`. L’unicité SQL porte sur `(producer, idempotency_key_hash)`. La clé brute ne doit apparaître ni dans les colonnes, ni dans les résultats, ni dans les exceptions ou les logs.

Une demande identique au sens de la représentation canonique retourne `NotificationRequestOutcome::Existing` avec les identifiants persistés et ne déclenche aucune nouvelle distribution. Une clé existante pour un contenu, un destinataire, un type ou des canaux différents lève `NotificationIdempotencyConflictException` sans modifier la demande existante. Le détail du registre et de la dérivation HMAC figure aux sections 13 et suivantes.

### 6.2 Type de notification

- longueur maximale : 100 caractères ;
- segments minuscules séparés par des points, par exemple `employees.contract_expiring` ;
- chaque segment commence par une lettre minuscule et contient lettres minuscules, chiffres ou underscore.

### 6.3 Destinataire logique

Le destinataire est exclusivement un identifiant utilisateur positif (`NotificationRecipientData::$userId`). Aucune adresse e-mail libre, aucun modèle Eloquent et aucun destinataire arbitraire ne sont acceptés par le contrat.

### 6.4 Canaux

La liste des canaux est non vide, sans doublon, et ne contient que des valeurs `NotificationChannel` (`internal`, `email`).

### 6.5 Contenu

`NotificationContentData` accepte exclusivement :

- `title` : texte UTF-8 non vide, 160 caractères maximum, sans caractère de contrôle ;
- `body` : texte UTF-8 non vide, 4 000 caractères maximum, retours ligne autorisés, autres caractères de contrôle interdits ;
- `actionLabel` et `actionUrl` : optionnels et fournis ensemble ;
  - libellé : 100 caractères maximum ;
  - URL : HTTP(S) valide sans identifiants intégrés ou chemin interne commençant par `/`, sans `//` initial ni antislash, 2 048 caractères maximum.

Le contenu est du texte brut destiné à être échappé au rendu. Aucun champ de métadonnées libres, pièce jointe, CC/BCC ou HTML arbitraire n’existe dans le contrat.

## 7. Distribution asynchrone et queues

Chaque distribution est confiée à un job technique `Jobs\SendNotificationDistribution` qui implémente `ShouldQueue` et `ShouldQueueAfterCommit`.

- Le job ne transporte que `distributionId` et les métadonnées techniques strictement nécessaires au framework de queue (`afterCommit`, `tries`, `maxExceptions`, connexion/file éventuelles). Il ne sérialise ni `User`, ni DTO métier, ni destinataire, ni contenu, ni clé d’idempotence, ni payload déchiffré.
- Un job est mis en queue par distribution acceptée. Avec les canaux `internal` et `email`, deux jobs sont mis en queue.
- La mise en queue respecte la configuration existante `config/queue.php` (connexion par défaut `QUEUE_CONNECTION` et nom de queue de la connexion). Le service ne force ni nouvelle connexion Redis, ni nouveau nom de queue, ni worker dédié.
- Le job est déclaré avec `#[Tries(1)]` et `#[MaxExceptions(1)]` : aucun retry automatique n’est programmé au sous-lot 2.
- Le driver `sync` n’est accepté qu’en environnement `testing`, pour les deux canaux. Hors `testing` (production et préproduction), `sync` est refusé pour `internal` comme pour `email` afin d’éviter toute distribution synchrone dans le processus métier.
- En environnement de test, `QUEUE_CONNECTION=sync` et `MAIL_MAILER=array` permettent une exécution contrôlée du parcours complet sans transport réel.
- Une configuration de queue absente, vide, `null` ou invalide, un driver `sync` hors tests, ou pour le driver `database` une connexion ou une table de queue absente/inaccessible, rendent les canaux indisponibles avant toute mise en queue.

### 7.1 Prérequis d’exploitation des workers

La mise en queue n’équivaut pas à la livraison. En production et en préproduction, un worker de queue Laravel doit consommer la connexion et les files configurées, par exemple via `php artisan queue:work` (ou un gestionnaire de processus supervisé selon l’infrastructure existante). Sans worker actif, les tâches restent en attente et aucune notification interne n’est écrite ni aucun e-mail n’est envoyé.

Les migrations Laravel, dont `create_notifications_table`, doivent avoir été appliquées sur la base cible avant d’activer le canal `internal`. Le canal `email` nécessite un mailer opérationnel (par exemple SMTP) et une adresse d’expédition valide. La configuration locale ou de test (`array`/`sync`) ne prouve pas le bon fonctionnement d’un transport réel.

## 8. Respect des transactions et dispatch après commit

La persistance du registre et la planification de la distribution native sont séparées :

- la création de `notification_requests` et de `notification_distributions` est transactionnelle. Si le dispatch est appelé dans une transaction métier, Laravel utilise un savepoint ; un rollback métier annule la demande et ses distributions ;
- une demande existante (`Existing`) ne écrit rien et n’enregistre aucun callback de mise en queue ;
- une demande nouvelle (`Accepted`) programme après commit un job `SendNotificationDistribution` par distribution via `DB::afterCommit()` ; le job porte également `ShouldQueueAfterCommit` ;
- tant que la transaction métier n’est pas validée, aucune tâche n’est mise en queue, aucune tentative n’est créée, aucune notification interne n’est écrite et aucun e-mail n’est envoyé ;
- si la transaction métier est annulée, le callback après commit n’est pas exécuté ;
- après validation, un job par distribution est mis en queue selon la configuration existante ;
- si la mise en queue échoue après validation, l’opération métier déjà commitée n’est pas annulée. L’erreur est remontée sous forme d’un `RuntimeException` générique (`La distribution de la notification a échoué.`) sans exposer le contenu, les adresses ni les secrets.

## 9. Canaux indisponibles et erreurs de distribution

Avant toute acceptation, `Support\NotificationChannelAvailability` détecte les prérequis de chaque canal demandé :

- **Queue commune** : configuration `queue.default` valide et utilisable. Le driver `sync` n’est autorisé qu’en environnement `testing` et est refusé hors tests pour `internal` et `email`. Pour le driver `database`, la connexion effective utilisée par Laravel (`queue.connections.<nom>.connection`, ou connexion base de données par défaut lorsqu’elle n’est pas renseignée) et la table configurée (`queue.connections.<nom>.table`) doivent exister et être accessibles sur cette connexion ; une connexion explicitement configurée absente, invalide ou inaccessible, ou une table absente, rend la queue indisponible.
- **Chaînes de queue composites** : un driver `failover` est disponible dès qu’au moins une de ses destinations configurées est opérationnelle, récursivement pour les configurations imbriquées, conformément à `FailoverQueue` qui essaie les connexions jusqu’à la première réussie. Le driver `roundrobin` n’est pas un driver de queue supporté par Laravel 13 installé : aucun connecteur `roundrobin` n’est enregistré par `QueueServiceProvider` ; une connexion de queue `roundrobin` est considérée indisponible même si ses destinations sont valides, y compris imbriquée. Un `failover` contenant un `roundrobin` reste disponible s’il possède une autre destination opérationnelle.
- **Canal interne** : connexion base de données configurée, table `notifications` accessible et présente, configuration de queue utilisable.
- **Canal e-mail** : configuration de queue utilisable, `mail.default` désignant un mailer configuré avec un transport réellement livrant, adresse `mail.from.address` valide. Les transports `log` et `null` sont refusés ; `array` n’est accepté qu’en environnement `testing` ; `smtp` exige un hôte non vide et un port valide ; pour les mailers uniquement, les chaînes `failover`/`roundrobin` sont vérifiées récursivement.

Si un canal demandé est indisponible, la demande entière est refusée avant toute écriture au registre ou mise en queue avec `NotificationChannelUnavailableException`. Le message ne cite que les valeurs publiques des canaux (`internal`, `email`) et n’expose jamais les noms de transports, hôtes, connexions, tables, détails SQL, identifiants ou mots de passe SMTP.

Les erreurs cryptographiques, d’idempotence non vérifiable ou de registre sont des erreurs techniques : elles sont converties en `RuntimeException` à message générique, sans exposer de contenu, de clé brute, de ciphertext ni de détail SQL. `NotificationIdempotencyConflictException` reste réservée au conflit réel de contenu pour une même clé et un même producteur.

## 10. Résultat du dispatch et sémantique de livraison

`dispatch()` retourne un `NotificationRequestResultData` avec :

- `requestId` : UUID de la demande persistée ;
- `outcome` : `Accepted` pour une nouvelle demande, `Existing` pour une demande identique déjà persistée ;
- `distributions` : une `NotificationDistributionData` par canal demandé, avec identifiant UUID persisté, canal public, statut persisté au moment du retour (`Planned` pour une nouvelle demande, état courant pour une demande existante), compteur de tentatives, dates de création, dernière tentative et traitement.

Le statut `Planned` signifie que la demande a été acceptée et planifiée pour une distribution asynchrone après commit. Il ne confirme pas que le worker a traité la tâche ni que l’e-mail a été délivré au destinataire final. Le sous-lot 2 produit les transitions persistées `Processing`, `Succeeded` et `RetryPending` ; `DefinitiveFailed` et `Uncertain` restent réservés aux sous-lots suivants. Avec un driver `sync` en test, le job peut s’exécuter avant le retour de `dispatch()`, tandis que l’objet de résultat conserve le statut lu lors de l’enregistrement de la demande.

`NotificationRequestOutcome::Existing` et `NotificationIdempotencyConflictException` sont désormais produits par le service.

## 11. Confidentialité et responsabilités

Le service impose les garanties structurelles suivantes :

- aucun champ de métadonnées arbitraires ;
- aucune pièce jointe ;
- aucun CC/BCC ;
- aucun HTML arbitraire ;
- aucune adresse e-mail libre fournie par le domaine ;
- destinataire logique uniquement ;
- aucune clé d’idempotence brute, aucune donnée sensible ou trace SQL dans les exceptions ou logs ;
- contenu e-mail HTML échappé par le rendu Laravel, version texte fournie ;
- payloads du registre et contenu natif chiffrés via le composant de chiffrement Laravel.

Le domaine producteur reste responsable de la pertinence et de la confidentialité du contenu métier, ainsi que de la légitimité métier du destinataire. Le service ne contrôle pas les règles métier d’autorisation et ne doit pas recevoir de données médicales, bancaires, salariales ou confidentielles dans les notifications générales.

## 12. Limites actuelles du sous-lot 2

- La classification des erreurs, la reprise automatique, le backoff, l’état `Uncertain` et la réconciliation ne sont pas implémentés ; ils relèvent du sous-lot 3.
- Aucune commande Artisan d’exploitation, aucune purge automatique.
- Aucun centre de notifications, aucune interface Filament/Livewire de consultation, aucune préférence utilisateur.
- Un échec de chargement ou de déchiffrement après revendication laisse la distribution et la tentative en `Processing` ; leur récupération appartient au sous-lot 3.
- Les tests SQLite valident la logique fonctionnelle, les transitions et les contraintes en exécution séquentielle ; ils ne constituent pas une preuve de concurrence multi-processus MySQL/MariaDB. Ces tests réels sont prévus au sous-lot 5.

## 13. Registre technique persistant

La migration `2026_12_19_000002_create_notification_requests_table.php` crée `notification_requests` :

- `id` UUID clé primaire ;
- `producer` ;
- `idempotency_key_hash` (HMAC-SHA-256 hexadécimal de 64 caractères) ;
- `fingerprint` (HMAC-SHA-256 hexadécimal) ;
- `key_id` (identifiant non secret de la clé maîtresse dérivée) ;
- `notification_type` ;
- `recipient_payload` et `content_payload` chiffrés ;
- timestamps.

Contrainte : `UNIQUE(producer, idempotency_key_hash)`. Index de rétention sur `created_at`. Aucune clé étrangère vers `users`.

La migration `2026_12_19_000003_create_notification_distributions_table.php` crée `notification_distributions` :

- `id` UUID clé primaire ;
- `notification_request_id` référence `notification_requests.id` avec `ON DELETE RESTRICT` ;
- `channel`, `position`, `status`, `attempt_count`, `last_attempt_at`, `processed_at`, timestamps ;
- `UNIQUE(notification_request_id, channel)` ;
- index sur `status` et `created_at`.

Les statuts et canaux sont stockés en `varchar` extensible et castés vers les enums applicatifs, sans `ENUM` SQL rigide.

La migration `2026_12_19_000005_create_notification_attempts_table.php` crée `notification_attempts` :

- `id` UUID clé primaire ;
- `distribution_id` référence `notification_distributions.id` avec `ON DELETE RESTRICT` ;
- `attempt_number` entier non signé ;
- `status` : `processing` ou `completed` ;
- `result` nullable : `null`, `succeeded` ou `failed` ;
- `started_at`, `completed_at` nullable, `result_code` nullable, `result_message` nullable, timestamps ;
- `UNIQUE(distribution_id, attempt_number)` ;
- index sur `status` ;
- contrainte de cohérence : `processing` implique `result = NULL`, `completed` implique `result ∈ {succeeded, failed}`.

Cette contrainte est un `CHECK` SQL natif sur MySQL/MariaDB/PostgreSQL et des triggers SQLite équivalents sur la base de test en mémoire. Le sous-lot 2 n’ajoute aucun autre état de tentative. La table `notification_reconciliations` reste réservée au sous-lot 3.

## 14. Chiffrement des payloads

### 14.1 Registre

`NotificationPayloadCipher` utilise exclusivement le composant de chiffrement Laravel (`APP_KEY`, `APP_PREVIOUS_KEYS`, cipher configuré) et produit une enveloppe JSON versionnée :

```json
{
  "format": "c2me-notification-payload",
  "version": 1,
  "ciphertext": "..."
}
```

Les données chiffrées dans le registre sont :

- le destinataire logique, son identifiant utilisateur et l’adresse e-mail normalisée lorsqu’elle est nécessaire au canal e-mail ;
- le titre, le corps, le libellé et l’URL d’action.

Les colonnes techniques restent en clair : identifiants UUID, producteur, hash de clé d’idempotence, empreinte, `key_id`, type de notification, canal, statut et dates. Aucune clé d’idempotence brute, adresse e-mail ou payload de contenu n’est stocké en clair dans le registre.

Une donnée corrompue, une enveloppe invalide ou un déchiffrement impossible échoue en mode fermé avec un message générique, sans jamais modifier la donnée stockée.

### 14.2 Notifications natives

`User::notifications()` utilise `EncryptedDatabaseNotification`, qui étend `DatabaseNotification` et remplace le cast de `data` par `EncryptedPayloadCast`. Le canal Laravel `database` écrit donc une enveloppe chiffrée, et `$notification->data` restitue un tableau déchiffré. `readNotifications()`, `unreadNotifications()`, `markAsRead()` et `markAsUnread()` restent compatibles ; marquer comme lu ou non lu ne réécrit pas le ciphertext.

La migration `2026_12_19_000004_encrypt_existing_notification_payloads.php` transforme les lignes existantes via `NotificationNativePayloadMigrator` :

- préflight complet : toutes les lignes doivent être soit une enveloppe valide déchiffrable, soit un JSON tableau legacy valide ;
- écriture uniquement après validation complète, dans une transaction unique ;
- une ligne invalide ou une erreur SQL annule tout et laisse les lignes inchangées ;
- les lignes déjà chiffrées valides sont ignorées ;
- le rollback vérifie d’abord que toutes les lignes sont déchiffrables avec les clés disponibles, puis restaure le JSON en transaction ; sans clé précédente ou en cas de corruption, il échoue sans écraser les données ;
- le cast runtime n’accepte que les enveloppes chiffrées, sans repli plaintext.

Procédure de déploiement : arrêter les workers/passer en maintenance, sauvegarder la base, exécuter la migration avant reprise du trafic, puis redémarrer les processus.

## 15. Dérivation HMAC et rotation des clés

### 15.1 Dérivation

La clé maîtresse est `APP_KEY` décodée selon la règle Laravel (`base64:` retiré et décodé), complétée par les clés de `APP_PREVIOUS_KEYS`. Aucune clé n’est stockée en base.

Deux sous-clés HKDF-SHA-256 de 32 octets sont dérivées :

```text
K_empreinte  = HKDF-SHA-256(clé_maître, sel "RH-C2ME-NOTIFICATIONS/v1", info "request-fingerprint")
K_idempotence = HKDF-SHA-256(clé_maître, sel "RH-C2ME-NOTIFICATIONS/v1", info "idempotency-key-hash")
```

Puis :

```text
fingerprint = HMAC-SHA-256(K_empreinte, JSON canonique de la demande)
idempotency_key_hash = HMAC-SHA-256(K_idempotence, clé d’idempotence brute)
key_id = SHA-256("RH-C2ME-NOTIFICATIONS/v1/key-id" | clé_maître)
```

`key_id` est non secret et stocké avec la demande.

### 15.2 Recherche et vérification historiques

Pour chaque demande entrante, le service calcule les `idempotency_key_hash` candidats pour la clé courante et toutes les clés précédentes. S’il trouve une demande, il utilise le `key_id` stocké pour recalculer l’empreinte historique avec la sous-clé correspondante et compare avec `hash_equals()`.

Si une clé nécessaire manque ou si le producteur possède des demandes créées avec un `key_id` absent du trousseau, la vérification échoue en mode fermé (`RuntimeException` générique, jamais un faux conflit).

### 15.3 Procédure de rotation

1. Arrêter producteurs et workers ou passer en maintenance pour empêcher une fenêtre de clés mixtes.
2. Définir la nouvelle `APP_KEY`.
3. Placer les anciennes clés dans `APP_PREVIOUS_KEYS`.
4. Vider les caches de configuration.
5. Redémarrer tous les processus PHP-FPM et workers avec le même trousseau.
6. Reprendre les traitements.
7. Conserver les clés précédentes pendant la rétention des demandes/tentatives et jusqu’à résolution des distributions `uncertain`.

La perte de `APP_KEY` et de toutes les clés précédentes rend les payloads et notifications natives indéchiffrables et la vérification d’idempotence impossible. Le service échoue en mode fermé sans contournement.

## 16. Idempotence et conflits d’insertion

### 16.1 Comportements

- **Nouvelle demande** : création atomique de la demande et des distributions, retour `Accepted`, mise en queue après commit uniquement.
- **Demande identique** : même producteur, même clé et même représentation canonique (destinataire, type, canaux triés, contenu), retour `Existing` avec les mêmes identifiants persistés, sans écriture ni nouvelle mise en queue.
- **Conflit** : même producteur, même clé et contenu différent, `NotificationIdempotencyConflictException`, registre existant inchangé.
- **Producteurs distincts** : la contrainte porte sur le couple producteur / hash, la même clé brute est autorisée pour deux producteurs.

La représentation canonique n’inclut pas la clé brute ; le hash de clé est stocké séparément. Une rotation de clé ne modifie jamais une demande existante.

### 16.2 Concurrence SQL

La création s’appuie sur la contrainte unique SQL, pas seulement sur une pré-vérification applicative :

- une recherche par hashes candidats permet de retrouver une demande historique créée avec une clé précédente ;
- sinon l’insertion demande + distributions s’exécute dans `DB::transaction()` ;
- une `UniqueConstraintViolationException` annule la transaction ou le savepoint, puis le service relit la demande par ses hashes candidats avec `lockForUpdate()` dans une transaction valide ;
- la clé et l’empreinte sont alors vérifiées, puis `Existing` ou conflit est retourné ;
- les autres erreurs SQL, deadlocks ou timeouts sont convertis en `RuntimeException` générique, sans fuite de bindings, et ne sont jamais classés en conflit ;
- les transactions métier englobantes restent utilisables après rollback du savepoint.

MySQL, MariaDB et SQLite reconnaissent tous la violation d’unicité comme `UniqueConstraintViolationException` dans Laravel 13. Les garanties de concurrence réelle entre processus seront vérifiées sur MySQL/MariaDB au sous-lot 5 ; SQLite ne sert qu’aux tests fonctionnels.

## 17. Exceptions

Exceptions publiques existantes :

- `InvalidNotificationRequestException` ;
- `NotificationProducerNotAllowedException` ;
- `NotificationRecipientUnavailableException` ;
- `NotificationChannelUnavailableException` ;
- `NotificationIdempotencyConflictException`.

Aucune nouvelle exception publique n’est ajoutée. Les défaillances cryptographiques, de vérification d’empreinte ou de registre sont classées en interne (`NotificationCryptographicException`) puis exposées uniquement comme `RuntimeException` générique, afin de ne pas multiplier le contrat public ni confondre une indisponibilité d’infrastructure avec un conflit métier.

## 18. Revendication atomique, tentatives et traitement technique

### 18.1 Revendication atomique

`NotificationDistributionClaimer` revendique une distribution dans une transaction :

1. lecture de la distribution avec `lockForUpdate()` ;
2. si le statut n’est pas `planned`, la revendication retourne `null` sans écriture ;
3. mise à jour conditionnelle `WHERE id = ? AND status = 'planned' AND attempt_count = ?` vers `processing`, avec incrément atomique du compteur et `last_attempt_at` ;
4. seule une mise à jour effective à 1 ligne crée la tentative `processing / result = null` et retourne le contexte technique `NotificationDistributionClaim` ;
5. toute erreur annule la transaction : la distribution reste dans son état antérieur et le job échoue sans succès simulé.

Sur MySQL/MariaDB, `SELECT ... FOR UPDATE` sérialise les workers ; la mise à jour conditionnelle et l’unicité `(distribution_id, attempt_number)` constituent une seconde barrière. SQLite ignore `FOR UPDATE` et sérialise les écritures au niveau de la base ; les tests SQLite valident la garde conditionnelle et l’unicité en exécution séquentielle, sans démontrer une concurrence multi-processus réelle. Cette preuve est réservée au sous-lot 5 sur MySQL/MariaDB.

Une distribution déjà `processing` ou dans un état terminal n’est jamais retraitée : le job retourne sans nouvelle tentative ni nouvelle exécution.

### 18.2 Job et exécution du canal

- `SendNotificationDistribution` ne porte que `distributionId` (et les propriétés techniques de queue) ; il est marqué `ShouldQueueAfterCommit`, `Tries(1)` et `MaxExceptions(1)`.
- Le job appelle `NotificationDistributionProcessor::process()` :
  - revendication atomique ;
  - rechargement de la demande et déchiffrement des payloads en mémoire uniquement ;
  - exécution synchrone du canal via `NotificationChannelExecutor` et `Notification::sendNow()` ;
  - aucune nouvelle mise en queue Laravel par canal ; `NotificationMessage` n’implémente plus `ShouldQueue`.
- Pour `email`, le worker envoie à l’adresse normalisée déchiffrée du registre après vérification que l’utilisateur existe encore ; aucune donnée déchiffrée n’est sérialisée dans un job ou une exception.
- La revendication et l’exécution du canal sont séparées : aucune transaction de verrouillage n’est maintenue pendant le rendu ou l’envoi.

### 18.3 Finalisation et échec

`NotificationDistributionFinalizer` met à jour la tentative et la distribution dans une même transaction avec gardes conditionnelles :

- succès : tentative `completed / succeeded`, `completed_at`, distribution `succeeded`, `processed_at` ;
- échec du canal : tentative `completed / failed`, `completed_at`, `result_code = channel_execution_failed`, `result_message` générique assaini, distribution `retry_pending`, `processed_at` inchangé ;
- les deux mises à jour échouent ensemble en cas de conflit ou d’erreur SQL ; une erreur de persistance n’est jamais convertie en succès ;
- après un échec de canal persistant, le job lève une `RuntimeException` générique sans contenu sensible, avec `Tries(1)` donc sans retry automatique ;
- aucune classification temporaire/définitive, aucun backoff, aucun `Uncertain` et aucune réconciliation ne sont introduits au sous-lot 2.

## 19. Périmètre des sous-lots suivants

- **Sous-lot 3** : classification des erreurs, reprises/backoff, `uncertain`, `notification_reconciliations`.
- **Sous-lot 4** : commandes Artisan d’exploitation, autorisations et audit, purge contrôlée selon rétention configurable (12 mois par défaut, incertaines conservées jusqu’à résolution), ré-encryption opérationnelle.
- **Sous-lot 5** : tests multi-processus MySQL/MariaDB, documentation finale, vérifications CI PHP 8.4/8.5 et audit final.
