# 3. Le hub dans FrankenPHP

## Ce que c'est

Un hub Mercure est un serveur à part : il garde les connexions des abonnés ouvertes et leur transmet les messages. On le lance d'habitude dans un conteneur de plus. Ici, il n'y en a pas : **FrankenPHP**, qui sert déjà le site, contient un module Mercure. Un seul conteneur, `app`, sert les pages, répond aux saisies **et** tient les flux ouverts. Le hub est à `/.well-known/mercure`, sur le même port que le site.

FrankenPHP est construit sur **Caddy**, un serveur web écrit en Go. Le module Mercure est une brique de Caddy, qui répond à une adresse avant que PHP n'intervienne.

## Pourquoi ça existe

Moins de pièces : pas de réseau entre deux conteneurs, pas de second port, pas de seconde configuration de clé. Et un seul `docker compose up` pour tout.

Le prix : le hub partage le sort du site. Si `app` s'arrête, les flux se coupent. Voir [la fiche 6](06-coupures-et-rattrapage.md) pour ce que la page fait alors.

## Le Caddyfile, ligne à ligne

Le fichier est [docker/Caddyfile](../../docker/Caddyfile), copié par le [Dockerfile](../../Dockerfile) dans `/etc/frankenphp/Caddyfile`. L'essentiel :

```text
{$SERVER_NAME:localhost} {
	log { … masque « authorization » et « access_token » dans les journaux … }

	root {$SERVER_ROOT:public/}

	@compressible not path /.well-known/mercure
	encode @compressible zstd br gzip

	mercure {
		issuer {$MERCURE_JWT_ISSUER} {
			publisher  { jwt {env.MERCURE_JWT_SECRET} HS256 }
			subscriber { jwt {env.MERCURE_JWT_SECRET} HS256 }
		}
		anonymous
		transport local
		cookie_name {$MERCURE_COOKIE_NAME}
	}

	php_server
}
```

| Directive | Ce qu'elle fait |
|---|---|
| `mercure { … }` | Active le hub à `/.well-known/mercure` |
| `issuer … { publisher … subscriber … }` | Un émetteur de jetons, et la clé qui signe ceux des éditeurs et ceux des abonnés. Ici la même clé : seule l'application la connaît |
| `anonymous` | Un abonné **sans jeton** peut s'abonner. Il ne reçoit que les messages publics. Sans cette ligne, il faudrait un jeton pour voir un score |
| `transport local` | Les messages ne vivent qu'en mémoire (voir plus bas) |
| `cookie_name` | Le nom du cookie où le hub lit le jeton d'un arbitre |
| `php_server` | Tout le reste de l'adresse est servi par PHP, c'est-à-dire Symfony |

Le hub **ne** publie **pas** l'API qui liste les abonnés d'un sujet, ni l'interface de démonstration : la première donnerait des informations à qui s'y abonne, la seconde ne sert à rien ici.

## `{$X}` contre `{env.X}`

Le Caddyfile lit des variables d'environnement de **deux façons**, et le module Mercure ne les traite pas de la même manière.

- **`{$X}`** est remplacé **à la lecture du fichier** : avant que Caddy ne démarre, le texte `{$MERCURE_JWT_ISSUER}` devient `https://localhost`.
- **`{env.X}`** est remplacé **à l'exécution**, au moment où Caddy évalue la directive.

On croit pouvoir employer l'une ou l'autre partout. Pas pour l'émetteur ni pour le nom du cookie. Le module compare le texte de ces deux directives **tel qu'il le reçoit**, sans l'évaluer. Essayé, sur l'image de ce projet, avec un Caddyfile modifié :

```bash
sed 's/issuer {\$MERCURE_JWT_ISSUER}/issuer {env.MERCURE_JWT_ISSUER}/' docker/Caddyfile > variante.Caddyfile

docker run -d --rm -p 127.0.0.1:18711:80 \
  -e MERCURE_JWT_SECRET=cle-mercure-de-developpement-publique-ne-pas-utiliser-en-prod \
  -e MERCURE_JWT_ISSUER=https://localhost -e MERCURE_COOKIE_NAME=mercure_access_token \
  -v "$PWD/variante.Caddyfile:/etc/frankenphp/Caddyfile:ro" \
  --entrypoint frankenphp junior-plus-plus-nv4-app \
  run --config /etc/frankenphp/Caddyfile --adapter caddyfile
```

(Le nom de l'image est `<projet Compose>-app` : adaptez-le. Arrêtez le conteneur avec `docker stop` et son identifiant.)

| Caddyfile | Publier avec `iss` = `https://localhost` | Publier avec `iss` = le texte `{env.MERCURE_JWT_ISSUER}` |
|---|---|---|
| `issuer {$MERCURE_JWT_ISSUER}` (le vrai) | 200 | 401 |
| `issuer {env.MERCURE_JWT_ISSUER}` | **401** | **200** |

Le hub avec `{env.…}` attend littéralement le texte `{env.MERCURE_JWT_ISSUER}` comme émetteur. Tout se passe sans erreur au démarrage : on ne le découvre qu'à la première publication, en 401.

Le nom du cookie a le même défaut, et il est **plus sournois**. Avec `cookie_name {env.MERCURE_COOKIE_NAME}`, un abonné qui envoie le cookie `mercure_access_token` d'un arbitre à un sujet privé reçoit **zéro** message privé (le vrai hub : un). Le hub ne lit pas le cookie, traite l'abonné en anonyme, et **ne dit rien**. Voir [la fiche 5](05-canal-prive.md#le-piège-du-nom-du-cookie).

Les **clés** (`jwt {env.MERCURE_JWT_SECRET} HS256`) acceptent `{env.…}`. C'est ce que fait le vrai Caddyfile. Le commentaire du Caddyfile garde la règle : `{$NOM}` pour l'émetteur et le cookie, `{env.NOM}` pour les clés.

## Les abonnés n'occupent aucun fil PHP

Une requête PHP occupe un **fil** (thread) de FrankenPHP pendant toute sa durée. Un flux SSE dure des minutes. S'il passait par PHP, quelques dizaines d'abonnés suffiraient à bloquer le site.

Ce n'est pas le cas : le module Mercure répond à `/.well-known/mercure` avant `php_server`. Mesuré, avec soixante abonnés ouverts en même temps (`curl -N`, étape 6 de [tests/verifier-direct.sh](../../tests/verifier-direct.sh)), la page la plus lente répond en 0,02 s. Refait ici : 60 abonnés ouverts, `/connexion`, `/` et `/matchs/1` répondent en 0,02 s au plus.

**Combien de fils PHP ?** FrankenPHP en ouvre par défaut deux par cœur de processeur (ce que dit sa documentation ; pas relu dans le code). Le conteneur voit ici 8 cœurs (`nproc`). Mesuré : on bloque le verrou d'un match, on lance K saisies de ce match depuis K sessions (elles attendent toutes le verrou, chacune dans un fil), et on demande `/connexion` :

| K saisies qui attendent | `/connexion` |
|---|---|
| 8, 14 ou 15 | 200 en 0,014 s |
| 16 ou 18 | aucune réponse en 4 s |

Seize saisies en attente occupent tous les fils : **il y en avait donc 16**, soit 2 par cœur vu par Docker (le chiffre 16 est déduit de cette mesure et du chiffre « 2 par cœur »). Une saisie qui attend un verrou n'est donc pas gratuite : voir [la fiche 7](07-deux-arbitres.md#la-borne-de-3-secondes). [tests/compose.prod.yaml](../../tests/compose.prod.yaml) règle `num_threads 24` pour que le script de contrôle ait assez de fils pour dix saisies simultanées.

## `Hub` ou `FrankenPhpHub`

Le composant `symfony/mercure` a deux façons de publier :

- **`Hub`** envoie une requête HTTP au hub, avec un jeton. C'est ce que ce projet utilise : `MERCURE_URL=http://localhost/.well-known/mercure`, le conteneur parle à lui-même.
- **`FrankenPhpHub`** appelle la fonction `mercure_publish()` que FrankenPHP met à disposition de PHP, sans HTTP ni jeton. Il est marqué `@experimental` dans le code, et il échoue avec une exception explicite en dehors d'une requête servie par FrankenPHP (une commande, un test).

Le projet choisit `Hub` parce qu'on peut le **borner** : un client HTTP a un délai, et [BudgetedHttpClient](../../src/Live/BudgetedHttpClient.php) en profite (2 s d'inactivité, 3 s au total pour les deux messages). Il le **teste** aussi, avec un faux hub (`MockHub`) en PHPUnit et un vrai hub lent ou muet dans le script. Et il n'est pas expérimental.

Un piège : le bundle choisit `FrankenPhpHub` **sans prévenir** quand l'adresse du hub est vide. [config/packages/mercure.yaml](../../config/packages/mercure.yaml) écrit `url: '%env(MERCURE_URL)%'` (jamais une valeur par défaut vide), et [MercureConfigTest](../../tests/Config/MercureConfigTest.php) attrape une valeur vide.

## Le flux n'est pas compressé

`encode @compressible zstd br gzip` compresse tout sauf `/.well-known/mercure`. Un flux compressé garde un état par abonné (de la mémoire), et mélange des données secrètes et des données choisies par l'attaquant d'une façon qui ouvre la porte aux attaques de type BREACH. Mesuré : la réponse du hub n'a pas d'en-tête `Content-Encoding` ([la fiche 2](02-sse-et-mercure.md#lire-un-flux-à-la-main)).

## Pas d'historique

Le hub de Mercure peut garder les messages, pour rejouer à un abonné qui se reconnecte ce qu'il a manqué (grâce à l'en-tête `Last-Event-ID`). Il y a plusieurs **transports** :

- `bolt` (le défaut) écrit les messages dans un fichier, `mercure.db`, sans limite de taille.
- `local` ne les garde qu'en mémoire, juste le temps de les transmettre.

Ce projet a pris `local`, pour deux raisons. Le fichier `bolt` garderait les messages **privés**, donc le nom des arbitres, sur le disque du conteneur. Et la page a de toute façon son propre rattrapage (l'adresse `/etat`), plus sûr qu'un historique (voir [la fiche 6](06-coupures-et-rattrapage.md)). Mesuré : avec `local`, `find / -name 'mercure.db*'` dans le conteneur ne trouve rien ; avec `bolt`, un fichier de 32 Ko apparaît dans `/data/caddy` dès le premier démarrage (constaté pendant la construction du niveau).

La conséquence est voulue : **le hub ne rejoue rien**. Un abonné qui se reconnecte ne reçoit que ce qui est publié **après**. Ce qu'il a manqué, il le redemande.

## Les connexions ouvertes

Le hub **ferme** chaque flux au bout de neuf minutes environ (mesuré pendant la construction : 519 s avec `curl`, 565 s dans Chrome). `EventSource` se reconnecte tout seul, en trois secondes environ. C'est pourquoi la page attend cinq secondes avant de dire « Connexion perdue » ([la fiche 6](06-coupures-et-rattrapage.md#ce-que-promet-en-direct)).

Chaque page en direct garde **une connexion HTTP ouverte**. En HTTP/1.1, un navigateur n'ouvre que **six connexions simultanées par site** (limite de Chrome, connue ; pas mesurée ici). Six onglets en direct sur le même site occupent tout : le septième attend. HTTPS avec HTTP/2 multiplie les échanges sur une seule connexion et lève la limite. Ce projet sert du HTTP simple : la limite est réelle, et assumée. Les tests de navigateurs désactivent le cache avant-arrière de Chrome (`BackForwardCache`), qui garderait une page quittée avec son flux ouvert, et saturerait ces six connexions.

## Un seul serveur

Le transport `local` vit dans la mémoire **d'un** processus. Avec deux conteneurs `app` derrière un équilibreur, chacun aurait son hub : une saisie publierait dans le hub du conteneur qui l'a reçue (`MERCURE_URL` pointe sur `localhost`), et les spectateurs connectés à l'autre ne recevraient rien. (Déduit, non essayé : aucun second conteneur n'a été lancé.) Le verrou des saisies a la même limite : voir [la fiche 7](07-deux-arbitres.md#le-verrou-avec-flock). Passer à plusieurs serveurs demande un hub partagé et un verrou partagé.

## Où le voir dans ce projet

| Ce que vous cherchez | Où |
|---|---|
| Le serveur et le hub | [docker/Caddyfile](../../docker/Caddyfile) |
| L'image qui l'embarque | [Dockerfile](../../Dockerfile) |
| Les variables du hub (le même nom côté Symfony et Caddy) | [compose.yaml](../../compose.yaml) |
| Le client du hub côté Symfony | [config/packages/mercure.yaml](../../config/packages/mercure.yaml) |
| Le budget de temps de la publication | [src/Live/BudgetedHttpClient.php](../../src/Live/BudgetedHttpClient.php) et [src/Live/HubBudget.php](../../src/Live/HubBudget.php) |

## À essayer

1. `docker compose exec app find / -name 'mercure.db*' 2>/dev/null` : rien.
2. Ouvrez un flux avec `curl -N` et laissez-le : après neuf minutes environ, `curl` rend la main (le hub a fermé).
3. Ouvrez vingt `curl -N` en arrière-plan, puis rechargez une page : elle répond aussi vite.
4. Modifiez le Caddyfile comme ci-dessus et publiez à la main ([la fiche 2](02-sse-et-mercure.md#publier-à-la-main)).

## Commandes officielles utilisées

```bash
docker compose up -d --build --wait
docker compose logs app
```

FrankenPHP et son module Mercure sont déjà dans l'image `dunglas/frankenphp` : il n'y a rien à installer. La documentation de FrankenPHP (« Real-time », « Configuration », « Running as a Non-Root User ») décrit les directives et les variables.

## À retenir

- Un hub dans FrankenPHP : un conteneur, un port, une clé. Il partage le sort du site.
- `{$X}` est lu au chargement du fichier, `{env.X}` à l'exécution. Pour l'émetteur et le nom du cookie, seule la première marche : l'autre ne passe pas : avec `{env.MERCURE_JWT_ISSUER}`, la publication est refusée (401) ; avec `{env.MERCURE_COOKIE_NAME}`, le cookie n'est pas lu.
- Les abonnés n'occupent aucun fil PHP. Une saisie qui attend un verrou en occupe un.
- `Hub` (HTTP, borné, testable) plutôt que `FrankenPhpHub` (expérimental).
- `transport local` : pas d'historique, donc pas de nom d'arbitre sur le disque, et un rattrapage côté page.
