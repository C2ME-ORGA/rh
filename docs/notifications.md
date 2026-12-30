# Notifications — service transverse

> **Périmètre RC-246 — LOT 2** : distribution effective des canaux publics `internal` et `email` via Laravel Notifications, Mail et Queue. Le registre SQL technique, le chiffrement persistant, l’idempotence persistante, les reprises et la réconciliation restent hors périmètre et sont reportés au LOT 3.

## 1. Objet

Le domaine partagé `App\Shared\Notifications` fournit aux domaines producteurs un point d’entrée unique pour demander une distribution de notification, sans dépendre de Laravel Mail, des Jobs, des modèles internes ou des détails de stockage.

Les responsabilités sont séparées ainsi :

| Composant | Rôle |
|---|---|
| `Contracts\NotificationDispatcher` | Contrat public unique ; seul point d’entrée pour les domaines |
| `Services\LaravelNotificationDispatcher` | Implémentation Laravel et orchestration du cas d’usage |
| `Channels\NotificationMessage` | Notification Laravel native portant la demande et ses canaux |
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

Au LOT 2, `dispatch()` :

1. valide le producteur ;
2. vérifie la disponibilité de configuration de tous les canaux demandés ;
3. résout l’utilisateur destinataire à partir de `userId` ;
4. pour le canal `email`, résout et valide l’adresse e-mail du destinataire puis contrôle la représentation canonique de la demande ;
5. planifie la notification Laravel native après validation de la transaction métier ;
6. retourne un résultat `Accepted` décrivant les distributions planifiées.

Les domaines producteurs ne manipulent jamais directement les classes Laravel Notification, Mail ou les jobs internes.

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

- résolution du `User` par `NotificationRecipientResolver` à partir de `NotificationRecipientData::$userId` ;
- notification native `NotificationMessage` envoyée au modèle `User` via sa relation `Notifiable::notifications()` ;
- canal Laravel `database` uniquement ;
- aucun chiffrement ni registre technique parallèle n’est introduit au LOT 2.

La migration native `database/migrations/2026_12_19_000001_create_notifications_table.php` crée la table `notifications` standard Laravel (`id` UUID, `type`, relation polymorphe `notifiable`, `data`, `read_at`, timestamps).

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

Le contenu est stocké en texte brut. Les valeurs doivent être échappées au moment de leur affichage (par exemple avec l’échappement Blade `{{ }}`) ; le service ne produit aucun HTML interne.

### 4.2 Isolation

Le stockage natif Laravel associe chaque notification au modèle `User` destinataire via la relation polymorphe `notifiable`. La relation `$user->notifications()` ne retourne que les notifications de cet utilisateur : aucune notification n’est visible par un autre utilisateur.

### 4.3 Destinataire inexistant

Si le `userId` ne correspond à aucun utilisateur, la distribution est refusée avant toute mise en queue avec `NotificationRecipientUnavailableException` et un message générique.

## 5. Fonctionnement réel du canal e-mail

Le canal `email` utilise Laravel Notifications et le canal Laravel `mail` :

- l’adresse destinataire est toujours résolue depuis le modèle `User` correspondant au `userId` logique ;
- aucune adresse libre, aucun `CC`/`BCC`, aucune pièce jointe et aucun HTML arbitraire ne sont acceptés depuis le contrat ;
- la notification native utilise `MailMessage` avec le thème e-mail C2ME existant `c2me` (`resources/views/vendor/mail/html/themes/c2me.css`) ;
- Laravel génère automatiquement une version HTML responsive et une version texte exploitable à partir du même message Markdown natif.

### 5.1 Résolution et validation de l’adresse

L’adresse est lue sur le modèle `User`, normalisée par suppression des espaces en début/fin et passage en minuscules, puis validée (`FILTER_VALIDATE_EMAIL`, longueur maximale 254 caractères, absence de caractères de contrôle ou d’espaces internes).

Si l’adresse est absente, vide ou invalide, la distribution est refusée avec `NotificationRecipientUnavailableException`. Le message d’erreur est générique et ne contient jamais l’adresse, l’identifiant utilisateur ou une donnée RH.

La règle canonique de `NotificationRequestFingerprint::canonicalPayload()` est vérifiée avec l’adresse normalisée pour le canal `email`. Au LOT 2, cette vérification garantit la conformité de la demande ; aucune unicité ni déduplication persistante n’est encore appliquée.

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

Au LOT 2, la clé est validée par le DTO mais aucune unicité persistante `(producer, idempotency_key)` n’est encore appliquée : deux demandes identiques restent deux distributions distinctes. `NotificationIdempotencyConflictException` et `NotificationRequestOutcome::Existing` ne sont pas encore produits par le service.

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

Dans les deux canaux, la notification native `NotificationMessage` implémente `ShouldQueue` et `ShouldQueueAfterCommit`.

- Les distributions passent par une notification Laravel marquée `ShouldQueue` : la mise en queue respecte la configuration existante `config/queue.php` (connexion par défaut `QUEUE_CONNECTION` et nom de queue de la connexion). Le service ne force ni nouvelle connexion Redis, ni nouveau nom de queue, ni worker dédié.
- Le driver `sync` n’est accepté qu’en environnement `testing`, pour les deux canaux. Hors `testing` (production et préproduction), `sync` est refusé pour `internal` comme pour `email` afin d’éviter toute distribution synchrone dans le processus métier.
- Laravel Notifications crée une tâche `SendQueuedNotifications` par canal demandé. Avec les canaux `internal` et `email`, deux tâches sont mises en queue.
- En environnement de test, `QUEUE_CONNECTION=sync` et `MAIL_MAILER=array` permettent une exécution contrôlée du parcours complet sans transport réel.
- Une configuration de queue absente, vide, `null` ou invalide, un driver `sync` hors tests, ou pour le driver `database` une connexion ou une table de queue absente/inaccessible, rendent les canaux indisponibles avant toute mise en queue.

### 7.1 Prérequis d’exploitation des workers

La mise en queue n’équivaut pas à la livraison. En production et en préproduction, un worker de queue Laravel doit consommer la connexion et les files configurées, par exemple via `php artisan queue:work` (ou un gestionnaire de processus supervisé selon l’infrastructure existante). Sans worker actif, les tâches restent en attente et aucune notification interne n’est écrite ni aucun e-mail n’est envoyé.

Les migrations Laravel, dont `create_notifications_table`, doivent avoir été appliquées sur la base cible avant d’activer le canal `internal`. Le canal `email` nécessite un mailer opérationnel (par exemple SMTP) et une adresse d’expédition valide. La configuration locale ou de test (`array`/`sync`) ne prouve pas le bon fonctionnement d’un transport réel.

## 8. Respect des transactions et dispatch après commit

La distribution est planifiée via `DB::afterCommit()` et la notification porte `ShouldQueueAfterCommit`.

- Tant que la transaction métier n’est pas validée, aucune tâche n’est mise en queue, aucune notification interne n’est écrite et aucun e-mail n’est envoyé.
- Si la transaction métier est annulée (`rollBack()`), la distribution planifiée n’est jamais exécutée.
- Après validation de la transaction, la notification est mise en queue et traitée selon la configuration de queue.
- Si la mise en queue échoue après validation, l’opération métier déjà commitée n’est pas annulée. L’erreur est remontée sous forme d’un `RuntimeException` au message générique (`La distribution de la notification a échoué.`) sans exposer le contenu, les adresses ni les secrets de configuration.

Le dispatch ne participe pas à la transaction métier : une erreur de notification ne doit pas annuler une opération déjà validée.

## 9. Canaux indisponibles et erreurs de distribution

Avant toute acceptation, `Support\NotificationChannelAvailability` détecte les prérequis de chaque canal demandé :

- **Queue commune** : configuration `queue.default` valide et utilisable. Le driver `sync` n’est autorisé qu’en environnement `testing` et est refusé hors tests pour `internal` et `email`. Pour le driver `database`, la connexion effective utilisée par Laravel (`queue.connections.<nom>.connection`, ou connexion base de données par défaut lorsqu’elle n’est pas renseignée) et la table configurée (`queue.connections.<nom>.table`) doivent exister et être accessibles sur cette connexion ; une connexion explicitement configurée absente, invalide ou inaccessible, ou une table absente, rend la queue indisponible.
- **Chaînes de queue composites** : un driver `failover` est disponible dès qu’au moins une de ses destinations configurées est opérationnelle, récursivement pour les configurations imbriquées, conformément à `FailoverQueue` qui essaie les connexions jusqu’à la première réussie et permet le basculement vers une destination secondaire. Le driver `roundrobin` n’est pas un driver de queue supporté par Laravel 13 installé : aucun connecteur `roundrobin` n’est enregistré par `QueueServiceProvider` (il n’existe que pour les transports mail) ; une connexion de queue de driver `roundrobin` est donc considérée indisponible même si ses destinations sont valides, y compris dans une configuration imbriquée. Un `failover` contenant un `roundrobin` reste disponible s’il possède une autre destination opérationnelle.
- **Canal interne** : connexion base de données configurée, table `notifications` accessible et présente, configuration de queue utilisable.
- **Canal e-mail** : configuration de queue utilisable, `mail.default` désignant un mailer configuré avec un transport réellement livrant, adresse `mail.from.address` valide. Les transports `log` et `null` sont refusés ; `array` n’est accepté qu’en environnement `testing` ; `smtp` exige un hôte non vide et un port valide ; pour les mailers uniquement, les chaînes `failover`/`roundrobin` sont vérifiées récursivement.

Si un canal demandé est indisponible, la demande entière est refusée avant toute mise en queue avec `NotificationChannelUnavailableException`. Le message ne cite que les valeurs publiques des canaux (`internal`, `email`) et n’expose jamais les noms de transports, hôtes, connexions, tables, détails SQL, identifiants ou mots de passe SMTP.

Le contrôle de disponibilité est un contrôle préalable de configuration et d’existence : il vérifie notamment la table de queue `database` sur la connexion configurée, mais ne garantit ni la disponibilité permanente du backend de queue ou du transport, ni la réussite d’une distribution ultérieure. Il distingue :

- **indisponibilité de configuration** : `NotificationChannelUnavailableException`, avant acceptation ;
- **erreur de distribution** (échec de mise en queue ou échec ultérieur du worker) : erreur technique non présentée comme un succès de livraison. Au LOT 2, aucun mécanisme de reprise métier automatique ni de suivi persistant n’est mis en place.

## 10. Résultat du dispatch et sémantique de livraison

`dispatch()` retourne un `NotificationRequestResultData` avec :

- `requestId` : UUID généré pour la demande ;
- `outcome` : `NotificationRequestOutcome::Accepted` ;
- `distributions` : une `NotificationDistributionData` par canal demandé, avec un identifiant UUID, le canal public, le statut `Planned`, `attempts = 0`, `createdAt` renseigné et `lastAttemptAt`/`processedAt` nuls.

Le statut `Planned` signifie que la demande a été acceptée et planifiée pour une distribution asynchrone après commit. Il ne confirme pas que le worker a traité la tâche ni que l’e-mail a été délivré au destinataire final. Les statuts `Succeeded`, `RetryPending`, `DefinitiveFailed` et `Uncertain` nécessiteront le registre technique et le suivi persistant du LOT 3 ; ils ne sont pas produits au LOT 2.

De même, `NotificationRequestOutcome::Existing` et `NotificationIdempotencyConflictException` ne sont pas encore émis faute de registre persistant.

## 11. Confidentialité et responsabilités

Le service impose les garanties structurelles suivantes :

- aucun champ de métadonnées arbitraires ;
- aucune pièce jointe ;
- aucun CC/BCC ;
- aucun HTML arbitraire ;
- aucune adresse e-mail libre fournie par le domaine ;
- destinataire logique uniquement ;
- aucune donnée sensible destinée à être journalisée ou exposée dans les exceptions ;
- contenu e-mail HTML échappé par le rendu Laravel, version texte fournie ;
- payload interne limité aux champs du contrat de contenu.

Le domaine producteur reste responsable de la pertinence et de la confidentialité du contenu métier, ainsi que de la légitimité métier du destinataire. Le service ne contrôle pas les règles métier d’autorisation et ne doit pas recevoir de données médicales, bancaires, salariales ou confidentielles dans les notifications générales.

## 12. Limites du LOT 2

- Aucun registre SQL technique des distributions.
- Aucune persistance des identifiants de demande/distribution ni des statuts réels de traitement.
- Aucune idempotence persistante, aucune unicité `(producer, idempotency_key)`, aucune gestion de `Existing` ou de conflit.
- Aucun chiffrement persistant des contenus ou des adresses e-mail.
- Aucun suivi persistant de l’état `Uncertain`, aucun retry métier, aucune reprise automatique, aucune réconciliation des distributions orphelines.
- Aucune commande d’administration de reprise.
- Aucun centre de notifications, aucune interface Filament/Livewire de consultation, aucune préférence utilisateur.
- Le contenu des tâches en queue reste celui du mécanisme natif Laravel ; l’exploitation doit protéger la file et les journaux selon les règles de sécurité de l’infrastructure existante.
- Le contrôle de disponibilité ne garantit pas la disponibilité permanente du backend de queue ni du transport ; un échec du worker SMTP ou de la queue est traité par les mécanismes Laravel (jobs échoués), sans stratégie métier de reprise au LOT 2.

## 13. Périmètre reporté au LOT 3

Les responsabilités suivantes sont réservées au LOT 3 et ne sont pas implémentées ici :

- registre SQL technique dédié et migrations associées ;
- chiffrement persistant des contenus et des adresses e-mail ;
- idempotence persistante et unicité `(producer, idempotency_key)` ;
- gestion des conflits d’idempotence et `NotificationRequestOutcome::Existing` ;
- suivi persistant des distributions, y compris les états `Uncertain` ;
- reprise automatique des distributions échouées et réconciliation des distributions orphelines ;
- commandes d’administration de reprise.

### Rotation de `APP_KEY`

L’empreinte HMAC de `NotificationRequestFingerprint::forRequest()` et les futurs payloads/adresses chiffrés dépendront de `APP_KEY`. Une rotation rendra les données existantes indéchiffrables et les empreintes non reproductibles. Au LOT 2, aucune donnée n’est persistée dans un registre et aucune rotation automatique n’est prévue ; la procédure d’exploitation devra être précisée avec le LOT 3.
