<?php

// Usage (dans le conteneur, depuis /app) : php docker/verifier-secrets-prod.php
//
// En prod (APP_ENV=prod, sans tenir compte de la casse ni des espaces autour), code 1 si :
//   - APP_SECRET est vide ou égal à une valeur écrite dans les fichiers .env commités du dépôt (.env, .env.dev, .env.test) ;
//   - MERCURE_JWT_SECRET, la clé qui signe les jetons du hub, est vide, fait moins de 32 octets, ou est égale à une valeur
//     écrite dans ces fichiers (la clé de développement, publique) ;
//   - MERCURE_URL est vide : le bundle prendrait en silence FrankenPhpHub, le hub expérimental, au lieu du hub HTTP ;
//   - MERCURE_COOKIE_NAME ou MERCURE_JWT_SECRET ne sont pas dans l'environnement du conteneur : Caddy (le hub) ne lit pas les
//     fichiers .env, il verrait un nom de cookie et une clé vides pendant que Symfony lirait ceux de .env.
// Hors prod, code 0 sans rien vérifier. Les valeurs contrôlées sont celles que Symfony lira (variable du conteneur, puis
// .env.local, puis .env). Une valeur secrète n'est jamais écrite dans un message.

use Symfony\Component\Dotenv\Dotenv;

require dirname(__DIR__).'/vendor/autoload.php';

$projet = dirname(__DIR__);

// Ce que Caddy verra : l'environnement du processus, avant que Dotenv n'y ajoute le contenu de .env.
$conteneur = getenv();

$dotenv = new Dotenv();
$dotenv->bootEnv($projet.'/.env');

$environnement = $_SERVER['APP_ENV'] ?? '';
if (!is_string($environnement) || 'prod' !== strtolower(trim($environnement))) {
    exit(0);
}

$publiques = [];
foreach (['.env', '.env.dev', '.env.test'] as $fichier) {
    if (is_file($projet.'/'.$fichier)) {
        $publiques[] = $dotenv->parse((string) file_get_contents($projet.'/'.$fichier), $fichier);
    }
}

$refus = [];

$secret = $_SERVER['APP_SECRET'] ?? '';
if (!is_string($secret) || '' === $secret) {
    $refus[] = 'APP_SECRET est vide';
} elseif (in_array($secret, array_column($publiques, 'APP_SECRET'), true)) {
    $refus[] = 'APP_SECRET vaut la valeur de développement du dépôt';
}

$cle = $_SERVER['MERCURE_JWT_SECRET'] ?? '';
if (!is_string($cle) || '' === $cle) {
    $refus[] = 'MERCURE_JWT_SECRET est vide';
} elseif (strlen($cle) < 32) {
    // strlen() compte des octets : une clé de 15 caractères accentués n'en vaut que 15, mais 30 octets.
    $refus[] = 'MERCURE_JWT_SECRET fait moins de 32 octets';
} elseif (in_array($cle, array_column($publiques, 'MERCURE_JWT_SECRET'), true)) {
    $refus[] = 'MERCURE_JWT_SECRET vaut la clé de développement du dépôt, qui est publique';
}

$url = $_SERVER['MERCURE_URL'] ?? '';
if (!is_string($url) || '' === $url) {
    $refus[] = 'MERCURE_URL est vide (le hub de publication serait choisi en silence : FrankenPhpHub, expérimental)';
}

foreach (['MERCURE_COOKIE_NAME', 'MERCURE_JWT_SECRET'] as $nom) {
    $vue = $conteneur[$nom] ?? '';
    if ('' === $vue) {
        $refus[] = "$nom n'est pas dans l'environnement du conteneur (le hub ne lit pas les fichiers .env)";
    } elseif (($_SERVER[$nom] ?? null) !== $vue) {
        $refus[] = "$nom n'a pas la même valeur pour le hub et pour Symfony";
    }
}

if ([] !== $refus) {
    fwrite(\STDERR, 'ÉCHEC : démarrage en prod refusé : '.implode(' ; ', $refus).". Passez des valeurs secrètes par l'environnement du conteneur.\n");

    exit(1);
}
