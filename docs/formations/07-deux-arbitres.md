# 7. Deux arbitres

## Ce que c'est

Deux arbitres ont la page du même match ouverte. Ils cliquent « But pour Lyon » dans la même seconde. Un seul but a eu lieu. Que doit-il se passer ?

Trois questions se posent, et ce niveau leur donne trois réponses :

| Question | Réponse | Où |
|---|---|---|
| Deux saisies du même match peuvent-elles s'exécuter en même temps ? | Non : un **verrou** par match | `#[Lock]` sur [RefereeController::apply()](../../src/Controller/RefereeController.php) |
| La seconde doit-elle écraser la première, ou être refusée ? | Refusée, avec le score actuel : une **version** | [Scorekeeper](../../src/Game/Scorekeeper.php), `#[ORM\Version]` de [Game](../../src/Entity/Game.php) |
| Dans quel ordre les spectateurs reçoivent-ils les messages ? | Dans l'ordre des versions : la publication se fait **sous le verrou** | [LivePublisher](../../src/Live/LivePublisher.php) appelé par le contrôleur |

## Le verrou, la version et l'ordre

### La version

Chaque match a un numéro de **version**, qui monte d'un cran à chaque enregistrement. Il vit à deux endroits :

- **Dans le formulaire.** Chaque bouton de saisie envoie un champ caché `version` : la version que l'arbitre **voyait** quand il a cliqué ([_panel.html.twig](../../templates/referee/_panel.html.twig)).
- **En base.** `#[ORM\Version]` demande à Doctrine d'écrire `UPDATE … WHERE id = ? AND version = ?` et d'échouer (`OptimisticLockException`) si quelqu'un d'autre a modifié la ligne entre-temps.

[`Scorekeeper::apply()`](../../src/Game/Scorekeeper.php) fait deux contrôles, **dans cet ordre** :

1. La version vue est-elle la version actuelle ? Sinon, refus avec le score actuel (« Le score a changé entre-temps : il est maintenant de 3 - 1 »). C'est le refus le plus utile : il dit quoi faire.
2. L'action est-elle permise par l'état et le score ([`Game::allows()`](../../src/Entity/Game.php)) ? Sinon, refus. Une version périmée rend l'action sans objet : c'est pourquoi on la contrôle en premier.

Puis le journal et le match sont écrits **en un seul** `flush()`. Si deux requêtes ont passé le premier contrôle ensemble, la seconde échoue au `flush()` : la base ne met à jour la ligne que si la version est celle qu'elle a lue.

La version compte les **enregistrements**, pas les actions : un seul `apply()` et un seul `flush()` par saisie, donc un cran par saisie. La page s'en sert aussi pour ignorer un message en retard ([la fiche 4](04-turbo-streams-pour-tous.md#data-version)).

### Le verrou

```php
#[Route('/arbitre/matchs/{id}/{action}', name: 'app_referee_action', requirements: […], methods: ['POST'])]
#[Lock('scores-game-{id}', blocking: true)]
public function apply(string $id, ScoreAction $action, Request $request, …): RedirectResponse
```

`#[Lock]` est **nouveau en Symfony 8.2** (composant HttpKernel). Il prend un verrou nommé avant d'appeler le contrôleur, et le libère à la fin de la requête. `{id}` du nom est remplacé par le paramètre de la route : **un verrou par match**. Deux saisies sur deux matchs différents ne s'attendent pas. `blocking: true` : la seconde saisie **attend** le verrou au lieu d'échouer tout de suite avec une erreur 409 (`ConcurrentRequestHttpException`, l'autre comportement). Il vient avec la configuration `lock:` du composant Lock ([config/packages/lock.yaml](../../config/packages/lock.yaml)), qui a désormais sa propre clé racine, autre nouveauté de la 8.2.

Le verrou est pris **avant la résolution des arguments** du contrôleur : le `ScoreAction $action` (une énumération résolue depuis l'adresse) est donc résolu sous le verrou. Un test le garde : [testTheActionIsLockedPerGameAndTheLockIsTakenBeforeTheArguments](../../tests/Controller/RefereePageTest.php).

### L'ordre

Après l'enregistrement, le contrôleur appelle `LivePublisher::publish()`, **toujours sous le verrou** : les messages d'un match partent dans l'ordre où les versions ont été écrites. Une saisie qui arrive pendant ce temps attend, puis lit la version à jour.

## Pourquoi un verrou, si la version suffit déjà ?

Parce que les deux protègent de choses différentes, et il faut regarder ce qui casse quand on en retire une.

### Sans `#[Lock]`, ce qui casse et ce qui tient

**Mesuré** : on retire la ligne `#[Lock(…)]` et on relance.

*Ce qui casse :*

- **Quatre tests PHPUnit échouent** : `RefereeLockedSubmitTest::testTwoSendsOfTheSameVersionWaitForTheLockAndTheSecondIsRefused`, `RefereePageTest::testTheActionIsLockedPerGameAndTheLockIsTakenBeforeTheArguments`, `RefereePageTest::testASecondRequestWaitsForTheGameLock` et `RefereePublishTest::testThePublicationHappensUnderTheGameLock`. Ils vérifient que le verrou est pris, qu'il l'est avant les arguments, qu'une seconde requête attend, et que la publication est faite pendant qu'il est tenu.
- **Le script de contrôle s'arrête à la première vérification de l'étape 4** : il compte les connexions à la base des dix requêtes en attente, et en trouve zéro (« Si `#[Lock]` manque, aucune requête n'attend : elles passent toutes tout de suite »).

*Ce qui tient :*

- **Dix saisies simultanées de la même version, de dix sessions : toujours un seul but, une seule ligne de journal, un seul message reçu par un abonné, et dix réponses 303.** Mesuré deux fois sans le verrou, une fois avec : même résultat. C'est la **version** qui refuse les neuf autres.
- **Quinze paires de saisies simultanées de la même version** : quinze fois un accepté et un refusé, avec le verrou comme sans.

**Conclusion honnête :** ce qui empêche le double but de deux envois de la **même version**, c'est la version, pas le verrou. Retirer le contrôle de la version vue, le verrou restant en place, fait échouer l'étape 4 du script (mesuré pendant la construction, comme le retrait des deux) ; retirer seulement le verrou fait échouer ses vérifications d'attente, pas le décompte des buts. Ce que le verrou apporte, c'est **l'ordre** :

- les saisies d'un même match passent **l'une après l'autre**, au lieu de se chevaucher dans PHP ;
- la publication se fait pendant qu'il est tenu, donc les messages partent **dans l'ordre des versions**. Sans lui, la saisie qui finit d'écrire en second pourrait publier en premier. La page rattrape cela avec sa garde de version ([la fiche 4](04-turbo-streams-pour-tous.md#data-version)) : le message en retard est ignoré. Le verrou rend l'ordre vrai à la source, la garde le rend inoffensif chez le spectateur. C'est déduit du code et des tests ci-dessus, pas essayé avec un hub lent.

Peut-on s'en passer ? Avec la garde seule, oui pour la page. Le verrou garde sa place pour une raison : l'ordre ne dépend plus du client, et un autre abonné (une application, un script) qui ne connaît pas `data-version` reçoit les messages dans le bon ordre.

## Le verrou avec `flock`

`LOCK_DSN=flock` (voir [.env](../../.env)) : le verrou est un fichier du conteneur, pris avec l'appel système `flock`. Cela suffit ici : un seul conteneur `app`, donc un seul système de fichiers.

Deux conséquences que `#[Lock]` ne laisse pas deviner :

**Le `ttl` n'a aucun effet.** `#[Lock]` a un paramètre `ttl` (30 secondes par défaut) : la durée au bout de laquelle un verrou abandonné expire. Un verrou `flock` n'expire pas : il dure jusqu'à la fin du processus ou jusqu'à sa libération. Mesuré, avec `FlockStore` et un `ttl` de 1 seconde :

```text
verrou pris avec ttl 1.0 → true
après 2 s, un autre processus tente de le prendre → false
getRemainingLifetime() du premier → NULL
après release() → true
```

Le verrou est encore tenu après le double du `ttl`, et sa durée de vie restante est `NULL` (pas de limite). [config/packages/lock.yaml](../../config/packages/lock.yaml) le dit en commentaire. Un magasin qui gère l'expiration, comme `DoctrineDbalStore`, respecterait le `ttl`. Un verrou consultatif PostgreSQL (`postgresql+advisory://`, celui que le commentaire de `lock.yaml` propose pour plusieurs machines) n'expire pas non plus : il dure jusqu'à la fin de la session de base de données.

**L'attente n'a pas de limite.** `blocking: true` attend tant que le verrou est tenu. Une requête qui reste bloquée en le tenant ferait attendre **toutes** les saisies du **même** match (les autres matchs ont leur verrou). Ce qui borne la durée est ailleurs : voir la section suivante.

**Un verrou `flock` ne se partage pas entre machines.** Deux conteneurs `app` auraient chacun leur fichier de verrou, donc plus de verrou commun : c'est l'une des deux limites du « un seul serveur » ([la fiche 3](03-le-hub-dans-frankenphp.md#un-seul-serveur)). La version, elle, tient (elle est dans la base) : seul l'ordre des publications serait touché.

## Pourquoi le verrou couvre la publication

Le verrou pourrait s'arrêter à l'écriture en base. Le garder jusqu'à la publication a un prix : une saisie dure aussi longtemps que le hub met à répondre. Pourquoi le payer ?

Parce que sinon l'ordre est perdu : saisie A écrit la version 8 et publie ; pendant ce temps B écrit la version 9 et publie ; rien ne garantit que « 8 » arrive au hub avant « 9 ». Avec le verrou autour des deux, A a fini de publier avant que B ne lise la base.

C'est pourquoi `LivePublisher::publish()` ne doit jamais attendre sans limite.

## La borne de 3 secondes

Une saisie ne doit pas durer ce que dure un hub qui ne répond plus. Le projet fixe un **budget** :

| Valeur | Sens | Où |
|---|---|---|
| `app.mercure.timeout` = 2 s | Une requête au hub est abandonnée après 2 s **sans rien recevoir** | [services.yaml](../../config/services.yaml), [BudgetedHttpClient](../../src/Live/BudgetedHttpClient.php) |
| `app.mercure.max_duration` = 3 s | Les **deux messages ensemble** ne dépassent pas 3 s au total | [HubBudget](../../src/Live/HubBudget.php) |

Le second message utilise ce qui reste du premier. Devant un hub muet, le premier est coupé à 2 s (le délai sans rien recevoir), et il reste 1 s au second : 3 s en tout. Si le premier avait pris les 3 s, le second ne partirait pas. Mesuré avec un vrai hub muet (il accepte la connexion et ne répond jamais) : **3,03 à 3,04 s** par saisie, et jusqu'à 4 s sans le budget partagé (2 s par message). Avec un hub qui répond, la saisie dure de 17 à 25 ms ; avec une clé fausse (le hub répond tout de suite 401), 0,02 s. Deux matchs saisis ensemble sur un hub muet : 3,06 s en tout, car leurs verrous sont distincts.

Conséquences que le script de contrôle ([tests/verifier-direct.sh](../../tests/verifier-direct.sh), étape 7) vérifie :

- **Un hub muet ne bloque pas l'arbitre plus de 3 s.** La saisie est enregistrée, l'avertissement s'affiche ([la fiche 6](06-coupures-et-rattrapage.md#4-la-publication-refusée)).
- **Un collègue qui clique 0,5 s plus tard attend le verrou**, donc la fin de la publication du premier (environ 2,5 s), puis il est refusé avec le score actuel (mesuré pendant la construction : refusé à 2,52 s).
- **Une saisie qui attend un verrou occupe un fil PHP.** Avec quinze saisies en attente, le site répond encore ; avec seize, il ne répond plus (huit cœurs vus par Docker, mesuré : [la fiche 3](03-le-hub-dans-frankenphp.md#les-abonnés-noccupent-aucun-fil-php)). Un hub muet et beaucoup d'arbitres sur le même match épuiseraient les fils : la borne de 3 s est ce qui limite le temps de cette attente.
- **Deux requêtes de la même session s'exécutent l'une après l'autre**, car la session PHP est verrouillée par requête : une paire de requêtes de la même session a pris 6 s au lieu de 3 s (mesuré pendant la construction). Les arbitres ont chacun leur session, donc cela ne les gêne pas entre eux.

## Le but du collègue, juste avant le clic

Karim saisit un but. Léa **voit** le but apparaître sur son écran (le panneau, avec la nouvelle version, est remplacé par `morph`), et clique « But pour Lyon » une demi-seconde plus tard, en pensant à un second but, ou au même. Sa page est à jour : le formulaire porte la dernière version. La saisie est **acceptée**. Le score gagne un but de plus.

Si Léa voulait saisir le **même** but que Karim (elle l'a vu dans le stade en même temps), le but est **compté deux fois**. Le verrou et la version ne protègent pas de cela : ils protègent d'un écran **périmé**, pas d'une **intention en double**. Aucun programme ne sait si deux clics désignent un ou deux buts.

Ce que l'on peut faire, et ce que le projet fait : la page de Léa montre aussitôt la ligne du journal de Karim, et le bouton « Retirer un but à Lyon » est là pour corriger. Un arbitre qui sait que son collègue saisit les buts évite de saisir le même. C'est une règle de métier, pas de code. (Le cas **inverse**, un écran vraiment périmé, est celui que la version refuse : [testTwoRefereesClickingTogetherCountOneGoal](../../tests/E2E/RefereeLiveTest.php) coupe le direct de Léa, Karim saisit, Léa clique : elle est refusée et voit « Le score a changé entre-temps : il est maintenant de 3 - 1 ».)

## Le double clic, que la version ne voit pas

Karim double-clique sur « But pour Lyon ». Un geste, une intention, deux envois. On s'attend à ce que la version refuse le second, puisqu'il porte la version d'avant le but. **C'est faux dès que la page est rapide**, et ce projet a eu ce défaut jusqu'à sa revue finale : le score passait de 3 - 1 à 5 - 1.

Mesuré dans un vrai Chrome, sur un clic de Karim :

| Instant | Ce qui se passe |
|---|---|
| 0 ms | Premier clic : le formulaire part avec la version 8, et Turbo désactive le bouton |
| 17 à 21 ms | Les messages du hub arrivent (la publication part avant la réponse) : `morph` remet le bouton en service, et écrit **la version 9** dans le formulaire |
| 50 ms | La page redirigée remplace la page, elle aussi à la version 9 |
| 60 à 300 ms | Second clic : il porte la version 9, qui est l'actuelle. Le serveur l'accepte |

La version Doctrine n'y peut rien : elle répond à « cet écran est-il périmé ? », et l'écran **est** à jour. C'est le direct lui-même, en rafraîchissant le formulaire, qui rend le second clic valable. Le défaut existe aussi sans flux, par la page redirigée. Sur « Démarrer le match », c'est pire : le panneau change sous la souris, et le second clic tombe sur « But pour Bordeaux ».

**La correction est dans la page**, seul endroit qui voit le geste. [`ignoreRepeatedSend()`](../../assets/controllers/live_controller.js) ignore un clic de saisie pendant un envoi, ou à moins de `SAME_GESTURE` = 700 ms du précédent. Trois choix à comprendre :

- **L'instant est gardé dans le module JavaScript**, pas dans le contrôleur : la page, et donc le contrôleur, sont remplacés entre les deux clics. Le module, lui, reste tant qu'il n'y a pas de vrai rechargement.
- **Un clic ignoré relance le délai.** Sinon, une rafale de clics ou de frappes marquerait un but toutes les 700 ms. (Dans Chrome, une touche Entrée maintenue s'arrête déjà d'elle-même : le bouton désactivé pendant l'envoi perd le focus. La garde n'en dépend pas.) Le prix : il faut une vraie pause de 700 ms avant la saisie suivante.
- **Le délai se mesure sur `click`, pas sur `submit`.** L'instant d'un `click` (`timeStamp`) est celui du geste ; celui d'un `submit` est le moment où la page le traite, plus tard si elle est occupée. Entrée et Espace sur un bouton font aussi un `click`.

**Ce que cela ne couvre pas : une page sans JavaScript**, ou dont les scripts ne sont pas encore chargés. Il n'y a alors aucune garde. Essayé dans Chrome, JavaScript coupé, sur la machine locale : à 30 ms d'écart, le second envoi porte l'ancienne version et il est refusé ; de 60 à 300 ms, la page redirigée est déjà là, et le double clic compte deux buts. Le bouton « Retirer un but » corrige. La version ne protège que du **même** formulaire envoyé deux fois ([testTheSameFormSentTwiceCountsOnce](../../tests/Controller/RefereePageTest.php)).

**Et une rafale de clics sur un réseau lent ?** La première version de la garde la laissait passer. Pendant l'envoi, Turbo désactive le bouton, et Chrome n'émet alors aucun `click` : ces clics ne relançaient pas le délai, et le premier qui suivait la réponse comptait. Mesuré avec douze clics à 300 ms d'écart, flux coupé, 4 - 1 attendu : 7 - 1 avec 400 ms de latence, 5 - 1 avec 1 000 ms. La garde suit donc aussi l'envoi, par deux événements de Turbo : de `turbo:submit-start` à `turbo:submit-end`, tout clic de saisie est ignoré, et le délai de 700 ms repart de la **fin** de l'envoi ([testABurstDuringASlowSendCountsOneGoal](../../tests/E2E/DoubleSendTest.php)). Le prix : sur un réseau lent, il faut attendre le message « Enregistré » avant la saisie suivante. Le verrou du serveur l'aurait de toute façon mise en attente.

**Pourquoi aucun test ne l'avait vu ?** Le test PHPUnit renvoyait l'ancien formulaire, alors que le navigateur, lui, a presque toujours déjà reçu le nouveau, et les tests de navigateurs cliquaient une seule fois. Un piège de plus : au **premier** but de la page, le défaut ne se voit pas, car le message « Enregistré » apparaît et décale les boutons. [DoubleSendTest](../../tests/E2E/DoubleSendTest.php) marque donc un but d'abord, puis double-clique vraiment.

## Le jeton CSRF derrière un proxy

Les saisies sont des `POST`, donc protégées contre les requêtes envoyées par un autre site (CSRF). Le projet utilise le jeton **sans état** de Symfony : il n'est pas stocké en session. Le champ `_token` ne vaut qu'un texte fixe, `csrf-token`, et **c'est l'origine de la requête qui décide**. Symfony lit d'abord `Sec-Fetch-Site` s'il est là ; sinon il compare l'en-tête `Origin` (ou `Referer`) à l'adresse du site.

Mesuré sur la saisie, avec un jeton valide et une version juste :

| En-tête envoyé | Réponse |
|---|---|
| `Origin: http://127.0.0.1:8080` (l'adresse du site) | 303, saisie acceptée |
| `Sec-Fetch-Site: same-origin` | 303 |
| `Origin: https://127.0.0.1:8080` (même hôte, autre schéma) | **403** |
| `Sec-Fetch-Site: cross-site` | **403** |
| aucun des deux | **403** |

Cela explique pourquoi le gabarit peut être le même pour tous les arbitres : un jeton unique, sans état ([la fiche 4](04-turbo-streams-pour-tous.md#ce-que-ces-gabarits-ne-doivent-pas-lire)). Ça explique aussi la limite : derrière un proxy ou un équilibreur qui change le schéma (HTTPS devant, HTTP derrière) ou le nom d'hôte, Symfony voit une autre adresse que celle du navigateur. Cela ne compte que pour les requêtes **sans** `Sec-Fetch-Site` : quand cet en-tête est présent, Symfony le lit d'abord et ignore `Origin` et l'adresse (code de `SameOriginCsrfTokenManager`, essayé : `Origin: https://…` vers un site vu en `http`, seul, est refusé ; avec `Sec-Fetch-Site: same-origin`, il est accepté). Les navigateurs récents envoient `Sec-Fetch-Site` en HTTPS (connu, non essayé ici) : le refus de saisies valides (403) ne touche donc que les clients qui ne l'envoient pas, tant que les en-têtes `X-Forwarded-*` ne sont pas déclarés de confiance (`framework.trusted_proxies`). Aucun proxy n'a été essayé.

## Où le voir dans ce projet

| Ce que vous cherchez | Où |
|---|---|
| Le verrou, le jeton, la redirection 303 | [src/Controller/RefereeController.php](../../src/Controller/RefereeController.php) |
| Les deux contrôles et le journal | [src/Game/Scorekeeper.php](../../src/Game/Scorekeeper.php) |
| La version et `allows()` | [src/Entity/Game.php](../../src/Entity/Game.php) |
| Le journal | [src/Entity/ScoreEntry.php](../../src/Entity/ScoreEntry.php) |
| Le budget de temps | [src/Live/HubBudget.php](../../src/Live/HubBudget.php) |
| La garde du double clic | [assets/controllers/live_controller.js](../../assets/controllers/live_controller.js), [tests/E2E/DoubleSendTest.php](../../tests/E2E/DoubleSendTest.php) |
| Le test avec deux vrais processus | [tests/Game/ScorekeeperConcurrencyTest.php](../../tests/Game/ScorekeeperConcurrencyTest.php) |
| Le test du verrou | [tests/Controller/RefereeLockedSubmitTest.php](../../tests/Controller/RefereeLockedSubmitTest.php) |

## À essayer

1. Ouvrez la page d'un match dans deux navigateurs, connectés comme Karim et Léa. Saisissez un but dans l'un : l'autre le voit, avec la ligne du journal.
2. Coupez le direct de l'un (arrêtez son flux depuis les outils), saisissez un but dans l'autre, puis cliquez dans le premier : refus, avec le score actuel.
3. Retirez la ligne `#[Lock]` du contrôleur, relancez `php bin/phpunit` : quatre tests échouent. Remettez-la.
4. `VERIF_ETAPES="4 5" bash tests/verifier-direct.sh` : dix saisies simultanées, puis vingt buts de dix arbitres.

## Commandes officielles utilisées

```bash
composer require symfony/lock
```

`#[Lock]` est dans `symfony/http-kernel` (8.2) et demande `symfony/lock` : le projet configure le composant par sa clé racine `lock:` ([lock.yaml](../../config/packages/lock.yaml)).

## À retenir

- La **version** refuse un écran périmé, donc le même formulaire envoyé deux fois. Elle ne refuse pas un double clic quand la page s'est mise à jour entre les deux : c'est la page qui l'ignore. Le **verrou** met les saisies d'un match en file et garde l'ordre des messages. Chacun fait un travail que les autres ne font pas.
- Avec `flock`, le `ttl` de `#[Lock]` est sans effet, et l'attente n'a pas de limite propre : la borne vient du budget de la publication (3 s).
- Une saisie qui attend le verrou occupe un fil PHP.
- Ce qu'aucun verrou ne fait : savoir si deux clics désignent le même but.
