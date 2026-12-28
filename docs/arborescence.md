# Arborescence

Chaque fichier suivi par Git a un rôle. La colonne « Origine » dit d'où il vient : « recette » désigne un fichier créé par la recette Flex d'un paquet, puis adapté ; « écrit » désigne un fichier écrit pour ce niveau.

Les dossiers `vendor/`, `var/`, `drivers/`, `assets/vendor/` et les fichiers `.env.local*` ne sont pas suivis par Git (voir [.gitignore](../.gitignore)).

## La racine

| Fichier | Origine | Rôle |
|---|---|---|
| [README.md](../README.md) | écrit | Démarrer, comptes de démonstration, essayer à deux fenêtres, routes, limites |
| [AGENTS.md](../AGENTS.md) | recette | Consignes de la recette Symfony pour les assistants de code |
| [composer.json](../composer.json), [composer.lock](../composer.lock) | recette, puis `composer require` | Les paquets et leurs versions exactes |
| [symfony.lock](../symfony.lock) | recette | Les recettes Flex déjà appliquées |
| [importmap.php](../importmap.php) | recette | Les modules JavaScript (Turbo, Stimulus) et le point d'entrée `app` ([versions.md](versions.md)) |
| [compose.yaml](../compose.yaml), [compose.override.yaml](../compose.override.yaml) | recette, puis écrit | Les services Docker : [docker.md](docker.md) |
| [Dockerfile](../Dockerfile) | écrit | L'image de développement : FrankenPHP, le site et le hub |
| [.dockerignore](../.dockerignore) | écrit | Ce que Docker ne copie pas dans l'image |
| [.env](../.env), [.env.dev](../.env.dev), [.env.test](../.env.test) | recette, puis écrit | Valeurs par défaut des variables d'environnement, sans secret (la clé Mercure de développement est publique) |
| [.gitignore](../.gitignore), [.editorconfig](../.editorconfig) | recette | Fichiers ignorés ; réglages d'éditeur |
| [.php-cs-fixer.dist.php](../.php-cs-fixer.dist.php), [phpstan.dist.neon](../phpstan.dist.neon) | écrit | Style du code, analyse statique |
| [phpunit.dist.xml](../phpunit.dist.xml) | recette, puis écrit | La configuration de PHPUnit : la suite par défaut, et la suite `e2e` à part |
| [.symfony.local.yaml](../.symfony.local.yaml) | recette | Réglages du serveur local de la CLI Symfony |
| [.github/workflows/ci.yml](../.github/workflows/ci.yml) | écrit | La CI : [ci-cd.md](ci-cd.md) |
| [LICENSE](../LICENSE) | écrit | La licence |

## `bin/`, `public/`, `docker/`

| Fichier | Rôle |
|---|---|
| [bin/console](../bin/console), [bin/phpunit](../bin/phpunit) | Les deux commandes d'entrée |
| [public/index.php](../public/index.php) | Le point d'entrée web |
| [docker/Caddyfile](../docker/Caddyfile) | Le serveur ET le hub Mercure, dans un même fichier : [la fiche 3](formations/03-le-hub-dans-frankenphp.md) |
| [docker/entrypoint.sh](../docker/entrypoint.sh) | Au démarrage du conteneur : contrôle les secrets de production et chauffe le cache |
| [docker/verifier-secrets-prod.php](../docker/verifier-secrets-prod.php) | Refuse de démarrer en production avec le secret ou la clé Mercure de développement |

## `config/`

| Fichier | Rôle |
|---|---|
| [config/services.yaml](../config/services.yaml) | Les paramètres du direct (budget du hub, durée du jeton, renouvellement) ; les services du dossier `src/` autowirés ; les redéclarations de `when@test` (faux hub, client enregistreur) |
| [config/bundles.php](../config/bundles.php) | Les bundles activés |
| [config/routes.yaml](../config/routes.yaml), `config/routes/` | Les routes viennent des attributs `#[Route]` des contrôleurs ; les fichiers de `routes/` ajoutent celles des bundles |
| [config/packages/mercure.yaml](../config/packages/mercure.yaml) | Le client du hub : adresses, clé, émetteur, nom du cookie, durée du jeton ([fiches 2 et 5](formations/05-canal-prive.md)) |
| [config/packages/ux_turbo.yaml](../config/packages/ux_turbo.yaml) | La protection CSRF par en-tête, et `ignore_cookie_domain_errors` |
| [config/packages/lock.yaml](../config/packages/lock.yaml) | Le verrou de la saisie, et ce que `flock` change ([fiche 7](formations/07-deux-arbitres.md)) |
| [config/packages/security.yaml](../config/packages/security.yaml) | Le fournisseur d'utilisateurs, la connexion, la déconnexion, le rôle d'arbitre sous `/arbitre`, le freinage des échecs |
| [config/packages/http_client.yaml](../config/packages/http_client.yaml) | Deux clients : celui du hub (délais) et celui de l'audit des paquets JavaScript (jeton GitHub) |
| [config/packages/asset_mapper.yaml](../config/packages/asset_mapper.yaml) | AssetMapper : âge minimal des paquets, empreintes d'intégrité |
| [config/packages/doctrine.yaml](../config/packages/doctrine.yaml), [doctrine_migrations.yaml](../config/packages/doctrine_migrations.yaml) | La base ; le dossier des migrations ([base-de-donnees.md](base-de-donnees.md)) |
| [config/packages/monolog.yaml](../config/packages/monolog.yaml), [cache.yaml](../config/packages/cache.yaml), [framework.yaml](../config/packages/framework.yaml), [form.yaml](../config/packages/form.yaml), [csrf_protection.yaml](../config/packages/csrf_protection.yaml), [routing.yaml](../config/packages/routing.yaml), [translation.yaml](../config/packages/translation.yaml), [twig.yaml](../config/packages/twig.yaml), [validator.yaml](../config/packages/validator.yaml) | Réglages par composant |
| [config/reference.php](../config/reference.php), [config/schema.json](../config/schema.json) | La description de toutes les options des bundles installés, et son schéma JSON. Régénérés par Symfony, à lire plutôt qu'à deviner |
| [config/preload.php](../config/preload.php) | Le préchargement de PHP en production |

## `src/`

| Fichier | Rôle |
|---|---|
| [src/Kernel.php](../src/Kernel.php) | Le noyau (recette) |
| [src/Entity/Game.php](../src/Entity/Game.php) | Un match : équipes, état, score, version, heure. `allows()` dit si une action est permise ; `apply()` la fait |
| [src/Entity/Member.php](../src/Entity/Member.php) | Un membre : email, nom, rôles, mot de passe haché |
| [src/Entity/ScoreEntry.php](../src/Entity/ScoreEntry.php) | Une ligne du journal : qui, quand, quelle action, le score avant et après |
| [src/Game/GameStatus.php](../src/Game/GameStatus.php), [ScoreAction.php](../src/Game/ScoreAction.php) | Les trois états d'un match ; les six actions d'un arbitre |
| [src/Game/Scorekeeper.php](../src/Game/Scorekeeper.php) | Le seul endroit qui écrit un score avec son journal : version, permission, `flush()` ([fiche 7](formations/07-deux-arbitres.md)) |
| [src/Game/ScoreRefused.php](../src/Game/ScoreRefused.php) | Le refus d'une saisie, avec le message à montrer à l'arbitre |
| [src/Live/GameTopics.php](../src/Live/GameTopics.php) | Les sujets Mercure : trois noms, un seul endroit ([fiche 2](formations/02-sse-et-mercure.md)) |
| [src/Live/LivePublisher.php](../src/Live/LivePublisher.php) | Publie le score (public) et le panneau (privé) après une saisie, sans jamais faire perdre le score |
| [src/Live/Delivery.php](../src/Live/Delivery.php) | Ce qui est parti au hub : tout, le score seul, ou pas le score. L'avertissement de l'arbitre en dépend |
| [src/Live/HubBudget.php](../src/Live/HubBudget.php), [BudgetedHttpClient.php](../src/Live/BudgetedHttpClient.php) | Le temps total des deux messages : trois secondes au plus |
| [src/Live/TurboStreamResponse.php](../src/Live/TurboStreamResponse.php) | La réponse des adresses d'état : des fragments, jamais gardés en cache |
| [src/Controller/GameController.php](../src/Controller/GameController.php) | Les pages publiques (liste, match) et leurs adresses d'état |
| [src/Controller/RefereeController.php](../src/Controller/RefereeController.php) | La page de l'arbitre, son état et la saisie (`#[Lock]`) |
| [src/Controller/SecurityController.php](../src/Controller/SecurityController.php) | La connexion |
| [src/Repository/GameRepository.php](../src/Repository/GameRepository.php), [MemberRepository.php](../src/Repository/MemberRepository.php), [ScoreEntryRepository.php](../src/Repository/ScoreEntryRepository.php) | Les requêtes. Un identifiant d'adresse qui n'est pas un entier de PostgreSQL ne trouve rien, et ne fait pas d'erreur |
| [src/DataFixtures/AppFixtures.php](../src/DataFixtures/AppFixtures.php) | Les données de démonstration : trois comptes, cinq matchs |
| [src/Migrations/Version20261222154720.php](../src/Migrations/Version20261222154720.php) | La migration qui crée les tables ([base-de-donnees.md](base-de-donnees.md)) |

## `templates/`

| Fichier | Rôle |
|---|---|
| [templates/base.html.twig](../templates/base.html.twig) | La page de base : en-tête, importmap, menu de connexion et de déconnexion |
| [templates/game/_score.html.twig](../templates/game/_score.html.twig) | Le score : **le** gabarit commun à la page, à l'état et au message ([fiche 4](formations/04-turbo-streams-pour-tous.md)) |
| [templates/game/index.html.twig](../templates/game/index.html.twig), [show.html.twig](../templates/game/show.html.twig) | La liste et la page d'un match |
| [templates/live/_source.html.twig](../templates/live/_source.html.twig) | Le direct d'une page : la source Mercure et le contrôleur `live` |
| [templates/live/score.stream.html.twig](../templates/live/score.stream.html.twig), [panel.stream.html.twig](../templates/live/panel.stream.html.twig) | Les messages et les états : le score et le panneau, enveloppés dans un `<turbo-stream>` |
| [templates/referee/show.html.twig](../templates/referee/show.html.twig), [_panel.html.twig](../templates/referee/_panel.html.twig) | La page de l'arbitre, et son panneau de saisie avec le journal |
| [templates/security/login.html.twig](../templates/security/login.html.twig) | La connexion |
| [templates/bundles/TwigBundle/Exception/](../templates/bundles/TwigBundle/Exception/error.html.twig) | Les pages d'erreur 403, 404 et les autres, sans trace technique |

## `assets/`

| Fichier | Rôle |
|---|---|
| [assets/app.js](../assets/app.js) | Le point d'entrée : Stimulus, Turbo, la feuille de style |
| [assets/stimulus_bootstrap.js](../assets/stimulus_bootstrap.js), [assets/controllers.json](../assets/controllers.json) | Le démarrage de Stimulus, et ce que les paquets UX activent (Turbo, le flux Mercure) |
| [assets/controllers/live_controller.js](../assets/controllers/live_controller.js) | Le contrôleur `live` : l'état de la connexion, le rattrapage ([fiche 6](formations/06-coupures-et-rattrapage.md)) |
| [assets/live/fragments.js](../assets/live/fragments.js) | Afficher des fragments, ignorer les retardataires |
| [assets/live/state_request.js](../assets/live/state_request.js) | Demander l'état au serveur : délai de cinq secondes, redirection non suivie |
| [assets/live/renewal.js](../assets/live/renewal.js) | Recharger la page de l'arbitre avant l'expiration de son jeton |
| [assets/styles/app.css](../assets/styles/app.css) | La feuille de style, écrite à la main |

## `tests/`

| Fichier | Ce qu'il vérifie |
|---|---|
| [tests/Entity/GameTest.php](../tests/Entity/GameTest.php) | Chaque couple état, score et action : permis ou refusé |
| [tests/Game/](../tests/Game) | `Scorekeeper` : les refus, la course entre deux vrais processus PHP |
| [tests/Live/](../tests/Live) | Les sujets, la publication, le budget du hub, un hub lent |
| [tests/Controller/](../tests/Controller) | Les pages, la connexion, la saisie sous verrou, la page de l'arbitre, les adresses d'état |
| [tests/Config/](../tests/Config) | La configuration de Mercure, des journaux et du jeton de l'audit JavaScript |
| [tests/Docker/](../tests/Docker) | L'image, la CI et le refus des secrets de développement en production |
| [tests/DataFixtures/AppFixturesTest.php](../tests/DataFixtures/AppFixturesTest.php) | Les données de démonstration |
| [tests/Docs/DocsConsistencyTest.php](../tests/Docs/DocsConsistencyTest.php) | Cette documentation : liens, ancres, versions, routes, tableaux, états, chiffres |
| [tests/E2E/](../tests/E2E) | Les tests de navigateurs (suite `e2e`) : [fiche 8](formations/08-tester-un-vrai-navigateur.md) |
| [tests/Support/](../tests/Support) | Ce que les tests partagent : faux hub, compteur de requêtes, client enregistreur |
| [tests/verifier-direct.sh](../tests/verifier-direct.sh), [tests/compose.prod.yaml](../tests/compose.prod.yaml) | Le direct en production, sur l'image construite |
| [tests/verifier-envoi.sh](../tests/verifier-envoi.sh), [tests/envoyer-image.sh](../tests/envoyer-image.sh) | L'envoi de l'image avec nouvelles tentatives, et son essai avec un faux `docker` |
| [tests/verifier-couverture.php](../tests/verifier-couverture.php) | Le seuil de couverture |
| [tests/bootstrap.php](../tests/bootstrap.php), [tests/object-manager.php](../tests/object-manager.php) | L'amorce de PHPUnit ; le gestionnaire que PHPStan lit |
| [tests/TrustedHostsTest.php](../tests/TrustedHostsTest.php) | Un hôte inconnu est refusé, les deux noms locaux sont acceptés |
