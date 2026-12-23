# SDK PHP Pagar.me

SDK de integração com Pagar.me v5 para Boleto, Pix, Cartão de Crédito, consulta de transações e parser de webhook.

## Funcionalidades

- Pix: geração, consulta de status e payload copia-e-cola
- Cartão de crédito: criação de cobrança e parcelamento
- Cartão salvo: guardar, cobrar sem digitar de novo, consultar pela nossa referência e remover
- Boleto: emissão e consulta de dados
- Consulta de transação por `order_id` / `charge_id`
- Mapeamento de status de pagamento
- Parser de webhook de liquidação
- Split de pagamento via `recipient_id`

## Requisitos

- PHP >= 8.1
- Guzzle HTTP
- Docker, para o fluxo local deste projeto

## Instalação

```bash
composer require devsitarget/sdk-pagarme-php
```

Para desenvolvimento local:

```bash
make build
make up
make install
```

## Configuração

```php
<?php

use PagarmeSdk\Environment;
use PagarmeSdk\Pagarme;
use PagarmeSdk\Store;

$store = new Store(
    apiKey: 'SUA_SECRET_KEY',
    environment: Environment::sandbox()
);

$pagarme = new Pagarme($store);
```

> A API v5 do Pagar.me usa a mesma URL para sandbox e produção. O comportamento depende da chave informada.

## Cliente

```php
<?php

use PagarmeSdk\Address;
use PagarmeSdk\Customer;

$customer = new Customer(
    id: '123',
    name: 'Cliente',
    email: 'cliente@exemplo.com',
    document: '12345678900',
    phone: '11999999999',
    address: new Address(
        street: 'Rua A',
        number: '100',
        zipCode: '01234567',
        neighborhood: 'Centro',
        city: 'Sao Paulo',
        state: 'SP'
    )
);
```

## Pix

```php
<?php

use PagarmeSdk\Pix\PixRequest;

$pixResponse = $pagarme->createPixCharge(new PixRequest(
    amount: 120.50,
    currency: 'BRL',
    customer: $customer,
    description: 'Pedido 123',
    number: '123',
    metadata: [
        'expires_in' => 3600,
    ]
));

echo $pixResponse->pixCopyPaste;
```

## Cartão De Crédito

```php
<?php

use PagarmeSdk\CreditCard\CreditCard;
use PagarmeSdk\CreditCard\CreditCardRequest;

$cardResponse = $pagarme->createCreditCardPayment(new CreditCardRequest(
    amount: 150.00,
    currency: 'BRL',
    customer: $customer,
    creditCard: new CreditCard(
        number: '4111111111111111',
        holderName: 'Cliente Teste',
        expirationMonth: '12',
        expirationYear: '2030',
        securityCode: '123'
    ),
    installments: 3,
    description: 'Pedido 123',
    number: '123'
));

echo $cardResponse->status->value;
```

## Cartão Salvo

O número do cartão nunca volta do SDK. Guarde só o que `StoredCard` devolve. Guardar são duas chamadas ao Pagar.me, com
limite de 10 segundos cada; as outras seguem o limite de 30.

```php
<?php

use PagarmeSdk\Exception\UnknownChargeResultException;
use PagarmeSdk\StoredCard\StoredCardChargeRequest;
use PagarmeSdk\StoredCard\StoredCardRecurrence;

// 1. Guardar no Pagar.me, depois do aceite da pessoa
$storedCard = $pagarme->storeCard($customer, $creditCard);

// 2. Cobrar: a referência é o nosso número da venda, um por tentativa
try {
    $charge = $pagarme->chargeStoredCard(new StoredCardChargeRequest(
        reference: '2212202610153012345',
        amount: 157.00,
        customerId: $storedCard->customerId,
        cardId: $storedCard->cardId,
        description: 'Anuidade 2027',
        securityCode: '123', // só quando a pessoa acabou de digitar
        recurrence: StoredCardRecurrence::first() // só quando a pessoa autorizou as próximas cobranças
    ));
} catch (UnknownChargeResultException $e) {
    // 3. Sem resposta: consultar, nunca cobrar de novo
    $charge = $pagarme->findChargeByReference($e->reference);
}
if ($charge === null) {
    return; // cobrança não encontrada: não há como ligar as próximas
}

// 4. Cobrança automática, ligada à primeira compra
$next = $pagarme->chargeStoredCard(new StoredCardChargeRequest(
    reference: '2212202710153012345',
    amount: 169.00,
    customerId: $storedCard->customerId,
    cardId: $storedCard->cardId,
    description: 'Anuidade 2028',
    recurrence: StoredCardRecurrence::next($charge->chargeId)
));

// 5. Remover quando a pessoa pedir
$pagarme->removeStoredCard($storedCard->customerId, $storedCard->cardId);
```

| Situação | O que o SDK faz |
|---|---|
| Aprovada, recusada, pendente ou cancelada | Devolve `StoredCardCharge` com o `status` |
| O Pagar.me não aceitou a requisição (400, 401, 403, 404, 422 ou 429) | Lança `PagarmeApiException`; nada foi cobrado |
| Timeout, chamada igual em aberto (409), qualquer outro erro ou resposta incompleta | Lança `UnknownChargeResultException`; consulte pela referência |

Observações:
- A referência vai também como [`Idempotency-key`](https://docs.pagar.me/docs/o-que-%C3%A9): por 24 horas (5 minutos no sandbox), repetir a chamada devolve o mesmo pedido em vez de cobrar de novo, mesmo que o valor seja outro.
- Só `REJECTED` ou `CANCELLED` liberam nova tentativa, com outra referência. `PENDING` não é recusa: consulte de novo.
- Deixe desligada a [retentativa offline](https://docs.pagar.me/docs/retentativa-autom%C3%A1tica) no painel do Pagar.me: com ela, uma cobrança recusada pode ser aprovada horas depois, quando a pessoa já pagou de outro jeito.
- O Pagar.me [identifica o cliente pelo e-mail](https://docs.pagar.me/reference/criar-cliente-1): duas pessoas com o mesmo e-mail viram um cliente só. Guardar o cartão da segunda troca o nome e o documento da primeira no Pagar.me e, se for o mesmo cartão, remover o de uma remove o da outra.
- O corpo do erro do Pagar.me traz a requisição de volta, e o [exemplo da documentação](https://docs.pagar.me/reference/criar-cart%C3%A3o) mostra nela o número e o CVV (no sandbox eles não vieram). `PagarmeApiException` leva só a mensagem e os erros, sem a requisição e sem esse corpo. Quando o Pagar.me não responde, leva o código e o motivo do cURL, sem o endereço chamado, que traz os ids do cliente e do cartão.
- Cobrança recorrente é sempre em uma parcela e só a primeira leva CVV.
- O CVV vai em `credit_card.card.cvv`, junto com o `card_id`. A documentação não trata disso, mas o sandbox confere: com o mesmo cartão, `123` aprova e `612` recusa, como diz o [simulador](https://docs.pagar.me/docs/simulador-psp).
- Para tentar de novo depois de uma recusa, use outra referência: com a mesma, o Pagar.me devolve a recusa anterior.

## Boleto

```php
<?php

use DateTime;
use PagarmeSdk\Bank\BankRequest;

$bankResponse = $pagarme->generateBank(new BankRequest(
    amount: 100.00,
    currency: 'BRL',
    customer: $customer,
    description: 'Pedido 123',
    dueDate: new DateTime('2026-03-10'),
    number: '123'
));

echo $bankResponse->url;
```

## Consultas

```php
<?php

// Aceita orderId (or_...) ou chargeId (ch_...)
$order = $pagarme->getTransactionById('or_123');
$status = $pagarme->checkPaymentStatus('ch_123');
$bankData = $pagarme->getBankData('ch_123');
$pixData = $pagarme->checkPixStatus('ch_123');
$pixPayload = $pagarme->getPixPayload('or_123');
```

## Webhook

```php
<?php

$parsed = Pagarme::parseSettlementWebhook($payload);

// Campos principais:
// tid, transactionId, tokenTransaction, paymentMethodCode,
// statusCode, lowDate, occurrenceDate, authorizationCode, nsu
```

## Split

As requests aceitam `affiliates` com objetos `BillAffiliate`. No Pagar.me, o split usa `recipient_id`.

```php
<?php

use PagarmeSdk\BillAffiliate;
use PagarmeSdk\Pix\PixRequest;

$pixResponse = $pagarme->createPixCharge(new PixRequest(
    amount: 120.50,
    currency: 'BRL',
    customer: $customer,
    description: 'Pedido com split',
    number: '123',
    affiliates: [
        new BillAffiliate(recipientId: 'rp_123', percentage: 50),
        new BillAffiliate(recipientId: 'rp_456', commissionAmount: 10.00),
    ]
));
```

## Docker

```bash
make build
make up
make install
make test
make phpstan
make cs-check
```

Para criar o arquivo `.env` local:

```bash
make setup-env
```

## Testes

```bash
composer test
```

Ou pelo Docker:

```bash
make test
```

## Observações

- Valores monetários devem ser informados em reais no SDK. O payload enviado ao Pagar.me converte para centavos.
- `Environment::sandbox()` e `Environment::production()` usam a mesma base URL da API v5.
- O `Store` recebe a secret key do Pagar.me em `apiKey`.
- A pasta `Pagarme-exemple` foi mantida como referência da integração original.
