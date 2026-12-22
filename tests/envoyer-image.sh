#!/usr/bin/env bash
# Usage : bash tests/envoyer-image.sh <image:étiquette>...
#
# Envoie chaque étiquette avec « docker push », trois essais au plus, séparés de ENVOI_DELAI secondes (15 par défaut). L'image est
# déjà construite : une panne passagère du registre ne justifie pas de la reconstruire, seulement de redemander l'envoi. Un envoi qui
# a réussi n'est pas refait. Code 0 si toutes les étiquettes sont envoyées ; code 1 dès qu'une étiquette échoue trois fois de suite
# (les suivantes ne sont pas essayées) ; code 2 si on n'a donné aucune étiquette.
# Essayé sans réseau, avec un faux « docker », par tests/verifier-envoi.sh.
set -u

if [ "$#" -eq 0 ]; then
  echo "Usage : bash tests/envoyer-image.sh <image:étiquette>..." >&2
  exit 2
fi

essais_max=3
delai="${ENVOI_DELAI:-15}"
[[ "$delai" =~ ^[0-9]+$ ]] || { echo "ÉCHEC : ENVOI_DELAI doit être un nombre entier de secondes, reçu « $delai »." >&2; exit 2; }

for image in "$@"; do
  essai=1
  while :; do
    docker push "$image"
    code=$?
    if [ "$code" -eq 0 ]; then
      echo "OK : $image envoyée (essai $essai sur $essais_max)."
      break
    fi
    if [ "$essai" -ge "$essais_max" ]; then
      echo "ÉCHEC : $image n'a pas pu être envoyée en $essais_max essais (dernier code : $code)." >&2
      exit 1
    fi
    echo "Essai $essai sur $essais_max échoué pour $image (code $code) : nouvel essai dans $delai s, sans reconstruire." >&2
    sleep "$delai"
    essai=$((essai + 1))
  done
done
