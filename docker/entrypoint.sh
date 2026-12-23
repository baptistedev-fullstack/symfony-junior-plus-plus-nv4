#!/bin/sh
# Entrée du conteneur : contrôle les secrets de prod et chauffe le cache de prod, puis passe la main à l'entrée d'origine
# de l'image FrankenPHP.
#
# En prod, APP_SECRET et la clé du hub Mercure (MERCURE_JWT_SECRET) doivent venir de l'environnement, jamais des valeurs de
# développement du dépôt : sinon, refus de démarrer (docker/verifier-secrets-prod.php). Le cache de prod est ensuite chauffé :
# un conteneur qui ne compile pas (une classe de développement absente, par exemple) s'arrête ici, avec l'erreur, au lieu de répondre 500.
set -eu

cd /app

php docker/verifier-secrets-prod.php

# Même lecture que docker/verifier-secrets-prod.php : « prod », sans tenir compte de la casse ni des espaces autour.
environnement="$(printf '%s' "${APP_ENV:-}" | tr '[:upper:]' '[:lower:]' | tr -d ' ')"
if [ "$environnement" = "prod" ]; then
    php bin/console cache:warmup --no-debug
fi

exec docker-php-entrypoint "$@"
