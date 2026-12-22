<?php

// Faux hub Mercure, pour SlowHubTest : à lancer avec « php -S 127.0.0.1:<port> tests/Live/slow-hub.php ».
// Chaque requête POST attend le délai de son rang (variable SLOW_HUB_DELAYS, en secondes, séparés par des virgules ; le dernier
// vaut pour les suivantes), puis répond comme un hub qui accepte. Chaque requête reçue est notée dans SLOW_HUB_LOG.
// Il ne vérifie rien : il ne sert qu'à mesurer le temps.

$delays = array_map('floatval', explode(',', (string) getenv('SLOW_HUB_DELAYS')));
$log = (string) getenv('SLOW_HUB_LOG');

$handle = fopen($log.'.rank', 'c+');
if (false === $handle) {
    http_response_code(500);
    exit('Compteur illisible.');
}
flock($handle, \LOCK_EX);
$rank = (int) stream_get_contents($handle);
rewind($handle);
ftruncate($handle, 0);
fwrite($handle, (string) ($rank + 1));
flock($handle, \LOCK_UN);
fclose($handle);

file_put_contents($log, \sprintf("%d %s %s\n", $rank + 1, $_SERVER['REQUEST_METHOD'], $_SERVER['REQUEST_URI']), \FILE_APPEND | \LOCK_EX);
usleep((int) (($delays[$rank] ?? end($delays)) * 1_000_000));

header('Content-Type: text/plain');
echo 'urn:uuid:slow-'.($rank + 1);
