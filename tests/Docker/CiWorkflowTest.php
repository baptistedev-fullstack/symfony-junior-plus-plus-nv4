<?php

namespace App\Tests\Docker;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Yaml\Yaml;

/**
 * Ce que le brief demande de la CI, lu dans .github/workflows/ci.yml : actions épinglées, droits minimaux, aucun échec masqué.
 * Le workflow lui-même ne se lance que sur GitHub ; ce que ses étapes font est essayé en local (tests/verifier-direct.sh,
 * tests/verifier-envoi.sh) ou par leurs propres tests.
 */
class CiWorkflowTest extends TestCase
{
    private const string FILE = __DIR__.'/../../.github/workflows/ci.yml';

    /** @var array<string, mixed> */
    private array $workflow;

    protected function setUp(): void
    {
        // .dockerignore garde .github hors de l'image : dans le conteneur, il n'y a pas de workflow à lire.
        if (!is_file(self::FILE)) {
            $this->markTestSkipped('Pas de .github/workflows/ci.yml ici (le dossier n\'est pas dans l\'image Docker).');
        }
        $this->workflow = Yaml::parseFile(self::FILE);
    }

    public function testThereAreThreeJobsAndOnlyPublishNeedsTheOthers(): void
    {
        $this->assertSame(['quality', 'docker', 'publish'], array_keys($this->workflow['jobs']));
        $this->assertSame(['quality', 'docker'], $this->workflow['jobs']['publish']['needs']);
        $this->assertArrayNotHasKey('needs', $this->workflow['jobs']['quality']);
        $this->assertArrayNotHasKey('needs', $this->workflow['jobs']['docker']);
    }

    public function testEveryActionIsPinnedByACommitHash(): void
    {
        $uses = [];
        foreach ($this->steps() as $step) {
            if (isset($step['uses'])) {
                $uses[] = $step['uses'];
            }
        }

        $this->assertNotSame([], $uses);
        foreach ($uses as $action) {
            $this->assertMatchesRegularExpression('/^[\w.-]+\/[\w.-]+@[0-9a-f]{40}$/', $action);
        }
        // Le commentaire dit la version, pour qu'un humain sache quoi mettre à jour.
        $this->assertSame(\count($uses), preg_match_all('/uses: \S+@[0-9a-f]{40} # \S+/', (string) file_get_contents(self::FILE)));
    }

    public function testOnlyPublishCanWritePackagesAndOnlyOnMain(): void
    {
        $this->assertSame(['contents' => 'read'], $this->workflow['permissions']);
        foreach (['quality', 'docker'] as $job) {
            $this->assertArrayNotHasKey('permissions', $this->workflow['jobs'][$job], $job.' garde les droits de lecture du workflow.');
        }
        $publish = $this->workflow['jobs']['publish'];
        $this->assertSame(['contents' => 'read', 'packages' => 'write'], $publish['permissions']);
        $this->assertStringContainsString("github.event_name == 'push'", $publish['if']);
        $this->assertStringContainsString("github.ref == 'refs/heads/main'", $publish['if']);
        $writers = array_keys(array_filter($this->workflow['jobs'], static fn (array $job): bool => 'write' === ($job['permissions']['packages'] ?? null)));
        $this->assertSame(['publish'], $writers, 'Un seul job écrit des paquets.');
    }

    public function testEveryCheckoutForgetsTheCredentials(): void
    {
        $checkouts = 0;
        foreach ($this->steps() as $step) {
            if (str_starts_with($step['uses'] ?? '', 'actions/checkout@')) {
                ++$checkouts;
                $this->assertFalse($step['with']['persist-credentials'] ?? null);
            }
        }
        $this->assertSame(3, $checkouts, 'Un checkout par job.');
    }

    public function testNoStepHidesAFailure(): void
    {
        $text = (string) file_get_contents(self::FILE);

        $this->assertStringNotContainsString('continue-on-error', $text);
        $this->assertStringNotContainsString('|| true', $text);
        $this->assertSame('bash', $this->workflow['defaults']['run']['shell'], 'bash -eo pipefail : un échec au milieu d\'un tube compte.');
    }

    public function testTheQualityJobRunsTheAssertionsAndChecksTheirSetting(): void
    {
        $setup = $this->stepUsing('quality', 'shivammathur/setup-php');

        $this->assertSame('zend.assertions=1', $setup['with']['ini-values']);
        $this->assertSame('pcov', $setup['with']['coverage']);
        $this->assertStringStartsWith('none,', $setup['with']['extensions']);
        $this->assertStringContainsString('zend.assertions ne vaut pas 1', $this->runOf('quality', 'Vérifier les extensions chargées'));
    }

    public function testTheQualityJobPreparesTheTestsBeforeUsingThem(): void
    {
        $order = $this->runCommands('quality');

        $this->assertOrder($order, 'composer install', 'importmap:install');
        $this->assertOrder($order, 'importmap:install', 'bin/phpunit');
        $this->assertOrder($order, 'cache:warmup', 'phpstan analyse');
        $this->assertOrder($order, 'doctrine:database:create --env=test', 'doctrine:migrations:migrate --env=test');
        $this->assertOrder($order, 'doctrine:migrations:migrate --env=test', 'bin/phpunit');
        $this->assertOrder($order, 'bin/phpunit --coverage-clover', 'verifier-couverture.php var/coverage/clover.xml 90');
        $this->assertOrder($order, 'importmap:audit', 'asset-map:compile');
        $this->assertStringContainsString('APP_ENV: prod', (string) Yaml::dump($this->step('quality', 'Compiler les assets comme en production')['env']));
        // La variable ne suffit pas : c'est config/services.yaml qui donne le client à jeton à AssetMapper (AssetMapperTokenTest le prouve).
        $this->assertSame('${{ github.token }}', $this->step('quality', 'Auditer les dépendances JavaScript')['env']['GITHUB_TOKEN']);
    }

    public function testTheDockerJobRunsPhpunitTheBrowsersThenTheProdScript(): void
    {
        $order = $this->runCommands('docker');

        $this->assertOrder($order, 'docker compose up -d --build --wait', 'docker compose exec -T app php bin/phpunit');
        $this->assertOrder($order, 'docker compose exec -T app php bin/phpunit', 'bdi browser:google-chrome --os=linux drivers');
        $this->assertOrder($order, 'bdi browser:google-chrome --os=linux drivers', 'bin/phpunit --testsuite e2e');
        $this->assertOrder($order, 'bin/phpunit --testsuite e2e', 'bash tests/verifier-direct.sh');
        $this->assertSame('1', $this->workflow['jobs']['docker']['env']['PANTHER_NO_SANDBOX']);
    }

    public function testAFailureKeepsTheCapturesAndShowsTheLogs(): void
    {
        $artifact = $this->stepUsing('docker', 'actions/upload-artifact');
        $this->assertSame('failure()', $artifact['if']);
        $this->assertSame('var/e2e/', $artifact['with']['path']);
        $this->assertSame(5, $artifact['with']['retention-days']);

        $logs = $this->step('docker', 'Afficher les journaux des conteneurs en cas d\'échec');
        $this->assertSame('failure()', $logs['if']);
        $this->assertSame('docker compose logs --no-color', $logs['run']);
        $this->assertSame('always()', $this->step('docker', 'Arrêter les conteneurs')['if']);
    }

    public function testThePushIsTheRetryScriptAndTheImageIsBuiltOnce(): void
    {
        $commands = $this->runCommands('publish');
        $text = implode("\n", $commands);

        $this->assertSame(1, substr_count($text, 'docker build'), 'L\'image est construite une fois.');
        $this->assertStringNotContainsString('docker push', $text, 'Les envois passent par la boucle de tests/envoyer-image.sh.');
        $this->assertOrder($commands, 'docker build', 'bash tests/envoyer-image.sh "$IMAGE:sha-${GITHUB_SHA::7}" "$IMAGE:dev"');
        $this->assertStringNotContainsString('latest', $text);
        $this->assertSame('ghcr.io/baptistedev-fullstack/symfony-junior-plus-plus-nv4', $this->workflow['jobs']['publish']['env']['IMAGE']);
    }

    /**
     * @return array<string, array{string}>
     */
    public static function scripts(): array
    {
        return [
            'tests/envoyer-image.sh' => ['tests/envoyer-image.sh'],
            'tests/verifier-envoi.sh' => ['tests/verifier-envoi.sh'],
            'tests/verifier-direct.sh' => ['tests/verifier-direct.sh'],
        ];
    }

    #[DataProvider('scripts')]
    public function testEveryShellScriptIsValidForTheBashOfThePlatform(string $script): void
    {
        $path = __DIR__.'/../../'.$script;

        $this->assertFileExists($path);
        $this->assertStringStartsWith('#!/usr/bin/env bash', (string) file_get_contents($path));
        exec('bash -n '.escapeshellarg($path).' 2>&1', $output, $code);
        $this->assertSame(0, $code, implode("\n", $output));
    }

    /**
     * @return \Generator<array<string, mixed>>
     */
    private function steps(): \Generator
    {
        foreach ($this->workflow['jobs'] as $job) {
            yield from $job['steps'];
        }
    }

    /**
     * @return array<string, mixed>
     */
    private function step(string $job, string $name): array
    {
        foreach ($this->workflow['jobs'][$job]['steps'] as $step) {
            if (($step['name'] ?? null) === $name) {
                return $step;
            }
        }
        $this->fail(\sprintf('Le job %s n\'a pas d\'étape « %s ».', $job, $name));
    }

    /**
     * @return array<string, mixed>
     */
    private function stepUsing(string $job, string $action): array
    {
        foreach ($this->workflow['jobs'][$job]['steps'] as $step) {
            if (str_starts_with($step['uses'] ?? '', $action.'@')) {
                return $step;
            }
        }
        $this->fail(\sprintf('Le job %s n\'utilise pas %s.', $job, $action));
    }

    private function runOf(string $job, string $name): string
    {
        return $this->step($job, $name)['run'];
    }

    /**
     * Toutes les commandes « run » d'un job, dans l'ordre, une entrée par étape.
     *
     * @return list<string>
     */
    private function runCommands(string $job): array
    {
        $commands = [];
        foreach ($this->workflow['jobs'][$job]['steps'] as $step) {
            if (isset($step['run'])) {
                $commands[] = $step['run'];
            }
        }

        return $commands;
    }

    /**
     * @param list<string> $commands
     */
    private function assertOrder(array $commands, string $first, string $second): void
    {
        // Une seule chaîne pour tous les scripts : deux commandes dans la même étape se comparent aussi, par leur place dans le texte.
        $text = implode("\n", $commands);
        $before = strpos($text, $first);
        $after = strpos($text, $second);

        $this->assertNotFalse($before, \sprintf('Aucune étape ne lance « %s ».', $first));
        $this->assertNotFalse($after, \sprintf('Aucune étape ne lance « %s ».', $second));
        $this->assertLessThan($after, $before, \sprintf('« %s » doit venir avant « %s ».', $first, $second));
    }
}
