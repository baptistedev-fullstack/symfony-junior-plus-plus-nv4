# Symfony Junior++ Nv4 : des scores de football en direct

Quatorzième niveau du parcours de formation Symfony, et quatrième du palier Junior++. Le projet est un tableau de scores : des arbitres saisissent les buts d'un match, et les spectateurs voient le score changer sur leur page, sans la recharger.

Le but n'est pas le football, mais **ce qu'il faut savoir pour pousser des données du serveur vers le navigateur** :

- **choisir** entre pousser, demander et interroger sans cesse, et savoir pourquoi ce niveau pousse un fragment de page (Turbo Stream) par Mercure ;
- **lire un flux SSE à la main** avec `curl`, et comprendre les sujets, l'éditeur, l'abonné et l'émetteur du jeton ;
- **servir le hub Mercure depuis FrankenPHP**, dans le même processus que le site, et régler son Caddyfile ;
- **envoyer la même page, le même état et le même message** avec un seul gabarit Twig ;
- **réserver un canal aux arbitres** : un jeton dans un cookie, un motif d'adresse, un renouvellement avant l'expiration ;
- **ne jamais perdre un but** : le rattrapage, la reconnexion, et ce que « En direct » promet vraiment ;
- **ordonner deux arbitres** qui cliquent ensemble : un verrou (`#[Lock]`, nouveau en Symfony 8.2), une version, l'ordre des messages ;
- **tester dans de vrais navigateurs** avec Panther, deux Chrome à la fois, et prouver ce qu'un test PHPUnit ne voit pas.

Ce dépôt se lit : le code d'un côté, la documentation de l'autre. Commencez par [le guide de formation](docs/formations/index.md).

## Prérequis

- Avoir suivi le [niveau précédent](https://github.com/baptistedev-fullstack/symfony-junior-plus-plus-nv3) (une machine à états, un verrou, des emails), ou connaître les routes, les services, Twig, Doctrine, la sécurité, Docker Compose et les tests de Symfony : ils ne sont pas réexpliqués ici. Turbo et Stimulus sont vus au niveau [Junior-Nv2](https://github.com/baptistedev-fullstack/symfony-junior-nv2), Mercure, SSE et Panther sont expliqués ici.
- Docker avec Docker Compose. C'est tout ce qu'il faut pour faire tourner le site, le hub et la base.
- `curl`, pour lire un flux à la main ; `jq`, `awk`, `od`, `perl` et `openssl` pour le script de contrôle ([tests/verifier-direct.sh](tests/verifier-direct.sh)).
- Pour les tests des deux façons : PHP 8.5.12 ou plus avec les extensions `intl`, `pdo_pgsql` et `pcntl`, Composer et la [Symfony CLI](https://symfony.com/download). Les tests de navigateurs demandent aussi Google Chrome.

## Démarrage avec Docker

```bash
git clone https://github.com/baptistedev-fullstack/symfony-junior-plus-plus-nv4.git
cd symfony-junior-plus-plus-nv4
docker compose up -d --build --wait
docker compose exec app php bin/console doctrine:migrations:migrate --no-interaction
docker compose exec app php bin/console doctrine:fixtures:load --no-interaction
```

**L'ordre compte.** `up --wait` attend que la base réponde et que le site soit prêt (sa page de connexion ne demande pas la base). Les pages des matchs, elles, lisent les tables : sans la migration, `/` répond une erreur 500 (essayé, sur une base neuve). D'où : la base et le site ; les migrations ; les données de démonstration. L'explication est dans [docs/docker.md](docs/docker.md#lordre-de-démarrage).

**Après un changement de code, reconstruisez l'image** : `docker compose up -d --build`. Le conteneur `app` contient une copie du code, aucun dossier n'est monté : sans `--build`, le site sert l'ancien code. Voir [docs/docker.md](docs/docker.md#reconstruire-après-un-changement-de-code).

L'application répond sur <http://127.0.0.1:8080>, et seulement depuis votre machine. **Utilisez cette adresse exacte, et pas `localhost`.** Le hub Mercure est sur le même port et le cookie de l'arbitre doit être posé pour le domaine du hub : sur `localhost`, la page de l'arbitre s'ouvre, mais sans flux ni cookie (essayé dans un vrai Chrome : la page s'affiche avec le texte « Direct indisponible à cette adresse », sans source Mercure, et un avertissement va au journal). Voir [la fiche 5](docs/formations/05-canal-prive.md#le-piège-de-lhôte).

Si le port 8080 est pris, choisissez-en un autre : `APP_PORT=8090 docker compose up -d --build --wait`. Les commandes suivantes sont les mêmes, et l'adresse devient `http://127.0.0.1:8090`.

### Les comptes de démonstration

Tous ont le même mot de passe, `motdepasse`, réservé au développement.

| Compte | Nom | Rôle |
|---|---|---|
| `karim@example.com` | Karim Benali | arbitre |
| `lea@example.com` | Léa Moreau | arbitre |
| `nina@example.com` | Nina Petit | membre |

Un visiteur sans compte voit tous les scores. Un arbitre peut en plus saisir les buts sous `/arbitre`. Nina a un compte mais pas le rôle d'arbitre : `/arbitre/matchs/1` lui répond 403.

Sur une base neuve, les matchs ont les numéros 1 à 5 : Lyon-Nantes (en cours, 2 - 1), Racing d'Arras & Artois - AS Saint-Étienne (en cours, 0 - 0), Marseille-Lille (terminé, 0 - 1), Bordeaux-Toulouse et Rennes-Monaco (à venir).

### Essayer : deux fenêtres

1. Ouvrez <http://127.0.0.1:8080/matchs/1> dans une première fenêtre, sans vous connecter. Sous le score, le texte passe de « Connexion en cours… » à « En direct ».
2. Dans une seconde fenêtre (une fenêtre de navigation privée, pour ne pas partager les cookies), ouvrez <http://127.0.0.1:8080/arbitre/matchs/1>. Le site demande la connexion : entrez `karim@example.com` et `motdepasse`.
3. Cliquez sur « But pour Lyon ». Le message « Enregistré » s'affiche, le score passe à 3 - 1, et le journal de saisie montre la ligne de Karim. Les lignes des données de démonstration portent la date du 9 janvier 2027, et votre saisie la date d'aujourd'hui : tant que le 9 janvier 2027 n'est pas passé, votre ligne s'affiche **sous** les lignes de démonstration, puisque le journal est trié par date, la plus récente en haut (essayé : le 22 décembre 2026, la ligne de Karim est la dernière de la liste).
4. Regardez la première fenêtre, sans y toucher : le score est passé à 3 - 1, et la page n'a pas été rechargée. Elle ne montre aucun journal : le nom des arbitres est réservé au canal privé.
5. Ouvrez dans une troisième fenêtre `/arbitre/matchs/1` connectée comme `lea@example.com`. Karim ajoute un but : la page de Léa montre la nouvelle ligne du journal, avec son nom, sans rechargement.
6. Pour voir le rattrapage, arrêtez le site pendant que la première fenêtre est ouverte (`docker compose stop app`) : au bout de quelques secondes, « Connexion perdue, reprise en cours… ». Relancez-le (`docker compose start app`) : la page revient à « En direct » avec le bon score.

Pour lire le même flux sans navigateur, voir [la fiche 2](docs/formations/02-sse-et-mercure.md#lire-un-flux-à-la-main).

### Les tests

Les tests PHPUnit utilisent une autre base, `app_test`, qui n'existe pas au départ. On la crée et on la migre une fois :

```bash
docker compose exec app php bin/console doctrine:database:create --env=test --if-not-exists
docker compose exec app php bin/console doctrine:migrations:migrate --env=test --no-interaction
docker compose exec app php bin/phpunit
```

Sans cette base, les tests échouent avec `database "app_test" does not exist`. La suite par défaut n'ouvre aucun navigateur et ne publie dans aucun vrai hub.

Les tests de navigateurs sont à part (suite `e2e`). Ils lancent des Chrome réels contre le site qui tourne dans Docker. Il leur faut Chrome, PHP sur votre machine et un `chromedriver` de la même version majeure :

```bash
composer install
vendor/bin/bdi detect drivers
symfony php bin/phpunit --testsuite e2e
```

`bdi detect` installe le `chromedriver` dans `drivers/`. La suite dure environ trois minutes et **recharge les données du site à chaque test** : ne la lancez pas contre un site dont les données comptent, car elles sont effacées. Elle refuse de viser une autre machine que `127.0.0.1` ou `localhost`. Voir [la fiche 8](docs/formations/08-tester-un-vrai-navigateur.md).

### Arrêter

```bash
docker compose down
```

`docker compose down -v` supprime en plus la base : les données de démonstration sont à recharger.

## Démarrage avec la Symfony CLI

Ici, PHP tourne sur votre machine, pour la console et les tests. Docker reste nécessaire : la base y est, et **le hub Mercure est dans le conteneur FrankenPHP**. Un site servi par `symfony serve` n'a pas de hub : il n'a donc pas de direct. Pour essayer le direct, utilisez la première façon.

```bash
composer install
docker compose up -d --wait database
symfony console doctrine:migrations:migrate --no-interaction
symfony console doctrine:fixtures:load --no-interaction
symfony console doctrine:database:create --env=test --if-not-exists
symfony console doctrine:migrations:migrate --env=test --no-interaction
symfony php bin/phpunit
```

Utilisez **`symfony console`** et **`symfony php`**, et non `php bin/console` : la Symfony CLI trouve le port que Docker a choisi pour la base ([compose.override.yaml](compose.override.yaml) le publie sur `127.0.0.1`, jamais sur 5432) et le donne à l'application (`DATABASE_URL`). Sans elle, `bin/console` lit `DATABASE_URL` dans [.env](.env), dont le port (5499) n'est celui d'aucune base : la commande échoue au lieu de parler à la base d'un autre projet.

## L'image publiée

Après chaque fusion sur `main`, la CI publie l'image sur GHCR :

```bash
docker pull ghcr.io/baptistedev-fullstack/symfony-junior-plus-plus-nv4:dev
```

Un simple `docker run` de cette image s'arrête aussitôt, car le Caddyfile attend `MERCURE_JWT_ISSUER` (essayé). Il lui faut les variables et la base que [compose.yaml](compose.yaml) donne au service `app` ; ce fichier, lui, construit sa propre image au lieu d'utiliser celle-ci.

Elle porte les étiquettes `dev` et `sha-<commit>`, jamais `latest` : **c'est une image de formation (de développement), pas une image de production**. Elle contient les outils de développement, les fichiers `.env` du dépôt (dont la clé Mercure de développement, publique) et les tests. Elle tourne sans `root` et refuse de démarrer en production avec les secrets du dépôt. Voir [docs/docker.md](docs/docker.md#une-image-de-développement-pas-de-production). La CI n'a pas encore tourné sur GitHub : voir [docs/ci-cd.md](docs/ci-cd.md#ce-qui-est-mesuré-et-ce-qui-ne-lest-pas).

## Ce que fait l'application

| Route | Méthodes | Chemin | Rôle |
|---|---|---|---|
| `app_game_index` | `GET` | `/` | La liste des matchs, avec le direct |
| `app_game_index_state` | `GET` | `/etat` | L'état de tous les scores, en fragments Turbo Stream (le rattrapage de la liste) |
| `app_game_show` | `GET` | `/matchs/{id}` | Un match, avec le direct |
| `app_game_state` | `GET` | `/matchs/{id}/etat` | L'état d'un match, en fragments (le rattrapage de la page) |
| `app_referee_game` | `GET` | `/arbitre/matchs/{id}` | La page de l'arbitre : le score, le panneau de saisie et le journal |
| `app_referee_state` | `GET` | `/arbitre/matchs/{id}/etat` | L'état d'un match pour l'arbitre : le score, puis le panneau |
| `app_referee_action` | `POST` | `/arbitre/matchs/{id}/{action}` | Une saisie (une des six actions ci-dessous) |
| `app_login` | `GET`, `POST` | `/connexion` | Le formulaire de connexion, et son envoi |
| `app_logout` | `POST` | `/deconnexion` | La déconnexion |

Un test, [DocsConsistencyTest](tests/Docs/DocsConsistencyTest.php), compare ce tableau au routeur (`php bin/console debug:router`). La route interne `_preview_error` n'est pas listée. Le hub Mercure n'est pas une route de Symfony : il répond à `/.well-known/mercure`, servi par le Caddyfile.

### Les six actions d'un arbitre

Le chemin d'une saisie porte l'action. Une action n'est permise que selon l'état du match et, pour une correction, son score : [`Game::allows()`](src/Entity/Game.php) décide.

| Action | Permise si | Effet |
|---|---|---|
| `demarrer` | match à venir | Le match passe en cours |
| `but-domicile` | match en cours | Un but de plus à domicile |
| `but-exterieur` | match en cours | Un but de plus à l'extérieur |
| `corriger-domicile` | match en cours et score à domicile supérieur à 0 | Un but de moins à domicile |
| `corriger-exterieur` | match en cours et score à l'extérieur supérieur à 0 | Un but de moins à l'extérieur |
| `terminer` | match en cours | Le match passe terminé |

Un match ne revient jamais en arrière : un match terminé n'accepte plus aucune action. Chaque saisie réussie écrit une ligne de journal et augmente la version du match d'un cran. Voir [la fiche 7](docs/formations/07-deux-arbitres.md).

### Les sujets Mercure

Un **sujet** (topic) est un nom, pas une adresse : rien n'est jamais demandé à `scores.example`.

| Sujet | Public ou privé | Qui reçoit | Contenu |
|---|---|---|---|
| `https://scores.example/matchs` | public | tous les abonnés | Le score de n'importe quel match |
| `https://scores.example/matchs/{id}` | public | tous les abonnés | Le score de ce match |
| `https://scores.example/matchs/{id}/arbitrage` | privé | les arbitres abonnés | Le panneau de saisie et le journal, avec le nom des arbitres |

Un test compare ces deux tableaux au code. Voir [la fiche 2](docs/formations/02-sse-et-mercure.md#les-sujets-de-ce-projet).

## Les contrôles de qualité

```bash
php bin/phpunit
php bin/console cache:warmup --env=test
vendor/bin/phpstan analyse --memory-limit=512M
vendor/bin/php-cs-fixer check
```

Dans l'ordre : lancer les tests, préparer le cache de test que PHPStan lit, chercher des erreurs dans le code sans l'exécuter, vérifier la mise en forme. Avec Docker, ajoutez `docker compose exec app` devant chaque commande.

La couverture demande l'extension `pcov`. **L'image Docker ne l'a pas** ; c'est la CI qui l'installe, et qui exige 90 % des lignes de `src/`. Pour la mesurer vous-même, installez `pcov` sur votre machine, puis :

```bash
symfony php bin/phpunit --coverage-clover var/coverage/clover.xml
symfony php tests/verifier-couverture.php var/coverage/clover.xml 90
```

Sans `pcov`, PHPUnit répond « No code coverage driver available » et n'écrit aucun fichier.

Un script joue le **direct réel** sur l'image construite, en production, avec de vraies sessions et de vraies pannes :

```bash
bash tests/verifier-direct.sh
```

Il construit l'image, lance sa propre pile Docker (un projet Compose à part, jamais celui du développement) et joue huit étapes : le refus de démarrer avec la clé de développement, le flux public, le canal privé, dix saisies simultanées du même match (un but, neuf refus), vingt buts de dix arbitres dans l'ordre, soixante abonnés, une clé fausse puis un hub muet, un redémarrage. Il supprime tout à la fin, même sur Ctrl+C. Il dure environ une minute, hors construction de l'image. `VERIF_ETAPES="4 5"` n'en joue que certaines. Voir [la fiche 8](docs/formations/08-tester-un-vrai-navigateur.md#le-script-de-contrôle).

## Limites connues

Elles sont assumées à ce niveau. Chacune renvoie à l'endroit où elle est expliquée.

**Le canal privé et les sessions :**

- **Un jeton privé reste valable jusqu'à une heure après le retrait du rôle d'arbitre**, et un flux déjà ouvert reste ouvert après la déconnexion : le hub lit le jeton à l'abonnement (il en retient l'échéance, et ferme le flux à `exp`), pas à chaque message. Voir [la fiche 5](docs/formations/05-canal-prive.md#les-limites-du-canal-privé).
- **Se déconnecter puis se reconnecter dans un autre onglet du même navigateur** efface le cookie Mercure : le premier onglet garde son flux ouvert, mais à la prochaine reconnexion du flux (neuf minutes au plus) le journal privé ne lui parvient plus que par le rattrapage périodique, avec jusqu'à une minute de retard. Un chargement d'une page de l'arbitre repose le cookie. Déduit du code, non mesuré. Voir [la fiche 6](docs/formations/06-coupures-et-rattrapage.md#les-limites-du-rattrapage).
- **Après un changement de clé, le cookie Mercure d'un navigateur est refusé par le hub** (401, même pour un sujet public) tant qu'il n'est pas remplacé : la page ne rouvre pas son flux, dit « Direct interrompu » et ne se met à jour que par le rattrapage périodique (essayé dans un vrai Chrome avec un cookie invalide : « Connexion perdue » après 5 s, « Direct interrompu » après 30 s, puis un score changé en base est arrivé dans la minute suivante, avec le même texte « Direct interrompu »). Charger une page de l'arbitre, ou se déconnecter, remplace ou efface le cookie ; il expire de lui-même au bout d'une heure. Voir [la fiche 5](docs/formations/05-canal-prive.md#les-limites-du-canal-privé).
- **La page de l'arbitre doit s'ouvrir sur `127.0.0.1`.** Sur un autre hôte (`localhost`), elle s'affiche sans direct. Voir [la fiche 5](docs/formations/05-canal-prive.md#le-piège-de-lhôte).

**Le direct :**

- **« En direct » reste affiché jusqu'à cinq secondes après une vraie coupure** : la page attend ce délai avant de dire « Connexion perdue », parce que le hub ferme chaque flux au bout de neuf minutes environ et que le navigateur revient en quelques secondes. Voir [la fiche 6](docs/formations/06-coupures-et-rattrapage.md#ce-que-promet-en-direct).
- **Un score faux dure au plus une minute si une publication est refusée.** La saisie est enregistrée, la page de l'arbitre le dit, mais les spectateurs ne reçoivent rien : leur rattrapage périodique (toutes les minutes) corrige. Voir [la fiche 6](docs/formations/06-coupures-et-rattrapage.md#une-publication-refusée).
- **Six connexions par site en HTTP/1.1.** Chrome n'ouvre que six connexions simultanées vers un même site en HTTP/1.1, et chaque onglet en direct en garde une ouverte. Au-delà, les pages suivantes attendent. HTTPS avec HTTP/2 lève la limite : ce n'est pas le cas ici (HTTP simple). Connu, non mesuré ici. Voir [la fiche 3](docs/formations/03-le-hub-dans-frankenphp.md#les-connexions-ouvertes).
- **Un arrêt de la base déconnecte l'arbitre qui agit pendant l'arrêt.** Symfony relit le membre en base à chaque requête : pendant l'arrêt, la page de l'arbitre répond 500, et la session qui a fait cette requête n'est plus connectée au retour de la base (essayé : elle renvoie à la page de connexion ; une session qui n'a fait aucune requête pendant l'arrêt est intacte). Les pages déjà ouvertes gardent leur flux. Voir [la fiche 6](docs/formations/06-coupures-et-rattrapage.md#les-limites-du-rattrapage).

**Les deux arbitres :**

- **Un but d'un collègue, affiché juste avant le clic, compte deux fois si l'arbitre clique.** La page de l'arbitre est à jour (score, journal, et formulaire avec la nouvelle version) : le clic est donc accepté. Si l'arbitre voulait saisir le même but que son collègue, il est compté deux fois. Le verrou et la version protègent d'un écran périmé, pas d'une intention en double. Voir [la fiche 7](docs/formations/07-deux-arbitres.md#le-but-du-collègue-juste-avant-le-clic).
- **Deux saisies voulues à moins de 700 ms l'une de l'autre comptent pour une.** La page ignore le second clic, pour qu'un double clic ne marque pas deux buts. Elle ignore aussi les clics faits pendant un envoi : sur un réseau lent, attendez le message « Enregistré ». Sans JavaScript, cette garde n'existe pas, et un double clic peut compter deux buts (essayé). Voir [la fiche 7](docs/formations/07-deux-arbitres.md#le-double-clic-que-la-version-ne-voit-pas).
- **Un seul serveur.** Le hub est local (aucun historique, mémoire du processus) et le verrou est un `flock` (il ne se partage pas entre machines). Plusieurs conteneurs `app` auraient chacun leur hub et leur verrou. Voir [la fiche 3](docs/formations/03-le-hub-dans-frankenphp.md#un-seul-serveur) et [la fiche 7](docs/formations/07-deux-arbitres.md#le-verrou-avec-flock).
- **Le jeton CSRF est vérifié par l'origine de la requête** : si le navigateur n'envoie pas `Sec-Fetch-Site` (les navigateurs récents l'envoient en HTTPS : connu, non essayé ici), la vérification compare `Origin` à l'adresse que Symfony voit : derrière un proxy qui réécrit l'hôte ou le schéma, elle peut alors refuser des saisies valides (déduit du code, aucun proxy essayé). Voir [la fiche 7](docs/formations/07-deux-arbitres.md#le-jeton-csrf-derrière-un-proxy).

**L'image et la CI :**

- **L'image publiée n'est pas une image de production** : outils de développement, fichiers `.env` du dépôt, HTTP simple. Voir [docs/docker.md](docs/docker.md#une-image-de-développement-pas-de-production).
- **Le job `publish` reconstruit l'image** au lieu d'envoyer celle que le job `docker` a testée, et l'étiquette `dev` peut revenir en arrière si on relance un ancien passage. Voir [docs/ci-cd.md](docs/ci-cd.md#la-limite-de-la-publication).

## Documentation

| Document | Contenu |
|---|---|
| [docs/formations/index.md](docs/formations/index.md) | L'ordre de lecture et le parcours d'un clic sur « But pour Lyon », fichier par fichier |
| [1. Pousser ou demander](docs/formations/01-pousser-ou-demander.md) | Les trois approches (Turbo Stream par Mercure, JSON et Stimulus, interrogation), WebSocket, le choix de ce niveau |
| [2. SSE et Mercure](docs/formations/02-sse-et-mercure.md) | Lire un flux à la main, les sujets, l'éditeur et l'abonné, l'émetteur du jeton, `match=` contre l'ancien `topic=` |
| [3. Le hub dans FrankenPHP](docs/formations/03-le-hub-dans-frankenphp.md) | Le Caddyfile, `{$X}` contre `{env.X}`, les abonnés sans fil PHP, le transport `local` |
| [4. Turbo Streams pour tous](docs/formations/04-turbo-streams-pour-tous.md) | Le même gabarit pour la page, l'état et le message, `morph`, `data-version` |
| [5. Le canal privé](docs/formations/05-canal-prive.md) | Le jeton décodé, le motif, le piège du nom du cookie, l'expiration, la déconnexion |
| [6. Coupures et rattrapage](docs/formations/06-coupures-et-rattrapage.md) | Les façons de perdre un but et leur remède, les états de `live`, ce que promet « En direct » |
| [7. Deux arbitres](docs/formations/07-deux-arbitres.md) | Le verrou, la version et l'ordre, ce que `flock` change, ce que l'absence de `#[Lock]` casse |
| [8. Tester un vrai navigateur](docs/formations/08-tester-un-vrai-navigateur.md) | Panther, deux Chrome, attendre une condition, prouver une absence, ce que PHPUnit ne voit pas |
| [docs/arborescence.md](docs/arborescence.md) | Chaque dossier et fichier du projet |
| [docs/base-de-donnees.md](docs/base-de-donnees.md) | Les tables, les relations, les données de démonstration |
| [docs/versions.md](docs/versions.md) | PHP, Symfony, chaque paquet et chaque image |
| [docs/docker.md](docs/docker.md) | Les conteneurs, l'ordre de démarrage, l'image de développement, le nombre de fils |
| [docs/ci-cd.md](docs/ci-cd.md) | Chaque étape de la CI, et la publication sur GHCR |

## Navigation dans le parcours

- Niveau précédent : [symfony-junior-plus-plus-nv3](https://github.com/baptistedev-fullstack/symfony-junior-plus-plus-nv3), un suivi de tickets bâti autour d'une machine à états.
- Niveau suivant : [symfony-junior-plus-plus-nv5](https://github.com/baptistedev-fullstack/symfony-junior-plus-plus-nv5), un raccourcisseur d'URL, son image de production et sa surveillance.

## Licence

MIT, voir [LICENSE](LICENSE).
