<?php

namespace App\Tests\E2E;

use Symfony\Component\Process\Process;

/**
 * Ce que les tests demandent à Docker : des commandes « docker compose » sur UN projet, par symfony/process, en arguments séparés,
 * sans shell. Le projet vient de COMPOSE_PROJECT_NAME ; sans lui, c'est celui du dépôt.
 *
 * Seules les commandes dont les tests ont besoin existent ici : exec, stop, start et port. Jamais down, prune ni --rmi.
 */
final class Compose
{
    private const string DEFAULT_PROJECT = 'junior-plus-plus-nv4';

    public static function project(): string
    {
        return getenv('COMPOSE_PROJECT_NAME') ?: self::DEFAULT_PROJECT;
    }

    /**
     * Lance « docker compose -p <projet> … » et rend la sortie ; une erreur de la commande lève une exception.
     */
    public static function run(string ...$arguments): string
    {
        $process = self::process(array_values($arguments));
        $process->run();
        if (!$process->isSuccessful()) {
            throw new \RuntimeException(\sprintf("docker compose %s a échoué :\n%s", implode(' ', $arguments), $process->getErrorOutput().$process->getOutput()));
        }

        return $process->getOutput();
    }

    public static function succeeds(string ...$arguments): bool
    {
        $process = self::process(array_values($arguments));
        $process->run();

        return $process->isSuccessful();
    }

    /**
     * Le port publié par le conteneur « app » du projet, ou null si le projet n'a pas de conteneur « app » en marche.
     */
    public static function publishedPortOfApp(): ?int
    {
        $process = self::process(['port', 'app', '80']);
        $process->run();
        $published = trim($process->getOutput());
        if (!$process->isSuccessful() || '' === $published) {
            return null;
        }

        return (int) substr((string) strrchr($published, ':'), 1);
    }

    /** Les données de démonstration, rechargées dans la base du projet (le schéma d'abord, sans effet s'il est à jour). */
    public static function migrate(): void
    {
        self::run('exec', '-T', 'app', 'php', 'bin/console', 'doctrine:migrations:migrate', '--no-interaction', '--allow-no-migration');
    }

    public static function reloadFixtures(): void
    {
        self::run('exec', '-T', 'app', 'php', 'bin/console', 'doctrine:fixtures:load', '--no-interaction');
    }

    /** Un but écrit directement en base : aucun message n'est publié, comme si le hub avait refusé le message ou l'avait perdu. */
    public static function silentGoal(int $gameId): void
    {
        self::run('exec', '-T', 'database', 'psql', '-U', self::postgresUser(), '-d', getenv('POSTGRES_DB') ?: 'app', '-v', 'ON_ERROR_STOP=1',
            '-c', \sprintf('UPDATE game SET home_score = home_score + 1, version = version + 1 WHERE id = %d', $gameId));
    }

    public static function stop(string $service): void
    {
        self::run('stop', '-t', '1', $service);
    }

    public static function start(string $service): void
    {
        self::run('start', $service);
    }

    public static function databaseIsReady(): bool
    {
        return self::succeeds('exec', '-T', 'database', 'pg_isready', '-U', self::postgresUser());
    }

    private static function postgresUser(): string
    {
        return getenv('POSTGRES_USER') ?: 'app';
    }

    /**
     * @param list<string> $arguments
     */
    private static function process(array $arguments): Process
    {
        return new Process(['docker', 'compose', '-p', self::project(), ...$arguments], \dirname(__DIR__, 2), null, null, 300);
    }
}
