<?php

namespace App\Tests\E2E;

use App\DataFixtures\AppFixtures;
use Symfony\Component\Panther\Client;

/**
 * La page de l'arbitre : le journal privé, la saisie, et le jeton Mercure qui doit rester valable.
 */
final class RefereeLiveTest extends E2ETestCase
{
    public function testTheOtherRefereeSeesTheJournalAndKeepsFocus(): void
    {
        $id = $this->gameId('Lyon', 'Nantes');
        $karim = $this->referee('karim@example.com');
        $lea = $this->referee('lea@example.com');

        $this->visit($lea, "/arbitre/matchs/$id");
        $this->markPage($lea);
        $this->waitForLive($lea);
        $entries = $this->journalEntries($lea, $id);
        // Léa a le doigt sur un bouton quand le panneau change.
        $lea->executeScript('document.querySelector("#but-exterieur-"+arguments[0]+" button").focus()', [$id]);

        $this->press($karim, $id, 'but-domicile');

        $this->waitFor(fn (): bool => $this->journalEntries($lea, $id) === $entries + 1, 'une ligne de plus dans le journal de Léa');
        $this->assertSame("but-exterieur-$id", $lea->executeScript('return document.activeElement.closest("form")?.id'), 'Léa a perdu le focus.');
        $this->assertTrue($this->neverReloaded($lea));
    }

    public function testASpectatorNeverReceivesTheJournal(): void
    {
        $id = $this->gameId('Lyon', 'Nantes');
        $spectator = $this->spectator();
        $karim = $this->referee('karim@example.com');
        $lea = $this->referee('lea@example.com');

        $this->visit($spectator, "/matchs/$id");
        $this->waitForLive($spectator);
        // Le visiteur demande le score ET le canal privé du match. Le hub ne lui envoie que le score : le canal privé exige le cookie d'un arbitre.
        $spectator->executeScript(<<<'JS'
            window.received = [];
            const topics = ['', '/arbitrage'].map((suffix) => 'match=' + encodeURIComponent('https://scores.example/matchs/' + arguments[0] + suffix));
            window.privateStream = new EventSource('/.well-known/mercure?' + topics.join('&'));
            window.privateStream.onmessage = (event) => window.received.push(event.data);
            JS, [$id]);
        $this->waitFor(fn (): bool => 1 === $spectator->executeScript('return window.privateStream.readyState'), 'le visiteur connecté au hub');
        $entries = $this->journalEntries($this->openRefereePage($lea, $id), $id);

        $this->press($karim, $id, 'but-domicile');

        // Les deux messages sont publiés : le score pour tout le monde, le panneau pour les arbitres (Léa le reçoit : le journal change).
        $this->waitFor(fn (): bool => '3 - 1' === $this->score($spectator, $id), 'le score 3 - 1 chez le visiteur');
        $this->waitFor(fn (): bool => $this->journalEntries($lea, $id) === $entries + 1, 'le journal chez Léa');
        $this->waitFor(fn (): bool => 1 <= $spectator->executeScript('return window.received.length'), 'un message reçu par le flux demandé par le visiteur');
        $received = $spectator->executeScript('return window.received.join("")');
        $this->assertStringContainsString('score-value', (string) $received);
        $this->assertStringNotContainsString('panel-', (string) $received, 'Le visiteur a reçu le panneau des arbitres.');
        $this->assertStringNotContainsString('Karim', (string) $received);
        $this->assertStringNotContainsString('Karim', (string) $spectator->executeScript('return document.body.innerText'));
        $this->assertNull($this->cookie($spectator, 'mercure_access_token'), 'Le visiteur a reçu le cookie des arbitres.');
    }

    public function testTwoRefereesClickingTogetherCountOneGoal(): void
    {
        $id = $this->gameId('Lyon', 'Nantes');
        $karim = $this->referee('karim@example.com');
        $lea = $this->referee('lea@example.com');

        // Léa ne reçoit pas le direct : son écran reste à 2 - 1, comme celui d'un arbitre qui clique à l'instant où l'autre a saisi.
        $this->block($lea, '*/.well-known/mercure*');
        $this->visit($lea, "/arbitre/matchs/$id");
        $this->assertSame('2 - 1', $this->score($lea, $id));

        $this->press($karim, $id, 'but-domicile');
        $this->click($lea, "#but-domicile-$id button");

        $this->waitFor(fn (): bool => str_contains((string) $lea->executeScript('return document.querySelector(".flash-error")?.textContent ?? ""'), 'Le score a changé entre-temps : il est maintenant de 3 - 1'), 'le refus, avec le score actuel');
        $this->assertSame('3 - 1', $this->serverScore($id), 'Deux buts ont été comptés.');
        $this->assertSame('3 - 1', $this->score($lea, $id));
    }

    public function testThePageRenewsItsTokenBeforeItExpires(): void
    {
        $id = $this->gameId('Lyon', 'Nantes');
        $karim = $this->referee('karim@example.com');
        $lea = $this->referee('lea@example.com');

        $this->visit($karim, "/arbitre/matchs/$id");
        $before = $this->cookie($karim, 'mercure_access_token');
        $this->assertNotNull($before);
        // Le jeton dure une heure et la page se renouvelle après 50 minutes : ici, après 3 secondes.
        $this->markPage($karim);
        $this->shorten($karim, ['renew-after' => 3000]);
        $this->waitForLive($karim);

        $this->waitFor(fn (): bool => !$this->isMarked($karim), 'la page de Karim remplacée par une page neuve');
        $this->waitForLive($karim);
        $after = $this->cookie($karim, 'mercure_access_token');
        $this->assertNotNull($after);
        $this->assertGreaterThan($before['expires'], $after['expires'], 'Le cookie n\'a pas été renouvelé.');

        // Avec le nouveau jeton, le journal arrive toujours.
        $entries = $this->journalEntries($karim, $id);
        $this->press($lea, $id, 'but-domicile');
        $this->waitFor(fn (): bool => $this->journalEntries($karim, $id) === $entries + 1, 'le journal chez Karim, après le renouvellement');
    }

    public function testTwoTabsOnTwoGamesEachReceiveTheirPanelAfterAReconnection(): void
    {
        $first = $this->gameId('Lyon', 'Nantes');
        $second = $this->gameId('Racing d\'Arras & Artois', 'AS Saint-Étienne');
        $karim = $this->referee('karim@example.com');
        $lea = $this->referee('lea@example.com');

        // Un seul navigateur, deux onglets : le cookie Mercure est unique, le second onglet remplace celui du premier.
        $this->visit($karim, "/arbitre/matchs/$first");
        $tabOne = $karim->getWebDriver()->getWindowHandle();
        $tabTwo = $this->openTab($karim, "/arbitre/matchs/$second");

        // Chaque onglet perd son flux puis le retrouve. Les rattrapages sont refusés : seul le flux peut apporter ce qui change.
        foreach ([$tabOne, $tabTwo] as $tab) {
            $this->useTab($karim, $tab);
            $this->block($karim, '*/etat');
            $this->cutNetwork($karim);
        }
        foreach ([$tabOne, $tabTwo] as $tab) {
            $this->useTab($karim, $tab);
            $this->restoreNetwork($karim);
            $this->waitFor(fn (): bool => $this->streamIsOpen($karim), 'le flux de l\'onglet rouvert');
        }

        $entriesOne = $this->journalEntries($this->inTab($karim, $tabOne), $first);
        $entriesTwo = $this->journalEntries($this->inTab($karim, $tabTwo), $second);
        $this->press($lea, $first, 'but-domicile');
        $this->press($lea, $second, 'but-domicile');

        $this->waitFor(fn (): bool => $this->journalEntries($this->inTab($karim, $tabOne), $first) === $entriesOne + 1, 'le journal du premier match dans le premier onglet');
        $this->waitFor(fn (): bool => $this->journalEntries($this->inTab($karim, $tabTwo), $second) === $entriesTwo + 1, 'le journal du second match dans le second onglet');
    }

    public function testTheDeadlinePassedWhileTheServerWasStoppedKeepsThePageThenRenewsIt(): void
    {
        $id = $this->gameId('Lyon', 'Nantes');
        $karim = $this->referee('karim@example.com');

        $this->visit($karim, "/arbitre/matchs/$id");
        $before = $this->cookie($karim, 'mercure_access_token');
        $this->assertNotNull($before);
        $this->markPage($karim);
        $deadline = microtime(true) + 4;
        $this->shorten($karim, ['renew-after' => 4000, 'lost-after' => 1000]);
        $this->waitForLive($karim);

        // Le serveur s'arrête avant l'échéance, et reste arrêté après.
        $this->stopService('app');
        $this->waitFor(fn (): bool => microtime(true) > $deadline + 2 && 'lost' === $this->liveState($karim), 'l\'échéance passée, serveur arrêté, la page toujours là');
        $this->assertTrue($this->isMarked($karim), 'La page a été remplacée par une page d\'erreur.');
        $this->assertSame(1, $karim->getCrawler()->filter("#panel-$id")->count(), 'Le panneau de saisie a disparu.');

        $this->startService('app');

        $this->waitFor(fn (): bool => !$this->isMarked($karim), 'la page remplacée par une page neuve, serveur revenu');
        $this->waitForLive($karim);
        $this->assertGreaterThan($before['expires'], $this->cookie($karim, 'mercure_access_token')['expires'] ?? 0, 'Le cookie n\'a pas été renouvelé.');
    }

    public function testARenewalWaitingForTheFocusIsNotLostWhenTheSessionComesBack(): void
    {
        $id = $this->gameId('Lyon', 'Nantes');
        $karim = $this->referee('karim@example.com');

        $this->visit($karim, "/arbitre/matchs/$id");
        $tabOne = $karim->getWebDriver()->getWindowHandle();
        $this->waitForLive($karim);
        $this->markPage($karim);

        // La session expire : au rattrapage suivant (une reconnexion du flux), la page le dit.
        $karim->getWebDriver()->manage()->deleteCookieNamed('PHPSESSID');
        $this->cutNetwork($karim);
        $this->restoreNetwork($karim);
        $this->waitFor(fn (): bool => 'expired' === $this->liveSession($karim), 'le message « session expirée »');

        // Karim a un bouton sous le doigt (le focus reste sur la page quand il la quitte), puis se reconnecte dans un autre onglet du
        // même navigateur. En revenant, la page redevient visible : le rattrapage constate le retour de la session.
        $karim->executeScript('document.querySelector("#but-domicile-"+arguments[0]+" button").focus()', [$id]);
        $this->openTab($karim, '/connexion');
        $this->waitFor(fn (): bool => str_ends_with($karim->getCurrentURL(), '/connexion') && $karim->refreshCrawler()->filter('form')->count() > 0, 'la page de connexion du second onglet');
        $karim->submitForm('Se connecter', ['_username' => 'karim@example.com', '_password' => AppFixtures::PASSWORD]);
        $this->waitFor(fn (): bool => '/connexion' !== parse_url($karim->getCurrentURL(), \PHP_URL_PATH), 'la reconnexion dans le second onglet');
        $karim->getWebDriver()->close();
        $this->useTab($karim, $tabOne);
        // La session est revenue (un rattrapage de plus pour être sûr de le voir) : la page se renouvelle dès que le doigt se lève, pas
        // dans cinquante minutes.
        $this->cutNetwork($karim);
        $this->restoreNetwork($karim);
        $this->waitFor(fn (): bool => '' === $this->liveSession($karim), 'le message « session expirée » retiré');
        $this->assertTrue($this->isMarked($karim), 'La page a été remplacée pendant une saisie.');
        $this->assertSame("but-domicile-$id", $karim->executeScript('return document.activeElement.closest("form")?.id'), 'Le focus a été perdu.');

        $karim->executeScript('document.activeElement.blur()');
        $this->waitFor(fn (): bool => !$this->isMarked($karim), 'la page renouvelée après la saisie');
    }

    public function testASessionThatComesBackIsNotForgottenWhenTwoCatchUpsOverlap(): void
    {
        $id = $this->gameId('Lyon', 'Nantes');
        $karim = $this->referee('karim@example.com');

        $this->visit($karim, "/arbitre/matchs/$id");
        $this->waitForLive($karim);
        $this->markPage($karim);

        // La session expire, la page le dit ; puis elle revient (le même cookie), et un but a été manqué entre-temps.
        $cookies = $karim->getWebDriver()->manage();
        $session = $cookies->getCookieNamed('PHPSESSID');
        $this->assertNotNull($session);
        $cookies->deleteCookieNamed('PHPSESSID');
        $karim->executeScript('document.dispatchEvent(new Event("visibilitychange"))');
        $this->waitFor(fn (): bool => 'expired' === $this->liveSession($karim), 'le message « session expirée »');
        $this->silentGoal($id);
        $cookies->addCookie(['name' => 'PHPSESSID', 'value' => $session->getValue(), 'path' => '/']);

        // Le premier rattrapage constate le retour de la session. Pendant qu'il attend le rendu du but (ralenti), un second part, comme
        // quand l'onglet est caché puis montré : le premier n'a alors plus rien à dire, et le second ne doit rien oublier.
        $karim->executeScript(<<<'JS'
            const showAgain = () => document.dispatchEvent(new Event('visibilitychange'));
            window.overlaps = 0;
            document.addEventListener('turbo:before-stream-render', (event) => {
                const render = event.detail.render;
                event.detail.render = async (stream) => {
                    if (1 === ++window.overlaps) {
                        showAgain();
                        await new Promise((resolve) => setTimeout(resolve, 1000));
                    }
                    await render(stream);
                };
            });
            showAgain();
            JS);

        $this->waitFor(fn (): bool => !$this->isMarked($karim), 'la page renouvelée, la session étant revenue');
        $this->assertGreaterThan(0, $karim->executeScript('return window.overlaps'), 'Aucun rendu ralenti : les rattrapages ne se sont pas croisés.');
        $this->waitForLive($karim);
        $this->assertSame('', $this->liveSession($karim));
        $this->assertSame('3 - 1', $this->score($karim, $id));
    }

    private function liveSession(Client $client): string
    {
        return (string) $client->executeScript("return document.querySelector('[data-controller=live]')?.dataset.liveSession ?? ''");
    }

    private function openRefereePage(Client $referee, int $gameId): Client
    {
        $this->visit($referee, "/arbitre/matchs/$gameId");
        $this->waitForLive($referee);

        return $referee;
    }

    private function inTab(Client $client, string $tab): Client
    {
        $this->useTab($client, $tab);

        return $client;
    }
}
