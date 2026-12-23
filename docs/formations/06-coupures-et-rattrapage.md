# 6. Coupures et rattrapage

C'est le cœur du niveau. Pousser des messages est facile quand tout va bien. Ce qui fait un vrai « direct », c'est de **ne jamais afficher un score faux en disant qu'il est juste**.

## Ce que c'est

Un message Mercure n'est livré qu'aux abonnés connectés à cet instant, et le hub de ce projet ne garde aucun historique ([la fiche 3](03-le-hub-dans-frankenphp.md#pas-dhistorique)). Tout ce que la page ne reçoit pas à temps est perdu pour le flux. Il n'y a qu'un remède : **redemander l'état au serveur**, et l'appliquer. C'est le **rattrapage**.

Le travail de la page est de savoir **quand** redemander, et surtout **quoi dire** pendant ce temps. Ce travail est dans un seul fichier : [assets/controllers/live_controller.js](../../assets/controllers/live_controller.js), un contrôleur Stimulus nommé `live`, aidé de trois modules ([fragments.js](../../assets/live/fragments.js), [renewal.js](../../assets/live/renewal.js), [state_request.js](../../assets/live/state_request.js)).

## Les façons de perdre un but

Cinq façons de rater un but, chacune montrée, puis réglée. Dans chaque cas, le but **est** en base : seul l'écran du spectateur ne le sait pas.

### 1. L'écart du chargement

Le serveur écrit la page à 2 - 1. Pendant que le navigateur la charge et ouvre le flux, un arbitre saisit un but : message publié, le navigateur n'écoute pas encore. La page s'affiche avec 2 - 1, le flux s'ouvre, et plus rien n'arrive.

**Le remède :** dès que le flux est ouvert, la page redemande l'état, **sans attendre**. Ce but passe par `/etat`. L'ordre compte : le flux d'abord, la demande ensuite. Un but arrivé après l'ouverture vient par le flux ; un but arrivé avant est dans la réponse. Aucun intervalle n'est laissé sans écoute.

Prouvé par [testAGoalMissedWhileLoadingIsCaughtUp](../../tests/E2E/ReconnectionTest.php). Le test refuse le flux à Chrome pendant le chargement, écrit un but en base sans le publier, puis laisse le flux s'ouvrir : le score passe à 3 - 1 sans rechargement. Avec le rattrapage retiré du contrôleur, le test échoue (essayé).

### 2. La coupure

Le Wi-Fi tombe dix secondes. Un but est saisi pendant la coupure. Le navigateur se reconnecte tout seul (`EventSource`), le hub ne rejoue rien.

**Le remède :** à chaque ouverture du flux, y compris une réouverture, la page redemande l'état. Le hub ferme aussi chaque flux de lui-même au bout de neuf minutes environ : le navigateur revient en trois secondes, la page rattrape à chaque fois, et personne ne s'en aperçoit.

Prouvé par [testAGoalScoredDuringACutIsCaughtUp](../../tests/E2E/ReconnectionTest.php) : réseau coupé dans Chrome, saisie par un autre arbitre, réseau rendu. Pendant la coupure la page dit « Connexion perdue » et garde 2 - 1 ; au retour, « En direct » et 3 - 1.

### 3. Le rattrapage qui échoue

Le flux est rouvert, mais la demande d'état échoue : la base est arrêtée, le serveur répond 500. Si la page disait « En direct » dès que le flux est ouvert, elle afficherait un ancien score avec un texte qui promet le contraire.

**Le remède :** « En direct » n'est écrit **qu'après** un rattrapage réussi, dont les fragments sont **déjà affichés**. Un rattrapage qui échoue ne change pas l'état : la page reste à « Connexion perdue, reprise en cours… » avec son ancien score, et réessaie, de plus en plus lentement.

| Essai | Attente avant (50 à 100 % de ce délai, au hasard) |
|---|---|
| 1er, à la première connexion | 0 |
| 2e | 1 s |
| 3e | 2 s |
| 4e | 4 s |
| 5e | 8 s |
| 6e et suivants | 15 s |

La part de hasard fait que mille pages ne reviennent pas toutes à la même seconde après une panne du serveur. Un succès remet le délai au plus petit.

Prouvé par [testACatchUpAnswering500ThenOkNeverShowsAWrongScoreAsLive](../../tests/E2E/ReconnectionTest.php) : un vrai 500, obtenu en **arrêtant le conteneur de la base**, puis son retour. Le test note chaque état affiché avec son score et vérifie que « En direct » n'a pas été écrit avec 2 - 1 **après** le passage à « Connexion perdue » (le test cherche à partir de cet état, pas depuis l'écriture du but) quand le serveur disait 3 - 1. Si le contrôleur prend un échec pour un succès, ce test échoue (essayé).

Un cas voisin : un rattrapage **dépassé par une coupure** (il part, puis le flux se ferme avant sa réponse). Sa réponse arrive trop tard pour compter : un nouveau rattrapage la remplace, et la page ne dit pas « En direct » sur la foi de l'ancien. [testACatchUpOvertakenByACutNeverSaysLive](../../tests/E2E/ReconnectionTest.php).

### 4. La publication refusée

L'arbitre clique. Le score est **enregistré**. Mais le hub refuse le message (clé fausse), ne répond pas, ou le réseau interne tombe. Le serveur ne peut pas dire à tous les spectateurs que le score a changé.

**Ce qui se passe :** la saisie n'est pas annulée. La page de l'arbitre dit « Score enregistré, mais les spectateurs n'ont pas pu être prévenus. » (si seul le panneau privé n'est pas parti, elle dit que ce sont les autres arbitres, voir [Delivery](../../src/Live/Delivery.php)) ; une ligne va au journal (le sujet, la raison, jamais le jeton). Mesuré avec un vrai hub qui refuse la clé : la saisie répond en 0,02 s. Avec un hub qui ne répond pas, la saisie dure 3,03 s, **jamais plus** : les deux messages se partagent un budget de 3 s ([la fiche 7](07-deux-arbitres.md#la-borne-de-3-secondes)).

**Le remède :** les spectateurs ne sont pas prévenus par le flux, mais la page redemande l'état **toutes les minutes** quand elle est visible (le « filet »), et tout de suite quand un onglet caché redevient visible. Un score faux dure donc **une minute au plus**.

C'est la limite assumée de ce cas. Elle remplace deux erreurs pires : annuler la saisie (l'arbitre l'aurait refaite, deux buts) ou attendre le hub sans borne.

### 5. Le bouton retour

Le spectateur est sur le match (2 - 1, « En direct »), clique « Revenir à la liste », un but est saisi, puis il appuie sur la flèche retour. Turbo montre **sa copie gardée** de la page, avec 2 - 1 et le texte « En direct », **avant** que le flux s'ouvre. La page dit « En direct » avec un score que le serveur ne donne plus.

**Les remèdes**, deux qui se recouvrent :

- Turbo copie la page **avant de la quitter** (événement `turbo:before-cache`) : [`hideFromCache()`](../../assets/controllers/live_controller.js) y efface le texte de l'état, puis le rétablit au tour de boucle suivant (au cas où la page reste, comme pour un simple changement d'ancre). La copie gardée ne dit rien de la connexion.
- À sa connexion, le contrôleur retire l'attribut `connected` que la copie a gardé de l'ancienne page : « ouvert » ne vaut que pour le flux de cette page-ci. `disconnect()` efface aussi l'état.

Prouvé par [testTheBackButtonNeverLeavesAnOldScore](../../tests/E2E/LiveScoreTest.php), qui note **chaque état avec son score dans l'ordre**, y compris la copie que Turbo s'apprête à montrer, en lisant `turbo:before-render` (un observateur de mutations ne la verrait pas). Le flux met 2,5 s à s'ouvrir, et un but est écrit sans publication pendant ce temps : le bon score ne peut venir que d'un rattrapage fait **après** l'ouverture.

Essayé : sans la correction de `turbo:before-cache` ni l'effacement de `disconnect()`, ce test échoue (« La page a dit « En direct » avec l'ancien score »). Retirer **une seule** des deux protections ne le fait pas échouer : elles se recouvrent, et chacune seule tient ce cas.

La page de **l'arbitre** n'a pas ce problème : [show.html.twig](../../templates/referee/show.html.twig) appelle `turbo_exempts_page_from_cache()`, donc Turbo ne la garde jamais. Une copie montrée au retour arrière porterait un cookie Mercure peut-être proche de l'expiration.

## Les états du contrôleur `live`

La page porte son état dans l'attribut `data-live-state` de l'élément `.live`, et le texte de l'état dans `.live-status`. Cinq états :

| État | Texte affiché | Quand |
|---|---|---|
| `connecting` | Connexion en cours… | Au chargement, tant qu'aucun rattrapage n'a réussi |
| `live` | En direct | Le flux est ouvert **et** un rattrapage a réussi |
| `lost` | Connexion perdue, reprise en cours… | Cinq secondes sans succès |
| `stopped` | Direct interrompu. (et le lien « Recharger la page ») | Trente secondes sans succès, ou refus du serveur (403, 404) |
| `unavailable` | Direct indisponible à cette adresse : les scores se mettent à jour toutes les minutes. | La page n'a pas de source Mercure (voir [la fiche 5](05-canal-prive.md#le-piège-de-lhôte)) |

Trois champs portent tout, et ne changent que dans ce fichier : `state` (la connexion), `access` (ce que le serveur accorde : `granted`, `expired` pour une session expirée, `forbidden`, `missing`) et `attempt` (le rattrapage en cours). Une seule fonction, `paint()`, écrit dans la page, à partir de `state` et `access` : on peut la rappeler n'importe quand, ce qui est déjà affiché n'est pas réécrit.

```mermaid
stateDiagram-v2
    [*] --> connecting : page avec une source
    [*] --> unavailable : page sans source
    connecting --> live : rattrapage réussi, flux ouvert
    lost --> live : rattrapage réussi, flux ouvert
    stopped --> live : rattrapage réussi, flux ouvert
    live --> lost : 5 s sans succès
    connecting --> lost : 5 s sans succès
    unavailable --> lost : 5 s sans succès
    connecting --> stopped : 30 s sans succès
    live --> stopped : 30 s sans succès
    lost --> stopped : 30 s sans succès
    unavailable --> stopped : 403 ou 404
    connecting --> stopped : 403 ou 404
    live --> stopped : 403 ou 404
    lost --> stopped : 403 ou 404
    lost --> unavailable : rattrapage réussi, sans source
```

Les durées sont les valeurs par défaut du contrôleur (`lostAfter` 5 000 ms, `giveUpAfter` 30 000 ms), répétées dans [_source.html.twig](../../templates/live/_source.html.twig). Un test compare ce diagramme au fichier JavaScript : les états de la table viennent de la constante `STATUS`, et chaque état d'arrivée du diagramme est un état que le code écrit. Il ne contrôle pas les **départs** des flèches : une flèche fausse entre deux états qui existent passerait ; relisez-les à la main si vous changez le contrôleur.

Comment le lire, en commençant par ce qui est le moins évident :

- **Le décompte** : une page qui n'a pas réussi son rattrapage lance deux minuteries, `lostAfter` (5 s) et `giveUpAfter` (30 s). Elles partent au chargement, à chaque coupure du flux et à chaque rattrapage raté. Le premier succès les arrête. Un décompte déjà lancé n'est **pas relancé** : un rattrapage qui échoue dix fois de suite ne repousse pas « Connexion perdue ».
- **`live`** n'est atteint que par un rattrapage **réussi avec le flux ouvert**. Si le rattrapage réussit mais que le flux n'est pas ouvert, l'état ne change pas, et le décompte continue.
- **`stopped` n'est pas définitif** tant que la cause n'est pas un refus : un rattrapage réussi avec le flux ouvert ramène à `live`. Après un 403 ou un 404, **tout s'arrête** : plus aucun rattrapage ne part, plus aucun décompte. Le lien « Recharger la page » est le seul recours.
- **`unavailable`** est l'état d'une page qui n'a pas de source : elle n'a que son rattrapage périodique. S'il échoue, `lost` est affiché après cinq secondes, puis `unavailable` revient au premier succès. Il n'y a pas de `stopped` par la durée (la minuterie des trente secondes n'existe pas sans source), seulement par un refus du serveur.
- **La session de l'arbitre expire** (`access: expired`) : ce n'est pas un état mais un champ. La demande de l'état privé reçoit la redirection vers la connexion ; la page redemande alors l'état **public** du même match, affiche le score, écrit « Score en direct, saisie interrompue. » et un avis « Votre session a expiré » avec un lien « Se reconnecter ». Les saisies sont impossibles, le score reste juste.

Quand un rattrapage part : à l'ouverture du flux (tout de suite la première fois, environ une seconde ensuite), après un échec si le flux est ouvert (la table des délais plus haut), toutes les `resyncEvery` ms (60 000) si la page est visible, quand elle le redevient, et à l'échéance du renouvellement du jeton ([la fiche 5](05-canal-prive.md#expiration-et-renouvellement)). Un nouveau rattrapage **remplace** l'ancien : celui qui n'est plus l'« attempt » courant ne change rien.

## Ce que promet En direct

**« En direct » veut dire deux choses, et aucune de plus :**

1. Le flux est ouvert : tout message publié **à partir de maintenant** arrive.
2. Un rattrapage fait **depuis l'ouverture** du flux a réussi, et son résultat est affiché : ce que vous voyez est l'état du serveur à ce moment-là.

Les deux ensemble ne laissent aucun trou : ce qui est publié avant le rattrapage est dans sa réponse, ce qui est publié après arrive par le flux.

Ce que « En direct » **ne** promet **pas** :

- **Un délai nul.** Entre le clic de l'arbitre et votre écran, il y a la saisie, la publication, le réseau.
- **L'absence de coupure depuis moins de cinq secondes.** Après une **vraie** coupure, la page garde « En direct » **jusqu'à cinq secondes** avant de passer à « Connexion perdue ». C'est la limite des 5 s. Elle est voulue : le hub ferme chaque flux toutes les neuf minutes environ, et le navigateur revient en trois secondes. Annoncer une coupure à chaque fois affolerait pour rien. Un but saisi pendant ces cinq secondes arrive au retour, par le rattrapage. Aucun but n'est perdu, mais pendant cinq secondes l'écran dit « En direct » alors qu'il n'écoute plus.
- **Un score à jour si la publication a été refusée** (le cas 4) : une minute au plus.

## Connecté ne veut pas dire à jour

Le contrôleur sait si le flux est ouvert : la source Mercure porte l'attribut `connected` tant que le flux l'est. On pourrait écrire « En direct » à ce moment. Ce serait faux de trois façons déjà vues :

- **Le flux vient de s'ouvrir** après une coupure : tout ce qui s'est passé pendant la coupure manque (cas 2).
- **Le flux est ouvert, la demande d'état échoue** (cas 3) : la page est connectée et en retard.
- **La copie gardée de Turbo** porte encore `connected` de la page quittée (cas 5).

D'où la règle : `connected` est une **condition**, jamais une **preuve**. La preuve est un rattrapage réussi, affiché, **après** l'ouverture.

## Une publication refusée

Voir le cas 4 plus haut. On ne peut pas arrêter le hub sans arrêter le site (c'est le même processus) : pour le jouer, le script [tests/verifier-direct.sh](../../tests/verifier-direct.sh) (étape 7) lance une seconde application qui signe avec une autre clé, et le hub la refuse en 401. Le but est enregistré, l'avertissement s'affiche, rien n'est publié.

## Les limites du rattrapage

- **Un refus (403, 404) arrête tout.** Plus rien ne part tant que la page n'est pas rechargée. C'est voulu : un 404 veut dire que le match n'existe plus, un 403 que l'arbitre n'a plus accès.
- **Une page sans source** (ouverte sur `localhost`, voir [la fiche 5](05-canal-prive.md#le-piège-de-lhôte)) ne reçoit rien : elle le dit, et se met à jour toutes les minutes.
- **Se déconnecter puis se reconnecter dans un autre onglet** efface le cookie Mercure. Le premier onglet garde son flux ouvert, donc il reçoit tout jusqu'à la prochaine fermeture du flux par le hub (neuf minutes au plus) ; ensuite, sans cookie, le flux se rouvre en anonyme et le panneau privé n'arrive plus : le journal ne se met à jour que par le rattrapage, avec jusqu'à une minute de retard. Un chargement d'une page de l'arbitre repose le cookie. Déduit du code, **non essayé**.
- **Un arrêt de la base** fait répondre 500 aux rattrapages (la page reste à « Connexion perdue » et réessaie), et l'arbitre dont la requête a échoué pendant l'arrêt n'est plus connecté au retour de la base (essayé : la page de l'arbitre renvoie vers la connexion). La page déjà ouverte le voit au rattrapage suivant : « Votre session a expiré », avec le lien pour se reconnecter, et le score public reste à jour.
- **Une session qui expire** garde le score public à jour mais plus la saisie. Le texte de l'état n'est pas une zone `aria-live` : un lecteur d'écran n'annonce pas le passage à « Connexion perdue » (l'avis de session expirée, lui, est un `role="alert"`). La zone annoncée est celle du score, qui entoure le bloc remplacé par `morph`.
- **`AbortSignal.any()`**, utilisé par [state_request.js](../../assets/live/state_request.js) pour arrêter un rattrapage dépassé ou trop long (cinq secondes), demande un navigateur récent (connu, non vérifié ici).
- **Les tests tournent dans Chrome seulement.** Firefox et Safari n'ont pas été essayés.
- **Le champ interne `renderPromise`** de `<turbo-stream>` (Turbo 8.0.23) est lu par [fragments.js](../../assets/live/fragments.js) pour attendre la fin de l'affichage. S'il disparaît dans une version de Turbo, l'attente devient vide **sans erreur** : à revérifier à chaque mise à jour de Turbo. [testACatchUpAnswering500ThenOkNeverShowsAWrongScoreAsLive](../../tests/E2E/ReconnectionTest.php) le verrait.

## Où le voir dans ce projet

| Ce que vous cherchez | Où |
|---|---|
| Le contrôleur et ses états | [assets/controllers/live_controller.js](../../assets/controllers/live_controller.js) |
| La demande d'état (5 s, redirection non suivie) | [assets/live/state_request.js](../../assets/live/state_request.js) |
| Afficher les fragments, ignorer les retards | [assets/live/fragments.js](../../assets/live/fragments.js) |
| Le renouvellement du jeton | [assets/live/renewal.js](../../assets/live/renewal.js) |
| Les valeurs (délais) et le branchement des événements | [templates/live/_source.html.twig](../../templates/live/_source.html.twig) |
| Les adresses d'état | [src/Controller/GameController.php](../../src/Controller/GameController.php) |
| Les tests des cinq cas | [tests/E2E/ReconnectionTest.php](../../tests/E2E/ReconnectionTest.php) et [tests/E2E/LiveScoreTest.php](../../tests/E2E/LiveScoreTest.php) |

## À essayer

1. Ouvrez un match, puis lancez `docker compose stop app` : cinq secondes plus tard, « Connexion perdue, reprise en cours… ». Lancez `docker compose start app` : « En direct » revient, avec le bon score. (Couper le réseau dans les outils du navigateur ne ferme pas un flux déjà ouvert : c'est pourquoi les tests de navigateurs ferment eux-mêmes la source, voir [la fiche 8](08-tester-un-vrai-navigateur.md#couper-le-réseau-ne-ferme-pas-un-flux-ouvert).)
2. Écrivez un but sans publier (`docker compose exec database psql -U app -d app -c "UPDATE game SET home_score = home_score + 1, version = version + 1 WHERE id = 1"`) : aucun spectateur ne le voit. Attendez une minute : la page le rattrape.
3. Dans les outils, tapez `document.querySelector('[data-controller=live]').dataset.liveState` à chaque étape.

## Commandes officielles utilisées

```bash
php bin/console importmap:install
docker compose stop app
docker compose start app
```

Stimulus n'a pas de commande propre ici : le contrôleur est chargé à la demande (`/* stimulusFetch: 'lazy' */`, directive de `symfony/stimulus-bundle`).

## À retenir

- Le hub ne rejoue rien : tout ce qui est manqué se **redemande**. Le flux d'abord, la demande ensuite.
- « En direct » = flux ouvert **et** rattrapage réussi et affiché. `connected` n'est qu'une condition.
- Un rattrapage qui échoue ne change pas l'état : la page ne ment pas, elle réessaie, de plus en plus lentement.
- Un score faux (publication refusée) dure une minute au plus, grâce au rattrapage périodique.
- Après une vraie coupure, « En direct » reste affiché jusqu'à cinq secondes : le prix de ne pas crier à chaque reconnexion normale.
