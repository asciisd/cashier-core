<?php

declare(strict_types=1);

namespace Asciisd\CashierCore\Drivers\Heropayment;

use Asciisd\CashierCore\Support\PspHttp;
use Illuminate\Http\Client\Response;

class HeropaymentClient
{
    /**
     * Heropayment re-serializes the parsed request body with `JSON.stringify()`
     * before recomputing the signature, so the signed payload must match Node's
     * output exactly: no escaped forward slashes, no \uXXXX escapes. PHP's
     * default `json_encode()` escapes both and yields a 401 "Invalid signature".
     */
    private const JSON_FLAGS = JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE;

    private const ORDER_PAGE_SIZE = 50;

    public function __construct(
        private readonly string $baseUrl,
        private readonly string $apiKey,
        private readonly string $apiSecret,
    ) {}

    /**
     * Build a client from a `cashier-core.connections.heropayment` config array.
     *
     * @param  array<string, mixed>  $config
     */
    public static function fromConfig(array $config): self
    {
        return new self(
            baseUrl: rtrim((string) ($config['base_url'] ?? 'https://api.heropayments.io'), '/'),
            apiKey: (string) ($config['api_key'] ?? ''),
            apiSecret: (string) ($config['api_secret'] ?? ''),
        );
    }

    /**
     * Supported currencies. Networks are encoded in the ticker itself
     * (`usdttrc20` vs `usdterc20`), so this doubles as the network list.
     *
     * @return list<array<string, mixed>>
     */
    public function getCurrencies(bool $fiat = false): array
    {
        $payload = $this->getSigned('/v2/currencies'.($fiat ? '?fiat=true' : ''));

        return is_array($payload) ? array_values($payload) : [];
    }

    /**
     * Spot exchange rate. `rate` is the amount of $to per 1 unit of $from.
     * The quote is indicative — there is no rate lock or expiry.
     *
     * @return array<string, mixed>|null
     */
    public function getRate(string $from, string $to, string $transactionType = 'deposit'): ?array
    {
        return $this->getSigned('/v2/rate?'.http_build_query([
            'currencyFrom' => $from,
            'currencyTo' => $to,
            'transactionType' => $transactionType,
        ]));
    }

    /**
     * Minimum deposit/withdrawal amounts. Pass $currency for a single ticker
     * (amount in that ticker), or $baseCurrency for every ticker priced in fiat.
     * With neither, returns the bulk list in native units.
     *
     * @return array<string, mixed>|list<array<string, mixed>>|null
     */
    public function getMinAmount(?string $currency = null, ?string $baseCurrency = null): ?array
    {
        $query = array_filter([
            'currency' => $currency,
            'baseCurrency' => $baseCurrency,
        ], fn ($value) => $value !== null && $value !== '');

        return $this->getSigned('/v2/min-amount'.($query === [] ? '' : '?'.http_build_query($query)));
    }

    /**
     * Blockchain fees for every ticker, as `{networkfee, ticker, type}` rows
     * where type is `deposit` or `withdrawal`.
     *
     * NOTE: the vendor docs describe `networkfee` as "USDT equivalent", but the
     * live values read as native currency units (btc returns 0.000007, which is
     * ~$0.75 as BTC and meaningless as USDT). {@see HeropaymentQuoteService} treats
     * them as native units. Confirm with Heropayments before showing the converted
     * figure to customers.
     *
     * @return list<array<string, mixed>>
     */
    public function getNetworkFees(): array
    {
        $payload = $this->getSigned('/v2/network-fees');

        return is_array($payload) ? array_values($payload) : [];
    }

    /**
     * Create a hosted invoice (payment widget). Returns `invoiceUrl` for redirect.
     *
     * @param  array<string, mixed>  $body
     * @return array<string, mixed>
     */
    public function createInvoice(array $body): array
    {
        return $this->postSigned('/v2/invoices', $body);
    }

    /**
     * Create an API deposit (returns a deposit address instead of a widget URL).
     *
     * @param  array<string, mixed>  $body
     * @return array<string, mixed>
     */
    public function createPayment(array $body): array
    {
        return $this->postSigned('/v2/payments', $body);
    }

    /**
     * Payment status by Heropayment payment id.
     *
     * @return array<string, mixed>|null
     */
    public function getPayment(string $paymentId): ?array
    {
        return $this->getSigned("/v2/payments/{$paymentId}");
    }

    /**
     * One page of payments created with this API key, newest first.
     * Filters: limit, offset, status, transactionType, externalOrderId,
     * customerId, payAddress, dateFrom, dateTo. Null on any non-2xx.
     *
     * @param  array<string, scalar>  $query
     * @return array{count: int, items: list<array<string, mixed>>}|null
     */
    public function listPayments(array $query = []): ?array
    {
        $query = array_filter($query, fn ($value) => $value !== null && $value !== '');
        $payload = $this->getSigned('/v2/payments'.($query === [] ? '' : '?'.http_build_query($query)));

        if (! is_array($payload)) {
            return null;
        }

        return [
            'count' => (int) ($payload['count'] ?? 0),
            'items' => array_values(is_array($payload['items'] ?? null) ? $payload['items'] : []),
        ];
    }

    /**
     * The payment opened for our external order id, or null when none is
     * found or the request fails.
     *
     * Read from the filtered list: the documented `/v2/payments/order/{id}`
     * does not exist in production and answers 404 for every order. Repeat
     * payments to the same address share the order id and are listed newest
     * first, so the original is picked by its `sequence`.
     *
     * @return array<string, mixed>|null
     */
    public function getPaymentByOrderId(string $orderId): ?array
    {
        $offset = 0;

        do {
            $page = $this->listPayments([
                'externalOrderId' => $orderId,
                'limit' => self::ORDER_PAGE_SIZE,
                'offset' => $offset,
            ]);

            foreach ($page['items'] ?? [] as $payment) {
                if (($payment['externalOrderId'] ?? null) === $orderId
                    && strtolower((string) ($payment['sequence'] ?? 'original')) === 'original') {
                    return $payment;
                }
            }

            $offset += self::ORDER_PAGE_SIZE;
        } while ($page !== null && $page['items'] !== [] && $offset < $page['count']);

        return null;
    }

    /**
     * The raw list response for our external order id, never thrown on an
     * HTTP status. Payout lookups need it: an empty page means "definitively
     * not found", while a failed request — which listPayments() folds into
     * null — proves nothing. A timeout surfaces as ConnectionException.
     */
    public function getPaymentsByOrderIdResponse(string $orderId): Response
    {
        return $this->getSignedResponse('/v2/payments?'.http_build_query(['externalOrderId' => $orderId]));
    }

    /**
     * The merchant balance: one wallet, e.g.
     * `{walletAddress, walletCurrency: "usdttrc20", balance: "333.80103"}`.
     * Null on any non-2xx — callers must treat that as "unknown", never "enough".
     *
     * @return array<string, mixed>|null
     */
    public function getBalance(): ?array
    {
        return $this->getSigned('/v2/balance');
    }

    /**
     * Create a withdrawal (payout).
     *
     * Returns the raw response rather than throwing on an HTTP status: the
     * caller must tell a clean 4xx rejection (nothing created) from a 5xx or
     * timeout (it may have been created). Never retried here — a replayed POST
     * could pay the customer twice. A timeout surfaces as ConnectionException.
     *
     * @param  array<string, mixed>  $body
     */
    public function createWithdrawal(array $body): Response
    {
        $json = $this->encodePayload($body);

        return PspHttp::client()->withHeaders([
            'x-api-key' => $this->apiKey,
            'x-api-sign' => $this->sign($json),
        ])
            ->withBody($json, 'application/json')
            ->acceptJson()
            ->timeout(30)
            ->post($this->baseUrl.'/v2/withdrawal');
    }

    /**
     * Verify a callback signature (x-api-sign) against the raw request body.
     */
    public function verifySignature(string $rawBody, string $signature): bool
    {
        return hash_equals($this->sign($rawBody), $signature);
    }

    /**
     * HMAC-SHA512 signature of the given payload string using the API secret.
     */
    public function sign(string $payload): string
    {
        return hash_hmac('sha512', $payload, $this->apiSecret);
    }

    /**
     * Encode a payload the way Heropayment expects it to be signed.
     *
     * @param  array<string, mixed>  $body
     */
    public function encodePayload(array $body): string
    {
        return (string) json_encode($body, self::JSON_FLAGS);
    }

    /**
     * @param  array<string, mixed>  $body
     * @return array<string, mixed>
     */
    private function postSigned(string $path, array $body): array
    {
        $json = $this->encodePayload($body);

        return PspHttp::client()->withHeaders([
            'x-api-key' => $this->apiKey,
            'x-api-sign' => $this->sign($json),
        ])
            ->withBody($json, 'application/json')
            ->acceptJson()
            ->timeout(30)
            ->post($this->baseUrl.$path)
            ->throw()
            ->json();
    }

    /**
     * GET requests sign the query string (without the leading question mark);
     * for plain paths without a query string the signed payload is empty.
     *
     * @return array<string, mixed>|null
     */
    private function getSigned(string $path): ?array
    {
        $response = $this->getSignedResponse($path);

        if (! $response->successful()) {
            return null;
        }

        return $response->json();
    }

    private function getSignedResponse(string $path): Response
    {
        $query = parse_url($this->baseUrl.$path, PHP_URL_QUERY) ?? '';

        return PspHttp::idempotent()->withHeaders([
            'x-api-key' => $this->apiKey,
            'x-api-sign' => $this->sign((string) $query),
        ])
            ->acceptJson()
            ->timeout(30)
            ->get($this->baseUrl.$path);
    }
}
