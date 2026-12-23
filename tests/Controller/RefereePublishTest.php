<?php

namespace App\Tests\Controller;

use App\Live\GameTopics;
use App\Tests\Support\GameWebTestCase;
use App\Tests\Support\HubProbe;
use Doctrine\DBAL\Connection;
use Doctrine\ORM\Event\PreFlushEventArgs;
use Doctrine\ORM\Events;
use Symfony\Component\Lock\LockFactory;
use Symfony\Component\Lock\Store\FlockStore;
use Symfony\Component\Mercure\Exception\RuntimeException;
use Symfony\Component\Mercure\Update;

class RefereePublishTest extends GameWebTestCase
{
    private const string WARNING = 'Score enregistré, mais les spectateurs n\'ont pas pu être prévenus.';

    public function testAnActionPublishesTheScoreForEveryoneAndThePanelForRefereesOnly(): void
    {
        $id = $this->gameId('Lyon', 'Nantes');
        $this->client->loginUser($this->member('karim@example.com'));
        $form = $this->client->request('GET', '/arbitre/matchs/'.$id)->filter('#but-domicile-'.$id)->form();

        $this->client->submit($form);

        $this->assertResponseRedirects('/arbitre/matchs/'.$id, 303);
        $version = $this->version($id);
        $this->assertCount(2, HubProbe::$updates);
        [$score, $panel] = HubProbe::$updates;
        $this->assertSame([GameTopics::game($id), GameTopics::ALL], $score->getTopics());
        $this->assertFalse($score->isPrivate());
        $this->assertSame([GameTopics::refereeing($id)], $panel->getTopics());
        $this->assertTrue($panel->isPrivate());
        $this->assertStringContainsString(\sprintf('target="score-%d" data-version="%d"', $id, $version), $score->getData());
        $this->assertStringContainsString(\sprintf('target="panel-%d" data-version="%d"', $id, $version), $panel->getData());
        $this->assertStringContainsString('3 - 1', $score->getData());
        $this->assertStringContainsString('Karim Benali', $panel->getData());
        $this->assertStringNotContainsString('Karim', $score->getData());
        $this->client->followRedirect();
        $this->assertSelectorNotExists('.flash-warning');
        $this->assertSelectorTextContains('.flash-success', 'Enregistré');
    }

    public function testThePublishedScoreIsAlreadySaved(): void
    {
        $id = $this->gameId('Lyon', 'Nantes');
        $connection = static::getContainer()->get(Connection::class);
        $seenInTheDatabase = [];
        // Le hub de test relit la base à l'instant où il reçoit chaque message : le score et la version doivent déjà y être.
        HubProbe::before(static function (Update $update) use ($connection, $id, &$seenInTheDatabase): void {
            $seenInTheDatabase[] = [$connection->fetchNumeric('SELECT home_score, away_score, version FROM game WHERE id = ?', [$id]), $update->getData()];
        });
        $this->client->loginUser($this->member('karim@example.com'));
        $form = $this->client->request('GET', '/arbitre/matchs/'.$id)->filter('#but-exterieur-'.$id)->form();
        $before = $this->version($id);

        $this->client->submit($form);

        $this->assertCount(2, $seenInTheDatabase);
        foreach ($seenInTheDatabase as [$row, $data]) {
            $this->assertIsArray($row);
            $this->assertSame([2, 2, $before + 1], array_map('intval', $row), 'Écrit et validé avant d\'être publié.');
            $this->assertStringContainsString('data-version="'.($before + 1).'"', $data);
        }
        $this->assertStringContainsString('2 - 2', $seenInTheDatabase[0][1]);
    }

    public function testThePublicationHappensUnderTheGameLock(): void
    {
        $id = $this->gameId('Lyon', 'Nantes');
        $held = [];
        HubProbe::before(static function () use ($id, &$held): void {
            // Un autre descripteur de fichier sur le même verrou : s'il n'est pas obtenu, le contrôleur le tient encore.
            $other = (new LockFactory(new FlockStore()))->createLock('scores-game-'.$id);
            $held[] = !$other->acquire(false);
            $other->release();
        });
        $this->client->loginUser($this->member('karim@example.com'));
        $form = $this->client->request('GET', '/arbitre/matchs/'.$id)->filter('#but-domicile-'.$id)->form();

        $this->client->submit($form);

        $this->assertSame([true, true], $held, 'Les deux messages partent sous le verrou du match : ils arrivent dans l\'ordre des versions.');
        $other = (new LockFactory(new FlockStore()))->createLock('scores-game-'.$id);
        $this->assertTrue($other->acquire(false), 'Le verrou est libre ensuite.');
        $other->release();
    }

    public function testAHubFailureKeepsTheScoreAndWarnsTheReferee(): void
    {
        $id = $this->gameId('Lyon', 'Nantes');
        $version = $this->version($id);
        HubProbe::failWith(new RuntimeException('Failed to send an update.'));
        $this->client->loginUser($this->member('karim@example.com'));
        $form = $this->client->request('GET', '/arbitre/matchs/'.$id)->filter('#but-domicile-'.$id)->form();

        $this->client->submit($form);

        $this->assertResponseRedirects('/arbitre/matchs/'.$id, 303);
        $this->assertSame(2, HubProbe::$calls, 'Les deux messages sont essayés.');
        $this->assertSame([3, 1, $version + 1], $this->scoreAndVersion($id), 'Le score reste enregistré.');
        $this->assertSame(1, $this->entryCount($id, 'Karim Benali', 3, 1));
        $crawler = $this->client->followRedirect();
        $this->assertSelectorTextContains('.flash-warning[role="alert"]', self::WARNING);
        $this->assertSelectorTextContains('.flash-success', '3 - 1');
        $this->assertSame((string) ($version + 1), $crawler->filter('#panel-'.$id)->attr('data-version'));
    }

    public function testAPanelFailureAloneDoesNotSayThatTheSpectatorsWereNotTold(): void
    {
        $id = $this->gameId('Lyon', 'Nantes');
        // Le second message est le panneau : le score, lui, est parti.
        HubProbe::failWith(new RuntimeException('Failed to send an update.'), 2);
        $this->client->loginUser($this->member('karim@example.com'));
        $form = $this->client->request('GET', '/arbitre/matchs/'.$id)->filter('#but-domicile-'.$id)->form();

        $this->client->submit($form);

        $this->assertCount(1, HubProbe::$updates);
        $this->assertFalse(HubProbe::$updates[0]->isPrivate());
        $this->client->followRedirect();
        $this->assertSelectorTextContains('.flash-warning[role="alert"]', 'Score enregistré et envoyé aux spectateurs, mais les autres arbitres n\'ont pas pu être prévenus.');
        $this->assertSelectorTextContains('.flash-success', '3 - 1');
    }

    public function testNothingIsPublishedForARefusedAction(): void
    {
        $id = $this->gameId('Lyon', 'Nantes');
        $version = $this->version($id);
        $this->client->loginUser($this->member('karim@example.com'));
        $this->client->request('GET', '/arbitre/matchs/'.$id);

        // Version périmée, action impossible, jeton faux, version illisible, match inconnu : aucun message.
        $this->client->request('POST', '/arbitre/matchs/'.$id.'/but-domicile', ['version' => (string) ($version - 1), '_token' => 'csrf-token']);
        $this->assertResponseRedirects('/arbitre/matchs/'.$id, 303);
        $this->client->request('POST', '/arbitre/matchs/'.$id.'/demarrer', ['version' => (string) $version, '_token' => 'csrf-token']);
        $this->assertResponseRedirects('/arbitre/matchs/'.$id, 303);
        $this->client->request('POST', '/arbitre/matchs/'.$id.'/but-domicile', ['version' => (string) $version, '_token' => 'faux']);
        $this->assertResponseStatusCodeSame(403);
        $this->client->request('POST', '/arbitre/matchs/'.$id.'/but-domicile', ['version' => 'abc', '_token' => 'csrf-token']);
        $this->assertResponseStatusCodeSame(400);
        $this->client->request('POST', '/arbitre/matchs/999999/but-domicile', ['version' => '1', '_token' => 'csrf-token']);
        $this->assertResponseStatusCodeSame(404);

        $this->assertSame(0, HubProbe::$calls);
        $this->assertSame([2, 1, $version], $this->scoreAndVersion($id));
    }

    public function testNothingIsPublishedForAnAnonymousVisitorOrANonReferee(): void
    {
        $id = $this->gameId('Lyon', 'Nantes');
        $version = $this->version($id);

        $this->client->request('POST', '/arbitre/matchs/'.$id.'/but-domicile', ['version' => (string) $version, '_token' => 'csrf-token']);
        $this->assertResponseRedirects('/connexion');
        $this->client->loginUser($this->member('nina@example.com'));
        $this->client->request('POST', '/arbitre/matchs/'.$id.'/but-domicile', ['version' => (string) $version, '_token' => 'csrf-token']);
        $this->assertResponseStatusCodeSame(403);

        $this->assertSame(0, HubProbe::$calls);
    }

    public function testNothingIsPublishedForALostRace(): void
    {
        $id = $this->gameId('Lyon', 'Nantes');
        $this->client->disableReboot();
        $this->client->loginUser($this->member('karim@example.com'));
        $form = $this->client->request('GET', '/arbitre/matchs/'.$id)->filter('#but-domicile-'.$id)->form();
        $colleague = new class {
            public function preFlush(PreFlushEventArgs $args): void
            {
                $args->getObjectManager()->getConnection()->executeStatement('UPDATE game SET away_score = away_score + 1, version = version + 1 WHERE home_team = ?', ['Lyon']);
            }
        };
        $this->entityManager->getEventManager()->addEventListener(Events::preFlush, $colleague);

        $this->client->submit($form);

        $this->assertResponseRedirects('/arbitre/matchs/'.$id, 303);
        $this->assertSame(0, HubProbe::$calls, 'Le collègue publie son propre score ; ici, rien n\'est écrit, donc rien n\'est dit.');
    }

    private function connection(): Connection
    {
        return static::getContainer()->get(Connection::class);
    }

    private function version(int $id): int
    {
        return (int) $this->connection()->fetchOne('SELECT version FROM game WHERE id = ?', [$id]);
    }

    /**
     * @return array{int, int, int}
     */
    private function scoreAndVersion(int $id): array
    {
        $row = $this->connection()->fetchNumeric('SELECT home_score, away_score, version FROM game WHERE id = ?', [$id]);
        $this->assertIsArray($row);

        return [(int) $row[0], (int) $row[1], (int) $row[2]];
    }

    private function entryCount(int $id, string $referee, int $home, int $away): int
    {
        return (int) $this->connection()->fetchOne(
            'SELECT count(*) FROM score_entry e JOIN member m ON m.id = e.referee_id WHERE e.game_id = ? AND m.display_name = ? AND e.home_score_after = ? AND e.away_score_after = ?',
            [$id, $referee, $home, $away],
        );
    }
}
