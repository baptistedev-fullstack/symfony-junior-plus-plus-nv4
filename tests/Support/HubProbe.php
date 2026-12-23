<?php

namespace App\Tests\Support;

use Symfony\Component\Mercure\HubInterface;
use Symfony\Component\Mercure\Update;

/**
 * Le hub des tests : le MockHub du composant (voir config/services.yaml, sous when@test) lui passe chaque message.
 * Aucun test PHPUnit n'appelle le vrai hub, sauf SlowHubTest, qui le pointe sur un faux serveur local.
 *
 * L'état est statique : le client de test redémarre le noyau entre deux requêtes, et un objet ordinaire serait refait à neuf.
 */
final class HubProbe
{
    /** @var list<Update> les messages reçus et acceptés, dans l'ordre */
    public static array $updates = [];
    /** Tous les appels, refusés compris. */
    public static int $calls = 0;
    /** @var list<Update> */
    public static array $attempted = [];
    private static ?\Closure $before = null;
    /** @var array<int, \Throwable> les échecs à produire, par numéro d'appel (à partir de 1) */
    private static array $failures = [];
    private static ?HubInterface $real = null;

    public static function reset(): void
    {
        self::$updates = [];
        self::$attempted = [];
        self::$calls = 0;
        self::$before = null;
        self::$failures = [];
        self::$real = null;
    }

    /**
     * @param ?int $onlyCall le numéro (à partir de 1) de l'appel qui échoue ; null : tous
     */
    public static function failWith(\Throwable $failure, ?int $onlyCall = null): void
    {
        foreach (null === $onlyCall ? range(1, 20) : [$onlyCall] as $call) {
            self::$failures[$call] = $failure;
        }
    }

    /**
     * Appelé juste avant que le message soit « envoyé » : voit l'état de la base et du verrou à cet instant.
     *
     * @param \Closure(Update, int): void $before
     */
    public static function before(\Closure $before): void
    {
        self::$before = $before;
    }

    /**
     * Le message part pour de vrai, par ce hub (SlowHubTest seulement).
     */
    public static function sendFor(HubInterface $real): void
    {
        self::$real = $real;
    }

    public function publish(Update $update): string
    {
        ++self::$calls;
        self::$attempted[] = $update;
        if (null !== self::$before) {
            (self::$before)($update, self::$calls);
        }
        if (isset(self::$failures[self::$calls])) {
            throw self::$failures[self::$calls];
        }
        if (null !== self::$real) {
            return self::$real->publish($update);
        }
        self::$updates[] = $update;

        return 'urn:uuid:test-'.\count(self::$updates);
    }
}
