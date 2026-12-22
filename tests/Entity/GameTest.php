<?php

namespace App\Tests\Entity;

use App\Entity\Game;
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
     * Chaque entrée est un état, le score des deux équipes, et l'action.
     */
    private const array PERMITTED = [
        ['scheduled', 0, 'demarrer'],
        ['live', 0, 'but-domicile'],
        ['live', 0, 'but-exterieur'],
        ['live', 0, 'terminer'],
        ['live', 1, 'but-domicile'],
        ['live', 1, 'but-exterieur'],
        ['live', 1, 'corriger-domicile'],
        ['live', 1, 'corriger-exterieur'],
        ['live', 1, 'terminer'],
    ];

    /**
     * Un match à venir a toujours le score 0 - 0 : il n'existe pas à 1 - 1. Les deux autres états sont essayés aux deux scores.
     *
     * @return iterable<string, array{GameStatus, int, ScoreAction}>
     */
    public static function everyCase(): iterable
    {
        foreach (GameStatus::cases() as $status) {
            foreach (GameStatus::Scheduled === $status ? [0] : [0, 1] as $score) {
                foreach (ScoreAction::cases() as $action) {
                    yield \sprintf('%s, score %d - %d, %s', $status->value, $score, $score, $action->value) => [$status, $score, $action];
                }
            }
        }
    }

    #[DataProvider('everyCase')]
    public function testAllowsAndApply(GameStatus $status, int $score, ScoreAction $action): void
    {
        $game = self::gameIn($status, $score);
        $permitted = \in_array([$status->value, $score, $action->value], self::PERMITTED, true);

        $this->assertSame($permitted, $game->allows($action));

        if (!$permitted) {
            try {
                $game->apply($action);
                $this->fail('Une action non permise doit lancer une LogicException.');
            } catch (\LogicException) {
                $this->assertSame([$status, $score, $score], [$game->getStatus(), $game->getHomeScore(), $game->getAwayScore()], 'Un refus ne change rien.');
            }

            return;
        }

        $game->apply($action);

        [$expectedStatus, $expectedHome, $expectedAway] = match ($action) {
            ScoreAction::Start => [GameStatus::Live, $score, $score],
            ScoreAction::HomeGoal => [GameStatus::Live, $score + 1, $score],
            ScoreAction::AwayGoal => [GameStatus::Live, $score, $score + 1],
            ScoreAction::HomeUndo => [GameStatus::Live, $score - 1, $score],
            ScoreAction::AwayUndo => [GameStatus::Live, $score, $score - 1],
            ScoreAction::Finish => [GameStatus::Finished, $score, $score],
        };
        $this->assertSame([$expectedStatus, $expectedHome, $expectedAway], [$game->getStatus(), $game->getHomeScore(), $game->getAwayScore()]);
    }

    public function testAFinishedGameAllowsNothingAndAScoreNeverGoesBelowZero(): void
    {
        $finished = self::gameIn(GameStatus::Finished, 1);
        foreach (ScoreAction::cases() as $action) {
            $this->assertFalse($finished->allows($action), $action->value);
        }

        $live = self::gameIn(GameStatus::Live, 0);
        $this->assertFalse($live->allows(ScoreAction::HomeUndo));
        $this->expectException(\LogicException::class);
        $live->apply(ScoreAction::HomeUndo);
    }

    public function testNothingButApplyChangesTheStatusOrTheScores(): void
    {
        $setters = array_filter(
            (new \ReflectionClass(Game::class))->getMethods(\ReflectionMethod::IS_PUBLIC),
            static fn (\ReflectionMethod $method) => str_starts_with($method->getName(), 'set'),
        );

        $this->assertSame([], array_map(static fn (\ReflectionMethod $method) => $method->getName(), $setters));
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

    public function testTheKickoffIsKeptInUtc(): void
    {
        $game = new Game('Lyon', 'Nantes', new \DateTimeImmutable('2027-01-09 20:00:00 Europe/Paris'));

        $this->assertSame('2027-01-09T19:00:00+00:00', $game->getKickoffAt()->format(\DATE_ATOM));
    }

    private static function gameIn(GameStatus $status, int $score): Game
    {
        $game = new Game('Lyon', 'Nantes', new \DateTimeImmutable('2027-01-09 19:00:00 UTC'));
        if (GameStatus::Scheduled === $status) {
            return $game;
        }
        $game->apply(ScoreAction::Start);
        for ($goal = 0; $goal < $score; ++$goal) {
            $game->apply(ScoreAction::HomeGoal);
            $game->apply(ScoreAction::AwayGoal);
        }
        if (GameStatus::Finished === $status) {
            $game->apply(ScoreAction::Finish);
        }

        return $game;
    }

    private function versionInDatabase(?int $id): int
    {
        return (int) static::getContainer()->get(Connection::class)->fetchOne('SELECT version FROM game WHERE id = ?', [$id]);
    }
}
