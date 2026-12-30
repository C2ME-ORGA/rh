# Notifications — service transverse

> **Périmètre RC-246 — LOT 1** : socle technique et contrat public. Les canaux de distribution, les jobs, le registre SQL, le chiffrement effectif des données persistées, l’idempotence persistante et les reprises sont hors périmètre de ce lot.

## 1. Objet

Le domaine partagé `App\Shared\Notifications` fournit aux domaines producteurs un point d’entrée unique pour demander une distribution de notification, sans dépendre de Laravel Mail, des Jobs, des modèles internes du registre ou des détails de stockage.

Les responsabilités sont séparées ainsi :

| Composant | Rôle |
|---|---|
| `Contracts\NotificationDispatcher` | Contrat public unique ; seul point d’entrée pour les domaines |
| `Services\LaravelNotificationDispatcher` | Implémentation Laravel et orchestration du cas d’usage |
| `Support\NotificationProducerValidator` | Contrôle technique des producteurs autorisés |
| `Support\NotificationRequestFingerprint` | Calcul de l’empreinte canonique d’une demande |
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

Le contrat ne présente aucun canal comme opérationnel tant que celui-ci n’est pas livré. Dans le LOT 1, l’implémentation valide le producteur puis refuse explicitement la demande avec `NotificationChannelUnavailableException`, car aucun canal n’est encore disponible.

## 3. Canaux publics

Les seules valeurs publiques sont :

- `internal` : notification interne ;
- `email` : notification par e-mail.

Les noms techniques Laravel (`database`, `mail`) ne font pas partie du contrat public. La future correspondance sera strictement interne au service :

| Valeur publique | Canal Laravel interne |
|---|---|
| `internal` | `database` |
| `email` | `mail` |

## 4. Domaines producteurs

Chaque demande porte un `NotificationProducerData` explicite. Le code producteur suit une convention technique stable :

- minuscules ASCII uniquement ;
- longueur maximale : 64 caractères ;
- format : `^[a-z][a-z0-9]*(?:[._-][a-z0-9]+)*$` ;
- appartenance obligatoire à la liste blanche `config/notifications.php` (`notifications.producers`).

Producteurs autorisés au LOT 1 :

`employees`, `contracts`, `social_rules`, `planning`, `sites`, `time_tracking`, `leave`, `travel`, `payroll_preparation`, `documents`.

Un producteur inconnu est rejeté avec `NotificationProducerNotAllowedException`. Aucun producteur arbitraire n’est accepté.

## 5. Demande et règles de validation

`NotificationRequestData` porte :

- le domaine producteur ;
- la clé d’idempotence ;
- le type technique de notification ;
- le destinataire logique ;
- les canaux demandés ;
- le contenu contrôlé.

### 5.1 Clé d’idempotence

- longueur : 8 à 191 caractères ;
- caractères autorisés : alphanumériques ASCII, `.`, `:`, `-`, `_` ;
- commence et finit par un caractère alphanumérique.

### 5.2 Type de notification

- longueur maximale : 100 caractères ;
- segments minuscules séparés par des points, par exemple `employees.contract_expiring` ;
- chaque segment commence par une lettre minuscule et contient lettres minuscules, chiffres ou underscore.

### 5.3 Destinataire logique

Le destinataire est exclusivement un identifiant utilisateur positif (`NotificationRecipientData::$userId`). Aucune adresse e-mail libre, aucun modèle Eloquent et aucun destinataire arbitraire ne sont acceptés par le contrat.

### 5.4 Canaux

La liste des canaux est non vide, sans doublon, et ne contient que des valeurs `NotificationChannel` (`internal`, `email`).

### 5.5 Contenu

`NotificationContentData` accepte exclusivement :

- `title` : texte UTF-8 non vide, 160 caractères maximum, sans caractère de contrôle ;
- `body` : texte UTF-8 non vide, 4 000 caractères maximum, retours ligne autorisés, autres caractères de contrôle interdits ;
- `actionLabel` et `actionUrl` : optionnels et fournis ensemble ;
  - libellé : 100 caractères maximum ;
  - URL : HTTP(S) valide sans identifiants intégrés ou chemin interne commençant par `/`, sans `//` initial ni antislash, 2 048 caractères maximum.

Le contenu est du texte brut destiné à être échappé au rendu. Aucun champ de métadonnées libres, pièce jointe, CC/BCC ou HTML arbitraire n’existe dans le contrat.

## 6. Idempotence

La future unicité persistante sera fondée sur le couple :

`producer + idempotency_key`

Deux domaines producteurs différents peuvent utiliser la même clé sans conflit. Un même producteur qui réutilise une clé avec une demande différente devra déclencher `NotificationIdempotencyConflictException` (implémentation persistante prévue au LOT 3).

La stratégie d’empreinte canonique est préparée par `Support\NotificationRequestFingerprint` :

- producteur ;
- type de notification ;
- destinataire logique (`type=user`, identifiant) et, pour une demande incluant le canal e-mail, adresse e-mail normalisée résolue par le service, obligatoire dans ce cas et interdite pour le seul canal `internal` ;
- canaux triés ;
- contenu canonique : titre, corps, libellé d’action, URL d’action.

L’empreinte est un HMAC-SHA-256 calculé sur une sérialisation JSON canonique avec la clé applicative. Aucun registre SQL n’est créé au LOT 1.

## 7. Confidentialité et responsabilités

Le service impose les garanties structurelles suivantes :

- aucun champ de métadonnées arbitraires ;
- aucune pièce jointe ;
- aucun CC/BCC ;
- aucun HTML arbitraire ;
- aucune adresse e-mail libre fournie par le domaine ;
- destinataire logique uniquement ;
- aucune donnée sensible destinée à être journalisée.

Le domaine producteur reste responsable de la pertinence et de la confidentialité du contenu métier, ainsi que de la légitimité métier du destinataire. Le service ne contrôle pas les règles métier d’autorisation et ne doit pas recevoir de données médicales, bancaires, salariales ou confidentielles dans les notifications générales.

L’isolation stricte des notifications internes entre utilisateurs sera assurée au LOT 2 par le stockage natif Laravel `notifications` lié au destinataire.

## 8. Exigences de chiffrement pour les lots suivants

Ces exigences sont documentées dès le LOT 1 mais ne sont pas implémentées dans ce lot :

- l’adresse e-mail destinataire persistée pour le canal e-mail devra être chiffrée (`recipient_address_ciphertext`), jamais stockée en clair ;
- le payload persistant de contenu devra être chiffré ;
- le registre technique ne contiendra aucun contenu de notification en clair ;
- le déchiffrement de l’adresse e-mail et du contenu n’aura lieu qu’au moment nécessaire à la distribution ;
- aucune adresse e-mail, aucun contenu et aucun secret n’apparaîtra dans les logs ou les erreurs.

### Rotation de `APP_KEY`

Les payloads et adresses chiffrés ainsi que les empreintes HMAC dépendent de `APP_KEY`. Une rotation rend les données existantes indéchiffrables et les empreintes non reproductibles : les distributions en attente peuvent échouer de façon contrôlée et une nouvelle demande avec une clé d’idempotence existante peut entrer en conflit. Une rotation devra être précédée d’un drainage contrôlé des distributions ou accompagnée d’une procédure d’exploitation dédiée. Aucun mécanisme automatique de rotation n’est prévu dans RC-246.

## 9. Hors périmètre du LOT 1

- Canaux Laravel `database` et `mail`.
- Jobs, queues et dispatch après commit.
- Registre SQL et migrations.
- Chiffrement effectif des données persistées.
- Idempotence persistante.
- Reprises automatiques ou manuelles.
- Événements métier, Filament, Livewire, préférences utilisateur, centre de notifications.
