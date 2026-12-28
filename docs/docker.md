# Docker

Deux conteneurs seulement, définis dans [compose.yaml](../compose.yaml) : `app` (le site **et** le hub Mercure) et `database` (PostgreSQL). Il n'y a pas de conteneur Mercure, pas de worker, pas de messagerie : le hub est dans FrankenPHP ([la fiche 3](formations/03-le-hub-dans-frankenphp.md)).

Le dossier du projet s'appelle `Junior++Nv4`, et le `+` est refusé dans un nom de projet Compose. Le fichier donne donc lui-même le nom du projet, `junior-plus-plus-nv4` (`name:`), et tous les conteneurs, volumes et réseaux portent ce préfixe.

## Les services

| Service | Image | Rôle | Port |
|---|---|---|---|
| `app` | construite par le [Dockerfile](../Dockerfile) | FrankenPHP : Symfony, et le hub à `/.well-known/mercure` | `127.0.0.1:8080` (ou `APP_PORT`) vers le 80 du conteneur |
| `database` | `postgres`, épinglée par digest | La base `app` | un port libre de `127.0.0.1`, choisi par Docker |

- **`127.0.0.1` seulement** : ni le site ni la base ne sont joignables depuis le réseau. Le hub passe par le port du site.
- **La base n'est jamais sur 5432** : c'est le port de la base d'un autre projet. [compose.override.yaml](../compose.override.yaml), chargé automatiquement, publie la base sur un port que Docker choisit. `docker compose port database 5432` dit lequel, et la Symfony CLI le trouve toute seule.
- **`APP_PORT`** change le port du site : `APP_PORT=8090 docker compose up -d --build --wait`. Les adresses que Symfony publie (`DEFAULT_URI`, `MERCURE_PUBLIC_URL`) suivent.
- **Le volume** `database_data` garde la base entre deux arrêts. `docker compose down -v` le supprime.

### Les variables du conteneur `app`

Le hub (Caddy) **ne lit pas les fichiers `.env`** : tout ce qu'il lit doit être dans l'environnement du conteneur. Symfony lit les mêmes variables, ce qui évite d'avoir deux valeurs à garder égales.

| Variable | Sens |
|---|---|
| `DATABASE_URL` | La base, par le nom du service (`database`) |
| `DEFAULT_URI` | L'adresse du site, pour fabriquer des liens hors requête |
| `MERCURE_URL` | Où le site **publie** : `http://localhost/.well-known/mercure`. Depuis le conteneur, vers lui-même |
| `MERCURE_PUBLIC_URL` | Où le navigateur **s'abonne** : `http://127.0.0.1:8080/.well-known/mercure` |
| `MERCURE_JWT_SECRET` | La clé qui signe les jetons, lue par Symfony **et** par le hub. La valeur par défaut est publique |
| `MERCURE_JWT_ISSUER` | L'émetteur des jetons, lu par les deux |
| `MERCURE_COOKIE_NAME` | Le nom du cookie de l'arbitre, lu par les deux ([fiche 5](formations/05-canal-prive.md#le-piège-du-nom-du-cookie)) |

### La vérification de santé

`app` est déclaré sain quand `GET /connexion` répond. Cette page ne demande **pas** la base : le conteneur peut donc être sain **avant** que les tables existent. C'est le piège de la section suivante.

## L'ordre de démarrage

```bash
docker compose up -d --build --wait
docker compose exec app php bin/console doctrine:migrations:migrate --no-interaction
docker compose exec app php bin/console doctrine:fixtures:load --no-interaction
```

1. **La base et le site.** `up -d --build --wait` construit l'image, démarre les deux services, et **attend** qu'ils soient sains (`--wait`). `app` ne démarre qu'après la base (`depends_on` avec `service_healthy`).
2. **Les migrations.** Elles créent les tables. Sans elles, le site est « sain » (sa page de connexion répond) mais les pages des matchs échouent. Mesuré sur une base neuve, avant la migration : `/connexion` répond 200, `/` et `/etat` répondent **500**.
3. **Les données de démonstration.** Elles remplissent les tables. Après la migration, les pages répondent 200, mais la liste est vide jusqu'à cette étape.

Dans cet ordre, rien ne dépend de ce qui n'existe pas encore. Mesuré : la construction avec l'image déjà en cache et le démarrage ont pris 22 secondes ; la première construction, davantage (téléchargement de l'image de base et des paquets).

Pour recommencer à neuf : `docker compose down -v`, puis les trois commandes.

## Reconstruire après un changement de code

L'image **contient une copie du code** : aucun dossier du dépôt n'est monté dans le conteneur. Conséquence :

```bash
# Vous changez un gabarit, un contrôleur ou le JavaScript…
docker compose up -d --build
```

Sans `--build`, `docker compose up` réutilise l'image existante, et **le site sert l'ancien code**, sans message. Avec `--build`, Docker reconstruit à partir de la première couche qui a changé, recrée le conteneur `app`, et laisse la base. Le [Dockerfile](../Dockerfile) copie tout le dépôt (`COPY . /app`) **avant** `composer install` : la moindre modification de fichier refait donc aussi l'installation des paquets et la compilation des assets (déduit de l'ordre des instructions). Compter plus longtemps que le démarrage seul (estimation : la durée n'a pas été mesurée pour ce cas).

Pourquoi ne pas monter le code ? Parce que l'image est construite depuis le même Dockerfile que celui de la CI et de la publication : ce qui tourne sur votre machine en est une autre construction, à partir des mêmes instructions (voir [ci-cd.md](ci-cd.md#la-limite-de-la-publication)). Monter le dépôt ferait tourner autre chose. Le prix est ce rappel : un changement de code se reconstruit.

Deux conséquences :

- Les tests lancés dans le conteneur (`docker compose exec app php bin/phpunit`) testent le code **de l'image**, pas celui de votre dossier. Après un changement, reconstruisez d'abord.
- Les tests lancés sur votre machine (`symfony php bin/phpunit`) testent votre dossier, et n'ont besoin que de la base.

## Une image de développement, pas de production

Le [Dockerfile](../Dockerfile) le dit en tête. Cette image contient :

- les dépendances de développement (PHPUnit, PHPStan, les fixtures, Panther) : `composer install` sans `--no-dev` ;
- les fichiers `.env`, `.env.dev` et `.env.test` du dépôt, donc le secret de développement de l'application et la **clé Mercure de développement, publique** ;
- les tests.

Elle ne doit donc jamais servir en production. Ce que l'image fait pour s'en protéger : [docker/entrypoint.sh](../docker/entrypoint.sh) lance [docker/verifier-secrets-prod.php](../docker/verifier-secrets-prod.php). En production (`APP_ENV=prod`), le conteneur **refuse de démarrer** si :

- `APP_SECRET` est vide ou vaut une valeur écrite dans un fichier `.env` du dépôt ;
- `MERCURE_JWT_SECRET` est vide, fait moins de 32 octets, ou vaut la clé de développement du dépôt ou celle de la recette du bundle (toutes deux publiques) ;
- `MERCURE_URL` est vide (le bundle prendrait en silence le hub expérimental) ;
- `MERCURE_COOKIE_NAME` ou `MERCURE_JWT_SECRET` ne sont pas dans l'**environnement du conteneur** (le hub ne lirait ni l'un ni l'autre).

Puis il chauffe le cache de production : un conteneur qui ne compile pas s'arrête tout de suite, avec l'erreur, au lieu de répondre 500. Hors production, ces contrôles ne font rien.

Autres choix de l'image :

- **Pas de `root`.** Un utilisateur `app`, selon la documentation de FrankenPHP (« Running as a Non-Root User ») : le binaire garde le droit d'écouter sur le port 80, et les dossiers de Caddy et de l'application lui appartiennent.
- **HTTP simple** (`SERVER_NAME=:80`), pour n'importe quel nom de domaine. Pas de HTTPS : voir [les limites du README](../README.md#limites-connues).
- **Les paquets JavaScript sont installés puis compilés dans l'image** (`importmap:install`, `asset-map:compile`) : en production rien ne les sert à la volée.
- **Une base épinglée par digest** ([versions.md](versions.md)).

L'image de production viendra à un niveau suivant.

## Le nombre de fils

FrankenPHP traite chaque requête dans un **fil** (thread) PHP, et ce fil est occupé pendant **toute la durée de la requête**. Quatre conséquences pour ce niveau :

- Un **flux Mercure ne prend aucun fil** : le module du hub répond avant PHP ([fiche 3](formations/03-le-hub-dans-frankenphp.md#les-abonnés-noccupent-aucun-fil-php)).
- Une **saisie qui attend le verrou** d'un match occupe un fil pendant qu'elle attend ([fiche 7](formations/07-deux-arbitres.md#la-borne-de-3-secondes)).
- Par défaut, FrankenPHP ouvre **deux fils par cœur** que le conteneur voit. Mesuré ici (huit cœurs vus par Docker) : avec quinze saisies en attente du même verrou, le site répond encore ; avec seize, il ne répond plus. Le total est donc de seize fils (déduit de cette mesure : 2 fois 8).
- Sur une machine plus petite, la limite est plus basse. Un réglage explicite est possible : [tests/compose.prod.yaml](../tests/compose.prod.yaml) passe `num_threads 24` par la variable `FRANKENPHP_CONFIG`, que le Caddyfile lit, pour que le script de contrôle ait assez de fils pour ses dix saisies simultanées sur un petit runner.

Le site de développement ne règle rien : il garde le défaut.

## Le script de contrôle et son projet à part

[tests/verifier-direct.sh](../tests/verifier-direct.sh) lance **son propre projet Compose** (`junior-plus-plus-nv4-verif`, avec un suffixe possible par `VERIF_PROJET`), sur un port libre : ses conteneurs et son volume n'ont aucun point commun avec ceux de votre développement. Il assemble [compose.yaml](../compose.yaml) et [tests/compose.prod.yaml](../tests/compose.prod.yaml) (sans l'override), tire au hasard `APP_SECRET` et la clé du hub à chaque lancement (jamais écrits dans un fichier), et supprime tout à la fin. Voir [la fiche 8](formations/08-tester-un-vrai-navigateur.md#le-script-de-contrôle).

## Commandes utiles

| Commande | Ce qu'elle fait |
|---|---|
| `docker compose up -d --build --wait` | Construire, démarrer, attendre la santé |
| `docker compose logs app` | Les journaux du site et du hub (les accès sont en JSON, le jeton y est masqué) |
| `docker compose exec app php bin/console …` | Une commande Symfony dans le conteneur |
| `docker compose exec database psql -U app -d app` | Un terminal SQL |
| `docker compose stop app` / `start app` | Arrêter le site et le hub (les pages en direct passent à « Connexion perdue »), puis les relancer |
| `docker compose down` | Arrêter et supprimer les conteneurs ; la base est gardée |
| `docker compose down -v` | …et supprimer aussi la base |

## L'hôte est contrôlé

Le site n'écoute que sur votre machine (`127.0.0.1`). Cela ne suffit pas : votre navigateur est aussi sur votre machine, et il ouvre des pages venues d'ailleurs.

Une page piégée, sur `pirate.example`, peut changer l'adresse de son propre nom pour `127.0.0.1`. Le navigateur croit rester sur `pirate.example`, mais il parle maintenant à votre site, et la page peut lire ses réponses. Cette attaque s'appelle le **DNS rebinding**.

La défense est simple. Le navigateur écrit dans l'en-tête `Host` le nom qu'il croit visiter. Le fichier [.env](../.env) donne la liste des noms acceptés, et Symfony répond par une erreur 400 à tous les autres :

```dotenv
SYMFONY_TRUSTED_HOSTS='^localhost$,^127\.0\.0\.1$'
```

Chaque nom est une expression régulière : `^` marque le début, `$` la fin, et `\.` un vrai point. Sans `^` ni `$`, `localhost.pirate.example` serait accepté. [TrustedHostsTest](../tests/TrustedHostsTest.php) l'essaie.

Pour voir la différence, quand le site tourne :

```bash
curl -s -o /dev/null -w '%{http_code}\n' http://127.0.0.1:8080/connexion
curl -s -o /dev/null -w '%{http_code}\n' -H 'Host: pirate.example' http://127.0.0.1:8080/connexion
```

La seconde commande affiche 400. Pour servir le site sous un autre nom, ajoutez ce nom à la variable.

**Une limite :** le hub Mercure est servi par Caddy, avant Symfony. Il répond donc à tous les noms. Sans jeton, il n'envoie que les scores publics.
