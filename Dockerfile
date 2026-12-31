# ATTENTION : image de formation (dev), pas une image de production.
# Elle contient les dépendances de développement (PHPUnit, PHPStan, les fixtures), les valeurs de .env et de .env.dev (dont
# l'APP_SECRET et la clé Mercure de développement, publiques) et les tests. FrankenPHP sert le site ET le hub Mercure
# (docker/Caddyfile) : un seul conteneur « app », ni worker, ni conteneur Mercure. L'image de production vient à un niveau suivant.
#
# En prod, docker/entrypoint.sh refuse de démarrer si APP_SECRET ou MERCURE_JWT_SECRET manquent ou valent la valeur de dev du
# dépôt, puis chauffe le cache : un conteneur de prod qui ne compile pas s'arrête tout de suite.
# Base épinglée par digest (l'index multi-architecture) : une étiquette peut être repoussée. L'étiquette correspondante :
# dunglas/frankenphp:1.14.3-php8.5.14-trixie
FROM dunglas/frankenphp@sha256:844173728f930a0d5ce86a2b75255b32966b57842f2a302c63fa2c13db687ffb

LABEL org.opencontainers.image.description="Image de formation (dev), pas une image de production" \
      org.opencontainers.image.licenses="MIT"

# intl : dates en français. zip : installation des paquets par Composer. pdo_pgsql : pilote PostgreSQL.
RUN install-php-extensions @composer intl zip pdo_pgsql

# En-têtes du noyau, venus de l'image de base : Debian en a corrigé les failles après sa construction. À retirer quand une
# base plus récente les contient.
RUN apt-get update \
    && apt-get install --yes --no-install-recommends --only-upgrade linux-libc-dev \
    && rm -rf /var/lib/apt/lists/*

# Un utilisateur sans privilège, selon la documentation de FrankenPHP (« Running as a Non-Root User ») : le droit
# d'écouter sur le port 80 donné au binaire, l'écriture dans les dossiers de Caddy et dans /app (COPY --chown ne
# change pas le propriétaire du dossier lui-même).
ARG USER=app
RUN useradd --create-home "$USER" \
    && setcap CAP_NET_BIND_SERVICE=+eip /usr/local/bin/frankenphp \
    && chown -R "$USER:$USER" /config/caddy /data/caddy \
    && install -d -o "$USER" -g "$USER" /app

# HTTP simple sur le port 80, pour n'importe quel nom de domaine : l'image est jointe directement, sans proxy.
ENV SERVER_NAME=:80

# Le serveur : le site et le hub Mercure (voir le fichier, commenté).
COPY docker/Caddyfile /etc/frankenphp/Caddyfile

WORKDIR /app

COPY --chown=$USER:$USER . /app

USER $USER

# Pas de scripts ici : les étapes sont écrites dessous, une par une.
RUN composer install --no-interaction --prefer-dist --no-scripts

# Les paquets JavaScript (Stimulus, Turbo) sont copiés dans assets/vendor, puis AssetMapper compile tout (empreintes dans les
# noms de fichiers) dans public/assets. Hors de cette étape, la page de prod n'aurait aucun script : en prod, rien ne
# les sert à la volée. En dev, Symfony sert le fichier lui-même quand il a changé : le dossier compilé ne gêne pas.
# Le cache de prod construit ici est effacé : il serait chauffé sans les vraies variables d'environnement.
RUN php bin/console importmap:install \
    && APP_ENV=prod APP_DEBUG=0 php bin/console asset-map:compile \
    && rm -rf var/cache/prod

# Avant le serveur : les secrets de prod contrôlés, le cache chauffé, puis l'entrée d'origine de l'image.
ENTRYPOINT ["/app/docker/entrypoint.sh"]
CMD ["--config", "/etc/frankenphp/Caddyfile", "--adapter", "caddyfile"]
