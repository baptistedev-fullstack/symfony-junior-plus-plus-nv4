<?php

namespace App\Tests\DataFixtures;

use App\DataFixtures\AppFixtures;
use App\Entity\Game;
use App\Entity\Member;
use App\Entity\ScoreEntry;
use App\Game\GameStatus;
use App\Repository\ScoreEntryRepository;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Symfony\Component\PasswordHasher\Hasher\UserPasswordHasherInterface;

class AppFixturesTest extends KernelTestCase
{
    private EntityManagerInterface $entityManager;

    protected function setUp(): void
    {
        self::bootKernel();
        $this->entityManager = static::getContainer()->get(EntityManagerInterface::class);
        static::getContainer()->get(AppFixtures::class)->load($this->entityManager);
        $this->entityManager->clear();
    }

    public function testFixturesCoverEveryStatusAndJournalLeadsToTheScore(): void
    {
        $games = $this->entityManager->getRepository(Game::class)->findAll();
        $this->assertCount(5, $games);
        $this->assertEqualsCanonicalizing(
            array_map(static fn (GameStatus $status) => $status, GameStatus::cases()),
            array_values(array_unique(array_map(static fn (Game $game) => $game->getStatus(), $games), \SORT_REGULAR)),
        );

        $entries = static::getContainer()->get(ScoreEntryRepository::class);
        $replayed = 0;
        foreach ($games as $game) {
            $journal = array_reverse($entries->findLatest($game, 100));
            // Le journal rejoué sur un match neuf redonne l'état, le score et la version du match enregistré.
            $replay = new Game($game->getHomeTeam(), $game->getAwayTeam(), $game->getKickoffAt());
            foreach ($journal as $entry) {
                $context = \sprintf('%s - %s : %s', $game->getHomeTeam(), $game->getAwayTeam(), $entry->getAction()->value);
                $this->assertSame([$replay->getHomeScore(), $replay->getAwayScore()], [$entry->getHomeScoreBefore(), $entry->getAwayScoreBefore()], $context);
                $replay->apply($entry->getAction());
                $this->assertSame([$replay->getHomeScore(), $replay->getAwayScore()], [$entry->getHomeScoreAfter(), $entry->getAwayScoreAfter()], $context);
                ++$replayed;
            }
            $this->assertSame([$game->getStatus(), $game->getHomeScore(), $game->getAwayScore()], [$replay->getStatus(), $replay->getHomeScore(), $replay->getAwayScore()], $game->getHomeTeam());
            // Un enregistrement par action, plus l'insertion : la version compte les enregistrements, et chaque action a le sien.
            $this->assertSame(1 + \count($journal), $game->getVersion(), $game->getHomeTeam());
            $this->assertSame([] === $journal, GameStatus::Scheduled === $game->getStatus(), $game->getHomeTeam());
        }
        $this->assertGreaterThan(0, $replayed);
    }

    public function testALiveGameHasAJournalWithACorrection(): void
    {
        $lyon = $this->entityManager->getRepository(Game::class)->findOneBy(['homeTeam' => 'Lyon', 'awayTeam' => 'Nantes']);
        $this->assertInstanceOf(Game::class, $lyon);

        $journal = static::getContainer()->get(ScoreEntryRepository::class)->findLatest($lyon);

        $this->assertSame([GameStatus::Live, 2, 1], [$lyon->getStatus(), $lyon->getHomeScore(), $lyon->getAwayScore()]);
        $this->assertContains('corriger-domicile', array_map(static fn (ScoreEntry $entry) => $entry->getAction()->value, $journal));
        // Le plus récent d'abord, et chaque ligne porte son auteur.
        $this->assertSame('corriger-domicile', $journal[0]->getAction()->value);
        $this->assertSame('Karim Benali', $journal[0]->getReferee()->getDisplayName());
    }

    public function testATeamNameHasAnApostropheAndAnAmpersand(): void
    {
        $names = [];
        foreach ($this->entityManager->getRepository(Game::class)->findAll() as $game) {
            $names[] = $game->getHomeTeam();
            $names[] = $game->getAwayTeam();
        }

        $this->assertNotEmpty(array_filter($names, static fn (string $name) => str_contains($name, "'") && str_contains($name, '&')));
    }

    public function testNamedAccountsHaveTheirRoles(): void
    {
        $expected = [
            'karim@example.com' => ['ROLE_REFEREE', 'ROLE_USER'],
            'lea@example.com' => ['ROLE_REFEREE', 'ROLE_USER'],
            'nina@example.com' => ['ROLE_USER'],
        ];

        $members = $this->entityManager->getRepository(Member::class)->findAll();

        $this->assertCount(\count($expected), $members);
        foreach ($members as $member) {
            $this->assertSame($expected[$member->getEmail()], $member->getRoles(), $member->getEmail());
        }
    }

    public function testEveryAccountHasTheDemonstrationPassword(): void
    {
        $hasher = static::getContainer()->get(UserPasswordHasherInterface::class);

        foreach ($this->entityManager->getRepository(Member::class)->findAll() as $member) {
            $this->assertTrue($hasher->isPasswordValid($member, 'motdepasse'), $member->getEmail());
        }
    }

    public function testDatesAreFixed(): void
    {
        $lyon = $this->entityManager->getRepository(Game::class)->findOneBy(['homeTeam' => 'Lyon', 'awayTeam' => 'Nantes']);
        $this->assertInstanceOf(Game::class, $lyon);

        $this->assertSame('2027-01-09T19:00:00+00:00', $lyon->getKickoffAt()->format(\DATE_ATOM));
        $start = array_last(static::getContainer()->get(ScoreEntryRepository::class)->findLatest($lyon, 100));
        $this->assertInstanceOf(ScoreEntry::class, $start);
        $this->assertSame('2027-01-09T19:00:00+00:00', $start->getOccurredAt()->format(\DATE_ATOM));
    }
}
