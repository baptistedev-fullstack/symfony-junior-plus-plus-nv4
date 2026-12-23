# 1. Pousser ou demander

## Ce que c'est

Un spectateur regarde le score d'un match. Un arbitre le change. Comment le navigateur du spectateur l'apprend-il ?

Il y a deux familles de réponses. Le navigateur **demande** (il interroge le serveur, encore et encore). Ou le serveur **pousse** (il envoie sans qu'on lui demande, dès que le score change). Ce niveau pousse, et garde une demande en filet de sécurité.

## Les trois approches

Les trois approches reçoivent le même but : l'arbitre clique, le score passe de 2 - 1 à 3 - 1, et le navigateur du spectateur doit l'afficher.

### A. Le serveur envoie un fragment de page (Turbo Stream) par Mercure

C'est le choix de ce niveau. Le serveur fabrique le morceau de page qui change (le bloc du score), l'enveloppe dans un élément `<turbo-stream>`, et le publie sur un **hub Mercure**. Le hub le transmet à chaque navigateur abonné. Turbo, déjà chargé dans la page, remplace le bloc.

```html
<turbo-stream action="replace" method="morph" target="score-1" data-version="8">
    <template>
        <div id="score-1" data-version="8" class="score"> … 3 - 1 … </div>
    </template>
</turbo-stream>
```

Ce texte est le message réel du hub, lu avec `curl` (voir [la fiche 2](02-sse-et-mercure.md#lire-un-flux-à-la-main)). Aucun JavaScript écrit à la main ne construit de HTML : le gabarit Twig qui a affiché la page est celui qui fabrique le message (voir [la fiche 4](04-turbo-streams-pour-tous.md)).

- **Pour :** un seul gabarit pour la page et le message, pas de JavaScript d'affichage à écrire, le navigateur se reconnecte tout seul.
- **Contre :** il faut un hub (ici, dans le serveur web), et le serveur est lié à la forme de la page : le message contient du HTML, pas des données.

### B. Le serveur envoie du JSON, un contrôleur Stimulus fabrique la page

Le message serait `{"game": 1, "home": 3, "away": 1, "version": 8}`. Un contrôleur Stimulus le lit et écrit « 3 - 1 » dans la page. Le transport peut rester Mercure : seul le contenu change.

- **Pour :** le message est petit, et un autre client (une application mobile) peut le lire aussi.
- **Contre :** la page est dessinée **deux fois** : en Twig au premier affichage, en JavaScript à chaque message. Deux dessins finissent par différer (la date, l'échappement d'un nom comme « Racing d'Arras & Artois »). Il y a aussi du JavaScript de plus à tester.

### C. Le navigateur interroge le serveur (polling)

Toutes les N secondes, la page demande l'état et le remplace. Aucun hub, aucune connexion longue.

- **Pour :** c'est la plus simple, et elle marche partout.
- **Contre :** le délai est N secondes au pire, et chaque spectateur coûte une requête PHP par intervalle, qu'il y ait un but ou non. Exemple : 60 spectateurs qui interrogent chaque seconde font 60 requêtes PHP par seconde, presque toutes pour apprendre que rien n'a changé.

## WebSocket, en deux phrases

Un WebSocket est un canal à double sens ouvert sur une seule connexion : le navigateur et le serveur y envoient quand ils veulent. Ici, le navigateur n'envoie jamais de score par ce canal (une saisie est un formulaire `POST` ordinaire), donc le double sens ne sert à rien, et Mercure (qui s'appuie sur SSE, du simple HTTP à sens unique, avec reconnexion automatique du navigateur) suffit.

## Le choix de ce niveau

**A, avec C en filet de sécurité.** Les spectateurs reçoivent les fragments par Mercure. Si un message se perd, la page redemande l'état au serveur (la même adresse `/etat`, qui répond avec les mêmes fragments) toutes les minutes, à chaque reconnexion et quand l'onglet redevient visible. Voir [la fiche 6](06-coupures-et-rattrapage.md).

Pourquoi garder la demande ? Parce que **pousser n'est pas fiable à lui seul**. Un message n'est livré qu'aux abonnés connectés à cet instant. Le hub de ce projet ne garde aucun historique ([la fiche 3](03-le-hub-dans-frankenphp.md#pas-dhistorique)) : celui qui se reconnecte ne reçoit pas ce qu'il a manqué. Le but perdu ne se rattrape qu'en redemandant.

## Où le voir dans ce projet

| Ce que vous cherchez | Où |
|---|---|
| Le gabarit commun du score (page et message) | [templates/game/_score.html.twig](../../templates/game/_score.html.twig) et [templates/live/score.stream.html.twig](../../templates/live/score.stream.html.twig) |
| La publication après une saisie | [src/Live/LivePublisher.php](../../src/Live/LivePublisher.php) |
| La page qui s'abonne | [templates/live/_source.html.twig](../../templates/live/_source.html.twig) |
| Le filet de sécurité | [assets/controllers/live_controller.js](../../assets/controllers/live_controller.js) |
| L'adresse qui rend l'état | [src/Controller/GameController.php](../../src/Controller/GameController.php) |

## À essayer

1. Ouvrez `/matchs/1` dans une fenêtre et regardez l'onglet « Réseau » des outils du navigateur : une requête `mercure?match=…` reste en attente, sans jamais finir. C'est le flux.
2. Saisissez un but depuis la page de l'arbitre : le flux de la fenêtre du spectateur reçoit un message, et **aucune autre requête ne part de cette fenêtre**. C'est la différence avec le polling, qui enverrait une requête à chaque intervalle.
3. Attendez une minute : une requête `/matchs/1/etat` part, même sans but. C'est le filet de sécurité.

## Commandes officielles utilisées

```bash
composer require symfony/ux-turbo
composer require symfony/mercure-bundle
```

`symfony/ux-turbo` apporte Turbo, `turbo_stream_from()` et le format `<turbo-stream>`. `symfony/mercure-bundle` apporte le client du hub (`Authorization`, `HubInterface`) et son réglage. Les versions de ce niveau sont dans [docs/versions.md](../versions.md).

## À retenir

- Pousser donne un délai court et peu de requêtes ; demander est simple et sûr. Ce niveau fait les deux : le but arrive par le hub, et une demande rattrape ce qui s'est perdu.
- Envoyer un fragment de page (A) évite de dessiner la page deux fois. Envoyer des données (B) est préférable si d'autres clients que le navigateur les lisent.
- Un WebSocket sert quand le navigateur parle aussi à travers le canal. Ici, il ne parle pas : SSE suffit.
