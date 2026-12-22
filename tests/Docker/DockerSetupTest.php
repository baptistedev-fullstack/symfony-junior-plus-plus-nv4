<?php

namespace App\Tests\Docker;

use PHPUnit\Framework\TestCase;
use Symfony\Component\Dotenv\Dotenv;
use Symfony\Component\Yaml\Yaml;

/**
 * Ce que le brief demande de l'image et de Compose, lu dans les fichiers : deux services, des ports locaux, un utilisateur sans privilège,
 * des images épinglées. La construction réelle est essayée par docker compose (voir le rapport).
 */
class DockerSetupTest extends TestCase
{
    private const string ROOT = __DIR__.'/../..';

    public function testOnlyTheAppAndTheDatabaseRun(): void
    {
        $compose = Yaml::parseFile(self::ROOT.'/compose.yaml');

        $this->assertSame(['app', 'database'], array_keys($compose['services']));
        $this->assertSame(['database'], array_keys(Yaml::parseFile(self::ROOT.'/compose.override.yaml')['services']), 'Le développement ne change que le port de la base.');
    }

    public function testEveryPublishedPortStaysOnTheLocalMachine(): void
    {
        $ports = [];
        foreach (['compose.yaml', 'compose.override.yaml'] as $file) {
            foreach (Yaml::parseFile(self::ROOT.'/'.$file)['services'] as $service) {
                array_push($ports, ...($service['ports'] ?? []));
            }
        }

        $this->assertNotSame([], $ports);
        foreach ($ports as $port) {
            $this->assertStringStartsWith('127.0.0.1:', (string) $port);
        }
        $this->assertContains('127.0.0.1:${APP_PORT:-8080}:80', $ports);
        $this->assertNotContains('5432', array_map(static fn ($p) => explode(':', (string) $p)[1] ?? '', $ports));
    }

    public function testImagesArePinnedByDigestAndTheAppRunsWithoutPrivileges(): void
    {
        $dockerfile = (string) file_get_contents(self::ROOT.'/Dockerfile');
        $compose = Yaml::parseFile(self::ROOT.'/compose.yaml');

        $this->assertMatchesRegularExpression('/^FROM dunglas\/frankenphp@sha256:[0-9a-f]{64}$/m', $dockerfile);
        $this->assertMatchesRegularExpression('#^\s*image: postgres@sha256:[0-9a-f]{64}$#m', (string) file_get_contents(self::ROOT.'/compose.yaml'));
        $this->assertMatchesRegularExpression('/^ARG USER=app$/m', $dockerfile);
        $this->assertMatchesRegularExpression('/^USER \$USER$/m', $dockerfile, 'L\'utilisateur final n\'est pas root.');
        $this->assertGreaterThan(strpos($dockerfile, 'RUN useradd'), strrpos($dockerfile, 'USER $USER'));
        $this->assertGreaterThan(strrpos($dockerfile, 'USER $USER'), strpos($dockerfile, 'ENTRYPOINT'), 'Aucun USER root après le dernier USER.');
        foreach (['compose.yaml', 'compose.override.yaml'] as $file) {
            $this->assertArrayNotHasKey('user', Yaml::parseFile(self::ROOT.'/'.$file)['services']['app'] ?? [], $file.' ne remet pas root.');
        }
        $this->assertSame(['app', 'database'], array_keys($compose['services']));
    }

    public function testTheImageInstallsAndCompilesItsAssets(): void
    {
        $dockerfile = (string) file_get_contents(self::ROOT.'/Dockerfile');

        $this->assertStringContainsString('importmap:install', $dockerfile);
        $this->assertStringContainsString('asset-map:compile', $dockerfile);
        $this->assertGreaterThan(strpos($dockerfile, 'importmap:install'), strpos($dockerfile, 'asset-map:compile'), 'Installer, puis compiler.');
        $this->assertStringContainsString('docker/Caddyfile', $dockerfile);
    }

    public function testNoSecretFileEntersTheImage(): void
    {
        $ignore = (string) file_get_contents(self::ROOT.'/.dockerignore');

        foreach (['.env.local*', '.env.*.local*', 'config/secrets/**/*.decrypt.private.php', '.git', 'var', 'vendor'] as $path) {
            $this->assertStringContainsString($path, $ignore);
        }
    }

    public function testTheCookieNameVariableReachesTheContainerForCaddy(): void
    {
        $environment = Yaml::parseFile(self::ROOT.'/compose.yaml')['services']['app']['environment'];

        // Caddy ne lit pas .env : seules les variables du conteneur lui parviennent. Symfony lit les mêmes.
        foreach (['MERCURE_COOKIE_NAME', 'MERCURE_JWT_SECRET', 'MERCURE_JWT_ISSUER', 'MERCURE_URL', 'MERCURE_PUBLIC_URL'] as $name) {
            $this->assertArrayHasKey($name, $environment);
        }
        $this->assertStringContainsString('mercure_access_token', $environment['MERCURE_COOKIE_NAME']);
        // La valeur de repli de la clé est celle de .env : une seule clé de développement, reconnaissable.
        $dev = (new Dotenv())->parse((string) file_get_contents(self::ROOT.'/.env'))['MERCURE_JWT_SECRET'];
        $this->assertSame('${MERCURE_JWT_SECRET:-'.$dev.'}', $environment['MERCURE_JWT_SECRET']);
    }
}
