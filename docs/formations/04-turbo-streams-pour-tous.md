# 4. Turbo Streams pour tous

## Ce que c'est

Un **Turbo Stream** est un morceau de HTML qui dit à Turbo quoi faire dans la page : remplacer un élément, en ajouter un, en retirer un. Il s'écrit avec un élément `<turbo-stream>` :

```html
<turbo-stream action="replace" method="morph" target="score-1" data-version="8">
    <template>
        <div id="score-1" data-version="8" class="score"> … </div>
    </template>
</turbo-stream>
```

- `action="replace"` : remplacer l'élément ciblé ;
- `target="score-1"` : l'élément dont l'identifiant est `score-1` ;
- `method="morph"` : ne pas remplacer le bloc d'un coup, mais **comparer** l'ancien et le nouveau, et ne modifier que ce qui diffère ;
- `data-version="8"` : un attribut de ce projet (voir plus bas), lu par son JavaScript ;
- `<template>` : le nouveau contenu.

Un Turbo Stream peut venir de trois endroits : la réponse à un formulaire, un flux Mercure, ou une réponse que le JavaScript applique lui-même. Ce projet utilise les deux derniers.

## Pourquoi ça existe

Le point fort de ce niveau est que **la page, l'état et le message sont le même gabarit**. Une seule description du score en Twig, trois usages :

| Usage | Quand | Fichier |
|---|---|---|
| **La page** | Le premier affichage d'un match | [templates/game/_score.html.twig](../../templates/game/_score.html.twig), inclus par [show.html.twig](../../templates/game/show.html.twig) et [index.html.twig](../../templates/game/index.html.twig) |
| **L'état** | Le rattrapage : la page redemande où en est le match | [templates/live/score.stream.html.twig](../../templates/live/score.stream.html.twig), rendu par `/matchs/{id}/etat` et `/etat` |
| **Le message** | Une saisie vient d'être enregistrée | le même [score.stream.html.twig](../../templates/live/score.stream.html.twig), rendu par [LivePublisher](../../src/Live/LivePublisher.php) |

`score.stream.html.twig` n'écrit pas le score : il enveloppe `game/_score.html.twig` dans un `<turbo-stream>`. Le HTML du score, lui, n'existe qu'à **un** endroit. Si vous changez la date ou ajoutez une ligne, la page, l'état et le message changent ensemble, et ne peuvent pas diverger.

Le panneau de saisie des arbitres suit le même schéma : [referee/_panel.html.twig](../../templates/referee/_panel.html.twig) pour la page, [panel.stream.html.twig](../../templates/live/panel.stream.html.twig) pour l'état et le message.

### Ce que ces gabarits ne doivent pas lire

Le même message part vers **tous** les abonnés. Le gabarit ne peut donc rien lire qui dépende de celui qui regarde : ni `app.user`, ni la requête, ni la session. Les gabarits le disent en commentaire. Le jeton CSRF des formulaires du panneau, par exemple, est **sans état** : le même pour tous ([la fiche 7](07-deux-arbitres.md#le-jeton-csrf-derrière-un-proxy)), sinon un message rendu pour un arbitre ne vaudrait pas pour l'autre.

Ce qui dépend de l'utilisateur reste hors du fragment. Le lien « Saisir ce match (arbitres) » de [show.html.twig](../../templates/game/show.html.twig), visible des arbitres seulement, est à côté du score et non dedans.

### L'adresse d'état

`/matchs/1/etat` répond **avec les mêmes fragments** que le hub, en `text/vnd.turbo-stream.html`. Mesuré :

```text
HTTP/1.1 200 OK
Cache-Control: no-store, private
Content-Type: text/vnd.turbo-stream.html; charset=UTF-8
```

[TurboStreamResponse](../../src/Live/TurboStreamResponse.php) fixe ces deux en-têtes : le type, et `no-store`, parce que cette réponse dit l'état de **maintenant** et ne doit jamais venir d'un cache. La page applique elle-même cette réponse, avec `Turbo.renderStreamMessage()` ([assets/live/fragments.js](../../assets/live/fragments.js)).

C'est ce qui rend le rattrapage simple : « rattraper » veut dire « afficher les fragments que le serveur donne », par le chemin exact qu'aurait pris un message.

Pour la page de l'arbitre, [`app_referee_state`](../../src/Controller/RefereeController.php) renvoie deux fragments à la suite : le score, puis le panneau.

## `turbo_stream_from()`

La page demande le flux avec la fonction Twig `turbo_stream_from()` (Symfony UX Turbo), dans [templates/live/_source.html.twig](../../templates/live/_source.html.twig) :

```twig
{{ turbo_stream_from(topics, private: private|default(false)) }}
```

Elle écrit un élément personnalisé, que le JavaScript de Turbo ouvre en `EventSource` :

```html
<turbo-mercure-stream-source src="http://127.0.0.1:8080/.well-known/mercure?match=https%3A%2F%2Fscores.example%2Fmatchs%2F1">
```

(Mesuré sur la page publique d'un match : aucun cookie n'est posé.) Pour la page d'un arbitre, l'élément porte l'attribut `private`, et la fonction pose un cookie : [la fiche 5](05-canal-prive.md). Le `match=` est répété, une fois par sujet.

`turbo_stream_from()` date de la version 3.1 de `symfony/ux-turbo`, qui a déprécié `turbo_stream_listen()` ; l'option `ignore_cookie_domain_errors` (version 3.7) est utilisée dans [config/packages/ux_turbo.yaml](../../config/packages/ux_turbo.yaml). Ce ne sont pas des nouveautés de Symfony 8.2 : voir [docs/versions.md](../versions.md).

## `morph`

Avec `replace` tout court, le bloc ciblé est **remplacé** : le navigateur jette l'ancien, construit le nouveau. Tout l'état du DOM qui n'est pas dans le HTML disparaît : le focus, une sélection, un champ à moitié saisi, la position dans une liste.

Avec `method="morph"`, Turbo (via la bibliothèque idiomorph) **compare** l'ancien et le nouveau bloc et ne change que ce qui diffère. Dans ce projet :

- Le panneau de saisie de l'arbitre est renvoyé à chaque saisie, y compris celle de son collègue. Avec `morph`, le bouton sur lequel l'arbitre a le focus **le garde** quand un message arrive. [testTheOtherRefereeSeesTheJournalAndKeepsFocus](../../tests/E2E/RefereeLiveTest.php) le vérifie dans un vrai Chrome.
- Sur la page publique, la zone qui entoure le score porte `aria-live="polite"` pour les lecteurs d'écran. Seul le texte qui change est modifié, donc seul ce qui a changé (le score, l'état) est annoncé, pas la date. Un `replace` réécrirait tout le bloc, et la zone annoncerait tout.

`morph` est du HTML ordinaire côté serveur : aucun JavaScript à écrire.

## `data-version`

Chaque élément remplacé porte `data-version="N"`, le numéro de version du match en base. Il monte d'un cran à chaque saisie enregistrée ([la fiche 7](07-deux-arbitres.md)).

La page l'utilise pour **ignorer un fragment en retard**. [skipIfStale](../../assets/live/fragments.js) est branché sur l'événement `turbo:before-stream-render` : avant d'appliquer un fragment, il compare la version qu'il porte à celle de l'élément affiché. Si elle n'est **pas strictement plus grande**, le fragment est abandonné.

Pourquoi un fragment arrive-t-il en retard ? Une page qui se rattrape demande `/etat` (version 9), et un message de la version 8, parti avant, arrive après : sans la garde, le score reviendrait à 8. C'est le cas de [testALateMessageNeverLowersTheScore](../../tests/E2E/ReconnectionTest.php) ; avec la garde retirée du contrôleur, ce test échoue (essayé).

Deux détails du code :

- La version est comparée **deux fois** : à l'arrivée du fragment, puis juste avant le rendu. Turbo attend un affichage entre les deux, et un fragment plus récent peut passer devant.
- Un fragment sans version est considéré en retard si l'élément affiché en a une : mieux vaut ignorer que de reculer.

La version ne sert **pas** de jeton ni de droit : c'est une aide à l'ordre. Le serveur, lui, l'utilise aussi pour refuser une saisie sur un écran périmé ([la fiche 7](07-deux-arbitres.md)).

## Où le voir dans ce projet

| Ce que vous cherchez | Où |
|---|---|
| Le gabarit commun du score | [templates/game/_score.html.twig](../../templates/game/_score.html.twig) |
| Son enveloppe `<turbo-stream>` | [templates/live/score.stream.html.twig](../../templates/live/score.stream.html.twig) |
| Les adresses d'état | [src/Controller/GameController.php](../../src/Controller/GameController.php) |
| La réponse en fragments | [src/Live/TurboStreamResponse.php](../../src/Live/TurboStreamResponse.php) |
| La garde de version | [assets/live/fragments.js](../../assets/live/fragments.js) |
| Le message publié | [src/Live/LivePublisher.php](../../src/Live/LivePublisher.php) |

## À essayer

1. `curl http://127.0.0.1:8080/matchs/1/etat` : lisez le fragment. Il est identique à ce que `curl -N` reçoit du hub après un but.
2. Dans les outils du navigateur, sur la page d'un match, tapez `document.getElementById('score-1').dataset.version`, puis saisissez un but : la valeur monte d'un cran.
3. Changez le texte de `_score.html.twig` (par exemple, ajoutez un mot au statut), reconstruisez (`docker compose up -d --build`) : la page **et** le message portent le changement.
4. Sur la page d'un arbitre, mettez le focus sur un bouton avec la touche Tab, et faites saisir un but par l'autre arbitre : le focus reste.

## Commandes officielles utilisées

```bash
composer require symfony/ux-turbo
php bin/console importmap:install
```

`importmap:install` copie Turbo et Stimulus dans `assets/vendor/` (AssetMapper). Les versions sont dans [docs/versions.md](../versions.md).

## À retenir

- Un gabarit pour la page, l'état et le message : ils ne peuvent pas diverger. Le gabarit ne lit rien qui dépende de l'utilisateur.
- `/etat` répond avec les fragments du hub : rattraper, c'est appliquer ces fragments.
- `morph` modifie ce qui change : le focus, les lecteurs d'écran et les champs saisis y gagnent.
- `data-version` fait ignorer le fragment qui arrive après un plus récent.
