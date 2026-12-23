# 8. Tester un vrai navigateur

## Ce que c'est

Les tests PHPUnit de ce projet vérifient le serveur : les routes, les droits, le verrou, les messages publiés. Mais le « direct » vit **dans le navigateur** : un contrôleur JavaScript, une connexion `EventSource`, le cache de Turbo, des cookies. Rien de cela n'est exécuté par PHPUnit.

**Panther** (`symfony/panther`) est le composant de Symfony qui pilote un vrai navigateur depuis PHP. Il lance Chrome (en mode sans fenêtre) par un pilote, `chromedriver`, qui parle le protocole WebDriver. Le test écrit `$client->request('GET', …)`, `$client->clickLink(…)`, `$client->executeScript(…)` ; Chrome charge la page, exécute son JavaScript, ouvre ses flux.

## Pourquoi ça existe

### Ce que PHPUnit seul ne voit pas

| Ce qui peut casser | Pourquoi PHPUnit ne le voit pas |
|---|---|
| Le contrôleur Stimulus dit « En direct » avec un ancien score | PHPUnit n'exécute aucun JavaScript |
| Le bouton retour montre une copie de la page avec « En direct » | La copie est faite par Turbo, dans le navigateur |
| Le flux Mercure s'ouvre, mais le panneau privé n'arrive pas | Il faut un vrai cookie, posé pour le bon chemin, envoyé par un vrai `EventSource` au vrai hub |
| Une page quittée garde son flux ouvert un moment (cache avant-arrière de Chrome), et Chrome n'ouvre que six connexions par site en HTTP/1.1 | Seul un navigateur compte ses connexions |
| Un message en retard fait baisser le score | L'ordre d'arrivée dépend du navigateur, du réseau et de Turbo |
| Un jeton qui expire pendant qu'on regarde | Il faut du temps réel, une session et un cookie qui vieillit |

Quelques exemples de ce que ce niveau a trouvé **seulement** dans un navigateur :

- La copie gardée par Turbo pour le bouton retour affichait « En direct » avant que le flux s'ouvre. Le test de ce cas a échoué dix fois sur dix avant la correction, et a réussi vingt fois sur vingt après (mesuré pendant la construction).
- Un rattrapage qui échoue après une session expirée laissait la page dire « Score en direct » avec un mauvais score.
- Deux rattrapages qui se chevauchent oubliaient le retour de la session.
- Un double clic sur « But pour Lyon » comptait deux buts, alors qu'un test PHPUnit disait le contraire ([la fiche 7](07-deux-arbitres.md#le-double-clic-que-la-version-ne-voit-pas)).

## Où le voir dans ce projet

Les tests sont dans [tests/E2E](../../tests/E2E) et forment leur propre suite, `e2e`, que `php bin/phpunit` seul **n'exécute pas** ([phpunit.dist.xml](../../phpunit.dist.xml)). Le socle est [E2ETestCase](../../tests/E2E/E2ETestCase.php).

Ils **ne démarrent pas le site** : ils visent le site qui tourne déjà dans Docker, à l'adresse de `PANTHER_EXTERNAL_BASE_URI` (`http://127.0.0.1:8080` par défaut). Avant chaque test, les données sont rechargées dans le conteneur (`docker compose exec`).

```bash
docker compose up -d --build --wait
vendor/bin/bdi detect drivers
symfony php bin/phpunit --testsuite e2e
```

Mesuré ici, la suite passe, en 3 min 5 s environ. Avant l'ajout de DoubleSendTest, elle a passé cinq fois de suite dans un ordre aléatoire (mesuré pendant la construction). Elle passe aussi avec un processeur de Chrome ralenti six fois (`E2E_CPU_SLOWDOWN=6`).

`bdi` (`dbrekelmans/bdi`) télécharge le `chromedriver` de la version de Chrome installée : un pilote d'une autre version majeure fait échouer le démarrage de la session. `vendor/bin/bdi detect drivers` détecte les navigateurs installés (Chrome et Firefox) ; la CI utilise `vendor/bin/bdi browser:google-chrome --os=linux drivers`, qui ne regarde que Chrome et échoue s'il n'installe rien.

Ce niveau lance Chrome avec `Client::createChromeClient()` dans un `TestCase` ordinaire, et non avec `PantherTestCase` : le test choisit lui-même ses arguments, son profil et son port. Les réglages de Panther sont respectés : `PANTHER_NO_HEADLESS` (voir la fenêtre), `PANTHER_NO_SANDBOX` (exigé par certains environnements, dont les runners Linux), `PANTHER_CHROME_ARGUMENTS`, `PANTHER_CHROME_DRIVER_BINARY`.

Panther gère PHP 8.5 et Symfony 8 depuis sa version 2.3 (CHANGELOG du paquet). Le niveau utilise la 2.4.

## Deux navigateurs, un par personne

Un test de direct a besoin d'au moins **deux** personnes : l'une saisit, l'autre regarde. Un seul navigateur ne suffit pas : ils partageraient leurs cookies, donc leur session. Chaque test ouvre donc un Chrome par visiteur :

```php
$spectator = $this->spectator();                    // un visiteur sans compte
$referee   = $this->referee('karim@example.com');   // un arbitre connecté, dans son propre Chrome
```

Chaque Chrome a **son profil temporaire** (`--user-data-dir=…`, dans le dossier temporaire du système) : ni cookie, ni cache, ni historique ne passent de l'un à l'autre, et **rien n'est écrit dans votre vrai profil Chrome**. [Browser](../../tests/E2E/Browser.php) enveloppe le client et son profil : `close()` ferme Chrome **et** `chromedriver`, puis efface le profil. Un second **onglet** du même Chrome (mêmes cookies, même profil) se fait avec `openTab()` : ce n'est pas un second Chrome.

## Attendre une condition, jamais dormir

Dans un navigateur, tout est asynchrone : le flux s'ouvre « bientôt », le but arrive « dans un instant ». Un `sleep(2)` est trop long quand tout va bien et trop court quand la machine est lente. Le test **attend une condition** :

```php
$this->waitFor(fn (): bool => '3 - 1' === $this->score($spectator, $id), 'le score 3 - 1 chez le spectateur');
```

`waitFor()` ([E2ETestCase](../../tests/E2E/E2ETestCase.php)) évalue la condition toutes les 50 ms, jusqu'à 15 secondes. Une erreur dans la condition (un élément pas encore là) compte pour « pas encore » ; la dernière est ajoutée au message si l'attente échoue. À l'échec, le message dit **ce qui manquait**, et où sont la capture d'écran et le journal de la console (dans `var/e2e/`).

Un autre cas : un test qui veut raccourcir un délai (« Connexion perdue » après cinq secondes, c'est long pour un test) ne modifie pas l'application. Il change, **dans la page**, l'attribut `data-live-lost-after-value` du contrôleur et le reconnecte (`shorten()`). Aucun réglage de test n'existe dans le code de production.

## Prouver une absence avec un témoin

« Le spectateur ne reçoit jamais le journal des arbitres. » Comment le prouver ? Un test naïf s'abonne, attend, constate que rien n'est arrivé, et réussit. Mais il réussirait **aussi** si le flux était cassé. Une absence ne prouve rien si on ne sait pas que l'observateur voit.

[testASpectatorNeverReceivesTheJournal](../../tests/E2E/RefereeLiveTest.php) ajoute un **témoin** : le spectateur s'abonne au score **et** au canal privé, et un arbitre saisit un but. Le test attend d'abord que le **score**, public, arrive dans ce même flux (c'est le témoin : le flux marche). Ce n'est qu'ensuite qu'il vérifie que le texte reçu ne contient ni le panneau (`panel-`), ni « Karim », et que le navigateur n'a pas reçu le cookie des arbitres.

Même méthode dans [testALateMessageNeverLowersTheScore](../../tests/E2E/ReconnectionTest.php) : pour prouver qu'un vieux message est ignoré, le test fait arriver ensuite un but de plus. Si le nouveau score arrive, la page n'est pas figée ; si l'ancien n'a pas fait reculer le score entre-temps (le test note chaque score affiché, dans l'ordre), la garde a fait son travail.

## Couper le réseau ne ferme pas un flux ouvert

Pour tester une coupure, on veut couper le réseau de Chrome. Chrome le permet par son protocole de développement (`Network.emulateNetworkConditions` avec `offline: true`, que `php-webdriver`, la bibliothèque sous Panther, expose par `ChromeDevToolsDriver`). Mesuré pendant la construction : **cela ne ferme pas un `EventSource` déjà ouvert.** Il garde sa connexion et le hub lui parle toujours. Seules les **nouvelles** requêtes échouent.

Ce que le test fait donc (`cutNetwork()`) : couper le réseau **et** fermer puis rouvrir la source Mercure de la page. Sa reconnexion échoue tant que le réseau est coupé, comme après une vraie coupure. Deux autres moyens ont été essayés et écartés : `Page.stopLoading` ferme la source **définitivement** (le navigateur ne la rouvre pas), et `Network.setBlockedURLs` fait échouer les nouvelles connexions **sans fin**, même après avoir levé l'interdiction.

Une vraie erreur 500, à son tour, s'obtient en **arrêtant le conteneur de la base** (`docker compose stop database`) : la page de rattrapage reçoit de vrais 500 du serveur. Les tests ne simulent pas la panne, ils la provoquent.

## Arrêter proprement

Un test qui échoue au milieu laisse derrière lui des Chrome ouverts, des profils temporaires, des conteneurs arrêtés. Le socle s'en occupe à trois niveaux :

1. **`tearDown()`** capture l'écran et la console de chaque navigateur **si le test a échoué**, redémarre les services que le test a arrêtés, puis ferme chaque navigateur et efface son profil. Même si l'un de ces gestes échoue, les autres sont faits (`try … finally`).
2. **Une fonction de fin de script** (`register_shutdown_function`) refait la même chose si PHPUnit est interrompu par un second Ctrl-C : au premier, PHPUnit laisse finir le test, donc `tearDown()` ; au second, il s'arrête aussitôt, et c'est elle qui prend le relais. Avec la commande `symfony php bin/phpunit …`, un seul Ctrl-C en vaut deux, parce que `symfony php` retransmet le signal que PHP reçoit déjà du terminal (commentaire de `E2ETestCase`).
3. **Un profil qui se remplit encore.** Un Chrome interrompu écrit encore un instant dans son profil, qui réapparaîtrait après l'effacement : `Browser` recommence jusqu'à ce qu'il ne revienne plus, trois secondes au plus.

Reste ce qu'aucun filet n'attrape : un `kill -9`, ou un `SIGTERM` pendant un test qui a arrêté un service. Alors : `docker compose start app database`. La classe [Compose](../../tests/E2E/Compose.php) ne contient que `exec`, `stop`, `start` et `port` : **jamais** `down`, ni `prune`, ni `--rmi`. Et les tests **refusent** de viser un autre site que `127.0.0.1` ou `localhost`, ou un site qui n'est pas le conteneur `app` du projet Compose visé : ils effacent et réécrivent les données.

## Ce que chaque test attrape

On ne croit pas un test qu'on n'a pas vu échouer. Pour chaque protection du contrôleur, la protection a été retirée, et le test qui devait la garder a été lancé (mesuré, sur le site de Docker) :

| On retire | Le test qui échoue |
|---|---|
| Le rattrapage qui suit l'ouverture du flux | `testAGoalMissedWhileLoadingIsCaughtUp` et `testAGoalScoredDuringACutIsCaughtUp` (le score affiché reste l'ancien, alors que la page dit « En direct ») |
| La règle « un rattrapage raté n'est pas un succès » | `testACatchUpAnswering500ThenOkNeverShowsAWrongScoreAsLive` (la page n'affiche jamais « Connexion perdue ») |
| La garde de version | `testALateMessageNeverLowersTheScore` (les scores affichés ne sont plus `2 - 1`, `3 - 1`, `4 - 1`) |
| `turbo:before-cache` **et** l'effacement de `disconnect()` | `testTheBackButtonNeverLeavesAnOldScore` (« La page a dit « En direct » avec l'ancien score ») |
| `turbo:before-cache` **seul** | aucun : `disconnect()` couvre le même cas |
| La garde du double clic (`ignoreRepeatedSend()`) | les essais de double clic, de rafale et de frappes de [DoubleSendTest](../../tests/E2E/DoubleSendTest.php) (des buts en trop : par exemple 5 - 1 au lieu de 4 - 1, et bien plus avec une rafale) |
| La règle « un clic ignoré relance le délai » | `testABurstOfClicksCountsOneGoal` et `testRepeatedEnterCountsOneGoal` |
| Le suivi de l'envoi (`sendStarted()`, `sendEnded()`) | `testABurstDuringASlowSendCountsOneGoal`, flux coupé (7 - 1 et 5 - 1 au lieu de 4 - 1). Avec le flux, il réussit quand même |
| La fin de l'envoi, dans `sendEnded()` (`sending` jamais remis à `null`) | `testLeavingDuringASendDoesNotBlockTheNextPanel` (le panneau ne répond plus) |
| `#[Lock]` du contrôleur | quatre tests PHPUnit ([la fiche 7](07-deux-arbitres.md#sans-lock-ce-qui-casse-et-ce-qui-tient)) |

Les deux lignes sur le cache sont un résultat honnête : deux protections se recouvrent, et aucun test n'échoue quand on n'en retire qu'une. Le filet ne distingue pas la redondance d'une protection inutile ; c'est noté, pas corrigé.

## Le script de contrôle

Les tests de navigateurs tournent en **développement**. Le script [tests/verifier-direct.sh](../../tests/verifier-direct.sh) joue le direct **en production** (`APP_ENV=prod`, `APP_DEBUG=0`), sur l'image telle qu'elle est construite, avec `curl` : pas de navigateur, mais de vraies sessions, de vrais jetons et de vraies pannes. Dans un projet Compose à lui, avec des secrets tirés au hasard à chaque lancement.

| Étape | Ce qu'elle vérifie |
|---|---|
| 1 | La production refuse de démarrer avec la clé Mercure de développement, une clé vide ou trop courte |
| 2 | Le flux public : le score arrive à un anonyme, sans le nom d'un arbitre |
| 3 | Le canal privé : l'arbitre reçoit le journal, l'anonyme non ; publier sans jeton est refusé (401), avec un jeton d'abonné aussi (403) |
| 4 | Dix saisies de la même version, de dix sessions, qui attendent le même verrou : un but, neuf refus |
| 5 | Dix sessions marquent chacune deux buts : vingt buts, vingt messages dans l'ordre des versions, sans trou ni doublon |
| 6 | Soixante abonnés ouverts : les pages répondent vite, et les soixante reçoivent le but suivant |
| 7 | Clé du hub fausse, puis hub muet : la saisie reste enregistrée et bornée à 3 s |
| 8 | Le conteneur redémarre : le site et le hub reviennent, les scores sont intacts |

Il dure environ une minute, hors construction de l'image (mesuré : de 53 à 74 secondes). `VERIF_ETAPES="4 5"` joue seulement certaines étapes, `VERIF_PROJET` change le nom du projet Compose. Il supprime ses conteneurs, ses volumes et son réseau à la fin, même après un échec ou Ctrl-C, et vérifie qu'il n'en reste rien.

## La leçon de méthode : trois corrections, trois défauts

Le contrôleur `live` n'a pas été écrit d'un trait. Il a été **corrigé trois fois de suite, et chaque correction a créé un défaut** :

1. Une correction pour qu'un rattrapage raté réessaie. Résultat : à l'expiration de la session, la page disait « Score en direct » avec un mauvais score, et la visite de renouvellement perdait la page si le serveur était arrêté.
2. Une correction pour nettoyer la copie gardée par Turbo (`turbo:before-cache`). Résultat : elle laissait `connected` dans la copie, et « En direct » apparaissait avant que le flux s'ouvre.
3. Une correction du renouvellement et du focus. Résultat : elle oubliait le retour de la session quand deux rattrapages se chevauchaient ; et le gestionnaire de signal d'un test empêchait le nettoyage.

Trois corrections locales, trois défauts nouveaux : le signal que **le code est devenu trop compliqué pour qu'on le corrige point par point**. Le contrôleur a été **réécrit** : ses champs d'état, vingt, sont passés à dix, et chaque changement d'état passe désormais par un seul chemin (`show()`, `accept()`, `paint()`). Ce qui a rendu la réécriture possible sans crainte, c'est le filet : la suite de navigateurs et le script de contrôle étaient déjà là. Après la réécriture, tout restait vert.

À retenir de la méthode :

- **Écrire le filet avant de réécrire.** Un test qui décrit le comportement (et non l'implémentation) permet de remplacer l'implémentation.
- **Une correction qui ajoute un champ ou un cas est un avertissement.** Si le code gagne des drapeaux pour des cas qui s'excluent presque, il lui manque une structure (ici : trois champs, un `paint()` unique).
- **Casser exprès.** Un test ne vaut que s'il échoue quand on retire ce qu'il garde.

## À essayer

1. `PANTHER_NO_HEADLESS=1 symfony php bin/phpunit --testsuite e2e --filter testASpectatorSeesTheGoalWithoutReloading` : regardez les deux fenêtres Chrome.
2. Ajoutez un `fwrite(STDERR, …)` dans un test pour lire `$spectator->executeScript('return window.stateTimes')`.
3. Cassez le contrôleur : retirez l'appel à `skipIfStale` de `guardVersion()`, relancez `testALateMessageNeverLowersTheScore`, lisez l'échec, remettez.
4. Lancez la suite avec `E2E_CPU_SLOWDOWN=6` : tout doit rester vert, plus lentement.

## Commandes officielles utilisées

```bash
composer require --dev symfony/panther dbrekelmans/bdi
vendor/bin/bdi detect drivers
symfony php bin/phpunit --testsuite e2e
```

## À retenir

- Panther pilote un vrai Chrome. Un Chrome par personne, chacun avec son profil temporaire.
- On attend une condition (`waitFor`), on ne dort pas.
- Prouver une absence demande un témoin : un message qui, lui, arrive.
- Couper le réseau de Chrome ne ferme pas un flux ouvert : le test ferme la source lui-même, et provoque les vraies pannes par Docker.
- Un test ne vaut que s'il a été vu en échec : chaque protection du contrôleur a été retirée pour le vérifier.
- Trois corrections qui créent chacune un défaut disent qu'il faut réécrire, avec un filet.
