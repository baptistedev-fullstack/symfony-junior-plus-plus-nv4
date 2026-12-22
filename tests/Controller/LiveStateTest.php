<?php

namespace App\Tests\Controller;

use App\Entity\Game;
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
            $this->assertTrue($publisher->publish($game));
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

    public function testRefereeCookieIsHttpOnlyAndLimitedToItsTopics(): void
    {
        $id = $this->gameId('Lyon', 'Nantes');
        $other = $this->gameId('Marseille', 'Lille');
        $this->client->loginUser($this->member('karim@example.com'));

        $crawler = $this->client->request('GET', '/arbitre/matchs/'.$id);

        $source = $crawler->filter('turbo-mercure-stream-source');
        $this->assertCount(1, $source);
        $this->assertNotNull($source->attr('private'));
        $this->assertSame([GameTopics::game($id), GameTopics::refereeing($id)], $this->topicsOf($source));

        $cookies = array_filter($this->client->getResponse()->headers->getCookies(), static fn (Cookie $cookie) => 'mercure_access_token' === $cookie->getName());
        $this->assertCount(1, $cookies);
        $cookie = array_values($cookies)[0];
        $this->assertTrue($cookie->isHttpOnly());
        $this->assertSame('/.well-known/mercure', $cookie->getPath());
        $this->assertSame(Cookie::SAMESITE_STRICT, $cookie->getSameSite());
        // La durée vient de config/services.yaml (app.mercure.cookie_lifetime) : une heure.
        $lifetime = $cookie->getExpiresTime() - (new \DateTimeImmutable())->getTimestamp();
        $this->assertEqualsWithDelta(3600, $lifetime, 30);

        // Le jeton : s'abonner à ces deux sujets, et à aucun autre ; aucun droit de publier.
        $claims = json_decode((string) base64_decode(strtr(explode('.', (string) $cookie->getValue())[1], '-_', '+/')), true, flags: \JSON_THROW_ON_ERROR);
        $grants = $claims['authorization_details'];
        $this->assertCount(1, $grants);
        $this->assertSame(['subscribe'], $grants[0]['actions']);
        $this->assertEqualsCanonicalizing([['match' => GameTopics::game($id)], ['match' => GameTopics::refereeing($id)]], $grants[0]['topics']);
        $this->assertStringNotContainsString((string) $other, json_encode($claims, \JSON_THROW_ON_ERROR));
        $this->assertEqualsWithDelta(3600, $claims['exp'] - (new \DateTimeImmutable())->getTimestamp(), 30);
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

        $this->client->loginUser($this->member('karim@example.com'));
        $crawler = $this->client->request('GET', '/arbitre/matchs/'.$id);

        $root = $crawler->filter('[data-controller="live"]');
        $this->assertSame((string) ($renewAfter * 1000), $root->attr('data-live-renew-after-value'), 'En millisecondes, lu du même réglage.');
        $this->assertLessThan($lifetime * 1000, (int) $root->attr('data-live-renew-after-value'));
    }

    public function testEachPageGivesItsStateAddressAndTheValuesOfTheController(): void
    {
        $id = $this->gameId('Lyon', 'Nantes');
        $this->client->loginUser($this->member('karim@example.com'));
        $pages = [
            '/' => ['/etat', '0'],
            '/matchs/'.$id => ['/matchs/'.$id.'/etat', '0'],
            '/arbitre/matchs/'.$id => ['/arbitre/matchs/'.$id.'/etat', '3000000'],
        ];

        foreach ($pages as $path => [$state, $renew]) {
            $crawler = $this->client->request('GET', $path);

            $root = $crawler->filter('[data-controller="live"]');
            $this->assertCount(1, $root, $path);
            $this->assertSame($state, $root->attr('data-live-state-url-value'), $path);
            $this->assertSame('30000', $root->attr('data-live-give-up-after-value'), $path);
            $this->assertSame($renew, $root->attr('data-live-renew-after-value'), $path);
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
