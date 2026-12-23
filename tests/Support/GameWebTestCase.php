<?php

namespace App\Tests\Support;

use App\DataFixtures\AppFixtures;
use App\Entity\Game;
use App\Entity\Member;
use Doctrine\DBAL\Connection;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;
use Symfony\Component\Clock\Test\ClockSensitiveTrait;

/**
 * Socle des tests de pages : les données de démonstration, une heure figée, un client déjà prêt.
 * Un match se retrouve par ses équipes : les identifiants changent d'un chargement à l'autre.
 */
abstract class GameWebTestCase extends WebTestCase
{
    use ClockSensitiveTrait;

    protected KernelBrowser $client;
    protected EntityManagerInterface $entityManager;

    protected function setUp(): void
    {
        self::mockTime('2027-01-09 12:00:00 UTC');
        // Le hub de test garde son état entre deux requêtes (le noyau redémarre) : chaque test repart de zéro.
        HubProbe::reset();
        $this->client = static::createClient();
        $this->entityManager = static::getContainer()->get(EntityManagerInterface::class);
        static::getContainer()->get(AppFixtures::class)->load($this->entityManager);
        $this->entityManager->clear();
        // Les tentatives de connexion ratées sont gardées dans un cache sur disque, que le retour en arrière de la base n'efface pas.
        static::getContainer()->get('cache.rate_limiter')->clear();
    }

    protected function gameId(string $homeTeam, string $awayTeam): int
    {
        $id = static::getContainer()->get(Connection::class)->fetchOne('SELECT id FROM game WHERE home_team = ? AND away_team = ?', [$homeTeam, $awayTeam]);
        $this->assertNotFalse($id, \sprintf('Match introuvable : %s - %s', $homeTeam, $awayTeam));

        return (int) $id;
    }

    protected function game(string $homeTeam, string $awayTeam): Game
    {
        $game = $this->entityManager->getRepository(Game::class)->findOneBy(['homeTeam' => $homeTeam, 'awayTeam' => $awayTeam]);
        $this->assertInstanceOf(Game::class, $game);

        return $game;
    }

    protected function member(string $email): Member
    {
        $member = $this->entityManager->getRepository(Member::class)->findOneBy(['email' => $email]);
        $this->assertInstanceOf(Member::class, $member);

        return $member;
    }
}
