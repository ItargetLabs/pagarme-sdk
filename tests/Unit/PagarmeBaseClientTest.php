<?php

declare(strict_types=1);

namespace PagarmeSdk\Tests\Unit;

use GuzzleHttp\Client;
use GuzzleHttp\Handler\MockHandler;
use GuzzleHttp\HandlerStack;
use GuzzleHttp\Middleware;
use GuzzleHttp\Psr7\Response;
use PagarmeSdk\Environment;
use PagarmeSdk\Pagarme;
use PagarmeSdk\PaymentStatus;
use PagarmeSdk\Store;
use PHPUnit\Framework\TestCase;

final class PagarmeBaseClientTest extends TestCase
{
    public function testGetTransactionByOrderId(): void
    {
        $history = [];
        $mock = new MockHandler([new Response(200, [], json_encode([
            'id' => 'or_1',
            'charges' => [[
                'id' => 'ch_1',
                'status' => 'paid',
                'amount' => 10000,
            ]],
        ], JSON_THROW_ON_ERROR))]);
        $handlerStack = HandlerStack::create($mock);
        $handlerStack->push(Middleware::history($history));

        $sdk = $this->sdk($handlerStack);
        $order = $sdk->getTransactionById('or_1');

        $this->assertSame('or_1', $order['id']);
        $this->assertSame('ch_1', $order['charges'][0]['id']);
        $this->assertSame('/orders/or_1', $history[0]['request']->getUri()->getPath());
    }

    public function testGetTransactionByChargeIdNormalizesAsOrder(): void
    {
        $history = [];
        $mock = new MockHandler([new Response(200, [], json_encode([
            'id' => 'ch_1',
            'status' => 'paid',
            'amount' => 10000,
            'order' => ['id' => 'or_1', 'status' => 'paid'],
            'last_transaction' => ['acquirer_nsu' => 'nsu-1'],
        ], JSON_THROW_ON_ERROR))]);
        $handlerStack = HandlerStack::create($mock);
        $handlerStack->push(Middleware::history($history));

        $sdk = $this->sdk($handlerStack);
        $order = $sdk->getTransactionById('ch_1');

        $this->assertSame('or_1', $order['id']);
        $this->assertSame('ch_1', $order['charges'][0]['id']);
        $this->assertSame('paid', $order['charges'][0]['status']);
        $this->assertSame('/charges/ch_1', $history[0]['request']->getUri()->getPath());
    }

    public function testCheckPaymentStatusByChargeId(): void
    {
        $history = [];
        $mock = new MockHandler([new Response(200, [], json_encode([
            'id' => 'ch_1',
            'status' => 'paid',
            'amount' => 15000,
        ], JSON_THROW_ON_ERROR))]);
        $handlerStack = HandlerStack::create($mock);
        $handlerStack->push(Middleware::history($history));

        $sdk = $this->sdk($handlerStack);
        $status = $sdk->checkPaymentStatus('ch_1');

        $this->assertSame(PaymentStatus::APPROVED, $status);
        $this->assertSame('/charges/ch_1', $history[0]['request']->getUri()->getPath());
    }

    public function testCheckPaymentStatusByOrderId(): void
    {
        $history = [];
        $mock = new MockHandler([new Response(200, [], json_encode([
            'id' => 'or_1',
            'charges' => [[
                'id' => 'ch_1',
                'status' => 'pending',
                'amount' => 10000,
            ]],
        ], JSON_THROW_ON_ERROR))]);
        $handlerStack = HandlerStack::create($mock);
        $handlerStack->push(Middleware::history($history));

        $sdk = $this->sdk($handlerStack);
        $status = $sdk->checkPaymentStatus('or_1');

        $this->assertSame(PaymentStatus::WAITING_PAYMENT, $status);
        $this->assertSame('/orders/or_1', $history[0]['request']->getUri()->getPath());
    }

    private function sdk(HandlerStack $handlerStack): Pagarme
    {
        return new Pagarme(
            new Store('sk_test', Environment::sandbox()),
            new Client(['handler' => $handlerStack, 'base_uri' => 'https://example.test/'])
        );
    }
}
