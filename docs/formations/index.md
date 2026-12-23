# Le guide de formation

Ce niveau pousse des données du serveur vers le navigateur. Les fiches se lisent dans l'ordre : chacune suppose les précédentes. Le code est à côté, et chaque fiche dit où le voir.

## Ce que vous saurez expliquer

Après les huit fiches, vous saurez répondre à ces questions :

- Pourquoi pousser un morceau de page plutôt que du JSON, et pourquoi garder une demande en filet de sécurité ?
- À quoi ressemble un flux SSE, et comment le lire avec `curl` ?
- Pourquoi le hub Mercure peut vivre dans le serveur web, et ce que cela coûte ?
- Comment un seul gabarit Twig sert la page, l'état et le message ?
- Que contient le jeton d'un arbitre, et pourquoi un seul motif d'adresse ?
- Comment la page ne dit jamais « En direct » avec un score faux ?
- À quoi servent le verrou, la version et l'ordre, quand deux arbitres cliquent ensemble ?
- Comment tester ce qui se passe dans un navigateur, et prouver qu'un test échoue quand il le doit ?

## L'ordre de lecture

| Fiche | Titre | Ce qu'elle répond |
|---|---|---|
| [1](01-pousser-ou-demander.md) | Pousser ou demander | Les trois approches, WebSocket, le choix de ce niveau |
| [2](02-sse-et-mercure.md) | SSE et Mercure | Lire un flux à la main, les sujets, les jetons, `match=` |
| [3](03-le-hub-dans-frankenphp.md) | Le hub dans FrankenPHP | Le Caddyfile, `{$X}` contre `{env.X}`, les fils PHP, le transport `local` |
| [4](04-turbo-streams-pour-tous.md) | Turbo Streams pour tous | Un gabarit pour la page, l'état et le message ; `morph` ; `data-version` |
| [5](05-canal-prive.md) | Le canal privé | Le jeton décodé, le motif, le piège du cookie, l'expiration, la déconnexion |
| [6](06-coupures-et-rattrapage.md) | Coupures et rattrapage | Les cinq façons de perdre un but, les états de `live`, ce que promet « En direct » |
| [7](07-deux-arbitres.md) | Deux arbitres | Le verrou, la version, l'ordre, ce que `flock` change |
| [8](08-tester-un-vrai-navigateur.md) | Tester un vrai navigateur | Panther, deux Chrome, les témoins, la méthode |

La fiche 6 est le cœur du niveau. Si vous n'en lisez qu'une après la première, lisez celle-là.

## Le trajet d'un clic

Karim clique sur « But pour Lyon ». Voici ce qui se passe, fichier par fichier, jusqu'à l'écran d'une spectatrice.

```mermaid
sequenceDiagram
    participant K as Navigateur de Karim
    participant S as Symfony (PHP)
    participant D as Base de données
    participant H as Hub (Caddy)
    participant V as Navigateur de la spectatrice

    K->>S: POST /arbitre/matchs/1/but-domicile (version, jeton)
    Note over S: access_control : ROLE_REFEREE<br/>#[Lock] : prend « scores-game-1 »
    S->>S: RefereeController::apply() : jeton CSRF, version vue
    S->>D: Scorekeeper::apply() : Game + ScoreEntry, un seul flush()
    D-->>S: version 7 devient 8
    S->>H: LivePublisher : message public (score) puis privé (panneau)
    H-->>V: data: turbo-stream replace score-1 (version 8)
    S-->>K: 303 vers la page de l'arbitre (le verrou est libéré)
    Note over V: Turbo : guardVersion ignore un message plus vieux,<br/>morph remplace le bloc du score
```

Les étapes, dans l'ordre :

| # | Ce qui se passe | Où |
|---|---|---|
| 1 | Le formulaire du bouton envoie `version` et `_token` | [templates/referee/_panel.html.twig](../../templates/referee/_panel.html.twig) |
| 2 | Le pare-feu exige le rôle d'arbitre pour tout `/arbitre` | [config/packages/security.yaml](../../config/packages/security.yaml) |
| 3 | `#[Lock]` prend le verrou de ce match, avant les arguments | [src/Controller/RefereeController.php](../../src/Controller/RefereeController.php), [config/packages/lock.yaml](../../config/packages/lock.yaml) |
| 4 | Le contrôleur vérifie le jeton et lit la version vue | [src/Controller/RefereeController.php](../../src/Controller/RefereeController.php) |
| 5 | La version vue est-elle l'actuelle ? L'action est-elle permise ? Écriture du match et du journal | [src/Game/Scorekeeper.php](../../src/Game/Scorekeeper.php), [src/Entity/Game.php](../../src/Entity/Game.php) |
| 6 | Deux messages sont fabriqués avec les gabarits de la page | [src/Live/LivePublisher.php](../../src/Live/LivePublisher.php), [templates/live/score.stream.html.twig](../../templates/live/score.stream.html.twig), [templates/live/panel.stream.html.twig](../../templates/live/panel.stream.html.twig) |
| 7 | Ils partent au hub par HTTP, avec un jeton d'éditeur, dans un budget de 3 s | [src/Live/BudgetedHttpClient.php](../../src/Live/BudgetedHttpClient.php), [config/packages/mercure.yaml](../../config/packages/mercure.yaml) |
| 8 | Le hub les envoie aux abonnés : le score à tous, le panneau aux arbitres | [docker/Caddyfile](../../docker/Caddyfile) |
| 9 | Le navigateur de la spectatrice les reçoit par sa source `EventSource` | [templates/live/_source.html.twig](../../templates/live/_source.html.twig) |
| 10 | Turbo les affiche ; la garde de version écarte un message en retard | [assets/live/fragments.js](../../assets/live/fragments.js), [assets/controllers/live_controller.js](../../assets/controllers/live_controller.js) |
| 11 | La réponse de Karim est une redirection `303` : sa page se recharge avec le message « Enregistré » | [src/Controller/RefereeController.php](../../src/Controller/RefereeController.php) |

Et si la spectatrice n'était pas connectée à l'étape 9 ? Le message est perdu pour elle, le hub n'en garde rien. Quand son flux se rouvre, sa page redemande l'état à [`/matchs/1/etat`](../../src/Controller/GameController.php), qui répond avec les mêmes fragments, et l'affiche. C'est [la fiche 6](06-coupures-et-rattrapage.md).

## Les documents autour

| Document | Contenu |
|---|---|
| [README](../../README.md) | Démarrer, comptes de démonstration, essayer à deux fenêtres, routes, limites connues |
| [arborescence.md](../arborescence.md) | Chaque dossier et fichier du projet |
| [base-de-donnees.md](../base-de-donnees.md) | Les trois tables, les relations, les données de démonstration |
| [versions.md](../versions.md) | PHP, Symfony, chaque paquet, chaque image, les nouveautés vérifiées |
| [docker.md](../docker.md) | Les conteneurs, l'ordre de démarrage, l'image de développement, le nombre de fils |
| [ci-cd.md](../ci-cd.md) | Chaque étape de la CI, et la publication sur GHCR |
