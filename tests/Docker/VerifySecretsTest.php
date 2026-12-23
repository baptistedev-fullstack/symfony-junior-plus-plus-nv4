<?php

namespace App\Tests\Docker;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Dotenv\Dotenv;
use Symfony\Component\Process\Process;

/**
 * docker/verifier-secrets-prod.php : en prod, le conteneur refuse de démarrer avec un secret de développement, vide ou court,
 * ou avec un nom de cookie que Caddy ne verrait pas.
 */
class VerifySecretsTest extends TestCase
{
    private const string GOOD_SECRET = 'a-secret-that-is-long-enough-and-random-0123456789';

    /**
     * @param array<string, string|false> $environment
     *
     * @return array{int, string}
     */
    private function verify(array $environment): array
    {
        $process = new Process([\PHP_BINARY, 'docker/verifier-secrets-prod.php'], \dirname(__DIR__, 2), [
            'APP_ENV' => 'prod',
            'APP_SECRET' => 'un-secret-de-prod-tire-au-hasard-0123456789abcdef',
            'MERCURE_JWT_SECRET' => self::GOOD_SECRET,
            'MERCURE_JWT_ISSUER' => 'https://localhost',
            'MERCURE_URL' => 'http://localhost/.well-known/mercure',
            'MERCURE_PUBLIC_URL' => 'http://localhost/.well-known/mercure',
            'MERCURE_COOKIE_NAME' => 'mercure_access_token',
            ...$environment,
        ]);
        $process->run();

        return [(int) $process->getExitCode(), $process->getErrorOutput()];
    }

    public function testAGoodConfigurationStarts(): void
    {
        [$code, $error] = $this->verify([]);

        $this->assertSame(0, $code, $error);
    }

    public function testTheDevKeyIsRefusedInProd(): void
    {
        $dev = (new Dotenv())->parse((string) file_get_contents(\dirname(__DIR__, 2).'/.env'))['MERCURE_JWT_SECRET'];

        [$code, $error] = $this->verify(['MERCURE_JWT_SECRET' => $dev]);

        $this->assertSame(1, $code);
        $this->assertStringContainsString('MERCURE_JWT_SECRET', $error);
        $this->assertStringContainsString('développement', $error);
        $this->assertStringNotContainsString($dev, $error, 'La clé n\'est pas répétée dans le message.');
    }

    public function testTheDevKeyThatSymfonyWouldReadFromDotEnvIsRefusedToo(): void
    {
        // Variable absente du conteneur : Symfony lirait la valeur de .env, donc la clé publique.
        [$code, $error] = $this->verify(['MERCURE_JWT_SECRET' => false]);

        $this->assertSame(1, $code);
        $this->assertStringContainsString('MERCURE_JWT_SECRET', $error);
    }

    /**
     * @return iterable<string, array{string, int}>
     */
    public static function keys(): iterable
    {
        yield 'vide' => ['', 1];
        yield '31 octets' => [str_repeat('k', 31), 1];
        yield '32 octets' => [str_repeat('k', 32), 0];
        yield '30 octets en 15 caractères' => [str_repeat('é', 15), 1];
        yield '32 octets en 16 caractères' => [str_repeat('é', 16), 0];
        // Comparées après trim() : une espace de plus ne change pas la clé que le hub finit par lire dans un fichier ou un secret.
        yield '38 espaces' => [str_repeat(' ', 38), 1];
        yield '31 octets et une espace' => [str_repeat('k', 31).' ', 1];
        yield '32 octets entourés d\'espaces' => [' '.str_repeat('k', 32).' ', 0];
    }

    public function testTheDevKeyFollowedBySpacesIsRefusedToo(): void
    {
        $dev = (new Dotenv())->parse((string) file_get_contents(\dirname(__DIR__, 2).'/.env'))['MERCURE_JWT_SECRET'];

        foreach ([$dev.' ', " \t".$dev."\n"] as $padded) {
            [$code, $error] = $this->verify(['MERCURE_JWT_SECRET' => $padded]);

            $this->assertSame(1, $code);
            $this->assertStringContainsString('développement', $error);
        }
    }

    public function testTheKeyOfTheRecipeIsRefusedBecauseItIsPublic(): void
    {
        // La valeur écrite par la recette de mercure-bundle : publique, présente dans l'historique du dépôt.
        $recipe = '!ChangeThisMercureHubJWTSecretKey!';

        foreach ([$recipe, $recipe.' '] as $key) {
            [$code, $error] = $this->verify(['MERCURE_JWT_SECRET' => $key]);

            $this->assertSame(1, $code);
            $this->assertStringContainsString('MERCURE_JWT_SECRET', $error);
            $this->assertStringContainsString('publique', $error);
            $this->assertStringNotContainsString($recipe, $error);
        }
    }

    #[DataProvider('keys')]
    public function testTheKeyMustHaveAtLeast32Bytes(string $key, int $expected): void
    {
        [$code, $error] = $this->verify(['MERCURE_JWT_SECRET' => $key]);

        $this->assertSame($expected, $code, $error);
        if (1 === $expected) {
            $this->assertStringContainsString('MERCURE_JWT_SECRET', $error);
        }
    }

    public function testTheEnvironmentNameIsReadLikeForAppSecret(): void
    {
        [$code] = $this->verify(['APP_ENV' => ' PROD ', 'MERCURE_JWT_SECRET' => '']);

        $this->assertSame(1, $code);
    }

    public function testOutsideProdNothingIsChecked(): void
    {
        [$code, $error] = $this->verify(['APP_ENV' => 'dev', 'MERCURE_JWT_SECRET' => '', 'APP_SECRET' => '']);

        $this->assertSame(0, $code, $error);
    }

    public function testAnEmptyMercureUrlIsRefusedBecauseItSilentlySelectsTheExperimentalHub(): void
    {
        [$code, $error] = $this->verify(['MERCURE_URL' => '']);

        $this->assertSame(1, $code);
        $this->assertStringContainsString('MERCURE_URL', $error);
    }

    public function testTheCookieNameMustBeInTheContainerEnvironmentForCaddy(): void
    {
        [$code, $error] = $this->verify(['MERCURE_COOKIE_NAME' => false]);

        $this->assertSame(1, $code);
        $this->assertStringContainsString('MERCURE_COOKIE_NAME', $error);
    }

    public function testTheAppSecretIsStillChecked(): void
    {
        [$code, $error] = $this->verify(['APP_SECRET' => '']);

        $this->assertSame(1, $code);
        $this->assertStringContainsString('APP_SECRET', $error);
    }
}
