# CI/CD

La CI est un seul fichier, [.github/workflows/ci.yml](../.github/workflows/ci.yml), pour GitHub Actions. Elle tourne à chaque `push` sur `main` et à chaque demande de fusion (`pull_request`).

## Ce qui est mesuré, et ce qui ne l'est pas

**À la date de ce guide, la CI n'a pas tourné sur GitHub.** Ce qui est écrit ici est vérifié autrement :

| Ce qui est vérifié | Comment | Résultat |
|---|---|---|
| La forme du workflow : trois jobs, actions épinglées, droits minimaux, aucun échec masqué | [CiWorkflowTest](../tests/Docker/CiWorkflowTest.php), qui lit `ci.yml` | passe |
| La syntaxe et les expressions du fichier | `actionlint`, lancé pendant la construction du niveau (non relancé pour ce guide : l'outil n'est pas installé ici) | 0 erreur, rapporté |
| Ce que fait chaque étape de `quality` | Les mêmes commandes, jouées en local : `composer validate --strict`, les lint, php-cs-fixer, le chauffage du cache de test, PHPStan, le validateur de schéma, PHPUnit | passent |
| Ce que fait le job `docker` | `docker compose up -d --build --wait`, PHPUnit dans le conteneur, la suite `e2e`, `tests/verifier-direct.sh` | passent en local |
| La boucle d'envoi de l'image | [tests/verifier-envoi.sh](../tests/verifier-envoi.sh), avec un faux `docker` | passe |

Ce qui n'a **pas** été joué en local : la mesure de couverture et son seuil de 90 % (aucune extension `pcov` ni `xdebug` sur la machine de ce guide), `composer audit` et `importmap:audit` (réseau), `bdi browser:google-chrome --os=linux` (il télécharge un pilote Linux), le Chrome du runner, et tout ce que fait GitHub lui-même (les droits du `GITHUB_TOKEN`, le registre GHCR, la file d'attente de `concurrency`). Un échec de CI à la première exécution a donc de bonnes chances de venir de là. Ce guide ne dit rien de plus que ce qui précède sur ces points.

## Les trois jobs

```text
quality ──┐
          ├──> publish   (seulement après un push sur main)
docker  ──┘
```

`quality` et `docker` tournent **en parallèle** et indépendamment. `publish` n'a lieu que si les deux réussissent, et seulement sur `main`.

Le fichier commence par deux réglages qui valent pour tous les jobs : les droits du `GITHUB_TOKEN` sont **en lecture seule** (`contents: read`), et le shell est `bash`, lancé avec `-eo pipefail` : une commande qui échoue au milieu d'un tube fait échouer l'étape (le défaut, `bash -e`, l'ignore).

Toutes les actions sont épinglées par le SHA de leur commit, avec la version en commentaire ([versions.md](versions.md)). Une étiquette de version peut être déplacée ; un SHA, non.

### `quality` : le code, sans Docker

Un runner Ubuntu, PHP 8.5 par `setup-php`, et un service PostgreSQL (le même digest que `compose.yaml`) pour les tests.

| Étape | Ce qu'elle lance | Ce qu'elle attrape |
|---|---|---|
| Installer PHP | `extensions: none, …` puis une liste, `coverage: pcov`, `zend.assertions=1` | `none` retire d'abord toutes les extensions de l'image du runner (redis en tête) : seules celles que le projet utilise sont chargées. Les assertions restent actives, sinon leurs lignes compteraient comme non couvertes |
| Vérifier les extensions chargées | `php -m`, un `grep` | Une extension de cache ou de débogage (`redis`, `apcu`, `memcached`, `xdebug`) qui s'inviterait ; `pcov`, `pdo_pgsql`, `pcntl` ou `intl` qui manque |
| Valider `composer.json` | `composer validate --strict` | Un fichier invalide ou une contrainte floue |
| Installer les dépendances | `composer install` | Un `composer.lock` qui ne correspond plus |
| Installer les paquets JavaScript | `importmap:install` | Turbo et Stimulus ne se téléchargent pas |
| Linter | `lint:yaml config --parse-tags`, `lint:twig templates`, `lint:container` | Une erreur de syntaxe ou un service mal câblé. `--parse-tags` : `config/services.yaml` utilise l'étiquette `!service` (le faux hub des tests), que `lint:yaml` refuse sans cette option |
| Style | `php-cs-fixer fix --dry-run --diff` | Un fichier mal formaté (ne modifie rien) |
| Chauffer le cache de test | `cache:warmup` (`APP_ENV=test`) | PHPStan lit le conteneur de test : il doit exister |
| PHPStan | `phpstan analyse --memory-limit=512M` | Un type faux, une méthode inconnue. La limite par défaut, 128 Mo, est dépassée |
| Créer, migrer, valider la base de test | `doctrine:database:create`, `doctrine:migrations:migrate`, `doctrine:schema:validate` (`--env=test`) | Une migration qui échoue sur une base vide ; une entité changée sans migration |
| PHPUnit avec la couverture | `phpunit --coverage-clover` | Un test qui échoue |
| Le seuil de couverture | `php tests/verifier-couverture.php … 90` | Moins de 90 % des lignes de `src/` couvertes (une mesure vide échoue aussi) |
| Essayer la boucle d'envoi de l'image | `bash tests/verifier-envoi.sh` | La boucle de nouvelles tentatives de `publish` |
| Auditer les dépendances PHP | `composer audit` | Une faille connue dans un paquet |
| Auditer les dépendances JavaScript | `importmap:audit` (avec un `GITHUB_TOKEN` de lecture) | Une faille connue dans Turbo ou Stimulus. Sans jeton, la limite de requêtes par adresse IP ferait échouer l'audit au hasard |
| Compiler les assets comme en production | `asset-map:compile` en `APP_ENV=prod` | Un import introuvable (`missing_import_mode: strict`) |
| Contrôler les assets compilés | `test -s`, `grep`, `ls` | Une compilation « réussie » qui n'a rien produit : le manifeste doit exister et citer `live_controller.js`, et le fichier compilé et Turbo doivent être là |

La base de la CI s'appelle `app` et celle des tests `app_test` : Doctrine ajoute le suffixe `_test`. La CI crée et migre cette dernière elle-même : les tests ne le font pas.

### `docker` : l'image et le direct réel

Un runner Ubuntu, PHP et Composer sur le runner (pour la suite de navigateurs), `PANTHER_NO_SANDBOX=1` (Chrome refuse de démarrer sans bac à sable utilisable sur un runner).

| Étape | Ce qu'elle lance | Ce qu'elle attrape |
|---|---|---|
| Construire et démarrer | `docker compose up -d --build --wait --wait-timeout 180` | Une image qui ne se construit pas, un site qui n'est jamais sain |
| Préparer la base de test dans le conteneur | `doctrine:database:create`, `doctrine:migrations:migrate` (`--env=test`) | La base `app_test` du conteneur |
| PHPUnit **dans le conteneur** | `docker compose exec -T app php bin/phpunit` | Un test qui passe sur la machine et échoue dans l'image. `CiWorkflowTest` s'y saute tout seul : `.dockerignore` garde `.github` hors de l'image |
| Installer le `chromedriver` | `bdi browser:google-chrome --os=linux drivers`, puis une comparaison des versions majeures de Chrome et du pilote | Un pilote d'une autre version que Chrome : la session ne démarrerait pas ; le message de l'étape dit pourquoi |
| La suite de navigateurs | `php bin/phpunit --testsuite e2e` | Le direct dans un vrai Chrome ([fiche 8](formations/08-tester-un-vrai-navigateur.md)), contre le site du conteneur |
| Essayer le direct en production | `bash tests/verifier-direct.sh` | Le direct sur l'image en `APP_ENV=prod`, avec de vraies sessions et de vraies pannes |
| Garder les captures | `upload-artifact`, **seulement si** un test a échoué | Les captures d'écran et le journal de la console de chaque navigateur (`var/e2e/`), gardés cinq jours |
| Afficher les journaux des conteneurs | `docker compose logs`, **seulement si** un test a échoué | De quoi comprendre l'échec |
| Arrêter les conteneurs | `docker compose down -v`, **toujours** | Ne rien laisser derrière soi |

Le script de contrôle lance **son propre projet Compose** : il n'a aucun rapport avec les conteneurs que `docker compose up` vient de démarrer pour la suite de navigateurs.

### `publish` : envoyer l'image sur GHCR

```text
if: github.event_name == 'push' && github.ref == 'refs/heads/main'
needs: [quality, docker]
```

- **Seulement après un push sur `main`**, et seulement si les deux autres jobs sont verts.
- **Le seul job qui écrit** : `permissions: packages: write`, pour envoyer l'image avec le `GITHUB_TOKEN` du dépôt. Les deux autres n'ont que `contents: read`.
- **`persist-credentials: false`** au `checkout` : le jeton ne reste pas dans la configuration Git du runner.
- **Un seul envoi à la fois** : `concurrency: group: publish`, sans `cancel-in-progress`. Un envoi en cours n'est pas interrompu ; un envoi plus récent attend ; un envoi plus ancien encore en attente est abandonné.
- **Les étiquettes** : `sha-<sept premiers caractères du commit>` et `dev`, **jamais `latest`** : c'est une image de formation, pas une image de production. Des étiquettes `org.opencontainers.image.*` relient le paquet GHCR au dépôt.

L'image est **construite une fois** (`docker build`), puis envoyée par [tests/envoyer-image.sh](../tests/envoyer-image.sh) : trois essais au plus par étiquette, quinze secondes entre eux, **sans reconstruire**. Un registre peut refuser un envoi pour une raison passagère (par exemple une erreur « unknown blob » en cours d'envoi d'une couche) : on redemande l'envoi, on ne reconstruit pas ce qui est déjà construit. Trois échecs font échouer le job. L'erreur « unknown blob » est une panne passagère connue des registres ; elle n'a pas été reproduite ici, et la boucle est essayée avec un faux `docker` qui échoue selon un scénario ([verifier-envoi.sh](../tests/verifier-envoi.sh)).

## La limite de la publication

Deux limites, assumées à ce niveau.

**1. Le job `publish` reconstruit l'image.** Le job `docker` a construit et **testé** une image ; `publish` en construit **une autre**, à partir du même commit, du même `Dockerfile` et de la même base épinglée. Les deux devraient être identiques, mais ce n'est pas la même construction : ce qui est publié n'est pas, au sens strict, ce qui a été testé. Les deux jobs étant dans des runners différents, la seule façon d'envoyer l'image testée serait de la passer d'un job à l'autre (un artefact, ou un envoi vers un registre dès `docker`) : ce n'est pas fait.

**2. `dev` peut revenir en arrière.** Le groupe `concurrency` ordonne les envois qui sont **en attente en même temps**. Il n'empêche pas de relancer, depuis l'interface de GitHub, un **ancien** passage de la CI : son job `publish` repart avec **son** commit et déplace l'étiquette `dev` sur cette ancienne image. L'étiquette `sha-<commit>`, elle, reste exacte. Pour savoir ce que contient `dev`, lisez l'étiquette `org.opencontainers.image.revision` de l'image, pas son nom.

## Tirer l'image

```bash
docker pull ghcr.io/baptistedev-fullstack/symfony-junior-plus-plus-nv4:dev
```

Elle contient les outils de développement, les fichiers `.env` du dépôt et les tests : voir [docker.md](docker.md#une-image-de-développement-pas-de-production). Elle ne démarre pas en production avec les secrets du dépôt.
