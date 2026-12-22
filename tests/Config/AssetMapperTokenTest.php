<?php

namespace App\Tests\Config;

use App\Tests\Support\RecordingHttpClient;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Symfony\Contracts\HttpClient\HttpClientInterface;

/**
 * Le jeton de la CI (GITHUB_TOKEN) doit atteindre GitHub, par le client que les commandes importmap utilisent vraiment, et aucun
 * autre hôte. Sans lui, importmap:audit reste anonyme, limité par adresse IP, et échoue au hasard sur un runner partagé.
 */
class AssetMapperTokenTest extends KernelTestCase
{
    private const string TOKEN = 'jeton-de-test-pas-un-secret';

    protected function setUp(): void
    {
        RecordingHttpClient::$requests = [];
    }

    protected function tearDown(): void
    {
        putenv('GITHUB_TOKEN');
        unset($_SERVER['GITHUB_TOKEN'], $_ENV['GITHUB_TOKEN']);
        parent::tearDown();
    }

    public function testTheTokenGoesToTheAdvisoriesOfGithubOnly(): void
    {
        $this->requestWith(self::TOKEN);

        $this->assertSame([
            'https://api.github.com/advisories?affects=a%401' => self::TOKEN,
            'https://api.github.com/repos/symfony/symfony' => null,
            'https://cdn.jsdelivr.net/npm/a@1/index.js' => null,
            'https://data.jsdelivr.com/v1/packages/npm/a/resolved?specifier=1' => null,
        ], $this->sent(), 'Le jeton ne part que vers /advisories de api.github.com ; télécharger et résoudre les paquets reste anonyme.');
    }

    public function testNoHeaderLeavesWithoutToken(): void
    {
        $this->requestWith(null);

        $this->assertCount(4, $this->sent());
        $this->assertSame([null], array_values(array_unique($this->sent())));
    }

    private function requestWith(?string $token): void
    {
        if (null !== $token) {
            putenv('GITHUB_TOKEN='.$token);
            $_SERVER['GITHUB_TOKEN'] = $_ENV['GITHUB_TOKEN'] = $token;
        }
        self::bootKernel();
        $client = self::getContainer()->get('test.asset_mapper.http_client');
        $this->assertInstanceOf(HttpClientInterface::class, $client);

        foreach ([
            'https://api.github.com/advisories?affects=a%401',
            'https://api.github.com/repos/symfony/symfony',
            'https://cdn.jsdelivr.net/npm/a@1/index.js',
            'https://data.jsdelivr.com/v1/packages/npm/a/resolved?specifier=1',
        ] as $url) {
            $client->request('GET', $url)->getContent();
        }
    }

    /**
     * @return array<string, ?string> l'en-tête d'autorisation de chaque requête reçue par le client de base, par adresse
     */
    private function sent(): array
    {
        $sent = [];
        foreach (RecordingHttpClient::$requests as $request) {
            $sent[$request['url']] = $request['authorization'];
        }

        return $sent;
    }
}
