# Notifications — service transverse

> **Périmètre RC-246 — LOT 2 et LOT 3 sous-lots 1 à 5** : distribution effective des canaux publics `internal` et `email`, registre SQL chiffré, idempotence persistante, revendications avec claim token, historique `notification_attempts`, classification des erreurs, retry borné et persistant, canal interne idempotent, traitement des états `uncertain`, réconciliation persistante, commandes Artisan d’exploitation, planification Laravel, diagnostic technique et harnais de concurrence MySQL/MariaDB. La purge, la ré-encryption opérationnelle et l’interface graphique ne sont pas livrées par ce périmètre.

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
| `Models\NotificationReconciliation` | Journal persistant des décisions de réconciliation |
| `Services\NotificationDistributionClaimer` | Revendication atomique `planned/retry_pending → processing`, claim token et tentative |
| `Services\NotificationPayloadLoader` | Rechargement et déchiffrement classifiés en mémoire dans le worker |
| `Services\NotificationChannelExecutor` | Exécution synchrone du canal Laravel et corrélation technique |
| `Services\NotificationDistributionExecutionGuard` | Marquage atomique de `execution_started_at` sous claim token |
| `Services\NotificationDistributionFinalizer` | Finalisation transactionnelle tentative + distribution avec claim token |
| `Services\NotificationDistributionProcessor` | Orchestration revendication, fencing, classification, finalisation et reprise |
| `Services\NotificationFailureClassifier` | Classification stricte sans analyse des messages bruts |
| `Services\NotificationRetryPolicy` | Politique bornée et jitter déterministe |
| `Services\NotificationDistributionScheduler` | Réservation atomique de dispatch et récupération des jobs manquants |
| `Services\NotificationReconciliationService` | Détection stale, réconciliation interne et résolution explicite des `uncertain` |
| `Services\NotificationMaintenanceService` | Maintenance bornée : expiration, réconciliation, dispatch dû et trace du dernier cycle |
| `Services\NotificationOperationalStatusService` | Synthèse technique en lecture seule et trace best-effort du dernier cycle de maintenance |
| `Support\NotificationSchedule` | Planification Laravel sans doublon, verrouillage anti-chevauchement et protection distribuée optionnelle |
| `Console\Commands\*` | Commandes Artisan d’exploitation, de diagnostic et de résolution explicite sécurisée |
| `Jobs\ProcessNotificationMaintenance` | Job technique de maintenance déléguant au service existant |
| `Channels\IdempotentDatabaseChannel` | Canal Laravel `database` idempotent basé sur `attemptId` et chiffré |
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

Aux sous-lots 1, 2 et 3 du LOT 3, `dispatch()` :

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
- Le job est déclaré avec `#[Tries(1)]`, `#[MaxExceptions(1)]` et `#[Timeout(60)]` : le retry natif Laravel n’est pas utilisé ; les reprises métier sont persistées dans le registre.
- Le timeout SMTP par défaut est de 30 secondes. La cohérence des timeouts d’exploitation est décrite au paragraphe 23.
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

Le statut `Planned` signifie que la demande a été acceptée et planifiée pour une distribution asynchrone après commit. Il ne confirme pas que le worker a traité la tâche. Les sous-lots 2 et 3 produisent les états `Processing`, `Succeeded`, `RetryPending`, `DefinitiveFailed` et `Uncertain`.

**Sémantique de `Succeeded`** : `succeeded` signifie que le canal a terminé avec succès selon son contrat technique. Pour le canal interne, cela signifie que la notification a été enregistrée durablement dans `notifications`. Pour l’e-mail, cela signifie que le transport a accepté le message ou que l’opération d’envoi s’est terminée sans exception. Cela ne prouve jamais la livraison effective dans la boîte du destinataire, la lecture du message ou l’absence de rejet différé. Les libellés d’exploitation doivent employer « succès contractuel du canal », « accepté par le transport » ou « enregistré durablement », jamais « livré au destinataire » pour `succeeded`.

Avec un driver `sync` en test, le job peut s’exécuter avant le retour de `dispatch()`, tandis que l’objet de résultat conserve le statut lu lors de l’enregistrement de la demande.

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

## 12. Limites actuelles

- Les commandes Artisan d’exploitation et le scheduler sont livrés au sous-lot 4 et documentés à la section 25. Aucune purge automatique, aucune ré-encryption opérationnelle et aucun historique d’audit dédié ne sont livrés par ce sous-lot.
- Aucun centre de notifications, aucune interface Filament/Livewire de consultation, aucune préférence utilisateur.
- Le fencing par claim token protège les écritures en base, mais ne peut pas annuler un appel SMTP déjà commencé ni un worker suspendu avant l’écriture réseau ; une distribution e-mail `uncertain` n’est jamais réémise automatiquement.
- L’application ne peut pas prouver seule la quiescence d’un processus externe ; `confirmed_not_sent` exige une attestation de quiescence tracée.
- Aucune API de consultation de statut fournisseur n’est installée ou configurée : un e-mail ambigu reste `uncertain` sans preuve externe.
- `succeeded` ne prouve jamais la livraison effective dans la boîte du destinataire.
- Les tests SQLite valident la logique fonctionnelle, les transitions et les contraintes en exécution séquentielle ; ils ne constituent pas une preuve de concurrence multi-processus MySQL/MariaDB. Le harnais C-01 à C-16 dédié à MySQL 8.4/MariaDB 11.4 est documenté au chapitre 26 ; les résultats effectifs dépendent de la révision exécutée.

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
- `result` nullable : `null`, `succeeded`, `failed` ou `uncertain` ;
- `started_at`, `completed_at` nullable, `result_code` nullable, `result_message` nullable, timestamps ;
- `UNIQUE(distribution_id, attempt_number)`.

La migration `2026_12_19_000006_add_resilience_fields_to_notification_processing.php` ajoute :

- sur `notification_distributions` : `next_attempt_at`, `claim_token` unique nullable, `last_dispatched_at`, `dispatch_count`, `dispatch_reserved_until` et index de reprise/détection ;
- sur `notification_attempts` : `claim_token` unique nullable, `execution_started_at`, `failure_category`, `provider_reference`, index `(status, started_at)` ;
- une contrainte stricte `status/result/failure_category` :
  - `processing` ⇒ `result IS NULL` et `failure_category IS NULL` ;
  - `completed / succeeded` ⇒ `failure_category IS NULL` ;
  - `completed / failed` ⇒ `failure_category ∈ {temporary, definitive, internal}` ;
  - `completed / uncertain` ⇒ `failure_category = uncertain`.

La contrainte est un `CHECK` SQL natif sur MySQL/MariaDB/PostgreSQL et des triggers SQLite équivalents sur la base de test en mémoire. Le backfill des données du sous-lot 2 marque les échecs génériques `channel_execution_failed` comme `uncertain` et les distributions `retry_pending` correspondantes comme `uncertain` ; les tentatives `processing` legacy reçoivent `execution_started_at = started_at`. Le rollback est fail-closed si des données de résilience existent.

La migration `2026_12_19_000007_create_notification_reconciliations_table.php` crée `notification_reconciliations` :

- `id`, `distribution_id` FK restrictive, `attempt_id` FK restrictive et unique ;
- `detected_at`, `detected_reason`, `before_status`, `after_status` ;
- `decision` : `unresolved`, `confirmed_succeeded`, `confirmed_not_sent_retry`, `confirmed_not_sent_terminal`, `keep_uncertain` ;
- `justification`, `evidence_reference`, `actor_type`, `actor_id` ;
- `worker_quiescence_confirmed_at`, `worker_quiescence_reference`, `resolved_at` ;
- timestamps et index `(distribution_id)`, `(decision, resolved_at)`.

Le rollback de cette table est refusé si des décisions existent.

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

MySQL, MariaDB et SQLite reconnaissent tous la violation d’unicité comme `UniqueConstraintViolationException` dans Laravel 13. Le harnais multi-processus du sous-lot 5 vérifie les courses d’idempotence sur MySQL 8.4 et MariaDB 11.4 ; SQLite ne sert qu’aux tests fonctionnels et ne démontre pas les garanties de concurrence réelle.

## 17. Exceptions

Exceptions publiques existantes :

- `InvalidNotificationRequestException` ;
- `NotificationProducerNotAllowedException` ;
- `NotificationRecipientUnavailableException` ;
- `NotificationChannelUnavailableException` ;
- `NotificationIdempotencyConflictException`.

Aucune nouvelle exception publique n’est ajoutée. Les défaillances cryptographiques, de vérification d’empreinte ou de registre sont classées en interne (`NotificationCryptographicException`) puis exposées uniquement comme `RuntimeException` générique, afin de ne pas multiplier le contrat public ni confondre une indisponibilité d’infrastructure avec un conflit métier.

## 18. Revendication atomique, claim token et exécution technique

### 18.1 Revendication et claim token

`NotificationDistributionClaimer` revendique une distribution `planned` ou `retry_pending` arrivée à échéance dans une transaction :

1. lecture avec `lockForUpdate()` ;
2. vérification du statut, de `next_attempt_at <= now`, du budget de 8 tentatives et de l’âge maximal de 24 h pour une reprise ;
3. génération d’un `claim_token` UUID unique ;
4. mise à jour conditionnelle de la distribution : `status = processing`, `claim_token`, `attempt_count + 1`, `last_attempt_at`, effacement de `next_attempt_at` et `dispatch_reserved_until`, avec garde sur `status`, `attempt_count` et `claim_token IS NULL` ;
5. création de la tentative `processing / result NULL` avec le même `claim_token` ;
6. toute erreur annule la transaction.

Toutes les écritures ultérieures (marquage d’exécution, finalisation, résolution) vérifient le `claim_token` et les conditions d’état. Sur MySQL/MariaDB, `SELECT ... FOR UPDATE` et les mises à jour conditionnelles sérialisent les workers ; SQLite ne démontre que les invariants séquentiels.

### 18.2 Fencing et exécution du canal

- `SendNotificationDistribution` transporte uniquement `distributionId` ; il est `ShouldQueueAfterCommit`, `Tries(1)`, `MaxExceptions(1)` et `Timeout(60)`.
- Le processeur revendique, charge et déchiffre les payloads en mémoire, résout et valide le destinataire, puis marque atomiquement `execution_started_at` uniquement si le `claim_token` et l’état sont toujours valides. Le marqueur est donc posé immédiatement avant l’invocation effective du canal ; une erreur de résolution du destinataire reste une erreur pré-exécution.
- Si le token est invalide, le canal n’est pas appelé.
- L’exécution du canal est synchrone via `Notification::sendNow()` ; aucune transaction de verrouillage n’est maintenue pendant le rendu ou l’envoi.
- `NotificationMessage::$id = attemptId` pour le canal interne. `IdempotentDatabaseChannel` vérifie le token et insère dans la même transaction DB via `EncryptedDatabaseNotification` et `EncryptedPayloadCast` ; une collision strictement identique est idempotente, une collision divergente est refusée.
- Pour l’e-mail, l’adresse normalisée est déchiffrée en mémoire et un `Message-ID` technique déterministe dérivé de `attemptId` est posé comme référence de corrélation uniquement ; il ne constitue pas une garantie anti-doublon.
- Le token protège les écritures DB mais ne peut pas annuler un envoi SMTP déjà commencé ni un worker suspendu avant l’écriture réseau.

### 18.3 Classification, finalisation et états

`NotificationFailureClassifier` classe sans analyser les messages bruts :

- **temporaire** : SMTP 4xx structuré, HTTP explicitement temporaire ;
- **définitive** : SMTP 5xx structuré, destinataire/canal indisponible, configuration invalide ;
- **technique interne** : SQL, deadlock, perte de connexion, chiffrement, payload corrompu ;
- **incertaine** : tout `TransportException` générique, timeout, perte de connexion non structurée, exception inconnue après début d’exécution.

`NotificationDistributionFinalizer` met à jour tentative et distribution dans une même transaction sous `claim_token` :

- succès : tentative `completed / succeeded`, distribution `succeeded`, `processed_at` ; pour l’interne, la notification est enregistrée durablement ; pour l’e-mail, le transport a accepté ou terminé sans exception ; cela ne prouve jamais la livraison dans la boîte du destinataire ;
- échec temporaire : tentative `completed / failed / temporary`, reprise `retry_pending` avec `next_attempt_at` si budget/âge valides, sinon `definitive_failed` ;
- échec définitif : tentative `completed / failed / definitive`, distribution `definitive_failed` ;
- échec interne pré-exécution : `definitive_failed` si déterministe, reprise bornée si concurrence transitoire ;
- ambiguïté après `execution_started_at` : tentative `completed / uncertain` et distribution `uncertain`, sans reprise automatique ;
- toute erreur de persistance remonte une `RuntimeException` générique et n’est jamais convertie en succès.

## 19. Politique de retry

Configuration `config/notifications.php` :

```php
'retry' => [
    'max_attempts' => 8,
    'base_delay_seconds' => 60,
    'multiplier' => 2,
    'max_delay_seconds' => 3600,
    'jitter_ratio' => 0.25,
    'max_age_seconds' => 86400,
],
```

- 8 tentatives au total, une tentative terminée n’est jamais rouverte ; une reprise crée toujours une nouvelle tentative `attempt_number + 1`.
- Délais de base : 60, 120, 240, 480, 960, 1 920, 3 600 secondes, plafonnés à 3 600 secondes.
- Jitter déterministe dérivé de `SHA-256(distribution_id | attempt_number)` dans `[0, 0.25]`, plafonné avec le délai maximal.
- Durée maximale de 24 heures depuis `created_at` ; au-delà ou à la 8e tentative échouée, passage en `definitive_failed`.
- `next_attempt_at` est persistant et constitue la source de vérité ; le job différé Laravel n’est qu’un transport.
- Aucun retry automatique pour `uncertain`, `definitive_failed` ou `succeeded`.

## 20. Récupération des distributions `planned`

`notification_distributions` porte `last_dispatched_at`, `dispatch_count` et `dispatch_reserved_until`. Le scheduler réserve atomiquement une distribution `planned` ou `retry_pending` due si aucune réservation active n’existe, puis émet un job après commit. Une réservation active empêche la maintenance de réémettre tant que le job est supposé présent dans la queue ; après expiration, la maintenance peut réémettre. Plusieurs jobs identiques peuvent coexister, mais la revendication atomique garantit qu’un seul obtient `processing` et que les doublons sont des no-op. Un échec de dispatch ne déclare jamais la distribution traitée et libère la réservation si possible.

## 21. Détection des blocages et réconciliation

La détection `stale` utilise exclusivement :

- `execution_started_at <= cutoff` si `execution_started_at IS NOT NULL` ;
- `started_at <= cutoff` sinon ;

soit `COALESCE(execution_started_at, started_at) <= cutoff`, jamais `started_at <= cutoff OR execution_started_at <= cutoff`.

- Stale avant `execution_started_at` : tentative clôturée `completed / failed / internal` (`worker_interrupted_before_execution`), distribution `retry_pending` ou `definitive_failed`, enregistrement de réconciliation système.
- Stale après `execution_started_at`, canal interne : vérification de `notifications.id = attemptId` sous verrou ; présence → succès confirmé ; absence → non-envoi confirmé et reprise bornée ou échec terminal.
- Stale après `execution_started_at`, canal e-mail : tentative `completed / uncertain`, distribution `uncertain`, décision `unresolved`, aucun renvoi automatique.
- Résolutions explicites : `confirmed_succeeded` (preuve du succès contractuel), `confirmed_not_sent_retry` (preuve de non-envoi + preuve de quiescence + budget/âge), `confirmed_not_sent_terminal` (preuve de non-envoi + quiescence), `keep_uncertain`. Acteur, décision, justification, preuve et dates sont conservés dans `notification_reconciliations` ; une ligne existante n’est jamais recréée et conserve son UUID, `detected_at`, `detected_reason` et `before_status` initial. Le résultat historique de la tentative n’est jamais réécrit. L’application trace la preuve de quiescence mais ne peut pas vérifier seule l’arrêt d’un processus externe.
- Validation des résolutions avant transaction : `actor_type` 32 caractères maximum, `actor_id` 64 caractères maximum, `evidence_reference` et `worker_quiescence_reference` 255 caractères maximum, `justification` 2 000 caractères maximum. Toute erreur SQL ou technique est convertie en exception générique sans binding ni donnée opérateur ; seules les erreurs fonctionnelles de réconciliation sont exposées via `NotificationReconciliationException`.

## 22. Limites du fencing et sémantique d’échec

Le `claim_token` empêche toute écriture DB par un ancien worker après changement de propriétaire ou réconciliation. Pour le canal interne, l’insertion est dans la même transaction DB que la vérification du token, ce qui fournit un fencing renforcé et une idempotence par `attemptId`. Pour l’e-mail, aucune transaction DB ne peut annuler un appel SMTP en cours ou un processus suspendu avant l’écriture réseau : une distribution e-mail `uncertain` n’est jamais réémise automatiquement, et `confirmed_not_sent` exige une preuve de quiescence. Aucune garantie exactly-once e-mail n’est revendiquée.

## 23. Timeouts et paramètres d’exploitation à vérifier

Valeurs de référence : timeout job 60 s, timeout SMTP 30 s, `retry_after >= 90 s` et strictement supérieur au timeout effectif du worker avec marge, `stale_after = 600 s`.

`config/queue.php` ne suffit pas à garantir la cohérence en production. Au déploiement, vérifier :

- le timeout effectif des jobs et les options réelles de `queue:work --timeout` ;
- `retry_after` réel de chaque connexion de queue ;
- `stopwaitsecs` Supervisor et les délais d’arrêt systemd/container ;
- `max_execution_time` PHP CLI et tout `request_terminate_timeout` éventuel ;
- le timeout SMTP réel du mailer configuré, y compris surcharges d’environnement ;
- la présence de `#[Tries(1)]`, `#[Timeout(60)]` et du payload minimal dans les jobs.

Le timeout effectif du worker ne doit pas interrompre prématurément le job ; `stale_after` reste très supérieur à l’ensemble.

## 24. Périmètre des sous-lots suivants

- **Sous-lot 4** : commandes Artisan d’exploitation, planification Laravel, maintenance contrôlée, diagnostic technique, résolution explicite sécurisée et documentation d’exploitation. La purge, la ré-encryption opérationnelle et les interfaces graphiques ne font pas partie du périmètre livré.
- **Sous-lot 5** : le harnais multi-processus MySQL/MariaDB, les courses de concurrence, le deadlock InnoDB contrôlé, la documentation et l’exécution séquentielle dans la matrice CI PHP 8.4/8.5 sont couverts par `tests/Integration/Notifications/Concurrency` et [`docs/sql-integration-tests.md`](sql-integration-tests.md). Les migrations restent inchangées. Les résultats réels doivent être consultés dans les rapports CI de la révision concernée.

## 25. Exploitation opérationnelle (sous-lot 4)

### 25.1 Commandes Artisan

Les commandes sont enregistrées par `NotificationServiceProvider` et réutilisent exclusivement les services applicatifs existants. Elles sont réservées aux processus CLI autorisés ; aucune route web ni interface graphique ne les expose.

| Commande | Options | Responsabilité | Codes de sortie |
|---|---|---|---|
| `notifications:maintenance` | `--limit=N`, `--json` | Exécute le cycle complet `NotificationMaintenanceService::run()` : expiration des retries, réconciliation stale et dispatch dû. Enregistre la date du dernier cycle réussi. | `0` succès, `1` erreur technique, `2` option invalide |
| `notifications:dispatch-due` | `--limit=N`, `--json` | Réexpédie les distributions `planned` ou `retry_pending` éligibles via `NotificationDistributionScheduler::dispatchDue()`. | `0` succès, `1` erreur technique, `2` option invalide |
| `notifications:expire-retries` | `--limit=N`, `--json` | Expire les distributions `retry_pending` ayant atteint le budget de tentatives ou l’âge maximal via `NotificationMaintenanceService::expireExhaustedRetries()`. | `0` succès, `1` erreur technique, `2` option invalide |
| `notifications:reconcile` | `--limit=N`, `--json` | Exécute uniquement la réconciliation automatique des distributions `processing` bloquées via `NotificationReconciliationService::reconcileStaleProcessing()`. Ne résout jamais un état `uncertain` et ne réémet jamais un e-mail `uncertain`. | `0` succès, `1` erreur technique, `2` option invalide |
| `notifications:status` | `--json` | Affiche une synthèse technique en lecture seule du registre, des distributions, des tentatives, des retards, des distributions stale et de la date du dernier cycle de maintenance. | `0` diagnostic réussi, `1` erreur technique |
| `notifications:resolve-uncertain` | `distribution` (argument UUID), `--actor=`, `--decision=`, `--justification=`, `--evidence-reference=`, `--worker-quiescence-reference=`, `--worker-quiescence-confirmed-at=`, `--force`, `--json` | Enregistre une résolution explicite d’une distribution `uncertain` via `NotificationReconciliationService::resolveUncertain()`. L’acteur doit être un utilisateur existant portant le rôle système `technical_admin`. | `0` succès, `1` refus fonctionnel ou technique, `2` paramètre invalide |

`--limit` doit être un entier strictement positif compris entre `1` et `notifications.maintenance.max_batch_size` (1 000 par défaut, variable d’environnement `NOTIFICATIONS_MAINTENANCE_MAX_BATCH_SIZE`). La configuration est validée au chargement : la borne doit être un entier strictement positif supérieur ou égal à `notifications.reconciliation.batch_size` (100) ; une valeur d’environnement invalide fait échouer le chargement au lieu de désactiver silencieusement la protection. Sans option, la valeur de configuration `notifications.reconciliation.batch_size` est utilisée. Les erreurs techniques sont converties en messages génériques : aucune sortie ne contient d’exception SQL, de bindings, de table, de contenu, d’adresse e-mail, de payload déchiffré, de secret ou de clé.

`--json` produit une enveloppe `{"status":"success",...}` ou `{"status":"error","error":"..."}` exploitable par un script. Les erreurs de paramètre retournent le code `2`, les erreurs techniques ou refus fonctionnels le code `1`.

Les phases de `notifications:maintenance` sont exécutées séquentiellement dans l’ordre expiration, réconciliation, dispatch. En cas d’échec partiel, les phases déjà validées restent acquises et transactionnelles, la commande retourne `1` avec un message générique, aucune date de dernier cycle réussi n’est enregistrée, et une relance est idempotente sans double traitement garanti par les réservations et mises à jour conditionnelles existantes.

### 25.2 Planification Laravel

Le scheduler natif est enregistré par `NotificationSchedule` lorsque `Schedule` est résolue. La planification par défaut est volontairement sans doublon : `notifications:maintenance` englobe déjà le dispatch dû, l’expiration des retries et la réconciliation stale.

| Tâche planifiée | Fréquence par défaut | Options de configuration |
|---|---|---|
| `notifications:maintenance` | Toutes les minutes (`* * * * *`) | `NOTIFICATIONS_SCHEDULE_MAINTENANCE_CRON` |
| `notifications:status` | Toutes les 15 minutes (`*/15 * * * *`) | `NOTIFICATIONS_SCHEDULE_STATUS_CRON` |

Les commandes dédiées `notifications:dispatch-due`, `notifications:expire-retries` et `notifications:reconcile` ne sont pas planifiées en parallèle : leur exécution est couverte par le cycle complet de maintenance toutes les minutes, ce qui satisfait ou dépasse les cibles de 5 minutes sans double traitement. Elles restent disponibles pour une intervention ciblée manuelle.

- `NOTIFICATIONS_SCHEDULE_ENABLED=false` désactive l’enregistrement des tâches.
- Chaque tâche utilise `withoutOverlapping()` avec une expiration configurable via `NOTIFICATIONS_SCHEDULE_OVERLAP_EXPIRES_MINUTES` (10 minutes par défaut, entier strictement positif validé au chargement de la configuration). Une valeur d’environnement invalide fait échouer le chargement ; une valeur runtime corrompue retombe sur 10 minutes. Le mutex Laravel n’est pas renouvelé automatiquement pendant une exécution : si un cycle de maintenance dépasse l’expiration configurée, une seconde exécution peut démarrer. Il faut donc dimensionner cette expiration au-dessus du temps maximal observé d’un cycle (en tenant compte de `--limit` et de `max_batch_size`), surveiller la durée réelle et ne jamais considérer le mutex scheduler comme l’unique protection des données : les verrous et mises à jour atomiques des services métier restent la protection transactionnelle.
- `NOTIFICATIONS_SCHEDULE_LOCK_STORE` permet de désigner un store de cache partagé explicitement configuré (`redis`, `database`, `memcached` ou `dynamodb`). Sans store partagé explicitement configuré, `withoutOverlapping()` s’appuie sur le store de cache par défaut et ne protège que les workers partageant ce store.

- `NOTIFICATIONS_SCHEDULE_ON_ONE_SERVER=true` n’active `onOneServer()` que si `NOTIFICATIONS_SCHEDULE_LOCK_STORE` désigne un store partagé valide parmi les drivers ci-dessus. Sinon la protection distribuée est ignorée et le comportement reste limité au verrouillage local ou au store par défaut. Aucun Redis supplémentaire n’est imposé par le code ; le store doit être choisi et opéré selon l’infrastructure existante.
- Si le store partagé configuré est indisponible, les opérations de verrouillage peuvent échouer et empêcher la planification protégée : la disponibilité du store doit être supervisée. Aucune validation multi-processus réelle ni bascule automatique vers un mode non protégé n’est implémentée.
- Les tests SQLite et le cache `array` valident la configuration, l’expiration déclarée et le verrouillage local séquentiel ; ils ne démontrent pas le verrouillage distribué réel, qui dépend du store de cache partagé effectivement déployé et reste à valider en exploitation multi-serveurs.

Prérequis d’exploitation : un cron système ou un service équivalent doit exécuter `php artisan schedule:run` toutes les minutes (ou `php artisan schedule:work` en environnement adapté), les workers de queue doivent consommer la connexion configurée, les migrations doivent être appliquées et si `onOneServer()` est activé, le store de cache partagé doit être atteignable par tous les serveurs.

### 25.3 Diagnostic `notifications:status`

La commande retourne uniquement des compteurs et des dates techniques :

- nombre de demandes (`notification_requests`) et de tentatives (`notification_attempts`) ;
- nombre de distributions par état (`planned`, `processing`, `succeeded`, `retry_pending`, `definitive_failed`, `uncertain`), obtenu par une requête `GROUP BY status` portable SQLite/MySQL/MariaDB ;
- nombre de distributions en retard : règle commune aux deux statuts — une distribution est overdue si elle est `retry_pending` avec `next_attempt_at` null ou échu, ou `planned` plus ancienne que `stale_after_seconds`, **et** qu’elle ne bénéficie pas d’une réservation de dispatch active (`dispatch_reserved_until` null ou échu) ;
- nombre de distributions stale : `processing` dont une tentative `processing` vérifie `COALESCE(execution_started_at, started_at) <= now - stale_after_seconds` ;
- nombre de distributions `uncertain` ;
- date ISO 8601 du dernier cycle de maintenance réussi si la trace est disponible.

La date du dernier cycle est stockée de façon best-effort dans le cache sous la clé `notifications:maintenance:last_cycle` (store optionnel `NOTIFICATIONS_OPERATIONS_CACHE_STORE`). Elle n’est enregistrée qu’après retour réussi des trois phases du cycle complet ; elle n’est pas mise à jour lors d’un échec partiel. Une indisponibilité de ce cache optionnel rend uniquement la date indisponible sans faire échouer le diagnostic. La commande ne lit jamais les payloads, les contenus, les adresses e-mail ou les secrets.

Le diagnostic effectue cinq requêtes SQL de comptage (groupes de statuts, demandes, tentatives, overdue, stale) avec les index de statut, `(status, next_attempt_at)` et `(status, dispatch_reserved_until)` existants. Les comptages globaux de demandes et tentatives restent des `COUNT(*)` susceptibles d’être coûteux sur de très gros volumes ; aucune estimation approximative ni cache obligatoire n’est introduit.

### 25.4 États, maintenance et réconciliation

- `planned` sans job : réexpédition contrôlée par `NotificationDistributionScheduler` après expiration de la réservation de dispatch.
- `retry_pending` échu : nouvelle tentative selon `NotificationRetryPolicy` et le budget/âge maximal ; expiration terminale vers `definitive_failed` avec nettoyage de `dispatch_reserved_until`.
- `processing` non terminé : détection stale et traitement automatique selon les règles des sections 18 à 21. Un e-mail déjà marqué `execution_started_at` devient `uncertain`, sans renvoi automatique ; un canal interne est vérifié sous verrou et preuve.
- `uncertain` : aucune réémission automatique. Seule une résolution explicite via `notifications:resolve-uncertain` ou `NotificationReconciliationService::resolveUncertain()` peut enregistrer une décision motivée et prouvée.
- `succeeded` et `definitive_failed` : aucune reprise automatique.

La résolution manuelle respecte les décisions existantes : `confirmed_succeeded` exige une preuve, `confirmed_not_sent_retry` et `confirmed_not_sent_terminal` exigent en plus une preuve de quiescence et sa date, `keep_uncertain` conserve l’état sans renvoi. La date `--worker-quiescence-confirmed-at` accepte uniquement le format ISO 8601 strict documenté `YYYY-MM-DDTHH:MM:SS±HH:MM` (offsets positifs ou négatifs) ou `YYYY-MM-DDTHH:MM:SSZ` où `Z` représente UTC, refuse les expressions relatives et les dates futures, puis normalise l’instant dans le fuseau `app.timezone` sans modifier l’instant UTC. Les transitions, `claim_token`, budget de tentatives, âge maximal, historique des tentatives et historique des réconciliations restent inchangés et ne peuvent pas être contournés par une mise à jour directe du statut. Aucune commande ne permet de supprimer l’historique ni de forcer arbitrairement un succès sans justification et preuve.

### 25.5 Sécurité des opérations

- Les commandes CLI sont destinées aux processus système et administrateurs techniques disposant d’un accès serveur autorisé ; aucune opération n’est exposée par une route applicative. L’identité de l’opérateur reste déclarative (adresse d’un compte `technical_admin` fournie en argument) et repose sur la restriction de l’accès serveur/CLI ; il ne s’agit pas d’une authentification applicative forte.
- `notifications:resolve-uncertain` vérifie côté serveur que l’acteur déclaré existe et possède le rôle système `technical_admin` via le service d’autorisation existant, avant la confirmation puis de nouveau immédiatement avant l’appel à `resolveUncertain()` (rechargement de l’acteur depuis la base, contrôle d’existence et de rôle). Aucun second système de permissions n’est créé. L’option `--force` supprime uniquement la confirmation interactive ; elle ne contourne ni le contrôle de rôle initial, ni la revalidation, ni les validations de preuve, ni la transaction du service.
- Sans `--force`, la résolution exige une confirmation interactive et refuse une exécution non interactive.
- Une révocation de rôle ou une suppression de compte entre la confirmation et l’exécution est refusée par la revalidation. Une fenêtre résiduelle subsiste entre cette revalidation et la transaction de `resolveUncertain()` ; le service de réconciliation ne porte pas de contrôle d’autorisation et son contrat public n’est pas modifié.
- Les sorties CLI, JSON et les journaux n’exposent ni payload, ni contenu déchiffré, ni adresse e-mail, ni justification ou preuve d’exploitation, ni SQL/bindings, ni secret ou `APP_KEY`.
- Opérations interdites : mise à jour directe des statuts de distribution, suppression de tentatives ou de réconciliations, réémission automatique d’un e-mail `uncertain`, résolution sans preuve de quiescence lorsqu’elle est requise, exposition de données déchiffrées ou de secrets dans les sorties.

### 25.6 Exemples d’exploitation

```bash
# Cycle complet manuel borné à 100 éléments par phase
php artisan notifications:maintenance --limit=100

# Sortie JSON pour supervision
php artisan notifications:maintenance --json

# Réexpédition ciblée des distributions dont le job est manquant
php artisan notifications:dispatch-due --limit=100 --json

# Expiration ciblée des retries échus
php artisan notifications:expire-retries --limit=100

# Réconciliation automatique des distributions bloquées, sans traiter les uncertain
php artisan notifications:reconcile --limit=100 --json

# Synthèse technique pour tableau de bord d'exploitation
php artisan notifications:status
php artisan notifications:status --json

# Résolution explicite d'un e-mail incertain après preuve externe
php artisan notifications:resolve-uncertain 00000000-0000-4000-8000-000000000000 \
  --actor=admin@example.test \
  --decision=confirmed_succeeded \
  --justification="Accusé fournisseur vérifié manuellement" \
  --evidence-reference=provider:ticket-123
```

Pour un non-envoi confirmé avec reprise, ajouter `--worker-quiescence-reference=...` et `--worker-quiescence-confirmed-at=...` au format strict `YYYY-MM-DDTHH:MM:SS+00:00` (ou `Z`), sans expression relative ni date future ; l’instant est normalisé dans `app.timezone`. En environnement non interactif autorisé, ajouter `--force` après validation de l’acteur et des preuves ; `--force` ne contourne ni le contrôle initial ni la revalidation de l’acteur. Exemple de planification système :

```cron
* * * * * cd /chemin/application && php artisan schedule:run >> /dev/null 2>&1
```

### 25.7 Limites connues du sous-lot 4

- Aucune purge, ré-encryption opérationnelle, interface Filament/Livewire ou tableau de bord graphique.
- Le verrouillage distribué du scheduler dépend d’un store de cache partagé configuré et exploité ; il n’est pas prouvé par les tests SQLite. Le mutex `withoutOverlapping()` expire sans renouvellement automatique et peut laisser chevaucher une maintenance anormalement longue ; les protections atomiques métier restent nécessaires.
- La revalidation d’autorisation précède immédiatement l’appel au service mais n’est pas incluse dans la transaction de réconciliation ; une révocation dans cette fenêtre résiduelle très courte n’est pas interceptée sans modifier le contrat du sous-lot 3.
- La réserve SMTP post-marqueur (`execution_started_at` puis suspension avant écriture réseau) reste une limite intrinsèque documentée au chapitre 22 ; elle n’est pas supprimée par les commandes d’exploitation.
- Les tests SQLite valident les commandes, les transitions et les sorties en exécution séquentielle ; le harnais multi-processus et les deadlocks InnoDB sont couverts au chapitre 26. Les résultats réels doivent être consultés pour la révision testée.

## 26. Infrastructure de tests SQL réels (sous-lot 5, étapes B, C et D)

L’étape B ajoute une infrastructure de validation réelle MySQL 8.4 et MariaDB 11.4 sans modifier la suite SQLite existante ; les étapes C et D complètent cette infrastructure par des scénarios multi-processus de concurrence puis de transactions :

- configurations PHPUnit dédiées `phpunit.mysql.xml` et `phpunit.mariadb.xml`, séparant `SqlIntegration`, `SqlConcurrency` et `SqlTransactions` ;
- garde-fou `Tests\Support\SqlIntegration\SqlServerGuard` et préflight `tests/Support/SqlIntegration/preflight.php` vérifiant l’extension `pdo_mysql`, la connexion, la base dédiée `rh_c2me_test`, le moteur réel, la version majeure.mineure attendue, l’empreinte de l’instance et l’autorisation explicite `SQL_INTEGRATION_AUTHORIZATION_TOKEN` via le marqueur `rc246_test_isolation_authorization` ; `SqlTestDatabaseResetter` refuse `migrate:fresh` sans cette preuve et recrée le marqueur après migration réussie ;
- tests d’intégration couvrant migrations, tables, index, clés étrangères restrictives, contraintes uniques, contraintes `CHECK`, relations, stockage chiffré `notifications.data`, rollback/ré-application des migrations de résilience et de réconciliation, backfill legacy de `000006` et chiffrement/restauration de `000004` ;
- job GitHub Actions `sql-integration` sur la matrice PHP 8.4/8.5 × MySQL 8.4/MariaDB 11.4, avec services SQL isolés et healthchecks, en conservant les jobs SQLite `quality`.
- harnais multi-processus C-01 à C-16 et D-01 à D-16 ajouté pour les processus PHP et connexions SQL indépendants ; il n’utilise ni Redis ni table SQL de coordination.

Le harnais couvre les courses de claim et d’idempotence, la maintenance/résolution, les réservations de dispatch, le fencing, les interruptions contrôlées et la récupération après erreur SQL. C-11 vérifie un deadlock InnoDB par le code 1213 ; C-12 contrôle un verrouillage croisé entre maintenances, son rollback et la reprise cohérente. Le service de maintenance masque l’exception SQL sous-jacente : C-12 ne prétend donc pas vérifier le code serveur. Les tests n’annulent pas un appel SMTP déjà commencé et ne valident pas de transport SMTP réel.

L’étape D ajoute la suite séparée `tests/Integration/Notifications/Transactions` (`SqlTransactions`) décrite au chapitre 27. Procédures locales, variables d’environnement, commandes et constats détaillés sur les migrations `000004` et `000006` : [`docs/sql-integration-tests.md`](sql-integration-tests.md).

## 27. Transactions, verrous et deadlocks réels (sous-lot 5, étape D)

### 27.1 Cartographie transactionnelle constatée

La cartographie ci-dessous est issue du code réel de `App\Shared\Notifications` et des tests SQL réels exécutés sur MySQL 8.4 et MariaDB 11.4. Toutes les tables de notifications utilisées par les scénarios sont vérifiées explicitement en InnoDB par `SqlIntegration` et `SqlTransactions`.

| Point d’entrée | Tables | Transaction, ordre des accès et garanties |
|---|---|---|
| `LaravelNotificationDispatcher::dispatch()` → `NotificationRegistry::register()` | `notification_requests`, `notification_distributions` | Prélecture sans verrou par hash de clé ; nouvelle demande dans `DB::transaction()` : `INSERT notification_requests` puis `INSERT notification_distributions` (une par canal). Contraintes uniques `(producer, idempotency_key_hash)` et `(notification_request_id, channel)`. Si la contrainte de demande est violée, la transaction ou le savepoint est annulé puis une seconde transaction relit la demande avec `SELECT ... FOR UPDATE` (`findConcurrentExisting`). Les autres erreurs sont converties en `RuntimeException` générique. La planification `afterCommit` et les jobs sont hors de la transaction du registre. |
| `NotificationDistributionClaimer::claim()` | `notification_distributions`, `notification_attempts` | `DB::transaction()` : `SELECT ... FOR UPDATE` sur la distribution, `UPDATE` conditionnel (`status`, `attempt_count`, `claim_token IS NULL`), puis `INSERT notification_attempts`. Ordre constaté : **distribution → tentative**. Contraintes uniques `claim_token` et `(distribution_id, attempt_number)`. Toute exception est convertie en `RuntimeException` générique, sans retry. |
| `NotificationDistributionExecutionGuard::markExecutionStarted()` | `notification_distributions`, `notification_attempts` | `DB::transaction()` : `SELECT ... FOR UPDATE` distribution puis tentative, puis `UPDATE` conditionnel de `execution_started_at`. Ordre : **distribution → tentative**. |
| `NotificationDistributionFinalizer::markSucceeded()/markFailed()/markUncertain()` | `notification_distributions`, `notification_attempts` | `DB::transaction()` : `SELECT ... FOR UPDATE` distribution puis tentative, `UPDATE` conditionnel de la distribution puis `UPDATE` conditionnel de la tentative sous `claim_token`. Ordre : **distribution → tentative**. Les échecs de transition et les erreurs SQL remontent sous `RuntimeException` générique, sans retry. |
| `NotificationDistributionScheduler::reservePlanned()/reserveRetry()` et `dispatchDue()` | `notification_distributions` | `DB::transaction()` par distribution : `SELECT ... FOR UPDATE`, puis `UPDATE` conditionnel de réservation (`dispatch_reserved_until`, `last_dispatched_at`, `dispatch_count + 1`). L’émission du job est hors transaction ; un échec libère la réservation par un `UPDATE` séparé. La maintenance traite les distributions une par une, sans transaction globale. |
| `IdempotentDatabaseChannel::send()` (canal interne) | `notification_distributions`, `notification_attempts`, `notifications` | `DB::transaction()` : `SELECT ... FOR UPDATE` distribution, puis tentative, puis notification par `id`. Ordre constaté : **distribution → tentative → notification**. `INSERT notifications` avec clé primaire `id` ; une collision identique relit la ligne, une collision divergente échoue. Le canal s’exécute après la transaction du guard, sans verrou métier maintenu pendant l’exécution du processeur. |
| `NotificationReconciliationService::resolveUncertain()` | `notification_distributions`, `notification_attempts`, `notification_reconciliations` | `DB::transaction()` : `SELECT ... FOR UPDATE` distribution, puis dernière tentative, puis mise à jour conditionnelle de la distribution, puis `SELECT ... FOR UPDATE` de la réconciliation par `attempt_id` et `INSERT`/`UPDATE` de celle-ci. Ordre : **distribution → tentative → réconciliation**. Contrainte unique `attempt_id`. `NotificationReconciliationException` est conservée pour les refus fonctionnels ; les erreurs SQL sont converties en `RuntimeException` générique. Un éventuel `scheduleRetry()` s’exécute après la transaction. |
| `NotificationReconciliationService::reconcileStaleProcessing()` | `notification_distributions`, `notification_attempts`, `notification_reconciliations` | Sélection des identifiants sans verrou, puis une transaction par distribution : `SELECT ... FOR UPDATE` distribution, tentative `processing` la plus récente, mises à jour conditionnelles, verrouillage/vérification de la réconciliation par `attempt_id` et insertion si absente. Ordre : **distribution → tentative → réconciliation**. Un `scheduleRetry()` éventuel suit le commit. |
| `NotificationMaintenanceService::run()/expireExhaustedRetries()` | `notification_distributions` et tables de réconciliation | Aucune transaction englobante : expiration, réconciliation puis dispatch s’exécutent séquentiellement. Chaque expiration est un `DB::transaction()` avec `UPDATE` conditionnel par distribution. Un échec dans une phase ultérieure ne remet pas en cause les transactions déjà validées ; le service masque l’erreur technique sous un message générique. |
| `NotificationNativePayloadMigrator::transform()` | `notifications` | `DB::transaction()` : `SELECT ... FOR UPDATE` de toutes les notifications triées par `id`, puis mises à jour du payload chiffré. Erreur convertie en `RuntimeException` générique. |

**Transactions englobantes des domaines producteurs** : `dispatch()` peut être appelé dans une transaction métier existante. La transaction du registre devient alors un savepoint ; un rollback métier annule la demande et ses distributions, et les callbacks `afterCommit`/`afterRollBack` ne publient rien avant le commit racine. Si la mise en queue échoue après le commit métier, l’opération métier reste validée et l’échec est signalé séparément. Les services de traitement (`claim`, `guard`, `finalizer`, `resolveUncertain`) utilisent leurs propres transactions ; le processeur n’enveloppe pas l’exécution du canal dans une transaction englobante.

### 27.2 Ordres de verrouillage et relations entre transactions

- Claim : distribution → tentative (INSERT).
- Guard : distribution → tentative.
- Finalisation : distribution → tentative.
- Réconciliation manuelle ou stale : distribution → tentative → réconciliation.
- Canal interne : distribution → tentative → notification.
- Scheduler : distribution seule ; expiration : `UPDATE` conditionnel seul.
- Aucune inversion de ces ordres n’a été constatée dans les services métier. Les inversions utilisées pour provoquer D-10 à D-13 sont **exclusivement des transactions de test dédiées** sur des lignes de `rh_c2me_test` ; elles ne modifient pas l’ordre des services.
- Aucun retry applicatif n’a été ajouté : `DB::transaction(..., attempts)` reste à sa valeur par défaut dans les services. Les scénarios caractérisent l’erreur, le rollback et la reprise explicite par une nouvelle opération ou par les mécanismes existants.

### 27.3 Architecture et scénarios D-01 à D-16

La suite réutilise `ConcurrencyOrchestrator`, `WorkerProcess`, `ProcessBarrier`, `ScenarioContext`, `WorkerResult` et `WorkerEntryPoint`. Chaque worker est un processus PHP distinct avec sa propre connexion SQL ; le jeton d’autorisation SQL leur est transmis par l’environnement, jamais par les arguments de commande. Les barrières sont des fichiers temporaires protégés par `flock`, sans Redis ni table de coordination. Pour les processus enfants qui nécessitent des credentials SQL (canal interne), `ProtectedProcessInput` utilise un fichier temporaire privé (permissions POSIX vérifiées ou ACL Windows restrictives vérifiées) supprimé dès lecture ; aucun mot de passe ni clé n’est placé dans `argv`. Les deadlocks et les pannes sont synchronisés par des barrières explicites après acquisition des verrous, sans dépendre de `sleep()` pour créer le cycle. Le timeout par processus et le timeout global du profil sont bornés. Une sonde PDO de test (`SqlStatementProbe`) installée uniquement pour les scénarios D capture les codes SQLSTATE/natifs avant qu’un service ne masque l’exception ; les rapports ne conservent ni message brut, ni binding, ni payload, ni secret.

| Scénario | Objet testé | Vérifications et résultat constaté |
|---|---|---|
| D-01 | Deux transactions de claim sur une même distribution | Un seul claim accepté, une seule tentative `processing`, `attempt_count = 1`, aucun doublon ni réconciliation. |
| D-02 | Claim contre finalisation | Le claim est refusé sur une distribution déjà revendiquée ; la finalisation écrit une seule transition `succeeded`, le `claim_token` n’est pas écrasé et l’historique reste unique. |
| D-03 | Double finalisation concurrente | Une seule finalisation effective ; les autres sont fencées ; une seule référence fournisseur est persistée sur la tentative. |
| D-04 | Maintenance contre finalisation | Une seule transition gagne ; si la finalisation gagne, aucune réconciliation n’est écrite ; si la maintenance gagne, la réconciliation est unique et cohérente, et la finalisation est fencée. |
| D-05 | Réconciliation directe contre maintenance | Une seule transition de réconciliation, une seule ligne de réconciliation, distribution et tentative cohérentes. |
| D-06 | Double résolution explicite du même incident | Une seule décision acceptée parmi les décisions contradictoires ; les autres sont rejetées ; une seule réconciliation est conservée et la tentative d’origine reste `uncertain`. |
| D-07 | Deux insertions concurrentes sur la contrainte unique réelle | Une seule ligne cible persistée ; les perdants reçoivent `UniqueConstraintViolationException` (SQLSTATE `23000`, natif `1062`) ; leur ligne marqueur insérée avant l’échec est annulée par rollback, aucune distribution ni tentative partielle. |
| D-08 | Erreur SQL après insertion de tentative, avant commit | La tentative existe dans la transaction en cours, puis une erreur de clé étrangère (`23000`/`1452`) provoque le rollback : distribution restaurée `planned`, compteur à zéro, aucune tentative orpheline. |
| D-09 | Erreur SQL pendant une transaction modifiant une distribution | La finalisation a d’abord écrit un état intermédiaire `succeeded` dans la transaction englobante ; l’erreur de mise à jour (`22001`/`1406`, donnée trop longue) annule tout : distribution et tentative reviennent à leur état antérieur, aucun faux succès. |
| D-10 | Deadlock InnoDB contrôlé par inversion de deux lignes de test | Les deux transactions confirment leur premier verrou à la barrière puis demandent l’autre ligne ; le moteur détecte le cycle (`40001`/`1213`), la victime est annulée, l’autre commit, et les compteurs SQL prouvent le rollback de la victime. La victime n’est pas imposée à l’avance. |
| D-11 | Deadlock pendant le claim | La transaction de claim et un bloqueur de test inversent les ressources distribution/insertion de tentative ; le claim victime reçoit le deadlock réel (`40001`/`1213`), ne laisse ni claim ni tentative, puis un nouveau claim sur une distribution dédiée réussit. |
| D-12 | Deadlock pendant la maintenance | Deux transactions englobantes de maintenance verrouillent distribution et tentative en ordre inverse ; le moteur détecte le deadlock (`40001`/`1213` captés par la sonde malgré le masquage du service), la victime est annulée, l’autre produit une seule réconciliation cohérente, et un nouveau cycle de maintenance traite ensuite un autre incident stale. |
| D-13 | Deadlock pendant la réconciliation | Une résolution et un bloqueur verrouillent distribution/réconciliation en ordre inverse ; la résolution victime est annulée (`40001`/`1213`), aucune réconciliation partielle ni doublon, puis une résolution de reprise réutilise la même ligne de réconciliation. |
| D-14 | Perte contrôlée d’une connexion SQL pendant une transaction | Seule la connexion dédiée du worker victime est tuée par `KILL CONNECTION` ; un témoin et la connexion parente restent actifs. Le commit échoue avec `HY000`/`2006` ; la mise à jour non commitée est absente en SQL, l’issue est explicitement rapportée comme rollback serveur vérifié, la connexion est rétablie et une nouvelle opération est persistée. |
| D-15 | Lock wait timeout contrôlé | `innodb_lock_wait_timeout` est abaissé à 1 s uniquement dans la session victime ; le moteur retourne `HY000`/`1205`, la transaction et le compteur d’ancrage sont annulés, le timeout est restauré et une nouvelle transaction réussit sur la même connexion. |
| D-16 | Reprise après rollback réel | Après le rollback réel d’un claim et la disparition de l’ancienne tentative, un nouveau claim valide sur la même distribution produit une nouvelle tentative unique et un nouveau token sur la même connexion utilisable. |

Les profils STANDARD et STRESS partagent les mêmes assertions. STANDARD utilise une répétition et des processus bornés ; STRESS augmente les répétitions, le nombre de workers des scénarios de collision (D-01, D-03, D-06, D-07) et inclut les détails synthétiques des workers. Les deadlocks et pannes gardent un nombre fixe de transactions par cycle, multiplié par les répétitions en STRESS.

### 27.4 Codes SQLSTATE, codes natifs et comportement de rollback observés

Constats des exécutions réelles sur MySQL 8.4 et MariaDB 11.4 (mêmes codes sur les deux moteurs pour ces scénarios) :

| Situation | SQLSTATE | Code natif | Trace applicative observée |
|---|---:|---:|---|
| Violation de contrainte unique (D-07) | `23000` | `1062` | `UniqueConstraintViolationException` (Laravel) |
| Clé étrangère invalide après insertion (D-08, D-16) | `23000` | `1452` | `QueryException` ; rollback complet vérifié en SQL |
| Donnée trop longue pendant une mise à jour (D-09) | `22001` | `1406` | `QueryException` ; rollback complet vérifié en SQL |
| Deadlock InnoDB (D-10 à D-13) | `40001` | `1213` | D-10 remonte l’erreur PDO/QueryException ; D-11, D-12 et D-13 la masquent côté service, mais la sonde de test capture le code moteur avant conversion |
| Perte de connexion au commit (D-14) | `HY000` | `2006` | `PDOException` remontée par `PDO::commit()` ; transaction non acquittée, rollback serveur confirmé par lecture SQL |
| Lock wait timeout (D-15) | `HY000` | `1205` | `QueryException` après expiration du délai de session |

Le classifieur de test utilise prioritairement SQLSTATE et code natif ; les messages bruts ne sont pas conservés dans les rapports. Les catégories distinguent deadlock, lock wait timeout, violation unique, perte de connexion, erreur SQL en transaction, erreur pendant le commit et erreur après commit au résultat indéterminé. D-14 ne prétend pas observer un commit dont l’accusé serait perdu après envoi : la connexion est tuée avant l’appel au commit, le serveur annule la transaction non commitée et l’absence de la mise à jour est vérifiée en SQL. Si l’accusé d’un commit déjà envoyé était perdu, le résultat serait classé comme indéterminé et une réconciliation serait nécessaire.

### 27.5 Différences MySQL 8.4 / MariaDB 11.4 et limites

- Les codes SQLSTATE/natifs observés sont identiques pour les collisions, les deadlocks, le timeout de verrouillage et la perte de connexion testés. Les messages natifs peuvent différer et ne servent pas de base de classification.
- Le choix de la victime d’un deadlock n’est pas garanti identique entre moteurs. D-10 ne l’impose pas ; les scénarios D-11 et D-13 placent volontairement le travail de test le plus lourd dans la transaction bloqueuse pour que la transaction métier soit la victime dans les exécutions contrôlées, et D-12 accepte l’une ou l’autre transaction comme victime.
- Le timeout de verrouillage D-15 est réglé par `SET SESSION innodb_lock_wait_timeout` sur la seule connexion victime, puis restauré ; le serveur partagé n’est ni arrêté ni reconfiguré globalement.
- D-14 tue uniquement la connexion SQL dédiée du worker victime avec `KILL CONNECTION` depuis la connexion parente ; les sessions du témoin et du parent restent ouvertes et sont vérifiées. D-14 ne valide pas un transport SMTP réel et ne prétend pas qu’un arrêt de processus annule un envoi réseau déjà commencé.
- Les tests D ne supposent ni Redis ni table SQL de coordination ; les barrières sont temporaires et supprimées à la fin du scénario. Les temps de lock wait/timeout sont bornés par le profil et les workers sont arrêtés en cas d’échec de synchronisation.
- Le harnais ne remplace pas une validation de production : il démontre les transactions sur MySQL 8.4 et MariaDB 11.4 avec InnoDB, dans la base dédiée `rh_c2me_test`, sans preuve de livraison SMTP réelle ni de disponibilité opérationnelle d’un serveur de production.

### 27.6 Commandes STANDARD et STRESS

Depuis `docs/sql-integration-tests.md` (préflight, tests simples, concurrence et transactions) :

```powershell
$env:SQL_CONCURRENCY_PROFILE = 'standard'
vendor\bin\pest --configuration=phpunit.mysql.xml --testsuite=SqlTransactions --do-not-cache-result
vendor\bin\pest --configuration=phpunit.mariadb.xml --testsuite=SqlTransactions --do-not-cache-result

$env:SQL_CONCURRENCY_PROFILE = 'stress'
vendor\bin\pest --configuration=phpunit.mysql.xml --testsuite=SqlTransactions --do-not-cache-result
vendor\bin\pest --configuration=phpunit.mariadb.xml --testsuite=SqlTransactions --do-not-cache-result
```

Le profil STANDARD est exécuté en CI dans le job `sql-integration` après `SqlConcurrency`. Le profil STRESS reste local ou manuel ; il utilise les variables bornées communes `SQL_CONCURRENCY_*` décrites dans [`docs/sql-integration-tests.md`](sql-integration-tests.md).

## 28. Validation réelle Redis, queue, SMTP, chiffrement, charge et incidents (sous-lot 5, étape E)

L’étape E ajoute la suite dédiée `tests/Integration/Notifications/Infrastructure` exécutée par la suite PHPUnit `SqlInfrastructure` des configurations MySQL et MariaDB. Elle réutilise le harnais multi-processus C/D (`ScenarioContext`, `WorkerProcess`, `WorkerEntryPoint`, `SqlStatementProbe`) et n’introduit aucune modification des services métier, transitions, migrations, règles de retry, d’idempotence, de chiffrement ou de SMTP.

### 28.1 Architecture Redis, queue et workers

- Redis est utilisé avec le client `phpredis` et un conteneur temporaire isolé, sans volume persistant. En local, le conteneur de validation est `rc246-redis-e-validation` sur `127.0.0.1:36379` avec le label `rh-c2me.test.role=notifications-e-redis` ; en CI, `E_REDIS_CONTAINER` reçoit l’identifiant du service Redis du job (`${{ job.services.redis.id }}`), ce service portant le même label. `RedisServiceControl` inspecte le conteneur (existence, identifiant, état, label, port publié), compare le `run_id` Redis du conteneur à celui de la connexion de test et refuse avant toute action `FLUSHDB`, arrêt ou redémarrage si l’isolation n’est pas démontrée. Seul ce conteneur de test est arrêté, redémarré ou vidé par ce contrôle.
- La connexion de queue validée est la connexion Laravel `redis` réelle, avec la file dédiée `notifications-e` (`REDIS_QUEUE`). Les bases Redis 0 (queue) et 1 (cache) sont vidées avant et après chaque test, uniquement après vérification de l’isolation Redis ; aucun driver `sync`, fake ou mock n’est utilisé dans cette suite.
- Un worker réel est lancé via `tests/Support/Infrastructure/queue-worker.php`, qui exécute `php artisan queue:work` avec la connexion `redis`, la file `notifications-e`, `--tries=1`, `--timeout=60`, `--sleep=0`, `--memory=256` et `--stop-when-empty`. Le wrapper mesure uniquement les événements réels (`JobProcessing`, `JobProcessed`, `JobFailed`, `JobExceptionOccurred`), la mémoire et les erreurs SQL capturées par `SqlStatementProbe`.
- Paramètres validés : `queue.connections.redis.retry_after = 90` s, timeout worker et job `60` s (`#[Timeout(60)]`, `#[Tries(1)]`), timeout SMTP configurables (par défaut 10 s dans le harnais, 30 s en exploitation), `notifications.dispatch.reservation_seconds = 900` s. La cohérence attendue est `mail timeout < worker timeout < retry_after` ; E-22 vérifie les valeurs 2 s, 60 s et 90 s.
- Les réservations de dispatch sont persistées dans `notification_distributions` (`dispatch_reserved_until`, `last_dispatched_at`, `dispatch_count`). Un doublon de job est absorbé par la revendication atomique et le claim token : un seul claim effectif, une seule tentative et un seul effet métier par distribution.
- Le mutex du scheduler est testé avec le store Redis réel (`schedule_lock_store = redis`, `on_one_server = true`). L’indisponibilité Redis rend l’échec de verrouillage identifiable (`RedisException`) sans fallback distribué fictif (E-08). L’expiration du mutex est provoquée uniquement par un TTL Redis contrôlé sur le verrou de test, sans modifier la durée métier (E-09).
- En cas de perte ou d’interruption Redis pendant une réservation, la distribution reste persistée en SQL ; la maintenance récupère les réservations expirées (`dispatchDue`) et republie le job dans Redis sans faux succès. Une interruption pendant la consommation ne crée pas de second effet métier : la finalisation SQL reste corrélée au seul envoi effectif (E-02, E-03, E-06, E-10, E-33, E-37).

### 28.2 SMTP réel, Mailpit et serveur programmable

- Mailpit réel reçoit les messages Laravel via SMTP sur un port dédié (`127.0.0.1:33125` en local ; `33125:1025` en CI) et expose l’API HTTP (`127.0.0.1:33126` ; `33126:8025`). Les tests vérifient le comptage des messages reçus (`total`), les métadonnées, le `Message-ID` et la référence fournisseur.
- Le serveur SMTP programmable PHP dédié (`tests/Support/Infrastructure/programmable-smtp-server.php`) est lancé dans un processus séparé sur un port local libre. Il couvre les réponses `4xx` (préfixe `4.0.0`), `5xx` (préfixe `5.0.0`), la connexion refusée, le délai avant réponse, la coupure pendant DATA, l’acceptation suivie d’une perte de réponse et la réponse lente. Il journalise uniquement des métadonnées synthétiques.
- Pour E-17, le serveur programmable en mode `accept_then_disconnect` relaie le message brut effectivement reçu à Mailpit avant de couper la réponse au worker. Le comptage Mailpit est donc réel pour les deux scénarios E-17 et E-18 : E-17 vérifie qu’un message est présent dans Mailpit malgré l’absence d’accusé reçu par le worker, et que la maintenance ne le renvoie jamais ; E-18 tue un worker réel après acceptation Mailpit, détecte la tentative stale et la réconcilie en `uncertain` sans second message.
- Classification observée : `4xx` → `temporary` avec `retry_pending`, `next_attempt_at` persisté, compteur et job retardé ; `5xx` → `definitive` avec `definitive_failed` sans reprise ; toute `TransportException` ambiguë (connexion refusée avant envoi, timeout, coupure, perte de réponse) → `uncertain` avec `transport_ambiguous` et aucun retry automatique. Le système ne prétend jamais qu’une acceptation distante est annulée par un rollback SQL ou un fencing.
- La référence fournisseur `provider_reference` est persistée uniquement lorsqu’un identifiant est effectivement retourné par le transport. Avec Mailpit, l’identifiant du message effectivement reçu est retrouvé dans la réponse SMTP et comparé à `notification_attempts.provider_reference` ; aucune référence synthétique n’est inventée (E-11, E-21).
- Limite explicite de fencing SMTP : un ancien token SQL ne peut plus finaliser la distribution ni la tentative, mais ne peut pas annuler un message déjà accepté par un serveur SMTP externe (E-19). Mailpit conserve la trace du message accepté ; la distribution reste `uncertain`.

### 28.3 Chiffrement et rotation avec clés temporaires

- Le harnais utilise exclusivement des clés temporaires dérivées de `InfrastructureEnvironment::testAppKey()` (octets de test synthétiques). Aucune clé de production, aucun payload déchiffré et aucune clé ne sont écrits dans les rapports.
- E-23 à E-32 vérifient l’enveloppe versionnée `c2me-notification-payload` (`version = 1`), l’absence de clair dans les colonnes chiffrées, le déchiffrement des payloads historiques avec `APP_PREVIOUS_KEYS`, le remplacement de la clé principale, plusieurs clés précédentes, l’échec fermé en cas de clé absente ou mal formée, le refus d’une version d’enveloppe inconnue et d’un payload corrompu.
- La rotation ne modifie pas les règles métier de `NotificationKeyRing` ou de `NotificationPayloadCipher`. Les empreintes et l’idempotence restent cohérentes après rotation (E-31) ; une nouvelle demande utilise la clé courante tandis que les données historiques restent déchiffrables avec le trousseau explicitement configuré (E-32, E-38).

### 28.4 Tests de charge STANDARD et métriques

Les cibles exécutées sont 100 demandes/4 workers, 500 demandes/8 workers et 1000 demandes/16 workers, uniquement en profil `STANDARD`, sur chaque combinaison PHP 8.4/8.5 × MySQL 8.4/MariaDB 11.4. Le canal e-mail réel vers Mailpit est utilisé afin de disposer d’un accusé externe vérifiable et d’éviter de confondre la charge avec le défaut interne concurrent décrit ci-dessous. Chaque demande est enregistrée dans le registre SQL réel, chaque job est publié dans Redis et consommé par de vrais workers ; un job dupliqué supplémentaire est publié volontairement pour mesurer son absorption (un seul effet métier, un seul message accepté par demande).

Mesures collectées dans le JSON `E-LOAD-*` :

- `creation_ms` : durée du `dispatch()` hors callbacks de publication Redis mesurés ; `publication_ms` : durée cumulée des événements `JobQueueing`→`JobQueued` (et du push du doublon) ; `dispatch_total_ms` : durée totale de la phase de dispatch ;
- `queue_wait_ms` : délai entre la fin du dispatch et le premier `JobProcessing` observé par les workers ; `execution_ms` : intervalle entre le premier `JobProcessing` et le dernier `JobProcessed` ;
- `finalization_ms_total` / `finalization_ms_average` : durée SQL cumulée/moyenne des `UPDATE` de finalisation réussie (`notification_distributions` et `notification_attempts`) mesurée dans le wrapper worker par `QueryExecuted` ;
- `end_to_end_ms`, `throughput_requests_per_second`, mémoire maximale et totale des workers, nombre de jobs publiés/consommés, doublons absorbés, retries, distributions `uncertain`, erreurs SQL (`probe_errors`), exceptions worker, messages acceptés par Mailpit ;
- `accepted_messages` utilise le delta de `RuntimeStats.SMTPAccepted` de Mailpit, ce qui reste exact même si Mailpit a une rétention limitée (`--max` par défaut 500) ; `retained_messages` indique le nombre encore conservé par l’API. `smtp_rejected_messages` est vérifié à zéro. La référence fournisseur unique et le nombre d’essais réussis sont contrôlés en SQL.
- Après la charge, un job interne de sonde est injecté puis perdu du Redis, sa réservation est expirée et la maintenance le récupère ; `recovery_ms` mesure cette récupération après incident.

Les résultats détaillés par moteur et version PHP sont consignés dans [`docs/sql-integration-tests.md`](sql-integration-tests.md), chapitre 10, avec les valeurs observées lors des validations locales. Les durées locales MySQL sont dominées par la latence de synchronisation disque de Docker Desktop sous Windows ; elles ne doivent pas être lues comme un benchmark de production.

### 28.5 Incidents combinés E-33 à E-40

| Scénario | Objet et vérifications |
|---|---|
| E-33 | Redis indisponible avant publication puis rétabli : les distributions restent `planned` sans réservation active, la maintenance republie trois jobs et un worker réel les finalise tous une fois. |
| E-34 | SMTP indisponible puis rétabli : seul `retry_pending` est repris après restauration ; l’état `uncertain` reste protégé et n’est pas renvoyé ; un seul message Mailpit accepté. |
| E-35 | Worker tué pendant l’exécution après marqueur `execution_started_at` : la tentative stale est réconciliée en `uncertain`, sans faux succès ni renvoi. |
| E-36 | SQL indisponible pendant la finalisation d’un worker après acceptation Mailpit : aucun succès fictif n’est persisté, la maintenance réconcilie en `uncertain` et Mailpit conserve exactement un message. |
| E-37 | Redis et worker interrompus ensemble : la distribution en cours devient `uncertain` sans renvoi, la distribution persistée encore `planned` est republiée par la maintenance et consommée exactement une fois. |
| E-38 | Rotation de clé entre deux lots de 20 demandes e-mail sous charge de 4 workers : les 40 payloads ancien/nouveau sont déchiffrés, 40 distributions réussissent et 40 messages sont acceptés par Mailpit. |
| E-39 | Queue saturée par un dispatch massif de 100 demandes internes puis vidage de Redis : les réservations SQL restent cohérentes, la maintenance republie les 100 jobs et le worker les finalise tous sans perte silencieuse. |
| E-40 | Workers réels et maintenance exécutés simultanément sur 40 demandes e-mail et une distribution stale : les 40 vivantes réussissent, la stale est réconciliée en `uncertain`, Mailpit compte 40 messages (aucun renvoi de la stale). |

### 28.6 Défaut de concurrence découvert pendant l’étape E, correction ciblée et validation

#### 28.6.1 Défaut historique constaté

Conformément aux consignes initiales de l’étape E, le défaut suivant a d’abord été documenté sans modification du code métier, des migrations, des transitions ou des règles de retry. L’historique est conservé ci-dessous ; il est désormais corrigé par la correction ciblée décrite en 28.6.2.

- **Composant concerné** : canal interne `App\Shared\Notifications\Channels\IdempotentDatabaseChannel` (parcours `NotificationChannelExecutor::sendInternal()`), avec `NotificationDistributionProcessor` et `NotificationFailureClassifier` en aval.
- **Scénario reproductible** : E-07 (`test_e07_multiple_real_redis_workers_consume_without_duplicates`) avec 24 demandes internes, 4 workers Laravel réels sur la queue Redis réelle, MySQL 8.4 ou MariaDB 11.4. Commande : `vendor\bin\pest --configuration=phpunit.mysql.xml --testsuite=SqlInfrastructure --filter=QueueRedisInfrastructureTest --do-not-cache-result` (ou `phpunit.mariadb.xml` avec le port MariaDB de test). Les scénarios E-10 et E-04 manifestaient le même défaut lorsque plusieurs workers internes traitent des distributions distinctes en parallèle (E-04 pouvait passer selon l’ordonnancement).
- **Comportement attendu** : toutes les distributions internes concurrentes réussissent une seule fois, avec une tentative et une notification native par distribution, sans deadlock SQL.
- **Comportement historique observé** : les workers consommaient bien tous les jobs Redis (sortie code 0, `failed_jobs = 0`, `exception_count = 0`), mais la sonde SQL observait des deadlocks InnoDB `SQLSTATE 40001` / code natif `1213` sur l’insertion `INSERT INTO notifications`. Le classifieur transformait l’erreur en `internal/persistence_failure`, puis le processeur, après le marqueur d’exécution, finalisait la distribution en `uncertain` sans notification native ni retry automatique. Le déclenchement était non déterministe selon l’ordonnancement des workers : exemples mesurés en MySQL 8.4.11 : E-04 `1 succeeded / 1 uncertain`, `1` deadlock ; E-07 `15 succeeded / 9 uncertain`, `9` deadlocks, `24` tentatives, `15` notifications, `0` job Laravel en échec ; E-10 `7 succeeded / 9 uncertain`, `9` deadlocks. Sur la matrice initiale MySQL 8.4.13 / MariaDB 11.4.14, E-07 avait varié de `15 succeeded / 9 uncertain` à `24 succeeded / 0 uncertain` et E-10 de `7 succeeded / 9 uncertain` à `16 succeeded / 0 uncertain` selon l’exécution ; E-04 avait échoué dans certaines exécutions (`1 succeeded / 1 uncertain`) et réussi dans d’autres. Les échecs étaient reproductibles sur MySQL 8.4 et MariaDB 11.4, avec PHP 8.4 et PHP 8.5, dès que le chevauchement des insertions provoquait le cycle de verrous.
- **Cause technique historique** : l’ordre de verrouillage du canal interne exécutait `SELECT ... FOR UPDATE` sur une ligne de `notifications` inexistante (identifiant UUID aléatoire) avant l’insertion. Sous `REPEATABLE READ`, InnoDB posait des verrous de gap autour de la clé primaire ; les transactions concurrentes qui inséraient ensuite leurs UUID aléatoires dans la même table se bloquaient mutuellement (`40001`/`1213`) au niveau de `INSERT INTO notifications`. La sonde de test capture le code moteur avant que le service ne masque l’exception.
- **Conséquences historiques** : sous workers internes concurrents, des notifications internes pouvaient être perdues fonctionnellement et marquées `uncertain` à tort, sans reprise automatique ; les jobs Redis étaient pourtant tous consommés et `failed_jobs` restait vide. Aucune correction n’avait été appliquée dans l’étape E initiale et aucun commit de l’étape E n’avait été créé tant que ce défaut bloquait l’acceptation. E-07 et E-10 reproduisaient le défaut, E-04 pouvait échouer selon l’ordonnancement ; ces tests émettaient les métriques SQL observées avant leurs assertions en échec.

#### 28.6.2 Correction ciblée réalisée

La correction a été livrée par le commit local `9a30a670e63af07accbcca2e6ebab0414c0d3add`, limité au canal interne `IdempotentDatabaseChannel` et à ses tests.

- **Insertion directe** : le verrouillage préalable d’une notification inexistante a été supprimé. Le canal verrouille toujours la distribution puis la tentative et vérifie le fencing (`claim_token`, statut, numéro de tentative et `execution_started_at`) avant d’exécuter l’insertion.
- **Savepoint Laravel** : l’insertion est tentée dans une transaction imbriquée `DB::transaction()` qui crée un savepoint sur MySQL/MariaDB et SQLite. En cas de violation unique, seul ce savepoint est annulé ; la transaction externe, les verrous distribution/tentative et le fencing restent actifs.
- **Collision stricte** : seule une collision désignant la clé primaire attendue entre dans le chemin de récupération (`notifications.PRIMARY` sur MySQL/MariaDB, colonnes `['id']` sur SQLite). Une violation d’un autre index unique est propagée.
- **Relecture courante** : après le rollback du savepoint, la notification existante est relue avec `sharedLock()` (`LOCK IN SHARE MODE`), donc en lecture courante sans dépendre d’un snapshot `REPEATABLE READ` ancien. Elle est validée avec `assertExistingMatches()` ; une notification divergente produit `internal_idempotency_conflict` et n’est jamais écrasée.
- **Erreurs conservées** : les deadlocks InnoDB, timeouts de verrouillage, pertes de connexion et erreurs SQL génériques ne sont jamais assimilés à une collision d’idempotence. Aucun changement n’a été apporté à `NotificationFailureClassifier`, au processeur, aux transitions, aux retries, aux migrations ou aux règles SMTP.
- **Preuves transactionnelles** : `InternalChannelTransactionTest` vérifie sur MySQL 8.4 et MariaDB 11.4, avec PHP 8.4 et PHP 8.5, la relecture courante malgré un snapshot `REPEATABLE READ` antérieur, le maintien des verrous distribution/tentative après rollback du savepoint (timeout `1205` observé depuis une connexion indépendante), le refus d’une collision divergente, le rejet d’un autre index unique, la non-récupération d’un timeout, d’un deadlock InnoDB contrôlé et d’une perte réelle de connexion.

#### 28.6.3 Validation de la correction et limites

- **E-04** : 2 distributions, 2 tentatives, 2 notifications, 0 `uncertain`, 0 deadlock sur MySQL 8.4 et MariaDB 11.4.
- **E-07** : 24 distributions, 24 tentatives, 24 notifications, 0 `uncertain`, 0 deadlock et 0 job échoué sur MySQL 8.4 et MariaDB 11.4.
- **E-10** : 16 distributions, 16 tentatives, 16 notifications, 0 `uncertain`, 0 deadlock sur MySQL 8.4 et MariaDB 11.4.
- Les scénarios E-04, E-07 et E-10 ont été répétés cinq fois sur chacune des quatre combinaisons PHP 8.4/8.5 × MySQL 8.4/MariaDB 11.4 (60 exécutions ciblées réussies), puis la suite d’infrastructure E complète a été exécutée sur les quatre combinaisons.
- La validation locale complète couvre les scénarios SQL et E réels sur les deux moteurs et les deux versions PHP ; elle ne remplace pas une validation de production et ne démontre pas les résultats GitHub Actions tant que le workflow n’est pas poussé. Les limites intrinsèques du fencing SMTP et de la rétention Mailpit décrites ci-dessus restent inchangées.
