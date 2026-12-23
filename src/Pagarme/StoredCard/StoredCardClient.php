<?php

declare(strict_types=1);

namespace PagarmeSdk\StoredCard;

use DomainException;
use PagarmeSdk\CreditCard\CreditCard;
use PagarmeSdk\Customer;
use PagarmeSdk\Exception\PagarmeApiException;
use PagarmeSdk\Exception\UnknownChargeResultException;

final class StoredCardClient
{
    public function __construct(private readonly StoredCardApi $api)
    {
    }

    /**
     * Sem resposta, pode guardar de novo: nada é cobrado e o Pagar.me devolve o mesmo cartão em vez de duplicar.
     *
     * @throws PagarmeApiException
     * @throws DomainException o Pagar.me não devolveu o cliente ou o cartão
     */
    public function storeCard(Customer $customer, #[\SensitiveParameter] CreditCard $card): StoredCard
    {
        $customerId = $this->idOf($this->api->createCustomer($customer));
        if ($customerId === '') {
            throw new DomainException('O Pagar.me não devolveu o cliente');
        }
        $stored = $this->api->createCard($customerId, $card, $customer->address);
        if ($this->idOf($stored) === '') {
            throw new DomainException('O Pagar.me não devolveu o cartão');
        }

        return StoredCard::fromResponse($customerId, $stored);
    }

    /**
     * @throws PagarmeApiException o Pagar.me não aceitou a requisição e nada foi cobrado
     * @throws UnknownChargeResultException não dá para saber se cobrou; consulte com findChargeByReference
     */
    public function chargeStoredCard(#[\SensitiveParameter] StoredCardChargeRequest $request): StoredCardCharge
    {
        try {
            $order = $this->api->createOrderOnce($request);
        } catch (PagarmeApiException $e) {
            throw $e->wasRefusedByApi() ? $e : new UnknownChargeResultException($request->reference, $e->getMessage());
        }

        return $this->toCharge($request->reference, $order);
    }

    /**
     * Devolve null só quando o Pagar.me confirma que não há pedido com a referência. Logo depois de um timeout, null
     * ainda não prova que não cobrou: o pedido pode estar sendo criado. Espere e consulte de novo.
     *
     * @throws UnknownChargeResultException a consulta não foi conclusiva
     */
    public function findChargeByReference(string $reference): ?StoredCardCharge
    {
        try {
            $orderId = $this->findOrderId($reference);

            return $orderId === null ? null : $this->toCharge($reference, $this->api->getOrder($orderId));
        } catch (PagarmeApiException $e) {
            throw new UnknownChargeResultException($reference, $e->getMessage());
        }
    }

    /**
     * Pessoas com o mesmo e-mail são o mesmo cliente no Pagar.me: remover o cartão de uma remove o da outra.
     *
     * @return bool false quando o cliente não tem esse cartão
     * @throws PagarmeApiException não dá para dizer que removeu; pode chamar de novo
     * @throws DomainException falta o cliente ou o cartão
     */
    public function removeStoredCard(string $customerId, #[\SensitiveParameter] string $cardId): bool
    {
        if (trim($customerId) === '' || trim($cardId) === '') {
            throw new DomainException('Para remover o cartão é preciso o cliente e o cartão do Pagar.me');
        }
        try {
            $this->api->deleteCard($customerId, $cardId);
        } catch (PagarmeApiException $e) {
            return $e->isNotFound() ? false : throw $e;
        }

        return true;
    }

    private function findOrderId(string $reference): ?string
    {
        $orders = $this->api->findOrdersByCode($reference)['data'] ?? null;
        if (!is_array($orders)) {
            throw new UnknownChargeResultException($reference, 'o Pagar.me não devolveu a lista de pedidos');
        }
        if ($orders === []) {
            return null;
        }
        if (count($orders) > 1 || ($orders[0]['code'] ?? null) !== $reference) {
            throw new UnknownChargeResultException($reference, 'o Pagar.me não devolveu um único pedido da referência');
        }
        $orderId = $this->idOf($orders[0]);
        if ($orderId === '') {
            throw new UnknownChargeResultException($reference, 'o Pagar.me devolveu pedido sem identificador');
        }

        return $orderId;
    }

    /**
     * @param array<string, mixed> $order
     */
    private function toCharge(string $reference, array $order): StoredCardCharge
    {
        $charge = (array) ($order['charges'][0] ?? []);
        if ($this->idOf($charge) === '') {
            throw new UnknownChargeResultException($reference, 'o Pagar.me não devolveu os dados da cobrança');
        }

        return StoredCardCharge::fromOrder($order, $charge);
    }

    /**
     * @param array<string, mixed> $resource
     */
    private function idOf(array $resource): string
    {
        return is_string($resource['id'] ?? null) ? $resource['id'] : '';
    }
}
