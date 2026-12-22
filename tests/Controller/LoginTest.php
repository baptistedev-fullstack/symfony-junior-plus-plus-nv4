<?php

namespace App\Tests\Controller;

use App\Tests\Support\GameWebTestCase;
use Doctrine\DBAL\Connection;
use Symfony\Component\PasswordHasher\Hasher\UserPasswordHasherInterface;

class LoginTest extends GameWebTestCase
{
    public function testLoginAndLogout(): void
    {
        $this->logIn('karim@example.com', 'motdepasse');

        $this->assertResponseRedirects('/');
        $this->client->followRedirect();
        $this->assertResponseIsSuccessful();
        $this->assertSelectorTextContains('header', 'Karim Benali');

        $this->client->submitForm('Se déconnecter');
        $this->assertResponseRedirects('/');
        $this->client->followRedirect();
        $this->assertSelectorNotExists('form[action="/deconnexion"]');
        $this->assertSelectorExists('a[href="/connexion"]');
    }

    public function testAnAccountWithoutRoleCanAlsoLogIn(): void
    {
        $this->logIn('nina@example.com', 'motdepasse');

        $this->assertResponseRedirects('/');
    }

    public function testWrongPasswordGivesAFrenchMessage(): void
    {
        $this->logIn('karim@example.com', 'mauvais');

        $this->assertResponseRedirects('/connexion');
        $this->client->followRedirect();
        $this->assertSelectorTextContains('.form-errors[role="alert"]', 'Identifiants invalides.');
        $this->assertInputValueSame('_username', 'karim@example.com');
        $this->assertInputValueSame('_password', '');
    }

    public function testUnknownEmailGivesTheSameMessage(): void
    {
        $this->logIn('inconnu@example.com', 'motdepasse');

        $this->client->followRedirect();
        $this->assertSelectorTextContains('.form-errors[role="alert"]', 'Identifiants invalides.');
    }

    public function testSixthAttemptIsBlockedEvenWithTheRightPassword(): void
    {
        for ($attempt = 1; $attempt <= 5; ++$attempt) {
            $this->logIn('karim@example.com', 'mauvais');
        }

        $this->logIn('karim@example.com', 'motdepasse');

        $this->assertResponseRedirects('/connexion');
        $this->client->followRedirect();
        $this->assertSelectorTextContains('.form-errors[role="alert"]', 'Trop de tentatives de connexion échouées');
    }

    public function testLoginNeedsAToken(): void
    {
        $this->client->request('POST', '/connexion', ['_username' => 'karim@example.com', '_password' => 'motdepasse']);

        $this->assertResponseRedirects('/connexion');
        $this->client->followRedirect();
        $this->assertSelectorTextContains('.form-errors[role="alert"]', 'Jeton CSRF invalide.');
    }

    public function testLogoutNeedsAPost(): void
    {
        $this->client->request('GET', '/deconnexion');

        $this->assertResponseStatusCodeSame(405);
    }

    public function testAnOutdatedHashIsReplacedAtLogin(): void
    {
        // Un hash plus faible que celui que la configuration demande (bcrypt de coût 5, contre le coût minimal de la configuration de test).
        $old = password_hash('motdepasse', \PASSWORD_BCRYPT, ['cost' => 5]);
        $connection = static::getContainer()->get(Connection::class);
        $connection->executeStatement('UPDATE member SET password = ? WHERE email = ?', [$old, 'karim@example.com']);

        $this->logIn('karim@example.com', 'motdepasse');

        $this->assertResponseRedirects('/');
        $new = (string) $connection->fetchOne('SELECT password FROM member WHERE email = ?', ['karim@example.com']);
        $this->assertNotSame($old, $new, 'Le hash périmé est remplacé à la connexion.');
        $hasher = static::getContainer()->get(UserPasswordHasherInterface::class);
        $member = $this->member('karim@example.com');
        $this->assertTrue($hasher->isPasswordValid($member, 'motdepasse'), 'Le nouveau hash accepte le même mot de passe.');
        $this->assertFalse($hasher->needsRehash($member), 'Le nouveau hash est à jour.');

        // Le mot de passe reste le même : après une vraie déconnexion (le bouton, qui envoie le POST et le jeton), la connexion avec
        // le nouveau hash réussit encore.
        $this->client->request('GET', '/');
        $this->client->submitForm('Se déconnecter');
        $this->client->followRedirect();
        $this->assertSelectorNotExists('form[action="/deconnexion"]', 'Karim est bien déconnecté.');
        $this->logIn('karim@example.com', 'motdepasse');
        $this->assertResponseRedirects('/');
    }

    private function logIn(string $email, string $password): void
    {
        $this->client->request('GET', '/connexion');
        $this->client->submitForm('Se connecter', ['_username' => $email, '_password' => $password]);
    }
}
