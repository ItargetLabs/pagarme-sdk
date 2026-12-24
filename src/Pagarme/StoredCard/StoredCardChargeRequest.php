<?php

declare(strict_types=1);

namespace PagarmeSdk\StoredCard;

use DomainException;
use PagarmeSdk\BillAffiliate;

final class StoredCardChargeRequest
{
    private const VALID_REFERENCE = '/^[A-Za-z0-9]{1,52}\z/';

    /**
     * @param string $reference nosso número da venda, único por tentativa; também é a chave que impede cobrar em dobro
     * @param float $amount valor em reais
     * @param list<BillAffiliate> $affiliates
     * @param string|null $securityCode só quando a pessoa acabou de digitar; nunca pode ser guardado
     * @param StoredCardRecurrence|null $recurrence nulo na compra avulsa
     */
    public function __construct(
        public readonly string $reference,
        public readonly float $amount,
        public readonly string $customerId,
        public readonly string $cardId,
        public readonly string $description,
        public readonly int $installments = 1,
        public readonly array $affiliates = [],
        #[\SensitiveParameter]
        public readonly ?string $securityCode = null,
        public readonly ?StoredCardRecurrence $recurrence = null
    ) {
        $problem = $this->problem();
        if ($problem !== null) {
            throw new DomainException($problem);
        }
    }

    /**
     * @return array<string, mixed>
     */
    public function toOrderPayload(): array
    {
        return [
            'code' => $this->reference,
            'closed' => true,
            'customer_id' => $this->customerId,
            'items' => [[
                'amount' => $this->amountInCents(),
                'description' => $this->description,
                'quantity' => 1,
                'code' => $this->reference,
            ]],
            'payments' => [$this->payment()],
        ];
    }

    private function problem(): ?string
    {
        return match (true) {
            preg_match(self::VALID_REFERENCE, $this->reference) !== 1
                => 'A referência da cobrança aceita de 1 a 52 letras e números',
            trim($this->customerId) === '' => 'A cobrança precisa do cliente do Pagar.me',
            trim($this->cardId) === '' => 'A cobrança precisa do cartão salvo',
            $this->amountInCents() <= 0 => 'O valor da cobrança precisa ser maior que zero',
            $this->installments < 1 => 'A cobrança precisa de pelo menos uma parcela',
            $this->recurrence !== null && $this->installments > 1 => 'A cobrança recorrente não pode ser parcelada',
            $this->recurrence?->isFirst() === false && $this->securityCode !== null
                => 'A cobrança automática não leva CVV: a pessoa não está presente para digitar',
            default => null,
        };
    }

    private function amountInCents(): int
    {
        return (int) round($this->amount * 100);
    }

    /**
     * @return array<string, mixed>
     */
    private function payment(): array
    {
        $split = array_map(
            static fn (BillAffiliate $affiliate): array => $affiliate->toArray(),
            $this->affiliates
        );

        return [
            'payment_method' => 'credit_card',
            'credit_card' => [
                'installments' => $this->installments,
                'card_id' => $this->cardId,
                ...$this->securityCode === null ? [] : ['card' => ['cvv' => $this->securityCode]],
                ...$this->recurrence?->toArray() ?? [],
            ],
            ...$split === [] ? [] : ['split' => $split],
        ];
    }
}
