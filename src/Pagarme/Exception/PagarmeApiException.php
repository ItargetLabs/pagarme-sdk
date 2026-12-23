<?php

declare(strict_types=1);

namespace PagarmeSdk\Exception;

use GuzzleHttp\Exception\TransferException;
use RuntimeException;

/**
 * Erro numa chamada à API do Pagar.me. O código é o status HTTP, ou o do cURL quando não houve resposta.
 */
final class PagarmeApiException extends RuntimeException
{
    private const NOT_FOUND = 404;

    /** Códigos que o Pagar.me documenta como requisição não processada. Fora da lista, o resultado é desconhecido. */
    private const REFUSED = [400, 401, 403, self::NOT_FOUND, 422, 429];

    public function __construct(string $message, int $code, TransferException $previous)
    {
        parent::__construct($message, $code, $previous);
    }

    /**
     * O Pagar.me respondeu que não aceitou a requisição, então nada foi processado.
     */
    public function wasRefusedByApi(): bool
    {
        return in_array($this->getCode(), self::REFUSED, true);
    }

    public function isNotFound(): bool
    {
        return $this->getCode() === self::NOT_FOUND;
    }
}
