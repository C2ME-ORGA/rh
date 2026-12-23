# Audit — socle (RC-244, lot 1)

## Périmètre

Le socle Audit est un service transverse situé dans `app/Shared/Audit`. Il ne
dépend d'aucun domaine métier et expose un contrat public unique :

- `App\Shared\Audit\Contracts\AuditLogger::record(AuditEventData $event): void`.

Les domaines métier ne doivent jamais importer `Spatie\Activitylog\*` ni le
modèle `AuditActivity`. L'implémentation technique
`App\Shared\Audit\Services\SpatieAuditLogger` utilise
`spatie/laravel-activitylog` v5 et le modèle natif `Activity`, étendu
minimalement par `App\Shared\Audit\Models\AuditActivity` pour exposer les
colonnes `event_uuid` et `correlation_id`.

## Modèle d'événement

`AuditEventData` est un DTO `final readonly` validé à la construction :

- `action` : identifiant normalisé `domaine.action` ;
- `actorType` (`user`, `system`, `anonymous`) et `actorId` (identifiant
  utilisateur uniquement pour `user`) ;
- `subjectType` / `subjectId` : ressource concernée, renseignés ensemble ou
  nuls ;
- `outcome` (`success`, `failure`) et `failureReason` obligatoire en échec,
  interdit en succès ;
- `ipAddress`, `correlationId`, `eventUuid`, `occurredAt` ;
- `properties` : métadonnées scalaires strictement contrôlées.

Les métadonnées appliquent les règles suivantes :

- clés au format normalisé et longueur limitée ;
- toutes les clés des champs normalisés de l'événement et de la ligne de
  stockage sont réservées ;
- détection renforcée des clés sensibles (secrets, jetons, authentification,
  identifiants de connexion, données bancaires, médicales, de contact, etc.) ;
- valeurs scalaires uniquement, chaînes contrôlées et limitées à 255
  caractères ;
- nombres flottants finis uniquement (`NaN`, `INF` et `-INF` refusés) ;
- au maximum 20 propriétés ;
- taille JSON totale limitée à 2048 octets.

Un `eventUuid` valide est généré côté serveur s'il n'est pas fourni. La clé
primaire `id` reste la clé native auto-incrémentée de Spatie.

## Immuabilité des événements

`AuditActivity` et son builder `AuditActivityBuilder` interdisent toute
mutation après création :

- modification d'un événement existant (`save`, `update`, `touch`, mises à
  jour massives, `upsert`, incréments) ;
- suppression individuelle (`delete`, `forceDelete`, `deleteQuietly`,
  `deleteOrFail`, `destroy`) ;
- suppression massive (`query()->delete()`, `query()->forceDelete()`,
  `truncate`) ;
- création directe hors du logger (`AuditActivity::create()`, `save()` direct,
  insertions via le builder).

L'insertion reste possible exclusivement via `AuditLogger` et son
implémentation `SpatieAuditLogger`. Aucun compteur statique ni méthode
publique d'ouverture de fenêtre d'insertion n'est exposé : le modèle et son
builder vérifient strictement que l'appel provient de la pile
`SpatieAuditLogger::record()` -> `AuditActivity::save()` pour l'insertion.
L'autorisation est donc limitée à l'opération en cours, ne laisse aucun état
résiduel en cas d'exception et reste synchrone et transactionnelle. Aucun
trigger SQL n'est utilisé.

## Stockage

Migration : `database/migrations/2026_12_19_000000_create_activity_log_table.php`.

Elle reprend le schéma natif de Spatie v5 (`attribute_changes`, `properties`,
relations morph `subject` et `causer`, `event`, `log_name`, `description`,
`timestamps`) et ajoute :

- `event_uuid` : UUID unique ;
- `correlation_id` : UUID indexé.

Le logger écrit toujours :

- `description` = action normalisée ;
- `causer_type` / `causer_id` = acteur utilisateur ou `null` ;
- `subject_type` / `subject_id` = ressource ou `null` ;
- `properties` = `actor_type`, `outcome`, `failure_reason`, `ip_address` et
  métadonnées autorisées ;
- `attribute_changes` = `null` (aucun diff Eloquent, aucune ancienne/nouvelle
  valeur).

Le buffer Spatie est désactivé (`config/activitylog.php`) afin que l'écriture
soit synchrone et participe à la transaction métier appelante. Aucune
exception d'écriture n'est avalée : `record()` laisse remonter l'exception pour
permettre le rollback métier ou l'escalade critique.

## Corrélation

- `AuditContext` est un service `scoped` qui porte le `correlation_id` courant.
- Le middleware global `AssignAuditCorrelationId` génère un UUID côté serveur
  à chaque requête HTTP. Un en-tête client n'est jamais repris.
- Le contexte est toujours vidé en fin de requête (`finally`), y compris
  lorsqu'une exception est levée pendant le traitement : deux requêtes
  successives ne partagent jamais accidentellement le même contexte.
- Un événement peut porter explicitement un `correlation_id` ; sinon le
  contexte est utilisé, sinon un nouvel UUID est généré.
- `AuditContext::runWith()` permet d'exécuter un traitement avec un
  identifiant dédié et de restaurer le contexte précédent.

### Propagation restante (lots ultérieurs)

La propagation automatique complète vers les jobs en file d'attente et les
commandes planifiées n'est pas branchée dans ce lot, conformément au périmètre
strict. Restent à traiter :

- ajout du `correlation_id` au payload des jobs et restauration dans le worker
  (via `AuditContext::runWith()` ou un middleware de job) ;
- initialisation d'un identifiant propre par commande CLI / tâche planifiée
  lorsque plusieurs traitements partagent un même processus.

## Conservation

Aucune purge automatique ou manuelle n'est activée :

- `config/activitylog.php` positionne `clean_after_days` à `null` : la
  commande `activitylog:clean` sans option `--days` refuse l'exécution ;
- l'action `clean_log` est remplacée par
  `DisabledActivityLogCleanupAction`, qui refuse toute exécution même avec
  `--days` et `--force` ;
- aucun événement du planificateur n'appelle ce nettoyage ;
- le modèle et son builder refusent également toute suppression Eloquent.

La politique de rétention sera définie dans un lot ultérieur.

### Suppression exceptionnelle de la table

La méthode `down()` de la migration `create_activity_log_table` refuse
explicitement de supprimer la table `activity_log` afin qu'un rollback Laravel
standard ne détruise pas l'historique Audit.

Si une suppression devait un jour être exceptionnellement autorisée, la
procédure suivante est obligatoire :

1. décision formelle et validation explicite dans un ticket et une revue
   dédiés ;
2. sauvegarde ou archivage complet de la table `activity_log` hors base ;
3. intervention manuelle contrôlée sur la base cible, hors rollback Laravel
   standard et hors code applicatif ;
4. vérification post-opération et traçabilité de l'opération.
