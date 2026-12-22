#!/usr/bin/env bash
# Usage : bash tests/verifier-envoi.sh
#
# Essaie tests/envoyer-image.sh sans réseau, avec un faux « docker » (et un faux « sleep », pour ne pas attendre les 15 secondes) :
# le faux docker répond selon un scénario, une valeur par appel (0 : réussi, autre : échec). Chaque cas dit le code de sortie du
# script et ce que le faux docker a reçu. Rien n'est reconstruit : seul « push » est appelé.
set -u
export LC_ALL=C

racine="$(cd "$(dirname "$0")/.." && pwd)" || exit 1
dossier="$(mktemp -d)" || { echo "ÉCHEC : mktemp a échoué." >&2; exit 1; }
trap 'rm -rf "$dossier"' EXIT

mkdir "$dossier/bin"
cat > "$dossier/bin/docker" <<'FAUX'
#!/usr/bin/env bash
echo "docker $*" >> "$FAUX_JOURNAL"
numero=$(($(wc -l < "$FAUX_JOURNAL")))
code="$(echo "$FAUX_SCENARIO" | awk -v n="$numero" '{ print $n }')"
exit "${code:-0}"
FAUX
cat > "$dossier/bin/sleep" <<'FAUX'
#!/usr/bin/env bash
echo "sleep $*" >> "$FAUX_ATTENTES"
FAUX
chmod +x "$dossier/bin/docker" "$dossier/bin/sleep"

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

# essayer <scénario> <image>... -> $code, $appels (les lignes du journal du faux docker), $attentes
essayer() {
  export FAUX_SCENARIO="$1"
  shift
  export FAUX_JOURNAL="$dossier/journal" FAUX_ATTENTES="$dossier/attentes"
  : > "$FAUX_JOURNAL"
  : > "$FAUX_ATTENTES"
  PATH="$dossier/bin:$PATH" bash "$racine/tests/envoyer-image.sh" "$@" > "$dossier/sortie" 2>&1
  code=$?
  appels="$(tr '\n' ';' < "$FAUX_JOURNAL")"
  attentes="$(tr '\n' ';' < "$FAUX_ATTENTES")"
}

echo "== Réussite au deuxième essai =="
essayer "1 0" ghcr.io/exemple/image:dev
verifier "code de sortie" 0 "$code"
verifier "appels du faux docker (deux envois de la même étiquette, rien d'autre)" "docker push ghcr.io/exemple/image:dev;docker push ghcr.io/exemple/image:dev;" "$appels"
verifier "attente entre les deux essais" "sleep 15;" "$attentes"
grep -q 'nouvel essai dans 15 s, sans reconstruire' "$dossier/sortie" || echec "message du premier échec" "attendu : « nouvel essai dans 15 s, sans reconstruire »" "reçu    : $(cat "$dossier/sortie")"
grep -q 'envoyée (essai 2 sur 3)' "$dossier/sortie" || echec "message de réussite" "attendu : « envoyée (essai 2 sur 3) »" "reçu    : $(cat "$dossier/sortie")"

echo "== Trois échecs =="
essayer "1 1 1 0" ghcr.io/exemple/image:dev
verifier "code de sortie" 1 "$code"
verifier "appels du faux docker (trois essais, pas un de plus, alors que le quatrième aurait réussi)" "docker push ghcr.io/exemple/image:dev;docker push ghcr.io/exemple/image:dev;docker push ghcr.io/exemple/image:dev;" "$appels"
verifier "attentes (entre les essais, pas après le dernier)" "sleep 15;sleep 15;" "$attentes"
grep -q "n'a pas pu être envoyée en 3 essais (dernier code : 1)" "$dossier/sortie" || echec "message d'échec" "attendu : « n'a pas pu être envoyée en 3 essais (dernier code : 1) »" "reçu    : $(cat "$dossier/sortie")"

echo "== Réussite au premier essai, deux étiquettes =="
essayer "0 0" ghcr.io/exemple/image:sha-abc1234 ghcr.io/exemple/image:dev
verifier "code de sortie" 0 "$code"
verifier "appels du faux docker (un envoi par étiquette)" "docker push ghcr.io/exemple/image:sha-abc1234;docker push ghcr.io/exemple/image:dev;" "$appels"
verifier "attentes" "" "$attentes"

echo "== Une étiquette envoyée, la suivante échoue trois fois =="
essayer "0 7 7 7 0" ghcr.io/exemple/image:sha-abc1234 ghcr.io/exemple/image:dev ghcr.io/exemple/image:autre
verifier "code de sortie" 1 "$code"
verifier "appels (la première n'est pas renvoyée, la troisième n'est pas essayée)" "docker push ghcr.io/exemple/image:sha-abc1234;docker push ghcr.io/exemple/image:dev;docker push ghcr.io/exemple/image:dev;docker push ghcr.io/exemple/image:dev;" "$appels"
grep -q '(dernier code : 7)' "$dossier/sortie" || echec "code de docker dans le message d'échec" "attendu : « dernier code : 7 »" "reçu    : $(cat "$dossier/sortie")"

echo "== Délai réglable, et refus d'une valeur absurde =="
ENVOI_DELAI=2 essayer "1 0" ghcr.io/exemple/image:dev
verifier "attente avec ENVOI_DELAI=2" "sleep 2;" "$attentes"
ENVOI_DELAI=vite essayer "0" ghcr.io/exemple/image:dev
verifier "code de sortie avec un délai absurde" 2 "$code"
verifier "appels avec un délai absurde (aucun envoi)" "" "$appels"

echo "== Sans étiquette =="
essayer "0"
verifier "code de sortie sans étiquette" 2 "$code"

echo "OK : la boucle d'envoi se comporte comme prévu."
