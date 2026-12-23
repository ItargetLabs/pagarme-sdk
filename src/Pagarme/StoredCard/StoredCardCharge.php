<?php

declare(strict_types=1);

namespace PagarmeSdk\StoredCard;

final class StoredCardCharge
{
    private const REFUSED_BY_ANTIFRAUD = 'reproved';

    /**
     * @param string $chargeId identificador para estorno, webhook e próximas cobranças da recorrência
     * @param string $reference nosso número da venda; confira com o que foi pedido, assim como o valor
     * @param float $amount valor em reais
     */
    private function __construct(
        public readonly string $chargeId,
        public readonly string $orderId,
        public readonly string $reference,
        public readonly float $amount,
        public readonly StoredCardChargeStatus $status,
        public readonly ?string $nsu,
        public readonly ?string $authorizationCode,
        public readonly ?string $responseCode,
        public readonly ?string $message
    ) {
    }

    /**
     * @param array<string, mixed> $order pedido devolvido pelo Pagar.me
     * @param array<string, mixed> $charge cobrança do pedido
     */
    public static function fromOrder(array $order, array $charge): self
    {
        $transaction = (array) ($charge['last_transaction'] ?? []);
        $answer = self::answer($transaction);

        return new self(
            chargeId: (string) $charge['id'],
            orderId: (string) ($order['id'] ?? ''),
            reference: (string) ($order['code'] ?? ''),
            amount: (int) ($charge['amount'] ?? 0) / 100,
            status: StoredCardChargeStatus::fromPagarme((string) ($charge['status'] ?? '')),
            nsu: self::text($transaction, 'acquirer_nsu'),
            authorizationCode: self::text($transaction, 'acquirer_auth_code'),
            responseCode: $answer['code'],
            message: $answer['message']
        );
    }

    /**
     * Quando o antifraude recusa, o adquirente já tinha aprovado: o código e o texto dele diriam que deu certo.
     *
     * @param array<string, mixed> $transaction
     * @return array{code: string|null, message: string|null}
     */
    private static function answer(array $transaction): array
    {
        if (($transaction['antifraud_response']['status'] ?? null) === self::REFUSED_BY_ANTIFRAUD) {
            return ['code' => null, 'message' => 'Recusada pelo antifraude do Pagar.me'];
        }
        $gatewayErrors = (array) ($transaction['gateway_response']['errors'] ?? []);

        return [
            'code' => self::text($transaction, 'acquirer_return_code'),
            'message' => self::text($transaction, 'acquirer_message')
                ?? self::text((array) ($gatewayErrors[0] ?? []), 'message'),
        ];
    }

    /**
     * @param array<array-key, mixed> $fields
     */
    private static function text(array $fields, string $name): ?string
    {
        $value = $fields[$name] ?? null;

        return is_scalar($value) && (string) $value !== '' ? (string) $value : null;
    }
}
