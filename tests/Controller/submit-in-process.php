<?php

// Usage : php tests/Controller/submit-in-process.php <id du match> <email de l'arbitre> <dossier des signaux>
//
// Lancé par RefereeLockedSubmitTest : un vrai processus, avec son propre noyau, qui passe par le contrôleur (donc par #[Lock]).
//   1. il se connecte, ouvre la page de saisie (la version vue est celle du formulaire), écrit « READY » et attend le fichier « go » ;
//   2. il envoie le formulaire « but à domicile », suit la redirection, puis écrit une ligne JSON :
//      {"redirect":"…","flash":"…","kind":"success|error"}.

use App\Entity\Member;
use App\Kernel;
use Doctrine\ORM\EntityManagerInterface;

require \dirname(__DIR__).'/bootstrap.php';

[, $gameId, $email, $signals] = ($_SERVER['argv'] ?? []) + array_fill(0, 4, null);
if (!is_numeric($gameId) || !\is_string($email) || !\is_string($signals)) {
    fwrite(\STDERR, "Arguments invalides.\n");
    exit(2);
}

$kernel = new Kernel('test', (bool) $_SERVER['APP_DEBUG']);
$kernel->boot();
$container = $kernel->getContainer()->get('test.service_container');
$member = $container->get(EntityManagerInterface::class)->getRepository(Member::class)->findOneBy(['email' => $email]);
if (!$member instanceof Member) {
    fwrite(\STDERR, "Arbitre introuvable.\n");
    exit(2);
}

$client = $container->get('test.client');
$client->loginUser($member);
$form = $client->request('GET', '/arbitre/matchs/'.$gameId)->filter('#but-domicile-'.$gameId)->form();
fwrite(\STDOUT, "READY\n");
fflush(\STDOUT);

// Un signal qui ne vient pas ne doit pas bloquer la suite de tests : ce processus s'arrête de lui-même.
for ($i = 0; $i < 3000 && !file_exists($signals.'/go'); ++$i) {
    usleep(10000);
}
if (!file_exists($signals.'/go')) {
    fwrite(\STDERR, "Signal go jamais reçu.\n");
    exit(3);
}

$client->submit($form);
$redirect = (string) $client->getResponse()->headers->get('Location');
$page = $client->followRedirect();
$success = $page->filter('.flash-success');
$flash = $success->count() ? $success : $page->filter('.flash-error');
fwrite(\STDOUT, json_encode([
    'redirect' => $redirect,
    'kind' => $success->count() ? 'success' : 'error',
    'flash' => $flash->count() ? preg_replace('/\s+/u', ' ', trim($flash->text())) : null,
], \JSON_UNESCAPED_UNICODE | \JSON_THROW_ON_ERROR)."\n");
