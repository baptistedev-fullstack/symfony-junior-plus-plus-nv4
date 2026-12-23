<?php

namespace App\Tests\Controller;

use App\Entity\Game;
use App\Live\Delivery;
use App\Live\GameTopics;
use App\Live\LivePublisher;
use App\Tests\Support\GameWebTestCase;
use App\Tests\Support\HubProbe;
use App\Tests\Support\QueryCounter;
use PHPUnit\Framework\Attributes\DataProvider;
use Symfony\Component\DomCrawler\Crawler;
use Symfony\Component\HttpFoundation\Cookie;

/**
 * Le direct vu du serveur : les trois adresses d'état (les mêmes fragments que le hub), les sujets auxquels chaque page s'abonne,
 * le cookie de l'arbitre, et ce que les pages disent (et ne disent pas) sans JavaScript.
 * Le contrôleur Stimulus « live » ne se teste pas ici : il vit dans un navigateur (suite Panther).
 */
class LiveStateTest extends GameWebTestCase
{
    private const string STREAM = 'text/vnd.turbo-stream.html';

    public function testStateGivesTheSameFragmentsAsTheHub(): void
    {
        $id = $this->gameId('Lyon', 'Nantes');
        $this->client->loginUser($this->member('karim@example.com'));
        $form = $this->client->request('GET', '/arbitre/matchs/'.$id)->filter('#but-domicile-'.$id)->form();
        $this->client->submit($form);
        $this->assertCount(2, HubProbe::$updates);
        [$score, $panel] = HubProbe::$updates;

        // Match : le fragment public, tel que le hub l'a envoyé.
        $this->client->request('GET', '/matchs/'.$id.'/etat');
        $this->assertResponseIsSuccessful();
        $this->assertSame($score->getData(), $this->client->getResponse()->getContent());

        // Arbitre : le score, puis le panneau (avec le journal).
        $this->client->request('GET', '/arbitre/matchs/'.$id.'/etat');
        $this->assertResponseIsSuccessful();
        $this->assertSame($score->getData().$panel->getData(), $this->client->getResponse()->getContent());
        $this->assertStringContainsString('Karim Benali', (string) $this->client->getResponse()->getContent());

        // Liste : un fragment par match, chacun identique à celui que le hub enverrait.
        HubProbe::reset();
        $publisher = static::getContainer()->get(LivePublisher::class);
        $expected = '';
        foreach ($this->entityManager->getRepository(Game::class)->findBy([], ['kickoffAt' => 'ASC', 'id' => 'ASC']) as $game) {
            $this->assertSame(Delivery::Complete, $publisher->publish($game));
            $expected .= HubProbe::$updates[0]->getData();
            HubProbe::reset();
        }
        $this->client->request('GET', '/etat');
        $this->assertResponseIsSuccessful();
        $this->assertSame($expected, $this->client->getResponse()->getContent());
        $this->assertSame(5, substr_count($expected, '<turbo-stream '));
    }

    /**
     * @return iterable<string, array{string}>
     */
    public static function stateUrls(): iterable
    {
        yield 'la liste' => ['/etat'];
        yield 'un match' => ['/matchs/{id}/etat'];
        yield 'la saisie' => ['/arbitre/matchs/{id}/etat'];
    }

    #[DataProvider('stateUrls')]
    public function testStateIsATurboStreamThatNoCacheKeeps(string $url): void
    {
        $this->client->loginUser($this->member('karim@example.com'));

        $this->client->request('GET', str_replace('{id}', (string) $this->gameId('Lyon', 'Nantes'), $url));

        $this->assertResponseIsSuccessful();
        $this->assertResponseHeaderSame('Content-Type', self::STREAM.'; charset=UTF-8');
        $this->assertStringContainsString('no-store', (string) $this->client->getResponse()->headers->get('Cache-Control'));
        $this->assertStringStartsWith('<turbo-stream ', (string) $this->client->getResponse()->getContent());
    }

    public function testPublicStateStartsNoSessionAndSetsNoCookie(): void
    {
        foreach (['/etat', '/matchs/'.$this->gameId('Lyon', 'Nantes').'/etat'] as $path) {
            $this->client->request('GET', $path);

            $this->assertResponseIsSuccessful();
            $this->assertFalse($this->client->getResponse()->headers->has('Set-Cookie'), $path);
        }
    }

    public function testStateOfAnUnknownOrOutOfRangeMatchIs404(): void
    {
        $this->client->loginUser($this->member('karim@example.com'));
        foreach (['/matchs/999999/etat', '/matchs/99999999999/etat', '/arbitre/matchs/999999/etat', '/arbitre/matchs/99999999999/etat', '/matchs/0/etat'] as $path) {
            $this->client->request('GET', $path);

            $this->assertResponseStatusCodeSame(404, $path);
        }
    }

    public function testRefereeStateIsForbiddenToTheOthers(): void
    {
        $id = $this->gameId('Lyon', 'Nantes');

        // Un membre sans le rôle d'arbitre : 403, et rien du panneau.
        $this->client->loginUser($this->member('nina@example.com'));
        $this->client->request('GET', '/arbitre/matchs/'.$id.'/etat');
        $this->assertResponseStatusCodeSame(403);
        $this->assertStringNotContainsString('Karim', (string) $this->client->getResponse()->getContent());

        // Un anonyme (la session de l'arbitre a expiré) : la redirection vers la connexion, jamais un fragment.
        $this->client->restart();
        $this->client->request('GET', '/arbitre/matchs/'.$id.'/etat', server: ['HTTP_X_REQUESTED_WITH' => 'XMLHttpRequest']);
        $this->assertResponseRedirects('/connexion');
        $this->assertStringNotContainsString('turbo-stream', (string) $this->client->getResponse()->getContent());
    }

    public function testAnExpiredStateRequestDoesNotBecomeTheTargetOfTheNextLogin(): void
    {
        $id = $this->gameId('Lyon', 'Nantes');
        // Le contrôleur « live » envoie cet en-tête : sans lui, Symfony retiendrait l'adresse du fragment comme page d'arrivée.
        $this->client->request('GET', '/arbitre/matchs/'.$id.'/etat', server: ['HTTP_X_REQUESTED_WITH' => 'XMLHttpRequest']);
        $this->assertResponseRedirects('/connexion');

        $this->client->request('GET', '/connexion');
        $this->client->submitForm('Se connecter', ['_username' => 'karim@example.com', '_password' => 'motdepasse']);

        $this->assertResponseRedirects('/');
    }

    public function testStateDoesNotConsumeTheFlashMessages(): void
    {
        $id = $this->gameId('Lyon', 'Nantes');
        $this->client->loginUser($this->member('karim@example.com'));
        $form = $this->client->request('GET', '/arbitre/matchs/'.$id)->filter('#but-domicile-'.$id)->form();
        $this->client->submit($form);

        $this->client->request('GET', '/arbitre/matchs/'.$id.'/etat');
        $this->assertResponseIsSuccessful();
        $this->client->request('GET', '/arbitre/matchs/'.$id);

        $this->assertSelectorTextContains('.flash-success', 'Enregistré');
    }

    public function testTheListStateNeedsAFixedNumberOfQueries(): void
    {
        QueryCounter::reset();
        $this->client->request('GET', '/etat');
        $this->assertResponseIsSuccessful();
        $withFiveGames = QueryCounter::$queries;
        $this->assertSame(5, substr_count((string) $this->client->getResponse()->getContent(), '<turbo-stream '));

        for ($i = 1; $i <= 7; ++$i) {
            $this->entityManager->persist(new Game('Équipe A'.$i, 'Équipe B'.$i, new \DateTimeImmutable('2027-02-0'.$i.' 15:00:00 UTC')));
        }
        $this->entityManager->flush();
        $this->entityManager->clear();
        QueryCounter::reset();
        $this->client->request('GET', '/etat');

        $this->assertSame(12, substr_count((string) $this->client->getResponse()->getContent(), '<turbo-stream '));
        $this->assertCount(1, $withFiveGames, implode("\n", $withFiveGames));
        $this->assertCount(\count($withFiveGames), QueryCounter::$queries, implode("\n", QueryCounter::$queries));
    }

    public function testPublicPagesSubscribeToPublicTopicsOnlyAndSetNoCookie(): void
    {
        $id = $this->gameId('Lyon', 'Nantes');
        $pages = [
            '/' => [GameTopics::ALL],
            '/matchs/'.$id => [GameTopics::game($id)],
        ];

        foreach ($pages as $path => $topics) {
            $crawler = $this->client->request('GET', $path);

            $this->assertResponseIsSuccessful();
            $source = $crawler->filter('turbo-mercure-stream-source');
            $this->assertCount(1, $source, $path);
            $this->assertNull($source->attr('private'), $path);
            $this->assertSame($topics, $this->topicsOf($source), $path);
            $this->assertStringNotContainsString('arbitrage', (string) $this->client->getResponse()->getContent(), $path);
            $this->assertFalse($this->client->getResponse()->headers->has('Set-Cookie'), 'Aucun cookie, aucune session : '.$path);
        }
    }

    public function testRefereeCookieIsHttpOnlyAndLimitedToTheGameAndAllRefereeingChannels(): void
    {
        $id = $this->gameId('Lyon', 'Nantes');
        $this->client->loginUser($this->member('karim@example.com'));

        $crawler = $this->client->request('GET', '/arbitre/matchs/'.$id);

        $source = $crawler->filter('turbo-mercure-stream-source');
        $this->assertCount(1, $source);
        $this->assertNotNull($source->attr('private'));
        // La page n'écoute que ses deux sujets.
        $this->assertSame([GameTopics::game($id), GameTopics::refereeing($id)], $this->topicsOf($source));

        $cookie = $this->mercureCookie();
        $this->assertTrue($cookie->isHttpOnly());
        $this->assertSame('/.well-known/mercure', $cookie->getPath());
        $this->assertSame(Cookie::SAMESITE_STRICT, $cookie->getSameSite());
        // La durée vient de config/services.yaml (app.mercure.cookie_lifetime) : une heure.
        $lifetime = $cookie->getExpiresTime() - (new \DateTimeImmutable())->getTimestamp();
        $this->assertEqualsWithDelta(3600, $lifetime, 30);

        // Le jeton : le score de CE match, son canal d'arbitrage, et UN motif pour le canal d'arbitrage de n'importe quel match
        // (le cookie est unique par navigateur : deux onglets, ou un retour arrière vers un autre match, ne doivent pas se priver du panneau).
        // Rien d'autre, aucun droit de publier.
        $claims = $this->claimsOf($cookie);
        $grants = $claims['authorization_details'];
        $this->assertCount(1, $grants);
        $this->assertSame(['subscribe'], $grants[0]['actions']);
        $this->assertEqualsCanonicalizing([
            ['match' => GameTopics::game($id)],
            ['match' => GameTopics::refereeing($id)],
            ['match' => GameTopics::REFEREEING_PATTERN, 'match_type' => 'urlpattern'],
        ], $grants[0]['topics']);
        $this->assertSame('https://scores.example/matchs/:id/arbitrage', GameTopics::REFEREEING_PATTERN);
        $this->assertEqualsWithDelta(3600, $claims['exp'] - (new \DateTimeImmutable())->getTimestamp(), 30);
    }

    public function testTheCookieSizeDoesNotDependOnTheNumberOfGames(): void
    {
        $id = $this->gameId('Lyon', 'Nantes');
        $this->client->loginUser($this->member('karim@example.com'));
        $this->client->request('GET', '/arbitre/matchs/'.$id);
        $before = \strlen($this->mercureCookie()->getValue() ?? '');

        // Un navigateur refuse un cookie de plus de 4 096 octets, sans rien dire : ici, soixante matchs de plus.
        for ($i = 0; $i < 60; ++$i) {
            $this->entityManager->persist(new Game('Équipe '.$i, 'Rivale '.$i, new \DateTimeImmutable('+'.($i + 1).' days')));
        }
        $this->entityManager->flush();
        $this->client->request('GET', '/arbitre/matchs/'.$id);
        $after = \strlen($this->mercureCookie()->getValue() ?? '');

        $this->assertLessThan(1500, $after);
        $this->assertEqualsWithDelta($before, $after, 10);
    }

    public function testLoggingOutClearsTheMercureCookie(): void
    {
        $id = $this->gameId('Lyon', 'Nantes');
        $this->client->loginUser($this->member('karim@example.com'));
        $this->client->request('GET', '/arbitre/matchs/'.$id);
        $this->assertNotSame('', $this->mercureCookie()->getValue());

        $this->client->submitForm('Se déconnecter');

        $cookies = array_filter($this->client->getResponse()->headers->getCookies(), static fn (Cookie $cookie) => 'mercure_access_token' === $cookie->getName());
        $this->assertCount(1, $cookies, 'La déconnexion répond avec le cookie Mercure.');
        $cookie = array_values($cookies)[0];
        $this->assertTrue($cookie->isCleared());
        $this->assertSame('/.well-known/mercure', $cookie->getPath());
    }

    private function mercureCookie(): Cookie
    {
        $cookies = array_filter($this->client->getResponse()->headers->getCookies(), static fn (Cookie $cookie) => 'mercure_access_token' === $cookie->getName());
        $this->assertCount(1, $cookies);

        return array_values($cookies)[0];
    }

    /**
     * @return array<string, mixed>
     */
    private function claimsOf(Cookie $cookie): array
    {
        return json_decode((string) base64_decode(strtr(explode('.', (string) $cookie->getValue())[1], '-_', '+/')), true, flags: \JSON_THROW_ON_ERROR);
    }

    public function testTheRefereePageIsNeverKeptByTurbo(): void
    {
        $id = $this->gameId('Lyon', 'Nantes');
        $this->client->loginUser($this->member('karim@example.com'));

        // Une copie gardée serait montrée au retour arrière avec le cookie d'alors, qui peut être proche de l'expiration.
        $crawler = $this->client->request('GET', '/arbitre/matchs/'.$id);
        $this->assertSame('no-cache', $crawler->filter('meta[name="turbo-cache-control"]')->attr('content'));

        $crawler = $this->client->request('GET', '/matchs/'.$id);
        $this->assertCount(0, $crawler->filter('meta[name="turbo-cache-control"]'), 'Les pages publiques restent gardées : le retour arrière y est instantané.');
    }

    public function testTheRefereePageOnAnotherHostThanTheHubWorksWithoutLive(): void
    {
        $id = $this->gameId('Lyon', 'Nantes');
        $this->client->loginUser($this->member('karim@example.com'));

        // Le hub est sur « localhost » (MERCURE_PUBLIC_URL) : le cookie de l'arbitre ne peut pas être posé pour cet hôte-ci.
        $crawler = $this->client->request('GET', '/arbitre/matchs/'.$id, server: ['HTTP_HOST' => '127.0.0.1']);

        $this->assertResponseIsSuccessful();
        $this->assertStringContainsString('2 - 1', $crawler->filter('#score-'.$id)->text());
        $this->assertCount(1, $crawler->filter('#panel-'.$id));
        $this->assertCount(1, $crawler->filter('#but-domicile-'.$id), 'La saisie marche sans le direct.');
        $this->assertCount(0, $crawler->filter('turbo-mercure-stream-source'));
        $names = array_map(static fn (Cookie $cookie) => $cookie->getName(), $this->client->getResponse()->headers->getCookies());
        $this->assertNotContains('mercure_access_token', $names);
        // Le contrôleur est là : c'est lui qui dit que le direct est indisponible (sans source, sans minuterie).
        $this->assertCount(1, $crawler->filter('[data-controller="live"]'));
    }

    public function testNoOtherPagePutsTheRefereeCookie(): void
    {
        $id = $this->gameId('Lyon', 'Nantes');
        $this->client->loginUser($this->member('karim@example.com'));

        foreach (['/', '/matchs/'.$id, '/etat', '/matchs/'.$id.'/etat', '/arbitre/matchs/'.$id.'/etat'] as $path) {
            $this->client->request('GET', $path);

            $names = array_map(static fn (Cookie $cookie) => $cookie->getName(), $this->client->getResponse()->headers->getCookies());
            $this->assertNotContains('mercure_access_token', $names, $path);
        }
    }

    public function testTheRenewalComesBeforeTheCookieExpires(): void
    {
        $id = $this->gameId('Lyon', 'Nantes');
        $container = static::getContainer();
        $lifetime = $container->getParameter('app.mercure.cookie_lifetime');
        $renewAfter = $container->getParameter('app.live.renew_after');
        $this->assertSame(3600, $lifetime);
        $this->assertSame(3000, $renewAfter);
        // Une marge de dix minutes : le temps d'attendre la fin d'une saisie, sans que le jeton expire.
        $this->assertLessThanOrEqual($lifetime - 600, $renewAfter);
        // Plafond de l'attente d'une saisie en cours : entre le renouvellement et l'expiration.
        $renewLimit = $container->getParameter('app.live.renew_limit');
        $this->assertSame(3300, $renewLimit);
        $this->assertGreaterThan($renewAfter, $renewLimit);
        $this->assertLessThan($lifetime, $renewLimit);

        $this->client->loginUser($this->member('karim@example.com'));
        $crawler = $this->client->request('GET', '/arbitre/matchs/'.$id);

        $root = $crawler->filter('[data-controller="live"]');
        $this->assertSame((string) ($renewAfter * 1000), $root->attr('data-live-renew-after-value'), 'En millisecondes, lu du même réglage.');
        $this->assertLessThan($lifetime * 1000, (int) $root->attr('data-live-renew-after-value'));
        $this->assertSame((string) ($renewLimit * 1000), $root->attr('data-live-renew-limit-value'));
    }

    public function testEachPageGivesItsStateAddressAndTheValuesOfTheController(): void
    {
        $id = $this->gameId('Lyon', 'Nantes');
        $this->client->loginUser($this->member('karim@example.com'));
        $pages = [
            '/' => ['/etat', '0', '0'],
            '/matchs/'.$id => ['/matchs/'.$id.'/etat', '0', '0'],
            '/arbitre/matchs/'.$id => ['/arbitre/matchs/'.$id.'/etat', '3000000', '3300000'],
        ];

        foreach ($pages as $path => [$state, $renew, $limit]) {
            $crawler = $this->client->request('GET', $path);

            $root = $crawler->filter('[data-controller="live"]');
            $this->assertCount(1, $root, $path);
            $this->assertSame($state, $root->attr('data-live-state-url-value'), $path);
            $this->assertSame('30000', $root->attr('data-live-give-up-after-value'), $path);
            // « Connexion perdue » n'est écrit qu'après 5 s : le hub ferme chaque flux au bout d'environ neuf minutes, le navigateur revient en 3 s.
            $this->assertSame('5000', $root->attr('data-live-lost-after-value'), $path);
            // Seule la page de l'arbitre peut voir sa session expirer : elle seule sait où demander l'état public du match.
            $public = str_starts_with($path, '/arbitre') ? '/matchs/'.$id.'/etat' : null;
            $this->assertSame($public, $root->attr('data-live-public-state-url-value'), $path);
            $this->assertSame($renew, $root->attr('data-live-renew-after-value'), $path);
            $this->assertSame($limit, $root->attr('data-live-renew-limit-value'), $path);
            // Le filet : une demande d'état par minute, même quand rien ne dit que le flux a manqué quelque chose.
            $this->assertSame('60000', $root->attr('data-live-resync-every-value'), $path);
            $this->assertCount(1, $root->filter('turbo-mercure-stream-source'), 'La source est dans la racine du contrôleur : '.$path);
        }
        $this->assertSame('/connexion', $crawler->filter('[data-controller="live"]')->attr('data-live-login-url-value'));
    }

    public function testPagesAreReadableWithoutJavascript(): void
    {
        $id = $this->gameId('Lyon', 'Nantes');
        $this->client->loginUser($this->member('karim@example.com'));

        foreach (['/', '/matchs/'.$id, '/arbitre/matchs/'.$id] as $path) {
            $crawler = $this->client->request('GET', $path);
            $html = (string) $this->client->getResponse()->getContent();

            $this->assertResponseIsSuccessful();
            // Le score est là, et rien ne prétend que la page est en direct : ce texte est écrit par JavaScript.
            $this->assertStringContainsString('2 - 1', $crawler->filter('main')->text(), $path);
            foreach (['En direct', 'Connexion en cours', 'Connexion perdue', 'Direct interrompu', 'Recharger la page', 'Votre session a expiré'] as $text) {
                $this->assertStringNotContainsString($text, $html, $path.' : '.$text);
            }
            $this->assertStringNotContainsString('data-live-state=', $html, $path);
            $this->assertSame('', trim($crawler->filter('[data-live-target="status"]')->text()), $path);
            $this->assertSame('', trim($crawler->filter('[data-live-target="session"]')->text()), $path);
        }
        // L'arbitre peut saisir sans JavaScript.
        $this->assertCount(1, $crawler->filter('#but-domicile-'.$id));
    }

    public function testOnlyTheMatchPageHasAnAnnouncedScoreZoneOutsideTheReplacedElement(): void
    {
        $id = $this->gameId('Lyon', 'Nantes');
        $this->client->loginUser($this->member('karim@example.com'));

        $crawler = $this->client->request('GET', '/matchs/'.$id);
        $zone = $crawler->filter('[aria-live]');
        $this->assertCount(1, $zone);
        $this->assertSame('polite', $zone->attr('aria-live'));
        // Seul le texte qui change est annoncé (le score, l'état), pas la date du match à chaque but.
        $this->assertSame('false', $zone->attr('aria-atomic'));
        // La zone entoure l'élément que le flux remplace : elle n'est pas remplacée elle-même, sinon rien ne serait annoncé.
        $this->assertCount(1, $zone->filter('#score-'.$id));
        $this->assertNull($zone->attr('id'));
        $this->assertSame(1, $zone->filter('[data-version]')->count());

        foreach (['/', '/arbitre/matchs/'.$id] as $path) {
            $crawler = $this->client->request('GET', $path);

            $this->assertCount(0, $crawler->filter('[aria-live]'), $path);
        }
    }

    /**
     * Les sujets de la source du direct, dans l'ordre de l'adresse du hub (paramètres « match »).
     *
     * @return list<string>
     */
    private function topicsOf(Crawler $source): array
    {
        $query = (string) parse_url((string) $source->attr('src'), \PHP_URL_QUERY);
        preg_match_all('/(?:^|&)match=([^&]*)/', $query, $found);

        return array_map(urldecode(...), $found[1]);
    }
}
