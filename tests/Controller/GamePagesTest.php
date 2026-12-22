<?php

namespace App\Tests\Controller;

use App\Entity\Game;
use App\Tests\Support\GameWebTestCase;
use Symfony\Component\DomCrawler\Crawler;
use Twig\Environment;

class GamePagesTest extends GameWebTestCase
{
    private const string APOSTROPHE_GAME = 'Racing d\'Arras & Artois';

    public function testPublicPagesNeedNoAccount(): void
    {
        $crawler = $this->client->request('GET', '/');

        $this->assertResponseIsSuccessful();
        $this->assertSelectorTextSame('h1', 'Scores en direct');
        $this->assertCount(5, $crawler->filter('main li'));
        $list = $crawler->filter('main')->text();
        foreach (['En cours', 'À venir', 'Terminé', 'Lyon', 'Nantes', 'Marseille', 'Lille', 'Bordeaux', 'Toulouse', 'Rennes', 'Monaco', self::APOSTROPHE_GAME] as $expected) {
            $this->assertStringContainsString($expected, $list, $expected);
        }

        $id = $this->gameId('Lyon', 'Nantes');
        $this->client->request('GET', '/matchs/'.$id);

        $this->assertResponseIsSuccessful();
        $this->assertSelectorTextContains('h1', 'Lyon');
        $this->assertSelectorTextContains('h1', 'Nantes');
        $this->assertSelectorTextContains('#score-'.$id, 'En cours');
        $this->assertSelectorTextContains('#score-'.$id, '2 - 1');
    }

    public function testPublicPagesStartNoSession(): void
    {
        $id = $this->gameId('Lyon', 'Nantes');
        foreach (['/', '/matchs/'.$id, '/matchs/999999', '/connexion'] as $path) {
            $this->client->request('GET', $path);

            // Une session démarrée poserait un cookie : les pages publiques n'en démarrent aucune.
            $this->assertFalse($this->client->getResponse()->headers->has('Set-Cookie'), $path);
        }
    }

    public function testEveryGameLinksToItsPageAndTheListIsInKickoffOrder(): void
    {
        $crawler = $this->client->request('GET', '/');

        $links = $crawler->filter('main li a')->each(static fn (Crawler $link) => $link->attr('href'));
        $this->assertSame(array_values(array_unique($links)), $links);
        $this->assertContains('/matchs/'.$this->gameId('Lyon', 'Nantes'), $links);

        $times = $crawler->filter('main li time')->each(static fn (Crawler $time) => (string) $time->attr('datetime'));
        $sorted = $times;
        sort($sorted);
        $this->assertSame($sorted, $times);
    }

    public function testKickoffIsShownInParisTime(): void
    {
        $id = $this->gameId('Lyon', 'Nantes');

        $crawler = $this->client->request('GET', '/matchs/'.$id);

        // 19 h en UTC en base : 20 h à Paris en janvier.
        $time = $crawler->filter('#score-'.$id.' time');
        $this->assertSame('2027-01-09T20:00:00+01:00', $time->attr('datetime'));
        $this->assertStringContainsString('9 janvier 2027', $time->text());
        $this->assertStringContainsString('20:00', $time->text());
        $this->assertStringNotContainsString('19:00', $time->text());
    }

    public function testTeamNamesAreEscaped(): void
    {
        $id = $this->gameId(self::APOSTROPHE_GAME, 'AS Saint-Étienne');
        $this->entityManager->persist(new Game('<script>alert(1)</script>', '<b>Gras</b> & "guillemets"', new \DateTimeImmutable('2027-01-10 15:00:00 UTC')));
        $this->entityManager->flush();
        $this->entityManager->clear();

        foreach (['/', '/matchs/'.$id] as $path) {
            $this->client->request('GET', $path);
            $html = (string) $this->client->getResponse()->getContent();

            $this->assertStringContainsString('Racing d&#039;Arras &amp; Artois', $html, $path);
            $this->assertStringNotContainsString('Racing d\'Arras &', $html, $path);
        }
        $this->client->request('GET', '/');
        $html = (string) $this->client->getResponse()->getContent();
        $this->assertStringContainsString('&lt;script&gt;alert(1)&lt;/script&gt;', $html);
        $this->assertStringNotContainsString('<script>alert(1)', $html);
        $this->assertStringNotContainsString('<b>Gras</b>', $html);
        $this->assertStringContainsString('&lt;b&gt;Gras&lt;/b&gt; &amp; &quot;guillemets&quot;', $html);
    }

    public function testTheScoreFragmentIsTheSameInBothPagesAndNeedsNoRequestNorUser(): void
    {
        $id = $this->gameId('Lyon', 'Nantes');
        $game = $this->game('Lyon', 'Nantes');

        $onList = $this->client->request('GET', '/')->filter('#score-'.$id)->outerHtml();
        $onPage = $this->client->request('GET', '/matchs/'.$id)->filter('#score-'.$id)->outerHtml();
        // Rendu hors requête, comme le fera le hub : ni app, ni requête, ni utilisateur.
        $alone = static::getContainer()->get(Environment::class)->render('game/_score.html.twig', ['game' => $game]);

        $this->client->loginUser($this->member('karim@example.com'));
        $asMember = $this->client->request('GET', '/matchs/'.$id)->filter('#score-'.$id)->outerHtml();

        $this->assertSame($onList, $onPage);
        $this->assertSame($onList, trim($alone));
        $this->assertSame($onList, $asMember, 'Le même fragment pour un membre connecté.');
        $this->assertStringStartsWith(\sprintf('<div id="score-%d" data-version="%d"', $id, $game->getVersion()), $onList);
    }

    public function testUnknownAndOversizedIdsAre404(): void
    {
        foreach (['/matchs/999999', '/matchs/2147483648', '/matchs/0', '/matchs/-1', '/matchs/abc', '/matchs/99999999999999999999'] as $path) {
            $this->client->request('GET', $path);

            $this->assertResponseStatusCodeSame(404, $path);
        }
        $this->client->request('GET', '/matchs/2147483647');
        $this->assertResponseStatusCodeSame(404);
        $this->assertSelectorTextSame('h1', 'Cette page n\'existe pas.');
        $this->assertSelectorExists('header nav');
    }

    public function testEachPageHasOneH1AndItsOwnTitle(): void
    {
        $id = $this->gameId('Lyon', 'Nantes');
        $titles = [];

        foreach (['/', '/matchs/'.$id, '/connexion', '/matchs/999999'] as $path) {
            $crawler = $this->client->request('GET', $path);

            $this->assertCount(1, $crawler->filter('h1'), $path);
            $this->assertSame('fr', $crawler->filter('html')->attr('lang'), $path);
            $this->assertNotNull($crawler->filter('meta[name="viewport"]')->getNode(0), $path);
            $titles[$path] = $crawler->filter('title')->text();
        }
        $this->assertCount(4, array_unique($titles), 'Un titre par page.');
        $this->assertStringContainsString('Lyon', $titles['/matchs/'.$id]);
    }

    public function testNoThirdPartyResource(): void
    {
        $id = $this->gameId('Lyon', 'Nantes');

        foreach (['/', '/matchs/'.$id, '/connexion', '/matchs/999999'] as $path) {
            $this->client->request('GET', $path);
            $html = (string) $this->client->getResponse()->getContent();

            // Toute URL absolue ou relative au protocole, entre guillemets ou apostrophes, dans un attribut, l'importmap ou le CSS en ligne.
            // Seul l'espace de noms SVG de l'icône « data: » est exclu : c'est un identifiant, pas une requête.
            // L'adresse du hub Mercure (source du direct) est celle de ce site-ci : même hôte que la page.
            $withoutNamespace = str_replace(['http://www.w3.org/2000/svg', 'http://localhost/.well-known/mercure'], '', $html);
            $this->assertDoesNotMatchRegularExpression('~(?:https?:)?//[a-z0-9.-]+\.[a-z]{2,}|https?:|url\(|@import~i', $withoutNamespace, $path);
        }
        // Le polyfill de l'importmap viendrait d'un autre site : il est désactivé.
        $this->client->request('GET', '/');
        $this->assertStringNotContainsString('es-module-shims', (string) $this->client->getResponse()->getContent());
        $css = (string) file_get_contents(\dirname(__DIR__, 2).'/assets/styles/app.css');
        $this->assertDoesNotMatchRegularExpression('/https?:|@import|url\(/i', $css);
    }

    public function testOtherErrorsAreInFrenchAndHideTheDetails(): void
    {
        $this->client->request('DELETE', '/');

        $this->assertResponseStatusCodeSame(405);
        $this->assertSelectorTextSame('h1', 'Une erreur est survenue.');
        $html = (string) $this->client->getResponse()->getContent();
        foreach (['Exception', 'Method Not Allowed', 'Symfony', 'vendor/', 'Stack'] as $detail) {
            $this->assertStringNotContainsString($detail, $html);
        }
        $this->assertStringNotContainsString('<link', $html, 'La page générique est autonome.');
        $this->assertStringNotContainsString('<script', $html);
    }

    public function testTheHomePageFitsASmallScreen(): void
    {
        $crawler = $this->client->request('GET', '/');

        $this->assertStringContainsString('width=device-width', (string) $crawler->filter('meta[name="viewport"]')->attr('content'));
        $css = (string) file_get_contents(\dirname(__DIR__, 2).'/assets/styles/app.css');
        $this->assertStringContainsString(':focus-visible', $css);
        $this->assertDoesNotMatchRegularExpression('/(?<!max-|min-)width:\s*\d+(px|rem)/', $css, 'Aucune largeur fixe.');
    }
}
