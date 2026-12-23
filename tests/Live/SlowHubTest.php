<?php

namespace App\Tests\Live;

use App\Tests\Support\GameWebTestCase;
use App\Tests\Support\HubProbe;
use Doctrine\DBAL\Connection;
use Symfony\Component\Mercure\RemoteHubInterface;
use Symfony\Component\Process\Process;

/**
 * Un hub lent, dans un vrai processus (le serveur intégré de PHP, sans processus fils : il s'arrête avec le test) : la saisie répond en moins de 4 secondes.
 *
 * Le verrou du match est tenu pendant la publication : les deux messages se partagent donc 3 secondes, et non 3 chacun.
 * Ici, le vrai client HTTP du hub (config/packages/http_client.yaml) envoie vraiment ses requêtes ; seul le serveur est faux.
 */
class SlowHubTest extends GameWebTestCase
{
    private ?Process $server = null;
    private string $log = '';
    private ?string $previousUrl = null;

    protected function tearDown(): void
    {
        $this->server?->stop(1);
        foreach ([$this->log, $this->log.'.rank'] as $file) {
            if ('' !== $file && is_file($file)) {
                unlink($file);
            }
        }
        if (null === $this->previousUrl) {
            unset($_SERVER['MERCURE_URL'], $_ENV['MERCURE_URL']);
            putenv('MERCURE_URL');
        } else {
            $_SERVER['MERCURE_URL'] = $_ENV['MERCURE_URL'] = $this->previousUrl;
            putenv('MERCURE_URL='.$this->previousUrl);
        }
        parent::tearDown();
    }

    public function testTwoSlowMessagesShareThreeSecondsAndTheSaveStillAnswersInUnderFourSeconds(): void
    {
        $id = $this->startAndLoad('30');
        $form = $this->client->request('GET', '/arbitre/matchs/'.$id)->filter('#but-domicile-'.$id)->form();

        $start = hrtime(true);
        $this->client->submit($form);
        $elapsed = (hrtime(true) - $start) / 1e9;

        $this->assertResponseRedirects('/arbitre/matchs/'.$id, 303);
        $this->assertLessThan(4.0, $elapsed, 'La saisie répond en moins de 4 s.');
        // Sans budget commun, chaque message attendrait ses 2 s d'inactivité : 4 s. Avec lui : 2 s pour le premier, 1 s pour le second.
        $this->assertLessThan(3.5, $elapsed, 'Les deux messages se partagent 3 s.');
        $this->assertGreaterThan(2.5, $elapsed, 'Le premier message a vraiment attendu (délai d\'inactivité de 2 s, puis le reste du budget).');
        $this->assertSame(['3', '1'], $this->score($id));
        $this->assertGreaterThanOrEqual(1, $this->requestsSeenByTheHub());
        $this->client->followRedirect();
        $this->assertSelectorTextContains('.flash-warning', 'les spectateurs n\'ont pas pu être prévenus');
        $this->assertSelectorTextContains('.flash-success', '3 - 1');
    }

    public function testTheSecondMessageOnlyGetsWhatTheFirstLeft(): void
    {
        // Le premier message est accepté en 1,9 s (juste avant son délai d'inactivité) ; le second est muet : il n'a que 1,1 s, pas 2.
        $id = $this->startAndLoad('1.9,30');
        $form = $this->client->request('GET', '/arbitre/matchs/'.$id)->filter('#but-domicile-'.$id)->form();

        $start = hrtime(true);
        $this->client->submit($form);
        $elapsed = (hrtime(true) - $start) / 1e9;

        $this->assertResponseRedirects('/arbitre/matchs/'.$id, 303);
        $this->assertLessThan(3.5, $elapsed, 'Sans budget commun, le second attendrait ses 2 s : 3,9 s en tout.');
        $this->assertGreaterThan(2.8, $elapsed, '1,9 s pour le premier, puis le reste du budget pour le second.');
        $this->assertSame(2, $this->requestsSeenByTheHub());
        $this->assertSame(['3', '1'], $this->score($id));
        $this->client->followRedirect();
        $this->assertSelectorTextContains('.flash-warning', 'envoyé aux spectateurs, mais les autres arbitres n\'ont pas pu être prévenus');
    }

    public function testAHubThatAnswersDropByDropIsCutAtTheTotalBudget(): void
    {
        // Chaque morceau arrive bien avant le délai d'inactivité de 2 s : seule la durée maximale peut couper. La réponse du premier
        // message dure 20 s ; il prend tout le budget, le second ne part pas.
        $id = $this->startAndLoad('drip');
        $form = $this->client->request('GET', '/arbitre/matchs/'.$id)->filter('#but-domicile-'.$id)->form();

        $start = hrtime(true);
        $this->client->submit($form);
        $elapsed = (hrtime(true) - $start) / 1e9;

        $this->assertResponseRedirects('/arbitre/matchs/'.$id, 303);
        $this->assertLessThan(3.5, $elapsed, 'Le goutte-à-goutte est coupé à 3 s.');
        $this->assertGreaterThan(2.5, $elapsed, 'La réponse a bien été attendue jusqu\'au bout du budget.');
        $this->assertSame(1, $this->requestsSeenByTheHub(), 'Le budget est épuisé : le second message n\'est pas envoyé.');
        $this->assertSame(['3', '1'], $this->score($id));
        $this->client->followRedirect();
        $this->assertSelectorTextContains('.flash-warning', 'les spectateurs n\'ont pas pu être prévenus');
    }

    public function testAFastHubIsNotSlowedDown(): void
    {
        $id = $this->startAndLoad('0');
        $form = $this->client->request('GET', '/arbitre/matchs/'.$id)->filter('#but-domicile-'.$id)->form();

        $start = hrtime(true);
        $this->client->submit($form);
        $elapsed = (hrtime(true) - $start) / 1e9;

        $this->assertLessThan(1.0, $elapsed);
        $this->assertSame(2, $this->requestsSeenByTheHub());
        $this->client->followRedirect();
        $this->assertSelectorNotExists('.flash-warning');
    }

    /**
     * Lance le faux hub, pointe MERCURE_URL dessus, charge les données et envoie les messages du contrôleur par le vrai hub.
     */
    private function startAndLoad(string $delays): int
    {
        $port = $this->freePort();
        $this->log = sys_get_temp_dir().'/slow-hub-'.bin2hex(random_bytes(4)).'.log';
        $this->server = new Process(
            [\PHP_BINARY, '-S', '127.0.0.1:'.$port, 'tests/Live/slow-hub.php'],
            \dirname(__DIR__, 2),
            ['SLOW_HUB_DELAYS' => $delays, 'SLOW_HUB_LOG' => $this->log],
        );
        $this->server->start();
        $deadline = microtime(true) + 10;
        while (false === @fsockopen('127.0.0.1', $port) && microtime(true) < $deadline) {
            usleep(20000);
        }
        $this->assertTrue($this->server->isRunning(), $this->server->getErrorOutput());

        $this->previousUrl = isset($_SERVER['MERCURE_URL']) ? (string) $_SERVER['MERCURE_URL'] : null;
        $url = 'http://127.0.0.1:'.$port.'/.well-known/mercure';
        $_SERVER['MERCURE_URL'] = $_ENV['MERCURE_URL'] = $url;
        putenv('MERCURE_URL='.$url);

        $hub = static::getContainer()->get('mercure.hub.default');
        $this->assertInstanceOf(RemoteHubInterface::class, $hub);
        $this->assertSame($url, $hub->getUrl());
        HubProbe::sendFor($hub);
        // Le même conteneur pour toutes les requêtes : le budget du hub et celui de la publication sont les mêmes objets.
        $this->client->disableReboot();
        $this->client->loginUser($this->member('karim@example.com'));

        return $this->gameId('Lyon', 'Nantes');
    }

    private function requestsSeenByTheHub(): int
    {
        return is_file($this->log) ? \count(file($this->log, \FILE_IGNORE_NEW_LINES | \FILE_SKIP_EMPTY_LINES) ?: []) : 0;
    }

    /**
     * @return array{string, string}
     */
    private function score(int $id): array
    {
        $row = static::getContainer()->get(Connection::class)->fetchNumeric('SELECT home_score, away_score FROM game WHERE id = ?', [$id]);
        $this->assertIsArray($row);

        return [(string) $row[0], (string) $row[1]];
    }

    private function freePort(): int
    {
        $socket = stream_socket_server('tcp://127.0.0.1:0', $code, $message);
        $this->assertNotFalse($socket, (string) $message);
        $port = (int) explode(':', (string) stream_socket_get_name($socket, false))[1];
        fclose($socket);

        return $port;
    }
}
