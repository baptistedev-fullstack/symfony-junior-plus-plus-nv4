<?php

// Usage : php tests/verifier-couverture.php <clover.xml> <seuil en pourcentage>
//
// PHPUnit 13 n'a pas d'option de seuil : ce script lit le fichier produit par --coverage-clover.
// Code 0 si au moins <seuil> % des lignes exécutables sont couvertes, code 1 dans tous les autres cas :
// sous le seuil, fichier absent, illisible, ou sans aucune ligne (une mesure vide ne doit jamais passer).
//
// Seuls comptent les fichiers du dossier src/ du projet. Le rapport donne leurs chemins complets, qui changent
// d'une machine à l'autre (/app/src dans Docker) : on retrouve donc ce dossier par les fichiers qu'il contient.

const ECHEC = 1;

function echec(string $message): never
{
    fwrite(\STDERR, "ÉCHEC : $message\n");

    exit(ECHEC);
}

function chemin(SimpleXMLElement $mesure): string
{
    return str_replace('\\', '/', (string) $mesure['name']);
}

/**
 * Le chemin de src/ tel que le rapport l'écrit, ou null si aucun fichier du projet n'y figure.
 */
function dossierSource(SimpleXMLElement $clover): ?string
{
    $source = null;
    foreach ($clover->xpath('//file') ?: [] as $mesure) {
        $chemin = chemin($mesure);
        for ($debut = 0; false !== $position = strpos($chemin, '/src/', $debut); $debut = $position + 1) {
            $dossier = substr($chemin, 0, $position + 5);
            // Le plus court : vendor/paquet/src/ peut contenir un fichier du même nom qu'un des nôtres.
            if (is_file(dirname(__DIR__).'/src/'.substr($chemin, $position + 5)) && (null === $source || strlen($dossier) < strlen($source))) {
                $source = $dossier;
            }
        }
    }

    return $source;
}

// $_SERVER['argv'] plutôt que $argv : PHPStan, qui analyse aussi tests/, ne suppose pas un script en ligne de commande.
$arguments = $_SERVER['argv'] ?? null;
if (!is_array($arguments) || 3 !== count($arguments) || !is_string($arguments[1] ?? null) || !is_string($arguments[2] ?? null)) {
    echec('usage : php tests/verifier-couverture.php <clover.xml> <seuil>');
}

[, $fichier, $seuil] = $arguments;

if (!is_numeric($seuil) || $seuil < 0 || $seuil > 100) {
    echec("le seuil doit être un nombre entre 0 et 100, reçu « $seuil ».");
}
if (!is_file($fichier)) {
    echec("le fichier de couverture $fichier n'existe pas.");
}
// « @ » : l'échec est traité juste après, sans l'avertissement brut de PHP.
$contenu = @file_get_contents($fichier);
if (false === $contenu) {
    echec("le fichier de couverture $fichier ne peut pas être lu : vérifiez ses droits.");
}

libxml_use_internal_errors(true);
$clover = simplexml_load_string($contenu);
if (false === $clover) {
    echec("le fichier $fichier n'est pas un XML lisible.");
}

$source = dossierSource($clover);

// Une ligne exécutable est un élément <line type="stmt"> : les lignes « method » comptent les déclarations, pas le code.
$lignes = 0;
$couvertes = 0;
foreach ($clover->xpath('//file') ?: [] as $mesure) {
    if (null === $source || !str_starts_with(chemin($mesure), $source)) {
        continue;
    }
    foreach ($mesure->xpath('line[@type="stmt"]') ?: [] as $ligne) {
        ++$lignes;
        if ((int) $ligne['count'] > 0) {
            ++$couvertes;
        }
    }
}

if (0 === $lignes) {
    echec("aucune ligne exécutable de src/ dans $fichier : la couverture n'a rien mesuré.");
}

$pourcentage = 100 * $couvertes / $lignes;
$resume = sprintf('%d lignes couvertes sur %d, soit %.2f %% (seuil : %s %%)', $couvertes, $lignes, $pourcentage, $seuil);

if ($pourcentage < (float) $seuil) {
    echec($resume);
}

echo "OK : $resume\n";
