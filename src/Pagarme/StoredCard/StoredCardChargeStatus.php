<?php

declare(strict_types=1);

namespace PagarmeSdk\StoredCard;

/**
 * PENDING não encerra a tentativa: a cobrança ainda pode ser aprovada e não libera outra.
 */
enum StoredCardChargeStatus: string
{
    case APPROVED = 'approved';
    case REJECTED = 'rejected';
    case PENDING = 'pending';
    case CANCELLED = 'cancelled';

    public static function fromPagarme(string $chargeStatus): self
    {
        return match ($chargeStatus) {
            'paid' => self::APPROVED,
            'failed' => self::REJECTED,
            'canceled' => self::CANCELLED,
            default => self::PENDING,
        };
    }
}
