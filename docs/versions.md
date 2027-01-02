# Versions

Les versions de ce niveau. [tests/Docs/DocsConsistencyTest.php](../tests/Docs/DocsConsistencyTest.php) compare ce document à [composer.lock](../composer.lock), [composer.json](../composer.json), [importmap.php](../importmap.php), au [Dockerfile](../Dockerfile), à [compose.yaml](../compose.yaml) et à [ci.yml](../.github/workflows/ci.yml) : le test échoue si une version ne correspond plus.

Pour lire une contrainte comme `8.2.*` ou `^3.8`, voir [la fiche sur Composer](https://github.com/baptistedev-fullstack/symfony-debutant-nv1/blob/main/docs/formations/02-composer-et-flex.md).

## Socle

| Élément | Version | Rôle |
|---|---|---|
| PHP | 8.5.14 | Le langage. Version de l'image Docker. `composer.json` exige 8.5.12 au minimum |
| Symfony | 8.2.* | Le framework. Les composants Symfony sont limités à cette branche |
| FrankenPHP | 1.14.3 | Le serveur web et PHP, et le hub Mercure, voir [docker.md](docker.md). L'image de base est épinglée par son digest, l'étiquette est en commentaire dans le [Dockerfile](../Dockerfile) |
| Caddy | 2.11.9 | Le serveur web sous FrankenPHP. Relevé dans l'image (`frankenphp version`), non contrôlé par le test |
| Module Mercure de Caddy | 1.1.6 | Le hub. Relevé dans l'image, non contrôlé par le test |
| PostgreSQL | 16 | La base, voir [base-de-donnees.md](base-de-donnees.md). Image épinglée par digest |
| Turbo | 8.0.23 | La bibliothèque JavaScript de navigation et de flux, servie par AssetMapper (voir [importmap.php](../importmap.php)) |
| Stimulus | 3.2.2 | Le cadre des contrôleurs JavaScript, servi par AssetMapper |
| chromedriver | 159.0.8154.112 | Le pilote de Chrome des tests de navigateurs. Relevé ici (`drivers/chromedriver --version`) ; il change avec la version de Chrome installée |

La CI demande PHP `8.5` : elle reçoit la dernière version disponible de cette branche (voir [ci-cd.md](ci-cd.md)).

Le protocole Mercure utilisé est la version 1.0 (`match=`, jetons au format RFC 9068) : voir [la fiche 2](formations/02-sse-et-mercure.md).

**Un paquet du système n'a pas de version figée : `linux-libc-dev`.** Il vient de l'image de base et contient des fichiers du noyau Linux, utiles à la compilation. Des failles y ont été corrigées après la construction de cette image. Le `Dockerfile` installe donc la version la plus récente, celle du jour de la construction. La ligne est à retirer quand une image de base plus récente contient la correction.

**Des failles connues restent dans l'image de PostgreSQL.** Relevé du 2 janvier 2027, avec Trivy : des failles graves y sont signalées, alors que c'est la version la plus récente de cette image. Pour PostgreSQL, presque toutes viennent de `gosu`, un petit outil qui ne sert qu'au démarrage. Il faut attendre que leurs auteurs publient une image corrigée, puis la mettre à jour ici.

## Images épinglées par digest

Une étiquette comme `postgres:16-alpine` peut être repoussée par ses auteurs : le même nom donnerait alors une autre image. Un **digest** (`sha256:…`) désigne une image précise, et ne bouge pas. Deux images sont épinglées ; ce tableau donne le début de chaque digest, et le fichier le reste :

| Image | Début du digest | Étiquette d'origine | Où |
|---|---|---|---|
| FrankenPHP (base de l'application) | `844173728f93` | `dunglas/frankenphp:1.14.3-php8.5.14-trixie` | [Dockerfile](../Dockerfile) |
| PostgreSQL | `e7642ac3e515` | `postgres:16-alpine` | [compose.yaml](../compose.yaml) et [ci.yml](../.github/workflows/ci.yml) (le service de la CI est le même) |

Le digest est celui de l'**index multi-architecture** : Docker en tire l'image qui convient à la machine (Apple Silicon ou Intel).

Il n'y a ni conteneur Mercure, ni conteneur de messagerie, ni worker : le hub est dans FrankenPHP.

Les actions de la CI sont épinglées de la même façon, par le SHA du commit de l'action, avec la version en commentaire : `actions/checkout` v7.0.1, `shivammathur/setup-php` 2.40.0, `actions/cache` v6.1.0, `actions/upload-artifact` v7.0.2.

## Ce que ce niveau utilise de nouveau, et ce qui ne l'est pas

Chaque ligne a été contrôlée dans le CHANGELOG du paquet (dans `vendor/`) ou dans son code, pas dans une description.

### Nouveau en Symfony 8.2

| Nouveauté | Depuis | Où |
|---|---|---|
| `#[Lock]` : un attribut de contrôleur qui prend un verrou avant d'appeler l'action, avec des `{nom}` de la route dans la clé ; et `ConcurrentRequestHttpException` quand le verrou est pris et qu'on n'attend pas | HttpKernel 8.2 | [RefereeController.php](../src/Controller/RefereeController.php), [la fiche 7](formations/07-deux-arbitres.md) |
| `LockBundle` : le composant Lock se configure à sa propre racine, `lock:` | Lock 8.2 | [lock.yaml](../config/packages/lock.yaml) |
| `AssetMapperBundle` : AssetMapper se configure à sa propre racine, `asset_mapper:` | AssetMapper 8.2 | [asset_mapper.yaml](../config/packages/asset_mapper.yaml) |
| `asset_mapper.minimum_release_age` : ne pas installer une version de paquet JavaScript trop récente (une semaine ici) | AssetMapper 8.2 | [asset_mapper.yaml](../config/packages/asset_mapper.yaml) |
| `asset_mapper.importmap_integrity_algorithms` : le navigateur refuse un fichier dont l'empreinte ne correspond pas | AssetMapper 8.2 | [asset_mapper.yaml](../config/packages/asset_mapper.yaml) |

### Ce qui n'est pas nouveau en 8.2 (à ne pas confondre)

| Élément | Depuis | Remarque |
|---|---|---|
| Le protocole Mercure 1.0 (`match=`, `authorization_details`) | `symfony/mercure` 0.8 (essai), 0.9 (par défaut) ; `symfony/mercure-bundle` 0.6 | Le hub de ce niveau refuse `topic=` à l'abonnement ([la fiche 2](formations/02-sse-et-mercure.md#match-et-lancien-topic)) |
| Plusieurs `setCookie()` dont les droits s'ajoutent | `symfony/mercure` 0.10 | [la fiche 5](formations/05-canal-prive.md#le-motif-dadresse) |
| `clear_cookie_on_logout` : le cookie Mercure effacé à la déconnexion | `symfony/mercure-bundle` 0.7 | Le CHANGELOG précise qu'un jeton déjà copié ou un flux déjà ouvert reste valable jusqu'à `exp` |
| `FrankenPhpHub`, marqué `@experimental` | `symfony/mercure` | Non utilisé : [la fiche 3](formations/03-le-hub-dans-frankenphp.md#hub-ou-frankenphphub) |
| `turbo_stream_from()` et `<turbo-mercure-stream-source>` ; `turbo_stream_listen()` déprécié | `symfony/ux-turbo` 3.1 | Avec le protocole 1.0, `turbo_stream_listen()` lève une exception (3.6) |
| Les motifs d'adresse (`:id`) des abonnements Turbo | `symfony/ux-turbo` 3.6 | [la fiche 5](formations/05-canal-prive.md#le-motif-dadresse) |
| L'option `ignore_cookie_domain_errors` | `symfony/ux-turbo` 3.7 | [ux_turbo.yaml](../config/packages/ux_turbo.yaml) |
| La prise en charge de PHP 8.5 et de Symfony 8 | `symfony/panther` 2.3 | Les tests de navigateurs |

Une chose à ne pas confondre non plus : le paquet `symfony/mercure` (le composant) n'est pas dans `composer.json`. Il vient avec `symfony/mercure-bundle` et `symfony/ux-turbo`. Version installée : `symfony/mercure` 0.10.0.

## Paquets de production (`require`)

| Paquet | Version | Rôle |
|---|---|---|
| `doctrine/doctrine-bundle` | 3.4.2 | Doctrine dans Symfony : la connexion et les services |
| `doctrine/doctrine-migrations-bundle` | 4.0.1 | Les migrations ([base-de-donnees.md](base-de-donnees.md)) |
| `doctrine/orm` | 3.8.0 | Les entités et la version qui refuse un écran périmé ([fiche 7](formations/07-deux-arbitres.md)) |
| `symfony/asset-mapper` | v8.2.3 | Servir et compiler les fichiers JavaScript et CSS, sans outil de construction |
| `symfony/clock` | v8.2.3 | L'heure injectée, donc simulable en test |
| `symfony/console` | v8.2.3 | `bin/console` |
| `symfony/dotenv` | v8.2.3 | La lecture de `.env` |
| `symfony/flex` | v2.12.0 | Les recettes à l'installation d'un paquet |
| `symfony/form` | v8.2.3 | Installé, **non utilisé** par le code du niveau : la page de connexion est du HTML écrit à la main, traité par `form_login` |
| `symfony/framework-bundle` | v8.2.3 | Le noyau du framework |
| `symfony/http-client` | v8.2.3 | Le client HTTP du hub (délai, durée maximale) et celui de l'audit des paquets JavaScript |
| `symfony/lock` | v8.2.3 | Le verrou de la saisie ([fiche 7](formations/07-deux-arbitres.md)) |
| `symfony/mercure-bundle` | v0.7.0 | Le client du hub Mercure et son réglage |
| `symfony/monolog-bundle` | v4.1.0 | Les journaux |
| `symfony/rate-limiter` | v8.2.3 | `login_throttling` : cinq échecs par quinze minutes |
| `symfony/runtime` | v8.2.1 | Le lancement de l'application |
| `symfony/security-bundle` | v8.2.3 | La connexion et le rôle d'arbitre |
| `symfony/stimulus-bundle` | v3.9.0 | Charger les contrôleurs Stimulus (`live`) |
| `symfony/translation` | v8.2.3 | Les messages de sécurité en français |
| `symfony/twig-bundle` | v8.2.3 | Les gabarits |
| `symfony/uid` | v8.2.3 | L'identifiant UUID v7 des lignes de journal |
| `symfony/ux-turbo` | v3.9.1 | Turbo, `turbo_stream_from()`, la source Mercure |
| `symfony/validator` | v8.2.3 | Installé, **non utilisé** par le code du niveau : aucune contrainte de validation dans `src/` |
| `symfony/yaml` | v8.2.3 | La lecture des fichiers de configuration |
| `twig/extra-bundle` | v3.32.0 | Les extensions de Twig regroupées |
| `twig/intl-extra` | v3.32.0 | Les filtres de format des dates, en français |

## Paquets de développement (`require-dev`)

| Paquet | Version | Rôle |
|---|---|---|
| `dama/doctrine-test-bundle` | v8.8.0 | Chaque test s'exécute dans une transaction annulée à la fin |
| `dbrekelmans/bdi` | 1.4.1 | Installer le `chromedriver` qui correspond au Chrome de la machine |
| `doctrine/doctrine-fixtures-bundle` | 4.3.1 | Les données de démonstration |
| `friendsofphp/php-cs-fixer` | v3.96.2 | Le style du code |
| `phpstan/extension-installer` | 1.4.4 | Branche les extensions de PHPStan toutes seules |
| `phpstan/phpstan` | 2.4.1 | L'analyse statique |
| `phpstan/phpstan-doctrine` | 2.1.10 | PHPStan qui comprend les entités et les requêtes |
| `phpstan/phpstan-symfony` | 2.1.3 | PHPStan qui comprend le conteneur de Symfony |
| `phpunit/phpunit` | 13.5.7 | Les tests |
| `symfony/browser-kit` | v8.2.3 | Le client de test (`createClient()`) |
| `symfony/css-selector` | v8.2.3 | Les sélecteurs CSS du crawler dans les tests de pages |
| `symfony/maker-bundle` | 1.68.0 | Les générateurs de code (`make:user`, `make:migration`) |
| `symfony/panther` | v2.4.0 | Piloter un vrai Chrome depuis PHP ([fiche 8](formations/08-tester-un-vrai-navigateur.md)) |
| `symfony/phpunit-bridge` | v8.2.1 | L'extension PHPUnit de Symfony |
| `symfony/process` | v8.2.3 | Les tests de concurrence lancent de vrais processus PHP, et les tests de navigateurs, `docker compose` |

## Comment le projet a été créé

Le projet est un squelette Symfony 8.2 (`symfony new … --version=8.2`) auquel les paquets ci-dessus ont été ajoutés avec `composer require`. L'historique exact des commandes n'a pas été conservé : [composer.json](../composer.json) et [composer.lock](../composer.lock) font foi. Pour retrouver les mêmes paquets dans un projet neuf :

```bash
composer require symfony/orm-pack symfony/security-bundle symfony/form symfony/validator symfony/translation symfony/clock symfony/uid symfony/lock symfony/rate-limiter symfony/http-client symfony/monolog-bundle symfony/twig-bundle symfony/asset-mapper symfony/stimulus-bundle symfony/ux-turbo symfony/mercure-bundle twig/extra-bundle twig/intl-extra
composer require --dev symfony/test-pack symfony/phpunit-bridge symfony/maker-bundle orm-fixtures dama/doctrine-test-bundle phpstan/phpstan phpstan/extension-installer phpstan/phpstan-symfony phpstan/phpstan-doctrine friendsofphp/php-cs-fixer symfony/panther dbrekelmans/bdi symfony/process
```

`symfony/orm-pack` et `symfony/test-pack` n'apparaissent pas dans `composer.json` : Flex les « défait » à l'installation et ajoute leurs paquets un par un. Le dossier a un `+` dans son nom, que Composer et Docker Compose refusent : le paquet s'appelle `baptistedev-fullstack/symfony-junior-plus-plus-nv4`, et le projet Compose `junior-plus-plus-nv4`.

Les paquets JavaScript (Turbo, Stimulus) sont dans [importmap.php](../importmap.php) et se téléchargent avec `php bin/console importmap:install` dans `assets/vendor/`, que Git ne suit pas.

## Durée de vie

`symfony console about` indique la fin de maintenance de Symfony 8.2 en juillet 2027 : ce n'est pas une version à support long. PHP 8.5 et PostgreSQL 16 sont des versions courantes, et les digests ci-dessus se renouvellent à la main quand il faut mettre à jour.
