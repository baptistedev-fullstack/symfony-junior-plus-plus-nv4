<?php

namespace App\Tests\E2E;

use App\DataFixtures\AppFixtures;
use Facebook\WebDriver\Chrome\ChromeDevToolsDriver;
use Facebook\WebDriver\Remote\RemoteWebDriver;
use PHPUnit\Framework\TestCase;
use Symfony\Component\DomCrawler\Crawler;
use Symfony\Component\Filesystem\Filesystem;
use Symfony\Component\Panther\Client;
use Symfony\Component\Process\Process;

/**
 * Socle des tests dans de vrais navigateurs (Chrome lancé par Panther) contre le site qui tourne dans Docker.
 *
 * Ce que ces tests ne font PAS : démarrer le site. Il tourne déjà (docker compose up -d --build --wait), à l'adresse de
 * PANTHER_EXTERNAL_BASE_URI (http://127.0.0.1:8080 par défaut). Les tests lisent ses pages comme un visiteur, et ne touchent à sa base
 * que par « docker compose exec » : rechargement des données avant chaque test, un but écrit sans publication, un service arrêté.
 *
 * Aucun réglage de test dans l'application. Pour qu'un test dure quelques secondes au lieu de quelques minutes, il raccourcit une
 * valeur Stimulus dans la page (shorten()). Les pannes viennent de Chrome (réseau coupé) ou de Docker (service arrêté).
 *
 * Chaque test dispose de ses propres navigateurs, un Chrome par visiteur : spectator(), referee(). Ils sont fermés à la fin du test,
 * réussi ou non. En cas d'échec, une capture et le journal de la console vont dans var/e2e/.
 */
abstract class E2ETestCase extends TestCase
{
    /** Le site ne doit jamais être celui d'un autre ordinateur : les tests effacent et réécrivent ses données. */
    private const array LOCAL_HOSTS = ['127.0.0.1', 'localhost'];
    private const string DEFAULT_BASE_URI = 'http://127.0.0.1:8080';
    private const string DEFAULT_COMPOSE_PROJECT = 'junior-plus-plus-nv4';
    private const int WAIT_SECONDS = 15;

    /** @var array<string, true> Les vérifications qui ne changent pas d'un test à l'autre, faites une fois par lancement. */
    private static array $checked = [];
    private static bool $cleanupRegistered = false;
    /** @var list<Browser> Tous les navigateurs ouverts : le filet de sécurité de register_shutdown_function() les ferme. */
    private static array $open = [];

    /** @var list<Browser> */
    private array $browsers = [];
    /** @var list<string> Les services arrêtés par ce test : tearDown() les redémarre. */
    private array $stopped = [];
    private ?string $capturedTo = null;

    protected function setUp(): void
    {
        $this->checkTheSiteIsOurs();
        $this->compose('exec', '-T', 'app', 'php', 'bin/console', 'doctrine:fixtures:load', '--no-interaction');
    }

    protected function tearDown(): void
    {
        foreach ($this->stopped as $service) {
            $this->startService($service);
        }
        $this->stopped = [];
        foreach ($this->browsers as $browser) {
            $browser->close();
        }
        $this->browsers = [];
    }

    /**
     * Une panne : une capture et le journal de la console de chaque navigateur, avant leur fermeture (tearDown() passe après).
     */
    protected function onNotSuccessfulTest(\Throwable $t): never
    {
        $this->capture();

        throw $t;
    }

    // --- Les navigateurs.

    /** Un visiteur sans compte, dans son propre Chrome. */
    protected function spectator(): Client
    {
        return $this->browser('spectateur');
    }

    /** Un arbitre connecté (mots de passe des données de démonstration), dans son propre Chrome. */
    protected function referee(string $email): Client
    {
        $client = $this->browser(strstr($email, '@', true) ?: $email);
        $client->request('GET', $this->url('/connexion'));
        $client->submitForm('Se connecter', ['_username' => $email, '_password' => AppFixtures::PASSWORD]);
        $this->waitFor(fn (): bool => '/connexion' !== parse_url($client->getCurrentURL(), \PHP_URL_PATH), \sprintf('la connexion de %s (on quitte /connexion)', $email));

        return $client;
    }

    /** Ouvre une page dans un nouvel onglet du même navigateur (mêmes cookies) et rend son identifiant. */
    protected function openTab(Client $client, string $path): string
    {
        $webDriver = $client->getWebDriver();
        $before = $webDriver->getWindowHandles();
        $client->executeScript('window.open(arguments[0], "_blank")', [$this->url($path)]);
        $this->waitFor(fn (): bool => \count($webDriver->getWindowHandles()) > \count($before), 'le nouvel onglet');
        $handle = array_values(array_diff($webDriver->getWindowHandles(), $before))[0];
        $webDriver->switchTo()->window($handle);

        return $handle;
    }

    protected function useTab(Client $client, string $handle): void
    {
        $client->getWebDriver()->switchTo()->window($handle);
    }

    private function browser(string $name): Client
    {
        $profile = sys_get_temp_dir().'/nv4-e2e-chrome-'.bin2hex(random_bytes(4));
        $arguments = [
            '--no-first-run', '--no-default-browser-check', '--disable-gpu', '--window-size=1100,900',
            // Un profil neuf par navigateur : ni cookie ni cache d'un autre test, et rien n'est laissé dans le vrai profil de l'utilisateur.
            '--user-data-dir='.$profile,
            // Sans cette fonction, une page quittée par un vrai rechargement garde son flux ouvert un moment, et Chrome n'accepte que six
            // connexions par site en HTTP/1.1 : les requêtes suivantes attendraient.
            '--disable-features=BackForwardCache',
        ];
        if (false === getenv('PANTHER_NO_HEADLESS')) {
            $arguments[] = '--headless=new';
        }
        $driver = $_SERVER['PANTHER_CHROME_DRIVER_BINARY'] ?? \dirname(__DIR__, 2).'/drivers/chromedriver';
        $this->assertFileExists($driver, 'Pas de chromedriver : lancez « vendor/bin/bdi detect drivers ».');

        // Le port du pilote est cherché libre : deux lancements, ou un Chrome oublié, ne se gênent pas.
        $socket = stream_socket_server('tcp://127.0.0.1:0');
        $this->assertNotFalse($socket);
        $port = (int) explode(':', (string) stream_socket_get_name($socket, false))[1];
        fclose($socket);

        $client = Client::createChromeClient($driver, $arguments, [
            'port' => $port,
            // Pour le journal de la console, lu en cas d'échec.
            'capabilities' => ['goog:loggingPrefs' => ['browser' => 'ALL']],
        ]);
        $browser = new Browser($client, $profile, $name);
        $this->browsers[] = $browser;
        self::$open[] = $browser;
        $this->closeEverythingAtTheEnd();

        return $client;
    }

    private function closeEverythingAtTheEnd(): void
    {
        if (self::$cleanupRegistered) {
            return;
        }
        self::$cleanupRegistered = true;
        // Une erreur fatale ou un arrêt brutal de PHP ne passe pas par tearDown() : sans ceci, Chrome et chromedriver resteraient.
        register_shutdown_function(static function (): void {
            foreach (self::$open as $browser) {
                $browser->close();
            }
        });
    }

    // --- Attendre.

    /**
     * Attend qu'une condition soit vraie, 15 secondes au plus. Une erreur dans la condition (élément pas encore là) vaut « pas encore ».
     * Sinon : échec qui dit ce qui manquait, avec une capture.
     *
     * @param callable(): bool $condition
     */
    protected function waitFor(callable $condition, string $what): void
    {
        $until = microtime(true) + self::WAIT_SECONDS;
        do {
            try {
                if ($condition()) {
                    return;
                }
            } catch (\Throwable) {
                // Pas encore.
            }
            usleep(50_000);
        } while (microtime(true) < $until);

        $folder = $this->capture();
        $this->fail(\sprintf("Après %d s, il manque : %s.\nCapture et journal de la console : %s", self::WAIT_SECONDS, $what, $folder));
    }

    // --- Ce que la page montre.

    protected function liveState(Client $client): string
    {
        return (string) $client->executeScript("return document.querySelector('[data-controller=live]')?.dataset.liveState ?? ''");
    }

    protected function waitForLive(Client $client, string $what = 'l\'état « En direct » de la page'): void
    {
        $this->waitFor(fn (): bool => 'live' === $this->liveState($client), $what);
    }

    protected function statusText(Client $client): string
    {
        return trim((string) $client->executeScript("return document.querySelector('.live-status')?.textContent ?? ''"));
    }

    protected function score(Client $client, int $gameId): string
    {
        return trim((string) $client->executeScript('return document.querySelector("#score-"+arguments[0]+" .score-value")?.textContent ?? ""', [$gameId]));
    }

    protected function journalEntries(Client $client, int $gameId): int
    {
        return (int) $client->executeScript('return document.querySelectorAll("#panel-"+arguments[0]+" .journal li").length', [$gameId]);
    }

    /** Le score que le serveur donne à un visiteur, sans passer par le navigateur observé. */
    protected function serverScore(int $gameId): string
    {
        if (1 !== preg_match('~score-value">(\d+ - \d+)<~', $this->get("/matchs/$gameId/etat"), $found)) {
            $this->fail("Pas de score dans l'état du match $gameId.");
        }

        return $found[1];
    }

    /** Un repère dans la page : il disparaît si la page est rechargée ou remplacée (Turbo garde `window`, pas le corps de la page). */
    protected function markPage(Client $client): void
    {
        $client->executeScript('window.neverReloaded = true; document.body.dataset.marked = "1";');
    }

    protected function neverReloaded(Client $client): bool
    {
        return true === $client->executeScript('return window.neverReloaded ?? false');
    }

    protected function isMarked(Client $client): bool
    {
        return '1' === $client->executeScript('return document.body?.dataset.marked ?? null');
    }

    // --- Agir comme un utilisateur.

    protected function url(string $path): string
    {
        return rtrim($this->baseUri(), '/').$path;
    }

    protected function visit(Client $client, string $path): void
    {
        $client->request('GET', $this->url($path));
    }

    /** Clique, avec la souris de Chrome, sur le bouton d'un panneau de saisie et attend que l'enregistrement soit confirmé. */
    protected function press(Client $referee, int $gameId, string $action): void
    {
        $this->visit($referee, "/arbitre/matchs/$gameId");
        $this->click($referee, "#$action-$gameId button");
        $this->waitFor(fn (): bool => str_contains((string) $referee->executeScript("return document.querySelector('.flash')?.textContent ?? ''"), 'Enregistré'), \sprintf('la confirmation « Enregistré » après « %s »', $action));
    }

    protected function click(Client $client, string $selector): void
    {
        $client->getCrawler()->filter($selector)->click();
    }

    /** Un but écrit directement en base : aucun message n'est publié, comme si le hub avait refusé le message ou l'avait perdu. */
    protected function silentGoal(int $gameId): void
    {
        $this->compose('exec', '-T', 'database', 'psql', '-U', getenv('POSTGRES_USER') ?: 'app', '-d', getenv('POSTGRES_DB') ?: 'app', '-v', 'ON_ERROR_STOP=1',
            '-c', \sprintf('UPDATE game SET home_score = home_score + 1, version = version + 1 WHERE id = %d', $gameId));
    }

    // --- Les valeurs du contrôleur Stimulus, raccourcies par la page.

    /**
     * Raccourcit des valeurs du contrôleur « live » (les délais sont des attributs data-live-…-value) puis le reconnecte : il relit ses
     * valeurs à la connexion. Il repart à neuf (« Connexion en cours… »), ce qui rend la page comme à son chargement.
     *
     * @param array<string, int> $values par exemple ['lost-after' => 1000]
     */
    protected function shorten(Client $client, array $values): void
    {
        $client->executeScript(<<<'JS'
            const root = document.querySelector('[data-controller=live]');
            for (const [name, value] of Object.entries(arguments[0])) {
                root.setAttribute('data-live-' + name + '-value', String(value));
            }
            // Retirer puis remettre dans le même instant ne ferait rien : Stimulus ne voit que le résultat.
            root.removeAttribute('data-controller');
            setTimeout(() => root.setAttribute('data-controller', 'live'), 100);
            JS, [$values]);
        $this->waitFor(fn (): bool => '' !== $this->liveState($client), 'le contrôleur reconnecté');
    }

    // --- Les pannes de Chrome.

    private function devTools(Client $client): ChromeDevToolsDriver
    {
        $driver = $client->getWebDriver();
        if (!$driver instanceof RemoteWebDriver) {
            $this->fail('Ce pilote ne parle pas le protocole des outils de développement de Chrome.');
        }

        $devTools = new ChromeDevToolsDriver($driver);
        // Les réglages du réseau n'agissent que si le domaine « Network » est activé dans cette session (sans effet s'il l'est déjà).
        $devTools->execute('Network.enable');

        return $devTools;
    }

    /**
     * Le réseau de ce navigateur est coupé. Chrome n'interrompt pas un flux déjà ouvert quand on coupe son réseau : on ferme donc aussi
     * la connexion du flux (ce qu'une coupure fait), et ses reconnexions échouent tant que le réseau est coupé.
     */
    protected function cutNetwork(Client $client): void
    {
        $this->setOffline($client, true);
        $this->reopenStream($client);
        $this->waitFor(fn (): bool => !$this->streamIsOpen($client), 'le flux fermé par la coupure');
    }

    /** Le réseau revient : Chrome rouvre le flux tout seul (reconnexion automatique de EventSource). */
    protected function restoreNetwork(Client $client): void
    {
        $this->setOffline($client, false);
    }

    private function setOffline(Client $client, bool $offline): void
    {
        $this->devTools($client)->execute('Network.emulateNetworkConditions', ['offline' => $offline, 'latency' => 0, 'downloadThroughput' => -1, 'uploadThroughput' => -1]);
    }

    /** Les adresses (motifs) que Chrome refuse de charger dans cet onglet ; une liste vide lève l'interdiction. */
    protected function block(Client $client, string ...$patterns): void
    {
        $this->devTools($client)->execute('Network.setBlockedURLs', ['urls' => $patterns]);
    }

    /** Un script exécuté au tout début de chaque page que cet onglet charge, avant les scripts de la page. */
    protected function onEveryNewPage(Client $client, string $script): void
    {
        $this->devTools($client)->execute('Page.addScriptToEvaluateOnNewDocument', ['source' => $script]);
    }

    /** Ferme puis rouvre la source Mercure de la page : une nouvelle connexion au hub. */
    protected function reopenStream(Client $client): void
    {
        $client->executeScript(<<<'JS'
            const source = document.querySelector('turbo-mercure-stream-source');
            const parent = source.parentNode;
            source.remove();
            setTimeout(() => parent.append(source), 100);
            JS);
    }

    protected function streamIsOpen(Client $client): bool
    {
        return true === $client->executeScript("return document.querySelector('turbo-mercure-stream-source')?.hasAttribute('connected') ?? false");
    }

    /**
     * @return array<string, mixed>|null le cookie du navigateur (tous les chemins : celui du hub a le sien), ou null
     */
    protected function cookie(Client $client, string $name): ?array
    {
        $cookies = $this->devTools($client)->execute('Network.getAllCookies')['cookies'];
        foreach ($cookies as $cookie) {
            if ($name === $cookie['name']) {
                return $cookie;
            }
        }

        return null;
    }

    // --- Les pannes de Docker.

    protected function stopService(string $service): void
    {
        $this->stopped[] = $service;
        $this->compose('stop', '-t', '1', $service);
    }

    protected function startService(string $service): void
    {
        $this->compose('start', $service);
        if ('database' === $service) {
            $this->waitFor(fn (): bool => $this->composeSucceeds('exec', '-T', 'database', 'pg_isready', '-U', getenv('POSTGRES_USER') ?: 'app'), 'la base de données prête');
        } else {
            $this->waitFor(fn (): bool => 200 === $this->httpStatus('/connexion'), 'le site de nouveau joignable');
        }
        $this->stopped = array_values(array_diff($this->stopped, [$service]));
    }

    private function compose(string ...$arguments): string
    {
        $process = $this->composeProcess(array_values($arguments));
        $process->run();
        $this->assertSame(0, $process->getExitCode(), \sprintf("docker compose %s a échoué :\n%s", implode(' ', $arguments), $process->getErrorOutput().$process->getOutput()));

        return $process->getOutput();
    }

    private function composeSucceeds(string ...$arguments): bool
    {
        $process = $this->composeProcess(array_values($arguments));
        $process->run();

        return $process->isSuccessful();
    }

    /**
     * @param list<string> $arguments
     */
    private function composeProcess(array $arguments): Process
    {
        // Des arguments séparés, sans shell. Le projet vient de l'environnement ; sans lui, c'est celui du dépôt.
        $project = getenv('COMPOSE_PROJECT_NAME') ?: self::DEFAULT_COMPOSE_PROJECT;

        return new Process(['docker', 'compose', '-p', $project, ...$arguments], \dirname(__DIR__, 2), null, null, 300);
    }

    // --- Le site visé.

    protected function baseUri(): string
    {
        $uri = $_SERVER['PANTHER_EXTERNAL_BASE_URI'] ?? getenv('PANTHER_EXTERNAL_BASE_URI') ?: self::DEFAULT_BASE_URI;
        $host = parse_url((string) $uri, \PHP_URL_HOST);
        if (!\in_array($host, self::LOCAL_HOSTS, true)) {
            $this->fail(\sprintf('PANTHER_EXTERNAL_BASE_URI (%s) ne vise ni 127.0.0.1 ni localhost : ces tests effacent et réécrivent les données du site, ils refusent de démarrer.', $uri));
        }

        return (string) $uri;
    }

    /**
     * Les tests rechargent les données du site : ils vérifient d'abord que ce site est bien le conteneur « app » du projet Compose
     * visé, et qu'il répond. Une fois par lancement.
     */
    private function checkTheSiteIsOurs(): void
    {
        $base = $this->baseUri();
        if (isset(self::$checked[$base])) {
            return;
        }

        $project = getenv('COMPOSE_PROJECT_NAME') ?: self::DEFAULT_COMPOSE_PROJECT;
        $process = $this->composeProcess(['port', 'app', '80']);
        $process->run();
        $published = trim($process->getOutput());
        if (!$process->isSuccessful() || '' === $published) {
            $this->fail(\sprintf("Le projet Compose « %s » n'a pas de conteneur « app » en marche. Lancez : docker compose up -d --build --wait\n%s", $project, $process->getErrorOutput()));
        }
        $port = parse_url($base, \PHP_URL_PORT) ?? 80;
        if ((int) substr((string) strrchr($published, ':'), 1) !== $port) {
            $this->fail(\sprintf('Le site visé (%s) n\'est pas le conteneur « app » du projet Compose « %s » (publié sur %s) : les tests refusent de recharger les données d\'un autre site. Réglez PANTHER_EXTERNAL_BASE_URI ou COMPOSE_PROJECT_NAME.', $base, $project, $published));
        }
        if (200 !== $this->httpStatus('/connexion')) {
            $this->fail(\sprintf('Aucun site ne répond sur %s. Lancez : docker compose up -d --build --wait', $base));
        }
        // Le schéma de la base : sans effet s'il est déjà à jour.
        $this->compose('exec', '-T', 'app', 'php', 'bin/console', 'doctrine:migrations:migrate', '--no-interaction', '--allow-no-migration');

        self::$checked[$base] = true;
    }

    private function httpStatus(string $path): int
    {
        $context = stream_context_create(['http' => ['timeout' => 3, 'ignore_errors' => true]]);
        @file_get_contents($this->url($path), false, $context);

        return (int) (preg_match('~^HTTP/\S+ (\d{3})~', $http_response_header[0] ?? '', $found) ? $found[1] : 0);
    }

    protected function get(string $path): string
    {
        $context = stream_context_create(['http' => ['timeout' => 5]]);
        $body = file_get_contents($this->url($path), false, $context);
        $this->assertNotFalse($body, "GET $path a échoué.");

        return $body;
    }

    /** Un match, retrouvé par le nom de ses équipes : les identifiants changent à chaque rechargement des données. */
    protected function gameId(string $homeTeam, string $awayTeam): int
    {
        $link = (new Crawler($this->get('/')))->filterXPath(\sprintf('//a[span[normalize-space()=%s]]', self::xpathString("$homeTeam contre $awayTeam")));
        $this->assertCount(1, $link, "Match introuvable dans la liste : $homeTeam - $awayTeam");
        if (1 !== preg_match('~/matchs/(\d+)$~', (string) $link->attr('href'), $found)) {
            $this->fail("Adresse inattendue pour le match $homeTeam - $awayTeam.");
        }

        return (int) $found[1];
    }

    private static function xpathString(string $text): string
    {
        return str_contains($text, "'") ? 'concat(\''.str_replace("'", '\', "\'", \'', $text).'\')' : "'$text'";
    }

    // --- Capture en cas d'échec.

    /** Écrit une capture et le journal de la console de chaque navigateur dans var/e2e/. Une fois par test. */
    private function capture(): string
    {
        $folder = \dirname(__DIR__, 2).'/var/e2e/'.preg_replace('/\W+/', '-', static::class.'-'.$this->name());
        if (null !== $this->capturedTo) {
            return $this->capturedTo;
        }
        $this->capturedTo = $folder;
        (new Filesystem())->mkdir($folder);
        foreach ($this->browsers as $browser) {
            $browser->capture($folder);
        }

        return $folder;
    }
}
