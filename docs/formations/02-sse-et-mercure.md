# 2. SSE et Mercure

## Ce que c'est

**SSE** (Server-Sent Events) est un format de réponse HTTP qui ne se termine pas. Le serveur répond `200` avec `Content-Type: text/event-stream`, garde la connexion ouverte, et écrit de petits blocs de texte quand il a quelque chose à dire. Dans le navigateur, la classe `EventSource` ouvre ce flux, lit les blocs, et **se reconnecte toute seule** quand il se ferme.

**Mercure** est un protocole (et un serveur, le **hub**) qui s'appuie sur SSE. Il ajoute ce que SSE n'a pas : plusieurs sujets, un moyen de publier, et des droits.

## Les mots à connaître

| Mot | Sens |
|---|---|
| Hub | Le serveur Mercure. Ici : un module de FrankenPHP, à `/.well-known/mercure` |
| Sujet (topic) | Un nom (une chaîne). On publie sur un sujet, on s'abonne à des sujets |
| Éditeur (publisher) | Qui publie : l'application Symfony, après une saisie |
| Abonné (subscriber) | Qui lit : un navigateur (ou `curl`) |
| Message (update) | Ce qu'on publie : un sujet, des données, un indicateur privé ou public |
| Jeton (JWT) | Une preuve signée, qui dit ce qu'on a le droit de faire (publier, s'abonner à quoi) |
| Émetteur du jeton (`iss`) | Qui a signé le jeton. Le hub n'accepte que l'émetteur qu'on lui a configuré |

Un sujet est un **identifiant, pas une adresse** : ici `https://scores.example/matchs/1`. Rien n'est jamais demandé à `scores.example`. Le nom est choisi pour être unique et lisible.

## Lire un flux à la main

Le site doit tourner (voir le [README](../../README.md#démarrage-avec-docker)). Dans un terminal :

```bash
curl -N -i "http://127.0.0.1:8080/.well-known/mercure?match=https%3A%2F%2Fscores.example%2Fmatchs%2F1"
```

`-N` empêche `curl` de garder la sortie en mémoire, `-i` montre les en-têtes. Voici la réponse (mesurée sur ce projet) :

```text
HTTP/1.1 200 OK
Cache-Control: private, no-cache, no-store, must-revalidate, max-age=0
Content-Type: text/event-stream
Incremental: ?1
Server: FrankenPHP Caddy
X-Accel-Buffering: no
Transfer-Encoding: chunked

:
```

Le `:` seul est un commentaire SSE, envoyé à l'ouverture. `curl` reste ensuite bloqué : c'est normal, le flux est ouvert. Il n'y a **pas** d'en-tête `Content-Encoding` : le flux n'est pas compressé (voir [la fiche 3](03-le-hub-dans-frankenphp.md#le-flux-nest-pas-compressé)).

Laissez ce terminal ouvert. Dans un autre, connectez-vous comme `karim@example.com`, ouvrez `/arbitre/matchs/1` et cliquez sur « But pour Lyon ». Le premier terminal reçoit :

```text
id: urn:uuid:01a2a01d-8867-7685-be6e-decdbb87c604
data: <turbo-stream action="replace" method="morph" target="score-1" data-version="8">
data:     <template>
data:         <div id="score-1" data-version="8" class="score">
data:     <p class="score-line">
data:         <span class="team team-home">Lyon</span>
data:         <strong class="score-value">3 - 1</strong>
data:         <span class="team team-away">Nantes</span>
data:     </p>
…
data: </turbo-stream>
```

Lisez le format : `id:` est l'identifiant du message, chaque ligne `data:` est une ligne des données, et **une ligne vide termine le message**. Les données sont le fragment `<turbo-stream>` de [la fiche 4](04-turbo-streams-pour-tous.md), tel quel.

Gardez `-N` : il désactive le tampon de `curl`. Dans un terminal, `curl` affiche les lignes dès qu'elles arrivent (mesuré dans un pseudo-terminal : la première ligne, `:`, est apparue tout de suite) ; mais dès que la sortie va dans un fichier ou dans un tube (`curl … | grep …`), il garde ce qu'il reçoit (mesuré : la même ligne n'est apparue qu'à la fin du flux). C'est la raison la plus courante de croire que « rien ne se passe ».

## Les sujets de ce projet

| Sujet | Public ou privé | Qui reçoit | Contenu |
|---|---|---|---|
| `https://scores.example/matchs` | public | tous les abonnés | Le score de n'importe quel match |
| `https://scores.example/matchs/{id}` | public | tous les abonnés | Le score de ce match |
| `https://scores.example/matchs/{id}/arbitrage` | privé | les arbitres abonnés | Le panneau de saisie et le journal, avec le nom des arbitres |

[`GameTopics`](../../src/Live/GameTopics.php) construit ces trois noms, et c'est le seul endroit qui le fait. Une saisie publie **deux messages** : le score, sur `/matchs/{id}` et `/matchs` à la fois (un message peut avoir plusieurs sujets), puis le panneau, sur `/matchs/{id}/arbitrage`, en privé. Le public ne reçoit jamais le second : même abonné au bon sujet, il n'a pas de jeton.

Essayez de lire tous les scores d'un coup, en vous abonnant à `/matchs` :

```bash
curl -N "http://127.0.0.1:8080/.well-known/mercure?match=https%3A%2F%2Fscores.example%2Fmatchs"
```

Un but sur le match 1 **et** un but sur le match 2 arrivent ici. L'abonné à `/matchs/1` n'a reçu que le premier.

## `match=`, et l'ancien `topic=`

Dans la version 1.0 du protocole, un abonné choisit ses sujets avec `match=`, et la valeur est comparée **telle quelle** : `match=https://scores.example/matchs/1` ne reçoit que ce sujet exact. Un abonné peut aussi demander un motif d'adresse avec `match_urlpattern=` (`:id` vaut un segment, voir [la fiche 5](05-canal-prive.md#le-motif-dadresse)).

Avant la 1.0, on écrivait `topic=`. Le hub de ce projet le **refuse** (essayé) :

```bash
curl -s -i "http://127.0.0.1:8080/.well-known/mercure?topic=https%3A%2F%2Fscores.example%2Fmatchs%2F1"
```

```text
HTTP/1.1 400 Bad Request
…
unknown topic matcher query parameter: "topic" (use "match" or "match_urlpattern")
```

Sans aucun paramètre, la réponse est `400` aussi : `missing "match" subscription parameter`.

**À la publication, le champ reste `topic=`** : seule la lecture a changé. Voir plus bas.

Pourquoi le savoir ? Parce que les anciens tutoriels écrivent `topic=`, et que `turbo_stream_listen()` (l'ancienne fonction Twig de Symfony UX Turbo) l'utilise. Avec le protocole 1.0, elle lève une exception (CHANGELOG de `symfony/ux-turbo`, version 3.6) : ce projet utilise `turbo_stream_from()`, qui écrit `match=`.

## Publier à la main

Publier demande un jeton de l'éditeur. Le projet en fabrique un, signé avec la clé `MERCURE_JWT_SECRET` ; à la main, avec la clé de développement du dépôt (publique) :

```bash
b64() { openssl base64 -A | tr '+/' '-_' | tr -d '='; }
KEY=cle-mercure-de-developpement-publique-ne-pas-utiliser-en-prod
HEADER=$(printf '{"typ":"at+jwt","alg":"HS256"}' | b64)
PAYLOAD=$(printf '{"iss":"https://localhost","aud":"http://127.0.0.1:8080/.well-known/mercure","sub":"app","client_id":"app","exp":%d,"authorization_details":[{"type":"https://mercure.rocks/authorization-detail","actions":["publish"],"topics":[{"match":"*"}]}]}' $(( $(date +%s) + 600 )) | b64)
SIGNATURE=$(printf '%s.%s' "$HEADER" "$PAYLOAD" | openssl dgst -sha256 -hmac "$KEY" -binary | b64)

curl -i -H "Authorization: Bearer $HEADER.$PAYLOAD.$SIGNATURE" \
  --data-urlencode "topic=https://scores.example/matchs/42" \
  --data-urlencode "data=bonjour" \
  http://127.0.0.1:8080/.well-known/mercure
```

Le hub répond `200` et l'identifiant du message. Un abonné à `…/matchs/42` reçoit `data: bonjour`. Ce qu'il faut remarquer dans le jeton :

- `iss` doit valoir ce que le hub attend (`MERCURE_JWT_ISSUER`, `https://localhost` ici). Avec `https://autre.example`, le hub répond **401** (essayé).
- La signature se fait avec la même clé que celle du hub. Avec une autre clé : 401 aussi (le script [verifier-direct.sh](../../tests/verifier-direct.sh) le joue à l'étape 7).
- `actions` dit ce que le jeton permet. Le même jeton avec `"subscribe"` à la place de `"publish"` est refusé en **403** : un jeton d'abonné ne publie pas (essayé).
- Sans jeton : 401.

Le champ de formulaire est `topic=` (plusieurs fois, pour plusieurs sujets), `data=` pour le contenu, et `private=on` pour un message privé.

## Où le voir dans ce projet

| Ce que vous cherchez | Où |
|---|---|
| Les sujets | [src/Live/GameTopics.php](../../src/Live/GameTopics.php) |
| La publication : deux messages, un public, un privé | [src/Live/LivePublisher.php](../../src/Live/LivePublisher.php) |
| La configuration du client du hub (adresse, clé, émetteur) | [config/packages/mercure.yaml](../../config/packages/mercure.yaml) |
| Le hub, côté serveur (clé, émetteur, anonymes) | [docker/Caddyfile](../../docker/Caddyfile) |
| Une page qui s'abonne | [templates/live/_source.html.twig](../../templates/live/_source.html.twig) |

## À essayer

1. Lisez le flux d'un match avec `curl -N`, puis saisissez un but : retrouvez `id:`, `data:` et la ligne vide.
2. Remplacez `match=` par `topic=` : lisez le `400`.
3. Abonnez-vous à `/matchs/1/arbitrage` **sans cookie** : le flux s'ouvre (`200`), mais un but ne vous envoie rien. Le hub ne refuse pas l'abonnement, il filtre ce qu'il envoie. Avec le cookie d'un arbitre (voir [la fiche 5](05-canal-prive.md)), le panneau arrive.
4. Publiez à la main avec le jeton ci-dessus, puis changez `iss`, puis `publish` en `subscribe`.

## Commandes officielles utilisées

```bash
composer require symfony/mercure-bundle
```

La recette ajoute `MERCURE_URL`, `MERCURE_PUBLIC_URL` et `MERCURE_JWT_SECRET` au fichier `.env`, et `config/packages/mercure.yaml`. Ce projet ajoute `MERCURE_JWT_ISSUER` et `MERCURE_COOKIE_NAME` (voir [la fiche 5](05-canal-prive.md)).

## À retenir

- Un flux SSE est une réponse HTTP qui ne finit pas. `curl -N` le lit sans navigateur.
- Un sujet est un nom. L'abonné s'abonne avec `match=` (exact) ou `match_urlpattern=` (motif). `topic=` n'est plus accepté à la lecture, mais reste le champ de la publication.
- Un jeton d'éditeur est signé avec la clé du hub, et porte l'émetteur attendu. Un jeton d'abonné ne publie pas.
- Un sujet privé s'abonne comme un public : le hub filtre à l'envoi. Un abonné anonyme ne reçoit pas les messages privés.
