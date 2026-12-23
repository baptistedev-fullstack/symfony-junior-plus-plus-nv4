<?php

// Usage : php tests/Game/apply-in-process.php <id du match> <email de l'arbitre> <dossier des signaux> <action> <version vue>
//
// Lancé par ScorekeeperConcurrencyTest : un vrai processus, avec son propre noyau et sa propre connexion.
// Il appelle Scorekeeper directement : aucun contrôleur, donc aucun #[Lock]. Seule la base protège.
// Il dialogue avec le test par ses sorties et des fichiers-signaux :
//   1. noyau démarré, il écrit « PID <numéro> » (le processus PostgreSQL de sa connexion), puis « READY », puis attend que le fichier « go » existe ;
//   2. il ouvre une transaction, appelle Scorekeeper::apply(), écrit « APPLIED » et attend le fichier « release » avant de valider ;
//   3. dernière ligne : {"result":"ok"} ou {"result":"refused","message":"..."}.
// Le test ne donne « release » qu'après avoir vu les deux processus s'être croisés : l'un a écrit sans valider pendant que
// l'autre, qui a lu la même version, attend le verrou de ligne. La course a donc eu lieu, ou le test échoue.
// La transaction ouverte ici ne sert qu'à tenir la course ouverte : elle ne protège rien (voir le test).

use App\Entity\Member;
use App\Game\ScoreAction;
use App\Game\Scorekeeper;
use App\Game\ScoreRefused;
use App\Kernel;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Component\Security\Core\Authentication\Token\Storage\TokenStorageInterface;
use Symfony\Component\Security\Core\Authentication\Token\UsernamePasswordToken;

require \dirname(__DIR__).'/bootstrap.php';

[, $gameId, $email, $signals, $actionValue, $seenVersion] = ($_SERVER['argv'] ?? []) + array_fill(0, 6, null);
$action = \is_string($actionValue) ? ScoreAction::tryFrom($actionValue) : null;
if (!is_numeric($gameId) || !is_numeric($seenVersion) || !\is_string($email) || !\is_string($signals) || null === $action) {
    fwrite(\STDERR, "Arguments invalides.\n");
    exit(2);
}

$kernel = new Kernel('test', (bool) $_SERVER['APP_DEBUG']);
$kernel->boot();
$container = $kernel->getContainer()->get('test.service_container');

$entityManager = $container->get(EntityManagerInterface::class);
$member = $entityManager->getRepository(Member::class)->findOneBy(['email' => $email]);
if (!$member instanceof Member) {
    fwrite(\STDERR, "Arbitre introuvable.\n");
    exit(2);
}
$container->get(TokenStorageInterface::class)->setToken(new UsernamePasswordToken($member, 'main', $member->getRoles()));

function say(string $line): void
{
    fwrite(\STDOUT, $line."\n");
    fflush(\STDOUT);
}

function waitFor(string $signal): void
{
    // Un signal qui ne vient pas ne doit pas bloquer la suite de tests : ce processus s'arrête de lui-même.
    for ($i = 0; $i < 3000 && !file_exists($signal); ++$i) {
        usleep(10000);
    }
    if (!file_exists($signal)) {
        fwrite(\STDERR, "Signal $signal jamais reçu.\n");
        exit(3);
    }
}

say('PID '.$entityManager->getConnection()->fetchOne('SELECT pg_backend_pid()'));
say('READY');
waitFor($signals.'/go');

try {
    $entityManager->wrapInTransaction(function () use ($container, $gameId, $action, $seenVersion, $signals): void {
        $container->get(Scorekeeper::class)->apply((int) $gameId, $action, (int) $seenVersion);
        // La transaction reste ouverte : rien n'est visible des autres avant « release ».
        say('APPLIED');
        waitFor($signals.'/release');
    });
    say(json_encode(['result' => 'ok'], \JSON_THROW_ON_ERROR));
} catch (ScoreRefused $e) {
    say(json_encode(['result' => 'refused', 'message' => $e->getMessage()], \JSON_UNESCAPED_UNICODE | \JSON_THROW_ON_ERROR));
}
