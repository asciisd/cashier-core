<?php

declare(strict_types=1);

namespace Asciisd\CashierCore\Drivers\Heropayment;

use Asciisd\CashierCore\Contracts\IdentifiesRepeatPayments;
use Asciisd\CashierCore\Contracts\PaymentProcessorInterface;
use Asciisd\CashierCore\Contracts\ProvidesWebhookTransactionId;
use Asciisd\CashierCore\Contracts\SendsPayouts;
use Asciisd\CashierCore\DataObjects\PaymentResult;
use Asciisd\CashierCore\DataObjects\PayoutPreflight;
use Asciisd\CashierCore\DataObjects\PayoutReceipt;
use Asciisd\CashierCore\DataObjects\PayoutRequest;
use Asciisd\CashierCore\DataObjects\RefundResult;
use Asciisd\CashierCore\DataObjects\TransactionWebhookUpdate;
use Asciisd\CashierCore\Exceptions\PaymentProcessingException;
use Asciisd\CashierCore\Logging\PaymentLogger;
use Asciisd\CashierCore\Models\Transaction;
use Asciisd\CashierCore\Support\WebhookRoute;
use Illuminate\Http\Client\HttpClientException;
use Illuminate\Http\Client\RequestException;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\Str;

class HeropaymentProvider implements IdentifiesRepeatPayments, PaymentProcessorInterface, ProvidesWebhookTransactionId, SendsPayouts
{
    /**
     * Separates the order id from the payment id in a repeat payment's
     * provider transaction id. Neither half can contain it: order ids are
     * `DEP-` ULIDs, payment ids are UUIDs.
     */
    public const REPEAT_SEPARATOR = '#';

    private HeropaymentClient $client;

    private HeropaymentAdapter $adapter;

    private ?HeropaymentPayoutService $payouts = null;

    /** @var array<string, mixed> */
    private array $config;

    /** @var string[] */
    private array $supportedFeatures = ['charge', 'webhook', 'payout'];

    public function __construct(array $config = [])
    {
        $this->config = $config;

        if (empty($config['api_key']) || empty($config['api_secret'])) {
            throw new PaymentProcessingException('Heropayment provider is not configured.');
        }

        $this->client = HeropaymentClient::fromConfig($config);

        $this->adapter = new HeropaymentAdapter;
    }

    public function charge(array $data): PaymentResult
    {
        $validated = $this->validatePaymentData($data);

        $externalOrderId = $data['external_id'] ?? 'DEP-'.Str::ulid();
        $currency = strtolower((string) ($data['currency'] ?? config('cashier-core.currency.default', 'USD')));

        $body = array_filter([
            'priceCurrency' => $currency,
            'priceAmount' => (string) $validated['amount'],
            'payCurrency' => $this->resolvePayCurrency($data),
            'customerId' => $this->resolveCustomerId($data),
            'customerEmail' => $data['metadata']['user_email'] ?? null,
            'externalOrderId' => $externalOrderId,
            'successUrl' => $this->config['success_url']
                ?? (Route::has('payment.success') ? route('payment.success') : null),
            'failUrl' => $this->config['fail_url']
                ?? (Route::has('payment.failed') ? route('payment.failed') : null),
            'callbackUrl' => ($this->config['webhook_url'] ?? null) ?: WebhookRoute::url('heropayment'),
        ]);

        try {
            $response = $this->client->createInvoice($body);
        } catch (HttpClientException $e) {
            // HttpClientException, not RequestException: a connection timeout or
            // DNS failure is a ConnectionException — a sibling, not a subclass —
            // and would otherwise escape as an uncaught 500 with nothing logged.
            $status = $e instanceof RequestException ? $e->response?->status() : null;

            PaymentLogger::providerChargeRequestFailed('heropayment', $status, $e->getMessage());
            throw new PaymentProcessingException('Heropayment invoice could not be created.');
        }

        $result = $this->adapter->fromProviderResponse($response);

        // Correlate by our externalOrderId: the invoice id from the create
        // response differs from the payment id used in status callbacks, but
        // both carry the external order id.
        return new PaymentResult(
            success: $result->success,
            transactionId: $externalOrderId,
            status: $result->status,
            amount: (int) $validated['amount'],
            currency: strtoupper($currency),
            message: $result->message,
            metadata: array_merge($result->metadata ?? [], [
                'heropayment_invoice_id' => $response['id'] ?? null,
            ]),
            processorResponse: $result->processorResponse,
            paymentMethodSnapshot: $result->paymentMethodSnapshot,
        );
    }

    /**
     * The customer identifier Heropayment shows in its merchant console.
     *
     * This is the MT5 trading account login being funded, not our internal user
     * id: support and reconciliation both work from the login, and a user with
     * several accounts otherwise collapses into one Heropayment customer.
     *
     * Omitted (array_filter drops the null) when no trading account is known.
     *
     * @param  array<string, mixed>  $data
     */
    private function resolveCustomerId(array $data): ?string
    {
        $login = $data['metadata']['trading_account_login'] ?? $data['trading_account_login'] ?? null;

        return $login === null || $login === '' ? null : (string) $login;
    }

    /**
     * The crypto the customer pays in, as a Heropayment ticker (`usdttrc20`).
     *
     * The widget takes no currency allow-list — pinning `payCurrency` is the only
     * way to control what the customer sees, and it pins exactly one. So the
     * customer picks from `currencies` on this connection in our own deposit
     * modal, and their choice arrives here; the widget then opens straight on
     * the payment step for that network.
     *
     * Left null, the widget lists every currency Heropayments supports —
     * including ones whose minimum deposit we never quoted.
     *
     * @param  array<string, mixed>  $data
     */
    private function resolvePayCurrency(array $data): ?string
    {
        $ticker = $data['pay_currency'] ?? null;

        return $ticker === null || $ticker === '' ? null : strtolower((string) $ticker);
    }

    public function refund(string $transactionId, ?float $amount = null): RefundResult
    {
        throw new \BadMethodCallException('Heropayment does not support merchant-initiated refunds.');
    }

    public function capture(string $transactionId, ?float $amount = null): PaymentResult
    {
        throw new \BadMethodCallException('Heropayment does not support capture.');
    }

    public function authorize(array $data): PaymentResult
    {
        throw new \BadMethodCallException('Heropayment does not support authorize.');
    }

    public function void(string $transactionId): PaymentResult
    {
        throw new \BadMethodCallException('Heropayment does not support void.');
    }

    public function retrieve(string $transactionId): ?PaymentResult
    {
        $payload = $this->lookupPayment($transactionId);

        if ($payload === null) {
            return null;
        }

        $expected = null;

        // A repeat payment is worth its share of the original invoice. Without
        // the original it cannot be measured, so it is not synced at all.
        if (str_contains($transactionId, self::REPEAT_SEPARATOR)) {
            $original = $this->client->getPaymentByOrderId(Str::before($transactionId, self::REPEAT_SEPARATOR));
            $expected = (float) ($original['payAmount'] ?? 0);

            if ($expected <= 0.0) {
                return null;
            }
        }

        return $this->adapter->fromProviderPayload($transactionId, $payload, $expected);
    }

    public function getPaymentStatus(string $transactionId): string
    {
        $payload = $this->lookupPayment($transactionId);

        return (string) ($payload['status'] ?? 'unknown');
    }

    /**
     * A repeat payment shares its order id with the original, so looking it up
     * by order id would return the original. It is looked up by its own
     * payment id instead.
     *
     * @return array<string, mixed>|null
     */
    private function lookupPayment(string $transactionId): ?array
    {
        if (str_contains($transactionId, self::REPEAT_SEPARATOR)) {
            [, $paymentId] = explode(self::REPEAT_SEPARATOR, $transactionId, 2);

            return $paymentId === '' ? null : $this->client->getPayment($paymentId);
        }

        return $this->client->getPaymentByOrderId($transactionId);
    }

    public function validatePaymentData(array $data): array
    {
        return validator($data, [
            'amount' => 'required|numeric|min:0.01',
        ])->validate();
    }

    public function parseWebhook(array $payload): TransactionWebhookUpdate
    {
        return $this->adapter->fromWebhook($payload);
    }

    public function verifyWebhookSignature(array $payload, string $signature): bool
    {
        return $this->verifyRawSignature($this->client->encodePayload($payload), $signature);
    }

    /**
     * Verify the x-api-sign header against the raw callback body.
     */
    public function verifyRawSignature(string $rawBody, string $signature): bool
    {
        return $this->client->verifySignature($rawBody, $signature);
    }

    public function extractWebhookTransactionId(array $payload): ?string
    {
        $orderId = $payload['externalOrderId'] ?? $payload['orderID'] ?? $payload['orderId'] ?? null;

        return $orderId !== null ? (string) $orderId : null;
    }

    /**
     * A deposit address is static per customer, so a customer can pay to it
     * again without opening a new deposit. Heropayment records that as a new
     * payment (its own `id`) and reports it under the last order's
     * `externalOrderId`, marking it with a `sequence` other than `original`.
     *
     * The callback is a repeat payment when its `sequence` says so, or when
     * its payment id differs from the one the original transaction already
     * recorded. It is tracked as `{externalOrderId}#{paymentId}`.
     */
    public function repeatPaymentId(array $payload, Transaction $original): ?string
    {
        $paymentId = isset($payload['id']) && is_scalar($payload['id']) ? (string) $payload['id'] : '';

        if ($paymentId === '') {
            return null;
        }

        $sequence = isset($payload['sequence']) && is_scalar($payload['sequence']) ? (string) $payload['sequence'] : '';
        $isSubsequent = $sequence !== '' && strtolower($sequence) !== 'original';

        $knownPaymentId = (string) ($original->metadata['heropayment_payment_id'] ?? '');
        $isAnotherPayment = $knownPaymentId !== '' && $knownPaymentId !== $paymentId;

        if (! $isSubsequent && ! $isAnotherPayment) {
            return null;
        }

        $orderId = $this->extractWebhookTransactionId($payload) ?? (string) $original->provider_transaction_id;

        return $orderId.self::REPEAT_SEPARATOR.$paymentId;
    }

    public function getName(): string
    {
        return 'heropayment';
    }

    public function supports(string $feature): bool
    {
        return in_array($feature, $this->supportedFeatures);
    }

    public function preflight(PayoutRequest $request): PayoutPreflight
    {
        return $this->payouts()->preflight($request);
    }

    public function send(PayoutRequest $request): PayoutReceipt
    {
        return $this->payouts()->send($request);
    }

    public function lookup(string $externalOrderId, ?string $reference = null): ?PayoutReceipt
    {
        return $this->payouts()->lookup($externalOrderId, $reference);
    }

    public function parsePayoutWebhook(array $payload): PayoutReceipt
    {
        return $this->payouts()->parsePayoutWebhook($payload);
    }

    private function payouts(): HeropaymentPayoutService
    {
        return $this->payouts ??= new HeropaymentPayoutService($this->config, $this->client);
    }
}
