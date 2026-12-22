<?php

namespace App\Tests\Entity;

use App\Entity\Game;
use App\Entity\ScoreEntry;
use App\Game\GameStatus;
use App\Game\ScoreAction;
use Doctrine\DBAL\Connection;
use Doctrine\ORM\EntityManagerInterface;
use PHPUnit\Framework\Attributes\DataProvider;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;

class GameTest extends KernelTestCase
{
    /**
     * Seuls ces cas sont permis, écrits en dur : tableau des actions de la conception. Tout autre cas est refusé.
     * Chaque entrée est un état, le score « domicile-extérieur », et l'action. Une correction demande un score
     * positif de l'équipe corrigée : à 1-0, seule celle du domicile est permise, et à 0-1 seule celle de l'extérieur.
     */
    private const array PERMITTED = [
        ['scheduled', '0-0', 'demarrer'],
        ['live', '0-0', 'but-domicile'],
        ['live', '0-0', 'but-exterieur'],
        ['live', '0-0', 'terminer'],
        ['live', '1-0', 'but-domicile'],
        ['live', '1-0', 'but-exterieur'],
        ['live', '1-0', 'corriger-domicile'],
        ['live', '1-0', 'terminer'],
        ['live', '0-1', 'but-domicile'],
        ['live', '0-1', 'but-exterieur'],
        ['live', '0-1', 'corriger-exterieur'],
        ['live', '0-1', 'terminer'],
        ['live', '1-1', 'but-domicile'],
        ['live', '1-1', 'but-exterieur'],
        ['live', '1-1', 'corriger-domicile'],
        ['live', '1-1', 'corriger-exterieur'],
        ['live', '1-1', 'terminer'],
    ];

    /**
     * Un match à venir a toujours le score 0 - 0 : il n'existe pas à 1 - 0. Les deux autres états sont essayés aux quatre couples.
     *
     * @return iterable<string, array{GameStatus, int, int, ScoreAction}>
     */
    public static function everyCase(): iterable
    {
        foreach (GameStatus::cases() as $status) {
            $scores = GameStatus::Scheduled === $status ? [[0, 0]] : [[0, 0], [1, 0], [0, 1], [1, 1]];
            foreach ($scores as [$home, $away]) {
                foreach (ScoreAction::cases() as $action) {
                    yield \sprintf('%s, score %d - %d, %s', $status->value, $home, $away, $action->value) => [$status, $home, $away, $action];
                }
            }
        }
    }

    #[DataProvider('everyCase')]
    public function testAllowsAndApply(GameStatus $status, int $home, int $away, ScoreAction $action): void
    {
        $game = self::gameIn($status, $home, $away);
        $permitted = \in_array([$status->value, $home.'-'.$away, $action->value], self::PERMITTED, true);

        $this->assertSame($permitted, $game->allows($action));

        if (!$permitted) {
            try {
                $game->apply($action);
                $this->fail('Une action non permise doit lancer une LogicException.');
            } catch (\LogicException) {
                $this->assertSame([$status, $home, $away], [$game->getStatus(), $game->getHomeScore(), $game->getAwayScore()], 'Un refus ne change rien.');
            }

            return;
        }

        $game->apply($action);

        [$expectedStatus, $expectedHome, $expectedAway] = match ($action) {
            ScoreAction::Start => [GameStatus::Live, $home, $away],
            ScoreAction::HomeGoal => [GameStatus::Live, $home + 1, $away],
            ScoreAction::AwayGoal => [GameStatus::Live, $home, $away + 1],
            ScoreAction::HomeUndo => [GameStatus::Live, $home - 1, $away],
            ScoreAction::AwayUndo => [GameStatus::Live, $home, $away - 1],
            ScoreAction::Finish => [GameStatus::Finished, $home, $away],
        };
        $this->assertSame([$expectedStatus, $expectedHome, $expectedAway], [$game->getStatus(), $game->getHomeScore(), $game->getAwayScore()]);
    }

    public function testAFinishedGameAllowsNothingAndAScoreNeverGoesBelowZero(): void
    {
        $finished = self::gameIn(GameStatus::Finished, 1, 0);
        foreach (ScoreAction::cases() as $action) {
            $this->assertFalse($finished->allows($action), $action->value);
        }

        $live = self::gameIn(GameStatus::Live, 0, 0);
        $this->assertFalse($live->allows(ScoreAction::HomeUndo));
        $this->expectException(\LogicException::class);
        $live->apply(ScoreAction::HomeUndo);
    }

    public function testNothingButApplyChangesTheStatusOrTheScores(): void
    {
        $this->assertSame(
            ['__construct', 'allows', 'apply', 'getAwayScore', 'getAwayTeam', 'getHomeScore', 'getHomeTeam', 'getId', 'getKickoffAt', 'getStatus', 'getVersion'],
            self::publicMethods(Game::class),
        );
    }

    public function testAScoreEntryCannotBeChanged(): void
    {
        $this->assertSame(
            ['__construct', 'getAction', 'getAwayScoreAfter', 'getAwayScoreBefore', 'getGame', 'getHomeScoreAfter', 'getHomeScoreBefore', 'getId', 'getOccurredAt', 'getReferee'],
            self::publicMethods(ScoreEntry::class),
        );
    }

    public function testActionsAndStatusesHaveFrenchLabels(): void
    {
        $this->assertSame(
            ['scheduled' => 'À venir', 'live' => 'En cours', 'finished' => 'Terminé'],
            array_combine(array_map(static fn (GameStatus $status) => $status->value, GameStatus::cases()), array_map(static fn (GameStatus $status) => $status->label(), GameStatus::cases())),
        );
        foreach (ScoreAction::cases() as $action) {
            $this->assertNotSame('', $action->label(), $action->value);
        }
    }

    public function testVersionIncreasesAtEachSave(): void
    {
        self::bootKernel();
        $entityManager = static::getContainer()->get(EntityManagerInterface::class);
        $game = new Game('Lyon', 'Nantes', new \DateTimeImmutable('2027-01-09 19:00:00 UTC'));
        $entityManager->persist($game);
        $entityManager->flush();
        $id = $game->getId();
        $this->assertSame(1, $this->versionInDatabase($id));

        $game->apply(ScoreAction::Start);
        $entityManager->flush();
        $this->assertSame(2, $this->versionInDatabase($id));

        $game->apply(ScoreAction::HomeGoal);
        $entityManager->flush();
        $this->assertSame(3, $this->versionInDatabase($id));

        // Aucun changement : aucune écriture, donc la même version.
        $entityManager->flush();
        $this->assertSame(3, $this->versionInDatabase($id));

        $entityManager->clear();
        $reloaded = $entityManager->find(Game::class, $id);
        $this->assertInstanceOf(Game::class, $reloaded);
        $this->assertSame(3, $reloaded->getVersion());
        $this->assertSame([GameStatus::Live, 1, 0], [$reloaded->getStatus(), $reloaded->getHomeScore(), $reloaded->getAwayScore()]);
    }

    public function testTheVersionCountsSavesNotActions(): void
    {
        self::bootKernel();
        $entityManager = static::getContainer()->get(EntityManagerInterface::class);
        $game = new Game('Lyon', 'Nantes', new \DateTimeImmutable('2027-01-09 19:00:00 UTC'));
        $game->apply(ScoreAction::Start);
        $entityManager->persist($game);
        $entityManager->flush();
        $id = $game->getId();
        $this->assertSame(1, $this->versionInDatabase($id));

        // Deux actions, un seul enregistrement : une seule version de plus. Une saisie écrit donc une action par flush().
        $game->apply(ScoreAction::HomeGoal);
        $game->apply(ScoreAction::AwayGoal);
        $entityManager->flush();
        $this->assertSame(2, $this->versionInDatabase($id));

        // Un but puis sa correction avant le flush : rien à écrire, la version ne bouge pas.
        $game->apply(ScoreAction::HomeGoal);
        $game->apply(ScoreAction::HomeUndo);
        $entityManager->flush();
        $this->assertSame(2, $this->versionInDatabase($id));
        $this->assertSame(2, $game->getVersion());
    }

    public function testPhpRunsInUtcWhateverTheIni(): void
    {
        date_default_timezone_set('Asia/Tokyo');
        self::bootKernel();

        $this->assertSame('UTC', date_default_timezone_get());
    }

    public function testTheKickoffIsKeptInUtc(): void
    {
        $game = new Game('Lyon', 'Nantes', new \DateTimeImmutable('2027-01-09 20:00:00 Europe/Paris'));

        $this->assertSame('2027-01-09T19:00:00+00:00', $game->getKickoffAt()->format(\DATE_ATOM));
    }

    private static function gameIn(GameStatus $status, int $home, int $away): Game
    {
        $game = new Game('Lyon', 'Nantes', new \DateTimeImmutable('2027-01-09 19:00:00 UTC'));
        if (GameStatus::Scheduled === $status) {
            return $game;
        }
        $game->apply(ScoreAction::Start);
        for ($goal = 0; $goal < $home; ++$goal) {
            $game->apply(ScoreAction::HomeGoal);
        }
        for ($goal = 0; $goal < $away; ++$goal) {
            $game->apply(ScoreAction::AwayGoal);
        }
        if (GameStatus::Finished === $status) {
            $game->apply(ScoreAction::Finish);
        }

        return $game;
    }

    /**
     * @param class-string $class
     *
     * @return list<string>
     */
    private static function publicMethods(string $class): array
    {
        $names = array_map(static fn (\ReflectionMethod $method) => $method->getName(), (new \ReflectionClass($class))->getMethods(\ReflectionMethod::IS_PUBLIC));
        sort($names);

        return $names;
    }

    private function versionInDatabase(?int $id): int
    {
        return (int) static::getContainer()->get(Connection::class)->fetchOne('SELECT version FROM game WHERE id = ?', [$id]);
    }
}
