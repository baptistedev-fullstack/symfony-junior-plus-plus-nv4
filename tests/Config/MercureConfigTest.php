<?php

namespace App\Tests\Config;

use PHPUnit\Framework\Attributes\DataProvider;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Symfony\Component\Dotenv\Dotenv;
use Symfony\Component\Mercure\HubInterface;
use Symfony\Component\Mercure\MockHub;
use Symfony\Component\Mercure\RemoteHubInterface;
use Symfony\Component\Yaml\Yaml;

class MercureConfigTest extends KernelTestCase
{
    private const string ROOT = __DIR__.'/../..';

    /** @var array<string, ?string> */
    private array $saved = [];

    protected function tearDown(): void
    {
        foreach ($this->saved as $name => $value) {
            if (null === $value) {
                unset($_SERVER[$name], $_ENV[$name]);
                putenv($name);
            } else {
                $_SERVER[$name] = $_ENV[$name] = $value;
                putenv($name.'='.$value);
            }
        }
        parent::tearDown();
    }

    public function testPhpunitAndDotenvTestAgreeOnThePublicUrlOfTheHub(): void
    {
        // Sous PHPUnit, seule la valeur de phpunit.dist.xml compte ; .env.test sert aux commandes hors PHPUnit. Elles ne doivent pas diverger.
        $phpunit = new \SimpleXMLElement((string) file_get_contents(self::ROOT.'/phpunit.dist.xml'));
        $forced = $phpunit->xpath('//env[@name="MERCURE_PUBLIC_URL"]');
        $this->assertIsArray($forced);
        $this->assertCount(1, $forced);
        $this->assertSame('true', (string) $forced[0]['force']);
        $dotenv = (new Dotenv())->parse((string) file_get_contents(self::ROOT.'/.env.test'));

        $this->assertSame((string) $forced[0]['value'], $dotenv['MERCURE_PUBLIC_URL']);
    }

    public function testThePublicationHubIsTheHttpHubNeverTheFrankenPhpOne(): void
    {
        self::bootKernel();

        $hub = static::getContainer()->get('mercure.hub.default');

        // Sans « url », le bundle choisit en silence FrankenPhpHub (@experimental), qui ne passe pas par HTTP et n'a pas d'adresse :
        // voir le test suivant. En mode debug, le hub est enveloppé par TraceableHub, qui rend l'adresse du hub HTTP ou lève une exception.
        $this->assertInstanceOf(RemoteHubInterface::class, $hub);
        $this->assertMatchesRegularExpression('#^http://(localhost|127\.0\.0\.1)(:\d+)?/\.well-known/mercure$#', $hub->getUrl());
        $this->assertNotSame('', $hub->getPublicUrl());
    }

    public function testAnEmptyMercureUrlWouldSelectTheExperimentalHubSoItIsCaught(): void
    {
        // Ce que le test précédent attrape : avec une MERCURE_URL vide, le bundle ne dit rien et prend FrankenPhpHub.
        $this->setEnv('MERCURE_URL', '');
        self::bootKernel();

        $hub = static::getContainer()->get('mercure.hub.default');

        $this->assertInstanceOf(RemoteHubInterface::class, $hub);
        $this->expectException(\RuntimeException::class);
        $this->expectExceptionMessage('getUrl() method is not implemented');
        $hub->getUrl();
    }

    public function testTheAppPublishesThroughTheMockHubInTests(): void
    {
        self::bootKernel();

        $this->assertInstanceOf(MockHub::class, static::getContainer()->get(HubInterface::class));
    }

    public function testTheCookieNameComesFromOneVariableForSymfonyAndTheCaddyfile(): void
    {
        self::bootKernel();
        $hub = static::getContainer()->get('mercure.hub.default');
        $name = $_SERVER['MERCURE_COOKIE_NAME'] ?? null;
        $this->assertSame('mercure_access_token', $name, 'La valeur de .env : HTTP, sans le préfixe « __Secure- ».');

        // Symfony lit la variable (le nom n'est écrit nulle part ailleurs dans la configuration)...
        $this->assertSame($name, $hub->getCookieName());
        $mercure = Yaml::parseFile(self::ROOT.'/config/packages/mercure.yaml');
        $this->assertSame('%env(MERCURE_COOKIE_NAME)%', $mercure['mercure']['hubs']['default']['cookie_name']);
        // ... et le Caddyfile lit la même, sans valeur de repli qui pourrait s'écarter de celle de Symfony.
        $this->assertSame(['{$MERCURE_COOKIE_NAME}'], $this->caddyDirective('cookie_name'));
    }

    #[DataProvider('cookieNames')]
    public function testTheCookieNameIsReadAtRuntimeSoAnEnvironmentVariableChangesItWithoutRebuilding(string $value): void
    {
        $this->setEnv('MERCURE_COOKIE_NAME', $value);
        self::bootKernel();

        $this->assertSame($value, static::getContainer()->get('mercure.hub.default')->getCookieName());
    }

    /**
     * @return iterable<string, array{string}>
     */
    public static function cookieNames(): iterable
    {
        yield 'HTTPS' => ['__Secure-mercure_access_token'];
        yield 'HTTP' => ['mercure_access_token'];
    }

    public function testTheKeyAndTheIssuerAreTheSameVariablesForSymfonyAndTheCaddyfile(): void
    {
        $hub = Yaml::parseFile(self::ROOT.'/config/packages/mercure.yaml')['mercure']['hubs']['default'];

        $this->assertSame('%env(MERCURE_JWT_SECRET)%', $hub['jwt']['secret']);
        $this->assertSame('%env(MERCURE_JWT_ISSUER)%', $hub['jwt']['claims']['iss']);
        $this->assertSame('%env(MERCURE_URL)%', $hub['url'], 'Sans « default:: » : une variable absente est une erreur, pas un hub expérimental.');
        $this->assertSame(['{$MERCURE_JWT_ISSUER} {'], $this->caddyDirective('issuer'));
        $this->assertSame(['{env.MERCURE_JWT_SECRET} HS256', '{env.MERCURE_JWT_SECRET} HS256'], $this->caddyDirective('jwt'));
    }

    public function testTheCaddyfileKeepsTheOriginalProtectionsAndEnablesNothingExtra(): void
    {
        $caddyfile = $this->caddyfile();

        // Gardé du Caddyfile d'origine : le jeton de l'adresse est masqué dans les journaux, le flux n'est pas compressé.
        $this->assertStringContainsString('replace authorization REDACTED', $caddyfile);
        $this->assertStringContainsString('replace access_token REDACTED', $caddyfile, 'L\'autre nom du paramètre de jeton est masqué lui aussi.');
        $this->assertStringContainsString('@compressible not path /.well-known/mercure', $caddyfile);
        $this->assertStringContainsString('encode @compressible zstd br gzip', $caddyfile);
        // Voulu : le public lit les scores sans compte.
        $this->assertSame([''], $this->caddyDirective('anonymous'));
        // Jamais activés : la liste des abonnés, l'interface de démonstration.
        foreach (['subscriptions', 'demo', 'ui'] as $directive) {
            $this->assertSame([], $this->caddyDirective($directive), $directive);
        }
        $this->assertStringNotContainsString('admin on', $caddyfile);
    }

    public function testTheHubKeepsNoHistoryOnDisk(): void
    {
        // Transport « local » : en mémoire. Celui par défaut, « bolt », écrit mercure.db, où le panneau privé (le nom des arbitres)
        // resterait lisible. Le rattrapage de la page (assets/controllers/live_controller.js) remplace le rejeu par Last-Event-ID.
        $this->assertSame(['local'], $this->caddyDirective('transport'));
        $this->assertSame([], $this->caddyDirective('transport_url'));
        $this->assertStringNotContainsString('mercure.db', $this->caddyfile());
    }

    public function testNoCommentSpeaksOfAFormWrittenElsewhere(): void
    {
        // Le Caddyfile lit l'émetteur par {\$NOM} (la forme {env.NOM} n'est pas développée à cet endroit) : ni le commentaire de
        // mercure.yaml ni celui du Caddyfile ne doit dire l'inverse.
        $yaml = (string) file_get_contents(self::ROOT.'/config/packages/mercure.yaml');
        $this->assertStringNotContainsString('{env.MERCURE_JWT_ISSUER}', $yaml);
        $this->assertStringContainsString('{$MERCURE_JWT_ISSUER}', $yaml);
    }

    public function testTheEnvFileNamesNoOtherSiteAndTheDevKeyIsRecognizable(): void
    {
        $values = (new Dotenv())->parse((string) file_get_contents(self::ROOT.'/.env'));

        foreach ($values as $name => $value) {
            $this->assertStringNotContainsString('example.com', $value, $name);
            if (str_starts_with($name, 'MERCURE_')) {
                preg_match_all('#https?://([^/:\s]+)#', $value, $hosts);
                foreach ($hosts[1] as $host) {
                    $this->assertContains($host, ['localhost', '127.0.0.1'], $name.' ne vise que cette machine.');
                }
            }
        }
        $this->assertNotSame('', $values['MERCURE_URL']);
        $this->assertGreaterThanOrEqual(32, \strlen($values['MERCURE_JWT_SECRET']));
        $this->assertStringStartsWith('cle-mercure-de-developpement-', $values['MERCURE_JWT_SECRET'], 'Reconnaissable au premier regard, et refusée en prod.');
        $this->assertNotSame('!ChangeThisMercureHubJWTSecretKey!', $values['MERCURE_JWT_SECRET']);
    }

    /**
     * Les arguments de chaque ligne de la directive demandée du Caddyfile, hors commentaires.
     *
     * @return list<string>
     */
    private function caddyDirective(string $name): array
    {
        $found = [];
        foreach (explode("\n", $this->caddyfile()) as $line) {
            if (1 === preg_match('/^\s*'.preg_quote($name, '/').'(?:\s+(.*?))?\s*$/', $line, $match)) {
                $found[] = $match[1] ?? '';
            }
        }

        return $found;
    }

    private function caddyfile(): string
    {
        $text = (string) file_get_contents(self::ROOT.'/docker/Caddyfile');

        return (string) preg_replace('/^\s*#.*$/m', '', $text);
    }

    private function setEnv(string $name, string $value): void
    {
        $this->saved[$name] ??= isset($_SERVER[$name]) ? (string) $_SERVER[$name] : null;
        $_SERVER[$name] = $_ENV[$name] = $value;
        putenv($name.'='.$value);
    }
}
