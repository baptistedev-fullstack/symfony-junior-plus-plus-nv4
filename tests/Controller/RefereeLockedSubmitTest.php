<?php

namespace App\Tests\Controller;

use Doctrine\DBAL\Connection;
use Doctrine\DBAL\DriverManager;
use Doctrine\DBAL\Tools\DsnParser;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Process\Process;

/**
 * Deux arbitres envoient le même but, sur la même version, pendant qu'une saisie tient le verrou du match.
 *
 * Les deux attendent le verrou, puis passent l'un après l'autre : le premier écrit, le second est refusé avec le score
 * actuel. Les processus passent par le contrôleur (par #[Lock], donc), contrairement à ScorekeeperConcurrencyTest.
 * Les données sont validées pour de bon (un processus ne voit pas la transaction de DAMA) et supprimées à la fin.
 */
class RefereeLockedSubmitTest extends TestCase
{
    private const string PREFIX = 'verrou-';

    private Connection $db;
    private string $tag;
    private ?string $signals = null;

    protected function setUp(): void
    {
        $url = $_SERVER['DATABASE_URL'] ?? getenv('DATABASE_URL');
        $this->assertIsString($url, 'DATABASE_URL est fournie par « symfony php ».');
        $params = (new DsnParser(['postgresql' => 'pdo_pgsql', 'postgres' => 'pdo_pgsql']))->parse($url);
        $params['dbname'] = ($params['dbname'] ?? '').'_test';
        $this->db = DriverManager::getConnection($params);
        $this->tag = self::PREFIX.bin2hex(random_bytes(4));
        $this->cleanUp();
    }

    protected function tearDown(): void
    {
        $this->cleanUp();
        $this->db->close();
        if (null !== $this->signals) {
            array_map('unlink', glob($this->signals.'/*') ?: []);
            rmdir($this->signals);
        }
    }

    public function testTwoSendsOfTheSameVersionWaitForTheLockAndTheSecondIsRefused(): void
    {
        foreach (['un', 'deux'] as $name) {
            $this->db->executeStatement(
                "INSERT INTO member (email, display_name, roles, password) VALUES (?, ?, ?, 'sans-importance')",
                [$this->email($name), 'Verrou '.$name, json_encode(['ROLE_REFEREE'], \JSON_THROW_ON_ERROR)],
            );
        }
        $this->db->executeStatement(
            "INSERT INTO game (status, home_score, away_score, version, kickoff_at, home_team, away_team) VALUES ('live', 0, 0, 5, now() at time zone 'utc', ?, 'Visiteurs')",
            [$this->tag],
        );
        $gameId = (int) $this->db->fetchOne('SELECT id FROM game WHERE home_team = ?', [$this->tag]);
        $this->signals = sys_get_temp_dir().'/'.$this->tag;
        mkdir($this->signals);
        $root = \dirname(__DIR__, 2);

        // Une saisie en cours : elle tient le verrou du match jusqu'au signal « release ».
        $holder = new Process([\PHP_BINARY, '-r', \sprintf(
            'require "vendor/autoload.php"; $lock = (new Symfony\Component\Lock\LockFactory(new Symfony\Component\Lock\Store\FlockStore()))->createLock("scores-game-%d"); $lock->acquire(true); echo "LOCKED\n"; for ($i = 0; $i < 3000 && !file_exists("%s/release"); ++$i) { usleep(10000); } $lock->release();',
            $gameId,
            $this->signals,
        )], $root, timeout: 90);
        $holder->start();
        $senders = [];
        foreach (['un', 'deux'] as $name) {
            $senders[$name] = new Process([\PHP_BINARY, 'tests/Controller/submit-in-process.php', (string) $gameId, $this->email($name), $this->signals], $root, ['APP_ENV' => 'test'], timeout: 90);
            $senders[$name]->start();
        }

        try {
            $this->waitUntil(static fn () => str_contains($holder->getOutput(), 'LOCKED'), 'Le verrou n\'est pas pris.', $holder, $senders);
            $this->waitUntil(static fn () => 2 === \count(array_filter($senders, static fn (Process $p) => str_contains($p->getOutput(), 'READY'))), 'Les deux processus ne sont pas prêts.', $holder, $senders);
            touch($this->signals.'/go');

            // Les deux saisies ont été envoyées : elles attendent le verrou, sans rien écrire ni répondre.
            usleep(1_200_000);
            $this->assertTrue($holder->isRunning());
            foreach ($senders as $name => $sender) {
                $this->assertTrue($sender->isRunning(), $name.' attend le verrou : '.$sender->getOutput().$sender->getErrorOutput());
                $this->assertStringNotContainsString('{', $sender->getOutput());
            }
            $this->assertSame([0, 0, 5, 0], $this->state($gameId), 'Rien n\'est écrit tant que le verrou est tenu.');
        } finally {
            touch($this->signals.'/release');
        }

        $results = [];
        foreach ($senders as $name => $sender) {
            $sender->wait();
            $this->assertSame(0, $sender->getExitCode(), $name.' : '.$sender->getErrorOutput().$sender->getOutput());
            $lines = explode("\n", trim($sender->getOutput()));
            $results[$name] = json_decode((string) end($lines), true, flags: \JSON_THROW_ON_ERROR);
        }
        $holder->wait();

        $kinds = array_column($results, 'kind');
        sort($kinds);
        $this->assertSame(['error', 'success'], $kinds, json_encode($results, \JSON_UNESCAPED_UNICODE | \JSON_THROW_ON_ERROR));
        foreach ($results as $result) {
            $this->assertSame('/arbitre/matchs/'.$gameId, $result['redirect']);
        }
        $refused = array_find($results, static fn (array $r) => 'error' === $r['kind']);
        $this->assertSame('Erreur : Le score a changé entre-temps : il est maintenant de 1 - 0. Rien n\'a été enregistré.', $refused['flash'] ?? null);
        $accepted = array_find($results, static fn (array $r) => 'success' === $r['kind']);
        $this->assertStringContainsString('1 - 0', (string) ($accepted['flash'] ?? ''));
        $this->assertSame([1, 0, 6, 1], $this->state($gameId), 'Un seul but, une seule ligne de journal.');
    }

    /**
     * @param array<string, Process> $senders
     */
    private function waitUntil(\Closure $condition, string $why, Process $holder, array $senders): void
    {
        $deadline = microtime(true) + 30;
        while (!$condition()) {
            if (microtime(true) > $deadline) {
                $this->fail($why.' '.$holder->getErrorOutput().implode(' | ', array_map(static fn (Process $p) => $p->getOutput().$p->getErrorOutput(), $senders)));
            }
            usleep(20000);
        }
    }

    /**
     * @return array{int, int, int, int} score à domicile, à l'extérieur, version, lignes de journal
     */
    private function state(int $gameId): array
    {
        $row = $this->db->fetchNumeric('SELECT home_score, away_score, version, (SELECT count(*) FROM score_entry WHERE game_id = game.id) FROM game WHERE id = ?', [$gameId]);
        $this->assertIsArray($row);

        return [(int) $row[0], (int) $row[1], (int) $row[2], (int) $row[3]];
    }

    private function email(string $name): string
    {
        return $this->tag.'-'.$name.'@example.test';
    }

    private function cleanUp(): void
    {
        $this->db->executeStatement('DELETE FROM score_entry WHERE game_id IN (SELECT id FROM game WHERE home_team LIKE ?)', [self::PREFIX.'%']);
        $this->db->executeStatement('DELETE FROM game WHERE home_team LIKE ?', [self::PREFIX.'%']);
        $this->db->executeStatement('DELETE FROM member WHERE email LIKE ?', [self::PREFIX.'%']);
    }
}
