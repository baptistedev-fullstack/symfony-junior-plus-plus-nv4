<?php

namespace App\Tests\E2E;

/**
 * La preuve du niveau : un but saisi par un arbitre apparaît chez les spectateurs sans qu'ils fassent rien.
 *
 * Le match « Lyon - Nantes » est en cours, à 2 - 1 dans les données de démonstration.
 */
final class LiveScoreTest extends E2ETestCase
{
    public function testASpectatorSeesTheGoalWithoutReloading(): void
    {
        $id = $this->gameId('Lyon', 'Nantes');
        $spectator = $this->spectator();
        $referee = $this->referee('karim@example.com');

        // Le hasard est fixé au maximum : une attente avant le premier rattrapage durerait une seconde. Le moment de chaque état est noté.
        $this->onEveryNewPage($spectator, <<<'JS'
            Math.random = () => 0.999;
            window.stateTimes = {};
            new MutationObserver(() => {
                const state = document.querySelector('[data-controller=live]')?.dataset.liveState;
                if (state && !(state in window.stateTimes)) { window.stateTimes[state] = performance.now(); }
            }).observe(document, { subtree: true, attributes: true, childList: true });
            JS);
        $this->visit($spectator, "/matchs/$id");
        $this->markPage($spectator);
        $this->waitForLive($spectator);
        $this->assertSame('2 - 1', $this->score($spectator, $id));
        $times = $spectator->executeScript('return window.stateTimes');
        $this->assertLessThan(800, $times['live'] - $times['connecting'], 'La première connexion a attendu avant son rattrapage.');

        $this->press($referee, $id, 'but-domicile');

        $this->waitFor(fn (): bool => '3 - 1' === $this->score($spectator, $id), 'le score 3 - 1 chez le spectateur');
        $this->assertTrue($this->neverReloaded($spectator), 'La page a été rechargée : le but ne serait pas arrivé par le direct.');
    }

    public function testTheListUpdatesToo(): void
    {
        $id = $this->gameId('Lyon', 'Nantes');
        $spectator = $this->spectator();
        $referee = $this->referee('karim@example.com');

        $this->visit($spectator, '/');
        $this->markPage($spectator);
        $this->waitForLive($spectator);

        $this->press($referee, $id, 'but-exterieur');

        $this->waitFor(fn (): bool => '2 - 2' === $this->score($spectator, $id), 'le score 2 - 2 dans la liste');
        $this->assertTrue($this->neverReloaded($spectator));
    }

    public function testTheBackButtonNeverLeavesAnOldScore(): void
    {
        $id = $this->gameId('Lyon', 'Nantes');
        $spectator = $this->spectator();
        $referee = $this->referee('karim@example.com');

        $this->visit($spectator, "/matchs/$id");
        $this->markPage($spectator);
        $this->waitForLive($spectator);
        // Turbo garde une copie de la page du match quand on la quitte...
        $spectator->clickLink('Revenir à la liste des matchs');
        $this->waitFor(fn (): bool => '/' === parse_url($spectator->getCurrentURL(), \PHP_URL_PATH) && '' !== $this->score($spectator, $id), 'la liste des matchs');
        $this->press($referee, $id, 'but-domicile');

        $this->waitFor(fn (): bool => '3 - 1' === $this->score($spectator, $id), 'le score 3 - 1 dans la liste');
        // Chaque état affiché avec le score qui l'accompagne, dans l'ordre, noté à partir du retour arrière (y compris le rendu de la copie gardée).
        $spectator->executeScript(<<<'JS'
            const read = (root) => [
                root.querySelector('[data-controller=live]')?.dataset.liveState ?? '',
                root.querySelector('.live-status')?.textContent.trim() ?? '',
                root.querySelector('#score-' + arguments[0] + ' .score-value')?.textContent.trim() ?? '',
            ].join('|');
            window.shown = [read(document)];
            const note = (step) => { if (step !== window.shown.at(-1)) { window.shown.push(step); } };
            // La page que Turbo s'apprête à montrer, lue avant que le contrôleur ne se connecte (un observateur de mutations ne la verrait pas).
            document.addEventListener('turbo:before-render', (event) => note(read(event.detail.newBody)));
            new MutationObserver(() => note(read(document))).observe(document.documentElement, { subtree: true, childList: true, characterData: true, attributes: true });
            JS, [$id]);

        // ... et la montre au retour arrière, avec l'ancien score : elle ne doit pas dire « En direct ».
        $spectator->back();
        // Le retour est asynchrone : tant que la page du match n'est pas revenue, l'état lu serait celui de la liste.
        $this->waitFor(fn (): bool => str_contains((string) $spectator->executeScript('return document.querySelector("h1")?.textContent ?? ""'), 'Lyon - Nantes'), 'la page du match, revenue par le retour arrière');
        $this->waitForLive($spectator, 'l\'état « En direct » de la page du match, revenue par le retour arrière');
        $this->assertSame('3 - 1', $this->score($spectator, $id));
        $this->assertTrue($this->neverReloaded($spectator), 'La page a été rechargée : ce n\'est plus la copie gardée par Turbo.');
        $shown = $spectator->executeScript('return window.shown');
        $this->assertIsArray($shown);
        $oldScore = array_values(array_filter($shown, static fn (string $step): bool => str_ends_with($step, '|2 - 1')));
        $this->assertNotSame([], $oldScore, 'La copie gardée n\'a pas été montrée : le test ne prouve rien.');
        foreach ($oldScore as $step) {
            $this->assertStringNotContainsString('live|', $step, 'La page a dit « En direct » avec l\'ancien score.');
            $this->assertStringNotContainsString('|En direct|', $step, 'La page a dit « En direct » avec l\'ancien score.');
        }
    }
}
