<?php

declare(strict_types=1);

namespace PagarmeSdk\StoredCard;

/**
 * Cartão guardado no Pagar.me: as referências para cobrar e o que pode aparecer na tela.
 */
final class StoredCard
{
    private function __construct(
        public readonly string $cardId,
        public readonly string $customerId,
        public readonly string $brand,
        public readonly string $lastFourDigits,
        public readonly string $holderName,
        public readonly int $expirationMonth,
        public readonly int $expirationYear
    ) {
    }

    /**
     * @param array<string, mixed> $card cartão devolvido pelo Pagar.me
     */
    public static function fromResponse(string $customerId, array $card): self
    {
        return new self(
            cardId: (string) $card['id'],
            customerId: $customerId,
            brand: (string) ($card['brand'] ?? ''),
            lastFourDigits: (string) ($card['last_four_digits'] ?? ''),
            holderName: (string) ($card['holder_name'] ?? ''),
            expirationMonth: (int) ($card['exp_month'] ?? 0),
            expirationYear: (int) ($card['exp_year'] ?? 0)
        );
    }
}
