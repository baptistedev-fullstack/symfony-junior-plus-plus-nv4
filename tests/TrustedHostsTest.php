<?php

namespace App\Tests;

use PHPUnit\Framework\Attributes\TestWith;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;

/**
 * Un site malveillant peut faire pointer son nom vers 127.0.0.1, puis lire ce site à travers le navigateur.
 * Seul le contrôle de l'hôte l'arrête : voir SYMFONY_TRUSTED_HOSTS dans .env.
 */
final class TrustedHostsTest extends WebTestCase
{
    #[TestWith(['pirate.example'])]
    #[TestWith(['pirate.example:8080'])]
    #[TestWith(['localhost.pirate.example'])]
    #[TestWith(['127.0.0.1.pirate.example'])]
    #[TestWith(['127a0b0c1'])]
    public function testAnotherHostIsRefused(string $host): void
    {
        static::createClient()->request('GET', '/connexion', server: ['HTTP_HOST' => $host]);

        $this->assertResponseStatusCodeSame(400);
    }

    #[TestWith(['localhost'])]
    #[TestWith(['localhost:8080'])]
    #[TestWith(['127.0.0.1:8000'])]
    public function testTheLocalHostsAreAccepted(string $host): void
    {
        static::createClient()->request('GET', '/connexion', server: ['HTTP_HOST' => $host]);

        $this->assertResponseStatusCodeSame(200);
    }
}
