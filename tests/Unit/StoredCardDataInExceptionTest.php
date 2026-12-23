<?php

declare(strict_types=1);

namespace PagarmeSdk\Tests\Unit;

use Closure;
use DomainException;
use GuzzleHttp\Exception\ConnectException;
use GuzzleHttp\Exception\TransferException;
use GuzzleHttp\Psr7\Request;
use GuzzleHttp\Psr7\Response;
use PagarmeSdk\CreditCard\CreditCard;
use PagarmeSdk\Customer;
use PagarmeSdk\Exception\PagarmeApiException;
use PagarmeSdk\Pagarme;
use PagarmeSdk\StoredCard\StoredCardChargeRequest;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\RequiresPhp;
use Throwable;

final class StoredCardDataInExceptionTest extends SdkTestCase
{
    private const CARD_NUMBER = '4000000000000010';
    private const SECURITY_CODE = '987';
    private const API_KEY = 'sk_test_chave';

    /**
     * @return array<string, array{Closure(Pagarme): mixed, list<Response>}>
     */
    public static function callsWithCardData(): array
    {
        $card = new CreditCard(self::CARD_NUMBER, 'Cliente Teste', '12', '2030', self::SECURITY_CODE);

        return [
            'guardar cartão' => [
                static fn (Pagarme $sdk) => $sdk->storeCard(new Customer('1', 'Cliente', 'cliente@test.com'), $card),
                [new Response(200, [], '{"id":"cus_1"}')],
            ],
            'cobrar cartão salvo' => [
                static fn (Pagarme $sdk) => $sdk->chargeStoredCard(new StoredCardChargeRequest(
                    reference: '2212202619524513441',
                    amount: 157.0,
                    customerId: 'cus_1',
                    cardId: 'card_1',
                    description: 'Anuidade 2027',
                    securityCode: self::SECURITY_CODE
                )),
                [],
            ],
        ];
    }

    /**
     * @param Closure(Pagarme): mixed $call
     * @param list<Response> $before
     */
    #[DataProvider('callsWithCardData')]
    public function testCardThatPagarmeRepeatsInTheErrorDoesNotReachTheMessage(Closure $call, array $before): void
    {
        $error = $this->errorOf($call, [...$before, $this->answerThatRepeatsTheCard()]);

        $this->assertSame('Pagar.me 422: Invalid. | card: Expired.', $error->getMessage());
        $this->assertSame($error->getMessage(), $error->getPrevious()?->getMessage());
    }

    /**
     * @param Closure(Pagarme): mixed $call
     * @param list<Response> $before
     */
    #[DataProvider('callsWithCardData')]
    public function testCauseKeepsTheTypeButNotTheRequest(Closure $call, array $before): void
    {
        $cause = $this->errorOf($call, [...$before, $this->answerThatRepeatsTheCard()])->getPrevious();

        $this->assertInstanceOf(TransferException::class, $cause);
        $this->assertFalse(method_exists($cause, 'getRequest'));
        $this->assertNull($cause->getPrevious());
    }

    /**
     * @param Closure(Pagarme): mixed $call
     * @param list<Response> $before
     */
    #[RequiresPhp('>= 8.2')]
    #[DataProvider('callsWithCardData')]
    public function testTraceDoesNotShowTheCard(Closure $call, array $before): void
    {
        $original = (string) ini_set('zend.exception_ignore_args', '0');
        $error = $this->errorOf($call, [...$before, $this->answerThatRepeatsTheCard()]);
        ini_set('zend.exception_ignore_args', $original);
        $text = $this->argumentsOfTheSdk($error) . $this->argumentsOfTheSdk($error->getPrevious());

        $this->assertStringNotContainsString(self::CARD_NUMBER, $text);
        $this->assertStringNotContainsString(self::SECURITY_CODE, $text);
        $this->assertStringNotContainsString(self::API_KEY, $text);
    }

    #[RequiresPhp('>= 8.2')]
    public function testRefusedChargeDoesNotShowTheSecurityCode(): void
    {
        $original = (string) ini_set('zend.exception_ignore_args', '0');
        try {
            new StoredCardChargeRequest(
                reference: '2212202619524513441',
                amount: 157.0,
                customerId: 'cus_1',
                cardId: 'card_1',
                description: 'Anuidade 2027',
                installments: 0,
                securityCode: self::SECURITY_CODE
            );
            $this->fail('A cobrança sem parcela precisa ser recusada');
        } catch (DomainException $e) {
            $this->assertStringNotContainsString(self::SECURITY_CODE, $this->argumentsOfTheSdk($e));
        } finally {
            ini_set('zend.exception_ignore_args', $original);
        }
    }

    /**
     * @return array<string, array{Response|Throwable, string}>
     */
    public static function answersWithoutReason(): array
    {
        return [
            'página de erro' => [new Response(502, [], '<html>4000000000000010</html>'), 'Pagar.me 502'],
            'sem corpo' => [new Response(500, [], ''), 'Pagar.me 500'],
            'timeout' => [
                new ConnectException('cURL error 28: timed out', new Request('DELETE', 'customers')),
                'cURL error 28: timed out',
            ],
        ];
    }

    #[DataProvider('answersWithoutReason')]
    public function testUnknownAnswerIsNotCopiedToTheMessage(Response|Throwable $answer, string $expected): void
    {
        $error = $this->errorOf(
            static fn (Pagarme $sdk): bool => $sdk->removeStoredCard('cus_1', 'card_1'),
            [$answer]
        );

        $this->assertSame($expected, $error->getMessage());
        $this->assertFalse($error->wasRefusedByApi());
    }

    public function testErrorThatPagarmeDoesNotTieToAFieldShowsOnlyTheReason(): void
    {
        $error = $this->errorOf(
            static fn (Pagarme $sdk): bool => $sdk->removeStoredCard('cus_1', 'card_1'),
            [$this->json(['message' => 'The request is invalid.', 'errors' => ['' => ['Card expired.']]], 422)]
        );

        $this->assertSame('Pagar.me 422: The request is invalid. | Card expired.', $error->getMessage());
    }

    /**
     * O exemplo de erro da documentação do Pagar.me traz a requisição de volta, com o número e o CVV.
     */
    private function answerThatRepeatsTheCard(): Response
    {
        return $this->json([
            'message' => 'Invalid.',
            'errors' => ['card' => ['Expired.']],
            'request' => ['number' => self::CARD_NUMBER, 'cvv' => self::SECURITY_CODE],
        ], 422);
    }

    private function argumentsOfTheSdk(?Throwable $error): string
    {
        $calls = array_filter(
            $error?->getTrace() ?? [],
            static fn (array $frame): bool => str_starts_with($frame['class'] ?? '', 'PagarmeSdk\\')
                && !str_starts_with($frame['class'] ?? '', 'PagarmeSdk\\Tests\\')
        );
        $this->assertNotEmpty($calls);

        return print_r(array_column($calls, 'args'), true);
    }

    /**
     * @param Closure(Pagarme): mixed $call
     * @param list<Response|Throwable> $answers
     */
    private function errorOf(Closure $call, array $answers): PagarmeApiException
    {
        try {
            $call($this->sdk(...$answers));
        } catch (PagarmeApiException $e) {
            return $e;
        }
        $this->fail('A chamada precisa falhar');
    }
}
