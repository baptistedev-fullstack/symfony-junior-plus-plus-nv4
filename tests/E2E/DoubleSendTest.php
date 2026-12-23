<?php

namespace App\Tests\E2E;

use App\DataFixtures\AppFixtures;
use PHPUnit\Framework\Attributes\TestWith;
use Symfony\Component\Panther\Client;

/**
 * Un geste, une saisie : un double clic de l'arbitre ne compte qu'un but.
 *
 * La version ne peut pas refuser le second envoi : le panneau reçoit la nouvelle version une vingtaine de millisecondes après le premier.
 * C'est la page qui l'ignore (live_controller.js, ignoreRepeatedSend()).
 *
 * Les tests de buts en marquent d'abord un. Sans lui, ils passeraient à tort : au premier but de la page, le message « Enregistré »
 * apparaît et décale les boutons, donc le second clic tombe à côté.
 */
final class DoubleSendTest extends E2ETestCase
{
    /** Plus que le délai de garde de la page (SAME_GESTURE) : après lui, une saisie est voulue. */
    private const int NEXT_GESTURE = 1000;

    #[TestWith(['live'])]
    #[TestWith(['lost'])]
    #[TestWith(['unavailable'])]
    public function testADoubleClickCountsOneGoal(string $state): void
    {
        $id = $this->gameId('Lyon', 'Nantes');
        $karim = $this->openPanel($id, $state);
        $entries = $this->journalEntries($karim, $id);
        $this->scoreOnce($karim, $id, '3 - 1');

        $goals = 3;
        foreach ([60, 100, 150, 200, 300] as $gap) {
            $this->clickRepeatedly($karim, "#but-domicile-$id button", $gap);
            $this->assertOneMoreGoal($karim, $id, ++$goals, "Un double clic à $gap ms");
        }

        // La page n'est pas figée : un clic voulu compte. Et chaque but a une ligne de journal, une seule.
        $this->scoreOnce($karim, $id, ++$goals.' - 1');
        $this->assertSame($entries + $goals - 2, $this->journalEntries($karim, $id));
    }

    /**
     * Une rafale plus longue que le délai de garde : chaque envoi ignoré doit relancer le délai, sinon un second but finit par passer.
     */
    public function testABurstOfClicksCountsOneGoal(): void
    {
        $id = $this->gameId('Lyon', 'Nantes');
        $karim = $this->openPanel($id, 'live');
        $this->scoreOnce($karim, $id, '3 - 1');

        $this->clickRepeatedly($karim, "#but-domicile-$id button", 150, 12);

        $this->assertOneMoreGoal($karim, $id, 4, 'Une rafale de clics');
        $this->scoreOnce($karim, $id, '5 - 1');
    }

    /**
     * Une rafale pendant un envoi lent. Le bouton est désactivé jusqu'à la réponse, et Chrome n'émet alors aucun « click » : la garde
     * doit compter son délai depuis la fin de l'envoi, sinon le premier clic qui la suit marque un but.
     */
    #[TestWith(['lost', 400])]
    #[TestWith(['lost', 1000])]
    #[TestWith(['live', 400])]
    #[TestWith(['live', 1000])]
    public function testABurstDuringASlowSendCountsOneGoal(string $state, int $latency): void
    {
        $id = $this->gameId('Lyon', 'Nantes');
        $karim = $this->openPanel($id, $state);
        $this->scoreOnce($karim, $id, '3 - 1');
        $this->slowDown($karim, $latency);

        $this->clickRepeatedly($karim, "#but-domicile-$id button", 300, 12);

        $this->assertOneMoreGoal($karim, $id, 4, "Une rafale avec $latency ms de latence");
        $this->scoreOnce($karim, $id, '5 - 1');
    }

    /**
     * Quitter la page pendant un envoi ne doit pas bloquer la saisie au retour : la page suivante garde les mêmes modules JavaScript.
     * Au retour arrière, Turbo affiche aussitôt sa copie de la page publique : c'est le départ le plus rapide.
     */
    #[TestWith(["document.querySelector('main a[href^=\"/matchs/\"]').click()"])]
    #[TestWith(['history.back()'])]
    public function testLeavingDuringASendDoesNotBlockTheNextPanel(string $leave): void
    {
        $id = $this->gameId('Lyon', 'Nantes');
        $karim = $this->referee('karim@example.com');
        $this->visit($karim, "/matchs/$id");
        $this->waitForLive($karim);
        $this->markPage($karim);
        $this->openPanelWithTurbo($karim, $id);
        $this->slowDown($karim, 1500);
        $this->click($karim, "#but-domicile-$id button");
        $this->waitFor(fn (): bool => true === $karim->executeScript("return !!document.querySelector('form[aria-busy=true]')"), 'l\'envoi en cours');

        $karim->executeScript($leave);
        $this->waitFor(fn (): bool => "/matchs/$id" === parse_url($karim->getCurrentURL(), \PHP_URL_PATH), 'la page publique');
        $this->slowDown($karim, 0);
        $this->openPanelWithTurbo($karim, $id);
        $this->waitForNextGesture();
        $this->assertTrue($this->neverReloaded($karim), 'Un vrai rechargement viderait les modules : le test ne prouverait rien.');

        $goals = (int) $this->serverScore($id);
        $this->scoreOnce($karim, $id, ++$goals.' - 1');
    }

    /**
     * La touche Entrée répétée. Turbo désactive le bouton pendant l'envoi, et Chrome retire alors le focus : les frappes suivantes se
     * perdent, avec ou sans garde. Le test rend le focus au bouton, pour que la garde soit seule à protéger.
     */
    public function testRepeatedEnterCountsOneGoal(): void
    {
        $id = $this->gameId('Lyon', 'Nantes');
        $karim = $this->openPanel($id, 'live');
        $this->scoreOnce($karim, $id, '3 - 1');
        $button = "#but-domicile-$id button";
        $karim->executeScript('setInterval(() => document.querySelector(arguments[0])?.focus(), 5)', [$button]);

        $this->pressEnterRepeatedly($karim, $button, 50, 30);

        $this->assertOneMoreGoal($karim, $id, 4, 'La touche Entrée répétée');
        $this->pressEnterRepeatedly($karim, $button, 0, 1);
        $this->assertOneMoreGoal($karim, $id, 5, 'Une frappe voulue');
    }

    /**
     * Sur « Démarrer », le panneau change sous la souris : le second clic tombe sur « But pour Bordeaux ». La réponse au premier envoi est
     * retardée, pour que ce soit toujours le cas : le nouveau panneau arrive par le flux, avant le message « Enregistré ».
     */
    #[TestWith([150])]
    #[TestWith([300])]
    public function testADoubleClickOnStartDoesNotScore(int $gap): void
    {
        $id = $this->gameId('Bordeaux', 'Toulouse');
        $karim = $this->openPanel($id, 'live');
        $this->slowDown($karim, 600);

        $this->clickRepeatedly($karim, "#demarrer-$id button", $gap);

        $this->waitForSaved($karim, '0 - 0');
        $this->waitForNextGesture();
        $this->assertSame('0 - 0', $this->serverScore($id), 'Le match commence avec un but que personne n\'a voulu.');
        $this->assertSame(1, $this->journalEntries($karim, $id));

        $this->scoreOnce($karim, $id, '1 - 0');
    }

    /** La page de l'arbitre, dans l'état de connexion demandé. */
    private function openPanel(int $id, string $state): Client
    {
        $karim = $this->referee('karim@example.com');
        if ('lost' === $state) {
            $this->block($karim, '*/.well-known/mercure*');
        }
        if ('unavailable' === $state) {
            // Un autre nom pour la même machine : pas de cookie Mercure, donc pas de source. La session aussi est à refaire.
            $origin = str_replace('127.0.0.1', 'localhost', rtrim($this->baseUri(), '/'));
            $karim->request('GET', "$origin/connexion");
            $karim->submitForm('Se connecter', ['_username' => 'karim@example.com', '_password' => AppFixtures::PASSWORD]);
            $this->waitFor(fn (): bool => '/connexion' !== parse_url($karim->getCurrentURL(), \PHP_URL_PATH), 'la connexion sur localhost');
            $karim->request('GET', "$origin/arbitre/matchs/$id");
        } else {
            $this->visit($karim, "/arbitre/matchs/$id");
        }
        $this->waitFor(fn (): bool => $state === $this->liveState($karim), "l'état « $state » de la page");

        return $karim;
    }

    /** Le panneau, par une visite Turbo : la fenêtre et les modules JavaScript restent. */
    private function openPanelWithTurbo(Client $client, int $id): void
    {
        $client->executeScript('Turbo.visit(arguments[0])', ["/arbitre/matchs/$id"]);
        $this->waitFor(fn (): bool => 'live' === $this->liveState($client) && true === $client->executeScript("return !!document.querySelector('.panel')"), 'le panneau');
    }

    /** Un clic voulu : la page confirme le score attendu. Rend la main quand la saisie suivante sera un autre geste. */
    private function scoreOnce(Client $client, int $id, string $score): void
    {
        $this->click($client, "#but-domicile-$id button");
        $this->waitForSaved($client, $score);
        $this->waitForNextGesture();
    }

    /** Un but est arrivé, et un second aurait eu le temps d'arriver. */
    private function assertOneMoreGoal(Client $client, int $id, int $goals, string $gesture): void
    {
        $this->waitFor(fn (): bool => (int) $this->serverScore($id) >= $goals, "le but de : $gesture");
        $this->waitForNextGesture();
        $this->assertSame("$goals - 1", $this->serverScore($id), "$gesture : un seul but attendu.");
        $this->waitForSaved($client, "$goals - 1");
    }

    private function waitForSaved(Client $client, string $score): void
    {
        $this->waitFor(fn (): bool => str_contains((string) $client->executeScript("return document.querySelector('.flash-success')?.textContent ?? ''"), "le score est de $score."), "le message « Enregistré » avec le score $score");
    }

    /** Ici, c'est le temps lui-même qu'on attend : le délai de garde de la page. */
    private function waitForNextGesture(): void
    {
        usleep(self::NEXT_GESTURE * 1000);
    }
}
