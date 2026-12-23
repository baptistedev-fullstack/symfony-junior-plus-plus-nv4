<?php

namespace App\Live;

use Symfony\Component\DependencyInjection\Attribute\Autowire;
use Symfony\Component\HttpClient\Exception\TransportException;
use Symfony\Contracts\HttpClient\HttpClientInterface;
use Symfony\Contracts\HttpClient\ResponseInterface;
use Symfony\Contracts\HttpClient\ResponseStreamInterface;

/**
 * Le client HTTP du hub : celui de http_client.yaml (délai d'inactivité de 2 s, durée maximale de 3 s par requête), dont la
 * durée maximale est réduite à ce qui reste du budget de la publication (HubBudget).
 *
 * Le premier message a pris 2 s : le second n'a que 1 s. Budget épuisé : le message ne part pas.
 */
final readonly class BudgetedHttpClient implements HttpClientInterface
{
    public function __construct(
        #[Autowire(service: 'mercure.client')]
        private HttpClientInterface $inner,
        private HubBudget $budget,
    ) {
    }

    /**
     * @param array<string, mixed> $options
     */
    public function request(string $method, string $url, array $options = []): ResponseInterface
    {
        $remaining = $this->budget->remaining();
        if (null !== $remaining) {
            if ($remaining <= 0.0) {
                throw new TransportException('Le délai total de publication est épuisé : le message n\'est pas envoyé.');
            }
            $options['max_duration'] = $remaining;
        }

        return $this->inner->request($method, $url, $options);
    }

    public function stream(ResponseInterface|iterable $responses, ?float $timeout = null): ResponseStreamInterface
    {
        return $this->inner->stream($responses, $timeout);
    }

    /**
     * @param array<string, mixed> $options
     */
    public function withOptions(array $options): static
    {
        return new self($this->inner->withOptions($options), $this->budget);
    }
}
