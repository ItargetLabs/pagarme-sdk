<?php

declare(strict_types=1);

namespace PagarmeSdk\StoredCard;

use Exception;
use GuzzleHttp\Exception\ConnectException;
use GuzzleHttp\Exception\RequestException;
use GuzzleHttp\Exception\TransferException;
use PagarmeSdk\Address;
use PagarmeSdk\CreditCard\CreditCard;
use PagarmeSdk\Customer;
use PagarmeSdk\Exception\PagarmeApiException;
use PagarmeSdk\PagarmeBaseClient;
use Psr\Http\Message\ResponseInterface;

/**
 * Chamadas ao Pagar.me usadas pelo StoredCardClient, que é quem diz se a cobrança aconteceu. Não use direto.
 *
 * @internal
 */
final class StoredCardApi extends PagarmeBaseClient
{
    /** Guardar um cartão são duas chamadas seguidas, com a pessoa esperando na tela. */
    private const STORE_TIMEOUT_IN_SECONDS = 10;

    /**
     * O Pagar.me identifica o cliente pelo e-mail: se já existir um com o mesmo, atualiza os dados dele.
     *
     * @return array<string, mixed>
     * @throws PagarmeApiException
     */
    public function createCustomer(Customer $customer): array
    {
        return $this->request('POST', 'customers', [
            'json' => $this->buildCustomerPayload($customer),
            'timeout' => self::STORE_TIMEOUT_IN_SECONDS,
        ]);
    }

    /**
     * @return array<string, mixed>
     * @throws PagarmeApiException
     */
    public function createCard(
        string $customerId,
        #[\SensitiveParameter]
        CreditCard $card,
        ?Address $billingAddress
    ): array {
        return $this->request('POST', $this->cardsPath($customerId), [
            'json' => $this->buildCardPayload($card, $billingAddress),
            'timeout' => self::STORE_TIMEOUT_IN_SECONDS,
        ]);
    }

    /**
     * @throws PagarmeApiException
     */
    public function deleteCard(string $customerId, #[\SensitiveParameter] string $cardId): void
    {
        $this->request('DELETE', $this->cardsPath($customerId) . '/' . rawurlencode($cardId));
    }

    /**
     * @return array<string, mixed>
     * @throws PagarmeApiException
     */
    public function createOrderOnce(#[\SensitiveParameter] StoredCardChargeRequest $request): array
    {
        return $this->request('POST', 'orders', [
            'json' => $request->toOrderPayload(),
            'headers' => ['Idempotency-key' => $request->reference],
        ]);
    }

    /**
     * @return array<string, mixed>
     * @throws PagarmeApiException
     */
    public function findOrdersByCode(string $code): array
    {
        return $this->request('GET', 'orders', ['query' => ['code' => $code]]);
    }

    /**
     * @return array<string, mixed>
     * @throws PagarmeApiException
     */
    public function getOrder(string $orderId): array
    {
        return $this->request('GET', 'orders/' . rawurlencode($orderId));
    }

    /**
     * @param array<string, mixed> $options
     * @return array<string, mixed>
     * @throws PagarmeApiException
     */
    protected function request(
        string $method,
        #[\SensitiveParameter]
        string $path,
        #[\SensitiveParameter]
        array $options = []
    ): array {
        try {
            return parent::request($method, $path, $options);
        } catch (Exception $exception) {
            throw $this->withoutCardData($exception);
        }
    }

    private function cardsPath(string $customerId): string
    {
        return 'customers/' . rawurlencode($customerId) . '/cards';
    }

    /**
     * A exceção original leva a requisição, e o corpo do erro do Pagar.me a traz de volta: o exemplo da documentação
     * mostra o número do cartão e o CVV. Só a mensagem e os erros passam adiante. O tipo da causa é mantido para quem
     * classifica o erro por ela.
     */
    private function withoutCardData(#[\SensitiveParameter] Exception $exception): PagarmeApiException
    {
        $cause = $exception->getPrevious();
        $response = $cause instanceof RequestException ? $cause->getResponse() : null;

        return match (true) {
            $response !== null => $this->apiException($this->reason($response), $response->getStatusCode()),
            $cause instanceof ConnectException,
            $cause instanceof RequestException => $this->withoutAnswer($cause->getHandlerContext()),
            default => $this->apiException($exception->getMessage(), 0),
        };
    }

    /**
     * A mensagem do Guzzle termina com o endereço chamado, que traz os ids do cliente e do cartão. O código e o motivo
     * do cURL vêm à parte, e faltam quando a falha foi antes de ele ser chamado.
     *
     * @param array<string, mixed> $curl
     */
    private function withoutAnswer(#[\SensitiveParameter] array $curl): PagarmeApiException
    {
        $errno = (int) ($curl['errno'] ?? 0);
        $message = isset($curl['error'])
            ? sprintf('cURL error %d: %s', $errno, $curl['error'])
            : 'Pagar.me sem resposta';

        return $this->apiException($message, $errno);
    }

    private function apiException(string $message, int $code): PagarmeApiException
    {
        return new PagarmeApiException($message, $code, new TransferException($message, $code));
    }

    private function reason(#[\SensitiveParameter] ResponseInterface $response): string
    {
        $body = (array) json_decode((string) $response->getBody(), true);
        $reasons = is_string($body['message'] ?? null) ? [$body['message']] : [];
        foreach ((array) ($body['errors'] ?? []) as $field => $messages) {
            $reasons[] = ltrim($field . ': ' . implode(' ', array_filter((array) $messages, is_string(...))), ': ');
        }

        return rtrim('Pagar.me ' . $response->getStatusCode() . ': ' . implode(' | ', $reasons), ': ');
    }
}
