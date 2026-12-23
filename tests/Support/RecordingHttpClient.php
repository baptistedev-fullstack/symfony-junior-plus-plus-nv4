<?php

namespace App\Tests\Support;

use Symfony\Component\HttpClient\MockHttpClient;
use Symfony\Component\HttpClient\Response\MockResponse;
use Symfony\Contracts\HttpClient\HttpClientInterface;
use Symfony\Contracts\HttpClient\ResponseInterface;
use Symfony\Contracts\HttpClient\ResponseStreamInterface;

/**
 * Prend la place de « http_client.transport » (le transport de tous les clients) pour les tests (voir config/services.yaml, sous when@test) : les requêtes vers GitHub et jsDelivr,
 * que font les commandes importmap, sont notées et reçoivent une réponse vide, sans réseau. Toutes les autres passent au vrai client
 * (SlowHubTest appelle un faux serveur local par lui).
 *
 * Ce qu'il note est ce que le client de base reçoit : les options sont déjà celles que le client de GitHub a ajoutées.
 */
final class RecordingHttpClient implements HttpClientInterface
{
    private const array INTERCEPTED_HOSTS = ['api.github.com', 'cdn.jsdelivr.net', 'data.jsdelivr.com'];

    /** @var list<array{url: string, authorization: ?string}> authorization : le jeton de auth_bearer, que le transport écrit « Bearer … » */
    public static array $requests = [];

    public function __construct(private readonly HttpClientInterface $inner)
    {
    }

    /**
     * @param array<string, mixed> $options
     */
    public function request(string $method, string $url, array $options = []): ResponseInterface
    {
        if (!\in_array(parse_url($url, \PHP_URL_HOST), self::INTERCEPTED_HOSTS, true)) {
            return $this->inner->request($method, $url, $options);
        }

        $authorization = $options['auth_bearer'] ?? null;
        foreach ($options['normalized_headers']['authorization'] ?? [] as $header) {
            $authorization ??= preg_replace('/^Authorization: /i', '', $header);
        }
        self::$requests[] = ['url' => $url, 'authorization' => null === $authorization ? null : (string) $authorization];

        return (new MockHttpClient(new MockResponse('[]')))->request($method, $url);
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
        return new self($this->inner->withOptions($options));
    }
}
