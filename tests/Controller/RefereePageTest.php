<?php

namespace App\Tests\Controller;

use App\Controller\RefereeController;
use App\Repository\ScoreEntryRepository;
use App\Tests\Support\GameWebTestCase;
use Doctrine\DBAL\Connection;
use Doctrine\ORM\Event\PreFlushEventArgs;
use Doctrine\ORM\Events;
use PHPUnit\Framework\Attributes\DataProvider;
use Symfony\Component\DomCrawler\Crawler;
use Symfony\Component\HttpFoundation\Cookie;
use Symfony\Component\HttpKernel\Attribute\Lock;
use Symfony\Component\HttpKernel\Event\RequestEvent;
use Symfony\Component\HttpKernel\KernelEvents;
use Symfony\Component\Mercure\Exception\RuntimeException as MercureRuntimeException;
use Symfony\Component\Process\Process;
use Twig\Environment;

class RefereePageTest extends GameWebTestCase
{
    private const string RACING = 'Racing d\'Arras & Artois';

    public function testOnlyRefereesEnter(): void
    {
        $id = $this->gameId('Lyon', 'Nantes');
        $version = $this->version($id);

        // Anonyme : la page de connexion, et rien n'est écrit.
        $this->client->request('GET', '/arbitre/matchs/'.$id);
        $this->assertResponseRedirects('/connexion');
        $this->client->request('POST', '/arbitre/matchs/'.$id.'/but-domicile', ['version' => (string) $version, '_token' => 'csrf-token']);
        $this->assertResponseRedirects('/connexion');
        $this->assertSame([2, 1, $version], $this->scoreAndVersion($id));

        // Nina a un compte, mais pas le rôle d'arbitre : 403, en français, sans détail technique.
        $this->client->loginUser($this->member('nina@example.com'));
        $this->client->request('GET', '/arbitre/matchs/'.$id);
        $this->assertResponseStatusCodeSame(403);
        $this->assertSelectorTextSame('h1', 'Accès refusé.');
        $this->assertSelectorTextContains('main', 'réservée aux arbitres');
        $this->assertSelectorTextContains('main', 'connectez-vous');
        $this->assertStringNotContainsString('rechargez', mb_strtolower((string) $this->client->getResponse()->getContent()), 'Un rechargement ne change rien à un refus de rôle.');
        $html = (string) $this->client->getResponse()->getContent();
        $this->assertSame('fr', $this->client->getCrawler()->filter('html')->attr('lang'));
        foreach (['Access Denied', 'Exception', 'Stack trace'] as $detail) {
            $this->assertStringNotContainsString($detail, $html);
        }
        $this->client->request('POST', '/arbitre/matchs/'.$id.'/but-domicile', ['version' => (string) $version, '_token' => 'csrf-token']);
        $this->assertResponseStatusCodeSame(403);
        $this->assertSame([2, 1, $version], $this->scoreAndVersion($id));

        // Karim est arbitre.
        $this->client->loginUser($this->member('karim@example.com'));
        $this->client->request('GET', '/arbitre/matchs/'.$id);
        $this->assertResponseIsSuccessful();
        $this->assertSelectorTextContains('h1', 'Lyon');
    }

    public function testAnAnonymousVisitorComesBackToTheRefereePageAfterLoggingIn(): void
    {
        $id = $this->gameId('Lyon', 'Nantes');
        $this->client->request('GET', '/arbitre/matchs/'.$id);
        $this->assertResponseRedirects('/connexion');
        $this->client->followRedirect();

        $this->client->submitForm('Se connecter', ['_username' => 'karim@example.com', '_password' => 'motdepasse']);

        $this->assertResponseRedirects('/arbitre/matchs/'.$id);
    }

    /**
     * @return iterable<string, array{string, ?array{int, int}, list<string>}>
     */
    public static function possibleActions(): iterable
    {
        yield 'à venir' => ['Bordeaux', null, ['demarrer']];
        yield 'en cours à 0 - 0' => [self::RACING, [0, 0], ['but-domicile', 'but-exterieur', 'terminer']];
        yield 'en cours à 1 - 0' => [self::RACING, [1, 0], ['but-domicile', 'but-exterieur', 'corriger-domicile', 'terminer']];
        yield 'en cours à 0 - 1' => [self::RACING, [0, 1], ['but-domicile', 'but-exterieur', 'corriger-exterieur', 'terminer']];
        yield 'en cours à 1 - 1' => [self::RACING, [1, 1], ['but-domicile', 'but-exterieur', 'corriger-domicile', 'corriger-exterieur', 'terminer']];
        yield 'en cours à 2 - 1' => ['Lyon', null, ['but-domicile', 'but-exterieur', 'corriger-domicile', 'corriger-exterieur', 'terminer']];
        yield 'terminé' => ['Marseille', null, []];
    }

    /**
     * @param ?array{int, int} $score
     * @param list<string>     $expected
     */
    #[DataProvider('possibleActions')]
    public function testOnlyPossibleActionsAreShown(string $homeTeam, ?array $score, array $expected): void
    {
        $id = (int) $this->connection()->fetchOne('SELECT id FROM game WHERE home_team = ?', [$homeTeam]);
        if (null !== $score) {
            $this->connection()->executeStatement('UPDATE game SET home_score = ?, away_score = ? WHERE id = ?', [...$score, $id]);
        }
        $version = $this->version($id);
        $this->client->loginUser($this->member('karim@example.com'));

        $crawler = $this->client->request('GET', '/arbitre/matchs/'.$id);

        $this->assertResponseIsSuccessful();
        $ids = $crawler->filter('#panel-'.$id.' form')->each(static fn (Crawler $form) => (string) $form->attr('id'));
        $this->assertSame(array_map(static fn (string $action) => $action.'-'.$id, $expected), $ids);
        foreach ($expected as $action) {
            $form = $crawler->filter('#'.$action.'-'.$id);
            $this->assertSame('post', strtolower((string) $form->attr('method')), $action);
            $this->assertSame('/arbitre/matchs/'.$id.'/'.$action, $form->attr('action'), $action);
            $this->assertSame((string) $version, $form->filter('input[type=hidden][name=version]')->attr('value'), $action);
            $this->assertNotSame('', (string) $form->filter('input[type=hidden][name=_token]')->attr('value'), $action);
            $this->assertCount(1, $form->filter('button[type=submit]'), $action);
            $this->assertNotSame('', trim($form->filter('button')->text()), $action);
        }
        if ([] === $expected) {
            $this->assertSelectorTextContains('#panel-'.$id, 'Ce match est terminé');
        }
    }

    public function testButtonsNeedNoJavaScriptAndTheEndIsAnnouncedAsFinal(): void
    {
        $id = $this->gameId('Lyon', 'Nantes');
        $this->client->loginUser($this->member('karim@example.com'));

        $crawler = $this->client->request('GET', '/arbitre/matchs/'.$id);

        $panel = $crawler->filter('#panel-'.$id)->outerHtml();
        $this->assertDoesNotMatchRegularExpression('/<script|onclick|onsubmit|confirm\(|javascript:|data-controller|data-turbo-confirm/i', $panel);
        $this->assertSelectorTextContains('#terminer-'.$id.' button', 'Terminer le match');
        // Le caractère définitif est écrit à côté du bouton, et relié à lui pour les lecteurs d'écran.
        $hintId = (string) $crawler->filter('#terminer-'.$id.' button')->attr('aria-describedby');
        $this->assertNotSame('', $hintId);
        $this->assertStringContainsString('définitif', mb_strtolower($crawler->filter('#'.$hintId)->text()));
        // Un formulaire par action, avec ses propres champs : aucun bouton ne dépend d'un autre formulaire.
        $this->assertCount(0, $crawler->filter('#panel-'.$id.' form form'));
        $this->assertCount(0, $crawler->filter('#panel-'.$id.' button[form]'));
        $this->assertCount(0, $crawler->filter('#panel-'.$id.' button[formaction]'));
        $this->assertCount(5, $crawler->filter('#panel-'.$id.' form'));
        $this->assertCount(5, $crawler->filter('#panel-'.$id.' button'));
        foreach ($crawler->filter('#panel-'.$id.' button')->each(static fn (Crawler $b) => (string) $b->attr('tabindex')) as $tabindex) {
            $this->assertSame('', $tabindex, 'Aucun tabindex : l\'ordre du clavier est celui de la page.');
        }
    }

    public function testTheLabelsNameTheTeamsAndAreEscaped(): void
    {
        $id = $this->gameId(self::RACING, 'AS Saint-Étienne');
        $this->connection()->executeStatement('UPDATE game SET home_score = 1 WHERE id = ?', [$id]);
        $this->client->loginUser($this->member('karim@example.com'));

        $crawler = $this->client->request('GET', '/arbitre/matchs/'.$id);

        $this->assertSame('But pour '.self::RACING, trim($crawler->filter('#but-domicile-'.$id.' button')->text()));
        $this->assertSame('But pour AS Saint-Étienne', trim($crawler->filter('#but-exterieur-'.$id.' button')->text()));
        $this->assertSame('Retirer un but à '.self::RACING, trim($crawler->filter('#corriger-domicile-'.$id.' button')->text()));
        $html = (string) $this->client->getResponse()->getContent();
        $this->assertStringContainsString('But pour Racing d&#039;Arras &amp; Artois', $html);
        $this->assertStringNotContainsString('But pour Racing d\'Arras &', $html);
    }

    public function testThePanelIsTheSameOutsideTheRequestAndForEveryReferee(): void
    {
        $id = $this->gameId('Lyon', 'Nantes');
        $game = $this->game('Lyon', 'Nantes');
        $entries = static::getContainer()->get(ScoreEntryRepository::class)->findLatest($game);
        // Rendu hors requête, avant toute requête : comme le fera la diffusion aux arbitres. Ni app, ni session, ni utilisateur.
        $alone = trim(static::getContainer()->get(Environment::class)->render('referee/_panel.html.twig', ['game' => $game, 'entries' => $entries]));

        $this->client->loginUser($this->member('karim@example.com'));
        $forKarim = $this->client->request('GET', '/arbitre/matchs/'.$id)->filter('#panel-'.$id)->outerHtml();
        $this->client->loginUser($this->member('lea@example.com'));
        $forLea = $this->client->request('GET', '/arbitre/matchs/'.$id)->filter('#panel-'.$id)->outerHtml();

        // Octet pour octet : le rendu hors requête est dans la page, et la page est la même pour deux arbitres.
        $this->assertStringContainsString($alone, (string) $this->client->getResponse()->getContent());
        $this->assertSame($forKarim, $forLea);
        $this->assertSame((new Crawler($alone))->filter('#panel-'.$id)->outerHtml(), $forKarim);
        $this->assertStringStartsWith(\sprintf('<div id="panel-%d" data-version="%d"', $id, $game->getVersion()), $alone);
        // Le jeton est le même pour tous : il ne vient d'aucune session.
        $this->assertStringContainsString('name="_token" value="csrf-token"', $alone);
    }

    public function testThePanelTemplateReadsNeitherTheRequestNorTheUser(): void
    {
        // Les commentaires Twig ne comptent pas : ils peuvent dire ce que le gabarit ne lit pas.
        $source = (string) preg_replace('/\{#.*?#\}/s', '', (string) file_get_contents(\dirname(__DIR__, 2).'/templates/referee/_panel.html.twig'));

        $this->assertDoesNotMatchRegularExpression('/\bapp[.\[]|is_granted|session|\.user\b|\brequest\b|flashes|csrf_token\((?!\'score\')/i', $source);
    }

    public function testAnActionRedirectsWithAMessage(): void
    {
        $id = $this->gameId('Lyon', 'Nantes');
        $version = $this->version($id);
        // Après les saisies de démonstration (la dernière est à 19 h 05 UTC) : la nouvelle ligne est la plus récente.
        self::mockTime('2027-01-09 21:30:00 UTC');
        $this->client->loginUser($this->member('karim@example.com'));
        $crawler = $this->client->request('GET', '/arbitre/matchs/'.$id);

        $this->client->submit($crawler->filter('#but-domicile-'.$id)->form());

        $this->assertResponseRedirects('/arbitre/matchs/'.$id, 303);
        $crawler = $this->client->followRedirect();
        $this->assertSelectorTextContains('.flash-success[role="status"]', 'Enregistré');
        $this->assertSelectorTextContains('.flash-success', '3 - 1');
        $this->assertSelectorTextContains('#score-'.$id, '3 - 1');
        $this->assertSame([3, 1, $version + 1], $this->scoreAndVersion($id));
        $this->assertSame((string) ($version + 1), $crawler->filter('#but-domicile-'.$id.' input[name=version]')->attr('value'), 'Le formulaire suivant porte la nouvelle version.');
        $this->assertSame((string) ($version + 1), $crawler->filter('#panel-'.$id)->attr('data-version'));
        // Le journal : l'heure de Paris (21 h 30 en UTC, donc 22 h 30), l'arbitre, l'action, le score avant et après.
        $first = $crawler->filter('#panel-'.$id.' ol.journal li')->first();
        $this->assertSame('2027-01-09T22:30:00+01:00', $first->filter('time')->attr('datetime'));
        $this->assertStringContainsString('22:30', $first->filter('time')->text());
        $this->assertStringContainsString('Karim Benali', $first->text());
        $this->assertStringContainsString('But de l\'équipe à domicile', $first->text());
        $this->assertMatchesRegularExpression('/2 - 1\s*→\s*3 - 1/u', $first->text());
    }

    public function testTheLifeOfAMatchFromStartToFinish(): void
    {
        $id = $this->gameId('Bordeaux', 'Toulouse');
        $this->client->loginUser($this->member('lea@example.com'));

        foreach ([['demarrer', 'En cours', '0 - 0'], ['but-exterieur', 'En cours', '0 - 1'], ['terminer', 'Terminé', '0 - 1']] as [$action, $label, $score]) {
            $crawler = $this->client->request('GET', '/arbitre/matchs/'.$id);
            $this->client->submit($crawler->filter('#'.$action.'-'.$id)->form());
            $this->assertResponseRedirects('/arbitre/matchs/'.$id, 303);
            $this->client->followRedirect();
            $this->assertSelectorTextContains('.flash-success', '« '.$label.' »');
            $this->assertSelectorTextContains('.flash-success', $score);
        }

        $this->assertSelectorNotExists('#panel-'.$id.' form');
        $this->assertSelectorTextContains('#panel-'.$id, 'Ce match est terminé');
        $this->assertCount(3, $this->client->getCrawler()->filter('#panel-'.$id.' ol.journal li'));
    }

    public function testAForgedActionIsRefusedWithAMessage(): void
    {
        $id = $this->gameId('Lyon', 'Nantes');
        $version = $this->version($id);
        $entries = $this->entryCount($id);
        $this->client->loginUser($this->member('karim@example.com'));
        $this->client->request('GET', '/arbitre/matchs/'.$id);

        // Le match est déjà en cours : aucun bouton « Démarrer », mais la requête est envoyée quand même.
        $this->client->request('POST', '/arbitre/matchs/'.$id.'/demarrer', ['version' => (string) $version, '_token' => 'csrf-token']);

        $this->assertResponseRedirects('/arbitre/matchs/'.$id, 303);
        $this->client->followRedirect();
        $this->assertSelectorTextContains('.flash-error[role="alert"]', 'Cette action n\'est pas possible : le match est « En cours ».');
        $this->assertSame([2, 1, $version], $this->scoreAndVersion($id));
        $this->assertSame($entries, $this->entryCount($id));
    }

    public function testTheSameFormSentTwiceCountsOnce(): void
    {
        $id = $this->gameId('Lyon', 'Nantes');
        $version = $this->version($id);
        $entries = $this->entryCount($id);
        $this->client->loginUser($this->member('karim@example.com'));
        $crawler = $this->client->request('GET', '/arbitre/matchs/'.$id);
        $form = $crawler->filter('#but-domicile-'.$id)->form();

        // Le même formulaire, donc la même version, envoyé deux fois (un renvoi). Ce n'est PAS un double clic : dans un
        // navigateur, la page est déjà à jour au second clic, qui porte la nouvelle version. Celui-là est dans DoubleSendTest.
        $this->client->submit($form);
        $this->assertResponseRedirects('/arbitre/matchs/'.$id, 303);
        $this->client->submit($form);

        $this->assertResponseRedirects('/arbitre/matchs/'.$id, 303);
        $this->client->followRedirect();
        $this->assertSelectorTextContains('.flash-error[role="alert"]', 'Le score a changé entre-temps : il est maintenant de 3 - 1. Rien n\'a été enregistré.');
        $this->assertSame([3, 1, $version + 1], $this->scoreAndVersion($id), 'Un seul but.');
        $this->assertSame($entries + 1, $this->entryCount($id), 'Une seule ligne de journal.');
    }

    public function testALostRaceThroughTheControllerIsA303WithTheRightMessageAndTheNextRequestWorks(): void
    {
        $id = $this->gameId('Lyon', 'Nantes');
        $version = $this->version($id);
        $entries = $this->entryCount($id);
        // Comme un worker FrankenPHP : le même noyau sert les requêtes suivantes. Doctrine ferme l'EntityManager après la course perdue,
        // et c'est le Registry qui doit en rendre un neuf (services remis à zéro au début de la requête suivante).
        $this->client->disableReboot();
        $this->client->loginUser($this->member('karim@example.com'));
        $form = $this->client->request('GET', '/arbitre/matchs/'.$id)->filter('#but-domicile-'.$id)->form();

        // Un collègue écrit entre la lecture du match et son enregistrement : seule la base peut refuser (version Doctrine).
        $colleague = new class {
            public bool $done = false;

            public function preFlush(PreFlushEventArgs $args): void
            {
                if ($this->done) {
                    return;
                }
                $this->done = true;
                $args->getObjectManager()->getConnection()->executeStatement('UPDATE game SET away_score = away_score + 1, version = version + 1 WHERE home_team = ?', ['Lyon']);
            }
        };
        $this->entityManager->getEventManager()->addEventListener(Events::preFlush, $colleague);

        $this->client->submit($form);

        $this->assertTrue($colleague->done, 'La course a bien eu lieu pendant l\'enregistrement.');
        $this->assertResponseRedirects('/arbitre/matchs/'.$id, 303);
        $crawler = $this->client->followRedirect();
        $this->assertSelectorTextContains('.flash-error[role="alert"]', 'Le score a changé entre-temps : il est maintenant de 2 - 2. Rien n\'a été enregistré.');
        $this->assertSame([2, 2, $version + 1], $this->scoreAndVersion($id), 'Seul le but du collègue est écrit.');
        $this->assertSame($entries, $this->entryCount($id));

        // La requête suivante, dans le même noyau : un EntityManager neuf, une saisie qui réussit.
        $this->client->submit($crawler->filter('#but-domicile-'.$id)->form());
        $this->assertResponseRedirects('/arbitre/matchs/'.$id, 303);
        $this->client->followRedirect();
        $this->assertSelectorTextContains('.flash-success', '3 - 2');
        $this->assertSame([3, 2, $version + 2], $this->scoreAndVersion($id));
        $this->assertSame($entries + 1, $this->entryCount($id));
    }

    /**
     * @return iterable<string, array{array<string, mixed>}>
     */
    public static function badVersions(): iterable
    {
        yield 'absente' => [[]];
        yield 'vide' => [['version' => '']];
        yield 'texte' => [['version' => 'abc']];
        yield 'négative' => [['version' => '-1']];
        yield 'décimale' => [['version' => '1.5']];
        yield 'avec une espace' => [['version' => ' 1']];
        yield 'notation scientifique' => [['version' => '1e3']];
        yield 'démesurée' => [['version' => '99999999999999999999']];
        yield 'tableau' => [['version' => ['1']]];
        yield 'tableau à clé' => [['version' => ['a' => ['b' => '1']]]];
    }

    /**
     * @param array<string, mixed> $fields
     */
    #[DataProvider('badVersions')]
    public function testAMalformedVersionIsA400AndWritesNothing(array $fields): void
    {
        $id = $this->gameId('Lyon', 'Nantes');
        $before = $this->scoreAndVersion($id);
        $entries = $this->entryCount($id);
        $this->client->loginUser($this->member('karim@example.com'));
        $this->client->request('GET', '/arbitre/matchs/'.$id);

        $this->client->request('POST', '/arbitre/matchs/'.$id.'/but-domicile', $fields + ['_token' => 'csrf-token']);

        $this->assertResponseStatusCodeSame(400);
        $this->assertSame($before, $this->scoreAndVersion($id));
        $this->assertSame($entries, $this->entryCount($id));
    }

    /**
     * @return iterable<string, array{array<string, mixed>, array<string, string>, bool}>
     */
    public static function badTokens(): iterable
    {
        yield 'jeton absent' => [[], [], true];
        yield 'jeton vide' => [['_token' => ''], [], true];
        yield 'jeton inventé' => [['_token' => 'faux'], [], true];
        yield 'jeton en tableau' => [['_token' => ['csrf-token']], [], true];
        yield 'envoyé depuis un autre site' => [['_token' => 'csrf-token'], ['HTTP_SEC_FETCH_SITE' => 'cross-site'], true];
        yield 'origine d\'un autre site' => [['_token' => 'csrf-token'], ['HTTP_ORIGIN' => 'https://autre.example'], false];
        yield 'aucune origine connue' => [['_token' => 'csrf-token'], [], false];
    }

    /**
     * @param array<string, mixed>  $fields
     * @param array<string, string> $server
     */
    #[DataProvider('badTokens')]
    public function testABadCsrfTokenWritesNothing(array $fields, array $server, bool $visitedFirst): void
    {
        $id = $this->gameId('Lyon', 'Nantes');
        $before = $this->scoreAndVersion($id);
        $entries = $this->entryCount($id);
        $this->client->loginUser($this->member('karim@example.com'));
        if ($visitedFirst) {
            $this->client->request('GET', '/arbitre/matchs/'.$id);
        }

        $this->client->request('POST', '/arbitre/matchs/'.$id.'/but-domicile', ['version' => (string) $before[2]] + $fields, server: $server);

        $this->assertResponseStatusCodeSame(403);
        // Avec un jeton sans état, recharger ne change rien : le texte nomme la vraie cause (l'origine de la requête).
        $this->assertSelectorTextContains('main', 'autre site');
        $this->assertStringNotContainsString('rechargez', mb_strtolower((string) $this->client->getResponse()->getContent()));
        $this->assertSame($before, $this->scoreAndVersion($id));
        $this->assertSame($entries, $this->entryCount($id));
    }

    public function testOutOfRangeIdsAndUnknownActionsAre404(): void
    {
        $id = $this->gameId('Lyon', 'Nantes');
        $this->client->loginUser($this->member('karim@example.com'));

        foreach (['0', '-1', 'abc', '999999', '2147483648', '99999999999999999999'] as $badId) {
            $this->client->request('GET', '/arbitre/matchs/'.$badId);
            $this->assertResponseStatusCodeSame(404, 'GET '.$badId);
            $this->client->request('POST', '/arbitre/matchs/'.$badId.'/demarrer', ['version' => '1', '_token' => 'csrf-token']);
            $this->assertResponseStatusCodeSame(404, 'POST '.$badId);
        }
        foreach (['inconnue', 'DEMARRER', 'but', '0'] as $badAction) {
            $this->client->request('POST', '/arbitre/matchs/'.$id.'/'.$badAction, ['version' => (string) $this->version($id), '_token' => 'csrf-token']);
            $this->assertResponseStatusCodeSame(404, 'action '.$badAction);
        }
        $this->client->request('GET', '/arbitre/matchs/2147483647');
        $this->assertSelectorTextSame('h1', 'Cette page n\'existe pas.');
        $this->assertSame([2, 1], \array_slice($this->scoreAndVersion($id), 0, 2));
    }

    public function testTheActionRouteOnlyAcceptsPost(): void
    {
        $id = $this->gameId('Lyon', 'Nantes');
        $this->client->loginUser($this->member('karim@example.com'));

        $this->client->request('GET', '/arbitre/matchs/'.$id.'/but-domicile');

        $this->assertResponseStatusCodeSame(405);
        $this->assertSame([2, 1], \array_slice($this->scoreAndVersion($id), 0, 2));
    }

    public function testEachRefereePageHasOneH1AndItsOwnTitle(): void
    {
        $this->client->loginUser($this->member('karim@example.com'));
        $titles = [];
        foreach (['Lyon' => 'Nantes', 'Marseille' => 'Lille'] as $home => $away) {
            $crawler = $this->client->request('GET', '/arbitre/matchs/'.$this->gameId($home, $away));
            $this->assertCount(1, $crawler->filter('h1'));
            $this->assertStringContainsString($home, $crawler->filter('h1')->text());
            $titles[] = $crawler->filter('title')->text();
        }

        $this->assertCount(2, array_unique($titles));
    }

    public function testTheJournalIsInParisTimeNewestFirstWithBothScores(): void
    {
        $id = $this->gameId('Lyon', 'Nantes');
        $this->client->loginUser($this->member('lea@example.com'));

        $crawler = $this->client->request('GET', '/arbitre/matchs/'.$id);

        $rows = $crawler->filter('#panel-'.$id.' ol.journal li');
        $this->assertCount(6, $rows);
        // Le plus récent d'abord : la correction de Karim, 65 minutes après le coup d'envoi de 19 h UTC, soit 21 h 05 à Paris.
        $this->assertSame('2027-01-09T21:05:00+01:00', $rows->first()->filter('time')->attr('datetime'));
        $this->assertStringContainsString('21:05', $rows->first()->text());
        $this->assertStringContainsString('Karim Benali', $rows->first()->text());
        $this->assertStringContainsString('Corriger : retirer un but à domicile', $rows->first()->text());
        $this->assertMatchesRegularExpression('/3 - 1\s*→\s*2 - 1/u', $rows->first()->text());
        $this->assertStringContainsString('Démarrer le match', $rows->last()->text());
        $this->assertStringContainsString('20:00', $rows->last()->text());
    }

    public function testTheJournalEscapesTeamAndRefereeNames(): void
    {
        $id = $this->gameId(self::RACING, 'AS Saint-Étienne');
        $this->connection()->executeStatement("UPDATE member SET display_name = '<b>Léa</b> & \"Cie\"' WHERE email = 'lea@example.com'");
        $this->client->loginUser($this->member('karim@example.com'));

        $this->client->request('GET', '/arbitre/matchs/'.$id);

        $html = (string) $this->client->getResponse()->getContent();
        $this->assertStringContainsString('&lt;b&gt;Léa&lt;/b&gt; &amp; &quot;Cie&quot;', $html);
        $this->assertStringNotContainsString('<b>Léa</b>', $html);
    }

    public function testTheRefereeLinkIsOnlyForRefereesAndOutsideTheScoreFragment(): void
    {
        $id = $this->gameId('Lyon', 'Nantes');

        $anonymous = $this->client->request('GET', '/matchs/'.$id);
        $this->assertCount(0, $anonymous->filter('a[href^="/arbitre"]'));

        $this->client->loginUser($this->member('nina@example.com'));
        $this->assertCount(0, $this->client->request('GET', '/matchs/'.$id)->filter('a[href^="/arbitre"]'));

        $this->client->loginUser($this->member('karim@example.com'));
        $crawler = $this->client->request('GET', '/matchs/'.$id);
        $link = $crawler->filter('a[href="/arbitre/matchs/'.$id.'"]');
        $this->assertCount(1, $link);
        $this->assertCount(0, $crawler->filter('#score-'.$id.' a'), 'Le fragment public reste identique pour tous.');
        $this->assertStringContainsString('arbitre', mb_strtolower($link->text()));
    }

    public function testTheRefereePageLinksBackToThePublicPage(): void
    {
        $id = $this->gameId('Lyon', 'Nantes');
        $this->client->loginUser($this->member('karim@example.com'));

        $crawler = $this->client->request('GET', '/arbitre/matchs/'.$id);

        $this->assertCount(1, $crawler->filter('main a[href="/matchs/'.$id.'"]'));
    }

    public function testTheActionIsLockedPerGameAndTheLockIsTakenBeforeTheArguments(): void
    {
        $method = new \ReflectionMethod(RefereeController::class, 'apply');
        $attributes = $method->getAttributes(Lock::class);

        $this->assertCount(1, $attributes);
        $lock = $attributes[0]->newInstance();
        // Préfixée : le fichier de verrou est dans le dossier temporaire de la machine, que d'autres programmes partagent.
        // Une clé en chaîne, sans expression ni fonction : le verrou est pris avant la résolution des arguments.
        $this->assertSame('scores-game-{id}', $lock->key);
        $this->assertTrue($lock->blocking);
        $this->assertSame([], $lock->methods);
        $this->assertCount(0, (new \ReflectionMethod(RefereeController::class, 'show'))->getAttributes(Lock::class), 'La lecture n\'attend personne.');
    }

    public function testASecondRequestWaitsForTheGameLock(): void
    {
        $id = $this->gameId('Lyon', 'Nantes');
        $version = $this->version($id);
        $this->client->loginUser($this->member('karim@example.com'));
        $this->client->request('GET', '/arbitre/matchs/'.$id);

        // Un autre processus tient le verrou du match pendant 1,5 s, comme une saisie en cours.
        $holder = new Process([\PHP_BINARY, '-r', \sprintf(
            'require "vendor/autoload.php"; $lock = (new Symfony\Component\Lock\LockFactory(new Symfony\Component\Lock\Store\FlockStore()))->createLock("scores-game-%d"); $lock->acquire(true); echo "LOCKED\n"; usleep(1500000); $lock->release();',
            $id,
        )], \dirname(__DIR__, 2), timeout: 30);
        $holder->start();
        $deadline = microtime(true) + 10;
        while (!str_contains($holder->getIncrementalOutput(), 'LOCKED') && microtime(true) < $deadline) {
            usleep(10000);
        }
        $this->assertTrue($holder->isRunning(), 'Le verrou doit être tenu avant la requête.');

        $start = microtime(true);
        $this->client->request('POST', '/arbitre/matchs/'.$id.'/but-domicile', ['version' => (string) $version, '_token' => 'csrf-token']);
        $waited = microtime(true) - $start;
        $holder->wait();

        $this->assertResponseRedirects('/arbitre/matchs/'.$id, 303);
        $this->assertGreaterThan(0.9, $waited, 'La saisie attend la fin de l\'autre.');
        $this->assertSame([3, 1, $version + 1], $this->scoreAndVersion($id));
    }

    public function testTheLockIsReleasedAfterEachRequest(): void
    {
        $id = $this->gameId('Lyon', 'Nantes');
        $this->client->loginUser($this->member('karim@example.com'));
        $this->client->request('GET', '/arbitre/matchs/'.$id);
        $this->client->request('POST', '/arbitre/matchs/'.$id.'/but-domicile', ['version' => (string) $this->version($id), '_token' => 'csrf-token']);

        $holder = new Process([\PHP_BINARY, '-r', \sprintf(
            'require "vendor/autoload.php"; $lock = (new Symfony\Component\Lock\LockFactory(new Symfony\Component\Lock\Store\FlockStore()))->createLock("scores-game-%d"); exit($lock->acquire(false) ? 0 : 1);',
            $id,
        )], \dirname(__DIR__, 2), timeout: 30);
        $holder->run();

        $this->assertSame(0, $holder->getExitCode(), 'Le verrou est libre après la requête.');
    }

    public function testAMercureErrorOtherThanTheDomainOneIsNotHidden(): void
    {
        $id = $this->gameId('Lyon', 'Nantes');
        $this->client->loginUser($this->member('karim@example.com'));
        $this->client->catchExceptions(false);
        // Un autre code a déjà posé le cookie du hub pendant cette requête : le contrôleur ne doit pas l'avaler (seul l'autre domaine,
        // qui n'a pas de remède, est toléré avec un avertissement).
        static::getContainer()->get('event_dispatcher')->addListener(KernelEvents::REQUEST, static function (RequestEvent $event): void {
            $event->getRequest()->attributes->set('_mercure_authorization_cookies', ['' => Cookie::create('mercure_access_token', 'deja-pose')]);
        });

        $this->expectException(MercureRuntimeException::class);
        $this->expectExceptionMessage('You cannot set it two times during the same request.');
        $this->client->request('GET', '/arbitre/matchs/'.$id);
    }

    private function connection(): Connection
    {
        return static::getContainer()->get(Connection::class);
    }

    private function version(int $id): int
    {
        return (int) $this->connection()->fetchOne('SELECT version FROM game WHERE id = ?', [$id]);
    }

    /**
     * @return array{int, int, int} le score à domicile, à l'extérieur, et la version
     */
    private function scoreAndVersion(int $id): array
    {
        $row = $this->connection()->fetchNumeric('SELECT home_score, away_score, version FROM game WHERE id = ?', [$id]);
        $this->assertIsArray($row);

        return [(int) $row[0], (int) $row[1], (int) $row[2]];
    }

    private function entryCount(int $id): int
    {
        return (int) $this->connection()->fetchOne('SELECT count(*) FROM score_entry WHERE game_id = ?', [$id]);
    }
}
