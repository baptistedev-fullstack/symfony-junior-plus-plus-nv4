<?php

namespace App\Tests\Game;

use Doctrine\DBAL\Connection;
use Doctrine\DBAL\DriverManager;
use Doctrine\DBAL\Tools\DsnParser;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Process\Process;

/**
 * Deux vrais processus PHP saisissent le même but, sur la même version, au même instant.
 *
 * Ce test contourne le verrou #[Lock] exprès : les processus appellent Scorekeeper sans contrôleur. Il prouve la seule
 * protection de la base (la colonne version, contrôlée par Doctrine dans l'UPDATE). Sans elle, les deux buts seraient écrits.
 *
 * Les données sont écrites par une connexion à part et validées pour de bon : un processus ne voit pas la transaction
 * de DAMA, qui enveloppe les autres tests. Le test les supprime à la fin, même après un échec.
 */
class ScorekeeperConcurrencyTest extends TestCase
{
    private const string PREFIX = 'concurrence-';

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
        // Les restes d'un lancement interrompu (Ctrl+C, panne) ne doivent pas s'accumuler.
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

    public function testTwoRefereesCannotOverwriteEachOther(): void
    {
        $this->referee('un');
        $this->referee('deux');
        $this->db->executeStatement(
            "INSERT INTO game (status, home_score, away_score, version, kickoff_at, home_team, away_team) VALUES ('live', 0, 0, 5, now() at time zone 'utc', ?, 'Visiteurs')",
            [$this->tag],
        );
        $gameId = (int) $this->db->fetchOne('SELECT id FROM game WHERE home_team = ?', [$this->tag]);

        $signals = sys_get_temp_dir().'/'.$this->tag;
        mkdir($signals);
        $this->signals = $signals;
        $processes = [];
        $output = ['un' => '', 'deux' => ''];
        foreach (['un', 'deux'] as $name) {
            // Les deux ont vu la version 5 du match, et saisissent le même but à domicile.
            $processes[$name] = new Process(
                [\PHP_BINARY, 'tests/Game/apply-in-process.php', (string) $gameId, $this->email($name), $signals, 'but-domicile', '5'],
                \dirname(__DIR__, 2),
                ['APP_ENV' => 'test'],
                timeout: 90,
            );
            $processes[$name]->start();
        }
        $read = static function () use ($processes, &$output): void {
            foreach ($processes as $name => $process) {
                $output[$name] .= $process->getIncrementalOutput();
            }
        };
        $fail = fn (string $why) => $this->fail($why.' Sorties : '.json_encode($output, \JSON_UNESCAPED_UNICODE).' Erreurs : '.implode(' | ', array_map(static fn (Process $p) => $p->getErrorOutput(), $processes)));

        try {
            // Barrière : les deux noyaux sont démarrés et leur connexion est ouverte avant que quiconque saisisse.
            $this->waitUntil(function () use ($read, &$output) {
                $read();

                return 2 === \count(array_filter($output, static fn (string $o) => str_contains($o, "READY\n")));
            }, $fail, 'Les deux processus ne sont pas prêts à temps.');
            touch($signals.'/go');

            // La course doit avoir lieu : l'un a écrit sans valider, l'autre, qui a lu la même version, attend le verrou
            // de ligne du premier (ou, si la base ne protégeait rien, a écrit lui aussi). Sinon, le test échoue au lieu
            // de passer sans rien prouver.
            $this->waitUntil(function () use ($read, &$output) {
                $read();
                $applied = \count(array_filter($output, static fn (string $o) => str_contains($o, "APPLIED\n")));

                return 2 === $applied || ($applied >= 1 && $this->aProcessWaitsForTheOther($output));
            }, $fail, 'Les deux processus ne se sont pas croisés (ni deux écritures ouvertes, ni une attente de verrou).');
        } finally {
            touch($signals.'/release');
        }

        $results = [];
        foreach ($processes as $name => $process) {
            $process->wait();
            $this->assertSame(0, $process->getExitCode(), $name.' : '.$process->getErrorOutput().$process->getOutput());
            $lines = explode("\n", trim($output[$name].$process->getIncrementalOutput()));
            $results[$name] = json_decode((string) end($lines), true, flags: \JSON_THROW_ON_ERROR);
        }

        $outcomes = array_column($results, 'result');
        sort($outcomes);
        $this->assertSame(['ok', 'refused'], $outcomes, 'Un seul arbitre saisit le but : '.json_encode($results, \JSON_UNESCAPED_UNICODE));
        $refused = array_find($results, static fn (array $r) => 'refused' === $r['result']);
        $this->assertSame('Le score a changé entre-temps : il est maintenant de 1 - 0. Rien n\'a été enregistré.', $refused['message'] ?? null);

        $winner = array_key_first(array_filter($results, static fn (array $r) => 'ok' === $r['result']));
        $this->assertIsString($winner);
        $this->assertSame([1, 0, 6], array_map('intval', (array) $this->db->fetchNumeric('SELECT home_score, away_score, version FROM game WHERE id = ?', [$gameId])), 'Un seul but, une seule version de plus.');
        $this->assertSame(1, (int) $this->db->fetchOne('SELECT count(*) FROM score_entry WHERE game_id = ?', [$gameId]), 'Une seule ligne de journal.');
        $this->assertSame($this->email($winner), $this->db->fetchOne('SELECT m.email FROM score_entry e JOIN member m ON m.id = e.referee_id WHERE e.game_id = ?', [$gameId]));
    }

    /**
     * @param \Closure():bool        $condition
     * @param \Closure(string):never $fail
     */
    private function waitUntil(\Closure $condition, \Closure $fail, string $why, float $seconds = 30.0): void
    {
        $deadline = microtime(true) + $seconds;
        while (!$condition()) {
            if (microtime(true) > $deadline) {
                $fail($why);
            }
            usleep(20000);
        }
    }

    /**
     * Vu par une troisième connexion : l'un des deux processus du test attend un verrou de ligne tenu par l'autre
     * (l'UPDATE du match). Seuls comptent leurs deux connexions, repérées par leur numéro de processus PostgreSQL
     * (ligne « PID » de leur sortie) : la session d'un autre outil, ou d'un autre test, ne fausse rien.
     *
     * @param array<string, string> $output
     */
    private function aProcessWaitsForTheOther(array $output): bool
    {
        $pids = [];
        foreach ($output as $text) {
            if (1 !== preg_match('/^PID (\d+)$/m', $text, $match)) {
                return false;
            }
            $pids[] = (int) $match[1];
        }

        return (int) $this->db->fetchOne(
            'SELECT count(*) FROM pg_stat_activity WHERE pid = ANY(:pids) AND pg_blocking_pids(pid) && :pids',
            ['pids' => '{'.implode(',', $pids).'}'],
        ) > 0;
    }

    private function email(string $name): string
    {
        return $this->tag.'-'.$name.'@example.test';
    }

    private function referee(string $name): void
    {
        $this->db->executeStatement(
            "INSERT INTO member (email, display_name, roles, password) VALUES (?, ?, ?, 'sans-importance')",
            [$this->email($name), 'Concurrence '.$name, json_encode(['ROLE_REFEREE'], \JSON_THROW_ON_ERROR)],
        );
    }

    /**
     * Supprime ce que ce test crée : le journal, les matchs, puis les arbitres.
     */
    private function cleanUp(): void
    {
        $this->db->executeStatement('DELETE FROM score_entry WHERE game_id IN (SELECT id FROM game WHERE home_team LIKE ?)', [self::PREFIX.'%']);
        $this->db->executeStatement('DELETE FROM game WHERE home_team LIKE ?', [self::PREFIX.'%']);
        $this->db->executeStatement('DELETE FROM member WHERE email LIKE ?', [self::PREFIX.'%']);
    }
}
