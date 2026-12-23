<?php

declare(strict_types=1);

namespace PagarmeSdk\Tests\Unit;

use GuzzleHttp\Client;
use GuzzleHttp\Handler\MockHandler;
use GuzzleHttp\HandlerStack;
use GuzzleHttp\Middleware;
use GuzzleHttp\Psr7\Request;
use GuzzleHttp\Psr7\Response;
use PagarmeSdk\Environment;
use PagarmeSdk\Pagarme;
use PagarmeSdk\Store;
use PHPUnit\Framework\TestCase;
use Throwable;

abstract class SdkTestCase extends TestCase
{
    /**
     * @var list<array<string, mixed>>
     */
    private array $history = [];

    protected function sdk(Response|Throwable ...$answers): Pagarme
    {
        $this->history = [];
        $handlerStack = HandlerStack::create(new MockHandler(array_values($answers)));
        $handlerStack->push(Middleware::history($this->history));

        return new Pagarme(
            new Store('sk_test_chave', Environment::sandbox()),
            new Client(['handler' => $handlerStack, 'base_uri' => 'https://example.test/core/v5/'])
        );
    }

    /**
     * @param array<array-key, mixed> $body
     */
    protected function json(array $body, int $status = 200): Response
    {
        return new Response($status, [], json_encode($body, JSON_THROW_ON_ERROR));
    }

    protected function requestAt(int $index): Request
    {
        $request = $this->history[$index]['request'] ?? null;
        $this->assertInstanceOf(Request::class, $request);

        return $request;
    }

    /**
     * @return array<string, mixed>
     */
    protected function requestJsonAt(int $index): array
    {
        $decoded = json_decode((string) $this->requestAt($index)->getBody(), true);
        $this->assertIsArray($decoded);

        return $decoded;
    }

    /**
     * @return int|null segundos pedidos na chamada; null quando vale o tempo limite do cliente HTTP
     */
    protected function timeoutAt(int $index): ?int
    {
        return $this->history[$index]['options']['timeout'] ?? null;
    }

    protected function countRequests(): int
    {
        return count($this->history);
    }
}
