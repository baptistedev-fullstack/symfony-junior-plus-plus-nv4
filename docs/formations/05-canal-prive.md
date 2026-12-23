# 5. Le canal privé

## Ce que c'est

Le score est public. Le **panneau de saisie** (les boutons, et le journal avec le nom des arbitres) ne l'est pas : il va aux arbitres seulement. Dans Mercure, on le fait avec un **sujet privé** et un **jeton d'abonné** que le navigateur de l'arbitre porte dans un cookie.

Le circuit, en cinq temps :

1. L'arbitre ouvre `/arbitre/matchs/1`. Symfony pose un cookie qui contient un jeton signé.
2. Le navigateur ouvre le flux du hub. Il envoie le cookie, comme n'importe quelle requête vers le même hôte.
3. Le hub lit le jeton, vérifie la signature et l'émetteur, et retient à quels sujets il donne droit.
4. Une saisie publie le panneau sur le sujet privé `https://scores.example/matchs/1/arbitrage`.
5. Le hub n'envoie ce message qu'aux abonnés dont le jeton le permet. Les autres, y compris les anonymes abonnés au même sujet, ne reçoivent rien.

## Ce que le jeton contient

Le cookie `mercure_access_token` est un JWT. Pour le lire, connectez-vous comme `karim@example.com`, ouvrez `/arbitre/matchs/1`, puis, avec les outils du navigateur (Application, Cookies) ou un fichier de cookies de `curl -c`, copiez sa valeur. Un JWT a trois parties séparées par des points : l'en-tête, les données, la signature. Les deux premières sont du JSON codé en base64 :

```bash
TOKEN=<la valeur du cookie>
for i in 1 2; do printf '%s' "$TOKEN" | cut -d. -f$i | tr '_-' '/+' \
  | awk '{while(length($0)%4)$0=$0"=";print}' | base64 -d | jq . ; done
```

Résultat, sur ce projet (mesuré ; les dates sont en secondes depuis 1970) :

```json
{ "typ": "at+jwt", "alg": "HS256" }
```

```json
{
  "exp": 1797986482,
  "iss": "https://localhost",
  "sub": "app",
  "client_id": "app",
  "aud": "http://127.0.0.1:8080/.well-known/mercure",
  "authorization_details": [
    {
      "type": "https://mercure.rocks/authorization-detail",
      "actions": ["subscribe"],
      "topics": [
        { "match": "https://scores.example/matchs/:id/arbitrage", "match_type": "urlpattern" },
        { "match": "https://scores.example/matchs/1" },
        { "match": "https://scores.example/matchs/1/arbitrage" }
      ]
    }
  ],
  "iat": 1797982882,
  "jti": "cd2d934c3ab720d7dfc07c03ac0c3ac1"
}
```

| Champ | Sens |
|---|---|
| `alg: HS256` | Signé avec une clé partagée : la même clé signe (Symfony) et vérifie (le hub) |
| `exp` | L'expiration : `iat` + 3 600 s. Après, le hub refuse le jeton |
| `iss` | L'émetteur. Le hub n'accepte que le sien (`MERCURE_JWT_ISSUER`) |
| `aud` | Le hub visé (son adresse publique) |
| `sub`, `client_id` | Exigés par le format des jetons d'accès (RFC 9068) : `app` |
| `authorization_details` | Ce qu'il permet : **s'abonner** (`subscribe`) à trois sujets |
| `jti` | Un identifiant unique du jeton |

Le jeton **ne contient ni le nom ni le rôle** de l'arbitre : il dit seulement à quels sujets il donne droit. Le droit vient du fait que Symfony ne l'a émis qu'après avoir vérifié le rôle (`/arbitre` exige `ROLE_REFEREE`, voir [security.yaml](../../config/packages/security.yaml)).

Le cookie est posé pour le chemin `/.well-known/mercure` seulement, avec `httponly` (le JavaScript de la page ne le lit pas) et `samesite=strict` : mesuré sur la réponse de la page de l'arbitre. Il pèse environ 750 octets.

## Le motif d'adresse

Le premier sujet du jeton est un **motif** : `https://scores.example/matchs/:id/arbitrage` avec `match_type: urlpattern`. `:id` vaut **un seul segment** (sans `/`) : le motif couvre `…/matchs/1/arbitrage` et `…/matchs/2/arbitrage`, mais ni `…/matchs/1/autre` ni `…/matchs/1/arbitrage/plus`. C'est la syntaxe URL Pattern (le protocole Mercure 1.0 la prévoit).

Pourquoi un motif, alors que la page ajoute déjà les deux sujets du match qu'elle montre ? Parce que **le cookie est unique par navigateur** : un seul cookie pour `/.well-known/mercure`. Un arbitre ouvre un second onglet sur un autre match, ou revient en arrière vers un autre match : la page suivante pose un **nouveau** cookie, qui remplace l'ancien. Sans le motif, le premier match se reconnecterait (le hub ferme chaque flux au bout de neuf minutes environ) avec un jeton qui ne couvre plus son panneau. Avec lui, chaque jeton donne droit à **tous** les panneaux d'arbitrage. Cela ne donne rien de plus à un arbitre : tous les arbitres peuvent saisir tous les matchs.

Le contrôleur ajoute ce droit, dans [RefereeController::show()](../../src/Controller/RefereeController.php), par `Authorization::setCookie()` avec un `Grant` : les droits s'**ajoutent** à ceux que `turbo_stream_from()` pose juste après (le composant `symfony/mercure` le permet depuis sa version 0.10 ; avant, le second appel remplaçait le premier).

**Un seul motif, pas une liste d'identifiants.** Une liste de sujets, un par match, ferait grossir le cookie avec le nombre de matchs : mesuré avec une liste, 3 868 octets pour 45 matchs, et **refusé par Chrome à 60 matchs** (un cookie ne dépasse pas 4 096 octets). Avec le motif, le cookie fait environ 750 octets, quel que soit le nombre de matchs. [GameTopics](../../src/Live/GameTopics.php) le dit en commentaire.

## Le piège du nom du cookie

Le hub lit le jeton dans un cookie dont **le nom est configuré des deux côtés** : `cookie_name` dans le [Caddyfile](../../docker/Caddyfile) (lu par le hub) et `cookie_name` dans [mercure.yaml](../../config/packages/mercure.yaml) (écrit par Symfony). Les deux lisent la **même variable**, `MERCURE_COOKIE_NAME`, définie une fois dans [compose.yaml](../../compose.yaml).

Si les deux noms diffèrent, **rien ne se plaint**. Symfony pose un cookie que le hub ne cherche pas ; le hub ne voit pas de cookie, et traite l'arbitre en **anonyme** : le flux s'ouvre (`200`), le score arrive, mais le panneau, privé, ne vient jamais. Mesuré avec le piège de [la fiche 3](03-le-hub-dans-frankenphp.md#x-contre-envx) (`cookie_name {env.MERCURE_COOKIE_NAME}`, que le module n'évalue pas) : un abonné avec le bon cookie reçoit **zéro** message privé, contre un sur le vrai hub.

Le nom lui-même dépend du protocole :

| Où | Nom du cookie |
|---|---|
| HTTP (ici) | `mercure_access_token` |
| HTTPS | `__Secure-mercure_access_token` |

Le préfixe `__Secure-` est refusé par un navigateur sur une page en HTTP : d'où une variable plutôt qu'un nom écrit en dur. Passer en HTTPS demande de changer `MERCURE_COOKIE_NAME` **partout** (une seule variable : Symfony et le hub la lisent).

## Le piège de l'hôte

Le cookie est posé pour le domaine de la page, et le hub doit être sur ce domaine. La page de l'arbitre doit donc s'ouvrir sur `127.0.0.1`, l'adresse que `MERCURE_PUBLIC_URL` donne au navigateur. Sur `localhost`, la bibliothèque refuse de poser le cookie (« Unable to create authorization cookie for a hub on the different second-level domain »).

Essayé : la page de l'arbitre répond 200, avec le panneau, **sans** source Mercure et sans cookie. Un avertissement est écrit au journal (`var/log/dev.log`), pour la page de l'arbitre et pour le sujet privé de `turbo_stream_from()`. C'est voulu : [ux_turbo.yaml](../../config/packages/ux_turbo.yaml) active `ignore_cookie_domain_errors`, et le contrôleur rattrape lui-même la même erreur ; **toute autre** erreur reste une erreur ([testAMercureErrorOtherThanTheDomainOneIsNotHidden](../../tests/Controller/RefereePageTest.php)). Sans flux, la page dit que le direct est indisponible à cette adresse et se met à jour toutes les minutes ([la fiche 6](06-coupures-et-rattrapage.md)).

Note : la session est aussi par hôte. Connecté sur `localhost`, vous ne l'êtes pas sur `127.0.0.1`.

## Expiration et renouvellement

Le jeton dure une heure (`mercure.default_cookie_lifetime: 3600`, le paramètre `app.mercure.cookie_lifetime`), et le cookie aussi. Que se passe-t-il à l'expiration ? Deux choses. Le hub **ferme** le flux d'un abonné au plus tard à l'échéance de son jeton (mesuré sur l'image du projet, avec des jetons de 15 et de 40 s : flux fermés à 7 s et à 31 s, donc avant `exp` ; avec un jeton d'une heure, le flux était encore ouvert au bout de 75 s, la durée de l'observation). Et le navigateur cesse d'envoyer le cookie. Le flux se rouvre alors (le hub ferme de toute façon chaque flux au bout de neuf minutes environ), et le hub ne voit plus de jeton : l'abonné devient **anonyme**, et le panneau privé ne vient plus. Silencieusement.

La page de l'arbitre évite ce cas : elle **se recharge avant**. Trois chiffres, dans [config/services.yaml](../../config/services.yaml) :

| Paramètre | Valeur | Sens |
|---|---|---|
| `app.mercure.cookie_lifetime` | 3 600 s | La durée du jeton et du cookie |
| `app.live.renew_after` | 3 000 s | La page se recharge après 50 minutes |
| `app.live.renew_limit` | 3 300 s | Si l'arbitre est en train d'agir, on attend, mais pas au-delà de 55 minutes |

`3 000 < 3 300 < 3 600` : [LiveStateTest](../../tests/Controller/LiveStateTest.php) garde cet ordre. Le rechargement est une visite Turbo de la même adresse ; la page serveur pose un cookie neuf, et un flux neuf s'ouvre. [assets/live/renewal.js](../../assets/live/renewal.js) tient les échéances : il compare des dates (`Date.now()`) et non des minuteries, parce qu'une mise en veille de l'ordinateur suspend les minuteries mais pas l'heure.

Détails que le code règle :

- À l'échéance, la page **redemande d'abord l'état au serveur** (`/etat`) ; la visite ne part que s'il a répondu. Sans serveur, recharger remplacerait la page par une page d'erreur.
- Si la session de l'arbitre a expiré entre-temps, la visite renverrait à la page de connexion : la page ne recharge pas, elle l'affiche (« Votre session a expiré », avec un lien « Se reconnecter ») et garde le score public à jour.
- Une saisie en cours n'est pas interrompue : le rechargement attend, jusqu'à `renew_limit`. Une saisie « en cours » veut dire qu'un champ ou un bouton du `main` a le focus, ou qu'une requête est en cours. Au-delà de `renew_limit`, la page se recharge même ainsi : la visite remplace le corps de la page, et le focus est perdu (déduit du code de `renewal.js`, non essayé). Cela peut donc arriver une fois par heure à un arbitre qui n'a pas quitté un bouton depuis 55 minutes.
- La page de l'arbitre n'est jamais gardée par Turbo (`turbo_exempts_page_from_cache()`) : un retour arrière la recharge au lieu d'en montrer une copie avec un ancien cookie.

Vérifié dans un vrai navigateur par [testThePageRenewsItsTokenBeforeItExpires](../../tests/E2E/RefereeLiveTest.php), avec des délais raccourcis par la page de test.

## La déconnexion

Se déconnecter efface le cookie : le bundle le fait par défaut (`clear_cookie_on_logout`, option du bundle Mercure depuis sa version 0.7). Mesuré, la réponse de `POST /deconnexion` contient :

```text
Set-Cookie: mercure_access_token=deleted; expires=…; Max-Age=0; path=/.well-known/mercure; httponly; samesite=strict
```

Ce que cela **ne** fait **pas** : un flux déjà ouvert reste ouvert, et un jeton déjà copié reste valable jusqu'à son expiration. Le CHANGELOG du bundle le dit lui-même. Le hub lit le jeton à l'abonnement : il y relève l'échéance, pour fermer le flux à `exp`, mais il ne regarde pas si le cookie a été effacé depuis. Voir les limites ci-dessous.

## Les limites du canal privé

- **Un jeton reste valable une heure au plus après le retrait du rôle d'arbitre.** Le rôle est contrôlé à chaque requête vers `/arbitre` (le retrait y est immédiat, déduit du code), mais le jeton déjà émis ne dépend plus du rôle : il porte ses droits jusqu'à `exp`.
- **Un flux déjà ouvert reste ouvert après la déconnexion**, jusqu'à ce que le hub le ferme (neuf minutes environ, ou l'échéance du jeton si elle vient avant), puis il ne se rouvre plus avec les droits privés (le cookie est effacé).
- **Un jeton volé** (copié du cookie) donne accès aux panneaux et aux journaux de **tous** les matchs, une heure (le jeton porte le motif `…/matchs/:id/arbitrage`, voir plus haut). `httponly` empêche le JavaScript de la page de le lire, et la durée courte limite les dégâts. Des jetons plus courts demandent un renouvellement plus fréquent.
- **Un cookie refusé par le hub bloque aussi les sujets publics.** Un jeton invalide (signé avec une autre clé, expiré, illisible) fait répondre **401**, même pour un sujet public (essayé avec trois jetons, et un 200 sans cookie). Après un changement de `MERCURE_JWT_SECRET`, le cookie d'un navigateur qui l'a reçu avant n'ouvre plus aucun flux, public ou privé. Une page qui ne repose pas de cookie (la page publique d'un match) ne le remplace pas. Une page de l'arbitre en pose un neuf, une déconnexion efface l'ancien, et il expire de lui-même au bout d'une heure. Dans l'intervalle, la page garde son rattrapage périodique ([la fiche 6](06-coupures-et-rattrapage.md)). Le comportement de la page a été essayé dans un vrai Chrome avec un cookie invalide : « Connexion perdue » après 5 s, « Direct interrompu » après 30 s, et un score changé en base est arrivé par le rattrapage périodique dans la minute suivante.
- **Le nom des arbitres n'est jamais dans un message public** : [testASpectatorNeverReceivesTheJournal](../../tests/E2E/RefereeLiveTest.php) lit le flux d'un spectateur dans un vrai Chrome et vérifie qu'il ne reçoit ni le panneau, ni « Karim », ni le cookie.

## Où le voir dans ce projet

| Ce que vous cherchez | Où |
|---|---|
| Qui pose le cookie, avec le motif | [src/Controller/RefereeController.php](../../src/Controller/RefereeController.php) |
| Le message privé | [src/Live/LivePublisher.php](../../src/Live/LivePublisher.php) |
| Le motif, et pourquoi un seul | [src/Live/GameTopics.php](../../src/Live/GameTopics.php) |
| La durée, l'émetteur, le nom du cookie | [config/packages/mercure.yaml](../../config/packages/mercure.yaml) |
| Le hub qui lit le cookie | [docker/Caddyfile](../../docker/Caddyfile) |
| Le renouvellement | [assets/live/renewal.js](../../assets/live/renewal.js) |
| Ce que le jeton fait dans un test | [tests/Config/MercureConfigTest.php](../../tests/Config/MercureConfigTest.php) |

## À essayer

1. Décodez le cookie comme ci-dessus, et retrouvez les trois sujets.
2. Abonnez-vous avec `curl -N`, en passant le cookie (`-b mercure_access_token=<jeton>`) à `…?match=…%2Fmatchs%2F1%2Farbitrage`, puis saisissez un but : le panneau arrive, avec « Karim ». Sans le cookie : le flux s'ouvre, rien n'arrive.
3. Modifiez un caractère de la signature du jeton et recommencez : `401`.
4. Déconnectez-vous (le bouton « Se déconnecter » de l'en-tête) et regardez `Set-Cookie`.

## Commandes officielles utilisées

```bash
composer require symfony/mercure-bundle symfony/ux-turbo
```

L'API `Authorization` (`setCookie()`) et les `Grant` viennent de `symfony/mercure`. Le motif d'adresse (`urlpattern`) et le protocole 1.0 viennent de Mercure, pas de Symfony 8.2 : voir [docs/versions.md](../versions.md).

## À retenir

- Un sujet privé s'abonne comme un public : c'est le hub qui filtre à l'envoi, selon le jeton.
- Le jeton dit **ce à quoi on peut s'abonner**, pas qui l'on est. Il dure une heure, et la page se recharge avant.
- Le hub et Symfony doivent s'accorder sur trois valeurs : la clé, l'émetteur, le nom du cookie. Un **nom de cookie** qui diffère ne fait pas d'erreur : il fait un anonyme. Une **clé** ou un **émetteur** qui diffère fait répondre 401 (même sur un sujet public).
- Un seul cookie par navigateur : un motif plutôt qu'une liste.
- Se déconnecter ne ferme pas un flux ouvert.
