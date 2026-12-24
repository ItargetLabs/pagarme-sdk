<?php

declare(strict_types=1);

namespace PagarmeSdk\Tests\Unit;

use DomainException;
use GuzzleHttp\Exception\ConnectException;
use GuzzleHttp\Psr7\Request;
use GuzzleHttp\Psr7\Response;
use PagarmeSdk\Address;
use PagarmeSdk\BillAffiliate;
use PagarmeSdk\CreditCard\CreditCard;
use PagarmeSdk\Customer;
use PagarmeSdk\Exception\PagarmeApiException;
use PagarmeSdk\Exception\UnknownChargeResultException;
use PagarmeSdk\StoredCard\StoredCardChargeRequest;
use PagarmeSdk\StoredCard\StoredCardChargeStatus;
use PagarmeSdk\StoredCard\StoredCardRecurrence;
use PHPUnit\Framework\Attributes\DataProvider;
use Throwable;

final class StoredCardClientTest extends SdkTestCase
{
    private const CUSTOMER_ID = 'cus_NOjl9o0iPFr8wdQp';
    private const CARD_ID = 'card_D5p74jkH15SBYvYq';
    private const CHARGE_ID = 'ch_p4lnAGyU0GT1E9MZ';
    private const ORDER_ID = 'or_DNobwn2CpGuvw0zp';
    private const REFERENCE = '2212202619524513441';

    public function testStoreCardReturnsOnlyWhatCanBeShown(): void
    {
        $sdk = $this->sdk($this->json(['id' => self::CUSTOMER_ID]), $this->storedCard());

        $storedCard = $sdk->storeCard($this->customer(), $this->card());

        $this->assertSame(self::CARD_ID, $storedCard->cardId);
        $this->assertSame(self::CUSTOMER_ID, $storedCard->customerId);
        $this->assertSame('Visa', $storedCard->brand);
        $this->assertSame('0010', $storedCard->lastFourDigits);
        $this->assertSame('Cliente Teste', $storedCard->holderName);
        $this->assertSame(12, $storedCard->expirationMonth);
        $this->assertSame(2030, $storedCard->expirationYear);
        $this->assertStringNotContainsString('4000000000000010', serialize($storedCard));
    }

    public function testStoreCardRegistersTheCustomerAndThenTheCard(): void
    {
        $sdk = $this->sdk($this->json(['id' => self::CUSTOMER_ID]), $this->storedCard());

        $sdk->storeCard($this->customer(), $this->card());

        $this->assertSame('POST', $this->requestAt(0)->getMethod());
        $this->assertSame('/core/v5/customers', $this->requestAt(0)->getUri()->getPath());
        $this->assertSame('cliente@test.com', $this->requestJsonAt(0)['email']);
        $this->assertSame('12345678900', $this->requestJsonAt(0)['document']);
        $this->assertSame('POST', $this->requestAt(1)->getMethod());
        $this->assertSame(
            '/core/v5/customers/' . self::CUSTOMER_ID . '/cards',
            $this->requestAt(1)->getUri()->getPath()
        );
        $this->assertSame(
            [
                'number' => '4000000000000010',
                'holder_name' => 'Cliente Teste',
                'exp_month' => 12,
                'exp_year' => 2030,
                'cvv' => '123',
                'billing_address' => [
                    'line_1' => '100, Rua A, Centro',
                    'zip_code' => '01234567',
                    'city' => 'Sao Paulo',
                    'state' => 'SP',
                    'country' => 'BR',
                ],
            ],
            $this->requestJsonAt(1)
        );
    }

    public function testStoreCardWaitsLessThanACharge(): void
    {
        $sdk = $this->sdk(
            $this->json(['id' => self::CUSTOMER_ID]),
            $this->storedCard(),
            $this->order('paid')
        );

        $sdk->storeCard($this->customer(), $this->card());
        $sdk->chargeStoredCard($this->chargeRequest());

        $this->assertSame(10, $this->timeoutAt(0));
        $this->assertSame(10, $this->timeoutAt(1));
        $this->assertNull($this->timeoutAt(2));
    }

    public function testStoreCardWithoutCustomerIdDoesNotSendTheCard(): void
    {
        $sdk = $this->sdk($this->json([]));

        try {
            $sdk->storeCard($this->customer(), $this->card());
            $this->fail('Sem o cliente não há onde guardar o cartão');
        } catch (DomainException) {
            $this->assertSame(1, $this->countRequests());
        }
    }

    public function testStoreCardFailsWhenPagarmeDoesNotReturnTheCardId(): void
    {
        $sdk = $this->sdk($this->json(['id' => self::CUSTOMER_ID]), $this->json([]));

        $this->expectException(DomainException::class);

        $sdk->storeCard($this->customer(), $this->card());
    }

    public function testPurchaseUsesTheStoredCardOfTheCustomer(): void
    {
        $sdk = $this->sdk($this->order('paid'));

        $sdk->chargeStoredCard($this->chargeRequest());

        $this->assertSame('POST', $this->requestAt(0)->getMethod());
        $this->assertSame('/core/v5/orders', $this->requestAt(0)->getUri()->getPath());
        $this->assertSame(
            [
                'code' => self::REFERENCE,
                'closed' => true,
                'customer_id' => self::CUSTOMER_ID,
                'items' => [[
                    'amount' => 15700,
                    'description' => 'Anuidade 2027',
                    'quantity' => 1,
                    'code' => self::REFERENCE,
                ]],
                'payments' => [[
                    'payment_method' => 'credit_card',
                    'credit_card' => ['installments' => 3, 'card_id' => self::CARD_ID],
                ]],
            ],
            $this->requestJsonAt(0)
        );
    }

    public function testRepeatedRequestIsNotChargedTwiceBecauseTheReferenceIsTheIdempotencyKey(): void
    {
        $sdk = $this->sdk($this->order('paid'));

        $sdk->chargeStoredCard($this->chargeRequest());

        $this->assertSame([self::REFERENCE], $this->requestAt(0)->getHeader('Idempotency-key'));
        $this->assertNotEmpty($this->requestAt(0)->getHeader('Authorization'));
    }

    public function testSecurityCodeIsSentWhenThePersonHasJustTypedIt(): void
    {
        $sdk = $this->sdk($this->order('paid'));

        $sdk->chargeStoredCard($this->chargeRequest(['securityCode' => '123']));

        $this->assertSame(['cvv' => '123'], $this->sentCreditCard()['card']);
    }

    public function testSplitIsSentWithTheCharge(): void
    {
        $sdk = $this->sdk($this->order('paid'));

        $sdk->chargeStoredCard($this->chargeRequest([
            'affiliates' => [new BillAffiliate(recipientId: 'rp_123', commissionAmount: 10.5)],
        ]));

        $this->assertSame(
            [['recipient_id' => 'rp_123', 'amount' => 1050]],
            $this->requestJsonAt(0)['payments'][0]['split']
        );
    }

    public function testAmountIsSentInCentsWithoutLosingOne(): void
    {
        $sdk = $this->sdk($this->order('paid'));

        $sdk->chargeStoredCard($this->chargeRequest(['amount' => 1.15]));

        $this->assertSame(115, $this->requestJsonAt(0)['items'][0]['amount']);
    }

    public function testFirstRecurringPurchaseIsMarkedAndTakesTheSecurityCode(): void
    {
        $sdk = $this->sdk($this->order('paid'));

        $sdk->chargeStoredCard($this->chargeRequest([
            'installments' => 1,
            'securityCode' => '123',
            'recurrence' => StoredCardRecurrence::first(),
        ]));

        $this->assertSame('first', $this->sentCreditCard()['recurrence_cycle']);
        $this->assertSame(['cvv' => '123'], $this->sentCreditCard()['card']);
        $this->assertArrayNotHasKey('payment_origin', $this->sentCreditCard());
    }

    public function testRecurringChargeIsLinkedToTheFirstOne(): void
    {
        $sdk = $this->sdk($this->order('paid'));

        $sdk->chargeStoredCard($this->chargeRequest([
            'installments' => 1,
            'recurrence' => StoredCardRecurrence::next('ch_3zQKDq3srCog1dmy'),
        ]));

        $this->assertSame('subsequent', $this->sentCreditCard()['recurrence_cycle']);
        $this->assertSame(['charge_id' => 'ch_3zQKDq3srCog1dmy'], $this->sentCreditCard()['payment_origin']);
        $this->assertArrayNotHasKey('card', $this->sentCreditCard());
    }

    public function testNextRecurringChargeNeedsTheFirstOne(): void
    {
        $this->expectException(DomainException::class);

        StoredCardRecurrence::next(' ');
    }

    /**
     * @return array<string, array{array<string, mixed>}>
     */
    public static function invalidCharges(): array
    {
        return [
            'sem referência' => [['reference' => '']],
            'referência com quebra de linha no fim' => [['reference' => "123\n"]],
            'referência com espaço' => [['reference' => '123 456']],
            'referência maior que 52 caracteres' => [['reference' => str_repeat('1', 53)]],
            'sem cliente' => [['customerId' => ' ']],
            'sem cartão' => [['cardId' => ' ']],
            'sem valor' => [['amount' => 0.0]],
            'menos de um centavo' => [['amount' => 0.004]],
            'sem parcela' => [['installments' => 0]],
            'primeira da recorrência parcelada' => [['recurrence' => StoredCardRecurrence::first()]],
            'seguinte da recorrência parcelada' => [['recurrence' => StoredCardRecurrence::next('ch_1')]],
            'CVV na cobrança automática' => [[
                'installments' => 1,
                'securityCode' => '123',
                'recurrence' => StoredCardRecurrence::next('ch_1'),
            ]],
        ];
    }

    /**
     * @param array<string, mixed> $changes
     */
    #[DataProvider('invalidCharges')]
    public function testRefusesInvalidChargeBeforeCallingPagarme(array $changes): void
    {
        $this->expectException(DomainException::class);

        $this->chargeRequest($changes);
    }

    public function testApprovedChargeBringsDataForSettlement(): void
    {
        $charge = $this->sdk($this->order('paid'))->chargeStoredCard($this->chargeRequest());

        $this->assertSame(StoredCardChargeStatus::APPROVED, $charge->status);
        $this->assertSame(self::CHARGE_ID, $charge->chargeId);
        $this->assertSame(self::ORDER_ID, $charge->orderId);
        $this->assertSame(self::REFERENCE, $charge->reference);
        $this->assertSame(157.0, $charge->amount);
        $this->assertSame('66184', $charge->nsu);
        $this->assertSame('890', $charge->authorizationCode);
        $this->assertSame('00', $charge->responseCode);
        $this->assertSame('Transação capturada com sucesso', $charge->message);
    }

    public function testRejectedChargeTellsTheReason(): void
    {
        $sdk = $this->sdk($this->order('failed', [
            'acquirer_return_code' => '51',
            'acquirer_message' => 'Saldo insuficiente',
        ]));

        $charge = $sdk->chargeStoredCard($this->chargeRequest());

        $this->assertSame(StoredCardChargeStatus::REJECTED, $charge->status);
        $this->assertSame('51', $charge->responseCode);
        $this->assertSame('Saldo insuficiente', $charge->message);
    }

    public function testChargeRefusedByAntifraudDoesNotShowTheApprovalOfTheAcquirer(): void
    {
        $sdk = $this->sdk($this->order('failed', [
            'status' => 'not_authorized',
            'acquirer_return_code' => '0000',
            'acquirer_message' => 'Transação aprovada com sucesso',
            'antifraud_response' => ['status' => 'reproved', 'score' => 'very_high', 'provider_name' => 'pagarme'],
        ]));

        $charge = $sdk->chargeStoredCard($this->chargeRequest());

        $this->assertSame(StoredCardChargeStatus::REJECTED, $charge->status);
        $this->assertNull($charge->responseCode);
        $this->assertSame('Recusada pelo antifraude do Pagar.me', $charge->message);
    }

    public function testApprovedByAntifraudKeepsTheReasonOfTheAcquirer(): void
    {
        $sdk = $this->sdk($this->order('failed', [
            'acquirer_return_code' => '51',
            'acquirer_message' => 'Saldo insuficiente',
            'antifraud_response' => ['status' => 'approved'],
        ]));

        $charge = $sdk->chargeStoredCard($this->chargeRequest());

        $this->assertSame('51', $charge->responseCode);
        $this->assertSame('Saldo insuficiente', $charge->message);
    }

    public function testChargeThatDidNotReachTheAcquirerTellsTheReasonOfPagarme(): void
    {
        $sdk = $this->sdk($this->order('failed', [
            'acquirer_message' => null,
            'gateway_response' => ['code' => '400', 'errors' => [['message' => 'Recebedor inválido']]],
        ]));

        $this->assertSame('Recebedor inválido', $sdk->chargeStoredCard($this->chargeRequest())->message);
    }

    /**
     * @return array<string, array{string, StoredCardChargeStatus}>
     */
    public static function otherStatuses(): array
    {
        return [
            'pendente' => ['pending', StoredCardChargeStatus::PENDING],
            'processando' => ['processing', StoredCardChargeStatus::PENDING],
            'contestada' => ['chargedback', StoredCardChargeStatus::PENDING],
            'desconhecido' => ['novo_status', StoredCardChargeStatus::PENDING],
            'sem status' => ['', StoredCardChargeStatus::PENDING],
            'cancelada' => ['canceled', StoredCardChargeStatus::CANCELLED],
        ];
    }

    #[DataProvider('otherStatuses')]
    public function testOnlyFailedIsRejected(string $pagarmeStatus, StoredCardChargeStatus $expected): void
    {
        $sdk = $this->sdk($this->order($pagarmeStatus));

        $this->assertSame($expected, $sdk->chargeStoredCard($this->chargeRequest())->status);
    }

    /**
     * @return array<string, array{Response|Throwable}>
     */
    public static function answersWithoutResult(): array
    {
        return [
            'timeout' => [new ConnectException('cURL error 28: timed out', new Request('POST', 'orders'))],
            'erro 500' => [new Response(500, [], 'Internal Server Error')],
            'erro 502' => [new Response(502, [], '<html>Bad Gateway</html>')],
            'corpo vazio' => [new Response(200, [], '')],
            'pedido sem cobrança' => [new Response(200, [], '{"id":"or_1","charges":[]}')],
            'erro 408' => [new Response(408, [], '')],
            'chamada com a mesma chave em aberto' => [new Response(409, [], '')],
            'erro 412' => [new Response(412, [], '')],
        ];
    }

    #[DataProvider('answersWithoutResult')]
    public function testChargeWithoutAnswerIsUnknownAndNeverRejected(Response|Throwable $answer): void
    {
        try {
            $this->sdk($answer)->chargeStoredCard($this->chargeRequest());
            $this->fail('A cobrança sem resposta precisa ser sinalizada');
        } catch (UnknownChargeResultException $e) {
            $this->assertSame(self::REFERENCE, $e->reference);
            $this->assertNull($e->getPrevious());
        }
    }

    /**
     * @return array<string, array{int}>
     */
    public static function refusedStatusCodes(): array
    {
        return [
            'requisição inválida' => [400],
            'chave recusada' => [401],
            'acesso bloqueado' => [403],
            'cartão ou cliente inexistente' => [404],
            'campo inválido' => [422],
            'limite de requisições' => [429],
        ];
    }

    #[DataProvider('refusedStatusCodes')]
    public function testRefusedRequestIsNotTreatedAsUnknown(int $statusCode): void
    {
        $sdk = $this->sdk($this->json(['message' => 'The request is invalid.'], $statusCode));

        try {
            $sdk->chargeStoredCard($this->chargeRequest());
            $this->fail('A recusa da requisição precisa chegar a quem chamou');
        } catch (PagarmeApiException $e) {
            $this->assertTrue($e->wasRefusedByApi());
            $this->assertSame($statusCode, $e->getCode());
        }
    }

    public function testFindsChargeByOurReference(): void
    {
        $sdk = $this->sdk($this->orderList([self::REFERENCE]), $this->order('paid'));

        $charge = $sdk->findChargeByReference(self::REFERENCE);

        $this->assertSame(StoredCardChargeStatus::APPROVED, $charge?->status);
        $this->assertSame(self::CHARGE_ID, $charge?->chargeId);
        $this->assertSame('/core/v5/orders', $this->requestAt(0)->getUri()->getPath());
        $this->assertSame('code=' . self::REFERENCE, $this->requestAt(0)->getUri()->getQuery());
        $this->assertSame('/core/v5/orders/or_0', $this->requestAt(1)->getUri()->getPath());
    }

    public function testReturnsNullWhenPagarmeHasNoOrderWithTheReference(): void
    {
        $this->assertNull($this->sdk($this->orderList([]))->findChargeByReference(self::REFERENCE));
    }

    /**
     * @return array<string, array{list<Response|Throwable>}>
     */
    public static function inconclusiveSearches(): array
    {
        $timeout = new ConnectException('cURL error 28: timed out', new Request('GET', 'orders'));
        $found = new Response(200, [], '{"data":[{"id":"or_1","code":"' . self::REFERENCE . '"}]}');
        $order = ['id' => 'or_1', 'code' => self::REFERENCE];

        return [
            'timeout na busca' => [[$timeout]],
            'chave recusada' => [[new Response(401, [], '')]],
            'busca não encontrada' => [[new Response(404, [], '')]],
            'resposta sem a lista' => [[new Response(200, [], '')]],
            'dois pedidos' => [[new Response(200, [], (string) json_encode(['data' => [$order, $order]]))]],
            'filtro ignorado pelo Pagar.me' => [[new Response(200, [], '{"data":[{"id":"or_1","code":"999"}]}')]],
            'pedido sem id' => [[new Response(200, [], '{"data":[{"code":"' . self::REFERENCE . '"}]}')]],
            'timeout no detalhe' => [[$found, $timeout]],
            'detalhe não encontrado' => [[$found, new Response(404, [], '')]],
            'detalhe vazio' => [[$found, new Response(200, [], '')]],
        ];
    }

    /**
     * @param list<Response|Throwable> $answers
     */
    #[DataProvider('inconclusiveSearches')]
    public function testInconclusiveSearchNeverSaysTheChargeDoesNotExist(array $answers): void
    {
        $this->expectException(UnknownChargeResultException::class);

        $this->sdk(...$answers)->findChargeByReference(self::REFERENCE);
    }

    public function testRemovesTheCardFromPagarme(): void
    {
        $sdk = $this->sdk($this->json(['id' => self::CARD_ID, 'status' => 'deleted']));

        $this->assertTrue($sdk->removeStoredCard(self::CUSTOMER_ID, self::CARD_ID));
        $this->assertSame('DELETE', $this->requestAt(0)->getMethod());
        $this->assertSame(
            '/core/v5/customers/' . self::CUSTOMER_ID . '/cards/' . self::CARD_ID,
            $this->requestAt(0)->getUri()->getPath()
        );
    }

    public function testCardThatPagarmeDoesNotHaveIsAlreadyRemoved(): void
    {
        $sdk = $this->sdk($this->json(['message' => 'Card not found.'], 404));

        $this->assertFalse($sdk->removeStoredCard(self::CUSTOMER_ID, self::CARD_ID));
    }

    public function testRemovalWithoutAnswerIsNotTreatedAsRemoved(): void
    {
        $this->expectException(PagarmeApiException::class);

        $this->sdk(new Response(500, [], ''))->removeStoredCard(self::CUSTOMER_ID, self::CARD_ID);
    }

    public function testRemovalWithoutTheCardIdNeverCallsPagarme(): void
    {
        $sdk = $this->sdk();

        try {
            $sdk->removeStoredCard(self::CUSTOMER_ID, '');
            $this->fail('Sem o id do cartão a chamada iria para outro endereço');
        } catch (DomainException) {
            $this->assertSame(0, $this->countRequests());
        }
    }

    /**
     * @return array<string, mixed>
     */
    private function sentCreditCard(): array
    {
        return $this->requestJsonAt(0)['payments'][0]['credit_card'];
    }

    private function storedCard(): Response
    {
        return $this->json([
            'id' => self::CARD_ID,
            'first_six_digits' => '400000',
            'last_four_digits' => '0010',
            'brand' => 'Visa',
            'holder_name' => 'Cliente Teste',
            'exp_month' => 12,
            'exp_year' => 2030,
            'status' => 'active',
        ]);
    }

    /**
     * @param list<string> $codes
     */
    private function orderList(array $codes): Response
    {
        $orders = [];
        foreach ($codes as $index => $code) {
            $orders[] = ['id' => 'or_' . $index, 'code' => $code];
        }

        return $this->json(['data' => $orders, 'paging' => ['total' => count($orders)]]);
    }

    /**
     * @param array<string, mixed> $transaction
     */
    private function order(string $chargeStatus, array $transaction = []): Response
    {
        return $this->json([
            'id' => self::ORDER_ID,
            'code' => self::REFERENCE,
            'charges' => [[
                'id' => self::CHARGE_ID,
                'code' => self::REFERENCE,
                'amount' => 15700,
                'status' => $chargeStatus,
                'last_transaction' => [
                    'acquirer_nsu' => '66184',
                    'acquirer_auth_code' => '890',
                    'acquirer_message' => 'Transação capturada com sucesso',
                    'acquirer_return_code' => '00',
                    'gateway_response' => ['code' => '200', 'errors' => []],
                    ...$transaction,
                ],
            ]],
        ]);
    }

    private function customer(): Customer
    {
        return new Customer(
            id: '1',
            name: 'Cliente',
            email: 'cliente@test.com',
            document: '123.456.789-00',
            phone: '11999999999',
            address: new Address('Rua A', '100', '01234567', 'Centro', 'Sao Paulo', 'SP')
        );
    }

    private function card(): CreditCard
    {
        return new CreditCard('4000000000000010', 'Cliente Teste', '12', '2030', '123');
    }

    /**
     * @param array<string, mixed> $changes
     */
    private function chargeRequest(array $changes = []): StoredCardChargeRequest
    {
        return new StoredCardChargeRequest(...[
            'reference' => self::REFERENCE,
            'amount' => 157.0,
            'customerId' => self::CUSTOMER_ID,
            'cardId' => self::CARD_ID,
            'description' => 'Anuidade 2027',
            'installments' => 3,
            ...$changes,
        ]);
    }
}
