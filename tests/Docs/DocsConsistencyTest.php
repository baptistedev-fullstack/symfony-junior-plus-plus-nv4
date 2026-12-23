<?php

namespace App\Tests\Docs;

use App\Entity\Game;
use App\Game\GameStatus;
use App\Game\ScoreAction;
use App\Live\GameTopics;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Symfony\Component\Yaml\Yaml;

/**
 * La documentation de formation reste fidèle au projet : fichiers présents, liens et ancres valides, versions, routes,
 * actions, sujets Mercure, états du contrôleur JavaScript, comptes de démonstration et réglages chiffrés identiques au code.
 * Seul le test des routes démarre l'application, pour lire le routeur.
 */
final class DocsConsistencyTest extends KernelTestCase
{
    private const string ROOT = __DIR__.'/../..';

    private const array CONCEPT_FILES = [
        '01-pousser-ou-demander.md',
        '02-sse-et-mercure.md',
        '03-le-hub-dans-frankenphp.md',
        '04-turbo-streams-pour-tous.md',
        '05-canal-prive.md',
        '06-coupures-et-rattrapage.md',
        '07-deux-arbitres.md',
        '08-tester-un-vrai-navigateur.md',
    ];

    public function testRequiredDocsExist(): void
    {
        $files = ['README.md', 'docs/arborescence.md', 'docs/versions.md', 'docs/base-de-donnees.md', 'docs/docker.md', 'docs/ci-cd.md', 'docs/formations/index.md'];
        foreach (self::CONCEPT_FILES as $file) {
            $files[] = 'docs/formations/'.$file;
        }
        foreach ($files as $file) {
            self::assertFileExists(self::ROOT.'/'.$file);
        }
    }

    public function testRelativeLinksResolve(): void
    {
        $checked = 0;
        $broken = [];
        foreach ($this->markdownFiles() as $file) {
            foreach ($this->relativeLinks($file) as $link) {
                // Le dossier .github n'est pas dans l'image Docker : ses liens ne se vérifient que sur une copie du dépôt.
                if (str_contains($link, '.github/') && !is_dir(self::ROOT.'/.github')) {
                    continue;
                }
                ++$checked;
                if (null === $this->resolve($file, $link)) {
                    $broken[] = $this->fromRoot($file).' -> '.$link;
                }
            }
        }

        self::assertGreaterThan(0, $checked, 'Aucun lien relatif trouvé.');
        self::assertSame([], $broken, 'Liens relatifs cassés.');
    }

    public function testDocsHideLocalPathsAndRealAddresses(): void
    {
        $found = [];
        foreach ([...$this->markdownFiles(), self::ROOT.'/AGENTS.md'] as $file) {
            $content = (string) file_get_contents($file);
            if (str_contains($content, '/Users/')) {
                $found[] = $this->fromRoot($file).' : chemin /Users/';
            }
            // Le prénom de la personne qui a écrit le niveau n'a pas sa place dans la doc ; le nom du dépôt public, si.
            if (1 === preg_match('/bapti(?!stedev-)/i', $content)) {
                $found[] = $this->fromRoot($file).' : nom de la personne';
            }
            // Un domaine sans point, comme dans « when@test », n'est pas une adresse.
            preg_match_all('/[\w.%+-]+@([\w-]+(?:\.[\w-]+)+)/u', $content, $matches);
            foreach (array_unique($matches[1]) as $domain) {
                if (!\in_array(strtolower($domain), ['example.com', 'example.org'], true)) {
                    $found[] = $this->fromRoot($file).' : adresse en @'.$domain;
                }
            }
        }

        self::assertSame([], $found, 'Chemin local, nom ou adresse email réelle dans la doc.');
    }

    /**
     * Ce qu'un lecteur ne doit pas trouver : les mots du chantier (tâches, arbitrages de revue), un renvoi à un numéro de ligne
     * (il se périme au premier changement), un nombre de fichiers ou d'assertions (idem), et le tiret long.
     */
    public function testDocsHideBuildNotesLineNumbersCountsAndLongDashes(): void
    {
        $patterns = [
            '/\bTasks? ?\d+\b/i' => 'une « Task N »',
            '/\bRulings?\b/i' => 'un « Ruling »',
            '/\btask-\d+/i' => 'un « task-N »',
            '/\.(?:php|js|twig|yaml|yml|sh|md):\d+/' => 'un numéro de ligne après un nom de fichier',
            '/\blignes? \d+\b/iu' => 'un numéro de ligne',
            '/#L\d+/' => 'un renvoi #L à une ligne',
            '/\b\d+ (?:fichiers?|assertions?)\b/iu' => 'un nombre de fichiers ou d\'assertions',
            '/\b\d+ tests? (?:passent|verts?|réussis?)\b/iu' => 'un nombre de tests',
            '/\x{2014}/u' => 'un tiret long',
        ];

        $found = [];
        foreach ($this->markdownFiles() as $file) {
            $content = $this->withoutFences($file);
            foreach ($patterns as $pattern => $label) {
                if (1 === preg_match($pattern, $content, $match)) {
                    $found[] = sprintf('%s : %s (« %s »)', $this->fromRoot($file), $label, $match[0]);
                }
            }
        }

        self::assertSame([], $found);
    }

    public function testAnchorsPointToAnExistingHeading(): void
    {
        $checked = 0;
        $broken = [];
        foreach ($this->markdownFiles() as $file) {
            foreach ($this->relativeLinks($file, withInternalAnchors: true) as $link) {
                [$path, $anchor] = explode('#', $link, 2) + [1 => ''];
                $target = '' === $path ? $file : \dirname($file).'/'.$path;
                if ('' === $anchor || !str_ends_with($target, '.md')) {
                    continue;
                }
                ++$checked;
                if (!\in_array($anchor, $this->anchors($target), true)) {
                    $broken[] = $this->fromRoot($file).' -> '.$link;
                }
            }
        }

        self::assertGreaterThan(0, $checked, 'Aucune ancre trouvée.');
        self::assertSame([], $broken, 'Ancres sans titre correspondant.');
    }

    public function testEveryConceptFileLinksToProjectCode(): void
    {
        $files = glob(self::ROOT.'/docs/formations/0*.md') ?: [];
        self::assertSame(self::CONCEPT_FILES, array_map('basename', $files));

        foreach ($files as $file) {
            $targets = array_map(fn (string $link): ?string => $this->resolve($file, $link), $this->relativeLinks($file));
            $codeLinks = array_filter($targets, static fn (?string $target): bool => null !== $target
                && 'README.md' !== $target
                && !str_starts_with($target, 'docs/'));

            self::assertNotEmpty($codeLinks, $this->fromRoot($file).' ne renvoie vers aucun fichier du projet.');
        }
    }

    public function testVersionsMatchLockFile(): void
    {
        $versions = $this->read('docs/versions.md');
        $composer = json_decode($this->read('composer.json'), true, flags: \JSON_THROW_ON_ERROR);
        $lock = json_decode($this->read('composer.lock'), true, flags: \JSON_THROW_ON_ERROR);

        $locked = array_column([...$lock['packages'], ...$lock['packages-dev']], 'version', 'name');
        $direct = array_keys([...$composer['require'], ...$composer['require-dev']]);
        $packages = array_filter($direct, static fn (string $name): bool => str_contains($name, '/'));
        self::assertNotEmpty($packages);

        foreach ($packages as $package) {
            self::assertArrayHasKey($package, $locked);
            self::assertVersionRow($package, $locked[$package], $versions);
        }

        // La base est épinglée par digest ; son étiquette, qui donne les versions, est écrite en commentaire au-dessus.
        $dockerfile = $this->read('Dockerfile');
        self::assertMatchesRegularExpression('/^FROM dunglas\/frankenphp@sha256:[0-9a-f]{64}$/m', $dockerfile);
        if (1 !== preg_match('/^# dunglas\/frankenphp:([\d.]+)-php([\d.]+)-/m', $dockerfile, $image)) {
            self::fail('Le Dockerfile doit écrire l\'étiquette de sa base en commentaire.');
        }
        self::assertVersionRow('FrankenPHP', $image[1], $versions);
        self::assertVersionRow('PHP', $image[2], $versions);
        self::assertVersionRow('Symfony', $composer['extra']['symfony']['require'], $versions);

        // Les modules JavaScript : la version de Turbo et de Stimulus est dans importmap.php.
        $importmap = $this->read('importmap.php');
        foreach (['@hotwired/turbo' => 'Turbo', '@hotwired/stimulus' => 'Stimulus'] as $module => $name) {
            if (1 !== preg_match('/\''.preg_quote($module, '/').'\' => \[\s*\'version\' => \'([\d.]+)\'/', $importmap, $found)) {
                self::fail(sprintf('importmap.php doit donner la version de %s.', $module));
            }
            self::assertVersionRow($name, $found[1], $versions);
        }

        // PostgreSQL est épinglé par digest : versions.md recopie le début de chaque digest.
        $compose = $this->read('compose.yaml');
        if (1 !== preg_match('/^\s*image:\s*postgres@sha256:([0-9a-f]{64})$/m', $compose, $composeDigest)) {
            self::fail('compose.yaml doit épingler PostgreSQL par digest.');
        }
        self::assertStringContainsString(substr($composeDigest[1], 0, 12), $versions, 'versions.md doit citer le digest de PostgreSQL.');
        if (1 !== preg_match('/^FROM dunglas\/frankenphp@sha256:([0-9a-f]{64})$/m', $dockerfile, $base)) {
            self::fail('Le Dockerfile doit épingler FrankenPHP par digest.');
        }
        self::assertStringContainsString(substr($base[1], 0, 12), $versions, 'versions.md doit citer le digest de FrankenPHP.');

        // Le dossier .github n'est pas dans l'image Docker : la partie CI se lit seulement sur une copie du dépôt.
        $workflow = $this->readWorkflow();
        if (null === $workflow) {
            return;
        }
        // Le service PostgreSQL de la CI est le même que celui de compose.yaml.
        if (1 !== preg_match('/^\s*image: postgres@sha256:([0-9a-f]{64})$/m', $workflow, $ciDigest)) {
            self::fail('La CI doit épingler PostgreSQL par digest.');
        }
        self::assertSame($composeDigest[1], $ciDigest[1], 'La CI et compose.yaml doivent épingler le même PostgreSQL.');

        // Les actions de la CI sont épinglées par SHA, avec leur version en commentaire : versions.md la répète.
        preg_match_all('/uses:\s*([\w.-]+\/[\w.-]+)@[0-9a-f]{40}\s*#\s*v?([\d.]+)/', $workflow, $actions, \PREG_SET_ORDER);
        self::assertNotEmpty($actions, 'La CI doit épingler ses actions par SHA.');
        foreach ($actions as [, $action, $version]) {
            self::assertMatchesRegularExpression(sprintf('/`?%s`? \(?v?%s/', preg_quote($action, '/'), preg_quote($version, '/')), $versions, sprintf('versions.md doit citer %s %s.', $action, $version));
        }
    }

    /**
     * Les routes de l'application et leurs méthodes : le tableau du README suit le routeur.
     */
    public function testRoutesTableMatchesTheRouter(): void
    {
        $readme = $this->read('README.md');
        self::bootKernel();
        $routes = self::getContainer()->get('router')->getRouteCollection();

        $checked = 0;
        foreach ($routes as $name => $route) {
            if (str_starts_with((string) $name, '_')) {
                continue;
            }
            ++$checked;
            $methods = implode(', ', array_map(static fn (string $m): string => '`'.$m.'`', $route->getMethods()));
            self::assertStringContainsString(
                sprintf('| `%s` | %s | `%s` |', $name, $methods, $route->getPath()),
                $readme,
                sprintf('Le tableau des routes du README doit contenir la route %s.', $name),
            );
        }
        self::assertGreaterThan(0, $checked);
        self::assertSame($checked, preg_match_all('/^\| `app_\w+` \|/m', $readme), 'Le README décrit une route qui n\'existe pas.');
    }

    /**
     * Le tableau des actions du README : mêmes valeurs que ScoreAction, et la condition écrite est celle que Game::allows() applique.
     * La condition est déduite en essayant chaque action sur chaque état et chaque score (0 ou 1), puis mise en mots.
     */
    public function testActionsTableMatchesScoreActionAndGameAllows(): void
    {
        $readme = $this->read('README.md');

        $documented = [];
        preg_match_all('/^\| `([a-z-]+)` \| (match [^|]+?) \| [^|]+ \|$/m', $readme, $rows, \PREG_SET_ORDER);
        foreach ($rows as [, $value, $condition]) {
            $documented[$value] = $condition;
        }

        $expected = [];
        foreach (ScoreAction::cases() as $action) {
            $expected[$action->value] = self::conditionOf($action);
        }

        self::assertSame($expected, $documented, 'Le tableau des actions du README doit lister les actions de ScoreAction, dans l\'ordre, avec la condition de Game::allows().');
    }

    private static function conditionOf(ScoreAction $action): string
    {
        $allowed = [];
        foreach ([GameStatus::Scheduled, GameStatus::Live, GameStatus::Finished] as $status) {
            foreach ([[0, 0], [1, 0], [0, 1], [1, 1]] as [$home, $away]) {
                if (self::gameWith($status, $home, $away)->allows($action)) {
                    $allowed[] = [$status, $home, $away];
                }
            }
        }
        $statuses = array_values(array_unique(array_map(static fn (array $case): string => $case[0]->value, $allowed)));
        self::assertCount(1, $statuses, sprintf('%s est permise dans plusieurs états : le README doit dire comment.', $action->value));
        $label = ['scheduled' => 'match à venir', 'live' => 'match en cours', 'finished' => 'match terminé'][$statuses[0]];

        // Une condition sur le score : l'action n'est permise que si l'un des deux scores n'est pas nul.
        $anyScore = 4 === \count($allowed);
        if ($anyScore) {
            return $label;
        }
        $needsHome = [] === array_filter($allowed, static fn (array $case): bool => 0 === $case[1]);
        $needsAway = [] === array_filter($allowed, static fn (array $case): bool => 0 === $case[2]);
        self::assertTrue($needsHome xor $needsAway, sprintf('La condition de %s sur les scores n\'est ni « domicile » ni « extérieur ».', $action->value));

        return $label.' et score '.($needsHome ? 'à domicile' : 'à l\'extérieur').' supérieur à 0';
    }

    private static function gameWith(GameStatus $status, int $home, int $away): Game
    {
        $game = new Game('A', 'B', new \DateTimeImmutable('2027-01-01 12:00:00 UTC'));
        foreach (['status' => $status, 'homeScore' => $home, 'awayScore' => $away] as $property => $value) {
            (new \ReflectionProperty(Game::class, $property))->setValue($game, $value);
        }

        return $game;
    }

    /**
     * Le tableau des sujets Mercure du README : les trois adresses de GameTopics, et lequel est privé (celui que LivePublisher
     * publie avec « true »).
     */
    public function testTopicsTableMatchesGameTopics(): void
    {
        $expected = [
            GameTopics::ALL => 'public',
            str_replace('7', '{id}', GameTopics::game(7)) => 'public',
            str_replace('7', '{id}', GameTopics::refereeing(7)) => 'privé',
        ];
        // Le README et la fiche 2 recopient le même tableau.
        foreach (['README.md', 'docs/formations/02-sse-et-mercure.md'] as $file) {
            $documented = [];
            preg_match_all('/^\| `(https:\/\/[^`]+)` \| (public|privé) \|/m', $this->read($file), $rows, \PREG_SET_ORDER);
            foreach ($rows as [, $topic, $visibility]) {
                $documented[$topic] = $visibility;
            }
            self::assertSame($expected, $documented, sprintf('Le tableau des sujets de %s doit suivre GameTopics.', $file));
        }

        // Le motif de l'abonnement privé de la page de l'arbitre est le sujet privé, avec « :id ».
        self::assertSame(str_replace('7', ':id', GameTopics::refereeing(7)), GameTopics::REFEREEING_PATTERN);

        // « privé » vient de LivePublisher : le panneau est publié en privé, le score ne l'est pas.
        $publisher = $this->read('src/Live/LivePublisher.php');
        self::assertMatchesRegularExpression('/\$this->send\(\[GameTopics::game\(\$id\), GameTopics::ALL\], false,/', $publisher);
        self::assertMatchesRegularExpression('/\$this->send\(\[GameTopics::refereeing\(\$id\)\], true,/', $publisher);
    }

    /**
     * Les états du contrôleur `live` : la table et le diagramme de la fiche 6 sont ceux de assets/controllers/live_controller.js.
     */
    public function testLiveStatesMatchTheJavaScriptController(): void
    {
        $js = $this->read('assets/controllers/live_controller.js');
        $fiche = $this->read('docs/formations/06-coupures-et-rattrapage.md');

        // La constante STATUS : état => texte affiché.
        $block = self::firstMatch('/const STATUS = \{(.*?)\n\};/s', $js);
        preg_match_all('/^\s+(\w+): \'((?:[^\'\\\\]|\\\\.)*)\',$/m', $block[1], $entries, \PREG_SET_ORDER);
        $status = [];
        foreach ($entries as [, $state, $text]) {
            $status[$state] = rtrim(stripslashes($text));
        }
        self::assertNotEmpty($status);

        // La table : « | `état` | texte | quand | », le texte pouvant être suivi d'une précision entre parenthèses.
        $table = [];
        preg_match_all('/^\| `(\w+)` \| ([^|]+) \|/m', $fiche, $rows, \PREG_SET_ORDER);
        foreach ($rows as [, $state, $text]) {
            if (isset($status[$state])) {
                $table[$state] = trim($text);
            }
        }
        self::assertSame(array_keys($status), array_keys($table), 'La table de la fiche 6 doit lister les états de STATUS, dans l\'ordre.');
        foreach ($status as $state => $text) {
            if ('' === $text) {
                self::fail(sprintf('Le texte de l\'état « %s » est vide dans STATUS.', $state));
            }
            self::assertStringStartsWith($text, $table[$state], sprintf('Le texte de l\'état « %s » de la fiche 6 n\'est plus celui du contrôleur.', $state));
        }

        // Le diagramme : mêmes états que STATUS.
        $diagram = self::firstMatch('/```mermaid\nstateDiagram-v2\n(.*?)```/s', $fiche);
        preg_match_all('/^\s+(\[\*\]|\w+) --> (\w+)/m', $diagram[1], $edges, \PREG_SET_ORDER);
        self::assertNotEmpty($edges);
        $drawn = [];
        $destinations = [];
        foreach ($edges as [, $from, $to]) {
            if ('[*]' !== $from) {
                $drawn[$from] = true;
            }
            $drawn[$to] = true;
            $destinations[$to] = true;
        }
        $states = array_keys($status);
        sort($states);
        $names = array_keys($drawn);
        sort($names);
        self::assertSame($states, $names, 'Le diagramme de la fiche 6 doit montrer exactement les états de STATUS.');

        // Chaque état d'arrivée est un état que le code écrit : show('x') ou l'affectation de this.state.
        $code = preg_replace('/const STATUS = \{.*?\n\};/s', '', $js);
        self::assertIsString($code);
        foreach (array_keys($destinations) as $state) {
            self::assertMatchesRegularExpression(sprintf('/(?:show\(|this\.state = |\? |: )\'%s\'/', $state), $code, sprintf('Le diagramme montre une arrivée en « %s » que le contrôleur n\'écrit nulle part.', $state));
        }
    }

    /**
     * Les comptes du README sont ceux des données de démonstration : même adresse, même nom, même rôle, même mot de passe.
     */
    public function testDemonstrationAccountsMatchTheFixtures(): void
    {
        $fixtures = $this->read('src/DataFixtures/AppFixtures.php');
        preg_match_all('/\$this->member\(\$manager, \'([^\']+)\', \'([^\']+)\'(?:, \[Member::(ROLE_\w+)\])?\)/', $fixtures, $accounts, \PREG_SET_ORDER);
        self::assertNotEmpty($accounts);

        $roles = ['' => 'membre', 'ROLE_REFEREE' => 'arbitre'];
        $readme = $this->read('README.md');
        foreach ($accounts as $account) {
            self::assertStringContainsString(
                sprintf('| `%s` | %s | %s |', $account[1], $account[2], $roles[$account[3] ?? '']),
                $readme,
                sprintf('Le tableau des comptes du README doit contenir %s.', $account[1]),
            );
        }
        self::assertStringContainsString('`'.\App\DataFixtures\AppFixtures::PASSWORD.'`', $readme);
        self::assertSame(\count($accounts), preg_match_all('/^\| `\w+@example\.com` \|/m', $readme), 'Le README décrit un compte qui n\'existe pas.');
    }

    /**
     * Le tableau des matchs de docs/base-de-donnees.md : pour chaque match des données de démonstration, le nombre de lignes
     * de journal et la version (un coup d'envoi et chaque action enregistrent un cran) viennent des étapes jouées.
     */
    public function testDemonstrationGamesMatchTheDatabaseDoc(): void
    {
        $fixtures = $this->read('src/DataFixtures/AppFixtures.php');
        $doc = $this->read('docs/base-de-donnees.md');

        preg_match_all('/\$this->play\(\$manager, \'((?:[^\'\\\\]|\\\\.)*)\', \'((?:[^\'\\\\]|\\\\.)*)\', \'[^\']+\', \[(.*?)\]\);/s', $fixtures, $games, \PREG_SET_ORDER);
        self::assertNotEmpty($games);

        foreach ($games as [, $home, $away, $steps]) {
            $teams = stripslashes($home).' - '.stripslashes($away);
            $entries = preg_match_all('/\[ScoreAction::\w+,/', $steps);
            $row = $this->tableRow($doc, $teams);
            self::assertNotNull($row, sprintf('docs/base-de-donnees.md doit avoir une ligne pour %s.', $teams));
            $cells = array_map('trim', explode('|', trim($row, '| ')));
            self::assertSame(0 === $entries ? 'aucune' : sprintf('%d ligne%s', $entries, $entries > 1 ? 's' : ''), 0 === $entries ? $cells[3] : explode(' (', $cells[3])[0], sprintf('Le journal de %s.', $teams));
            self::assertSame((string) (1 + $entries), $cells[4], sprintf('La version de %s.', $teams));

            // L'état et le score sont ceux que donnent les étapes, jouées sur un vrai Game.
            $game = new Game('A', 'B', new \DateTimeImmutable('2027-01-01 12:00:00 UTC'));
            preg_match_all('/\[ScoreAction::(\w+),/', $steps, $names);
            foreach ($names[1] as $name) {
                $action = \constant(ScoreAction::class.'::'.$name);
                self::assertInstanceOf(ScoreAction::class, $action);
                $game->apply($action);
            }
            $label = [GameStatus::Scheduled->value => 'à venir', GameStatus::Live->value => 'en cours', GameStatus::Finished->value => 'terminé'][$game->getStatus()->value];
            self::assertSame($label, $cells[1], sprintf('L\'état de %s.', $teams));
            self::assertSame(GameStatus::Scheduled === $game->getStatus() ? '' : sprintf('%d - %d', $game->getHomeScore(), $game->getAwayScore()), $cells[2], sprintf('Le score de %s.', $teams));
        }
    }

    /**
     * Les services, le port et l'ordre des commandes du README sont ceux de compose.yaml.
     */
    public function testReadmeCommandsMatchCompose(): void
    {
        $compose = Yaml::parseFile(self::ROOT.'/compose.yaml');
        $services = array_keys($compose['services']);
        sort($services);
        self::assertSame(['app', 'database'], $services);
        self::assertStringContainsString('${APP_PORT:-8080}', $compose['services']['app']['ports'][0]);

        $readme = $this->read('README.md');
        self::assertStringContainsString('http://127.0.0.1:8080', $readme);

        foreach ($this->markdownFiles() as $file) {
            preg_match_all('/docker compose (?:exec(?: -T)?|port|logs|stop|start|restart) ([a-z]+)/', $this->contents($file), $used);
            foreach ($used[1] as $service) {
                self::assertContains($service, $services, sprintf('%s cite le service « %s », absent de compose.yaml.', $this->fromRoot($file), $service));
            }
        }

        // Sans les tables, le site est « sain » mais ses pages répondent 500 ; sans les migrations, les fixtures échouent.
        $sections = [
            'Démarrage avec Docker' => ['docker compose up -d --build --wait', 'doctrine:migrations:migrate --no-interaction', 'doctrine:fixtures:load --no-interaction'],
            'Démarrage avec la Symfony CLI' => ['docker compose up -d --wait database', 'doctrine:migrations:migrate --no-interaction', 'doctrine:fixtures:load --no-interaction'],
        ];
        foreach ($sections as $title => $commands) {
            $start = strpos($readme, "\n## ".$title);
            self::assertIsInt($start, sprintf('Le README doit avoir la section « %s ».', $title));
            $end = strpos($readme, "\n## ", $start + 1);
            $section = substr($readme, $start, false === $end ? null : $end - $start);
            $previous = -1;
            foreach ($commands as $command) {
                $position = strpos($section, $command);
                self::assertIsInt($position, sprintf('La section « %s » doit contenir « %s ».', $title, $command));
                self::assertGreaterThan($previous, $position, sprintf('Dans « %s », « %s » vient trop tôt.', $title, $command));
                $previous = $position;
            }
        }

        // docs/docker.md donne le même ordre.
        $docker = $this->read('docs/docker.md');
        $previous = -1;
        foreach (['docker compose up -d --build --wait', 'doctrine:migrations:migrate --no-interaction', 'doctrine:fixtures:load --no-interaction'] as $command) {
            $position = strpos($docker, $command);
            self::assertIsInt($position, sprintf('docs/docker.md doit contenir « %s ».', $command));
            self::assertGreaterThan($previous, $position, sprintf('Dans docs/docker.md, « %s » vient trop tôt.', $command));
            $previous = $position;
        }

        // Le nombre de fils du script de contrôle.
        $prod = $this->read('tests/compose.prod.yaml');
        $threads = self::firstMatch('/FRANKENPHP_CONFIG: \|-\n\s+num_threads (\d+)/', $prod);
        self::assertStringContainsString('`num_threads '.$threads[1].'`', $docker);
    }

    /**
     * Les chiffres que les fiches répètent viennent de la configuration et du contrôleur : une valeur changée sans la doc fait échouer.
     */
    public function testDocumentedFiguresMatchTheConfiguration(): void
    {
        $services = Yaml::parseFile(self::ROOT.'/config/services.yaml', Yaml::PARSE_CUSTOM_TAGS)['parameters'];
        $budget = $this->read('docs/formations/07-deux-arbitres.md');
        self::assertStringContainsString(sprintf('`app.mercure.timeout` = %s s', str_replace('.', ',', (string) $services['app.mercure.timeout'])), $budget);
        self::assertStringContainsString(sprintf('`app.mercure.max_duration` = %s s', str_replace('.', ',', (string) $services['app.mercure.max_duration'])), $budget);

        // Le délai qui sépare deux saisies, dans la fiche 7 et dans les limites du README.
        $gesture = self::firstMatch('/const SAME_GESTURE = (\d+);/', $this->read('assets/controllers/live_controller.js'));
        self::assertStringContainsString(sprintf('`SAME_GESTURE` = %s ms', $gesture[1]), $budget);
        self::assertStringContainsString(sprintf('Deux saisies voulues à moins de %s ms', $gesture[1]), $this->read('README.md'));

        $private = $this->read('docs/formations/05-canal-prive.md');
        foreach (['app.mercure.cookie_lifetime', 'app.live.renew_after', 'app.live.renew_limit'] as $name) {
            self::assertStringContainsString(
                sprintf('| `%s` | %s s |', $name, number_format((int) $services[$name], 0, '', ' ')),
                $private,
                sprintf('La fiche 5 doit citer %s.', $name),
            );
        }
        self::assertStringContainsString(sprintf('`mercure.default_cookie_lifetime: %d`', $services['app.mercure.cookie_lifetime']), $private);

        // Les valeurs par défaut du contrôleur.
        $js = $this->read('assets/controllers/live_controller.js');
        $fiche = $this->read('docs/formations/06-coupures-et-rattrapage.md');
        // La fiche écrit « `lostAfter` 5 000 ms » et « `resyncEvery` ms (60 000) ».
        foreach (['lostAfter' => '`lostAfter` %s ms', 'giveUpAfter' => '`giveUpAfter` %s ms', 'resyncEvery' => '`resyncEvery` ms (%s)'] as $name => $format) {
            $value = self::firstMatch('/'.$name.': \{ type: Number, default: (\d+) \}/', $js);
            self::assertStringContainsString(sprintf($format, number_format((int) $value[1], 0, '', ' ')), $fiche, sprintf('La fiche 6 doit citer %s.', $name));
        }

        // La suite des attentes entre deux rattrapages : 0, 1 s, 2 s, 4 s, 8 s, puis 15 s.
        $delays = self::firstMatch('/const RETRY_DELAYS = \[([\d, ]+)\];/', $js);
        $delays = array_map('intval', explode(',', $delays[1]));
        $labels = ['1er, à la première connexion', '2e', '3e', '4e', '5e'];
        foreach ($delays as $index => $milliseconds) {
            if ($index === \count($delays) - 1) {
                $label = ($index + 1).'e et suivants';
            } else {
                $label = $labels[$index];
            }
            $cell = 0 === $milliseconds ? '0' : ($milliseconds / 1000).' s';
            self::assertStringContainsString(sprintf('| %s | %s |', $label, $cell), $fiche, sprintf('La table des délais de la fiche 6 doit dire « %s » pour l\'essai « %s ».', $cell, $label));
        }
    }

    /**
     * Cherche une ligne de tableau : le nom et la version doivent être sur la même ligne.
     */
    private static function assertVersionRow(string $name, string $version, string $markdown): void
    {
        $row = sprintf('/^\|\s*`?%s`?\s*\|\s*`?%s`?\s*\|/m', preg_quote($name, '/'), preg_quote($version, '/'));

        self::assertMatchesRegularExpression($row, $markdown, sprintf('versions.md doit indiquer %s en version %s.', $name, $version));
    }

    /**
     * @return array<int, string> les groupes de la première correspondance ; le test échoue s'il n'y en a pas
     */
    private static function firstMatch(string $pattern, string $subject): array
    {
        self::assertSame(1, preg_match($pattern, $subject, $match), sprintf('Introuvable : %s', $pattern));

        return $match;
    }

    private function tableRow(string $markdown, string $firstCell): ?string
    {
        foreach (explode("\n", $markdown) as $line) {
            if (str_starts_with($line, '| '.$firstCell.' |')) {
                return $line;
            }
        }

        return null;
    }

    /**
     * Le workflow de la CI, ou null quand .github n'est pas là (il n'est pas copié dans l'image Docker).
     */
    private function readWorkflow(): ?string
    {
        return is_file(self::ROOT.'/.github/workflows/ci.yml') ? $this->read('.github/workflows/ci.yml') : null;
    }

    /**
     * @return list<string>
     */
    private function markdownFiles(): array
    {
        $files = [self::ROOT.'/README.md'];
        if (!is_dir(self::ROOT.'/docs')) {
            return $files;
        }

        $iterator = new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator(self::ROOT.'/docs', \FilesystemIterator::SKIP_DOTS));
        foreach ($iterator as $file) {
            if ('md' === $file->getExtension()) {
                $files[] = $file->getPathname();
            }
        }
        sort($files);

        return $files;
    }

    /**
     * Renvoie les cibles des liens Markdown, sans les URL absolues. Les ancres de la page même (« #titre ») sont sur demande.
     *
     * @return list<string>
     */
    private function relativeLinks(string $file, bool $withInternalAnchors = false): array
    {
        // [^)\n \t] et non \s : après un setlocale() d'un autre test, \s reconnaît l'octet 0xA0, qui coupe un lien contenant « à ».
        preg_match_all('/\]\(([^)\n \t]*)[^)]*\)/', $this->withoutFences($file), $matches);

        $links = [];
        foreach ($matches[1] as $target) {
            if (!preg_match('#^https?://#', $target) && ($withInternalAnchors || !str_starts_with($target, '#'))) {
                $links[] = $target;
            }
        }

        return $links;
    }

    /**
     * Les ancres que GitHub donne aux titres : minuscules, accents gardés, ponctuation retirée, espaces en tirets.
     * Un titre répété reçoit « -1 », puis « -2 ».
     *
     * @return list<string>
     */
    private function anchors(string $file): array
    {
        preg_match_all('/^#{1,6} +(.+)$/m', $this->withoutFences($file), $matches);

        $anchors = [];
        $seen = [];
        foreach ($matches[1] as $heading) {
            $text = self::replace('/\[([^\]]*)\]\([^)]*\)/', '$1', trim($heading));
            $anchor = str_replace(' ', '-', self::replace('/[^\p{L}\p{M}\p{N}_ -]/u', '', mb_strtolower($text)));
            $count = $seen[$anchor] ?? 0;
            $seen[$anchor] = $count + 1;
            $anchors[] = 0 === $count ? $anchor : $anchor.'-'.$count;
        }

        return $anchors;
    }

    /**
     * preg_replace() rend null si l'expression échoue (UTF-8 invalide, par exemple) : le test doit alors échouer.
     */
    private static function replace(string $pattern, string $replacement, string $subject): string
    {
        $result = preg_replace($pattern, $replacement, $subject);
        self::assertIsString($result, sprintf('Expression %s en échec sur « %s ».', $pattern, $subject));

        return $result;
    }

    /**
     * Le texte sans les blocs de code, y compris ceux d'une liste, qui sont en retrait.
     */
    private function withoutFences(string $file): string
    {
        return is_file($file) ? self::replace('/^ *```.*?^ *```/ms', '', self::contents($file)) : '';
    }

    /**
     * Renvoie le chemin de la cible depuis la racine, ou null si elle n'existe pas dans le projet.
     */
    private function resolve(string $file, string $link): ?string
    {
        $target = strtok($link, '#');
        $path = false === $target ? false : realpath(\dirname($file).'/'.$target);
        if (false === $path) {
            return null;
        }

        $root = self::root();
        if ($path !== $root && !str_starts_with($path, $root.'/')) {
            return null;
        }

        return substr($path, \strlen($root) + 1);
    }

    private function fromRoot(string $file): string
    {
        return substr(realpath($file) ?: $file, \strlen(self::root()) + 1);
    }

    private function read(string $file): string
    {
        return file_exists(self::ROOT.'/'.$file) ? self::contents(self::ROOT.'/'.$file) : '';
    }

    private static function contents(string $path): string
    {
        $contents = file_get_contents($path);
        self::assertIsString($contents, sprintf('Lecture impossible : %s.', $path));

        return $contents;
    }

    private static function root(): string
    {
        $root = realpath(self::ROOT);
        self::assertIsString($root, 'La racine du projet est introuvable.');

        return $root;
    }
}
