<?php

namespace App\Tests\E2E;

use Symfony\Component\Panther\Client;

/**
 * Le direct après une coupure : la page rattrape ce qu'elle a manqué, et n'écrit « En direct » qu'avec le bon score.
 *
 * Les délais du contrôleur sont raccourcis dans la page (shorten()), pour que chaque test dure quelques secondes.
 */
final class ReconnectionTest extends E2ETestCase
{
    public function testAGoalMissedWhileLoadingIsCaughtUp(): void
    {
        $id = $this->gameId('Lyon', 'Nantes');
        $spectator = $this->spectator();

        // Le flux du hub est refusé pendant le chargement : la page s'affiche avec 2 - 1, sans direct.
        $this->block($spectator, '*/.well-known/mercure*');
        $this->visit($spectator, "/matchs/$id");
        $this->markPage($spectator);
        $this->assertSame('2 - 1', $this->score($spectator, $id));

        // Un but est écrit sans être publié, puis la connexion s'établit.
        $this->silentGoal($id);
        $this->block($spectator);
        $this->reopenStream($spectator);

        $this->waitForLive($spectator);
        $this->assertSame('3 - 1', $this->score($spectator, $id));
        $this->assertTrue($this->neverReloaded($spectator));
    }

    public function testAGoalScoredDuringACutIsCaughtUp(): void
    {
        $id = $this->gameId('Lyon', 'Nantes');
        $spectator = $this->spectator();
        $referee = $this->referee('karim@example.com');

        $this->visit($spectator, "/matchs/$id");
        $this->markPage($spectator);
        $this->shorten($spectator, ['lost-after' => 1000]);
        $this->waitForLive($spectator);

        $this->cutNetwork($spectator);
        $this->waitFor(fn (): bool => 'lost' === $this->liveState($spectator), 'l\'état « Connexion perdue » pendant la coupure');
        $this->press($referee, $id, 'but-domicile');
        $this->assertSame('2 - 1', $this->score($spectator, $id), 'Le but est arrivé malgré la coupure.');

        $this->restoreNetwork($spectator);

        $this->waitForLive($spectator);
        $this->assertSame('3 - 1', $this->score($spectator, $id), 'La page dit « En direct » avec un ancien score.');
        $this->assertTrue($this->neverReloaded($spectator));
    }

    public function testTheServerRestartIsShownThenRepaired(): void
    {
        $id = $this->gameId('Lyon', 'Nantes');
        $spectator = $this->spectator();

        $this->visit($spectator, "/matchs/$id");
        $this->markPage($spectator);
        $this->shorten($spectator, ['lost-after' => 1000]);
        $this->waitForLive($spectator);

        $this->stopService('app');
        $this->waitFor(fn (): bool => 'lost' === $this->liveState($spectator), 'l\'état « Connexion perdue » serveur arrêté');
        $this->assertSame('Connexion perdue, reprise en cours…', $this->statusText($spectator));
        // Un but arrive en base pendant l'arrêt : personne n'a pu en être prévenu.
        $this->silentGoal($id);
        $this->startService('app');

        $this->waitForLive($spectator);
        $this->assertSame('3 - 1', $this->score($spectator, $id));
        $this->assertSame('En direct', $this->statusText($spectator));
        $this->assertTrue($this->neverReloaded($spectator));
    }

    public function testALateMessageNeverLowersTheScore(): void
    {
        $id = $this->gameId('Lyon', 'Nantes');
        $spectator = $this->spectator();
        $referee = $this->referee('karim@example.com');

        $this->visit($spectator, "/matchs/$id");
        $this->waitForLive($spectator);
        // Le message de la version actuelle (2 - 1), gardé pour arriver en retard.
        $late = $this->get("/matchs/$id/etat");
        // Chaque score que la page affiche est noté, dans l'ordre.
        $spectator->executeScript(<<<'JS'
            const read = () => document.querySelector('#score-' + arguments[0] + ' .score-value')?.textContent.trim();
            window.shown = [read()];
            new MutationObserver(() => {
                if (read() !== window.shown.at(-1)) { window.shown.push(read()); }
            }).observe(document.body, { subtree: true, childList: true, characterData: true, attributes: true });
            JS, [$id]);

        $this->press($referee, $id, 'but-domicile');
        $this->waitFor(fn (): bool => '3 - 1' === $this->score($spectator, $id), 'le score 3 - 1');

        // Le vieux message arrive maintenant. Pour prouver qu'il est ignoré, un message suivant (un but de plus) doit, lui, arriver.
        $spectator->executeScript('Turbo.renderStreamMessage(arguments[0])', [$late]);
        $this->press($referee, $id, 'but-domicile');
        $this->waitFor(fn (): bool => '4 - 1' === $this->score($spectator, $id), 'le score 4 - 1');

        $this->assertSame(['2 - 1', '3 - 1', '4 - 1'], $spectator->executeScript('return window.shown'), 'Un score a été abaissé par un message en retard.');
    }

    public function testAGivenUpConnectionSaysSo(): void
    {
        $id = $this->gameId('Lyon', 'Nantes');
        $spectator = $this->spectator();

        $this->visit($spectator, "/matchs/$id");
        $this->shorten($spectator, ['lost-after' => 1000, 'give-up-after' => 3000]);
        $this->waitForLive($spectator);

        $this->stopService('app');
        $this->waitFor(fn (): bool => 'stopped' === $this->liveState($spectator), 'l\'état « Direct interrompu »');
        $this->assertStringStartsWith('Direct interrompu.', $this->statusText($spectator));
        $this->assertSame('Recharger la page', $spectator->getCrawler()->filter('.live-status a')->text());

        // Les essais continuent : le serveur revient, le direct aussi.
        $this->startService('app');
        $this->waitForLive($spectator);
        $this->assertSame('En direct', $this->statusText($spectator));
    }

    public function testACatchUpAnswering500ThenOkNeverShowsAWrongScoreAsLive(): void
    {
        $id = $this->gameId('Lyon', 'Nantes');
        $spectator = $this->spectator();

        $this->visit($spectator, "/matchs/$id");
        $this->shorten($spectator, ['lost-after' => 1000]);
        $this->waitForLive($spectator);
        $this->recordStatesWithScores($spectator, $id);

        // Un but non publié, puis la base s'arrête : le rattrapage de la reconnexion reçoit une vraie réponse 500 du serveur.
        $this->silentGoal($id);
        $this->stopService('database');
        $this->cutNetwork($spectator);
        $this->restoreNetwork($spectator);
        $this->waitFor(fn (): bool => $this->streamIsOpen($spectator) && $this->failedCatchUps($spectator) >= 1, 'une réponse 500 au rattrapage, flux rouvert');
        // Le rattrapage échoue encore et encore : la page le dit (après lostAfter) et garde l'ancien score, elle ne dit pas « En direct ».
        $this->waitFor(fn (): bool => 'lost' === $this->liveState($spectator), 'l\'état « Connexion perdue » malgré le flux rouvert');
        $this->assertSame('2 - 1', $this->score($spectator, $id));

        // La base revient : le rattrapage suivant réussit.
        $this->startService('database');
        $this->waitForLive($spectator);
        $this->assertSame('3 - 1', $this->score($spectator, $id));
        // « En direct » n'a jamais été écrit avec l'ancien score, et il est écrit à la fin avec le bon.
        $shown = $spectator->executeScript('return window.shown');
        $this->assertIsArray($shown);
        $this->assertNotContains('live 2 - 1', \array_slice($shown, (int) array_search('lost 2 - 1', $shown, true)), 'La page a dit « En direct » avec un score faux.');
        $this->assertSame('live 3 - 1', end($shown));
    }

    public function testACatchUpOvertakenByACutNeverSaysLive(): void
    {
        $id = $this->gameId('Lyon', 'Nantes');
        $spectator = $this->spectator();

        $this->visit($spectator, "/matchs/$id");
        $this->shorten($spectator, ['lost-after' => 1000]);
        $this->waitForLive($spectator);
        $this->cutNetwork($spectator);
        $this->waitFor(fn (): bool => 'lost' === $this->liveState($spectator), 'l\'état « Connexion perdue »');
        $this->silentGoal($id);
        $this->recordStatesWithScores($spectator, $id);
        // Le rendu du premier fragment attend le signal du test ; le hasard au maximum laisse une seconde avant le rattrapage suivant.
        $spectator->executeScript(<<<'JS'
            Math.random = () => 0.999;
            const released = new Promise((resolve) => { window.release = resolve; });
            document.addEventListener('turbo:before-stream-render', (event) => {
                const render = event.detail.render;
                event.detail.render = async (stream) => {
                    window.held = true;
                    await released;
                    await render(stream);
                };
            }, { once: true });
            JS);
        $this->restoreNetwork($spectator);
        $this->waitFor(fn (): bool => true === $spectator->executeScript('return window.held ?? false'), 'le rendu du 3 - 1, retenu');

        // Pendant ce rendu, le flux se coupe et revient ; un but a été manqué entre les deux. Le premier rattrapage ne sait rien de ce but.
        $spectator->executeScript('window.stream = document.querySelector("turbo-mercure-stream-source"); window.streamParent = window.stream.parentNode; window.stream.remove();');
        $this->silentGoal($id);
        $spectator->executeScript(<<<'JS'
            new MutationObserver(() => { if (window.stream.hasAttribute('connected')) { window.release(); } })
                .observe(window.stream, { attributes: true });
            window.streamParent.append(window.stream);
            JS);

        $this->waitForLive($spectator);
        $this->assertSame('4 - 1', $this->score($spectator, $id));
        $shown = $spectator->executeScript('return window.shown');
        $this->assertIsArray($shown);
        $this->assertContains('lost 3 - 1', $shown, 'Le 3 - 1 n\'a jamais été affiché : le test ne prouve rien.');
        $this->assertNotContains('live 3 - 1', $shown, 'Un rattrapage dépassé a écrit « En direct » avec un score faux.');
    }

    public function testAnExpiredSessionWithAMissedGoalShowsTheExactScore(): void
    {
        $id = $this->gameId('Lyon', 'Nantes');
        $karim = $this->referee('karim@example.com');
        $lea = $this->referee('lea@example.com');

        $this->visit($lea, "/arbitre/matchs/$id");
        $this->shorten($lea, ['lost-after' => 1000]);
        $this->waitForLive($lea);

        // Pendant une coupure, la session de Léa expire et Karim marque.
        $this->cutNetwork($lea);
        $lea->getWebDriver()->manage()->deleteCookieNamed('PHPSESSID');
        $this->press($karim, $id, 'but-domicile');
        $this->restoreNetwork($lea);

        $this->waitFor(fn (): bool => 'expired' === $lea->executeScript("return document.querySelector('[data-controller=live]').dataset.liveSession ?? ''"), 'le message « session expirée »');
        $this->waitForLive($lea);
        $this->assertSame('3 - 1', $this->score($lea, $id), 'Le score affiché n\'est pas celui du serveur.');
        $this->assertStringContainsString('Votre session a expiré', (string) $lea->executeScript("return document.querySelector('.live-session').textContent"));
        $this->assertSame('Score en direct, saisie interrompue.', $this->statusText($lea));
        $this->assertSame('/connexion', $lea->executeScript("return document.querySelector('.live-session a').getAttribute('href')"));
    }

    /** Note dans window.shown chaque état affiché avec son score, dans l'ordre. */
    private function recordStatesWithScores(Client $client, int $gameId): void
    {
        $client->executeScript(<<<'JS'
            const root = document.querySelector('[data-controller=live]');
            const read = () => root.dataset.liveState + ' ' + document.querySelector('#score-' + arguments[0] + ' .score-value').textContent.trim();
            window.shown = [];
            new MutationObserver(() => {
                if (read() !== window.shown.at(-1)) { window.shown.push(read()); }
            }).observe(document.body, { subtree: true, childList: true, characterData: true, attributes: true });
            JS, [$gameId]);
    }

    /** Combien de demandes d'état de cette page ont reçu une réponse 500 du serveur. */
    private function failedCatchUps(Client $client): int
    {
        return (int) $client->executeScript("return performance.getEntriesByType('resource').filter((e) => e.name.endsWith('/etat') && 500 === e.responseStatus).length");
    }
}
