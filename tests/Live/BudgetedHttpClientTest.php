<?php

namespace App\Tests\Live;

use App\Live\BudgetedHttpClient;
use App\Live\HubBudget;
use PHPUnit\Framework\TestCase;
use Symfony\Component\HttpClient\Exception\TransportException;
use Symfony\Component\HttpClient\MockHttpClient;
use Symfony\Component\HttpClient\Response\MockResponse;

class BudgetedHttpClientTest extends TestCase
{
    /** @var list<array<string, mixed>> */
    private array $received = [];

    public function testWithoutABudgetTheOptionsAreLeftAlone(): void
    {
        $client = $this->client(new HubBudget(3.0));

        $client->request('POST', 'http://hub.test/', ['body' => 'x']);

        // MockHttpClient complète les options absentes : 0 veut dire « aucune durée maximale ajoutée ».
        $this->assertSame(0.0, (float) ($this->received[0]['max_duration'] ?? 0.0));
    }

    public function testTheSecondRequestOnlyGetsWhatTheFirstLeft(): void
    {
        $budget = new HubBudget(0.6);
        $client = $this->client($budget);
        $budget->start();

        $client->request('POST', 'http://hub.test/');
        usleep(300_000);
        $client->request('POST', 'http://hub.test/');

        $this->assertEqualsWithDelta(0.6, $this->received[0]['max_duration'], 0.1);
        $this->assertEqualsWithDelta(0.3, $this->received[1]['max_duration'], 0.1);
        $this->assertLessThan($this->received[0]['max_duration'], $this->received[1]['max_duration']);
    }

    public function testAnExhaustedBudgetSendsNothing(): void
    {
        $budget = new HubBudget(0.2);
        $client = $this->client($budget);
        $budget->start();
        usleep(300_000);

        try {
            $client->request('POST', 'http://hub.test/');
            $this->fail('Le budget est épuisé.');
        } catch (TransportException $e) {
            $this->assertStringContainsString('délai', $e->getMessage());
        }

        $this->assertSame([], $this->received, 'Aucune requête ne part.');
    }

    public function testStartingAgainGivesAFullBudget(): void
    {
        $budget = new HubBudget(0.5);
        $client = $this->client($budget);
        $budget->start();
        usleep(200_000);
        $budget->start();

        $client->request('POST', 'http://hub.test/');

        $this->assertEqualsWithDelta(0.5, $this->received[0]['max_duration'], 0.05);
    }

    private function client(HubBudget $budget): BudgetedHttpClient
    {
        return new BudgetedHttpClient(new MockHttpClient(function (string $method, string $url, array $options): MockResponse {
            $this->received[] = $options;

            return new MockResponse('ok');
        }), $budget);
    }
}
