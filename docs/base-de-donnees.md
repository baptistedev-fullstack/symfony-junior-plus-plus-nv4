# La base de données

PostgreSQL 16 (voir [versions.md](versions.md)), avec quatre tables. Trois viennent d'**une seule migration**, [Version20261222154720.php](../src/Migrations/Version20261222154720.php) ; la quatrième, `doctrine_migration_versions`, est tenue par Doctrine pour savoir quelles migrations ont été jouées.

| Table | Rôle |
|---|---|
| `game` | les matchs : équipes, état, score, version |
| `member` | les personnes qui se connectent |
| `score_entry` | le journal : une ligne par saisie d'un arbitre ([fiche 7](formations/07-deux-arbitres.md)) |
| `doctrine_migration_versions` | les migrations déjà jouées |

Il n'y a **pas** de table de sessions : les sessions sont des fichiers du conteneur (PHP les écrit dans son dossier de sessions). Et il n'y a pas de table du hub : le hub Mercure garde ses messages en mémoire seulement ([fiche 3](formations/03-le-hub-dans-frankenphp.md#pas-dhistorique)).

## Les relations

```mermaid
erDiagram
    game ||--o{ score_entry : "a pour journal (game_id)"
    member ||--o{ score_entry : "saisit (referee_id)"
```

Une ligne du journal a **un match** et **un arbitre**, tous deux obligatoires. Les clés étrangères pointent vers `game(id)` et `member(id)` sans suppression en cascade : on ne supprime pas un match ou un membre qui a un journal.

## Les tables, colonne par colonne

Ce qui suit est la sortie de `\d` dans `psql` sur une base migrée :

```bash
docker compose exec database psql -U app -d app -c '\d game'
```

### `game`

| Colonne | Type | Remarque |
|---|---|---|
| `id` | entier, identité | La clé. Les adresses n'acceptent que 1 à 2 147 483 647 (le plus grand entier de PostgreSQL) : un identifiant plus grand répond 404 au lieu de faire échouer la requête |
| `status` | `varchar(20)` | `scheduled`, `live` ou `finished` ([`GameStatus`](../src/Game/GameStatus.php)). Un match ne revient jamais en arrière |
| `home_score`, `away_score` | entiers | Les buts. Jamais négatifs : une correction à zéro est refusée par `Game::allows()` |
| `version` | entier, `1` par défaut | Compte les **enregistrements** (`#[ORM\Version]`). Monte d'un cran à chaque saisie. Sert à refuser un écran périmé et à ordonner les messages ([fiche 7](formations/07-deux-arbitres.md)) |
| `kickoff_at` | `timestamp(0)` sans fuseau | Le coup d'envoi, en UTC |
| `home_team`, `away_team` | `varchar(60)` | Les équipes. Un nom peut contenir une apostrophe ou une esperluette (« Racing d'Arras & Artois ») : il est échappé partout |

L'entité s'appelle `Game`, pas `Match` : `match` est un mot réservé de PHP.

### `member`

| Colonne | Type | Remarque |
|---|---|---|
| `id` | entier, identité | |
| `email` | `varchar(180)`, **unique** (`uniq_identifier_email`) | L'identifiant de connexion |
| `display_name` | `varchar(80)` | Le nom montré dans le journal des arbitres |
| `roles` | `json` | `[]` ou `["ROLE_REFEREE"]` ; `ROLE_USER` s'ajoute à l'exécution |
| `password` | `varchar(255)` | Le mot de passe **haché**, jamais en clair. Un hachage ancien est remplacé à la connexion ([LoginTest](../tests/Controller/LoginTest.php)) |

### `score_entry`

| Colonne | Type | Remarque |
|---|---|---|
| `id` | `uuid` | UUID version 7 : l'identifiant naît dans l'application, et ses premiers octets sont l'heure, donc l'ordre des identifiants suit celui du temps |
| `occurred_at` | `timestamp(0)` sans fuseau | Quand |
| `action` | `varchar(20)` | La valeur de [`ScoreAction`](../src/Game/ScoreAction.php) : `demarrer`, `but-domicile`… |
| `home_score_before`, `away_score_before` | entiers | Le score avant la saisie |
| `home_score_after`, `away_score_after` | entiers | Le score après |
| `game_id` | entier, obligatoire, indexé | Le match |
| `referee_id` | entier, obligatoire, indexé | L'arbitre |

Chaque saisie écrit **une** ligne, dans le même `flush()` que le match : le journal et le score ne peuvent pas diverger. Le journal est lu par le panneau de l'arbitre (les vingt dernières lignes, [`findLatest()`](../src/Repository/ScoreEntryRepository.php)) et n'est jamais montré au public : il porte le nom des arbitres.

### `doctrine_migration_versions`

Une ligne par migration jouée. La commande `doctrine:migrations:migrate` lit cette table pour ne jouer que ce qui manque.

## Les données de démonstration

`doctrine:fixtures:load` ([AppFixtures](../src/DataFixtures/AppFixtures.php)) **efface** les tables puis crée trois membres et cinq matchs. Chaque match est joué **action par action**, avec un `flush()` par action : la version monte comme en vrai.

| Match | État | Score | Journal | Version |
|---|---|---|---|---|
| Lyon - Nantes | en cours | 2 - 1 | 6 lignes (le coup d'envoi, trois buts à domicile, un à l'extérieur, une correction) | 7 |
| Racing d'Arras & Artois - AS Saint-Étienne | en cours | 0 - 0 | 1 ligne (le coup d'envoi) | 2 |
| Marseille - Lille | terminé | 0 - 1 | 5 lignes (le coup d'envoi, deux buts à l'extérieur, une correction, la fin) | 6 |
| Bordeaux - Toulouse | à venir | | aucune | 1 |
| Rennes - Monaco | à venir | | aucune | 1 |

Ces numéros de version sont ceux d'une base neuve, mesurés après `doctrine:fixtures:load`. Les matchs reçoivent les identifiants 1 à 5 sur une base neuve : un nouveau chargement sans `down -v` continue la suite des identifiants (6 à 10…), puisque l'identité d'une table ne se réinitialise pas quand on efface ses lignes.

Les comptes sont ceux du [README](../README.md#les-comptes-de-démonstration).

Un test, [DocsConsistencyTest](../tests/Docs/DocsConsistencyTest.php), joue les étapes des données de démonstration et compare au tableau ci-dessus, match par match : l'état, le score, le nombre de lignes de journal et la version. Il ne compare pas les phrases qui comptent les membres et les matchs.

## Les migrations

```bash
docker compose exec app php bin/console doctrine:migrations:migrate --no-interaction
docker compose exec app php bin/console doctrine:schema:validate
```

La seconde commande compare les entités au schéma réel : elle échoue si une entité a changé sans migration. La CI la lance sur une base PostgreSQL vide ([ci-cd.md](ci-cd.md)).

Pour créer une migration après un changement d'entité : `php bin/console make:migration`, puis relire le fichier avant de le jouer.
