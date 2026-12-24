<?php

declare(strict_types=1);

namespace PagarmeSdk\StoredCard;

use DomainException;

/**
 * Posição da cobrança na recorrência: a primeira, feita pela própria pessoa, ou uma das seguintes, automáticas.
 */
final class StoredCardRecurrence
{
    private function __construct(private readonly ?string $firstChargeId)
    {
    }

    /**
     * Compra em que a pessoa autoriza as próximas cobranças.
     */
    public static function first(): self
    {
        return new self(null);
    }

    /**
     * @param string $firstChargeId chargeId da primeira compra; depois de trocar cartão ou valor, o da compra seguinte
     */
    public static function next(string $firstChargeId): self
    {
        if (trim($firstChargeId) === '') {
            throw new DomainException('A cobrança recorrente precisa do identificador da primeira compra');
        }

        return new self($firstChargeId);
    }

    public function isFirst(): bool
    {
        return $this->firstChargeId === null;
    }

    /**
     * @return array<string, mixed>
     */
    public function toArray(): array
    {
        if ($this->firstChargeId === null) {
            return ['recurrence_cycle' => 'first'];
        }

        return ['recurrence_cycle' => 'subsequent', 'payment_origin' => ['charge_id' => $this->firstChargeId]];
    }
}
