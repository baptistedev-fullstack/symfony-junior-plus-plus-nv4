<?php

namespace App\Tests\Controller;

use App\Tests\Support\GameWebTestCase;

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

    private function logIn(string $email, string $password): void
    {
        $this->client->request('GET', '/connexion');
        $this->client->submitForm('Se connecter', ['_username' => $email, '_password' => $password]);
    }
}
