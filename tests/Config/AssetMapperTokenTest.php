<?php

namespace App\Tests\Config;

use App\Tests\Support\RecordingHttpClient;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Symfony\Component\AssetMapper\ImportMap\ImportMapAuditor;
use Symfony\Contracts\HttpClient\HttpClientInterface;

/**
 * Le jeton de la CI (GITHUB_TOKEN) doit atteindre GitHub, par le client que l'auditeur d'importmap:audit a vraiment reçu, et aucun
 * autre hôte. Sans lui, importmap:audit reste anonyme, limité par adresse IP, et échoue au hasard sur un runner partagé.
 *
 * Le client est lu dans l'auditeur lui-même (propriété privée « httpClient ») : un alias de test vers « asset_mapper.http_client »
 * resterait vert même si Symfony renommait ce service et que l'auditeur s'en passe.
 */
class AssetMapperTokenTest extends KernelTestCase
{
    private const string TOKEN = 'jeton-de-test-pas-un-secret';

    protected function setUp(): void
    {
        RecordingHttpClient::$requests = [];
        // Une personne qui a exporté GITHUB_TOKEN dans son shell (pour « gh », par exemple) ne doit pas fausser « sans jeton ».
        $this->forgetToken();
    }

    protected function tearDown(): void
    {
        $this->forgetToken();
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
        $auditor = self::getContainer()->get('test.asset_mapper.importmap.auditor');
        $this->assertInstanceOf(ImportMapAuditor::class, $auditor);
        $client = (new \ReflectionProperty(ImportMapAuditor::class, 'httpClient'))->getValue($auditor);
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

    private function forgetToken(): void
    {
        putenv('GITHUB_TOKEN');
        unset($_SERVER['GITHUB_TOKEN'], $_ENV['GITHUB_TOKEN']);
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
