#!/usr/bin/env bash
# Usage : bash tests/verifier-direct.sh
#
# La preuve du niveau : le direct, en prod, sur le vrai serveur (FrankenPHP, qui sert le site ET le hub Mercure), avec de vraies
# sessions, de vrais jetons et de vraies pannes. Les tests PHPUnit publient dans un faux hub, les tests de navigateurs tournent en
# développement ; ici, c'est l'image telle qu'elle est construite, avec APP_ENV=prod et APP_DEBUG=0.
#
# Il construit l'image, puis lance dans un projet Compose à lui (« junior-plus-plus-nv4-verif », jamais celui de la machine de
# développement : ses conteneurs et ses volumes restent intacts) la base et le site. APP_SECRET et la clé du hub sont tirés au hasard
# à chaque lancement (jamais écrits dans un fichier). Le site écoute sur un port libre de 127.0.0.1. Les données de démonstration
# sont chargées avec l'environnement de dev, dans le conteneur de prod (orm-fixtures est un paquet de dev, absent des bundles de prod).
#
# Dans l'ordre, par de vraies requêtes (curl) sur de vrais comptes (mot de passe des données de démonstration) :
#   1. la prod refuse de démarrer avec la clé Mercure de dev, avec celle de la recette, vide ou trop courte ; avec la bonne, elle démarre ;
#   2. flux public : le score arrive à un abonné anonyme (tous les scores, puis ce match), sans le nom d'un arbitre ;
#   3. canal privé : l'arbitre reçoit le journal, l'anonyme abonné au même sujet ne reçoit que le message public ; publier sans jeton :
#      401, avec le jeton d'un arbitre : 403, avec celui de l'application : 200 ; un membre sans le rôle d'arbitre : 403 ;
#   4. dix saisies de la même version, dix sessions, toutes en attente du même verrou en même temps : un but, neuf refus, un seul
#      message public, une seule ligne de journal ;
#   5. dix sessions lancées ensemble marquent chacune deux buts, en relisant la version et en recommençant après un refus : vingt buts
#      au score et au journal, vingt messages publics reçus dans l'ordre des versions, sans trou ni doublon, le dernier score étant
#      celui de la base ;
#   6. soixante abonnés ouverts : les pages répondent en moins de 1 s, et les soixante reçoivent le but suivant ;
#   7. clé du hub fausse (une seconde application, qui signe avec une autre clé) : saisie enregistrée en moins de 4 s, avertissement
#      affiché, rien n'est publié ; puis hub muet : deux autres matchs se saisissent ensemble, chacun en moins de 4 s ;
#   8. conteneur « app » redémarré : le site et le hub reviennent, les scores sont intacts, un but est de nouveau publié.
#
# Chaque contrôle est affiché. Le premier écart arrête le script (code 1) avec la valeur attendue et la valeur reçue. Les attentes sont
# bornées (20 à 30 secondes pour une attente de l'étape, 30 secondes pour une requête, 180 pour le démarrage des conteneurs), sauf deux :
# la construction de l'image (docker compose build), qui ne l'est que par la durée du job de la CI, et la reprise des saisies de l'étape 5
# (jusqu'à 80 essais de deux requêtes de 30 secondes par session, qui ne se produiraient que si le verrou ne libérait plus rien).
# À la fin, même après un échec ou Ctrl+C, il supprime ses conteneurs, ses volumes et son réseau (docker compose
# -p junior-plus-plus-nv4-verif --profile cle down -v), puis vérifie qu'il n'en reste rien et rien d'autre. Il dit combien de temps a
# pris chaque phase, et lesquelles dépassent la minute.
#
# Variables : VERIF_PROJET (nom du projet Compose : junior-plus-plus-nv4-verif, éventuellement suivi de -[a-z0-9]+),
# VERIF_ETAPES (les étapes à jouer, par exemple « 4 5 » ; toutes par défaut), VERIF_GARDER=1 (ne supprime rien à la fin, pour
# enquêter ; le script dit alors comment tout supprimer).
# Compatible bash 3.2 (macOS) et bash 5 (Ubuntu 24.04). Demande docker compose 2.24 ou plus, curl 7.71 ou plus, jq, awk, od, perl, openssl.
set -u
# Copie de la sortie d'erreur d'origine : le nettoyage y écrit même si un signal tombe pendant une commande redirigée.
exec 3>&2
# Les nombres décimaux (durées de curl) s'écrivent avec un point, quelle que soit la langue de la machine.
export LC_ALL=C

# docker compose lit le compose.yaml du projet, d'où que le script soit lancé.
cd "$(dirname "$0")/.." || exit 1

projet="${VERIF_PROJET:-junior-plus-plus-nv4-verif}"
etapes="${VERIF_ETAPES:-1 2 3 4 5 6 7 8}"
mot_de_passe='motdepasse'

# Le script efface des volumes : il n'accepte que son propre nom, avec au plus un suffixe (-[a-z0-9]+), jamais une liste de noms
# interdits. Avant toute commande Docker.
if ! [[ "$projet" =~ ^junior-plus-plus-nv4-verif(-[a-z0-9]+)?$ ]]; then
  echo "ÉCHEC : le projet « $projet » n'est pas à ce script : seul junior-plus-plus-nv4-verif, éventuellement suivi de -[a-z0-9]+, est accepté." >&2
  exit 1
fi
for etape in $etapes; do
  case "$etape" in
    [1-8]) ;;
    *) echo "ÉCHEC : VERIF_ETAPES ne contient que des numéros de 1 à 8, reçu « $etapes »." >&2; exit 1 ;;
  esac
done

dossier="$(mktemp -d)" || { echo "ÉCHEC : mktemp a échoué." >&2; exit 1; }
demarre=non
debut_script=$SECONDS
pids=""
durees=""

dc() {
  docker compose -p "$projet" -f compose.yaml -f tests/compose.prod.yaml "$@" < /dev/null
}

# Ce qui reste du projet, par l'étiquette de Compose : conteneurs, volumes, réseaux. Vide si tout est supprimé.
restes() {
  filtre="label=com.docker.compose.project=$projet"
  docker ps -a --filter "$filtre" --format 'conteneur {{.Names}}' || return 1
  docker volume ls --filter "$filtre" --format 'volume {{.Name}}' || return 1
  docker network ls --filter "$filtre" --format 'réseau {{.Name}}' || return 1
}

# Supprime le projet, profil « cle » compris (sans lui, Compose laisse app-cle), puis vérifie qu'il ne reste rien.
supprimer_projet() {
  # Un conteneur en pause (étape 7) ne s'arrête pas proprement : on le réveille d'abord, sans rien exiger de cette commande.
  dc --profile cle unpause app > /dev/null 2>&1
  dc --profile cle down -v --remove-orphans > "$dossier/arret" 2>&1 || { cat "$dossier/arret" >&2; return 1; }
  # Un démon arrêté ne doit pas passer pour « rien ne reste ».
  reste="$(restes)" || { echo "docker n'a pas répondu : impossible de vérifier ce qui reste du projet." >&2; return 1; }
  [ -z "$reste" ] || { echo "$reste" >&2; return 1; }
}

echec() {
  echo "ÉCHEC : $1" >&2
  shift
  for ligne in "$@"; do
    echo "  $ligne" >&2
  done
  exit 1
}

verifier() {
  [ "$3" = "$2" ] || echec "$1" "attendu : $2" "reçu    : $3"
  echo "OK : $1 -> $2"
}

# Arrête les abonnés et les processus lancés en arrière-plan (« wait » dans un bloc : le message « Terminated » du shell est perdu).
arreter_arriere_plan() {
  for pid in $pids; do
    kill "$pid" > /dev/null 2>&1
  done
  for pid in $pids; do
    { wait "$pid"; } > /dev/null 2>&1
  done
  pids=""
}

# Un processus terminé n'a plus à être arrêté (et son numéro pourrait être repris par un autre).
oublier_pid() {
  restant=""
  for pid in $pids; do
    [ "$pid" = "$1" ] || restant="$restant $pid"
  done
  pids="$restant"
}

# Le code de sortie reste celui du script, sauf si le nettoyage échoue après un succès.
nettoyer() {
  code=$?
  # Si un signal est tombé pendant une commande redirigée vers un fichier, les messages iraient dans ce fichier.
  exec >&3 2>&3
  # Un second Ctrl+C n'interrompt pas le nettoyage.
  trap '' INT TERM HUP
  trap - EXIT
  arreter_arriere_plan
  if [ "$demarre" = oui ]; then
    if [ "$code" -ne 0 ]; then
      echo "--- journaux du site (dernières lignes)" >&2
      dc --profile cle logs --no-color --no-log-prefix --tail 25 app app-cle >&2 2>&1
    fi
    if [ "${VERIF_GARDER:-}" = 1 ]; then
      echo "VERIF_GARDER=1 : le projet « $projet » est gardé. Pour tout supprimer : docker compose -p $projet --profile cle down -v --remove-orphans" >&2
    else
      supprimer_projet \
        || { echo "ÉCHEC : il reste des éléments du projet « $projet » (listés ci-dessus) : docker compose -p $projet --profile cle down -v --remove-orphans" >&2; [ "$code" -ne 0 ] || code=1; }
    fi
  fi
  rm -rf "$dossier"
  exit "$code"
}
trap nettoyer EXIT
trap 'exit 130' INT
trap 'exit 143' TERM
trap 'exit 129' HUP

for outil in docker curl jq awk od perl openssl; do
  command -v "$outil" > /dev/null || echec "« $outil » est introuvable : installez-le."
done

aleatoire() {
  od -An -N16 -tx1 /dev/urandom | tr -d ' \n'
}

# Un port libre de 127.0.0.1 entre 18000 et 18999 : le site l'écoute, et DEFAULT_URI le suit.
port_libre() {
  for _ in 1 2 3 4 5 6 7 8 9 10 11 12 13 14 15 16 17 18 19 20; do
    candidat=$((18000 + $(od -An -N2 -tu2 /dev/urandom | tr -d ' ') % 1000))
    if ! (exec 4<> "/dev/tcp/127.0.0.1/$candidat") 2> /dev/null; then
      echo "$candidat"
      return 0
    fi
  done
  return 1
}

# L'heure en secondes avec trois décimales (bash 3.2 n'a pas EPOCHREALTIME).
maintenant() {
  perl -MTime::HiRes=time -e 'printf "%.3f\n", time'
}

# Un nombre est-il inférieur à une borne ? (awk : bash 3.2 ne calcule pas en décimal.)
moins_de() {
  awk -v a="$1" -v b="$2" 'BEGIN { exit !(a < b) }'
}

# fin_phase <nom> <instant de départ en $SECONDS> : garde la durée pour le bilan final.
fin_phase() {
  durees="$durees$1;$((SECONDS - $2))
"
}

etape_jouee() {
  case " $etapes " in
    *" $1 "*) return 0 ;;
    *) return 1 ;;
  esac
}

sql() {
  dc exec -T database psql -U app -d app -v ON_ERROR_STOP=1 -qtA -c "$1"
}

# -- HTTP : de vraies sessions (un fichier de cookies par membre), avec l'en-tête Origin d'un navigateur.
# get <jar> <chemin>  -> $statut, $entetes (fichier), $corps (fichier)
# post <jar> <chemin> <champ=valeur>...  -> idem, sans suivre la redirection
get() {
  jar="$1"
  chemin="$2"
  statut="$(curl --silent --show-error --max-time 30 --cookie "$jar" --cookie-jar "$jar" \
    --dump-header "$dossier/entetes" --output "$dossier/corps" --write-out '%{http_code}' "$site$chemin")" \
    || echec "GET $chemin : curl a échoué (code $?)."
}

post() {
  jar="$1"
  chemin="$2"
  shift 2
  arguments=()
  for champ in "$@"; do
    arguments+=(--data-urlencode "$champ")
  done
  statut="$(curl --silent --show-error --max-time 30 --cookie "$jar" --cookie-jar "$jar" --header "Origin: $site" \
    --dump-header "$dossier/entetes" --output "$dossier/corps" --write-out '%{http_code}' \
    "${arguments[@]}" "$site$chemin")" \
    || echec "POST $chemin : curl a échoué (code $?)."
}

# La valeur d'un champ caché de la dernière page lue : champ <nom>
champ() {
  sed -n 's/.*name="'"$(printf '%s' "$1" | sed 's/[][]/\\&/g')"'"[^>]*value="\([^"]*\)".*/\1/p' "$dossier/corps" | head -n 1
}

# L'en-tête Location de la dernière réponse, sans l'adresse du site : « /arbitre/matchs/12 ».
emplacement() {
  sed -n 's/^[Ll]ocation: *\([^[:cntrl:]]*\).*/\1/p' "$dossier/entetes" | head -n 1 | sed "s|^$site||"
}

decoder() {
  sed "s/&#039;/'/g; s/&amp;/\&/g; s/&quot;/\"/g; s/&lt;/</g; s/&gt;/>/g"
}

# Le texte du message flash <success|warning|error> de la dernière page lue, sans balise ni libellé « Erreur : » ou « Attention : ».
flash() {
  grep -o '<p class="flash flash-'"$1"'"[^>]*>.*</p>' "$dossier/corps" | sed 's/<[^>]*>//g; s/^ *Erreur : *//; s/^ *Attention : *//' | decoder | head -n 1
}

# La valeur d'un cookie du fichier de cookies de curl (les cookies HttpOnly y portent le préfixe #HttpOnly_ : le nom reste le 6e champ).
cookie() {
  awk -v nom="$2" '$6 == nom { print $7 }' "$1" | head -n 1
}

# connecter <jar> <email> <mot de passe>
connecter() {
  rm -f "$1"
  get "$1" /connexion
  [ "$statut" = 200 ] || echec "page de connexion de $2" "attendu : 200" "reçu    : $statut"
  jeton="$(champ _csrf_token)"
  [ -n "$jeton" ] || echec "le jeton de la page de connexion est introuvable."
  post "$1" /connexion "_username=$2" "_password=${3:-$mot_de_passe}" "_csrf_token=$jeton"
  [ "$statut" = 302 ] && [ "$(emplacement)" = / ] \
    || echec "connexion de $2" "attendu : 302 vers /" "reçu    : $statut vers $(emplacement)"
}

# page_arbitre <jar> <id du match> -> $version_vue, $jeton_score (le formulaire de la page de saisie)
page_arbitre() {
  get "$1" "/arbitre/matchs/$2"
  [ "$statut" = 200 ] || echec "page de saisie du match $2" "attendu : 200" "reçu    : $statut"
  version_vue="$(champ version)"
  jeton_score="$(champ _token)"
  [ -n "$version_vue" ] && [ -n "$jeton_score" ] || echec "la page de saisie du match $2 n'a ni version ni jeton."
}

# saisir <jar> <id> <action> <version> <jeton> -> $statut, $duree_saisie (secondes) ; laisse la redirection dans les en-têtes
saisir() {
  resultat="$(curl --silent --show-error --max-time 30 --cookie "$1" --cookie-jar "$1" --header "Origin: $site" \
    --dump-header "$dossier/entetes" --output "$dossier/corps" --write-out '%{http_code} %{time_total}' \
    --data-urlencode "version=$4" --data-urlencode "_token=$5" "$site/arbitre/matchs/$2/$3")" \
    || echec "POST $3 sur le match $2 : curl a échoué (code $?)."
  statut="${resultat%% *}"
  duree_saisie="${resultat##* }"
}

# Les trois chiffres du match, d'un coup : « domicile extérieur version ».
etat_match() {
  sql "SELECT home_score || ' ' || away_score || ' ' || version FROM game WHERE id = $1"
}

journal_match() {
  sql "SELECT count(*) FROM score_entry WHERE game_id = $1"
}

# -- Le hub : de vrais abonnés (curl, flux ouvert), un fichier par abonné.
# abonner <nom> <jeton du cookie ou -> <sujet>... -> lance l'abonné, attend que le hub ait répondu. Fichiers : abonne-<nom>.flux et .entetes
abonner() {
  nom="$1"
  jeton_abonne="$2"
  shift 2
  arguments=(--silent --show-error --no-buffer --max-time 170 --get --dump-header "$dossier/abonne-$nom.entetes" --output "$dossier/abonne-$nom.flux")
  [ "$jeton_abonne" = - ] || arguments+=(--header "Cookie: $nom_cookie=$jeton_abonne")
  for sujet in "$@"; do
    # Protocole 1.0 : « match » (un motif d'adresse), et non « topic ».
    arguments+=(--data-urlencode "match=$sujet")
  done
  : > "$dossier/abonne-$nom.flux"
  curl "${arguments[@]}" "$site_hub/.well-known/mercure" &
  pids="$pids $!"
  depart=$SECONDS
  until grep -q '^HTTP/[0-9.]* 200' "$dossier/abonne-$nom.entetes" 2> /dev/null; do
    [ $((SECONDS - depart)) -lt 10 ] || echec "l'abonné « $nom » n'est pas connecté au hub" "attendu : une réponse 200 en moins de 10 secondes" "reçu    : $(cat "$dossier/abonne-$nom.entetes" 2> /dev/null)"
    sleep 0.1
  done
}

# Le nombre de messages reçus par un abonné : $flux_n
compter_flux() {
  flux_n="$(grep -c '^id:' "$dossier/abonne-$1.flux" 2> /dev/null)"
  flux_n="${flux_n:-0}"
}

# attendre_flux <nom> <nombre au moins> <secondes au plus>
attendre_flux() {
  depart=$SECONDS
  while compter_flux "$1"; [ "$flux_n" -lt "$2" ]; do
    [ $((SECONDS - depart)) -lt "$3" ] || echec "messages reçus par l'abonné « $1 »" "attendu : $2 en moins de $3 secondes" "reçu    : $flux_n"
    sleep 0.1
  done
}

# Les versions des messages « score-<id> » ou « panel-<id> » reçus par un abonné, une par ligne, dans l'ordre d'arrivée.
versions_recues() {
  sed -n 's/.*<turbo-stream[^>]*target="'"$2-$3"'"[^>]*data-version="\([0-9][0-9]*\)".*/\1/p' "$dossier/abonne-$1.flux"
}

# Les scores « 3 - 1 » des messages « score » reçus par un abonné, dans l'ordre d'arrivée.
scores_recus() {
  grep -o 'score-value">[0-9]* - [0-9]*' "$dossier/abonne-$1.flux" | sed 's/.*">//'
}

# Un abonné ne doit jamais avoir lu le nom d'un arbitre.
sans_nom_d_arbitre() {
  ! grep -qF -e 'Karim' -e 'Benali' -e 'Léa' -e 'Moreau' -e 'karim@' -e 'lea@' "$dossier/abonne-$1.flux"
}

# Un jeton de publication Mercure (protocole 1.0, jeton d'accès RFC 9068, HS256) signé avec la clé du hub :
# jeton_publication <émetteur>. L'audience est l'adresse du hub telle que cette requête la désigne : le hub la déduit de la requête.
jeton_publication() {
  base64url() { openssl base64 -A | tr '+/' '-_' | tr -d '='; }
  maintenant_entier="$(date +%s)"
  entete="$(printf '%s' '{"alg":"HS256","typ":"at+jwt"}' | base64url)"
  charge="$(printf '{"iss":"%s","aud":"%s/.well-known/mercure","sub":"app","client_id":"app","iat":%s,"exp":%s,"jti":"verifier-direct","authorization_details":[{"type":"https://mercure.rocks/authorization-detail","actions":["publish"],"topics":[{"match":"*"}]}]}' \
    "$1" "$site_hub" "$maintenant_entier" "$((maintenant_entier + 300))" | base64url)"
  signature="$(printf '%s' "$entete.$charge" | openssl dgst -sha256 -hmac "$MERCURE_JWT_SECRET" -binary | base64url)"
  echo "$entete.$charge.$signature"
}

# publier_au_hub <jeton ou -> -> $statut. Publie un message sur un sujet que personne n'écoute.
publier_au_hub() {
  arguments=()
  [ "$1" = - ] || arguments+=(--header "Authorization: Bearer $1")
  statut="$(curl --silent --show-error --max-time 10 --output /dev/null --write-out '%{http_code}' \
    ${arguments[@]+"${arguments[@]}"} --data-urlencode 'topic=https://scores.example/verifier-direct/personne' --data-urlencode 'data=essai' \
    "$site_hub/.well-known/mercure")" || echec "publication directe au hub : curl a échoué (code $?)."
}

# Dix sessions distinctes : cinq de Karim, cinq de Léa. Une session PHP met en file ses propres requêtes, et le cookie de session est
# ce qui distingue deux arbitres pour le serveur : dix saisies simultanées demandent dix sessions.
sessions_dix() {
  sessions=""
  for numero in 1 2 3 4 5 6 7 8 9 10; do
    if [ $((numero % 2)) -eq 1 ]; then
      connecter "$dossier/session$numero" karim@example.com
    else
      connecter "$dossier/session$numero" lea@example.com
    fi
    sessions="$sessions session$numero"
  done
  # Dix sessions, dix identifiants différents.
  distinctes="$(for session in $sessions; do cookie "$dossier/$session" PHPSESSID; done | sort -u | wc -l | tr -d ' ')"
  verifier "sessions distinctes" 10 "$distinctes"
}

# Le plus grand nombre de requêtes POST d'un match en cours en même temps, d'après le journal d'accès du serveur (début = fin - durée).
concurrence_saisies() {
  dc logs --no-color --no-log-prefix app 2> /dev/null | jq -R 'fromjson? // empty' \
    | jq -s --arg uri "^/arbitre/matchs/$1/but-" '
      [ .[] | select((.logger // "") | startswith("http.log.access")) | select(.request.method == "POST" and (.request.uri | test($uri)))
        | {debut: (.ts - .duration), fin: .ts} ]
      | [ .[] | ({t: .debut, d: 1}, {t: .fin, d: -1}) ] | sort_by(.t, .d)
      | reduce .[] as $e ({en_cours: 0, max: 0}; .en_cours += $e.d | .max = ([.max, .en_cours] | max)) | .max'
}

# ============================================================================================================
echo "== Préparation =="
APP_PORT="$(port_libre)" || echec "aucun port libre entre 18000 et 18999."
APP_SECRET="$(aleatoire)"
MERCURE_JWT_SECRET="$(aleatoire)$(aleatoire)"
MERCURE_JWT_SECRET_AUTRE="$(aleatoire)$(aleatoire)"
export APP_PORT APP_SECRET MERCURE_JWT_SECRET MERCURE_JWT_SECRET_AUTRE COMPOSE_PROJECT_NAME="$projet"
site="http://127.0.0.1:$APP_PORT"
site_hub="$site"

restes_au_depart="$(restes)" || echec "docker n'a pas répondu : impossible de savoir s'il reste un projet précédent."
if [ -n "$restes_au_depart" ]; then
  echo "Un lancement précédent a laissé le projet Compose « $projet » (le seul de ce script ; votre projet de développement n'est pas touché) : suppression de ses conteneurs et de ses volumes."
  demarre=oui
  supprimer_projet || echec "le projet « $projet » n'a pas pu être supprimé (restes listés ci-dessus)."
fi
demarre=oui

phase=$SECONDS
dc build app > "$dossier/construction" 2>&1 || { tail -n 30 "$dossier/construction" >&2; echec "l'image n'a pas pu être construite."; }
fin_phase "construction de l'image" "$phase"
echo "OK : image construite en $((SECONDS - phase)) s"

phase=$SECONDS
dc up -d --wait --wait-timeout 180 database app > "$dossier/demarrage" 2>&1 || { cat "$dossier/demarrage" >&2; echec "la base et le site n'ont pas démarré."; }
echo "OK : base et site démarrés en $((SECONDS - phase)) s, projet « $projet », site sur $site"

dc exec -T app php bin/console doctrine:migrations:migrate --no-interaction > "$dossier/migrations" 2>&1 \
  || { cat "$dossier/migrations" >&2; echec "les migrations ont échoué."; }
# orm-fixtures est un paquet de dev, absent des bundles de prod : les données de démonstration se chargent avec le noyau de dev, dans
# le même conteneur, sur la même base.
dc exec -T -e APP_ENV=dev -e APP_DEBUG=1 app php bin/console doctrine:fixtures:load --no-interaction > "$dossier/fixtures" 2>&1 \
  || { cat "$dossier/fixtures" >&2; echec "les données de démonstration n'ont pas pu être chargées."; }
verifier "membres chargés" 3 "$(sql 'SELECT count(*) FROM member')"
verifier "matchs chargés" 5 "$(sql 'SELECT count(*) FROM game')"
fin_phase "démarrage, migrations et données" "$phase"

lyon="$(sql "SELECT id FROM game WHERE home_team = 'Lyon'")"
racing="$(sql "SELECT id FROM game WHERE home_team LIKE 'Racing%'")"
[ -n "$lyon" ] && [ -n "$racing" ] || echec "les matchs Lyon et Racing sont introuvables."
verifier "Lyon - Nantes est en cours" live "$(sql "SELECT status FROM game WHERE id = $lyon")"
verifier "Racing - Saint-Étienne est en cours" live "$(sql "SELECT status FROM game WHERE id = $racing")"
nom_cookie="$(dc exec -T app printenv MERCURE_COOKIE_NAME)" && [ -n "$nom_cookie" ] || echec "MERCURE_COOKIE_NAME est introuvable dans le conteneur."
emetteur="$(dc exec -T app printenv MERCURE_JWT_ISSUER)" && [ -n "$emetteur" ] || echec "MERCURE_JWT_ISSUER est introuvable dans le conteneur."
nom_cookie="${nom_cookie%$'\r'}"
emetteur="${emetteur%$'\r'}"

echo "== 0. La prod est la prod =="
verifier "APP_ENV du site" prod "$(dc exec -T app printenv APP_ENV | tr -d '\r')"
verifier "APP_DEBUG du site" 0 "$(dc exec -T app printenv APP_DEBUG | tr -d '\r')"
get "$dossier/anonyme" /connexion
verifier "page de connexion" 200 "$statut"
grep -qi '^x-debug-token' "$dossier/entetes" && echec "X-Debug-Token en prod" "attendu : aucun en-tête de profileur" "reçu    : présent"
echo "OK : aucun en-tête du profileur"
get "$dossier/anonyme" /cette-page-n-existe-pas
grep -q 'Exception\|Stack Trace' "$dossier/corps" && echec "page 404 en prod" "attendu : la page d'erreur du site" "reçu    : une page de debug"
verifier "page inconnue d'un anonyme" 404 "$statut"
echo "OK : la page 404 est celle du site, sans trace de debug"

# ============================================================================================================
if etape_jouee 1; then
phase=$SECONDS
echo "== 1. La prod refuse la clé Mercure de développement =="
# La clé de dev et celle de la recette sont publiques ; une clé vide ou courte ne protège rien. Chaque essai démarre un conteneur à
# part (sans la base) : « true » remplace la commande du serveur, le contrôle de l'entrée a lieu avant.
cle_dev="$(sed -n 's/^MERCURE_JWT_SECRET=\(.*\)$/\1/p' .env | head -n 1)"
[ -n "$cle_dev" ] || echec "la clé de développement est introuvable dans .env."
refuser() {
  # refuser <libellé> <clé> <extrait attendu du message>
  if dc run --rm --no-deps -T -e "MERCURE_JWT_SECRET=$2" app true > "$dossier/refus" 2>&1; then
    echec "démarrage de prod avec $1" "attendu : refus" "reçu    : le conteneur a démarré"
  fi
  grep -q 'démarrage en prod refusé' "$dossier/refus" || echec "message du refus ($1)" "attendu : « démarrage en prod refusé »" "reçu    : $(cat "$dossier/refus")"
  grep -qF "$3" "$dossier/refus" || echec "raison du refus ($1)" "attendu : « $3 »" "reçu    : $(cat "$dossier/refus")"
  # Le message ne répète jamais la clé.
  [ -z "$2" ] || ! grep -qF -- "$2" "$dossier/refus" || echec "message du refus ($1)" "attendu : sans la clé" "reçu    : la clé y figure"
  echo "OK : la prod refuse de démarrer avec $1"
}
refuser "la clé de développement" "$cle_dev" "vaut la clé de développement"
refuser "la clé de la recette de mercure-bundle" '!ChangeThisMercureHubJWTSecretKey!' "vaut la clé de développement"
refuser "une clé vide" "" "MERCURE_JWT_SECRET est vide"
refuser "une clé de 31 octets" "0123456789012345678901234567890" "moins de 32 octets"
# Le témoin : le même conteneur démarre avec la bonne clé ; sans lui, les refus ci-dessus pourraient venir d'ailleurs.
dc run --rm --no-deps -T app true > "$dossier/accepte" 2>&1 || { cat "$dossier/accepte" >&2; echec "démarrage de prod avec la bonne clé" "attendu : le conteneur démarre" "reçu    : refus"; }
echo "OK : avec la clé tirée au hasard, le même conteneur démarre"
fin_phase "étape 1" "$phase"
fi

# ============================================================================================================
if etape_jouee 2; then
phase=$SECONDS
echo "== 2. Flux public : le score arrive, sans nom d'arbitre =="
connecter "$dossier/karim" karim@example.com
abonner public-tous - "https://scores.example/matchs"
abonner public-match - "https://scores.example/matchs/$lyon"
read -r domicile exterieur version_avant <<EOF
$(etat_match "$lyon")
EOF
journal_avant="$(journal_match "$lyon")"
page_arbitre "$dossier/karim" "$lyon"
verifier "version affichée et version en base" "$version_avant" "$version_vue"
saisir "$dossier/karim" "$lyon" but-domicile "$version_vue" "$jeton_score"
verifier "saisie de Karim : réponse" "303 /arbitre/matchs/$lyon" "$statut $(emplacement)"
get "$dossier/karim" "/arbitre/matchs/$lyon"
verifier "saisie de Karim : message" "Enregistré. Le match est « En cours », le score est de $((domicile + 1)) - $exterieur." "$(flash success)"
verifier "pas d'avertissement de publication" "" "$(flash warning)"
attendre_flux public-tous 1 10
attendre_flux public-match 1 10
for abonne in public-tous public-match; do
  verifier "$abonne : messages reçus" 1 "$(compter_flux $abonne; echo "$flux_n")"
  verifier "$abonne : version du score" "$((version_avant + 1))" "$(versions_recues $abonne score "$lyon" | tr '\n' ' ' | sed 's/ $//')"
  verifier "$abonne : score reçu" "$((domicile + 1)) - $exterieur" "$(scores_recus $abonne | tr '\n' ' ' | sed 's/ $//')"
  sans_nom_d_arbitre "$abonne" || echec "message public reçu par $abonne" "attendu : aucun nom d'arbitre" "reçu    : $(cat "$dossier/abonne-$abonne.flux")"
  grep -q 'panel-' "$dossier/abonne-$abonne.flux" && echec "message public reçu par $abonne" "attendu : aucun panneau de saisie" "reçu    : un panneau"
done
echo "OK : le score arrive aux deux abonnés anonymes, sans le nom d'un arbitre ni le panneau de saisie"
verifier "score en base" "$((domicile + 1)) $exterieur $((version_avant + 1))" "$(etat_match "$lyon")"
verifier "lignes de journal ajoutées" 1 "$(($(journal_match "$lyon") - journal_avant))"
arreter_arriere_plan
fin_phase "étape 2" "$phase"
fi

# ============================================================================================================
if etape_jouee 3; then
phase=$SECONDS
echo "== 3. Canal privé : l'arbitre reçoit le journal, l'anonyme non =="
connecter "$dossier/karim" karim@example.com
connecter "$dossier/lea" lea@example.com
connecter "$dossier/nina" nina@example.com
# Nina est membre, sans le rôle d'arbitre ; un anonyme est envoyé à la connexion.
get "$dossier/nina" "/arbitre/matchs/$lyon"
verifier "Nina (sans le rôle d'arbitre) ouvre la page de saisie" 403 "$statut"
verifier "Nina n'a pas reçu de jeton de hub" "" "$(cookie "$dossier/nina" "$nom_cookie")"
get "$dossier/anonyme" "/arbitre/matchs/$lyon"
verifier "un anonyme ouvre la page de saisie" "302 /connexion" "$statut $(emplacement)"
# Léa ouvre la page de saisie : le serveur lui pose le cookie du jeton d'abonné.
page_arbitre "$dossier/lea" "$lyon"
jeton_lea="$(cookie "$dossier/lea" "$nom_cookie")"
[ -n "$jeton_lea" ] || echec "le cookie « $nom_cookie » de Léa" "attendu : posé par la page de saisie" "reçu    : absent (le hub et Symfony lisent-ils le même nom de cookie ?)"
echo "OK : la page de saisie de Léa pose le cookie $nom_cookie"

sujet_public="https://scores.example/matchs/$lyon"
sujet_prive="https://scores.example/matchs/$lyon/arbitrage"
abonner arbitre "$jeton_lea" "$sujet_public" "$sujet_prive"
abonner anonyme-deux - "$sujet_public" "$sujet_prive"
abonner anonyme-prive - "$sujet_prive"
read -r domicile exterieur version_avant <<EOF
$(etat_match "$lyon")
EOF
page_arbitre "$dossier/karim" "$lyon"
saisir "$dossier/karim" "$lyon" but-exterieur "$version_vue" "$jeton_score"
verifier "saisie de Karim : réponse" "303 /arbitre/matchs/$lyon" "$statut $(emplacement)"

attendre_flux arbitre 2 10
# Le témoin positif : l'anonyme abonné aux deux sujets reçoit le message public suivant. Sans lui, « il n'a pas reçu le panneau »
# pourrait vouloir dire « il n'était pas connecté ».
attendre_flux anonyme-deux 1 10
# Le hub a servi l'arbitre ; on laisse à l'anonyme le temps de recevoir un panneau qu'il n'aurait pas dû recevoir.
sleep 2
verifier "l'arbitre : messages reçus (le score et le panneau)" 2 "$(compter_flux arbitre; echo "$flux_n")"
verifier "l'arbitre : version du score" "$((version_avant + 1))" "$(versions_recues arbitre score "$lyon" | tr '\n' ' ' | sed 's/ $//')"
verifier "l'arbitre : version du panneau" "$((version_avant + 1))" "$(versions_recues arbitre panel "$lyon" | tr '\n' ' ' | sed 's/ $//')"
grep -qF 'Karim Benali' "$dossier/abonne-arbitre.flux" || echec "le panneau reçu par l'arbitre" "attendu : le journal, avec le nom de Karim Benali" "reçu    : $(cat "$dossier/abonne-arbitre.flux")"
echo "OK : l'arbitre reçoit le journal, avec le nom de l'arbitre qui a saisi"
verifier "l'anonyme abonné aux deux sujets : messages reçus (le score seulement)" 1 "$(compter_flux anonyme-deux; echo "$flux_n")"
grep -q 'target="score-' "$dossier/abonne-anonyme-deux.flux" || echec "le message reçu par l'anonyme" "attendu : le score public" "reçu    : $(cat "$dossier/abonne-anonyme-deux.flux")"
grep -q 'panel-' "$dossier/abonne-anonyme-deux.flux" && echec "l'anonyme abonné au sujet privé" "attendu : aucun panneau" "reçu    : un panneau"
sans_nom_d_arbitre anonyme-deux || echec "le message reçu par l'anonyme" "attendu : aucun nom d'arbitre" "reçu    : $(cat "$dossier/abonne-anonyme-deux.flux")"
verifier "l'anonyme abonné au seul sujet privé : messages reçus" 0 "$(compter_flux anonyme-prive; echo "$flux_n")"
echo "OK : l'anonyme abonné au sujet privé n'a rien reçu, alors que l'abonné public voisin a reçu le message public"
verifier "score en base" "$domicile $((exterieur + 1)) $((version_avant + 1))" "$(etat_match "$lyon")"

# Publier : seul le jeton de l'application le permet. Le jeton de Léa est valable (il vient de lui ouvrir le sujet privé) : le refus
# vient de ses droits, pas du jeton.
publier_au_hub -
verifier "publier sans jeton" 401 "$statut"
publier_au_hub "$jeton_lea"
verifier "publier avec le jeton d'un arbitre" 403 "$statut"
publier_au_hub "$(jeton_publication "$emetteur")"
verifier "publier avec le jeton de l'application (le témoin)" 200 "$statut"
publier_au_hub "$(jeton_publication https://autre.example)"
verifier "publier avec un jeton d'un autre émetteur" 401 "$statut"
arreter_arriere_plan
fin_phase "étape 3" "$phase"
fi

# ============================================================================================================
if etape_jouee 4; then
phase=$SECONDS
echo "== 4. Dix saisies de la même version, dix sessions, toutes en attente du même verrou =="
sessions_dix
abonner un-seul - "https://scores.example/matchs/$racing"
read -r domicile exterieur version_avant <<EOF
$(etat_match "$racing")
EOF
journal_avant="$(journal_match "$racing")"
# Les dix sessions lisent la page : même version, même jeton (sans état, le même pour tous).
: > "$dossier/dix.conf"
for session in $sessions; do
  jar="$dossier/$session"
  page_arbitre "$jar" "$racing"
  [ "$version_vue" = "$version_avant" ] || echec "version lue par $session" "attendu : $version_avant" "reçu    : $version_vue"
  {
    # « next » sépare les requêtes : il en faut neuf, pas dix.
    [ ! -s "$dossier/dix.conf" ] || printf 'next\n'
    printf 'url = "%s/arbitre/matchs/%s/but-domicile"\n' "$site" "$racing"
    printf 'header = "Origin: %s"\n' "$site"
    # Le cookie est écrit dans l'en-tête de chaque requête, pas lu par « cookie = » : en mode parallèle, curl partage son moteur de
    # cookies entre les transferts, et une session prendrait la place d'une autre.
    printf 'header = "Cookie: PHPSESSID=%s"\n' "$(cookie "$jar" PHPSESSID)"
    printf 'data-urlencode = "version=%s"\n' "$version_vue"
    printf 'data-urlencode = "_token=%s"\n' "$jeton_score"
    printf 'dump-header = "%s"\n' "$dossier/dix-$session"
    printf 'output = "/dev/null"\n'
  } >> "$dossier/dix.conf"
done

# Une saisie en cours tient le verrou du match : les dix requêtes arrivent, passent la connexion (donc ouvrent la base) et attendent.
signal="/tmp/verifier-direct-$(aleatoire)"
dc exec -T app php -r 'require "/app/vendor/autoload.php"; $verrou = (new Symfony\Component\Lock\LockFactory(new Symfony\Component\Lock\Store\FlockStore()))->createLock("scores-game-".$argv[1]); $verrou->acquire(true); echo "TENU\n"; for ($i = 0; $i < 3000 && !file_exists($argv[2]); ++$i) { usleep(10000); } $verrou->release();' "$racing" "$signal" > "$dossier/verrou" 2>&1 &
pids="$pids $!"
depart=$SECONDS
until grep -q TENU "$dossier/verrou"; do
  [ $((SECONDS - depart)) -lt 20 ] || echec "le verrou du match $racing n'a pas été pris" "reçu : $(cat "$dossier/verrou")"
  sleep 0.1
done
# Lit le nombre de connexions des applications à la base dans $connexions. Pas de $(...) : un échec de psql, ou une réponse qui n'est
# pas un nombre, arrête le script (dans un sous-shell, « echec » ne ferait que sortir de lui, et l'attente se terminerait comme réussie).
lire_connexions() {
  connexions="$(sql "SELECT count(*) FROM pg_stat_activity WHERE datname = 'app' AND client_addr IS NOT NULL")" ||
    echec "le nombre de connexions à la base n'a pas pu être lu (psql a échoué)." "Voir : docker compose -p $projet logs database"
  case "$connexions" in
    '' | *[!0-9]*) echec "le nombre de connexions à la base n'est pas un nombre." "reçu : « $connexions »" ;;
  esac
}
lire_connexions
avant_connexions=$connexions
curl --silent --show-error --max-time 60 --parallel --parallel-immediate --parallel-max 10 --config "$dossier/dix.conf" > "$dossier/dix.sortie" 2>&1 &
curl_dix=$!
pids="$pids $curl_dix"
depart=$SECONDS
lire_connexions
while [ "$connexions" -lt $((avant_connexions + 10)) ]; do
  [ $((SECONDS - depart)) -lt 20 ] || echec "les dix requêtes en attente du verrou" "attendu : dix connexions à la base (dix requêtes passées en même temps dans PHP, donc dix fils FrankenPHP libres)" \
    "reçu    : $((connexions - avant_connexions))" "Si #[Lock] manque sur RefereeController::apply(), aucune requête n'attend : elles passent toutes tout de suite." \
    "Voir : docker compose -p $projet logs app"
  sleep 0.2
  lire_connexions
done
echo "OK : dix requêtes sont dans PHP en même temps, en attente du verrou ($((connexions - avant_connexions)) connexions à la base de plus)"
# Tant que le verrou est tenu, aucune ne répond.
for session in $sessions; do
  [ ! -s "$dossier/dix-$session" ] || echec "réponse de $session à la saisie, verrou tenu" "attendu : aucune (la saisie attend le verrou)" "reçu    : $(head -n 1 "$dossier/dix-$session")" \
    "Si #[Lock] manque sur RefereeController::apply(), rien n'attend."
done
echo "OK : aucune saisie n'a répondu tant que le verrou était tenu"
dc exec -T app touch "$signal" || echec "le verrou n'a pas pu être relâché."
wait "$curl_dix" || echec "les dix saisies simultanées : curl a échoué (code $?)." "$(cat "$dossier/dix.sortie")"
oublier_pid "$curl_dix"

reussites=0
refus=0
for session in $sessions; do
  code="$(sed -n '1s/^HTTP\/[0-9.]* \([0-9]*\).*/\1/p' "$dossier/dix-$session")"
  destination="$(sed -n 's/^[Ll]ocation: *\([^[:cntrl:]]*\).*/\1/p' "$dossier/dix-$session" | head -n 1 | sed "s|^$site||")"
  [ "$code $destination" = "303 /arbitre/matchs/$racing" ] || echec "réponse de $session à la saisie du match $racing" "attendu : 303 /arbitre/matchs/$racing" "reçu    : $code $destination"
  get "$dossier/$session" "/arbitre/matchs/$racing"
  message="$(flash success)$(flash error)"
  case "$message" in
    "Enregistré. Le match est « En cours », le score est de $((domicile + 1)) - $exterieur.")
      reussites=$((reussites + 1))
      ;;
    "Le score a changé entre-temps : il est maintenant de $((domicile + 1)) - $exterieur. Rien n'a été enregistré.")
      refus=$((refus + 1))
      ;;
    *)
      echec "message de $session après la saisie du match $racing" "attendu : le but enregistré, ou le refus avec le score actuel ($((domicile + 1)) - $exterieur)" "reçu    : $message"
      ;;
  esac
done
verifier "buts enregistrés sur dix saisies" 1 "$reussites"
verifier "saisies refusées sur dix" 9 "$refus"
verifier "score et version en base" "$((domicile + 1)) $exterieur $((version_avant + 1))" "$(etat_match "$racing")"
verifier "lignes de journal ajoutées" 1 "$(($(journal_match "$racing") - journal_avant))"
attendre_flux un-seul 1 10
# « Un seul » ne se prouve qu'après avoir laissé au hub le temps de se tromper.
sleep 2
verifier "messages publics reçus pour le match $racing" 1 "$(compter_flux un-seul; echo "$flux_n")"
verifier "version du message public" "$((version_avant + 1))" "$(versions_recues un-seul score "$racing" | tr '\n' ' ' | sed 's/ $//')"
verifier "plus grand nombre de saisies en même temps, d'après le journal du serveur" 10 "$(concurrence_saisies "$racing")"
arreter_arriere_plan
fin_phase "étape 4" "$phase"
fi

# ============================================================================================================
if etape_jouee 5; then
phase=$SECONDS
echo "== 5. Dix sessions, deux buts chacune, en recommençant après un refus =="
sessions_dix
abonner ordre - "https://scores.example/matchs/$lyon"
read -r domicile exterieur version_avant <<EOF
$(etat_match "$lyon")
EOF
journal_avant="$(journal_match "$lyon")"
rm -f "$dossier/depart"
numero=0
pids_ouvriers=""
for session in $sessions; do
  numero=$((numero + 1))
  (
    # Chaque ouvrier a ses propres fichiers : get, post et champ écrivent dans $dossier.
    dossier="$dossier/ouvrier$numero"
    mkdir -p "$dossier"
    jar="$dossier/../$session"
    trouves=0
    refus_ouvrier=0
    essais=0
    page_arbitre "$jar" "$lyon"
    # Tous lisent la même version, puis partent ensemble : au moins neuf refus au premier tour.
    attente=$SECONDS
    while [ ! -e "$dossier/../depart" ]; do
      [ $((SECONDS - attente)) -lt 60 ] || echec "l'ouvrier $numero n'a jamais reçu le signal de départ."
      sleep 0.02
    done
    while [ "$trouves" -lt 2 ]; do
      essais=$((essais + 1))
      [ "$essais" -le 80 ] || echec "l'ouvrier $numero : $trouves but(s) marqué(s) en 80 essais."
      # Le premier but est pour le domicile, le second pour l'extérieur.
      if [ "$trouves" -eq 0 ]; then action=but-domicile; else action=but-exterieur; fi
      saisir "$jar" "$lyon" "$action" "$version_vue" "$jeton_score"
      [ "$statut $(emplacement)" = "303 /arbitre/matchs/$lyon" ] || echec "l'ouvrier $numero : réponse à la saisie" "attendu : 303 /arbitre/matchs/$lyon" "reçu    : $statut $(emplacement)"
      # La page suivante donne le message, et la version à jour pour l'essai suivant.
      page_arbitre "$jar" "$lyon"
      message="$(flash success)$(flash error)"
      case "$message" in
        "Enregistré."*) trouves=$((trouves + 1)) ;;
        "Le score a changé entre-temps"*) refus_ouvrier=$((refus_ouvrier + 1)) ;;
        *) echec "l'ouvrier $numero : message après la saisie" "attendu : le but enregistré, ou le refus" "reçu    : $message" ;;
      esac
    done
    echo "$trouves $refus_ouvrier $essais" > "$dossier/../resultat-$numero"
  ) &
  pids_ouvriers="$pids_ouvriers $!"
  pids="$pids $!"
done
# Les dix ouvriers ont lu la page : le signal part.
depart=$SECONDS
while [ "$(ls "$dossier"/ouvrier*/entetes 2> /dev/null | wc -l | tr -d ' ')" -lt 10 ]; do
  [ $((SECONDS - depart)) -lt 60 ] || echec "les dix ouvriers n'ont pas tous lu la page de saisie en 60 secondes."
  sleep 0.1
done
sleep 1
: > "$dossier/depart"
echecs=0
for pid_ouvrier in $pids_ouvriers; do
  wait "$pid_ouvrier" || echecs=$((echecs + 1))
  oublier_pid "$pid_ouvrier"
done
[ "$echecs" -eq 0 ] || echec "$echecs ouvrier(s) sur 10 en échec (message ci-dessus)."
total_buts=0
total_refus=0
for numero in 1 2 3 4 5 6 7 8 9 10; do
  read -r trouves refus_ouvrier essais < "$dossier/resultat-$numero"
  total_buts=$((total_buts + trouves))
  total_refus=$((total_refus + refus_ouvrier))
done
echo "OK : dix sessions, $total_buts buts enregistrés, $total_refus saisies refusées puis recommencées"
verifier "buts enregistrés (dix sessions, deux chacune)" 20 "$total_buts"
[ "$total_refus" -ge 9 ] || echec "saisies refusées" "attendu : au moins 9 (les dix premières partent de la même version)" "reçu    : $total_refus"
verifier "score et version en base" "$((domicile + 10)) $((exterieur + 10)) $((version_avant + 20))" "$(etat_match "$lyon")"
verifier "lignes de journal ajoutées" 20 "$(($(journal_match "$lyon") - journal_avant))"
attendre_flux ordre 20 15
sleep 2
verifier "messages publics reçus" 20 "$(compter_flux ordre; echo "$flux_n")"
attendus="$(awk -v a="$((version_avant + 1))" -v b="$((version_avant + 20))" 'BEGIN { for (i = a; i <= b; i++) printf "%s ", i }' | sed 's/ $//')"
verifier "versions reçues, dans l'ordre : strictement croissantes, sans trou ni doublon" "$attendus" "$(versions_recues ordre score "$lyon" | tr '\n' ' ' | sed 's/ $//')"
verifier "dernier score reçu et score en base" "$((domicile + 10)) - $((exterieur + 10))" "$(scores_recus ordre | tail -n 1)"
concurrence="$(concurrence_saisies "$lyon")"
echo "OK : jusqu'à $concurrence saisies en même temps, d'après le journal du serveur"
[ "$concurrence" -ge 5 ] || echec "saisies en même temps" "attendu : au moins 5 (sinon elles ont été servies à la file, et l'étape ne prouve rien)" "reçu    : $concurrence"
arreter_arriere_plan
fin_phase "étape 5" "$phase"
fi

# ============================================================================================================
if etape_jouee 6; then
phase=$SECONDS
echo "== 6. Soixante abonnés ouverts : les pages répondent en moins de 1 s =="
connecter "$dossier/karim" karim@example.com
connecter "$dossier/lea" lea@example.com
page_arbitre "$dossier/lea" "$lyon"
jeton_lea="$(cookie "$dossier/lea" "$nom_cookie")"
[ -n "$jeton_lea" ] || echec "le cookie « $nom_cookie » de Léa est absent."
# Quarante anonymes (vingt abonnés à tous les scores, vingt à ce match) et vingt arbitres abonnés aux deux sujets du match.
: > "$dossier/soixante.conf"
for numero in $(seq 1 60); do
  [ ! -s "$dossier/soixante.conf" ] || printf 'next\n' >> "$dossier/soixante.conf"
  {
    printf 'url = "%s/.well-known/mercure"\n' "$site"
    printf 'get\n'
    printf 'no-buffer\n'
    printf 'max-time = 170\n'
    printf 'dump-header = "%s/soixante-%s.entetes"\n' "$dossier" "$numero"
    printf 'output = "%s/soixante-%s.flux"\n' "$dossier" "$numero"
    if [ "$numero" -le 20 ]; then
      printf 'data-urlencode = "match=https://scores.example/matchs"\n'
    elif [ "$numero" -le 40 ]; then
      printf 'data-urlencode = "match=https://scores.example/matchs/%s"\n' "$lyon"
    else
      printf 'header = "Cookie: %s=%s"\n' "$nom_cookie" "$jeton_lea"
      printf 'data-urlencode = "match=https://scores.example/matchs/%s"\n' "$lyon"
      printf 'data-urlencode = "match=https://scores.example/matchs/%s/arbitrage"\n' "$lyon"
    fi
  } >> "$dossier/soixante.conf"
done
curl --silent --show-error --parallel --parallel-immediate --parallel-max 60 --config "$dossier/soixante.conf" > "$dossier/soixante.sortie" 2>&1 &
pids="$pids $!"
depart=$SECONDS
while [ "$(grep -l '^HTTP/[0-9.]* 200' "$dossier"/soixante-*.entetes 2> /dev/null | wc -l | tr -d ' ')" -lt 60 ]; do
  [ $((SECONDS - depart)) -lt 30 ] || echec "abonnés connectés au hub" "attendu : 60 réponses 200 en moins de 30 secondes" \
    "reçu    : $(grep -l '^HTTP/[0-9.]* 200' "$dossier"/soixante-*.entetes 2> /dev/null | wc -l | tr -d ' ')" "$(cat "$dossier/soixante.sortie")"
  sleep 0.2
done
echo "OK : soixante abonnés sont connectés au hub (quarante anonymes, vingt arbitres)"
plus_lente=0
for essai in 1 2 3 4 5; do
  for chemin in / "/matchs/$lyon" "/arbitre/matchs/$lyon"; do
    if [ "$chemin" = "/arbitre/matchs/$lyon" ]; then jar="$dossier/lea"; else jar="$dossier/anonyme"; fi
    duree="$(curl --silent --show-error --max-time 10 --cookie "$jar" --output /dev/null --write-out '%{http_code} %{time_total}' "$site$chemin")" || echec "GET $chemin : curl a échoué (code $?)."
    [ "${duree%% *}" = 200 ] || echec "GET $chemin avec soixante abonnés" "attendu : 200" "reçu    : ${duree%% *}"
    moins_de "${duree##* }" 1 || echec "durée de GET $chemin avec soixante abonnés" "attendu : moins de 1 seconde" "reçu    : ${duree##* } secondes"
    if moins_de "$plus_lente" "${duree##* }"; then plus_lente="${duree##* }"; fi
  done
done
echo "OK : quinze pages lues (accueil, match, saisie) avec soixante abonnés ouverts, la plus lente en $plus_lente s"
# Le témoin : les soixante sont de vrais abonnés, ils reçoivent le but suivant ; la saisie, elle aussi, reste rapide.
read -r domicile exterieur version_avant <<EOF
$(etat_match "$lyon")
EOF
page_arbitre "$dossier/karim" "$lyon"
saisir "$dossier/karim" "$lyon" but-domicile "$version_vue" "$jeton_score"
verifier "saisie de Karim avec soixante abonnés : réponse" "303 /arbitre/matchs/$lyon" "$statut $(emplacement)"
moins_de "$duree_saisie" 1 || echec "durée de la saisie avec soixante abonnés" "attendu : moins de 1 seconde" "reçu    : $duree_saisie secondes"
echo "OK : saisie en $duree_saisie s"
# Chaque abonné attend ses messages : un seul, le score public, pour les quarante anonymes ; deux, le score puis le panneau, pour les
# vingt arbitres (le score part avant le panneau : un arbitre qui a le premier n'a pas forcément le second).
depart=$SECONDS
while :; do
  recus=0
  for numero in $(seq 1 60); do
    attendus=1
    [ "$numero" -le 40 ] || attendus=2
    if [ "$(grep -c '^id:' "$dossier/soixante-$numero.flux" 2> /dev/null)" -ge "$attendus" ]; then recus=$((recus + 1)); fi
  done
  [ "$recus" -lt 60 ] || break
  [ $((SECONDS - depart)) -lt 15 ] || echec "abonnés ayant reçu leurs messages" "attendu : 60 (le score pour les anonymes, le score et le panneau pour les arbitres) en moins de 15 secondes" "reçu    : $recus"
  sleep 0.2
done
echo "OK : les soixante abonnés ont reçu leurs messages (délai : $((SECONDS - depart)) s)"
# Une absence ne se lit qu'après un témoin : les quarante anonymes ont bien reçu le score (ci-dessus), et on leur laisse encore un peu de
# temps pour recevoir ce qu'ils ne devraient pas avoir (le panneau, le nom d'un arbitre).
sleep 2
for numero in $(seq 41 60); do
  [ "$(grep -c '^id:' "$dossier/soixante-$numero.flux")" = 2 ] || echec "abonné arbitre $numero" "attendu : deux messages (le score et le panneau)" "reçu    : $(cat "$dossier/soixante-$numero.flux")"
  grep -qF 'Karim Benali' "$dossier/soixante-$numero.flux" || echec "abonné arbitre $numero" "attendu : le panneau, avec le journal" "reçu    : $(cat "$dossier/soixante-$numero.flux")"
done
for numero in $(seq 1 40); do
  [ "$(grep -c '^id:' "$dossier/soixante-$numero.flux")" = 1 ] || echec "abonné anonyme $numero" "attendu : un seul message (le score public)" "reçu    : $(cat "$dossier/soixante-$numero.flux")"
  grep -qF 'Karim' "$dossier/soixante-$numero.flux" && echec "abonné anonyme $numero" "attendu : aucun nom d'arbitre" "reçu    : le nom de Karim"
done
echo "OK : les vingt arbitres ont le journal, les quarante anonymes n'ont pas le nom de l'arbitre"
# Rien n'a échoué côté serveur : aucune publication impossible dans le journal du site.
# Le journal est lu dans une variable : si « docker compose logs » échoue, le script s'arrête (dans un tube, grep -c compterait 0 ligne),
# et le journal doit contenir une ligne connue (l'accès de la saisie de cette étape), sinon « 0 » voudrait dire « journal vide ».
journal_site="$(dc logs --no-color --no-log-prefix app 2>&1)" || echec "le journal du site n'a pas pu être lu (docker compose logs a échoué)." "$journal_site"
printf '%s\n' "$journal_site" | grep -q "\"uri\":\"/arbitre/matchs/$lyon/but-domicile\"" || echec "journal du site" "attendu : l'accès de la saisie de cette étape (/arbitre/matchs/$lyon/but-domicile)" "reçu    : $(printf '%s\n' "$journal_site" | tail -n 5)"
verifier "publications impossibles dans le journal du site (hors étape 7)" 0 "$(printf '%s\n' "$journal_site" | grep -c 'Publication Mercure impossible')"
arreter_arriere_plan
fin_phase "étape 6" "$phase"
fi

# ============================================================================================================
if etape_jouee 7; then
phase=$SECONDS
echo "== 7. Le hub refuse la clé de l'application, puis ne répond plus =="
# Une seconde application (même image, même base) publie dans le hub de la première, avec une autre clé.
dc --profile cle up -d --wait --wait-timeout 180 app-cle > "$dossier/demarrage" 2>&1 || { cat "$dossier/demarrage" >&2; echec "l'application à la mauvaise clé n'a pas démarré."; }
port_cle="$(dc --profile cle port app-cle 80)" || echec "le port de l'application à la mauvaise clé est introuvable."
site_cle="http://${port_cle/0.0.0.0/127.0.0.1}"
site_principal="$site"
connecter "$dossier/karim" karim@example.com
site="$site_cle"
connecter "$dossier/karim-cle" karim@example.com
# Un abonné du hub (celui de la première application) : il ne doit rien recevoir d'une publication refusée.
abonner temoin - "https://scores.example/matchs/$lyon"
read -r domicile exterieur version_avant <<EOF
$(etat_match "$lyon")
EOF
journal_avant="$(journal_match "$lyon")"
page_arbitre "$dossier/karim-cle" "$lyon"
saisir "$dossier/karim-cle" "$lyon" but-domicile "$version_vue" "$jeton_score"
verifier "saisie avec la mauvaise clé : réponse" "303 /arbitre/matchs/$lyon" "$statut $(emplacement)"
moins_de "$duree_saisie" 4 || echec "durée de la saisie, hub qui refuse la clé" "attendu : moins de 4 secondes" "reçu    : $duree_saisie secondes"
echo "OK : saisie terminée en $duree_saisie s, hub qui refuse la clé"
get "$dossier/karim-cle" "/arbitre/matchs/$lyon"
verifier "saisie avec la mauvaise clé : message" "Enregistré. Le match est « En cours », le score est de $((domicile + 1)) - $exterieur." "$(flash success)"
verifier "saisie avec la mauvaise clé : avertissement" "Score enregistré, mais les spectateurs n'ont pas pu être prévenus." "$(flash warning)"
verifier "la saisie est en base malgré le refus du hub" "$((domicile + 1)) $exterieur $((version_avant + 1))" "$(etat_match "$lyon")"
verifier "lignes de journal ajoutées" 1 "$(($(journal_match "$lyon") - journal_avant))"
journal_site="$(dc --profile cle logs --no-color --no-log-prefix app-cle 2>&1)"
printf '%s\n' "$journal_site" | grep -q 'Publication Mercure impossible' || echec "journal de l'application à la mauvaise clé" "attendu : « Publication Mercure impossible »" "reçu    : $(printf '%s\n' "$journal_site" | tail -n 5)"
printf '%s\n' "$journal_site" | grep -q 'HTTP 401' || echec "journal de l'application à la mauvaise clé" "attendu : « HTTP 401 » (le hub a refusé la clé)" "reçu    : $(printf '%s\n' "$journal_site" | tail -n 5)"
printf '%s\n' "$journal_site" | grep -qF -e "$MERCURE_JWT_SECRET_AUTRE" -e "$MERCURE_JWT_SECRET" && echec "journal de l'application à la mauvaise clé" "attendu : aucune clé" "reçu    : une clé"
echo "OK : le journal dit « Publication Mercure impossible », « HTTP 401 », sans aucune clé"
sleep 2
verifier "messages reçus par l'abonné du hub (le hub a refusé la publication)" 0 "$(compter_flux temoin; echo "$flux_n")"
# Le témoin : le même abonné reçoit un but saisi avec la bonne clé, par la première application.
site="$site_principal"
page_arbitre "$dossier/karim" "$lyon"
saisir "$dossier/karim" "$lyon" but-domicile "$version_vue" "$jeton_score"
verifier "saisie avec la bonne clé : réponse" "303 /arbitre/matchs/$lyon" "$statut $(emplacement)"
attendre_flux temoin 1 10
echo "OK : l'abonné du hub reçoit le but saisi avec la bonne clé"
arreter_arriere_plan

echo "-- hub muet : l'application répond, le hub ne dit rien"
# Le hub est dans le conteneur « app » : en pause, il accepte les connexions (le système les met en attente) et ne répond à rien.
read -r domicile_l exterieur_l version_l <<EOF
$(etat_match "$lyon")
EOF
read -r domicile_r exterieur_r version_r <<EOF
$(etat_match "$racing")
EOF
# Une session PHP met en file ses propres requêtes : trois saisies simultanées demandent trois sessions, sinon la deuxième attendrait la
# fin de la première pour une autre raison que le verrou ou le hub.
site="$site_cle"
connecter "$dossier/lea-cle" lea@example.com
connecter "$dossier/karim-cle-bis" karim@example.com
page_arbitre "$dossier/karim-cle" "$lyon"
version_lyon="$version_vue"
jeton_lyon="$jeton_score"
page_arbitre "$dossier/lea-cle" "$racing"
version_racing="$version_vue"
page_arbitre "$dossier/karim-cle-bis" "$lyon"
verifier "version du match $lyon lue par la troisième session" "$version_lyon" "$version_vue"
dc pause app > /dev/null 2>&1 || echec "le conteneur « app » (le hub) n'a pas pu être mis en pause."
# Deux matchs, et une troisième saisie du premier avec la version déjà périmée : elle attend le verrou que la première tient.
saisie_muette() {
  # saisie_muette <nom> <jar> <id> <version> : code et durée dans le fichier muette-<nom>
  curl --silent --show-error --max-time 30 --cookie "$2" --header "Origin: $site_cle" --output /dev/null --write-out '%{http_code} %{time_total}' \
    --data-urlencode "version=$4" --data-urlencode "_token=$jeton_lyon" "$site_cle/arbitre/matchs/$3/but-domicile" > "$dossier/muette-$1" 2>&1
}
debut_muet="$(maintenant)"
saisie_muette lyon "$dossier/karim-cle" "$lyon" "$version_lyon" &
pids="$pids $!"
pid_lyon=$!
saisie_muette racing "$dossier/lea-cle" "$racing" "$version_racing" &
pids="$pids $!"
pid_racing=$!
sleep 0.5
saisie_muette lyon-bis "$dossier/karim-cle-bis" "$lyon" "$version_lyon" &
pids="$pids $!"
pid_bis=$!
wait "$pid_lyon" "$pid_racing"
fin_muet="$(maintenant)"
wait "$pid_bis"
fin_bis="$(maintenant)"
dc unpause app > /dev/null 2>&1 || echec "le conteneur « app » n'est pas sorti de sa pause."
for pid_muet in "$pid_lyon" "$pid_racing" "$pid_bis"; do
  oublier_pid "$pid_muet"
done
read -r code_lyon duree_lyon < "$dossier/muette-lyon"
read -r code_racing duree_racing < "$dossier/muette-racing"
read -r code_bis duree_bis < "$dossier/muette-lyon-bis"
verifier "saisie du match $lyon, hub muet : réponse" 303 "$code_lyon"
verifier "saisie du match $racing, hub muet : réponse" 303 "$code_racing"
moins_de "$duree_lyon" 4 || echec "durée de la saisie du match $lyon, hub muet" "attendu : moins de 4 secondes" "reçu    : $duree_lyon secondes"
moins_de "$duree_racing" 4 || echec "durée de la saisie du match $racing, hub muet" "attendu : moins de 4 secondes" "reçu    : $duree_racing secondes"
echo "OK : hub muet, saisies de deux matchs en $duree_lyon s et $duree_racing s"
duree_ensemble="$(awk -v a="$debut_muet" -v b="$fin_muet" 'BEGIN { printf "%.2f", b - a }')"
moins_de "$duree_ensemble" 4 || echec "deux matchs saisis ensemble, hub muet" "attendu : moins de 4 secondes pour les deux (l'un n'attend pas l'autre : 3 s chacun les feraient durer 6 s)" "reçu    : $duree_ensemble secondes"
echo "OK : les deux matchs sont saisis ensemble en $duree_ensemble s : le second n'a pas attendu le premier"
# Hors consigne, mesuré : une saisie du MÊME match attend le verrou que la première tient pendant la publication (ruling 11).
echo "MESURE : une saisie du même match, arrivée une demi-seconde plus tard avec la même version : réponse $code_bis en $duree_bis s (attente du verrou, puis refus)"
moins_de "$duree_bis" 8 || echec "attente d'une saisie du même match, hub muet" "attendu : moins de 8 secondes" "reçu    : $duree_bis secondes"
site="$site_cle"
get "$dossier/karim-cle" "/arbitre/matchs/$lyon"
verifier "saisie du match $lyon, hub muet : avertissement" "Score enregistré, mais les spectateurs n'ont pas pu être prévenus." "$(flash warning)"
verifier "match $lyon en base, hub muet" "$((domicile_l + 1)) $exterieur_l $((version_l + 1))" "$(etat_match "$lyon")"
verifier "match $racing en base, hub muet" "$((domicile_r + 1)) $exterieur_r $((version_r + 1))" "$(etat_match "$racing")"
site="$site_principal"
# La première application et son hub ont repris : le site répond.
depart=$SECONDS
until curl --silent --fail --max-time 5 --output /dev/null "$site/connexion"; do
  [ $((SECONDS - depart)) -lt 60 ] || echec "le site après la pause du hub" "attendu : une réponse en moins de 60 secondes" "reçu    : aucune"
  sleep 1
done
echo "OK : le site répond de nouveau après la pause du hub"
dc --profile cle rm -sf -v app-cle > /dev/null 2>&1 || echec "l'application à la mauvaise clé n'a pas pu être supprimée."
fin_phase "étape 7" "$phase"
fi

# ============================================================================================================
if etape_jouee 8; then
phase=$SECONDS
echo "== 8. Le conteneur « app » redémarre : le site et le hub reviennent =="
read -r domicile exterieur version_avant <<EOF
$(etat_match "$lyon")
EOF
debut=$SECONDS
dc restart app > "$dossier/redemarrage" 2>&1 || { cat "$dossier/redemarrage" >&2; echec "le redémarrage de « app » a échoué."; }
until [ "$(docker inspect --format '{{.State.Health.Status}}' "$(dc ps -q app)" 2> /dev/null)" = healthy ]; do
  [ $((SECONDS - debut)) -lt 120 ] || echec "le site après le redémarrage" "attendu : healthy en moins de 120 secondes" "reçu    : $(docker inspect --format '{{.State.Health.Status}}' "$(dc ps -q app)" 2>&1)"
  sleep 1
done
echo "OK : le site est de nouveau sain $((SECONDS - debut)) s après le redémarrage"
get "$dossier/anonyme" /
verifier "page d'accueil après le redémarrage" 200 "$statut"
verifier "scores intacts après le redémarrage" "$domicile $exterieur $version_avant" "$(etat_match "$lyon")"
# Le hub aussi : un abonné s'y connecte (le hub ne garde aucun historique, il repart de zéro) et reçoit un but saisi après le redémarrage.
connecter "$dossier/karim" karim@example.com
abonner apres - "https://scores.example/matchs/$lyon"
page_arbitre "$dossier/karim" "$lyon"
saisir "$dossier/karim" "$lyon" but-domicile "$version_vue" "$jeton_score"
verifier "saisie après le redémarrage : réponse" "303 /arbitre/matchs/$lyon" "$statut $(emplacement)"
get "$dossier/karim" "/arbitre/matchs/$lyon"
verifier "saisie après le redémarrage : message" "Enregistré. Le match est « En cours », le score est de $((domicile + 1)) - $exterieur." "$(flash success)"
verifier "pas d'avertissement de publication" "" "$(flash warning)"
attendre_flux apres 1 10
verifier "version du but reçu après le redémarrage" "$((version_avant + 1))" "$(versions_recues apres score "$lyon" | tr '\n' ' ' | sed 's/ $//')"
echo "OK : le hub est revenu : l'abonné reçoit le but saisi après le redémarrage"
arreter_arriere_plan
fin_phase "étape 8" "$phase"
fi

# ============================================================================================================
total=$((SECONDS - debut_script))
echo "== Durées =="
printf '%s' "$durees" | while IFS=';' read -r nom secondes; do
  [ -z "$nom" ] || printf '  %-40s %4s s\n' "$nom" "$secondes"
done
echo "OK : le direct est vérifié en prod, étapes « $etapes », en $total s."
if [ "$total" -gt 180 ]; then
  echo "NOTE : plus de trois minutes. Ce qui prend le temps :" >&2
  printf '%s' "$durees" | sort -t';' -k2 -n -r | head -n 3 | while IFS=';' read -r nom secondes; do
    [ -z "$nom" ] || echo "  $nom : $secondes s" >&2
  done
fi
