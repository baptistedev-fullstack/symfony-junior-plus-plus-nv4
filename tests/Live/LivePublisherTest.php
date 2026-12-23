<?php

namespace App\Tests\Live;

use App\DataFixtures\AppFixtures;
use App\Entity\Game;
use App\Entity\Member;
use App\Live\Delivery;
use App\Live\GameTopics;
use App\Live\HubBudget;
use App\Live\LivePublisher;
use App\Repository\ScoreEntryRepository;
use App\Tests\Support\HubProbe;
use Doctrine\DBAL\Connection;
use Doctrine\ORM\EntityManagerInterface;
use PHPUnit\Framework\Attributes\DataProvider;
use Psr\Log\AbstractLogger;
use Psr\Log\LoggerInterface;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Symfony\Component\Clock\Test\ClockSensitiveTrait;
use Symfony\Component\HttpClient\MockHttpClient;
use Symfony\Component\HttpClient\Response\MockResponse;
use Symfony\Component\Mercure\Exception\InvalidArgumentException;
use Symfony\Component\Mercure\Exception\RuntimeException;
use Symfony\Component\Mercure\Hub;
use Symfony\Component\Mercure\HubInterface;
use Symfony\Component\Mercure\MockHub;
use Symfony\Component\Mercure\RemoteHubInterface;
use Twig\Environment;

class LivePublisherTest extends KernelTestCase
{
    use ClockSensitiveTrait;

    private EntityManagerInterface $entityManager;
    private LivePublisher $publisher;

    protected function setUp(): void
    {
        self::mockTime('2027-01-09 12:00:00 UTC');
        HubProbe::reset();
        self::bootKernel();
        $container = static::getContainer();
        $this->entityManager = $container->get(EntityManagerInterface::class);
        $container->get(AppFixtures::class)->load($this->entityManager);
        $this->entityManager->clear();
        $this->publisher = $container->get(LivePublisher::class);
    }

    public function testScoreIsPublicAndPanelIsPrivate(): void
    {
        $game = $this->game('Lyon', 'Nantes');
        $id = (int) $game->getId();
        $version = $game->getVersion();

        $this->assertSame(Delivery::Complete, $this->publisher->publish($game));

        $this->assertCount(2, HubProbe::$updates);
        [$score, $panel] = HubProbe::$updates;
        $this->assertSame([GameTopics::game($id), GameTopics::ALL], $score->getTopics());
        $this->assertFalse($score->isPrivate());
        $this->assertSame([GameTopics::refereeing($id)], $panel->getTopics());
        $this->assertTrue($panel->isPrivate(), 'Le panneau ne part qu\'aux abonnés autorisés.');
        // Le balisage exact : remplacement par morphing (le focus de l'arbitre reste sur son bouton), version sur le fragment ET sur l'élément.
        $this->assertMatchesRegularExpression(
            \sprintf('#^<turbo-stream action="replace" method="morph" target="score-%1$d" data-version="%2$d">\s*<template>\s*<div id="score-%1$d" data-version="%2$d" class="score">#', $id, $version),
            $score->getData(),
        );
        $this->assertMatchesRegularExpression(
            \sprintf('#^<turbo-stream action="replace" method="morph" target="panel-%1$d" data-version="%2$d">\s*<template>\s*<div id="panel-%1$d" data-version="%2$d" class="panel">#', $id, $version),
            $panel->getData(),
        );
        $this->assertStringContainsString('2 - 1', $score->getData());
        $this->assertStringContainsString('Karim Benali', $panel->getData(), 'Le panneau privé montre le journal.');
        $this->assertStringContainsString('name="_token" value="csrf-token"', $panel->getData());
    }

    public function testThePublicMessageNeverNamesAReferee(): void
    {
        $members = $this->entityManager->getRepository(Member::class)->findAll();
        $this->assertGreaterThanOrEqual(3, \count($members));
        $games = $this->entityManager->getRepository(Game::class)->findAll();
        $this->assertCount(5, $games);

        foreach ($games as $game) {
            HubProbe::reset();
            $this->assertSame(Delivery::Complete, $this->publisher->publish($game));
            $public = HubProbe::$updates[0]->getData();
            $this->assertFalse(HubProbe::$updates[0]->isPrivate());
            foreach ($members as $member) {
                foreach ([$member->getDisplayName(), $member->getEmail(), strstr($member->getEmail(), '@', true), explode(' ', $member->getDisplayName())[0]] as $needle) {
                    $this->assertStringNotContainsStringIgnoringCase((string) $needle, $public, $game->getHomeTeam().' : '.$needle);
                    $this->assertStringNotContainsStringIgnoringCase(htmlspecialchars((string) $needle), $public);
                }
            }
            foreach (['Journal', 'journal', 'arbitre', 'panel', '_token', 'form'] as $word) {
                $this->assertStringNotContainsString($word, $public, $game->getHomeTeam());
            }
        }
    }

    public function testTeamNamesAreEscapedInTheStream(): void
    {
        $id = $this->gameId('Lyon', 'Nantes');
        static::getContainer()->get(Connection::class)->executeStatement('UPDATE game SET home_team = ?, away_team = ? WHERE id = ?', ['A & <b>l\'équipe</b>', '"Les" <i>autres</i>', $id]);
        $this->entityManager->clear();

        $game = $this->entityManager->getRepository(Game::class)->find($id);
        $this->assertInstanceOf(Game::class, $game);

        $this->assertSame(Delivery::Complete, $this->publisher->publish($game));

        foreach (HubProbe::$updates as $update) {
            $data = $update->getData();
            $this->assertStringContainsString('A &amp; &lt;b&gt;l&#039;équipe&lt;/b&gt;', $data);
            $this->assertStringContainsString('&quot;Les&quot; &lt;i&gt;autres&lt;/i&gt;', $data);
            $this->assertStringNotContainsString('<b>', $data);
            $this->assertStringNotContainsString('<i>', $data);
            $this->assertStringNotContainsString('A & ', $data);
        }
    }

    /**
     * @return iterable<string, array{?int, int, Delivery}>
     */
    public static function failures(): iterable
    {
        yield 'le premier message échoue' => [1, 1, Delivery::ScoreMissing];
        yield 'le second échoue' => [2, 1, Delivery::ScoreOnly];
        yield 'les deux échouent' => [null, 0, Delivery::ScoreMissing];
    }

    #[DataProvider('failures')]
    public function testAHubFailureOfOneMessageDoesNotStopTheOtherAndIsReported(?int $failingCall, int $received, Delivery $expected): void
    {
        HubProbe::failWith(new RuntimeException('Failed to send an update.'), $failingCall);

        $delivery = $this->publisher->publish($this->game('Lyon', 'Nantes'));

        $this->assertSame($expected, $delivery);
        $this->assertSame(2, HubProbe::$calls, 'Les deux messages sont essayés.');
        $this->assertCount($received, HubProbe::$updates);
    }

    public function testAnyErrorIsCaughtNeverThrown(): void
    {
        foreach ([new InvalidArgumentException('The provided JWT is not valid.'), new \LogicException('autre'), new \TypeError('type')] as $failure) {
            HubProbe::reset();
            HubProbe::failWith($failure);

            $this->assertSame(Delivery::ScoreMissing, $this->publisher->publish($this->game('Lyon', 'Nantes')), $failure::class);
            $this->assertSame(2, HubProbe::$calls);
        }
    }

    public function testEachFailureIsLoggedOnceAsAnErrorWithoutContent(): void
    {
        $logger = $this->recordingLogger();
        $publisher = $this->publisherWith($logger, $this->probeHub());
        HubProbe::failWith(new RuntimeException('Failed to send an update.'));

        $this->assertSame(Delivery::ScoreMissing, $publisher->publish($this->game('Lyon', 'Nantes')));

        $this->assertCount(2, $logger->records);
        foreach ($logger->records as [$level, $message, $context]) {
            $this->assertSame('error', $level);
            $this->assertStringContainsString('Mercure', $message);
            $this->assertArrayHasKey('topics', $context);
            $this->assertArrayNotHasKey('exception', $context, 'L\'exception entière (et sa trace) n\'est pas écrite.');
            $this->assertStringNotContainsString('Karim', json_encode($context, \JSON_THROW_ON_ERROR | \JSON_UNESCAPED_UNICODE));
        }
        $this->assertSame([[GameTopics::game($this->gameId('Lyon', 'Nantes')), GameTopics::ALL], [GameTopics::refereeing($this->gameId('Lyon', 'Nantes'))]], array_column(array_column($logger->records, 2), 'topics'));
    }

    /**
     * Le vrai Hub, avec un faux client HTTP : le hub refuse la clé (403), ou ne répond pas. Rien de ce qui sert à s'authentifier
     * n'est dans le journal : ni le jeton envoyé, ni la clé qui le signe, ni le contenu des messages.
     *
     * La réponse peut répéter ce qu'elle a reçu : le client HTTP met le titre et le détail d'un corps JSON dans le message de son exception.
     *
     * @return iterable<string, array{\Closure(array<string, mixed>): MockResponse}>
     */
    public static function hubFailures(): iterable
    {
        yield 'le hub refuse la clé' => [static fn () => new MockResponse('Unauthorized : token eyJleHBsb2l0.eyJzZWNyZXQ.c2lnbmU', ['http_code' => 403])];
        yield 'le hub ne répond pas' => [static fn () => new MockResponse('', ['error' => 'Idle timeout reached for "http://localhost/.well-known/mercure"'])];
        yield 'le hub est en panne' => [static fn () => new MockResponse('boom', ['http_code' => 500])];
        yield 'le hub répond en problem+json et répète le jeton reçu' => [static fn (array $options) => new MockResponse(
            json_encode(['type' => 'about:blank', 'title' => 'Jeton refusé', 'detail' => 'Reçu : '.$options['normalized_headers']['authorization'][0]], \JSON_THROW_ON_ERROR),
            ['http_code' => 401, 'response_headers' => ['Content-Type' => 'application/problem+json']],
        )];
    }

    /**
     * @param \Closure(array<string, mixed>): MockResponse $response
     */
    #[DataProvider('hubFailures')]
    public function testTheErrorLogHasNeitherTokenNorKeyNorContent(\Closure $response): void
    {
        $sent = [];
        $realHub = static::getContainer()->get('mercure.hub.default');
        $this->assertInstanceOf(RemoteHubInterface::class, $realHub);
        $client = new MockHttpClient(static function (string $method, string $url, array $options) use (&$sent, $response) {
            $sent[] = $options;

            return $response($options);
        });
        $hub = new Hub('http://localhost/.well-known/mercure', $realHub->getProvider(), null, null, $client);
        $logger = $this->recordingLogger();

        $this->assertSame(Delivery::ScoreMissing, $this->publisherWith($logger, $hub)->publish($this->game('Lyon', 'Nantes')));

        $this->assertCount(2, $sent, 'Les deux messages sont essayés, avec un vrai jeton.');
        $token = (string) $realHub->getProvider()->getJwt();
        $this->assertMatchesRegularExpression('/^eyJ/', $token);
        $secret = (string) ($_SERVER['MERCURE_JWT_SECRET'] ?? '');
        $this->assertNotSame('', $secret);
        $logged = json_encode($logger->records, \JSON_THROW_ON_ERROR | \JSON_UNESCAPED_UNICODE | \JSON_UNESCAPED_SLASHES);
        $this->assertCount(2, $logger->records);
        foreach ([$token, explode('.', $token)[1], $secret, 'eyJ', 'Bearer', 'Authorization', 'Karim', 'Léa', 'karim@', 'csrf-token', 'turbo-stream'] as $forbidden) {
            $this->assertStringNotContainsString($forbidden, $logged);
        }
    }

    public function testAnHttpErrorOnlyLogsItsStatusCode(): void
    {
        $realHub = static::getContainer()->get('mercure.hub.default');
        $this->assertInstanceOf(RemoteHubInterface::class, $realHub);
        $client = new MockHttpClient(static fn (): MockResponse => new MockResponse(
            '{"title":"Jeton refusé","detail":"texte du hub"}',
            ['http_code' => 401, 'response_headers' => ['Content-Type' => 'application/problem+json']],
        ));
        $logger = $this->recordingLogger();

        $this->assertSame(Delivery::ScoreMissing, $this->publisherWith($logger, new Hub('http://localhost/.well-known/mercure', $realHub->getProvider(), null, null, $client))->publish($this->game('Lyon', 'Nantes')));

        $this->assertCount(2, $logger->records);
        foreach ($logger->records as [, , $context]) {
            $this->assertSame('Failed to send an update. < HTTP 401', $context['reason'], 'Le code, rien du corps de la réponse.');
        }
    }

    public function testTheBudgetStartsWhenThePublicationStarts(): void
    {
        $budget = new HubBudget(3.0);
        $publisher = new LivePublisher($this->probeHub(), $budget, static::getContainer()->get(Environment::class), static::getContainer()->get(ScoreEntryRepository::class), $this->recordingLogger());
        $this->assertNull($budget->remaining(), 'Pas de budget avant la publication.');

        HubProbe::before(function () use ($budget): void {
            $this->assertEqualsWithDelta(3.0, $budget->remaining(), 0.5);
        });
        $this->assertSame(Delivery::Complete, $publisher->publish($this->game('Lyon', 'Nantes')));
        $this->assertSame(2, HubProbe::$calls);
    }

    private function probeHub(): HubInterface
    {
        return static::getContainer()->get(MockHub::class);
    }

    private function publisherWith(LoggerInterface $logger, HubInterface $hub): LivePublisher
    {
        $container = static::getContainer();

        return new LivePublisher($hub, new HubBudget(3.0), $container->get(Environment::class), $container->get(ScoreEntryRepository::class), $logger);
    }

    /**
     * @return AbstractLogger&object{records: list<array{string, string, array<string, mixed>}>}
     */
    private function recordingLogger(): AbstractLogger
    {
        return new class extends AbstractLogger {
            /** @var list<array{string, string, array<string, mixed>}> */
            public array $records = [];

            public function log($level, \Stringable|string $message, array $context = []): void
            {
                $this->records[] = [(string) $level, (string) $message, $context];
            }
        };
    }

    private function game(string $homeTeam, string $awayTeam): Game
    {
        $game = $this->entityManager->getRepository(Game::class)->findOneBy(['homeTeam' => $homeTeam, 'awayTeam' => $awayTeam]);
        $this->assertInstanceOf(Game::class, $game);

        return $game;
    }

    private function gameId(string $homeTeam, string $awayTeam): int
    {
        return (int) $this->game($homeTeam, $awayTeam)->getId();
    }
}
