<?php

namespace App\Tests\Game;

use App\DataFixtures\AppFixtures;
use App\Entity\Game;
use App\Entity\Member;
use App\Entity\ScoreEntry;
use App\Game\GameStatus;
use App\Game\ScoreAction;
use App\Game\Scorekeeper;
use App\Game\ScoreRefused;
use Doctrine\DBAL\Connection;
use Doctrine\ORM\EntityManagerInterface;
use PHPUnit\Framework\Attributes\DataProvider;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Symfony\Component\Clock\Test\ClockSensitiveTrait;
use Symfony\Component\Security\Core\Authentication\Token\Storage\TokenStorageInterface;
use Symfony\Component\Security\Core\Authentication\Token\UsernamePasswordToken;

class ScorekeeperTest extends KernelTestCase
{
    use ClockSensitiveTrait;

    private EntityManagerInterface $entityManager;
    private Connection $connection;
    private Scorekeeper $scorekeeper;

    protected function setUp(): void
    {
        self::mockTime('2027-01-09 12:00:00 UTC');
        self::bootKernel();
        $container = static::getContainer();
        $this->entityManager = $container->get(EntityManagerInterface::class);
        $this->connection = $container->get(Connection::class);
        $container->get(AppFixtures::class)->load($this->entityManager);
        $this->entityManager->clear();
        $this->scorekeeper = $container->get(Scorekeeper::class);
        $this->logInAs('karim@example.com');
    }

    /**
     * @return iterable<string, array{string, string, ScoreAction, GameStatus, int, int}>
     */
    public static function everyAction(): iterable
    {
        // Lyon - Nantes est en cours à 2 - 1 ; Bordeaux - Toulouse est à venir.
        yield 'démarrer' => ['Bordeaux', 'Toulouse', ScoreAction::Start, GameStatus::Live, 0, 0];
        yield 'but à domicile' => ['Lyon', 'Nantes', ScoreAction::HomeGoal, GameStatus::Live, 3, 1];
        yield 'but à l\'extérieur' => ['Lyon', 'Nantes', ScoreAction::AwayGoal, GameStatus::Live, 2, 2];
        yield 'correction à domicile' => ['Lyon', 'Nantes', ScoreAction::HomeUndo, GameStatus::Live, 1, 1];
        yield 'correction à l\'extérieur' => ['Lyon', 'Nantes', ScoreAction::AwayUndo, GameStatus::Live, 2, 0];
        yield 'terminer' => ['Lyon', 'Nantes', ScoreAction::Finish, GameStatus::Finished, 2, 1];
    }

    #[DataProvider('everyAction')]
    public function testEachActionWritesTheScoreAndOneEntry(string $home, string $away, ScoreAction $action, GameStatus $status, int $homeScore, int $awayScore): void
    {
        $id = $this->gameId($home, $away);
        [$before, $versionBefore, $homeBefore, $awayBefore] = [$this->entryCount($id), $this->version($id), $this->score($id)[0], $this->score($id)[1]];

        $entry = $this->scorekeeper->apply($id, $action, $versionBefore);

        $this->assertSame($id, $entry->getGame()->getId());
        $this->assertSame($action, $entry->getAction());
        $this->assertSame([$homeBefore, $awayBefore, $homeScore, $awayScore], [$entry->getHomeScoreBefore(), $entry->getAwayScoreBefore(), $entry->getHomeScoreAfter(), $entry->getAwayScoreAfter()]);
        $this->assertSame('karim@example.com', $entry->getReferee()->getEmail(), 'L\'auteur est le membre connecté.');
        $this->assertSame('2027-01-09 12:00:00', $entry->getOccurredAt()->format('Y-m-d H:i:s'));
        $this->assertSame('UTC', $entry->getOccurredAt()->getTimezone()->getName());
        // Relu en base, par une autre voie que l'entité : le match et le journal sont bien enregistrés.
        $this->assertSame([$homeScore, $awayScore], $this->score($id));
        $this->assertSame($status->value, $this->connection->fetchOne('SELECT status FROM game WHERE id = ?', [$id]));
        $this->assertSame($before + 1, $this->entryCount($id), 'Une seule ligne de journal.');
        $this->assertSame($versionBefore + 1, $this->version($id), 'Un seul enregistrement : la version monte d\'un cran.');
        $this->assertSame(
            [$homeBefore, $awayBefore, $homeScore, $awayScore, $action->value],
            (array) $this->connection->fetchNumeric('SELECT home_score_before, away_score_before, home_score_after, away_score_after, action FROM score_entry WHERE id = ?', [$entry->getId()]),
        );
    }

    public function testAStaleVersionIsRefusedWithTheCurrentScore(): void
    {
        $id = $this->gameId('Lyon', 'Nantes');
        $seen = $this->version($id);
        // Un collègue a saisi un but entre-temps : la version et le score ont changé.
        $this->connection->executeStatement('UPDATE game SET home_score = 3, version = version + 1 WHERE id = ?', [$id]);
        $entries = $this->entryCount($id);

        try {
            $this->scorekeeper->apply($id, ScoreAction::HomeGoal, $seen);
            $this->fail('La version périmée doit être refusée.');
        } catch (ScoreRefused $refused) {
            $this->assertSame('Le score a changé entre-temps : il est maintenant de 3 - 1. Rien n\'a été enregistré.', $refused->getMessage());
        }

        $this->assertSame([3, 1], $this->score($id));
        $this->assertSame($seen + 1, $this->version($id));
        $this->assertSame($entries, $this->entryCount($id));
    }

    public function testTheVersionIsCheckedBeforeTheAction(): void
    {
        // Le match est terminé et la version est périmée : le refus utile est le score actuel, pas l'état.
        $id = $this->gameId('Marseille', 'Lille');

        $this->expectException(ScoreRefused::class);
        $this->expectExceptionMessage('Le score a changé entre-temps : il est maintenant de 0 - 1. Rien n\'a été enregistré.');

        $this->scorekeeper->apply($id, ScoreAction::HomeGoal, $this->version($id) - 1);
    }

    public function testALostRaceAtFlushGivesTheSameMessageAndLeavesTheEntityManagerClosed(): void
    {
        $id = $this->gameId('Lyon', 'Nantes');
        $seen = $this->version($id);
        // Le match est déjà dans l'EntityManager (version vue) quand un collègue l'écrit : seule la base peut refuser.
        $this->entityManager->find(Game::class, $id);
        $this->connection->executeStatement('UPDATE game SET away_score = 2, version = version + 1 WHERE id = ?', [$id]);
        $entries = $this->entryCount($id);

        try {
            $this->scorekeeper->apply($id, ScoreAction::HomeGoal, $seen);
            $this->fail('La course perdue doit être refusée.');
        } catch (ScoreRefused $refused) {
            $this->assertSame('Le score a changé entre-temps : il est maintenant de 2 - 2. Rien n\'a été enregistré.', $refused->getMessage());
        }

        $this->assertFalse($this->entityManager->isOpen(), 'Doctrine ferme l\'EntityManager : le contrôleur ne doit plus s\'en servir.');
        $this->assertSame([2, 2], $this->score($id));
        $this->assertSame($seen + 1, $this->version($id));
        $this->assertSame($entries, $this->entryCount($id), 'Rien n\'est écrit au journal.');
    }

    /**
     * @return iterable<string, array{string, string, ScoreAction, string}>
     */
    public static function refusals(): iterable
    {
        yield 'but sur un match terminé' => ['Marseille', 'Lille', ScoreAction::HomeGoal, 'Cette action n\'est pas possible : le match est « Terminé ».'];
        yield 'terminer un match terminé' => ['Marseille', 'Lille', ScoreAction::Finish, 'Cette action n\'est pas possible : le match est « Terminé ».'];
        yield 'démarrer un match terminé' => ['Marseille', 'Lille', ScoreAction::Start, 'Cette action n\'est pas possible : le match est « Terminé ».'];
        yield 'but sur un match à venir' => ['Bordeaux', 'Toulouse', ScoreAction::AwayGoal, 'Cette action n\'est pas possible : le match est « À venir ».'];
        yield 'terminer un match à venir' => ['Bordeaux', 'Toulouse', ScoreAction::Finish, 'Cette action n\'est pas possible : le match est « À venir ».'];
        yield 'correction sur un match à venir' => ['Bordeaux', 'Toulouse', ScoreAction::HomeUndo, 'Cette action n\'est pas possible : le match est « À venir ».'];
        yield 'démarrer un match en cours' => ['Lyon', 'Nantes', ScoreAction::Start, 'Cette action n\'est pas possible : le match est « En cours ».'];
        yield 'correction à domicile à zéro' => ['Racing d\'Arras & Artois', 'AS Saint-Étienne', ScoreAction::HomeUndo, 'Le score est déjà à zéro.'];
        yield 'correction à l\'extérieur à zéro' => ['Racing d\'Arras & Artois', 'AS Saint-Étienne', ScoreAction::AwayUndo, 'Le score est déjà à zéro.'];
    }

    #[DataProvider('refusals')]
    public function testRefusalMessagesAreExactAndNothingIsWritten(string $home, string $away, ScoreAction $action, string $message): void
    {
        $id = $this->gameId($home, $away);
        $version = $this->version($id);
        $score = $this->score($id);
        $entries = $this->entryCount($id);

        try {
            $this->scorekeeper->apply($id, $action, $version);
            $this->fail('L\'action doit être refusée.');
        } catch (ScoreRefused $refused) {
            $this->assertSame($message, $refused->getMessage());
        }

        $this->assertSame($version, $this->version($id));
        $this->assertSame($score, $this->score($id));
        $this->assertSame($entries, $this->entryCount($id));
        $this->assertTrue($this->entityManager->isOpen(), 'Un refus par les règles ne ferme pas l\'EntityManager.');
    }

    public function testACorrectionIsAllowedWhereTheOtherTeamIsAtZero(): void
    {
        // 1 - 0 après un but : corriger l'extérieur, déjà à zéro, est refusé ; corriger le domicile est permis.
        $id = $this->gameId('Racing d\'Arras & Artois', 'AS Saint-Étienne');
        $this->scorekeeper->apply($id, ScoreAction::HomeGoal, $this->version($id));
        $this->entityManager->clear();

        try {
            $this->scorekeeper->apply($id, ScoreAction::AwayUndo, $this->version($id));
            $this->fail('L\'extérieur est à zéro.');
        } catch (ScoreRefused $refused) {
            $this->assertSame('Le score est déjà à zéro.', $refused->getMessage());
        }
        $entry = $this->scorekeeper->apply($id, ScoreAction::HomeUndo, $this->version($id));

        $this->assertSame([1, 0, 0, 0], [$entry->getHomeScoreBefore(), $entry->getAwayScoreBefore(), $entry->getHomeScoreAfter(), $entry->getAwayScoreAfter()]);
    }

    public function testAnUnknownGameIsRefused(): void
    {
        $this->expectException(ScoreRefused::class);
        $this->expectExceptionMessage('Ce match n\'existe pas.');

        $this->scorekeeper->apply(2147483647, ScoreAction::Start, 1);
    }

    public function testTheGameIsAlwaysReadAgainByItsId(): void
    {
        // Le contrat est un identifiant, jamais un objet : aucune autre signature n'est acceptée.
        $parameters = (new \ReflectionMethod(Scorekeeper::class, 'apply'))->getParameters();

        $this->assertSame(['gameId' => 'int', 'action' => ScoreAction::class, 'seenVersion' => 'int'], array_combine(
            array_map(static fn (\ReflectionParameter $p) => $p->getName(), $parameters),
            array_map(static fn (\ReflectionParameter $p) => (string) $p->getType(), $parameters),
        ));
        $this->assertSame(ScoreEntry::class, (string) (new \ReflectionMethod(Scorekeeper::class, 'apply'))->getReturnType());
    }

    public function testWithoutAMemberNothingIsWritten(): void
    {
        static::getContainer()->get(TokenStorageInterface::class)->setToken(null);
        $id = $this->gameId('Lyon', 'Nantes');
        $version = $this->version($id);

        $this->expectException(\LogicException::class);
        $this->expectExceptionMessage('arbitre connecté');

        $this->scorekeeper->apply($id, ScoreAction::HomeGoal, $version);
    }

    private function logInAs(string $email): void
    {
        $member = $this->entityManager->getRepository(Member::class)->findOneBy(['email' => $email]);
        $this->assertInstanceOf(Member::class, $member);
        static::getContainer()->get(TokenStorageInterface::class)->setToken(new UsernamePasswordToken($member, 'main', $member->getRoles()));
    }

    private function gameId(string $homeTeam, string $awayTeam): int
    {
        return (int) $this->connection->fetchOne('SELECT id FROM game WHERE home_team = ? AND away_team = ?', [$homeTeam, $awayTeam]);
    }

    private function version(int $id): int
    {
        return (int) $this->connection->fetchOne('SELECT version FROM game WHERE id = ?', [$id]);
    }

    /**
     * @return array{int, int}
     */
    private function score(int $id): array
    {
        $row = $this->connection->fetchNumeric('SELECT home_score, away_score FROM game WHERE id = ?', [$id]);
        $this->assertIsArray($row);

        return [(int) $row[0], (int) $row[1]];
    }

    private function entryCount(int $id): int
    {
        return (int) $this->connection->fetchOne('SELECT count(*) FROM score_entry WHERE game_id = ?', [$id]);
    }
}
